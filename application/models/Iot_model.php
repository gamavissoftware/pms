<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Iot_model
 *
 * Everything the machine-monitoring ingest writes. Fed by the Gamavis collector
 * running on the Thinvent industrial PC, which reads the Mazak machines over
 * MTConnect and POSTs batches to Iot_api::ingest().
 *
 * WHY THE WRITES LOOK THE WAY THEY DO
 * -----------------------------------
 * The collector retries on timeout, so the same batch can and will arrive twice.
 * Every write here is therefore idempotent: iot_event has a unique key on
 * (machine_id, instance_id, seq, item_id) and inserts use INSERT IGNORE, so a
 * replayed batch costs a little time and changes nothing. Returning "accepted 0,
 * duplicates 500" is the correct, healthy answer to a replay.
 *
 * instance_id is in that key deliberately. When the MTConnect agent restarts it
 * resets its sequence numbers to zero, so seq on its own is not unique over the
 * life of a machine and would silently collide after every power cut.
 *
 * WHY ROWS GO IN IN CHUNKS
 * ------------------------
 * This runs on Hostinger shared hosting. A 500-record batch inserted row by row
 * is 500 round trips and will time out under load; one multi-row INSERT of 500
 * can exceed max_allowed_packet. Chunks of 200 sit comfortably between the two.
 */
class Iot_model extends CI_Model
{
    /** Rows per multi-row INSERT. See note above before changing. */
    const CHUNK = 200;

    public function __construct()
    {
        parent::__construct();
        $this->load->database();
    }

    /**
     * Finds the machine row for a device, creating it on first sight.
     * Auto-creating a MACHINE is safe - it is an identity, not accounting data -
     * and it means a new machine starts reporting without a deployment.
     */
    public function machine_id($device_uuid, $device_name, $site)
    {
        $uuid = trim((string) $device_uuid);
        if ($uuid === '') {
            return NULL;
        }

        $row = $this->db->select('id')
            ->from('iot_machine')
            ->where('device_uuid', $uuid)
            ->get()->row_array();

        if ($row) {
            return (int) $row['id'];
        }

        $this->db->insert('iot_machine', array(
            'device_uuid' => $uuid,
            'device_name' => (string) $device_name,
            'site'        => (string) $site,
            'created_at'  => date('Y-m-d H:i:s'),
        ));
        return (int) $this->db->insert_id();
    }

    public function touch_machine($machine_id, $ts)
    {
        $this->db->where('id', (int) $machine_id)
                 ->update('iot_machine', array('last_seen_at' => $ts));
    }

    /**
     * Stores a batch of readings. Returns [accepted, duplicates].
     *
     * affected_rows() after an INSERT IGNORE counts only the rows that actually
     * landed, which is exactly the "accepted" figure the collector wants back.
     */
    public function insert_events($machine_id, array $records)
    {
        $accepted = 0;
        $now      = date('Y-m-d H:i:s');

        foreach (array_chunk($records, self::CHUNK) as $chunk) {
            $values = array();
            foreach ($chunk as $r) {
                $num = $this->numeric_value($r['value']);
                $values[] = '(' . implode(',', array(
                    (int) $machine_id,
                    $this->db->escape((string) $r['instanceId']),
                    (int) $r['seq'],
                    $this->db->escape($this->to_mysql_ts($r['ts'])),
                    $this->db->escape(substr((string) $r['itemId'], 0, 64)),
                    $this->db->escape($this->nullable($r, 'name', 64)),
                    $this->db->escape((string) $r['category']),
                    $this->db->escape(substr((string) $r['type'], 0, 64)),
                    $this->db->escape($this->nullable($r, 'subType', 32)),
                    $this->db->escape($this->nullable($r, 'component', 128)),
                    $this->db->escape(substr((string) $r['value'], 0, 255)),
                    $num === NULL ? 'NULL' : $num,
                    $this->db->escape($this->nullable($r, 'nativeCode', 32)),
                    $this->db->escape($this->nullable($r, 'message', 255)),
                    $this->db->escape($this->nullable($r, 'nativeSeverity', 16)),
                    $this->db->escape($now),
                )) . ')';
            }

            $sql = 'INSERT IGNORE INTO iot_event
                    (machine_id, instance_id, seq, ts, item_id, item_name, category,
                     type, sub_type, component, value_text, value_num, native_code,
                     message, severity, created_at)
                    VALUES ' . implode(',', $values);

            $this->db->query($sql);
            $accepted += (int) $this->db->affected_rows();
        }

        return array($accepted, count($records) - $accepted);
    }

    /**
     * Keeps iot_current pointing at the newest reading for each item.
     * The ts guard matters: batches can be replayed out of order after a retry,
     * and an older value must never overwrite a newer one.
     */
    public function update_current($machine_id, array $records)
    {
        $latest = array();
        foreach ($records as $r) {
            $key = (string) $r['itemId'];
            if (!isset($latest[$key]) || $r['seq'] > $latest[$key]['seq']) {
                $latest[$key] = $r;
            }
        }

        foreach (array_chunk($latest, self::CHUNK, TRUE) as $chunk) {
            $values = array();
            foreach ($chunk as $r) {
                $num = $this->numeric_value($r['value']);
                $values[] = '(' . implode(',', array(
                    (int) $machine_id,
                    $this->db->escape(substr((string) $r['itemId'], 0, 64)),
                    $this->db->escape($this->nullable($r, 'name', 64)),
                    $this->db->escape((string) $r['category']),
                    $this->db->escape(substr((string) $r['type'], 0, 64)),
                    $this->db->escape($this->nullable($r, 'subType', 32)),
                    $this->db->escape(substr((string) $r['value'], 0, 255)),
                    $num === NULL ? 'NULL' : $num,
                    $this->db->escape($this->nullable($r, 'nativeCode', 32)),
                    $this->db->escape($this->nullable($r, 'message', 255)),
                    $this->db->escape($this->to_mysql_ts($r['ts'])),
                )) . ')';
            }

            $sql = 'INSERT INTO iot_current
                    (machine_id, item_id, item_name, category, type, sub_type,
                     value_text, value_num, native_code, message, ts)
                    VALUES ' . implode(',', $values) . '
                    ON DUPLICATE KEY UPDATE
                      value_text  = IF(VALUES(ts) >= iot_current.ts, VALUES(value_text),  iot_current.value_text),
                      value_num   = IF(VALUES(ts) >= iot_current.ts, VALUES(value_num),   iot_current.value_num),
                      item_name   = IF(VALUES(ts) >= iot_current.ts, VALUES(item_name),   iot_current.item_name),
                      native_code = IF(VALUES(ts) >= iot_current.ts, VALUES(native_code), iot_current.native_code),
                      message     = IF(VALUES(ts) >= iot_current.ts, VALUES(message),     iot_current.message),
                      ts          = GREATEST(iot_current.ts, VALUES(ts))';

            $this->db->query($sql);
        }
    }

    /**
     * Turns EXECUTION changes into closed intervals in iot_state.
     *
     * This is the step that makes the data usable: "exec went to ACTIVE at 09:14"
     * is not something you can chart, but "ACTIVE for 2,310 seconds" is. Availability,
     * the shift bar and the downtime Pareto are all built from these rows.
     *
     * Only EXECUTION drives the interval. Mode and program are carried along as
     * context so a stop can later be told apart as setup rather than breakdown.
     */
    public function apply_states($machine_id, array $records)
    {
        $changes = array();
        foreach ($records as $r) {
            if ($r['type'] === 'EXECUTION') {
                $changes[] = array(
                    'ts'    => $this->to_mysql_ts($r['ts']),
                    'state' => strtoupper(substr((string) $r['value'], 0, 32)),
                    'seq'   => (int) $r['seq'],
                );
            }
        }
        if (!$changes) {
            return 0;
        }

        usort($changes, function ($a, $b) {
            return $a['seq'] <=> $b['seq'];
        });

        $context = $this->state_context($machine_id, $records);
        $applied = 0;

        foreach ($changes as $c) {
            $open = $this->db->select('id, state, started_at')
                ->from('iot_state')
                ->where('machine_id', (int) $machine_id)
                ->where('ended_at IS NULL', NULL, FALSE)
                ->order_by('started_at', 'DESC')
                ->limit(1)
                ->get()->row_array();

            // Same state again is not a transition - MTConnect repeats values.
            if ($open && $open['state'] === $c['state']) {
                continue;
            }

            if ($open) {
                // An out-of-order replay must not create a negative duration.
                if (strtotime($c['ts']) < strtotime($open['started_at'])) {
                    continue;
                }
                $this->db->where('id', $open['id'])->update('iot_state', array(
                    'ended_at' => $c['ts'],
                    'seconds'  => max(0, strtotime($c['ts']) - strtotime($open['started_at'])),
                ));
            }

            $this->db->insert('iot_state', array(
                'machine_id' => (int) $machine_id,
                'state'      => $c['state'],
                'mode'       => $context['mode'],
                'program'    => $context['program'],
                'started_at' => $c['ts'],
            ));
            $applied++;
        }

        return $applied;
    }

    /** Mode and program as they stand, preferring anything in this batch. */
    private function state_context($machine_id, array $records)
    {
        $out = array('mode' => NULL, 'program' => NULL);
        foreach ($records as $r) {
            if ($r['type'] === 'CONTROLLER_MODE') {
                $out['mode'] = substr((string) $r['value'], 0, 32);
            }
            if ($r['type'] === 'PROGRAM' && empty($r['subType'])) {
                $out['program'] = substr((string) $r['value'], 0, 128);
            }
        }

        if ($out['mode'] === NULL || $out['program'] === NULL) {
            $rows = $this->db->select('type, value_text')
                ->from('iot_current')
                ->where('machine_id', (int) $machine_id)
                ->where_in('type', array('CONTROLLER_MODE', 'PROGRAM'))
                ->get()->result_array();
            foreach ($rows as $row) {
                if ($row['type'] === 'CONTROLLER_MODE' && $out['mode'] === NULL) {
                    $out['mode'] = $row['value_text'];
                }
                if ($row['type'] === 'PROGRAM' && $out['program'] === NULL) {
                    $out['program'] = $row['value_text'];
                }
            }
        }
        return $out;
    }

    public function log_batch(array $row)
    {
        $this->db->query(
            'INSERT IGNORE INTO iot_batch_log
             (batch_id, site, collector_id, record_count, accepted, duplicates,
              sent_at, received_at, ms)
             VALUES (?,?,?,?,?,?,?,?,?)',
            array(
                $row['batch_id'], $row['site'], $row['collector_id'],
                $row['record_count'], $row['accepted'], $row['duplicates'],
                $row['sent_at'], $row['received_at'], $row['ms'],
            )
        );
    }

    /** Small summary used by Iot_api::health(). */
    public function health()
    {
        $machines = $this->db->query(
            'SELECT m.device_uuid, m.device_name, m.last_seen_at,
                    (SELECT COUNT(*) FROM iot_event e WHERE e.machine_id = m.id) AS events
             FROM iot_machine m ORDER BY m.id'
        )->result_array();

        $batches = $this->db->query(
            'SELECT COUNT(*) AS batches, COALESCE(SUM(accepted),0) AS accepted,
                    COALESCE(SUM(duplicates),0) AS duplicates, MAX(received_at) AS last_batch
             FROM iot_batch_log WHERE received_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)'
        )->row_array();

        return array('machines' => $machines, 'last24h' => $batches);
    }

    /* ---------------------------------------------------------- helpers */

    /**
     * MTConnect values are always strings and may legitimately be UNAVAILABLE on
     * any item at any time, so a value is stored as a number only when it really
     * is one. Everything keeps its text form in value_text regardless.
     */
    private function numeric_value($value)
    {
        $v = trim((string) $value);
        if ($v === '' || !is_numeric($v)) {
            return NULL;
        }
        return (float) $v;
    }

    private function nullable(array $r, $key, $len)
    {
        if (!isset($r[$key]) || $r[$key] === NULL || $r[$key] === '') {
            return NULL;
        }
        return substr((string) $r[$key], 0, $len);
    }

    /** ISO 8601 from the agent (UTC, milliseconds) to a MySQL DATETIME(3). */
    private function to_mysql_ts($iso)
    {
        $t = strtotime((string) $iso);
        if ($t === FALSE) {
            return date('Y-m-d H:i:s.000');
        }
        $ms = '000';
        if (preg_match('/\.(\d{1,3})/', (string) $iso, $m)) {
            $ms = str_pad($m[1], 3, '0');
        }
        return gmdate('Y-m-d H:i:s', $t) . '.' . $ms;
    }
}
