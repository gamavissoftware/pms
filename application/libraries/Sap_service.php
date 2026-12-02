<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

class Sap_service
{
    private $ci;

    public function __construct()
    {
        $this->ci =& get_instance();
        $this->ci->load->database();
    }

    public function sync_marketing_customer($customer_id)
    {
        $customer_id = (int) $customer_id;
        if ($customer_id <= 0) {
            return array('success' => false, 'message' => 'Invalid customer id.');
        }

        if ($this->already_synced('marketing', $customer_id)) {
            return array('success' => true, 'skipped' => true, 'message' => 'Customer already synced to SAP.');
        }

        $payload = $this->load_marketing_payload($customer_id);
        if (empty($payload)) {
            return array('success' => false, 'message' => 'Customer record not found.');
        }

        return $this->create_business_partner('marketing', $customer_id, $payload);
    }

    private function load_marketing_payload($customer_id)
    {
        $row = $this->ci->db
            ->select('c.*, co.country_name, st.state_name')
            ->from('customer_detail c')
            ->join('countries co', 'co.country_id = c.country', 'left')
            ->join('states st', 'st.state_id = c.state', 'left')
            ->where('c.id', (int) $customer_id)
            ->get()
            ->row_array();

        return empty($row) ? null : $this->build_marketing_payload($row);
    }

    public function sync_spares_customer($customer_id)
    {
        $customer_id = (int) $customer_id;
        if ($customer_id <= 0) {
            return array('success' => false, 'message' => 'Invalid customer id.');
        }

        if ($this->already_synced('spares', $customer_id)) {
            return array('success' => true, 'skipped' => true, 'message' => 'Customer already synced to SAP.');
        }

        $payload = $this->load_spares_payload($customer_id);
        if (empty($payload)) {
            return array('success' => false, 'message' => 'Customer record not found.');
        }

        return $this->create_business_partner('spares', $customer_id, $payload);
    }

    private function load_spares_payload($customer_id)
    {
        $this->ci->db
            ->select('c.*, co.country_name')
            ->from('spares_customers c')
            ->join('countries co', 'co.country_id = c.country_id', 'left')
            ->where('c.customer_id', (int) $customer_id);

        // state_id exists only after Database/spares_customers_state_001.sql is run
        if ($this->ci->db->field_exists('state_id', 'spares_customers')) {
            $this->ci->db->select('s.state_name');
            $this->ci->db->join('states s', 's.state_id = c.state_id', 'left');
        }

        $row = $this->ci->db->get()->row_array();

        return empty($row) ? null : $this->build_spares_payload($row);
    }

    /**
     * Pushes edits of an already-synced PMS customer to SAP (PATCH BusinessPartners).
     * Customers that were never synced (no SAP card code) are skipped so we never create duplicates of BPs that already exist in SAP.
     */
    public function update_marketing_customer($customer_id)
    {
        return $this->update_customer('marketing', (int) $customer_id);
    }

    public function update_spares_customer($customer_id)
    {
        return $this->update_customer('spares', (int) $customer_id);
    }

    private function update_customer($source_type, $customer_id)
    {
        if ($customer_id <= 0) {
            return array('success' => false, 'message' => 'Invalid customer id.');
        }

        if (!$this->sync_table_ready() || !$this->is_configured()) {
            return array('success' => false, 'skipped' => true, 'message' => 'SAP sync is not ready.');
        }

        $sync = $this->ci->db
            ->select('id, sap_card_code')
            ->from('SAP_customer_sync')
            ->where('source_type', $source_type)
            ->where('source_record_id', $customer_id)
            ->where('sync_status', 'SUCCESS')
            ->get()
            ->row_array();

        if (empty($sync['sap_card_code'])) {
            return array('success' => true, 'skipped' => true, 'message' => 'Customer is not synced to SAP yet; nothing to update.');
        }

        $payload = $source_type === 'spares' ? $this->load_spares_payload($customer_id) : $this->load_marketing_payload($customer_id);
        if (empty($payload)) {
            return array('success' => false, 'message' => 'Customer record not found.');
        }

        $card_code = $sync['sap_card_code'];
        $login = $this->login();
        if (empty($login['success'])) {
            $this->record_update_result($sync['id'], false, isset($login['message']) ? $login['message'] : 'SAP login failed.');
            return $login;
        }

        $endpoint = "BusinessPartners('" . rawurlencode($card_code) . "')";
        $current = $this->request('GET', $endpoint . '?$select=CardCode,CardName,ContactPerson,BPAddresses,ContactEmployees', null, $login['cookie']);
        if (empty($current['success']) || empty($current['decoded'])) {
            $message = isset($current['message']) ? $current['message'] : 'Could not read the SAP customer.';
            $this->record_update_result($sync['id'], false, $message);
            return $current;
        }

        $result = $this->request('PATCH', $endpoint, $this->build_update_payload($payload, $current['decoded'], $card_code), $login['cookie']);
        $this->record_update_result($sync['id'], !empty($result['success']), !empty($result['success']) ? null : (isset($result['message']) ? $result['message'] : 'SAP customer update failed.'));

        return $result;
    }

    // Fields PMS owns. Series, CardCode, CardType, GroupCode, currency, accounts, terms and tax-id rows are never overwritten.
    private function build_update_payload($payload, $existing, $card_code)
    {
        $patch = array();
        foreach (array('CardName', 'Phone1', 'Phone2', 'EmailAddress', 'FreeText') as $key) {
            if (array_key_exists($key, $payload)) {
                $patch[$key] = $payload[$key];
            }
        }
        if (!empty($payload['CreditLimit'])) {
            $patch['CreditLimit'] = $payload['CreditLimit'];
        }

        // Re-use the existing SAP address row for each address type so edits update rather than add rows
        $existing_addresses = isset($existing['BPAddresses']) && is_array($existing['BPAddresses']) ? $existing['BPAddresses'] : array();
        $addresses = array();
        foreach ($payload['BPAddresses'] as $address) {
            foreach ($existing_addresses as $candidate) {
                if (isset($candidate['AddressType']) && $candidate['AddressType'] === $address['AddressType']) {
                    $address['RowNum'] = $candidate['RowNum'];
                    $address['AddressName'] = $candidate['AddressName'];
                    $address['BPCode'] = $card_code;
                    break;
                }
            }
            $addresses[] = $address;
        }
        $patch['BPAddresses'] = $addresses;

        // The default contact must exist in the contact list: reuse a contact with the same name, otherwise add it
        $contact_name = isset($payload['ContactPerson']) ? $payload['ContactPerson'] : null;
        if ($contact_name !== null) {
            $found = false;
            $existing_contacts = isset($existing['ContactEmployees']) && is_array($existing['ContactEmployees']) ? $existing['ContactEmployees'] : array();
            foreach ($existing_contacts as $contact) {
                if (isset($contact['Name']) && strcasecmp(trim($contact['Name']), $contact_name) === 0) {
                    $found = true;
                    $contact_name = $contact['Name'];
                    break;
                }
            }

            if (!$found && !empty($payload['ContactEmployees'])) {
                $patch['ContactEmployees'] = $payload['ContactEmployees'];
            }
            if ($found || !empty($payload['ContactEmployees'])) {
                $patch['ContactPerson'] = $contact_name;
            }
        }

        return $patch;
    }

    private function record_update_result($sync_id, $ok, $message)
    {
        $this->ci->db->where('id', (int) $sync_id)->update('SAP_customer_sync', array(
            'error_message' => $ok ? null : 'UPDATE FAILED: ' . $message,
            'last_attempt_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ));

        if (!$ok) {
            log_message('error', 'SAP customer update failed: ' . $message);
        }
    }

    /**
     * Sends a sales quotation (quotation_customer_data record) to SAP as a Sales Quotation (POST Quotations), or updates the
     * SAP quotation already created for it (PATCH). Header: dates, customer, reference, currency, remarks. Line: the model
     * line of Annexure-IV with the finished goods code (SPFGMC.....) as ItemCode, quantity and price.
     * The customer is sent with its SAP BP code (SAP_bp_map, loaded from the SAP BP master); a customer without a mapped code is
     * logged as FAILED and not sent.
     */
    public function sync_quotation($record_id)
    {
        $record_id = (int) $record_id;
        if ($record_id <= 0) {
            return array('success' => false, 'message' => 'Invalid quotation id.');
        }
        if (!$this->ci->db->table_exists('SAP_quotation_sync') || !$this->sync_table_ready()) {
            log_message('error', 'SAP quotation sync table is missing. Run Database/sap_quotation_sync_004.sql.');
            return array('success' => false, 'skipped' => true, 'message' => 'SAP quotation sync table missing.');
        }
        if (!$this->is_configured()) {
            return array('success' => false, 'skipped' => true, 'message' => 'SAP Service Layer is not configured.');
        }

        $quote = $this->load_quotation($record_id);
        if (empty($quote)) {
            return array('success' => false, 'message' => 'Quotation or its model line not found.');
        }
        // Only quotes numbered in SAP's series (SPFGMCH#####, created from the SAP go-live) are sent; older quotes keep their
        // PMS-only codes and are skipped without a log entry.
        if (!preg_match('/^SPFGMCH[0-9]{5}$/', $quote['fg_code'])) {
            return array('success' => true, 'skipped' => true, 'message' => 'Quotation predates the SAP go-live; not sent.');
        }

        $card_code = $this->customer_card_code((int) $quote['customer_id']);
        if ($card_code === '') {
            $this->record_quote_sync($record_id, 'FAILED', null, null, 'The customer has no SAP BP code mapped (SAP_bp_map), so the quotation was not sent.');
            return array('success' => false, 'message' => 'Customer has no SAP BP code mapped.');
        }

        $payload = $this->build_quotation_payload($quote, $card_code);
        $existing = $this->ci->db->select('sap_doc_entry')->from('SAP_quotation_sync')
            ->where('record_id', $record_id)->where('sap_doc_entry IS NOT NULL', null, false)->limit(1)->get()->row_array();

        $login = $this->login();
        if (empty($login['success'])) {
            $this->record_quote_sync($record_id, 'FAILED', $payload, isset($login['response']) ? $login['response'] : null, isset($login['message']) ? $login['message'] : 'SAP login failed.');
            return $login;
        }

        if (!empty($existing['sap_doc_entry'])) {
            // an edit: update the same SAP quotation (header and the model line)
            $doc_entry = (int) $existing['sap_doc_entry'];
            $result = $this->request('PATCH', 'Quotations(' . $doc_entry . ')', $this->quotation_update_payload($payload), $login['cookie']);
            $this->record_quote_sync($record_id, !empty($result['success']) ? 'SUCCESS' : 'FAILED', $payload, isset($result['body']) ? $result['body'] : null,
                !empty($result['success']) ? null : (isset($result['message']) ? $result['message'] : 'SAP quotation update failed.'), $doc_entry, null);
            return $result;
        }

        // a new quotation: its finished goods item must exist in SAP first
        $item = $this->ensure_fg_item($quote, $login['cookie']);
        if (empty($item['success'])) {
            $this->record_quote_sync($record_id, 'FAILED', $payload, isset($item['body']) ? $item['body'] : null, 'Finished goods item could not be created in SAP: ' . (isset($item['message']) ? $item['message'] : 'unknown error'));
            return $item;
        }

        $result = $this->request('POST', 'Quotations', $payload, $login['cookie']);
        $doc_entry = null;
        $doc_num = null;
        if (!empty($result['decoded']) && is_array($result['decoded'])) {
            $doc_entry = isset($result['decoded']['DocEntry']) ? (int) $result['decoded']['DocEntry'] : null;
            $doc_num = isset($result['decoded']['DocNum']) ? (int) $result['decoded']['DocNum'] : null;
        }
        $this->record_quote_sync($record_id, !empty($result['success']) ? 'SUCCESS' : 'FAILED', $payload, isset($result['body']) ? $result['body'] : null,
            !empty($result['success']) ? null : (isset($result['message']) ? $result['message'] : 'SAP quotation create failed.'), $doc_entry, $doc_num);

        return $result;
    }

    /**
     * Number of the last finished goods item in SAP's series (SPFGMCH#####), 0 when it cannot be read.
     * Used to continue the numbering after SAP's own last code.
     */
    public function last_fg_item_number()
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = 0;
        if (!$this->is_configured()) {
            return $cached;
        }

        $login = $this->login();
        if (empty($login['success'])) {
            return $cached;
        }

        $result = $this->request('GET', "Items?\$select=ItemCode&\$filter=startswith(ItemCode,'SPFGMCH')&\$orderby=ItemCode%20desc&\$top=1", null, $login['cookie']);
        if (!empty($result['success']) && !empty($result['decoded']['value'][0]['ItemCode'])) {
            $cached = (int) preg_replace('/[^0-9]/', '', $result['decoded']['value'][0]['ItemCode']);
        }

        return $cached;
    }

    /**
     * Sends the finished goods code of a quotation to SAP as an Item (group 104 FINISH GOODS), for every quotation, old or
     * new, whether or not its customer is mapped. An item that already exists is only renamed when the quotation's
     * Title 2 changed. Result logged in SAP_item_sync. $cookie lets a batch reuse one SAP login.
     */
    public function sync_fg_item($record_id, $cookie = null)
    {
        $record_id = (int) $record_id;
        if (!$this->ci->db->table_exists('SAP_item_sync')) {
            log_message('error', 'SAP item sync table is missing. Run Database/sap_item_sync_006.sql.');
            return array('success' => false, 'skipped' => true, 'message' => 'SAP item sync table missing.');
        }
        if (!$this->is_configured()) {
            return array('success' => false, 'skipped' => true, 'message' => 'SAP Service Layer is not configured.');
        }

        $quote = $this->load_quotation($record_id);
        if (empty($quote) || $quote['fg_code'] === '') {
            return array('success' => false, 'skipped' => true, 'message' => 'Quotation has no finished goods code.');
        }

        if ($cookie === null) {
            $login = $this->login();
            if (empty($login['success'])) {
                return $login;
            }
            $cookie = $login['cookie'];
        }

        $result = $this->ensure_fg_item($quote, $cookie);
        $this->record_item_sync($quote['fg_code'], $record_id, $this->fg_item_name($quote), !empty($result['success']) ? 'SUCCESS' : 'FAILED',
            isset($result['body']) ? $result['body'] : null, !empty($result['success']) ? null : (isset($result['message']) ? $result['message'] : 'SAP item create failed.'));

        return $result;
    }

    /** A logged-in SAP cookie for batch work (null when the login fails). */
    public function session_cookie()
    {
        $login = $this->login();
        return !empty($login['success']) ? $login['cookie'] : null;
    }

    private function fg_item_name($quote)
    {
        $name = $quote['fg_title2'] !== '' ? $quote['fg_title2'] : trim(strip_tags((string) $quote['line']['description']));
        // SAP accepts item names in uppercase only
        $name = trim(preg_replace('/\s+/', ' ', $name));
        $name = function_exists('mb_strtoupper') ? mb_strtoupper($name, 'UTF-8') : strtoupper($name);
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
        return $name !== '' ? $name : $quote['fg_code'];
    }

    // Creates the finished goods item of the quotation in SAP unless it is already there (then only the name is kept current).
    // Field values follow the SAP Item Master mapping sheet and the finished goods machine items already in SAP (e.g. SPFGMCH04195).
    private function ensure_fg_item($quote, $cookie)
    {
        $code = $quote['fg_code'];
        $name = $this->fg_item_name($quote);

        $found = $this->request('GET', "Items('" . rawurlencode($code) . "')?\$select=ItemCode,ItemName", null, $cookie);
        if (!empty($found['success'])) {
            $current = isset($found['decoded']['ItemName']) ? $found['decoded']['ItemName'] : '';
            if ($current === $name) {
                return array('success' => true, 'existing' => true, 'body' => null);
            }
            $renamed = $this->request('PATCH', "Items('" . rawurlencode($code) . "')", array('ItemName' => $name), $cookie);
            $renamed['existing'] = true;
            return $renamed;
        }

        $item = array(
            'ItemCode' => $code,
            'ItemName' => $name,
            'ItemType' => 'itItems',
            'ItemsGroupCode' => 104,              // Finish Goods
            'InventoryItem' => 'tYES',
            'SalesItem' => 'tYES',
            'PurchaseItem' => 'tYES',
            'SalesUnit' => 'NOS',
            'PurchaseUnit' => 'NOS',
            'InventoryUOM' => 'NOS',
            'ManageSerialNumbers' => 'tNO',
            'ManageBatchNumbers' => 'tYES',
            'Valid' => 'tYES',
            'Frozen' => 'tNO',
            'MaterialType' => 'mt_FinishedGoods',
            'PlanningSystem' => 'bop_MRP',
            'ProcurementMethod' => 'bom_Make',
            'GSTRelevnt' => 'tYES',
            'GSTTaxCategory' => 'gtc_Regular',
            'ChapterID' => 4                      // tariff heading 84229010 (packaging machines), as on the existing FG items
        );

        return $this->request('POST', 'Items', $item, $cookie);
    }

    private function record_item_sync($fg_code, $record_id, $name, $status, $response, $error)
    {
        $existing = $this->ci->db->select('attempt_count')->from('SAP_item_sync')->where('fg_code', $fg_code)->get()->row_array();
        $data = array('record_id' => (int) $record_id, 'item_name' => $name, 'sync_status' => $status, 'error_message' => $error,
            'response_payload' => $response, 'last_attempt_at' => date('Y-m-d H:i:s'));
        if (!empty($existing)) {
            $data['attempt_count'] = (int) $existing['attempt_count'] + 1;
            $this->ci->db->where('fg_code', $fg_code)->update('SAP_item_sync', $data);
            return;
        }
        $data['fg_code'] = $fg_code;
        $data['attempt_count'] = 1;
        $data['created_at'] = date('Y-m-d H:i:s');
        $this->ci->db->insert('SAP_item_sync', $data);
    }

    private function load_quotation($record_id)
    {
        $header = $this->ci->db->select('id, ref_no, quotation_date, customer_id, currency, validity, version, machine_name')
            ->from('quotation_customer_data')->where('id', (int) $record_id)->limit(1)->get()->row_array();
        if (empty($header)) {
            return array();
        }

        $has_fg = $this->ci->db->field_exists('fg_code', 'quotation_annexture_4');
        $line = $this->ci->db->select('description, hsn, qty, unit, price' . ($has_fg ? ', fg_code, fg_title2' : ''))->from('quotation_annexture_4')
            ->where('record_id', (int) $record_id)->where('flag', 0)->where('category_type', 0)->order_by('id', 'asc')->limit(1)->get()->row_array();
        if (empty($line)) {
            return array();
        }

        $header['fg_code'] = $has_fg && isset($line['fg_code']) ? trim((string) $line['fg_code']) : '';
        $header['fg_title2'] = $has_fg && isset($line['fg_title2']) ? trim((string) $line['fg_title2']) : '';
        $header['line'] = $line;

        return $header;
    }

    // SAP card code of the quotation's customer: the BP code mapped from the SAP BP master (SAP_bp_map), otherwise the code of a
    // customer that PMS created in SAP itself. A customer with neither is not created here: it must be mapped first, so the
    // quotation never goes to a new duplicate of a business partner that already exists in SAP.
    private function customer_card_code($customer_id)
    {
        if ($customer_id <= 0) {
            return '';
        }

        if ($this->ci->db->table_exists('SAP_bp_map')) {
            $row = $this->ci->db->select('bp_code')->from('SAP_bp_map')->where('customer_id', $customer_id)->limit(1)->get()->row_array();
            if (!empty($row['bp_code'])) {
                return trim($row['bp_code']);
            }
        }

        $row = $this->ci->db->select('sap_card_code')->from('SAP_customer_sync')
            ->where('source_type', 'marketing')->where('source_record_id', $customer_id)->where('sync_status', 'SUCCESS')
            ->where('sap_card_code IS NOT NULL', null, false)->limit(1)->get()->row_array();

        return !empty($row['sap_card_code']) ? $row['sap_card_code'] : '';
    }

    private function build_quotation_payload($quote, $card_code)
    {
        $currencies = array('1' => 'USD', '2' => 'INR', '3' => 'EUR');
        $date = !empty($quote['quotation_date']) && strtotime($quote['quotation_date']) ? date('Y-m-d', strtotime($quote['quotation_date'])) : date('Y-m-d');
        $validity = max(1, (int) $quote['validity']);
        $line = $quote['line'];

        $remarks = $quote['fg_title2'] !== '' ? $quote['fg_title2'] : trim((string) $line['description']);
        $row = array(
            'LineNum' => 0,
            'ItemCode' => $quote['fg_code'],
            'ItemDescription' => $this->null_if_empty(substr(trim(strip_tags((string) $line['description'])), 0, 100)),
            'Quantity' => max(1, (float) $line['qty']),
            'Price' => (float) $line['price'],
            'UnitPrice' => (float) $line['price']
        );
        if (trim((string) sap_quote_warehouse) !== '') {
            $row['WarehouseCode'] = trim((string) sap_quote_warehouse);
        }
        if (trim((string) sap_quote_tax_code) !== '') {
            $row['TaxCode'] = trim((string) sap_quote_tax_code);
        }

        $payload = array(
            'DocType' => 'dDocument_Items',
            'DocDate' => $date,
            'DocDueDate' => date('Y-m-d', strtotime($date . ' +' . $validity . ' days')),
            'CardCode' => $card_code,
            'NumAtCard' => $this->null_if_empty($quote['ref_no']),
            'Comments' => $this->null_if_empty(substr($remarks, 0, 254)),
            'BPL_IDAssignedToInvoice' => (int) sap_quote_branch_id,   // SAP requires an active branch (business place) on the quotation
            'DocumentLines' => array($row)
        );
        if (isset($currencies[(string) $quote['currency']])) {
            $payload['DocCurrency'] = $currencies[(string) $quote['currency']];
        }
        if (trim((string) sap_quote_sales_person_code) !== '') {
            $payload['SalesPersonCode'] = (int) sap_quote_sales_person_code;
        }

        return $payload;
    }

    // Update body: only what the PMS quotation owns (dates, customer reference number, remarks and the model line).
    private function quotation_update_payload($payload)
    {
        $update = array();
        foreach (array('DocDate', 'DocDueDate', 'NumAtCard', 'Comments', 'DocumentLines') as $key) {
            if (array_key_exists($key, $payload)) {
                $update[$key] = $payload[$key];
            }
        }

        return $update;
    }

    private function record_quote_sync($record_id, $status, $payload, $response, $error_message = null, $doc_entry = null, $doc_num = null)
    {
        $existing = $this->ci->db->select('id, attempt_count')->from('SAP_quotation_sync')->where('record_id', (int) $record_id)->get()->row_array();
        $data = array(
            'sync_status' => $status,
            'request_payload' => $payload === null ? null : json_encode($payload),
            'response_payload' => $response,
            'error_message' => $error_message,
            'last_attempt_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        );
        if ($doc_entry !== null) {
            $data['sap_doc_entry'] = $doc_entry;
        }
        if ($doc_num !== null) {
            $data['sap_doc_num'] = $doc_num;
        }

        if (!empty($existing)) {
            $data['attempt_count'] = (int) $existing['attempt_count'] + 1;
            $this->ci->db->where('id', (int) $existing['id'])->update('SAP_quotation_sync', $data);
            return;
        }

        $data['record_id'] = (int) $record_id;
        $data['attempt_count'] = 1;
        $data['created_at'] = date('Y-m-d H:i:s');
        $this->ci->db->insert('SAP_quotation_sync', $data);
    }

    private function create_business_partner($source_type, $source_record_id, $payload)
    {
        if (!$this->sync_table_ready()) {
            log_message('error', 'SAP customer sync table is missing. Run Database/sap_customer_sync_001.sql.');
            return array('success' => false, 'skipped' => true, 'message' => 'SAP sync table missing.');
        }

        if (!$this->is_configured()) {
            $this->record_sync($source_type, $source_record_id, 'SKIPPED', $payload, null, 'SAP Service Layer is not configured.');
            return array('success' => false, 'skipped' => true, 'message' => 'SAP Service Layer is not configured.');
        }

        $login = $this->login();
        if (empty($login['success'])) {
            $this->record_sync($source_type, $source_record_id, 'FAILED', $payload, isset($login['response']) ? $login['response'] : null, isset($login['message']) ? $login['message'] : 'SAP login failed.');
            return $login;
        }

        // The customer numbering series in SAP is manual (SAP no longer generates codes), so the code is supplied here:
        // the next SPMC number after the highest customer code in SAP. A code taken meanwhile is retried with the next number.
        if (empty($payload['CardCode'])) {
            $number = $this->last_customer_code_number($login['cookie']);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $payload['CardCode'] = 'SPMC' . str_pad((string) ($number + 1 + $attempt), 4, '0', STR_PAD_LEFT);
                $result = $this->request('POST', 'BusinessPartners', $payload, $login['cookie']);
                if (!empty($result['success']) || stripos((string) (isset($result['message']) ? $result['message'] : ''), 'already exist') === false) {
                    break;
                }
            }
        } else {
            $result = $this->request('POST', 'BusinessPartners', $payload, $login['cookie']);
        }
        $status = !empty($result['success']) ? 'SUCCESS' : 'FAILED';
        $sap_card_code = null;

        if (!empty($result['decoded']) && is_array($result['decoded']) && !empty($result['decoded']['CardCode'])) {
            $sap_card_code = $result['decoded']['CardCode'];
        }

        $this->record_sync(
            $source_type,
            $source_record_id,
            $status,
            $payload,
            isset($result['body']) ? $result['body'] : null,
            !empty($result['success']) ? null : (isset($result['message']) ? $result['message'] : 'SAP customer create failed.'),
            $sap_card_code
        );

        return $result;
    }

    private function build_marketing_payload($row)
    {
        $country_code = $this->find_sap_country_code(isset($row['country_name']) ? $row['country_name'] : '');
        $state_code = $this->find_sap_state_code(isset($row['state_name']) ? $row['state_name'] : '', $country_code);
        $gst = trim((string) (isset($row['gst']) ? $row['gst'] : ''));
        $pan = trim((string) (isset($row['pan']) ? $row['pan'] : ''));
        if ($pan === '' && strlen($gst) >= 12) {
            $pan = substr($gst, 2, 10);
        }

        $bill_state_code = $state_code;
        if (!empty($row['bill_state']) && (int) $row['bill_state'] !== (int) $row['state']) {
            $bill_state_code = $this->find_sap_state_code_by_id((int) $row['bill_state'], $country_code);
        }

        $ship_state_code = $state_code;
        if (!empty($row['ship_state']) && (int) $row['ship_state'] !== (int) $row['state']) {
            $ship_state_code = $this->find_sap_state_code_by_id((int) $row['ship_state'], $country_code);
        }

        return array(
            'Series' => (int) sap_customer_series,
            'CardCode' => null,
            'CardName' => $this->card_name(isset($row['company_name']) ? $row['company_name'] : ''),
            'CardType' => 'cCustomer',
            'GroupCode' => (int) sap_customer_group_code,
            'Phone1' => $this->null_if_empty(isset($row['contact_no']) ? $row['contact_no'] : ''),
            'Phone2' => $this->null_if_empty(isset($row['alt_contact']) ? $row['alt_contact'] : ''),
            'Fax' => null,
            'ContactPerson' => $this->contact_name(isset($row['customer_name']) ? $row['customer_name'] : ''),
            'EmailAddress' => $this->null_if_empty(isset($row['email']) ? $row['email'] : ''),
            'PayTermsGrpCode' => $this->int_or_null(sap_customer_pay_terms_group_code),
            'CreditLimit' => $this->float_or_null(isset($row['credit_limit']) ? $row['credit_limit'] : null),
            'MaxCommitment' => null,
            'FreeText' => $this->null_if_empty(isset($row['address']) ? $row['address'] : ''),
            'SalesPersonCode' => (int) sap_customer_sales_person_code,
            'Currency' => sap_customer_currency,
            'CardForeignName' => null,
            'CurrentAccountBalance' => null,
            'DebitorAccount' => $this->null_if_empty(sap_customer_debitor_account),
            'Valid' => 'tYES',
            'BPAddresses' => array(
                $this->build_address_payload($row, 'bo_BillTo', $country_code, $bill_state_code, $gst, 'bill_'),
                $this->build_address_payload($row, 'bo_ShipTo', $country_code, $ship_state_code, $gst, 'ship_')
            ),
            'ContactEmployees' => $this->build_contact_employees(
                isset($row['customer_name']) ? $row['customer_name'] : '',
                isset($row['contact_no']) ? $row['contact_no'] : '',
                isset($row['email']) ? $row['email'] : ''
            ),
            'BPBankAccounts' => array(),
            'BPFiscalTaxIDCollection' => $pan !== '' ? array(array('TaxId0' => $pan, 'AddrType' => 'bo_BillTo')) : array()
        );
    }

    private function build_spares_payload($row)
    {
        $country_code = $this->find_sap_country_code(isset($row['country_name']) ? $row['country_name'] : '');
        $state_code = $this->find_sap_state_code(isset($row['state_name']) ? $row['state_name'] : '', $country_code);
        $tax_number = trim((string) (isset($row['tax_number']) ? $row['tax_number'] : ''));
        $pan = strlen($tax_number) >= 12 ? substr($tax_number, 2, 10) : '';

        $base = array(
            'company_name' => isset($row['company_name']) ? $row['company_name'] : '',
            'address' => isset($row['address']) ? $row['address'] : '',
            'city' => '',
            'pincode' => '',
            'contact_no' => isset($row['contact_person_no']) ? $row['contact_person_no'] : '',
            'alt_contact' => isset($row['alternate_contact_no']) ? $row['alternate_contact_no'] : '',
            'customer_name' => isset($row['contact_person']) ? $row['contact_person'] : '',
            'email' => isset($row['email']) ? $row['email'] : ''
        );

        return array(
            'Series' => (int) sap_customer_series,
            'CardCode' => null,
            'CardName' => $this->card_name($base['company_name']),
            'CardType' => 'cCustomer',
            'GroupCode' => (int) sap_customer_group_code,
            'Phone1' => $this->null_if_empty($base['contact_no']),
            'Phone2' => $this->null_if_empty($base['alt_contact']),
            'Fax' => null,
            'ContactPerson' => $this->contact_name($base['customer_name']),
            'EmailAddress' => $this->null_if_empty($base['email']),
            'PayTermsGrpCode' => $this->int_or_null(sap_customer_pay_terms_group_code),
            'CreditLimit' => null,
            'MaxCommitment' => null,
            'FreeText' => $this->null_if_empty($base['address']),
            'SalesPersonCode' => (int) sap_customer_sales_person_code,
            'Currency' => sap_customer_currency,
            'CardForeignName' => null,
            'CurrentAccountBalance' => null,
            'DebitorAccount' => $this->null_if_empty(sap_customer_debitor_account),
            'Valid' => 'tYES',
            'BPAddresses' => array(
                $this->build_simple_address_payload($base, 'bo_BillTo', $country_code, $tax_number, $state_code),
                $this->build_simple_address_payload($base, 'bo_ShipTo', $country_code, $tax_number, $state_code)
            ),
            'ContactEmployees' => $this->build_contact_employees($base['customer_name'], $base['contact_no'], $base['email']),
            'BPBankAccounts' => array(),
            'BPFiscalTaxIDCollection' => $pan !== '' ? array(array('TaxId0' => $pan, 'AddrType' => 'bo_BillTo')) : array()
        );
    }

    private function build_address_payload($row, $address_type, $country_code, $state_code, $gst, $prefix)
    {
        $address = isset($row[$prefix . 'address']) && trim((string) $row[$prefix . 'address']) !== ''
            ? $row[$prefix . 'address']
            : (isset($row['address']) ? $row['address'] : '');
        $city = isset($row[$prefix . 'city']) && trim((string) $row[$prefix . 'city']) !== ''
            ? $row[$prefix . 'city']
            : (isset($row['city']) ? $row['city'] : '');
        $pincode = isset($row[$prefix . 'pincode']) && trim((string) $row[$prefix . 'pincode']) !== ''
            ? $row[$prefix . 'pincode']
            : (isset($row['pincode']) ? $row['pincode'] : '');

        return array(
            'AddressName' => $this->null_if_empty($city) ?: 'PRIMARY',
            'Street' => $this->null_if_empty($address),
            'Block' => null,
            'ZipCode' => $this->null_if_empty($pincode),
            'City' => $this->null_if_empty($city),
            'Country' => $this->null_if_empty($country_code),
            'State' => $this->null_if_empty($state_code),
            'BuildingFloorRoom' => null,
            'AddressType' => $address_type,
            'StreetNo' => null,
            'BPCode' => null,
            'RowNum' => null,
            'GlobalLocationNumber' => null,
            'GSTIN' => $this->null_if_empty($gst),
            'GstType' => $gst !== '' ? 'gstRegularTDSISD' : null
        );
    }

    private function build_simple_address_payload($row, $address_type, $country_code, $gst, $state_code = '')
    {
        return array(
            'AddressName' => 'PRIMARY',
            'Street' => $this->null_if_empty(isset($row['address']) ? $row['address'] : ''),
            'Block' => null,
            'ZipCode' => null,
            'City' => null,
            'Country' => $this->null_if_empty($country_code),
            'State' => $this->null_if_empty($state_code),
            'BuildingFloorRoom' => null,
            'AddressType' => $address_type,
            'StreetNo' => null,
            'BPCode' => null,
            'RowNum' => null,
            'GlobalLocationNumber' => null,
            'GSTIN' => $this->null_if_empty($gst),
            'GstType' => $gst !== '' ? 'gstRegularTDSISD' : null
        );
    }

    // Number part of the highest customer code (SPMC####) in SAP; 0 when it cannot be read.
    private function last_customer_code_number($cookie)
    {
        $result = $this->request('GET', "BusinessPartners?\$select=CardCode&\$filter=startswith(CardCode,'SPMC')&\$orderby=CardCode%20desc&\$top=1", null, $cookie);
        if (!empty($result['success']) && !empty($result['decoded']['value'][0]['CardCode'])) {
            return (int) preg_replace('/[^0-9]/', '', $result['decoded']['value'][0]['CardCode']);
        }

        return 0;
    }

    private function login()
    {
        $payload = array(
            'CompanyDB' => sap_company_db,
            'UserName' => sap_username,
            'Password' => sap_password
        );

        $result = $this->request('POST', 'Login', $payload);
        if (empty($result['success'])) {
            return $result;
        }

        $session_id = '';
        if (!empty($result['decoded']['SessionId'])) {
            $session_id = $result['decoded']['SessionId'];
        }

        if ($session_id === '') {
            return array('success' => false, 'message' => 'SAP login response did not include SessionId.', 'response' => isset($result['body']) ? $result['body'] : null);
        }

        $cookie = 'B1SESSION=' . $session_id;
        if (!empty($result['route_id'])) {
            $cookie .= '; ROUTEID=' . $result['route_id'];
        }

        return array('success' => true, 'cookie' => $cookie);
    }

    private function request($method, $endpoint, $payload = null, $cookie = '')
    {
        $base_url = rtrim(sap_service_layer_base_url, '/');
        $url = $base_url . '/' . ltrim($endpoint, '/');
        $headers = array('Content-Type: application/json', 'Accept: application/json');
        if ($cookie !== '') {
            $headers[] = 'Cookie: ' . $cookie;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, sap_ssl_verify ? 1 : 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, sap_ssl_verify ? 2 : 0);

        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }

        $raw = curl_exec($ch);
        $curl_error = curl_error($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($raw === false) {
            return array('success' => false, 'message' => $curl_error !== '' ? $curl_error : 'SAP request failed.');
        }

        $header = substr($raw, 0, $header_size);
        $body = substr($raw, $header_size);
        $decoded = json_decode($body, true);
        $success = $http_code >= 200 && $http_code < 300;
        $message = $success ? 'OK' : $this->extract_error_message($decoded, $body, $http_code);

        return array(
            'success' => $success,
            'http_code' => $http_code,
            'body' => $body,
            'decoded' => is_array($decoded) ? $decoded : null,
            'route_id' => $this->extract_route_id($header),
            'message' => $message
        );
    }

    private function record_sync($source_type, $source_record_id, $status, $payload, $response, $error_message = null, $sap_card_code = null)
    {
        if (!$this->sync_table_ready()) {
            return;
        }

        $existing = $this->ci->db
            ->select('id, attempt_count')
            ->from('SAP_customer_sync')
            ->where('source_type', $source_type)
            ->where('source_record_id', (int) $source_record_id)
            ->get()
            ->row_array();

        $data = array(
            'sap_card_code' => $sap_card_code,
            'sync_status' => $status,
            'request_payload' => json_encode($payload),
            'response_payload' => $response,
            'error_message' => $error_message,
            'last_attempt_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        );

        if (!empty($existing)) {
            $data['attempt_count'] = (int) $existing['attempt_count'] + 1;
            $this->ci->db->where('id', (int) $existing['id'])->update('SAP_customer_sync', $data);
            return;
        }

        $data['source_type'] = $source_type;
        $data['source_record_id'] = (int) $source_record_id;
        $data['attempt_count'] = 1;
        $data['created_at'] = date('Y-m-d H:i:s');
        $this->ci->db->insert('SAP_customer_sync', $data);
    }

    private function already_synced($source_type, $source_record_id)
    {
        if (!$this->sync_table_ready()) {
            return false;
        }

        return $this->ci->db
            ->from('SAP_customer_sync')
            ->where('source_type', $source_type)
            ->where('source_record_id', (int) $source_record_id)
            ->where('sync_status', 'SUCCESS')
            ->where('sap_card_code IS NOT NULL', null, false)
            ->count_all_results() > 0;
    }

    private function sync_table_ready()
    {
        return $this->ci->db->table_exists('SAP_customer_sync');
    }

    private function is_configured()
    {
        return trim((string) sap_service_layer_base_url) !== ''
            && trim((string) sap_company_db) !== ''
            && trim((string) sap_username) !== ''
            && trim((string) sap_password) !== '';
    }

    private function find_sap_country_code($country_name)
    {
        $country_name = trim((string) $country_name);
        if ($country_name === '' || !$this->ci->db->table_exists('SAP_countries')) {
            return '';
        }

        $row = $this->ci->db
            ->select('sap_code')
            ->from('SAP_countries')
            ->where('LOWER(country_name) =', strtolower($country_name))
            ->get()
            ->row_array();

        if (!empty($row['sap_code'])) {
            return $row['sap_code'];
        }

        $target = $this->normalise_lookup_name($country_name);
        foreach ($this->ci->db->select('sap_code, country_name')->from('SAP_countries')->get()->result_array() as $candidate) {
            if ($this->normalise_lookup_name($candidate['country_name']) === $target) {
                return $candidate['sap_code'];
            }
        }

        return '';
    }

    private function find_sap_state_code_by_id($state_id, $country_code)
    {
        $row = $this->ci->db
            ->select('state_name')
            ->from('states')
            ->where('state_id', (int) $state_id)
            ->get()
            ->row_array();

        return !empty($row['state_name']) ? $this->find_sap_state_code($row['state_name'], $country_code) : '';
    }

    private function find_sap_state_code($state_name, $country_code)
    {
        $state_name = trim((string) $state_name);
        $country_code = trim((string) $country_code);
        if ($state_name === '' || !$this->ci->db->table_exists('SAP_States')) {
            return '';
        }

        $this->ci->db->select('sap_code')->from('SAP_States')->where('LOWER(state_name) =', strtolower($state_name));
        if ($country_code !== '') {
            $this->ci->db->where('country_code', $country_code);
        }

        $row = $this->ci->db->get()->row_array();
        if (!empty($row['sap_code'])) {
            return $row['sap_code'];
        }

        $target = $this->normalise_lookup_name($state_name);
        $this->ci->db->select('sap_code, state_name')->from('SAP_States');
        if ($country_code !== '') {
            $this->ci->db->where('country_code', $country_code);
        }

        foreach ($this->ci->db->get()->result_array() as $candidate) {
            if ($this->normalise_lookup_name($candidate['state_name']) === $target) {
                return $candidate['sap_code'];
            }
        }

        return '';
    }

    // Spelling differences between PMS and SAP master data (compared after normalise_lookup_name strips case/spaces/punctuation).
    private $lookup_aliases = array(
        'chhattisgarh' => 'chattisgarh',
        'lakshadweep' => 'lakshwadeep',
        'meghalaya' => 'meghlaya',
        'pondicherry' => 'puducherry'
    );

    private function normalise_lookup_name($value)
    {
        $key = preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string) $value)));
        return isset($this->lookup_aliases[$key]) ? $this->lookup_aliases[$key] : $key;
    }

    /**
     * States to offer on forms: the SAP-matched states when SAP has states for the country, otherwise all PMS states
     * for it (saved in PMS only, since SAP has no state codes for that country).
     */
    public function states_for_country($country_id)
    {
        $rows = $this->sap_states_for_country($country_id);
        if (!empty($rows)) {
            return $rows;
        }

        return $this->ci->db->select('state_id, state_name')->from('states')
            ->where('country_id', (int) $country_id)->order_by('state_name', 'asc')->get()->result_array();
    }

    /**
     * PMS states of a country that exist in SAP (SAP_States), as state_id/state_name rows.
     * Forms use this so only states SAP will accept can be picked; empty when SAP has no states for the country.
     */
    public function sap_states_for_country($country_id)
    {
        $country_id = (int) $country_id;
        if ($country_id <= 0 || !$this->ci->db->table_exists('SAP_States')) {
            return array();
        }

        $country = $this->ci->db->select('country_name')->from('countries')->where('country_id', $country_id)->get()->row_array();
        $country_code = $this->find_sap_country_code(isset($country['country_name']) ? $country['country_name'] : '');
        if ($country_code === '') {
            return array();
        }

        $rows = $this->ci->db->select('state_id, state_name')->from('states')
            ->where('country_id', $country_id)->order_by('state_name', 'asc')->get()->result_array();

        $out = array();
        foreach ($rows as $row) {
            if ($this->find_sap_state_code($row['state_name'], $country_code) !== '') {
                $out[] = $row;
            }
        }

        return $out;
    }

    // SAP requires the default contact person (ContactPerson) to exist in ContactEmployees; names are limited to 50 chars.
    private function contact_name($name)
    {
        $name = trim((string) $name);
        if ($name === '' || $name === '-') {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr($name, 0, 50) : substr($name, 0, 50);
    }

    private function build_contact_employees($name, $phone, $email)
    {
        $name = $this->contact_name($name);
        if ($name === null) {
            return array();
        }

        $email = trim((string) $email);
        $phone = trim((string) $phone);

        return array(array(
            'Name' => $name,
            'Phone1' => ($phone !== '' && $phone !== '-') ? $phone : null,
            'E_Mail' => strpos($email, '@') !== false ? $email : null
        ));
    }

    // Customer names always go to SAP in capitals (SAP business partner names are kept in uppercase), trimmed to SAP's 100 characters.
    private function card_name($value)
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $value));
        if ($name === '') {
            return null;
        }
        $name = function_exists('mb_strtoupper') ? mb_strtoupper($name, 'UTF-8') : strtoupper($name);

        return function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
    }

    private function null_if_empty($value)
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function int_or_null($value)
    {
        $value = trim((string) $value);
        return $value === '' ? null : (int) $value;
    }

    private function float_or_null($value)
    {
        $value = trim((string) $value);
        return $value === '' ? null : (float) $value;
    }

    private function extract_error_message($decoded, $body, $http_code)
    {
        if (is_array($decoded) && !empty($decoded['error']['message']['value'])) {
            return $decoded['error']['message']['value'];
        }

        if (is_array($decoded) && !empty($decoded['error']['message'])) {
            return is_array($decoded['error']['message']) ? json_encode($decoded['error']['message']) : $decoded['error']['message'];
        }

        return 'SAP request failed with HTTP ' . $http_code . ($body !== '' ? ': ' . substr($body, 0, 500) : '.');
    }

    private function extract_route_id($header)
    {
        if (preg_match('/ROUTEID=([^;\\s]+)/', $header, $match)) {
            return $match[1];
        }

        return '';
    }
}
