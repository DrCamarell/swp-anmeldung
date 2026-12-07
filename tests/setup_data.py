"""Activate the plugin and create the test event 'test' (+ 'closed') and the form pages DE/EN in the local test WP."""
from wphelper import php

print(php(r"""
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$r = activate_plugin('swp-anmeldung/swp-anmeldung.php');
if (is_wp_error($r)) { echo 'ACTIVATE ERROR: ' . $r->get_error_message(); exit(1); }
update_option('permalink_structure', '/%postname%/');
function mk_event($slug, $title, $active, $close = '') {
    $ids = get_posts(['post_type' => 'swpa_event', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_swpa_slug', 'meta_value' => $slug]);
    $id = $ids ? $ids[0] : wp_insert_post(['post_type' => 'swpa_event', 'post_status' => 'publish', 'post_title' => $title]);
    $cfg = $ids ? get_post_meta($id, '_swpa_cfg', true) : swpa_event_template();
    $cfg['slug'] = $slug; $cfg['title_de'] = $title; $cfg['title_en'] = $title; $cfg['active'] = $active;
    $cfg['open'] = '2026-01-01T00:00'; $cfg['close'] = $close;
    update_post_meta($id, '_swpa_cfg', $cfg);
    update_post_meta($id, '_swpa_slug', $slug);
    return $id;
}
$e = mk_event('test', 'Testturnier 2027', true);
mk_event('closed', 'Geschlossenes Event', true, '2026-02-01T00:00');
foreach (['anmeldung' => '[swp_anmeldung event="test"]', 'registration' => '[swp_anmeldung event="test" lang="en"]',
          'anmeldung-zu' => '[swp_anmeldung event="closed"]'] as $slug => $sc) {
    if (!get_page_by_path($slug)) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug, 'post_content' => $sc]);
}
update_option('swpa_settings', ['name' => 'Testverein e.V.', 'street' => 'Teststr. 1', 'city' => '12345 Teststadt', 'taxno' => '000/000/00000',
    'tax_note' => 'Testhinweis Steuer.', 'holder' => 'Testverein e.V.', 'bank' => 'Testbank', 'iban' => 'DE00 0000 0000 0000 0000 00', 'bic' => 'TESTDEXX',
    'prefix' => 'TST', 'notify' => 'orga@example.org', 'reply_to' => 'orga@example.org']);
flush_rewrite_rules();
echo "ok event $e";
"""))
