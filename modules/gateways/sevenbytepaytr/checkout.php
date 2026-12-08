<?php
require_once __DIR__ . '/lib/Support.php';
try {
    sevenbytepaytr_bootstrap();
    require_once __DIR__ . '/lib/Payments.php';
    sevenbytepaytr_install_schema();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed'); }
    $invoiceId = isset($_POST['invoiceid']) ? (int) $_POST['invoiceid'] : 0;
    $invoice = sevenbytepaytr_invoice($invoiceId);
    $guard = hash_hmac('sha256', $invoiceId . '|' . $invoice['client_id'], sevenbytepaytr_local_key());
    if (empty($_POST['guard']) || !hash_equals($guard, (string) $_POST['guard'])) { http_response_code(403); exit('Invalid checkout request'); }
    if (empty($_SESSION['uid']) || (int) $_SESSION['uid'] !== $invoice['client_id']) { http_response_code(403); exit('Please sign in as the invoice owner to continue'); }
    $result = sevenbytepaytr_initialize_attempt($invoice);
    $src = htmlspecialchars(SevenbytePaytrApi::iframeUrl($result['token']), ENT_QUOTES, 'UTF-8');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PayTR</title>'
       . '<style>body{margin:0;background:#f6f9fc;font-family:-apple-system,"Segoe UI",Roboto,sans-serif}.wrap{max-width:720px;margin:0 auto;padding:16px}</style></head><body><div class="wrap">'
       . '<iframe src="' . $src . '" id="paytriframe" frameborder="0" scrolling="no" style="width:100%"></iframe>'
       . '<noscript><p>Please continue to the secure PayTR payment page: <a href="' . $src . '">Pay now</a></p></noscript>'
       . '</div><script src="https://www.paytr.com/js/iframeResizer.min.js"></script><script>try{iFrameResize({},"#paytriframe");}catch(e){}</script></body></html>';
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    echo htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
