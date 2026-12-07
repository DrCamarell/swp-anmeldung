<?php
/*
 * Updates from GitHub releases (https://github.com/DrCamarell/swp-anmeldung/releases).
 * The plugin header has "Update URI: https://github.com/DrCamarell/swp-anmeldung", so WordPress does not ask wordpress.org
 * but the filter update_plugins_github.com below. A release needs a tag like v0.1.3 and the asset swp-anmeldung-0.1.3.zip
 * (from tools/build_zip.py). Only the public GitHub API is called (no token, nothing personal is sent).
 */

defined('ABSPATH') || exit;

const SWPA_GITHUB_REPO = 'DrCamarell/swp-anmeldung';

/** Latest release as ['version', 'package', 'url', 'notes', 'date'] or null. Cached 6 h (failures 1 h). */
function swpa_update_release(bool $force = false): ?array {
    $pre = apply_filters('swpa_update_pre_release', null);   // tests
    if ($pre !== null) {
        return $pre ?: null;
    }
    // "Erneut prüfen" (update-core.php?force-check=1) always asks GitHub
    $force = $force || (is_admin() && !empty($_GET['force-check']) && current_user_can('update_plugins'));
    $cached = $force ? false : get_site_transient('swpa_update_release');
    if ($cached !== false) {
        return $cached ?: null;
    }
    $res = wp_remote_get('https://api.github.com/repos/' . SWPA_GITHUB_REPO . '/releases/latest', [
        'timeout' => 10,
        'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'swp-anmeldung/' . SWPA_VERSION],
    ]);
    $rel = null;
    if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200) {
        $j = json_decode(wp_remote_retrieve_body($res), true);
        $ver = ltrim((string) ($j['tag_name'] ?? ''), 'vV');
        $pkg = '';
        foreach ((array) ($j['assets'] ?? []) as $a) {
            if (preg_match('/^swp-anmeldung-[\w.\-]+\.zip$/', (string) ($a['name'] ?? ''))) {
                $pkg = (string) $a['browser_download_url'];
                break;
            }
        }
        if (preg_match('/^\d+\.\d+(\.\d+)?$/', $ver) && str_starts_with($pkg, 'https://github.com/' . SWPA_GITHUB_REPO . '/')) {
            $rel = ['version' => $ver, 'package' => $pkg, 'url' => (string) ($j['html_url'] ?? ''),
                    'notes' => (string) ($j['body'] ?? ''), 'date' => (string) ($j['published_at'] ?? '')];
        }
    }
    set_site_transient('swpa_update_release', $rel ?: [], $rel ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
    return $rel;
}

/** WordPress update check for plugins with Update URI on github.com. */
add_filter('update_plugins_github.com', function ($update, $plugin_data, $plugin_file) {
    if ($plugin_file !== plugin_basename(SWPA_DIR . '/swp-anmeldung.php')) {
        return $update;
    }
    $rel = swpa_update_release();
    if (!$rel) {
        return $update;
    }
    return [
        'slug'         => 'swp-anmeldung',
        'version'      => $rel['version'],   // WordPress offers the update only if this is higher than the installed version
        'url'          => $rel['url'],
        'package'      => $rel['package'],
        'requires_php' => '8.1',
    ];
}, 10, 3);

/** "Details ansehen" in the plugin list: version and release notes. */
add_filter('plugins_api', function ($res, $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'swp-anmeldung') {
        return $res;
    }
    $rel = swpa_update_release();
    if (!$rel) {
        return $res;
    }
    return (object) [
        'name' => 'SWP Anmeldung', 'slug' => 'swp-anmeldung', 'version' => $rel['version'],
        'author' => 'Schildwache Potsdam e.V.', 'homepage' => $rel['url'], 'download_link' => $rel['package'],
        'requires_php' => '8.1', 'last_updated' => $rel['date'],
        'sections' => ['changelog' => '<h4>' . esc_html($rel['version']) . '</h4>' . wpautop(esc_html($rel['notes'] !== '' ? $rel['notes'] : 'Keine Hinweise.'))],
    ];
}, 10, 3);

/** After an update of this plugin: forget the cached release. */
add_action('upgrader_process_complete', function ($upgrader, $opts) {
    if (($opts['type'] ?? '') === 'plugin') {
        delete_site_transient('swpa_update_release');
    }
}, 10, 2);
