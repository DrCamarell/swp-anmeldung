"""Update check via GitHub releases (local test WP on :8098). Does not install anything: the plugin folder in the
test env is a junction to the sources, an upgrade would replace it."""
import sys
from wphelper import php_json

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def check(version):
    return php_json(r"""
add_filter('swpa_update_pre_release', fn() => ['version' => '%s', 'package' => 'https://github.com/DrCamarell/swp-anmeldung/releases/download/v%s/swp-anmeldung-%s.zip',
    'url' => 'https://github.com/DrCamarell/swp-anmeldung/releases/tag/v%s', 'notes' => "Neu: <b>Test</b>", 'date' => '2026-12-08T10:00:00Z']);
delete_site_transient('update_plugins');
wp_update_plugins();
$t = get_site_transient('update_plugins');
$f = plugin_basename(SWPA_DIR . '/swp-anmeldung.php');
$info = apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'swp-anmeldung']);
echo json_encode(['file' => $f, 'resp' => $t->response[$f] ?? null, 'noupd' => isset($t->no_update[$f]),
                  'info' => $info ?: null]);
""" % ((version,) * 4))


# no release on GitHub (or not reachable): no crash, null
real = php_json("delete_site_transient('swpa_update_release'); echo json_encode(['rel' => swpa_update_release(true), 'v' => SWPA_VERSION]);")
ok("real GitHub check returns release or null without error", real["rel"] is None or "version" in real["rel"], real)

hi = check("9.9.9")
ok("plugin file detected", hi["file"].endswith("swp-anmeldung.php"), hi["file"])
ok("higher version offered as update", hi["resp"] and hi["resp"]["new_version"] == "9.9.9", hi["resp"])
ok("package URL from release", hi["resp"] and hi["resp"]["package"].endswith("swp-anmeldung-9.9.9.zip"))
ok("details: changelog escaped", hi["info"] and "&lt;b&gt;Test" in hi["info"]["sections"]["changelog"], hi["info"])

lo = check("0.0.1")
ok("lower version: no update offered", lo["resp"] is None and lo["noupd"], lo)

# "Erneut prüfen" bypasses the 6 h cache (stale cached release must be replaced by the real one)
fc = php_json(r"""
set_site_transient('swpa_update_release', ['version' => '0.0.1', 'package' => '', 'url' => '', 'notes' => '', 'date' => ''], HOUR_IN_SECONDS);
$cached = swpa_update_release()['version'];
wp_set_current_user(1); $GLOBALS['current_screen'] = new class { function in_admin($a = null) { return true; } }; $_GET['force-check'] = '1';
$r = swpa_update_release();
echo json_encode(['cached' => $cached, 'forced' => $r['version'] ?? null]);
""")
ok("normal check uses cache", fc["cached"] == "0.0.1", fc)
ok("force-check asks GitHub again", fc["forced"] not in (None, "0.0.1"), fc)

# GitHub API rate-limited (shared hosting IP): fallback via the releases/latest redirect
fb = php_json(r"""
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (str_contains($url, 'api.github.com')) return ['headers' => [], 'body' => '{"message":"API rate limit exceeded"}', 'response' => ['code' => 403, 'message' => 'Forbidden'], 'cookies' => [], 'filename' => null];
    if (str_ends_with($url, '/releases/latest')) return ['headers' => ['location' => 'https://github.com/DrCamarell/swp-anmeldung/releases/tag/v9.8.7'], 'body' => '', 'response' => ['code' => 302, 'message' => 'Found'], 'cookies' => [], 'filename' => null];
    return $pre;
}, 10, 3);
delete_site_transient('swpa_update_release');
$r = swpa_update_release(true);
$bad = null;
remove_all_filters('pre_http_request');
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (str_contains($url, 'api.github.com')) return ['headers' => [], 'body' => '', 'response' => ['code' => 403, 'message' => 'x'], 'cookies' => [], 'filename' => null];
    return ['headers' => ['location' => 'https://evil.example/releases/tag/v9.9.9'], 'body' => '', 'response' => ['code' => 302, 'message' => 'x'], 'cookies' => [], 'filename' => null];
}, 10, 3);
$bad = swpa_update_from_redirect();
echo json_encode(['r' => $r, 'bad' => $bad]);
""")
ok("API rate-limited: version from releases/latest redirect", fb["r"] and fb["r"]["version"] == "9.8.7", fb)
ok("fallback package URL", fb["r"] and fb["r"]["package"] == "https://github.com/DrCamarell/swp-anmeldung/releases/download/v9.8.7/swp-anmeldung-9.8.7.zip", fb)
ok("fallback ignores foreign redirects", fb["bad"] is None, fb)
real2 = php_json("echo json_encode(swpa_update_from_redirect());")
ok("real redirect fallback finds the latest release", real2 and real2["version"].count(".") >= 1, real2)

php_json("delete_site_transient('swpa_update_release'); delete_site_transient('update_plugins'); echo '[]';")
n = sum(1 for _, c in results if c)
print(f"\n{n}/{len(results)} passed")
sys.exit(0 if n == len(results) else 1)
