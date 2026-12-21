<?php
/*
 * Runs when the plugin is deleted in WordPress (not on updates). Deletes the data of the payment matching only if
 * "beim Löschen des Plugins die Daten des Zahlungsabgleichs löschen" is switched on. Registrations and all other
 * data of the plugin are never deleted here.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

wp_clear_scheduled_hook('swpa_pay_daily');
$swpa_s = get_option('swpa_pay_settings', []);
if (is_array($swpa_s) && ($swpa_s['uninstall_delete'] ?? '0') === '1') {
    global $wpdb;
    foreach (['alloc', 'tx', 'import'] as $swpa_t) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'swpa_bank_' . $swpa_t);
    }
    foreach (['swpa_pay_settings', 'swpa_pay_db', 'swpa_pay_last_run'] as $swpa_o) {
        delete_option($swpa_o);
    }
    foreach (['_swpa_paid_src', '_swpa_pay_reminded', '_swpa_pay_cancelled_unpaid'] as $swpa_m) {
        delete_post_meta_by_key($swpa_m);
    }
}
