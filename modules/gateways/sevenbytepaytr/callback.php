<?php
require_once __DIR__ . '/lib/Support.php';
function sevenbytepaytr_notify_main()
{
    sevenbytepaytr_bootstrap(); require_once __DIR__ . '/lib/Payments.php'; sevenbytepaytr_install_schema();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed'); }
    try {
        $status = sevenbytepaytr_handle_notification($_POST);
        if (function_exists('logTransaction')) {
            logTransaction('sevenbytepaytr', array('merchant_oid' => isset($_POST['merchant_oid']) ? $_POST['merchant_oid'] : '', 'status' => isset($_POST['status']) ? $_POST['status'] : '', 'result' => $status), $status);
        }
        header('Content-Type: text/plain'); echo 'OK'; // PayTR requires the literal "OK" to stop re-notifying
    } catch (Throwable $e) {
        // bad hash or unknown order: do NOT acknowledge so PayTR retries
        http_response_code(400);
        if (function_exists('logActivity')) { logActivity('PayTR notification not acknowledged: ' . $e->getMessage()); }
        header('Content-Type: text/plain'); echo 'NOTOK';
    }
}
sevenbytepaytr_notify_main();
