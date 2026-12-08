<?php
function sevenbytepaytr_module_url($params, $file)
{
    $base = isset($params['systemurl']) ? rtrim($params['systemurl'], '/') : '';
    return $base . '/modules/gateways/sevenbytepaytr/' . rawurlencode($file);
}

function sevenbytepaytr_local_key()
{
    global $cc_encryption_hash;
    if (empty($cc_encryption_hash)) { throw new RuntimeException('WHMCS encryption key is unavailable'); }
    return hash('sha256', '7byte.dev/sevenbytepaytr|' . $cc_encryption_hash, true);
}

function sevenbytepaytr_text($key, $params = array())
{
    $language = isset($params['clientdetails']['language']) ? $params['clientdetails']['language'] : (isset($_SESSION['Language']) ? $_SESSION['Language'] : 'english');
    $language = strtolower((string) $language);
    $lang = (substr($language, 0, 2) === 'tr' || strpos($language, 'turk') === 0) ? 'tr' : ((substr($language, 0, 2) === 'de' || strpos($language, 'german') === 0) ? 'de' : 'en');
    $file = dirname(__DIR__) . '/lang/' . ($lang === 'tr' ? 'tr' : ($lang === 'de' ? 'de' : 'en')) . '.php';
    $strings = is_file($file) ? include $file : array('pay' => 'Pay with PayTR');
    return isset($strings[$key]) ? $strings[$key] : 'Pay with PayTR';
}

function sevenbytepaytr_bootstrap()
{
    if (!class_exists('WHMCS\\Database\\Capsule')) {
        $dir = dirname(__FILE__, 4);
        if (is_file($dir . '/init.php')) { require_once $dir . '/init.php'; }
    }
    if (!class_exists('WHMCS\\Database\\Capsule')) { throw new RuntimeException('WHMCS bootstrap could not be loaded'); }
}

function sevenbytepaytr_table($suffix)
{
    return 'mod_sevenbytepaytr_' . $suffix;
}

function sevenbytepaytr_install_schema()
{
    sevenbytepaytr_bootstrap();
    $schema = 'WHMCS\\Database\\Capsule';
    $attempts = sevenbytepaytr_table('attempts');
    if (!$schema::schema()->hasTable($attempts)) {
        $schema::schema()->create($attempts, function ($t) {
            $t->bigIncrements('id'); $t->unsignedInteger('invoice_id'); $t->unsignedInteger('client_id');
            $t->string('merchant_oid', 64)->unique();
            $t->string('environment', 8); $t->string('currency', 3); $t->decimal('expected_amount', 18, 2);
            $t->string('status', 32)->default('created'); $t->string('token', 128)->nullable();
            $t->decimal('total_amount', 18, 2)->nullable(); $t->string('payment_type', 16)->nullable();
            $t->unsignedSmallInteger('installment')->nullable(); $t->text('safe_result')->nullable();
            $t->timestamps(); $t->index(array('invoice_id', 'status'));
        });
    }
    $tx = sevenbytepaytr_table('transactions');
    if (!$schema::schema()->hasTable($tx)) {
        $schema::schema()->create($tx, function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('attempt_id')->nullable(); $t->unsignedInteger('invoice_id');
            $t->unsignedInteger('client_id'); $t->string('merchant_oid', 64)->unique(); $t->string('environment', 8);
            $t->string('currency', 3); $t->decimal('invoice_amount', 18, 2); $t->decimal('total_amount', 18, 2)->nullable();
            $t->decimal('merchant_commission', 18, 2)->nullable(); $t->string('payment_type', 16)->nullable();
            $t->unsignedSmallInteger('installment')->default(1); $t->string('status', 32);
            $t->text('safe_result')->nullable(); $t->timestamps(); $t->index(array('invoice_id', 'status'));
        });
    }
    $settings = sevenbytepaytr_table('settings');
    if (!$schema::schema()->hasTable($settings)) {
        $schema::schema()->create($settings, function ($t) { $t->string('setting_key', 100)->primary(); $t->text('setting_value')->nullable(); $t->timestamps(); });
    }
    $reversals = sevenbytepaytr_table('reversals');
    if (!$schema::schema()->hasTable($reversals)) {
        $schema::schema()->create($reversals, function ($t) {
            $t->bigIncrements('id'); $t->string('request_ref', 64)->unique(); $t->unsignedBigInteger('transaction_row_id');
            $t->string('merchant_oid', 64); $t->string('operation', 16); $t->decimal('amount', 18, 2);
            $t->string('currency', 3); $t->decimal('ledger_amount', 18, 2)->default(0); $t->string('status', 32); $t->unsignedInteger('admin_id')->nullable();
            $t->text('reason')->nullable(); $t->string('provider_reference', 128)->nullable(); $t->text('safe_result')->nullable();
            $t->timestamps(); $t->index(array('merchant_oid', 'status'));
        });
    }
    $migrations = sevenbytepaytr_table('migrations');
    if (!$schema::schema()->hasTable($migrations)) {
        $schema::schema()->create($migrations, function ($t) { $t->string('version', 32)->primary(); $t->timestamp('applied_at'); });
    }
    $capsule = 'WHMCS\\Database\\Capsule';
    if (!$capsule::table($migrations)->where('version', '1.0.0')->exists()) {
        $capsule::table($migrations)->insert(array('version' => '1.0.0', 'applied_at' => date('Y-m-d H:i:s')));
    }
}

function sevenbytepaytr_encrypt($value)
{
    if (!function_exists('openssl_encrypt')) { throw new RuntimeException('PHP OpenSSL extension is required for credential storage'); }
    $nonce = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($value, 'aes-256-gcm', sevenbytepaytr_local_key(), OPENSSL_RAW_DATA, $nonce, $tag, 'sevenbytepaytr-v1');
    if ($cipher === false) { throw new RuntimeException('Credential encryption failed'); }
    return base64_encode($nonce . $tag . $cipher);
}

function sevenbytepaytr_decrypt($value)
{
    $decoded = base64_decode($value, true);
    if ($decoded === false || strlen($decoded) <= 28 || !function_exists('openssl_decrypt')) { throw new RuntimeException('Stored credential is invalid'); }
    $nonce = substr($decoded, 0, 12); $tag = substr($decoded, 12, 16);
    $plain = openssl_decrypt(substr($decoded, 28), 'aes-256-gcm', sevenbytepaytr_local_key(), OPENSSL_RAW_DATA, $nonce, $tag, 'sevenbytepaytr-v1');
    if ($plain === false) { throw new RuntimeException('Credential decryption failed'); }
    return $plain;
}

function sevenbytepaytr_setting($key, $default = null)
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $row = $capsule::table(sevenbytepaytr_table('settings'))->where('setting_key', $key)->first();
    return $row ? $row->setting_value : $default;
}

function sevenbytepaytr_config_value($key, $default = null)
{
    $value = sevenbytepaytr_setting($key, null);
    return $value === null || $value === '' ? $default : $value;
}
