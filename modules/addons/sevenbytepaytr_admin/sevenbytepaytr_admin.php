<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once dirname(__DIR__, 2) . '/gateways/sevenbytepaytr/lib/Support.php';
require_once dirname(__DIR__, 2) . '/gateways/sevenbytepaytr/lib/Payments.php';

function sevenbytepaytr_admin_config()
{
    return array(
        'name' => 'PayTR Payment Module v1.0', 'description' => 'Payment reporting, configuration and transaction management by 7byte.dev',
        'version' => '1.0.0', 'author' => '7byte.dev', 'language' => 'english',
        'fields' => array(
            'credential_admin_ids' => array('FriendlyName' => 'Credential Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to change credentials, environment, and gateway configuration.'),
            'refund_admin_ids' => array('FriendlyName' => 'Refund Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to cancel or refund payments.'),
        ),
    );
}

function sevenbytepaytr_admin_activate()
{
    try {
        sevenbytepaytr_install_schema();
        $capsule = 'WHMCS\\Database\\Capsule';
        foreach (array('test_mode' => '1', 'live_enabled' => '0', 'installments_enabled' => '0', 'max_installment' => '0', 'commission_rates' => '{}') as $key => $value) {
            if (!$capsule::table(sevenbytepaytr_table('settings'))->where('setting_key', $key)->exists()) {
                $capsule::table(sevenbytepaytr_table('settings'))->insert(array('setting_key' => $key, 'setting_value' => $value, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
            }
        }
        return array('status' => 'success', 'description' => 'PayTR Payment Module activated. Test mode is enabled; live charging is disabled.');
    } catch (Throwable $e) { return array('status' => 'error', 'description' => $e->getMessage()); }
}

function sevenbytepaytr_admin_deactivate() { return array('status' => 'success', 'description' => 'Module deactivated. Financial records were preserved.'); }

function sevenbytepaytr_admin_output($vars)
{
    sevenbytepaytr_install_schema();
    $lang = sevenbytepaytr_admin_language();
    $strings = sevenbytepaytr_admin_strings($lang);
    $action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/', '', $_REQUEST['action']) : 'dashboard';
    $message = ''; $messageType = 'info';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (function_exists('check_token')) { check_token('WHMCS.admin.default'); }
        $postAction = isset($_POST['form_action']) ? $_POST['form_action'] : '';
        try {
            if ($postAction === 'settings') {
                sevenbytepaytr_require_admin_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '', 'credential');
                $mid = trim(isset($_POST['merchant_id']) ? $_POST['merchant_id'] : '');
                $key = trim(isset($_POST['merchant_key']) ? $_POST['merchant_key'] : '');
                $salt = trim(isset($_POST['merchant_salt']) ? $_POST['merchant_salt'] : '');
                if ($mid !== '') { if (!ctype_alnum($mid)) { throw new RuntimeException('Merchant ID must be alphanumeric'); } sevenbytepaytr_save_setting('merchant_id', $mid); }
                if ($key !== '') { sevenbytepaytr_save_setting('merchant_key', sevenbytepaytr_encrypt($key)); }
                if ($salt !== '') { sevenbytepaytr_save_setting('merchant_salt', sevenbytepaytr_encrypt($salt)); }
                sevenbytepaytr_save_setting('installments_enabled', isset($_POST['installments_enabled']) && $_POST['installments_enabled'] === '1' ? '1' : '0');
                $max = (int) (isset($_POST['max_installment']) ? $_POST['max_installment'] : 0);
                sevenbytepaytr_save_setting('max_installment', (string) (in_array($max, array(0, 2, 3, 6, 9, 12), true) ? $max : 0));
                $rates = array();
                foreach (array(2, 3, 6, 9, 12) as $n) { $value = isset($_POST['commission'][$n]) ? trim($_POST['commission'][$n]) : '0'; if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $value) || (float) $value > 100) { throw new RuntimeException('Commission rate must be between 0 and 100'); } $rates[$n] = $value; }
                sevenbytepaytr_save_setting('commission_rates', json_encode($rates));
                $live = isset($_POST['enable_live']) && $_POST['enable_live'] === '1';
                sevenbytepaytr_save_setting('test_mode', $live ? '0' : '1');
                sevenbytepaytr_save_setting('live_enabled', $live ? '1' : '0');
                $message = $live ? $strings['live_enabled'] : $strings['saved']; $messageType = $live ? 'warn' : 'ok';
            } elseif ($postAction === 'reverse') {
                sevenbytepaytr_require_admin_capability(isset($vars['refund_admin_ids']) ? $vars['refund_admin_ids'] : '', 'refund');
                $message = sevenbytepaytr_reverse(); $action = 'transactions';
            }
        } catch (Throwable $e) { $message = $e->getMessage(); $messageType = 'warn'; }
    }

    echo sevenbytepaytr_admin_styles();
    echo '<div class="spt">';
    $envRaw = sevenbytepaytr_setting('test_mode', '1') === '1' ? 'test' : (sevenbytepaytr_setting('live_enabled', '0') === '1' ? 'live' : 'disabled');
    $badge = $envRaw === 'test' ? '<span class="spt-badge spt-badge-sandbox">Test</span>' : ($envRaw === 'live' ? '<span class="spt-badge spt-badge-live">Live</span>' : '<span class="spt-badge spt-badge-disabled">Disabled</span>');
    $logo = '<svg class="spt-logo" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" aria-label="7byte.dev"><defs><linearGradient id="spt7g" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#22d3ee"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs><rect width="32" height="32" rx="7" fill="#0d0e12"/><rect x="1" y="1" width="30" height="30" rx="6" fill="none" stroke="#23262f"/><text x="16.5" y="23.5" text-anchor="middle" font-family="&#39;JetBrains Mono&#39;,ui-monospace,&#39;DejaVu Sans Mono&#39;,monospace" font-weight="700" font-size="22" fill="url(#spt7g)">7</text></svg>';
    echo '<div class="spt-head">' . $logo . '<div><div class="spt-title">PayTR Payment Module</div><div class="spt-sub">v1.0 &middot; 7byte.dev</div></div>' . $badge . '</div>';
    if ($message !== '') { echo '<div class="spt-alert spt-alert-' . $messageType . '">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'; }
    $base = htmlspecialchars($vars['modulelink'], ENT_QUOTES, 'UTF-8');
    $cur = in_array($action, array('settings', 'transactions', 'detail'), true) ? ($action === 'detail' ? 'transactions' : $action) : 'dashboard';
    $tabs = array('dashboard' => $strings['dashboard'], 'settings' => $strings['settings'], 'transactions' => $strings['transactions']);
    echo '<div class="spt-tabs">';
    foreach ($tabs as $k => $label) { echo '<a class="spt-tab' . ($cur === $k ? ' on' : '') . '" href="' . $base . '&action=' . $k . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>'; }
    echo '</div>';

    if ($action === 'settings') {
        if (sevenbytepaytr_admin_has_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '')) { sevenbytepaytr_render_settings($strings); }
        else { echo '<div class="spt-alert spt-alert-danger">Credential manager permission is required.</div>'; }
    } elseif ($action === 'transactions') { sevenbytepaytr_render_transactions($strings, $base); }
    elseif ($action === 'detail') { sevenbytepaytr_render_detail($strings, isset($_GET['id']) ? (int) $_GET['id'] : 0, $base); }
    else { sevenbytepaytr_render_dashboard($strings); }
    echo '</div>';
}

function sevenbytepaytr_admin_has_capability($configuredIds)
{
    $adminId = isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    $capsule = 'WHMCS\\Database\\Capsule';
    $roleId = (int) $capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
    if ($roleId === 1) { return true; }
    $allowed = array_filter(array_map('intval', explode(',', (string) $configuredIds)));
    return in_array($adminId, $allowed, true);
}

function sevenbytepaytr_require_admin_capability($configuredIds, $capability)
{
    if (!sevenbytepaytr_admin_has_capability($configuredIds)) { throw new RuntimeException('This admin account is not authorized for ' . $capability . ' actions'); }
}

function sevenbytepaytr_save_setting($key, $value)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaytr_table('settings');
    $capsule::table($table)->updateOrInsert(array('setting_key' => $key), array('setting_value' => $value, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')));
}

function sevenbytepaytr_admin_language()
{
    $language = isset($_SESSION['adminlang']) ? strtolower((string) $_SESSION['adminlang']) : 'en';
    if (substr($language,0,2)==='tr' || strpos($language,'turk')===0) { return 'tr'; }
    if (substr($language,0,2)==='de' || strpos($language,'german')===0) { return 'de'; }
    return 'en';
}
function sevenbytepaytr_admin_strings($lang)
{
    $data = array(
        'en' => array('dashboard'=>'Dashboard','settings'=>'Gateway Settings','transactions'=>'Transaction History','environment'=>'Environment','saved'=>'Settings saved.','live_enabled'=>'Live mode enabled. Verify your PayTR credentials and that the notification URL is reachable before accepting payments.','volume'=>'Successful payment volume','count'=>'Successful transactions','pending'=>'Pending payments','commission'=>'Estimated merchant commission','sandbox'=>'Test credentials','live'=>'Live credentials','installments'=>'Instalments (TRY only)','transaction'=>'Order (merchant_oid)','client'=>'Client','invoice'=>'Invoice','amount'=>'Invoice amount','paid'=>'Collected','status'=>'Status','date'=>'Date','empty'=>'No transactions found.','notice'=>'Payments settle on PayTR\x27s server-to-server notification. Set the Notification URL in your PayTR merchant panel to the callback URL shown below.','merchant_id'=>'Merchant ID','merchant_key'=>'Merchant Key (leave blank to keep saved)','merchant_salt'=>'Merchant Salt (leave blank to keep saved)','save'=>'Save'),
        'tr' => array('dashboard'=>'Ana Sayfa','settings'=>'Ödeme Ayarları','transactions'=>'Ödeme Geçmişi','environment'=>'Ortam','saved'=>'Ayarlar kaydedildi.','live_enabled'=>'Canlı mod açıldı. Canlı tahsilattan önce PayTR bilgilerinizi ve Bildirim URL\x27sinin erişilebilir olduğunu doğrulayın.','volume'=>'Başarılı ödeme hacmi','count'=>'Başarılı işlem','pending'=>'Bekleyen ödeme','commission'=>'Tahmini üye işyeri komisyonu','sandbox'=>'Test bilgileri','live'=>'Canlı bilgiler','installments'=>'Taksit (yalnızca TL)','transaction'=>'Sipariş (merchant_oid)','client'=>'Müşteri','invoice'=>'Fatura','amount'=>'Fatura tutarı','paid'=>'Tahsil edilen','status'=>'Durum','date'=>'Tarih','empty'=>'İşlem bulunamadı.','notice'=>'Ödemeler PayTR\x27nin sunucudan sunucuya bildirimiyle tamamlanır. PayTR mağaza panelindeki Bildirim URL\x27sini aşağıdaki callback adresine ayarlayın.','merchant_id'=>'Mağaza No (Merchant ID)','merchant_key'=>'Mağaza Parola (boş bırakılırsa korunur)','merchant_salt'=>'Mağaza Gizli Anahtar (boş bırakılırsa korunur)','save'=>'Kaydet'),
        'de' => array('dashboard'=>'Übersicht','settings'=>'Gateway-Einstellungen','transactions'=>'Transaktionsverlauf','environment'=>'Umgebung','saved'=>'Einstellungen gespeichert.','live_enabled'=>'Live-Modus aktiviert. PayTR-Zugangsdaten und Erreichbarkeit der Benachrichtigungs-URL vor Live-Zahlungen prüfen.','volume'=>'Erfolgreiches Zahlungsvolumen','count'=>'Erfolgreiche Transaktionen','pending'=>'Ausstehende Zahlungen','commission'=>'Geschätzte Händlerprovision','sandbox'=>'Test-Zugangsdaten','live'=>'Live-Zugangsdaten','installments'=>'Raten (nur TRY)','transaction'=>'Bestellung (merchant_oid)','client'=>'Kunde','invoice'=>'Rechnung','amount'=>'Rechnungsbetrag','paid'=>'Eingezogen','status'=>'Status','date'=>'Datum','empty'=>'Keine Transaktionen gefunden.','notice'=>'Zahlungen werden über die Server-zu-Server-Benachrichtigung von PayTR abgeschlossen. Trage im PayTR-Händlerpanel die Benachrichtigungs-URL auf die unten gezeigte Callback-Adresse ein.','merchant_id'=>'Händler-ID (Merchant ID)','merchant_key'=>'Merchant Key (leer lassen, um gespeicherten zu behalten)','merchant_salt'=>'Merchant Salt (leer lassen, um gespeicherten zu behalten)','save'=>'Speichern'),
    );
    $languageFile = __DIR__ . '/lang/' . ($lang === 'tr' ? 'turkish' : ($lang === 'de' ? 'german' : 'english')) . '.php';
    $moduleLanguage = is_file($languageFile) ? include $languageFile : array();
    return array_merge($data[$lang], is_array($moduleLanguage) ? $moduleLanguage : array());
}

function sevenbytepaytr_status_pill($status)
{
    $map = array('paid'=>'ok','refunded'=>'muted','partially_refunded'=>'warn','reconciliation_required'=>'danger','pending_payment'=>'info','failed'=>'danger','processing'=>'info','complete'=>'ok');
    $cls = isset($map[$status]) ? $map[$status] : 'muted';
    $label = ucwords(str_replace('_', ' ', (string) $status));
    return '<span class="spt-pill spt-pill-' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function sevenbytepaytr_render_settings($s)
{
    $rates = json_decode(sevenbytepaytr_setting('commission_rates', '{}'), true); if (!is_array($rates)) { $rates = array(); }
    $liveOn = sevenbytepaytr_setting('live_enabled', '0') === '1';
    $instOn = sevenbytepaytr_setting('installments_enabled', '0') === '1';
    $maxInst = (int) sevenbytepaytr_setting('max_installment', '0');
    echo '<div class="spt-panel"><h2>' . htmlspecialchars($s['settings'], ENT_QUOTES, 'UTF-8') . '</h2>';
    echo '<div class="spt-alert spt-alert-warn">' . htmlspecialchars($s['notice'], ENT_QUOTES, 'UTF-8') . '</div>';
    echo '<form method="post" class="spt-form">';
    if (function_exists('generate_token')) { echo generate_token('form'); }
    echo '<div class="spt-field"><label>' . htmlspecialchars($s['merchant_id'],ENT_QUOTES,'UTF-8') . '</label><input class="spt-input" type="text" name="merchant_id" value="' . htmlspecialchars((string) sevenbytepaytr_setting('merchant_id',''),ENT_QUOTES,'UTF-8') . '" autocomplete="off"></div>';
    echo '<div class="spt-two"><div class="spt-field"><label>' . htmlspecialchars($s['merchant_key'],ENT_QUOTES,'UTF-8') . '</label><input class="spt-input" type="password" name="merchant_key" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div>';
    echo '<div class="spt-field"><label>' . htmlspecialchars($s['merchant_salt'],ENT_QUOTES,'UTF-8') . '</label><input class="spt-input" type="password" name="merchant_salt" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div></div>';
    echo '<div class="spt-field"><label>' . htmlspecialchars($s['installments'],ENT_QUOTES,'UTF-8') . '</label><label class="spt-inline"><input type="checkbox" name="installments_enabled" value="1"' . ($instOn?' checked':'') . '> Offer instalments</label> <select class="spt-input" name="max_installment" style="max-width:160px;display:inline-block">';
    foreach (array(0=>'Max (provider default)',2=>'up to 2x',3=>'up to 3x',6=>'up to 6x',9=>'up to 9x',12=>'up to 12x') as $k=>$lbl) { echo '<option value="' . $k . '"' . ($maxInst===$k?' selected':'') . '>' . $lbl . '</option>'; }
    echo '</select><div class="spt-inst" style="margin-top:12px">';
    foreach (array(2,3,6,9,12) as $n) { echo '<label><span>' . $n . 'x</span> <input type="number" min="0" max="100" step="0.0001" name="commission[' . $n . ']" value="' . htmlspecialchars(isset($rates[$n])?$rates[$n]:'0',ENT_QUOTES,'UTF-8') . '" aria-label="commission ' . $n . '"> %</label>'; }
    echo '</div><div class="spt-help">Commission % is an estimate for reporting only; it is never added to the WHMCS invoice.</div></div>';
    echo '<label class="spt-live"><input type="checkbox" name="enable_live" value="1"' . ($liveOn?' checked':'') . '> <span>I explicitly enable <strong>LIVE</strong> charging (disables test mode). Verify credentials and the notification URL first.</span></label>';
    echo '<div class="spt-btns"><button class="spt-btn spt-btn-primary" type="submit" name="form_action" value="settings">' . htmlspecialchars($s['save'],ENT_QUOTES,'UTF-8') . '</button></div>';
    echo '</form></div>';
    $cbBase = sevenbytepaytr_public_origin();
    echo '<div class="spt-panel"><h3>Notification &amp; callback URLs</h3><div class="spt-urls"><div><span class="spt-help">PayTR Notification URL (set this in your PayTR panel)</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/sevenbytepaytr/callback.php',ENT_QUOTES,'UTF-8') . '</code></div><div style="margin-top:12px"><span class="spt-help">WHMCS gateway route (equivalent)</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/callback/sevenbytepaytr.php',ENT_QUOTES,'UTF-8') . '</code></div></div></div>';
}

function sevenbytepaytr_render_dashboard($s)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaytr_table('transactions');
    $successful = $capsule::table($table)->where('status','paid')->get(); $count = count($successful); $volumes = array(); $commissions = array();
    foreach ($successful as $row) { $cur=$row->currency; $volumes[$cur]=(isset($volumes[$cur])?$volumes[$cur]:0)+(float)$row->invoice_amount; $commissions[$cur]=(isset($commissions[$cur])?$commissions[$cur]:0)+(float)$row->merchant_commission; }
    $pending = $capsule::table(sevenbytepaytr_table('attempts'))->whereIn('status',array('pending_payment'))->count();
    echo '<div class="spt-grid">';
    echo '<div class="spt-card spt-stat"><div class="k">' . htmlspecialchars($s['count'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$count . '</div></div>';
    echo '<div class="spt-card spt-stat"><div class="k">' . htmlspecialchars($s['pending'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$pending . '</div></div>';
    echo '<div class="spt-card spt-stat"><div class="k">' . htmlspecialchars($s['volume'],ENT_QUOTES,'UTF-8') . '</div>';
    if ($volumes) { echo '<div class="rows">'; foreach ($volumes as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="spt-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v spt-dim">&mdash;</div>'; }
    echo '</div>';
    echo '<div class="spt-card spt-stat"><div class="k">' . htmlspecialchars($s['commission'],ENT_QUOTES,'UTF-8') . '</div>';
    if (array_filter($commissions)) { echo '<div class="rows">'; foreach ($commissions as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="spt-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v spt-dim">&mdash;</div>'; }
    echo '</div>';
    echo '</div>';
    echo '<div class="spt-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . '</h2>'; sevenbytepaytr_transaction_table($s, 5); echo '</div>';
}

function sevenbytepaytr_render_transactions($s, $base)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $query = $capsule::table(sevenbytepaytr_table('transactions'));
    $search = trim(isset($_GET['search']) ? $_GET['search'] : ''); $status = trim(isset($_GET['status']) ? $_GET['status'] : '');
    $currency = strtoupper(trim(isset($_GET['currency']) ? $_GET['currency'] : '')); $environment = trim(isset($_GET['environment']) ? $_GET['environment'] : '');
    $from = trim(isset($_GET['from']) ? $_GET['from'] : ''); $to = trim(isset($_GET['to']) ? $_GET['to'] : '');
    if ($search !== '') { $query->where(function ($q) use ($search) { $q->where('merchant_oid','like','%' . substr($search,0,64) . '%'); if (ctype_digit($search)) { $q->orWhere('invoice_id',(int)$search)->orWhere('client_id',(int)$search); } }); }
    if ($status !== '' && in_array($status,array('paid','partially_refunded','refunded','reconciliation_required'),true)) { $query->where('status',$status); }
    if (in_array($currency,array('TRY','USD','EUR','GBP'),true)) { $query->where('currency',$currency); }
    if (in_array($environment,array('test','live'),true)) { $query->where('environment',$environment); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)) { $query->whereDate('created_at','>=',$from); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) { $query->whereDate('created_at','<=',$to); }
    $total = $query->count(); $page = max(1,(int)(isset($_GET['page'])?$_GET['page']:1)); $pages = max(1,(int)ceil($total/25)); $page=min($page,$pages);
    $sortKey = isset($_GET['sort']) ? $_GET['sort'] : 'created_at'; $sort = in_array($sortKey,array('created_at','invoice_amount','status'),true)?$sortKey:'created_at';
    $rows = $query->orderBy($sort,isset($_GET['direction']) && strtolower($_GET['direction'])==='asc'?'asc':'desc')->offset(($page-1)*25)->limit(25)->get();
    echo '<div class="spt-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . ' <span class="spt-count">' . (int)$total . '</span></h2>';
    echo '<form method="get" class="spt-filter"><input type="hidden" name="module" value="sevenbytepaytr_admin"><input type="hidden" name="action" value="transactions"><input class="spt-input" name="search" value="' . htmlspecialchars($search,ENT_QUOTES,'UTF-8') . '" placeholder="Order, invoice, or client ID"><select class="spt-input" name="status"><option value="">All statuses</option>';
    foreach (array('paid','partially_refunded','refunded','reconciliation_required') as $opt) { echo '<option' . ($status===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="spt-input" name="currency"><option value="">All currencies</option>';
    foreach (array('TRY','USD','EUR','GBP') as $opt) { echo '<option' . ($currency===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="spt-input" name="environment"><option value="">All environments</option><option value="test"' . ($environment==='test'?' selected':'') . '>Test</option><option value="live"' . ($environment==='live'?' selected':'') . '>Live</option></select><input class="spt-input" type="date" name="from" value="' . htmlspecialchars($from,ENT_QUOTES,'UTF-8') . '"><input class="spt-input" type="date" name="to" value="' . htmlspecialchars($to,ENT_QUOTES,'UTF-8') . '"><button class="spt-btn spt-btn-ghost">Filter</button></form>';
    sevenbytepaytr_render_rows($s,$rows,$base);
    if ($pages > 1) {
        echo '<div class="spt-pager">';
        for ($i=1;$i<=$pages;$i++){ $url=$base.'&action=transactions&page='.$i.'&search='.rawurlencode($search).'&status='.rawurlencode($status).'&currency='.rawurlencode($currency).'&environment='.rawurlencode($environment).'&from='.rawurlencode($from).'&to='.rawurlencode($to); echo '<a' . ($i===$page?' class="on"':'') . ' href="' . htmlspecialchars($url,ENT_QUOTES,'UTF-8') . '">' . $i . '</a>'; }
        echo '</div>';
    }
    echo '<div class="spt-alert spt-alert-info" style="margin-top:16px">Use the native WHMCS invoice transaction refund action to refund via PayTR.</div>';
    echo '</div>';
}

function sevenbytepaytr_transaction_table($s, $limit)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $rows = $capsule::table(sevenbytepaytr_table('transactions'))->orderBy('id','desc')->limit($limit)->get();
    sevenbytepaytr_render_rows($s,$rows,'addonmodules.php?module=sevenbytepaytr_admin');
}

function sevenbytepaytr_render_rows($s,$rows,$base)
{
    echo '<div class="spt-scroll"><table class="spt-table"><thead><tr><th>' . htmlspecialchars($s['transaction'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['client'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['invoice'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['amount'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['paid'],ENT_QUOTES,'UTF-8') . '</th><th>Instalment / env</th><th>' . htmlspecialchars($s['status'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['date'],ENT_QUOTES,'UTF-8') . '</th></tr></thead><tbody>';
    if (count($rows) === 0) { echo '<tr><td colspan="8"><div class="spt-empty">' . htmlspecialchars($s['empty'],ENT_QUOTES,'UTF-8') . '</div></td></tr>'; }
    foreach ($rows as $row) {
        $total = $row->total_amount !== null ? number_format((float)$row->total_amount,2) : '&mdash;';
        echo '<tr><td><a class="spt-link spt-mono" href="' . htmlspecialchars($base . '&action=detail&id=' . (int)$row->id,ENT_QUOTES,'UTF-8') . '">' . htmlspecialchars($row->merchant_oid,ENT_QUOTES,'UTF-8') . '</a></td>'
            . '<td><a class="spt-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></td>'
            . '<td><a class="spt-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></td>'
            . '<td class="spt-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . number_format((float)$row->invoice_amount,2) . '</td>'
            . '<td class="spt-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . $total . '</td>'
            . '<td>' . (int)$row->installment . 'x &middot; ' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</td>'
            . '<td>' . sevenbytepaytr_status_pill($row->status) . '</td>'
            . '<td class="spt-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function sevenbytepaytr_render_detail($s,$id,$base)
{
    $capsule='WHMCS\\Database\\Capsule'; $row=$capsule::table(sevenbytepaytr_table('transactions'))->where('id',$id)->first();
    if (!$row) { echo '<div class="spt-alert spt-alert-warn">Transaction not found.</div>'; return; }
    $c = htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8');
    echo '<div class="spt-panel"><div class="spt-detail-head"><div><div class="spt-help">Order (merchant_oid)</div><div class="spt-mono spt-detail-id">' . htmlspecialchars($row->merchant_oid,ENT_QUOTES,'UTF-8') . '</div></div>' . sevenbytepaytr_status_pill($row->status) . '</div>';
    echo '<p><a class="spt-link" href="' . htmlspecialchars($base.'&action=transactions',ENT_QUOTES,'UTF-8') . '">&larr; Back to history</a></p>';
    echo '<dl class="spt-dl">'
        . '<dt>Invoice</dt><dd><a class="spt-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></dd>'
        . '<dt>Client</dt><dd><a class="spt-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></dd>'
        . '<dt>Invoice settlement</dt><dd class="spt-num">' . $c . ' ' . htmlspecialchars($row->invoice_amount,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Collected by PayTR</dt><dd class="spt-num">' . $c . ' ' . htmlspecialchars($row->total_amount !== null ? $row->total_amount : '-',ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Estimated commission</dt><dd class="spt-num">' . $c . ' ' . htmlspecialchars($row->merchant_commission,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Payment type</dt><dd>' . htmlspecialchars($row->payment_type !== null ? $row->payment_type : '-',ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Instalment</dt><dd>' . (int)$row->installment . 'x</dd>'
        . '<dt>Environment</dt><dd>' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Created</dt><dd class="spt-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</dd>'
        . '</dl></div>';
    $reversals=$capsule::table(sevenbytepaytr_table('reversals'))->where('transaction_row_id',$id)->orderBy('id')->get();
    echo '<div class="spt-panel"><h3>Reversals</h3><div class="spt-scroll"><table class="spt-table"><thead><tr><th>Operation</th><th>Provider amount</th><th>WHMCS amount</th><th>Status</th><th>Admin</th><th>Reference</th><th>Reason</th><th>Date</th></tr></thead><tbody>';
    if (!count($reversals)) { echo '<tr><td colspan="8"><div class="spt-empty">None</div></td></tr>'; }
    foreach($reversals as $rev){ echo '<tr><td>'.htmlspecialchars($rev->operation,ENT_QUOTES,'UTF-8').'</td><td class="spt-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->amount,ENT_QUOTES,'UTF-8').'</td><td class="spt-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->ledger_amount,ENT_QUOTES,'UTF-8').'</td><td>'.sevenbytepaytr_status_pill($rev->status).'</td><td>'.(int)$rev->admin_id.'</td><td class="spt-mono">'.htmlspecialchars(substr($rev->provider_reference ? $rev->provider_reference : $rev->request_ref,0,10).'…',ENT_QUOTES,'UTF-8').'</td><td>'.htmlspecialchars($rev->reason,ENT_QUOTES,'UTF-8').'</td><td class="spt-dim">'.htmlspecialchars($rev->created_at,ENT_QUOTES,'UTF-8').'</td></tr>'; }
    echo '</tbody></table></div></div>';
}

function sevenbytepaytr_reverse()
{
    throw new RuntimeException('Addon initiated reversals are disabled. Use the native WHMCS invoice transaction refund action.');
}

function sevenbytepaytr_admin_styles()
{
    return <<<'CSS'
<style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@700&display=swap');
.spt{--spt-cyan:#0ea5c6;--spt-violet:#6a5be0;--spt-ink:#0f1b2d;--spt-muted:#64748b;--spt-line:#e6ecf3;--spt-surface:#fff;--spt-bg:#f6f9fc;--spt-ok:#0f8a66;--spt-okbg:#e6f6ef;--spt-warn:#9a6a04;--spt-warnbg:#fbf2d8;--spt-danger:#d62a4d;--spt-dangerbg:#fde7ec;--spt-info:#1366d6;--spt-infobg:#e8f1fd;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Helvetica,Arial,sans-serif;color:var(--spt-ink);line-height:1.45;max-width:1180px}
.spt *{box-sizing:border-box}
.spt a{text-decoration:none}
.spt-head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:2px 0 20px}
.spt-logo{width:44px;height:44px;border-radius:10px;flex:none;box-shadow:0 10px 22px -10px rgba(37,99,235,.6);display:block}
.spt-title{font-size:21px;font-weight:800;line-height:1.1}
.spt-sub{font-size:12.5px;color:var(--spt-muted);margin-top:2px}
.spt-badge{margin-left:auto;font-size:11.5px;font-weight:700;letter-spacing:.09em;padding:7px 14px;border-radius:999px;text-transform:uppercase}
.spt-badge-sandbox{color:var(--spt-warn);background:var(--spt-warnbg)}
.spt-badge-live{color:#fff;background:var(--spt-danger);box-shadow:0 8px 18px -8px var(--spt-danger)}
.spt-badge-disabled{color:var(--spt-muted);background:#eef2f7}
.spt-tabs{display:flex;gap:6px;border-bottom:1px solid var(--spt-line);margin-bottom:22px;flex-wrap:wrap}
.spt-tab{padding:10px 18px;border-radius:10px 10px 0 0;color:var(--spt-muted);font-weight:600;font-size:14px;border:1px solid transparent;border-bottom:none;position:relative;top:1px}
.spt-tab:hover{color:var(--spt-ink);background:#fff}
.spt-tab.on{color:var(--spt-cyan);background:var(--spt-surface);border-color:var(--spt-line);box-shadow:inset 0 -3px 0 var(--spt-cyan)}
.spt-alert{border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:14px;border:1px solid}
.spt-alert-info{background:var(--spt-infobg);border-color:#cfe0fb;color:#0d4ea6}
.spt-alert-ok{background:var(--spt-okbg);border-color:#bfe8d6;color:#0b6e51}
.spt-alert-warn{background:var(--spt-warnbg);border-color:#efdfab;color:#86600a}
.spt-alert-danger{background:var(--spt-dangerbg);border-color:#f6ccd6;color:#a11733}
.spt-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.spt-card{background:var(--spt-surface);border:1px solid var(--spt-line);border-radius:16px;padding:16px 18px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5)}
.spt-stat .k{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--spt-muted)}
.spt-stat .v{font-size:30px;font-weight:800;margin-top:7px;line-height:1;letter-spacing:-.01em}
.spt-stat .rows{margin-top:9px;font-size:13.5px}
.spt-stat .rows div{display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-top:1px dashed var(--spt-line)}
.spt-stat .rows div:first-child{border-top:none}
.spt-panel{background:var(--spt-surface);border:1px solid var(--spt-line);border-radius:16px;padding:20px 22px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5);margin-bottom:20px}
.spt-panel h2,.spt-panel h3{margin:0 0 16px;font-size:16px;font-weight:700}
.spt-count{display:inline-block;font-size:12px;font-weight:700;color:var(--spt-cyan);background:var(--spt-infobg);border-radius:999px;padding:2px 10px;vertical-align:middle;margin-left:6px}
.spt-scroll{overflow-x:auto}
.spt-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;min-width:620px}
.spt-table th{text-align:left;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;color:var(--spt-muted);font-weight:700;padding:9px 12px;border-bottom:1px solid var(--spt-line);white-space:nowrap}
.spt-table td{padding:11px 12px;border-bottom:1px solid var(--spt-line);vertical-align:middle}
.spt-table tbody tr:last-child td{border-bottom:none}
.spt-table tbody tr:hover{background:var(--spt-bg)}
.spt-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.spt-mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
.spt-dim{color:var(--spt-muted)}
.spt-pill{display:inline-block;font-size:11px;font-weight:700;padding:3px 10px;border-radius:999px;white-space:nowrap}
.spt-pill-ok{color:var(--spt-ok);background:var(--spt-okbg)}
.spt-pill-warn{color:var(--spt-warn);background:var(--spt-warnbg)}
.spt-pill-danger{color:var(--spt-danger);background:var(--spt-dangerbg)}
.spt-pill-info{color:var(--spt-info);background:var(--spt-infobg)}
.spt-pill-muted{color:var(--spt-muted);background:#eef2f7}
.spt-empty{text-align:center;color:var(--spt-muted);padding:26px 10px;font-size:14px}
.spt-form label{font-weight:600;font-size:13px;display:block;margin-bottom:7px}
.spt-inline{display:inline-flex!important;align-items:center;gap:7px;font-weight:600;margin:0 10px 0 0}
.spt-field{margin-bottom:17px}
.spt-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.spt-input{width:100%;max-width:440px;border:1px solid var(--spt-line);border-radius:10px;padding:9px 12px;font-size:14px;background:#fff;color:var(--spt-ink)}
.spt-input:focus{outline:none;border-color:var(--spt-cyan);box-shadow:0 0 0 3px rgba(14,165,198,.16)}
.spt-help{color:var(--spt-muted);font-size:12px;margin-top:5px;font-weight:400}
.spt-inst{display:flex;flex-wrap:wrap;gap:10px}
.spt-inst label{display:flex;align-items:center;gap:7px;border:1px solid var(--spt-line);border-radius:11px;padding:8px 12px;font-weight:600;font-size:13px;background:#fff;margin:0}
.spt-inst input[type=number]{width:72px;border:1px solid var(--spt-line);border-radius:8px;padding:4px 8px;font-size:13px}
.spt-live{display:flex;align-items:flex-start;gap:10px;border:1px solid #f6ccd6;background:var(--spt-dangerbg);border-radius:12px;padding:13px 15px;margin:4px 0 18px;font-weight:500;color:#7a1024;font-size:13.5px}
.spt-live input{margin-top:3px}
.spt-btns{display:flex;gap:10px;flex-wrap:wrap}
.spt-btn{display:inline-flex;align-items:center;gap:8px;border:none;border-radius:11px;padding:10px 20px;font-weight:700;font-size:14px;cursor:pointer}
.spt-btn-primary{background:linear-gradient(135deg,var(--spt-cyan),var(--spt-violet));color:#fff;box-shadow:0 12px 26px -12px var(--spt-violet)}
.spt-btn-primary:hover{filter:brightness(1.05)}
.spt-btn-ghost{background:#fff;border:1px solid var(--spt-line);color:var(--spt-ink)}
.spt-btn-ghost:hover{border-color:var(--spt-cyan);color:var(--spt-cyan)}
.spt-urls code{display:inline-block;background:var(--spt-bg);border:1px solid var(--spt-line);border-radius:8px;padding:5px 10px;font-size:12.5px;word-break:break-all;margin-top:3px}
.spt-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:18px}
.spt-filter .spt-input{max-width:210px}
.spt-pager{display:flex;gap:6px;flex-wrap:wrap;margin-top:16px}
.spt-pager a{border:1px solid var(--spt-line);border-radius:9px;padding:6px 12px;color:var(--spt-ink);font-size:13px;font-weight:600}
.spt-pager a:hover{border-color:var(--spt-cyan);color:var(--spt-cyan)}
.spt-pager a.on{background:var(--spt-cyan);color:#fff;border-color:var(--spt-cyan)}
.spt-link{color:var(--spt-cyan);font-weight:600}
.spt-link:hover{text-decoration:underline}
.spt-detail-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
.spt-detail-id{font-size:18px;font-weight:700;margin-top:3px;word-break:break-all}
.spt-dl{display:grid;grid-template-columns:230px 1fr;gap:0;margin:0}
.spt-dl dt{color:var(--spt-muted);font-size:13px;padding:9px 0;border-bottom:1px solid var(--spt-line);font-weight:600}
.spt-dl dd{margin:0;padding:9px 0;border-bottom:1px solid var(--spt-line);font-size:14px}
.spt-dl dt:last-of-type,.spt-dl dd:last-of-type{border-bottom:none}
@media(max-width:1100px){.spt-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:620px){.spt-grid{grid-template-columns:1fr}.spt-two{grid-template-columns:1fr}.spt-dl{grid-template-columns:1fr}.spt-dl dt{border-bottom:none;padding-bottom:0}.spt-dl dd{padding-top:2px}}
</style>
CSS;
}
