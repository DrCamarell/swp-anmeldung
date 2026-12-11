<?php
/*
 * Page caches (IONOS Performance on the club's hosting): pages with the registration form must never be served as a static
 * copy, otherwise visitors see an old form for up to an hour after a plugin update or a change to the event (old items,
 * old consents, old prices). The form pages are excluded from caching, and copies made before are deleted after an update
 * and whenever an event is saved.
 */

defined('ABSPATH') || exit;

const SWPA_IONOS_CACHE = 'cache/ionos-performance';

/** Is the current request a page with the [swp_anmeldung] shortcode? */
function swpa_is_form_request(): bool {
    if (is_admin() || !did_action('wp')) {
        return false;
    }
    $post = get_queried_object();
    return $post instanceof WP_Post && has_shortcode((string) $post->post_content, 'swp_anmeldung');
}

// mark form pages as not cacheable (DONOTCACHEPAGE is honoured by most page caches) and send no-cache headers
add_action('template_redirect', function () {
    if (swpa_is_form_request()) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
    }
}, 0);

// IONOS Performance asks this filter before it stores or serves a copy
add_filter('ionos_performance_skip_cache', function ($skip) {
    if ($skip) {
        return $skip;
    }
    if (swpa_is_form_request()) {
        return true;
    }
    $path = trim((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
    return $path !== '' && in_array($path, swpa_form_page_paths(), true);
});

/** URL paths (without slashes) of all published pages/posts containing the shortcode. Cached until the next purge. */
function swpa_form_page_paths(): array {
    $paths = get_transient('swpa_form_paths');
    if (is_array($paths)) {
        return $paths;
    }
    global $wpdb;
    $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '%[swp_anmeldung%'");
    $paths = [];
    foreach ($ids as $id) {
        $p = trim((string) wp_parse_url((string) get_permalink((int) $id), PHP_URL_PATH), '/');
        if ($p !== '') {
            $paths[] = $p;
        }
    }
    $paths = array_values(array_unique($paths));
    set_transient('swpa_form_paths', $paths, DAY_IN_SECONDS);
    return $paths;
}

/** Delete static copies of the form pages made by IONOS Performance. Returns the number of deleted files. */
function swpa_page_cache_purge(): int {
    delete_transient('swpa_form_paths');
    $base = realpath(WP_CONTENT_DIR . '/' . SWPA_IONOS_CACHE);
    if (!$base || !is_dir($base)) {
        return 0;
    }
    $n = 0;
    foreach (swpa_form_page_paths() as $path) {
        if (!preg_match('#^[\w\-./%]+$#', $path) || str_contains($path, '..')) {
            continue;
        }
        foreach (glob($base . '/*/' . $path, GLOB_ONLYDIR) ?: [] as $dir) {
            $real = realpath($dir);
            if (!$real || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
                continue;
            }
            // only the copy of the page itself (index files), not pages below it
            foreach (glob($real . '/*') ?: [] as $f) {
                if (is_file($f) && @unlink($f)) {
                    $n++;
                }
            }
        }
    }
    return $n;
}

// after an update (any way: GitHub update, ZIP upload, FTP) the first admin request deletes old copies
add_action('admin_init', function () {
    if (get_option('swpa_cache_version') !== SWPA_VERSION) {
        swpa_page_cache_purge();
        update_option('swpa_cache_version', SWPA_VERSION, false);
    }
});

// a page with the form was saved: paths may have changed
add_action('save_post', function ($id, $post) {
    if ($post instanceof WP_Post && has_shortcode((string) $post->post_content, 'swp_anmeldung')) {
        swpa_page_cache_purge();
    }
}, 10, 2);
