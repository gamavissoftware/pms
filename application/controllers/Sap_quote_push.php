<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/**
 * CLI-only: (re)sends one sales quotation to SAP and shows the result. Safe to repeat: a quotation already in SAP is updated.
 *   php index.php Sap_quote_push run <quotation record id>
 */
class Sap_quote_push extends CI_Controller
{
    public function run($record_id = 0)
    {
        if (!is_cli()) {
            show_404();
        }
        $record_id = (int) $record_id;
        $this->load->library('Sap_service');

        $item = $this->sap_service->sync_fg_item($record_id);
        echo 'ITEM  success=' . (!empty($item['success']) ? 'yes' : 'NO') . (isset($item['message']) ? ' msg=' . $item['message'] : '') . "\n";
        $result = $this->sap_service->sync_quotation($record_id);
        echo 'QUOTE success=' . (!empty($result['success']) ? 'yes' : 'NO') . ' http=' . (isset($result['http_code']) ? $result['http_code'] : '-') . (isset($result['message']) ? ' msg=' . $result['message'] : '') . "\n";

        $row = $this->db->get_where('SAP_quotation_sync', array('record_id' => $record_id))->row_array();
        if (!empty($row)) {
            echo 'LOG   status=' . $row['sync_status'] . ' doc_entry=' . $row['sap_doc_entry'] . ' doc_num=' . $row['sap_doc_num'] . "\n";
            echo 'ERR   ' . substr((string) $row['error_message'], 0, 300) . "\n";
            echo 'SENT  ' . substr((string) $row['request_payload'], 0, 700) . "\n";
        }
    }
}
