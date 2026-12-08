<?php
/**
 * Offline unit checks for the PayTR module. No network, no WHMCS runtime required.
 * Run: php tests/run.php
 */
define('WHMCS', true);
$GLOBALS['cc_encryption_hash'] = 'test-encryption-hash-0123456789abcdef';
$base = dirname(__DIR__) . '/modules/gateways/sevenbytepaytr/lib/';
require $base . 'Support.php';
require $base . 'PayTR.php';
require $base . 'Payments.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? '  ok   ' : '  FAIL ') . $name . "\n"; if (!$cond) { $fail++; } }

// money / cents
check('money normalises', sevenbytepaytr_money('9.9') === '9.90' && sevenbytepaytr_money('10') === '10.00');
check('cents are integer minor units', sevenbytepaytr_cents('9.99') === 999 && sevenbytepaytr_cents('100') === 10000);

// credential encryption round-trip + tamper detection
$enc = sevenbytepaytr_encrypt('super-secret-key');
check('decrypt round-trip', sevenbytepaytr_decrypt($enc) === 'super-secret-key');
$raw = base64_decode($enc); $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
$tampered = base64_encode($raw);
$caught = false; try { sevenbytepaytr_decrypt($tampered); } catch (Throwable $e) { $caught = true; }
check('AEAD tamper detection', $caught);

// PayTR token hash matches the documented concatenation
$api = new SevenbytePaytrApi('100000', 'KEY_abc', 'SALT_xyz');
$f = array('merchant_id'=>'100000','user_ip'=>'1.2.3.4','merchant_oid'=>'whmcs42abcdef','email'=>'a@b.com',
    'payment_amount'=>'999','user_basket'=>base64_encode('[["x","9.99",1]]'),'no_installment'=>'1','max_installment'=>'0','currency'=>'TL','test_mode'=>'1');
$str = $f['merchant_id'].$f['user_ip'].$f['merchant_oid'].$f['email'].$f['payment_amount'].$f['user_basket'].$f['no_installment'].$f['max_installment'].$f['currency'].$f['test_mode'];
$expected = base64_encode(hash_hmac('sha256', $str . 'SALT_xyz', 'KEY_abc', true));
check('get-token paytr_token hash', $api->tokenHash($f) === $expected);

// notification hash verification (merchant_oid + salt + status + total_amount)
$oid='whmcs42abcdef'; $status='success'; $total='1050';
$goodHash = base64_encode(hash_hmac('sha256', $oid.'SALT_xyz'.$status.$total, 'KEY_abc', true));
check('valid notification accepted', $api->verifyNotification(array('merchant_oid'=>$oid,'status'=>$status,'total_amount'=>$total,'hash'=>$goodHash)) === true);
check('tampered notification rejected', $api->verifyNotification(array('merchant_oid'=>$oid,'status'=>$status,'total_amount'=>'9999','hash'=>$goodHash)) === false);

// iframe URL + currency mapping + installment policy
check('iframe url format', SevenbytePaytrApi::iframeUrl('TOK123') === 'https://www.paytr.com/odeme/guzel-iframe/TOK123');
check('TRY maps to TL', sevenbytepaytr_currency('TRY') === 'TL' && sevenbytepaytr_currency('USD') === 'USD');
$i = sevenbytepaytr_installments('USD'); check('non-TRY is single payment', $i['no_installment'] === '1');

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
