<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Iot_api
 *
 * The plant-facing end of machine monitoring. The Gamavis collector on the
 * Thinvent industrial PC reads the Mazak machines over MTConnect and POSTs
 * batches here; this controller stores them and derives execution intervals.
 *
 * DIRECTION OF TRAVEL - THIS ONLY EVER RECEIVES
 * ---------------------------------------------
 * Nothing here sends anything back into the plant, and nothing here can reach a
 * machine. The plant opens an outbound HTTPS connection and that is the only
 * path that exists. No inbound port is opened at the factory, and no response
 * from this endpoint is interpreted as an instruction at the other end. That is
 * a deliberate property of the design and the honest answer when the client asks
 * whether connecting the machines exposes them.
 *
 * WHY IT RETURNS COUNTS RATHER THAN JUST 200
 * ------------------------------------------
 * The collector deletes its local copy of a batch only once this endpoint has
 * confirmed it. Returning 200 for a batch that was not stored is the one failure
 * that loses production data permanently, because MTConnect keeps nothing on
 * disk - if nobody caught it, it is gone. So a failure here must return a
 * non-2xx and let the collector keep its copy and retry.
 */
class Iot_api extends CI_Controller
{
    /** Hard ceiling on a single request body, after decompression. */
    const MAX_BODY_BYTES = 16777216;   // 16 MB
    const MAX_RECORDS    = 5000;

    public function __construct()
    {
        parent::__construct();
        $this->load->model('Iot_model');
        $this->config->load('iot', TRUE);
    }

    /* ------------------------------------------------------------ ingest */

    public function ingest()
    {
        $started = microtime(TRUE);

        if ($this->input->method(TRUE) !== 'POST') {
            return $this->reply(405, array('ok' => FALSE, 'error' => 'POST only'));
        }
        if (!$this->authorised()) {
            return $this->reply(401, array('ok' => FALSE, 'error' => 'bad or missing API key'));
        }

        $body = $this->read_body();
        if ($body === NULL) {
            return $this->reply(413, array('ok' => FALSE, 'error' => 'body too large or unreadable'));
        }

        $payload = json_decode($body, TRUE);
        if (!is_array($payload) || !isset($payload['records']) || !is_array($payload['records'])) {
            return $this->reply(400, array('ok' => FALSE, 'error' => 'expected a JSON object with a records array'));
        }
        if (count($payload['records']) > self::MAX_RECORDS) {
            return $this->reply(413, array('ok' => FALSE, 'error' => 'too many records in one batch'));
        }

        $site      = substr((string) ($payload['site'] ?? 'unknown'), 0, 64);
        $collector = substr((string) ($payload['collectorId'] ?? 'unknown'), 0, 64);
        $batch_id  = substr((string) ($payload['batchId'] ?? uniqid('b', TRUE)), 0, 64);

        // Group by device so a batch carrying two machines is still one pass each.
        $by_device = array();
        foreach ($payload['records'] as $r) {
            if (!$this->valid_record($r)) {
                continue;
            }
            $by_device[(string) $r['deviceUuid']][] = $r;
        }
        if (!$by_device) {
            return $this->reply(400, array('ok' => FALSE, 'error' => 'no usable records in batch'));
        }

        $accepted = 0;
        $dupes    = 0;

        foreach ($by_device as $uuid => $records) {
            $name      = (string) ($records[0]['deviceName'] ?? $uuid);
            $machine_id = $this->Iot_model->machine_id($uuid, $name, $site);
            if (!$machine_id) {
                continue;
            }

            $this->db->trans_begin();
            try {
                list($a, $d) = $this->Iot_model->insert_events($machine_id, $records);
                $this->Iot_model->update_current($machine_id, $records);
                $this->Iot_model->apply_states($machine_id, $records);
                $this->Iot_model->touch_machine($machine_id, date('Y-m-d H:i:s'));

                if ($this->db->trans_status() === FALSE) {
                    $this->db->trans_rollback();
                    log_message('error', "iot ingest: transaction failed for device {$uuid}");
                    return $this->reply(500, array('ok' => FALSE, 'error' => 'database write failed'));
                }
                $this->db->trans_commit();
                $accepted += $a;
                $dupes    += $d;
            } catch (Exception $e) {
                $this->db->trans_rollback();
                log_message('error', 'iot ingest: ' . $e->getMessage());
                return $this->reply(500, array('ok' => FALSE, 'error' => 'ingest failed'));
            }
        }

        $this->Iot_model->log_batch(array(
            'batch_id'     => $batch_id,
            'site'         => $site,
            'collector_id' => $collector,
            'record_count' => count($payload['records']),
            'accepted'     => $accepted,
            'duplicates'   => $dupes,
            'sent_at'      => isset($payload['sentAt']) ? date('Y-m-d H:i:s', strtotime($payload['sentAt'])) : NULL,
            'received_at'  => date('Y-m-d H:i:s'),
            'ms'           => (int) round((microtime(TRUE) - $started) * 1000),
        ));

        return $this->reply(200, array('ok' => TRUE, 'accepted' => $accepted, 'duplicates' => $dupes));
    }

    /* ------------------------------------------------------------ health */

    /** Quick check that data is arriving. Same API key as ingest. */
    public function health()
    {
        if (!$this->authorised()) {
            return $this->reply(401, array('ok' => FALSE, 'error' => 'bad or missing API key'));
        }
        return $this->reply(200, array('ok' => TRUE, 'now' => date('c')) + $this->Iot_model->health());
    }

    /* ----------------------------------------------------------- helpers */

    /**
     * Constant-time key check. hash_equals, not ==, so the comparison cannot be
     * used to recover the key one character at a time by timing the response.
     */
    private function authorised()
    {
        $expected = (string) $this->config->item('ingest_api_key', 'iot');
        if ($expected === '' || $expected === 'CHANGE-ME') {
            log_message('error', 'iot ingest: ingest_api_key is not configured');
            return FALSE;
        }

        $given = (string) $this->input->get_request_header('X-Api-Key', TRUE);
        if ($given === '') {
            return FALSE;
        }
        return hash_equals($expected, $given);
    }

    /** Reads the request body, transparently un-gzipping when the collector compressed it. */
    private function read_body()
    {
        $raw = file_get_contents('php://input');
        if ($raw === FALSE) {
            return NULL;
        }

        $encoding = strtolower((string) $this->input->get_request_header('Content-Encoding', TRUE));
        if (strpos($encoding, 'gzip') !== FALSE) {
            if (!function_exists('gzdecode')) {
                log_message('error', 'iot ingest: gzip body received but zlib is unavailable');
                return NULL;
            }
            $decoded = @gzdecode($raw);
            if ($decoded === FALSE) {
                return NULL;
            }
            $raw = $decoded;
        }

        return strlen($raw) > self::MAX_BODY_BYTES ? NULL : $raw;
    }

    private function valid_record($r)
    {
        return is_array($r)
            && isset($r['deviceUuid'], $r['seq'], $r['ts'], $r['itemId'], $r['category'], $r['type'])
            && trim((string) $r['deviceUuid']) !== ''
            && in_array($r['category'], array('EVENT', 'SAMPLE', 'CONDITION'), TRUE);
    }

    private function reply($status, array $body)
    {
        return $this->output
            ->set_status_header($status)
            ->set_content_type('application/json')
            ->set_output(json_encode($body));
    }
}
