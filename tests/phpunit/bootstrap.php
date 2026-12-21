<?php
/*
 * Unit tests for the WordPress-free parts of the payment module (QR, EPC, CAMT, matching).
 * Run from the project folder:
 *   php %LOCALAPPDATA%\Temp\phpunit-12.phar -c tests/phpunit/phpunit.xml
 * Mail tests load PHPMailer from the local test WordPress (skipped if it is missing).
 */

define('SWPA_TESTING', true);
$plugin = dirname(__DIR__, 2) . '/plugin/swp-anmeldung/includes';
require_once $plugin . '/util.php';
foreach (['qr', 'epc', 'girocode', 'camt', 'mt940', 'matcher'] as $f) {   // the WordPress-free parts
    if (is_file("$plugin/payment/$f.php")) {
        require_once "$plugin/payment/$f.php";
    }
}

/** Folder of the local test WordPress (for PHPMailer), '' if not there. */
function swpa_test_wp_dir(): string {
    $d = (getenv('LOCALAPPDATA') ?: '') . '/Temp/swpa-wptest/wordpress';
    return is_file($d . '/wp-includes/PHPMailer/PHPMailer.php') ? $d : '';
}
