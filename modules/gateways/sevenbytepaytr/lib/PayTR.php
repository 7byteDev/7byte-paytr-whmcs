<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

/**
 * PayTR iFrame API client. Implements PayTR's documented HMAC-SHA256 token/hash
 * scheme. All amounts to PayTR are integer kurus (minor units).
 */
class SevenbytePaytrApi
{
    private $merchantId; private $merchantKey; private $merchantSalt;
    public function __construct($merchantId, $merchantKey, $merchantSalt)
    {
        $this->merchantId = $merchantId; $this->merchantKey = $merchantKey; $this->merchantSalt = $merchantSalt;
    }

    /** paytr_token for get-token: base64(HMAC-SHA256(key=merchant_key, msg=fields + merchant_salt)). */
    public function tokenHash(array $f)
    {
        $str = $f['merchant_id'] . $f['user_ip'] . $f['merchant_oid'] . $f['email'] . $f['payment_amount']
             . $f['user_basket'] . $f['no_installment'] . $f['max_installment'] . $f['currency'] . $f['test_mode'];
        return base64_encode(hash_hmac('sha256', $str . $this->merchantSalt, $this->merchantKey, true));
    }

    /** POST to get-token; returns the iframe token or throws with the provider reason. */
    public function getToken(array $f)
    {
        $f['merchant_id'] = $this->merchantId;
        $f['paytr_token'] = $this->tokenHash($f);
        $res = $this->post('https://www.paytr.com/odeme/api/get-token', $f);
        if (!isset($res['status'])) { throw new RuntimeException('PayTR returned an unreadable get-token response'); }
        if ($res['status'] !== 'success' || empty($res['token'])) {
            throw new RuntimeException('PayTR rejected the checkout: ' . (isset($res['reason']) ? strip_tags((string) $res['reason']) : 'unknown reason'));
        }
        return (string) $res['token'];
    }

    public static function iframeUrl($token) { return 'https://www.paytr.com/odeme/guzel-iframe/' . rawurlencode($token); }

    /** Verify a server-to-server notification hash: base64(HMAC-SHA256(oid+salt+status+total_amount)). */
    public function verifyNotification(array $post)
    {
        if (empty($post['hash']) || !isset($post['merchant_oid'], $post['status'], $post['total_amount'])) { return false; }
        $calc = base64_encode(hash_hmac('sha256', $post['merchant_oid'] . $this->merchantSalt . $post['status'] . $post['total_amount'], $this->merchantKey, true));
        return hash_equals($calc, (string) $post['hash']);
    }

    /** paytr_token for refund: base64(HMAC-SHA256(merchant_id + merchant_oid + return_amount + merchant_salt)). */
    public function refund($merchantOid, $returnAmount, $referenceNo = null)
    {
        $token = base64_encode(hash_hmac('sha256', $this->merchantId . $merchantOid . $returnAmount . $this->merchantSalt, $this->merchantKey, true));
        $f = array('merchant_id' => $this->merchantId, 'merchant_oid' => $merchantOid, 'return_amount' => $returnAmount, 'paytr_token' => $token);
        if ($referenceNo !== null && $referenceNo !== '') { $f['reference_no'] = $referenceNo; }
        return $this->post('https://www.paytr.com/odeme/iade', $f);
    }

    private function post($url, array $fields)
    {
        if (!function_exists('curl_init')) { throw new RuntimeException('PHP cURL extension is required'); }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array('Accept: application/json'),
        ));
        $response = curl_exec($ch); $error = curl_error($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($response === false) { throw new RuntimeException('PayTR request outcome is uncertain: ' . $error); }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) { throw new RuntimeException('PayTR returned an invalid response (HTTP ' . $status . ')'); }
        $decoded['_httpStatus'] = $status;
        return $decoded;
    }
}

function sevenbytepaytr_api()
{
    $mid = sevenbytepaytr_setting('merchant_id', '');
    $key = sevenbytepaytr_setting('merchant_key', '');
    $salt = sevenbytepaytr_setting('merchant_salt', '');
    if (!$mid || !$key || !$salt) { throw new RuntimeException('PayTR credentials are not configured'); }
    return new SevenbytePaytrApi($mid, sevenbytepaytr_decrypt($key), sevenbytepaytr_decrypt($salt));
}
