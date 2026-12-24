<?php
/**
 * Plugin Name: SWP Anmeldung
 * Description: Anmeldung und Ticketverwaltung für Events der Schildwache Potsdam e.V. (Turniere, Workshops, Buffet, Leihwaffen, Rechnungen).
 * Version: 0.4.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: Schildwache Potsdam e.V.
 * Text Domain: swp-anmeldung
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Update URI: https://github.com/DrCamarell/swp-anmeldung
 */

defined('ABSPATH') || exit;

const SWPA_VERSION = '0.4.0';
define('SWPA_DIR', __DIR__);
define('SWPA_URL', plugin_dir_url(__FILE__));

require_once SWPA_DIR . '/includes/util.php';
require_once SWPA_DIR . '/includes/event.php';
require_once SWPA_DIR . '/includes/registration.php';
require_once SWPA_DIR . '/includes/roles.php';
require_once SWPA_DIR . '/includes/invoice.php';
require_once SWPA_DIR . '/includes/gift.php';
require_once SWPA_DIR . '/includes/gift_pdf.php';
require_once SWPA_DIR . '/includes/reminder.php';
require_once SWPA_DIR . '/includes/form.php';
require_once SWPA_DIR . '/includes/settings.php';
require_once SWPA_DIR . '/includes/mailtpl.php';
require_once SWPA_DIR . '/includes/tdsshirt.php';
require_once SWPA_DIR . '/includes/waitlist.php';
require_once SWPA_DIR . '/includes/updater.php';
require_once SWPA_DIR . '/includes/cache.php';
require_once SWPA_DIR . '/includes/piranha.php';
require_once SWPA_DIR . '/includes/payment/qr.php';
require_once SWPA_DIR . '/includes/payment/epc.php';
require_once SWPA_DIR . '/includes/payment/girocode.php';
require_once SWPA_DIR . '/includes/payment/camt.php';
require_once SWPA_DIR . '/includes/payment/mt940.php';
require_once SWPA_DIR . '/includes/payment/matcher.php';
require_once SWPA_DIR . '/includes/payment/store.php';
require_once SWPA_DIR . '/includes/payment/deadline.php';
if (is_admin()) {
    require_once SWPA_DIR . '/includes/admin.php';
    require_once SWPA_DIR . '/includes/admin_event.php';
    require_once SWPA_DIR . '/includes/payment/admin.php';
}

register_activation_hook(__FILE__, function () {
    swpa_register_types();
    swpa_pay_install();
    flush_rewrite_rules();
    $role = get_role('administrator');
    if ($role) {
        $role->add_cap(SWPA_CAP);
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(SWPA_REMINDER_HOOK);
});
