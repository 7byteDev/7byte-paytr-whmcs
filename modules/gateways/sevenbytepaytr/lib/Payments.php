<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/PayTR.php';

function sevenbytepaytr_invoice($invoiceId)
{
    $result = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
    if (!is_array($result) || $result['result'] !== 'success') { throw new RuntimeException('Invoice could not be loaded'); }
    $data = isset($result['invoice']) && is_array($result['invoice']) ? $result['invoice'] : $result;
    if (empty($data['userid']) || empty($data['balance']) || sevenbytepaytr_cents($data['balance']) <= 0) { throw new RuntimeException('Invoice has no outstanding balance'); }
    $currency = isset($data['currencycode']) ? strtoupper($data['currencycode']) : '';
    if (!in_array($currency, array('TRY', 'USD', 'EUR', 'GBP'), true)) { throw new RuntimeException('This invoice currency is not supported by this module'); }
    return array('id' => (int) $invoiceId, 'client_id' => (int) $data['userid'], 'amount' => sevenbytepaytr_money($data['balance']), 'currency' => $currency, 'data' => $data);
}

function sevenbytepaytr_money($value)
{
    $string = trim((string) $value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $string)) { throw new RuntimeException('Invalid monetary amount'); }
    $parts = explode('.', $string, 2); $fraction = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';
    $whole = ltrim($parts[0], '0');
    return ($whole === '' ? '0' : $whole) . '.' . $fraction;
}

function sevenbytepaytr_cents($value)
{
    $parts = explode('.', sevenbytepaytr_money($value));
    return ((int) $parts[0] * 100) + (int) $parts[1];
}

function sevenbytepaytr_public_origin()
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $url = (string) $capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    if (!preg_match('~^https://[^/]+(?:/[^?#]*)?$~i', $url)) { throw new RuntimeException('WHMCS System URL must be configured with HTTPS'); }
    return rtrim($url, '/');
}

function sevenbytepaytr_origin_path()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', $_SERVER['SCRIPT_NAME']) : '';
    $needle = '/modules/gateways/sevenbytepaytr/'; $pos = strpos($script, $needle);
    if ($pos === false) { throw new RuntimeException('Unable to determine WHMCS installation path'); }
    return substr($script, 0, $pos);
}

function sevenbytepaytr_environment()
{
    $test = sevenbytepaytr_setting('test_mode', '1') === '1';
    $liveEnabled = sevenbytepaytr_setting('live_enabled', '0') === '1';
    if ($test) { return 'test'; }
    if ($liveEnabled) { return 'live'; }
    throw new RuntimeException('Live payments are disabled. An administrator must explicitly enable the live environment.');
}

/** WHMCS currency code -> PayTR currency value (Turkish Lira is "TL" at PayTR). */
function sevenbytepaytr_currency($whmcs)
{
    $whmcs = strtoupper((string) $whmcs);
    return $whmcs === 'TRY' ? 'TL' : $whmcs;
}

/** Returns ['no_installment'=>'0|1','max_installment'=>'0..12']. Installments are offered for TRY only. */
function sevenbytepaytr_installments($currency = 'TRY')
{
    if (strtoupper((string) $currency) !== 'TRY') { return array('no_installment' => '1', 'max_installment' => '0'); }
    $allow = sevenbytepaytr_setting('installments_enabled', '0') === '1';
    if (!$allow) { return array('no_installment' => '1', 'max_installment' => '0'); }
    $max = (int) sevenbytepaytr_setting('max_installment', '0');
    if (!in_array($max, array(0, 2, 3, 6, 9, 12), true)) { $max = 0; }
    return array('no_installment' => '0', 'max_installment' => (string) $max);
}

function sevenbytepaytr_initialize_attempt(array $invoice)
{
    $env = sevenbytepaytr_environment();
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaytr_table('attempts');
    $oid = 'whmcs' . $invoice['id'] . bin2hex(random_bytes(10));
    $capsule::connection()->transaction(function () use ($capsule, $invoice, $table, $oid, $env) {
        $invoiceRow = $capsule::table('tblinvoices')->where('id', $invoice['id'])->lockForUpdate()->first();
        if (!$invoiceRow) { throw new RuntimeException('Invoice no longer exists'); }
        $open = $capsule::table($table)->where('invoice_id', $invoice['id'])->whereIn('status', array('initializing', 'pending_payment', 'reconciliation_required'))->lockForUpdate()->first();
        if ($open) { throw new RuntimeException('An earlier payment attempt is still open or requires reconciliation. Do not start another charge until its result is resolved.'); }
        $capsule::table($table)->insert(array('invoice_id' => $invoice['id'], 'client_id' => $invoice['client_id'], 'merchant_oid' => $oid, 'environment' => $env, 'currency' => $invoice['currency'], 'expected_amount' => $invoice['amount'], 'status' => 'initializing', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
    });

    $clientResult = localAPI('GetClientsDetails', array('clientid' => $invoice['client_id'], 'stats' => false));
    if (!is_array($clientResult) || (isset($clientResult['result']) && $clientResult['result'] !== 'success')) { throw new RuntimeException('Client billing details could not be loaded'); }
    $client = isset($clientResult['client']) && is_array($clientResult['client']) ? $clientResult['client'] : $clientResult;
    $name = trim((isset($client['firstname']) ? $client['firstname'] : '') . ' ' . (isset($client['lastname']) ? $client['lastname'] : ''));
    $address = trim((isset($client['address1']) ? $client['address1'] : '') . ' ' . (isset($client['address2']) ? $client['address2'] : '') . ', ' . (isset($client['city']) ? $client['city'] : '') . ' ' . (isset($client['country']) ? $client['country'] : ''));
    $phone = isset($client['phonenumber']) ? trim($client['phonenumber']) : '';
    $email = isset($client['email']) ? trim($client['email']) : '';
    if ($name === '' || $email === '' || $phone === '' || trim($address, ' ,') === '') { throw new RuntimeException('Complete your name, email, phone, and billing address in your client profile before paying'); }

    $inst = sevenbytepaytr_installments($invoice['currency']);
    $test = $env === 'test' ? '1' : '0';
    $origin = sevenbytepaytr_public_origin() . sevenbytepaytr_origin_path();
    $returnUrl = $origin . '/viewinvoice.php?id=' . $invoice['id'];
    $basket = base64_encode(json_encode(array(array('WHMCS Invoice ' . $invoice['id'], sevenbytepaytr_money($invoice['amount']), 1))));
    $fields = array(
        'user_ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        'merchant_oid' => $oid, 'email' => $email,
        'payment_amount' => (string) sevenbytepaytr_cents($invoice['amount']),
        'user_basket' => $basket, 'no_installment' => $inst['no_installment'], 'max_installment' => $inst['max_installment'],
        'currency' => sevenbytepaytr_currency($invoice['currency']), 'test_mode' => $test,
        'user_name' => $name, 'user_address' => $address, 'user_phone' => $phone,
        'merchant_ok_url' => $returnUrl, 'merchant_fail_url' => $returnUrl,
        'timeout_limit' => '30', 'debug_on' => $test, 'lang' => 'tr',
    );
    try {
        $token = sevenbytepaytr_api()->getToken($fields);
    } catch (Throwable $e) {
        $capsule::table($table)->where('merchant_oid', $oid)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s')));
        throw $e;
    }
    $capsule::table($table)->where('merchant_oid', $oid)->update(array('status' => 'pending_payment', 'token' => $token, 'updated_at' => date('Y-m-d H:i:s')));
    return array('token' => $token, 'iframe' => SevenbytePaytrApi::iframeUrl($token));
}

/**
 * Server-to-server notification handler. Returns a status string for every handled
 * notification (the caller then echoes exactly "OK"); it throws ONLY when the
 * notification must NOT be acknowledged (bad hash, unknown order) so PayTR retries.
 * Only merchant_oid, status and total_amount are covered by the hash; the invoice is
 * always credited with the amount this module itself initiated (stored expected_amount).
 */
function sevenbytepaytr_handle_notification(array $post)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaytr_table('attempts');
    $api = sevenbytepaytr_api();
    if (!$api->verifyNotification($post)) { throw new RuntimeException('PayTR notification hash validation failed'); }
    $oid = (string) $post['merchant_oid'];
    $attempt = $capsule::table($table)->where('merchant_oid', $oid)->first();
    if (!$attempt) { throw new RuntimeException('Unknown PayTR order reference'); }
    if ($attempt->status === 'paid') { return 'paid'; }
    if ((string) $post['status'] !== 'success') {
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'safe_result' => sevenbytepaytr_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
        return 'failed';
    }
    $transactionTable = sevenbytepaytr_table('transactions');
    $total = sevenbytepaytr_money(((int) $post['total_amount']) / 100);
    $paymentType = isset($post['payment_type']) ? substr((string) $post['payment_type'], 0, 16) : null;
    $installment = isset($post['installment_count']) ? (int) $post['installment_count'] : 1;
    $invoice = sevenbytepaytr_invoice($attempt->invoice_id);
    if ($invoice['client_id'] !== (int) $attempt->client_id || $invoice['currency'] !== (string) $attempt->currency || sevenbytepaytr_cents($invoice['amount']) !== sevenbytepaytr_cents($attempt->expected_amount)) {
        $capsule::table($transactionTable)->insertOrIgnore(array('attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id, 'merchant_oid' => $oid, 'environment' => $attempt->environment, 'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $total, 'payment_type' => $paymentType, 'installment' => $installment, 'status' => 'reconciliation_required', 'safe_result' => sevenbytepaytr_safe_json($post), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'total_amount' => $total, 'safe_result' => sevenbytepaytr_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
        return 'reconciliation_required';
    }
    $capsule::connection()->transaction(function () use ($capsule, $table, $transactionTable, $attempt, $post, $oid, $total, $paymentType, $installment) {
        $locked = $capsule::table($table)->where('id', $attempt->id)->lockForUpdate()->first();
        if ($locked->status === 'paid') { return; }
        if ($capsule::table($transactionTable)->where('merchant_oid', $oid)->exists()) { return; }
        $rates = json_decode(sevenbytepaytr_setting('commission_rates', '{}'), true);
        $rate = is_array($rates) && isset($rates[$installment]) ? (float) $rates[$installment] : 0;
        $estimatedCommission = number_format(round(((float) $attempt->expected_amount * $rate) / 100, 2), 2, '.', '');
        $capsule::table($transactionTable)->insert(array('attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id, 'merchant_oid' => $oid, 'environment' => $attempt->environment, 'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $total, 'merchant_commission' => $estimatedCommission, 'payment_type' => $paymentType, 'installment' => $installment, 'status' => 'processing', 'safe_result' => sevenbytepaytr_safe_json($post), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        checkCbInvoiceID((int) $attempt->invoice_id, 'sevenbytepaytr');
        checkCbTransID($oid);
        addInvoicePayment((int) $attempt->invoice_id, $oid, (string) $attempt->expected_amount, 0, 'sevenbytepaytr');
        $capsule::table($transactionTable)->where('merchant_oid', $oid)->update(array('status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'paid', 'total_amount' => $total, 'payment_type' => $paymentType, 'installment' => $installment, 'safe_result' => sevenbytepaytr_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
    });
    return 'paid';
}

function sevenbytepaytr_safe_json(array $data)
{
    unset($data['hash']);
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
