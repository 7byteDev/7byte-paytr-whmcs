<?php
/** Version 1.0.0 initial schema. Applied idempotently by sevenbytepaytr_install_schema(). */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
return array(
    'tables' => array(
        'mod_sevenbytepaytr_attempts',
        'mod_sevenbytepaytr_transactions',
        'mod_sevenbytepaytr_reversals',
        'mod_sevenbytepaytr_settings',
        'mod_sevenbytepaytr_migrations',
    ),
);
