<?php
/**
 * PayTR Payment Module v1.0
 * Copyright (c) 7byte.dev
 */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

function sevenbytepaytr_MetaData()
{
    return array('DisplayName' => 'PayTR Payment Module v1.0', 'APIVersion' => '1.1');
}

function sevenbytepaytr_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'Pay with PayTR'),
        'instructions' => array('Type' => 'textarea', 'FriendlyName' => 'Customer instructions', 'Description' => 'Optional localized instructions shown on the invoice.'),
    );
}

function sevenbytepaytr_link($params)
{
    $root = dirname(__FILE__) . '/sevenbytepaytr/';
    require_once $root . 'lib/Support.php';
    $url = sevenbytepaytr_module_url($params, 'checkout.php');
    $label = htmlspecialchars(sevenbytepaytr_text('pay', $params), ENT_QUOTES, 'UTF-8');
    $invoice = (int) $params['invoiceid'];
    $token = hash_hmac('sha256', $invoice . '|' . (int) $params['clientdetails']['userid'], sevenbytepaytr_local_key());
    return '<form method="post" action="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="invoiceid" value="' . $invoice . '"><input type="hidden" name="guard" value="' . $token . '"><button class="btn btn-primary" type="submit">' . $label . '</button></form>';
}

/** Native WHMCS refund action -> PayTR iade (refund) API. */
function sevenbytepaytr_refund($params)
{
    require_once dirname(__FILE__) . '/sevenbytepaytr/lib/Payments.php';
    try {
        $capsule = 'WHMCS\\Database\\Capsule';
        $row = $capsule::table(sevenbytepaytr_table('transactions'))->where('merchant_oid', (string) $params['transid'])->first();
        if (!$row || !in_array($row->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Original payment was not found or is not refundable'); }
        if ((string) $row->currency !== strtoupper((string) $params['currency'])) { throw new RuntimeException('Refund currency does not match the original payment'); }
        $ledgerAmount = sevenbytepaytr_money($params['amount']);
        if (sevenbytepaytr_cents($ledgerAmount) <= 0 || sevenbytepaytr_cents($ledgerAmount) > sevenbytepaytr_cents($row->invoice_amount)) { throw new RuntimeException('Refund amount must be positive and within the original invoice payment'); }
        $providerAmount = sevenbytepaytr_provider_refund_amount($ledgerAmount, $row);
        $ref = bin2hex(random_bytes(20));
        $capsule::connection()->transaction(function () use ($capsule, $row, $ref, $providerAmount, $ledgerAmount) {
            $locked = $capsule::table(sevenbytepaytr_table('transactions'))->where('id', $row->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Payment is no longer refundable'); }
            $reserved = sevenbytepaytr_cents($capsule::table(sevenbytepaytr_table('reversals'))->where('transaction_row_id', $row->id)->whereNotIn('status', array('failed'))->sum('ledger_amount'));
            if (sevenbytepaytr_cents($ledgerAmount) > sevenbytepaytr_cents($locked->invoice_amount) - $reserved) { throw new RuntimeException('Refund exceeds the remaining WHMCS refundable balance'); }
            $capsule::table(sevenbytepaytr_table('reversals'))->insert(array('request_ref' => $ref, 'transaction_row_id' => $row->id, 'merchant_oid' => $row->merchant_oid, 'operation' => 'refund', 'amount' => $providerAmount, 'ledger_amount' => $ledgerAmount, 'currency' => $row->currency, 'status' => 'processing', 'admin_id' => isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : null, 'reason' => 'Native WHMCS refund action', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        });
        $result = sevenbytepaytr_api()->refund($row->merchant_oid, $providerAmount, $ref);
        if (!isset($result['status']) || $result['status'] !== 'success') { throw new RuntimeException('PayTR refund failed: ' . (isset($result['err_msg']) ? strip_tags((string) $result['err_msg']) : 'provider rejected the refund')); }
        $capsule::table(sevenbytepaytr_table('reversals'))->where('request_ref', $ref)->update(array('status' => 'complete', 'provider_reference' => isset($result['reference_no']) ? $result['reference_no'] : null, 'safe_result' => json_encode($result), 'updated_at' => date('Y-m-d H:i:s')));
        $refunded = sevenbytepaytr_cents($capsule::table(sevenbytepaytr_table('reversals'))->where('transaction_row_id', $row->id)->where('status', 'complete')->sum('ledger_amount'));
        $status = $refunded >= sevenbytepaytr_cents($row->invoice_amount) ? 'refunded' : 'partially_refunded';
        $capsule::table(sevenbytepaytr_table('transactions'))->where('id', $row->id)->update(array('status' => $status, 'updated_at' => date('Y-m-d H:i:s')));
        return array('status' => 'success', 'transid' => isset($result['reference_no']) ? $result['reference_no'] : $ref, 'fees' => '0.00', 'rawdata' => array('merchantOid' => $row->merchant_oid, 'providerRefund' => $providerAmount, 'whmcsLedgerRefund' => $ledgerAmount, 'currency' => $row->currency, 'reference' => $ref));
    } catch (Throwable $e) {
        if (isset($ref)) { $capsule::table(sevenbytepaytr_table('reversals'))->where('request_ref', $ref)->where('status', 'processing')->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); }
        return array('status' => 'error', 'rawdata' => array('message' => $e->getMessage()));
    }
}

/** Map a WHMCS ledger refund to the provider amount, scaling by any installment surcharge collected. */
function sevenbytepaytr_provider_refund_amount($ledgerAmount, $transaction)
{
    $invoice = sevenbytepaytr_cents($transaction->invoice_amount);
    if ($invoice <= 0) { throw new RuntimeException('Original invoice amount is invalid'); }
    $total = $transaction->total_amount !== null ? sevenbytepaytr_cents($transaction->total_amount) : $invoice;
    if ($total === $invoice) { return sevenbytepaytr_money($ledgerAmount); }
    $product = sevenbytepaytr_cents($ledgerAmount) * $total;
    $whole = intdiv($product, $invoice); if (($product % $invoice) * 2 >= $invoice) { $whole++; }
    return number_format($whole / 100, 2, '.', '');
}
