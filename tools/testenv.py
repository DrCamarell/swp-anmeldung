"""Local WordPress test environment for the swp-anmeldung plugin.

  python tools/testenv.py setup   # create %LOCALAPPDATA%/Temp/swpa-wptest (fresh WP + SQLite, port 8098)
  python tools/testenv.py start   # start PHP dev server in background
  python tools/testenv.py stop

WordPress core and the portable PHP are copied/used from the Clubbestellung test env (clubb-wptest),
which is never modified. Mails are written to wp-content/test-mails.txt.
"""
import os, shutil, subprocess, sys, time, secrets, urllib.request, urllib.parse, http.cookiejar
from pathlib import Path

LOCAL = Path(os.environ["LOCALAPPDATA"]) / "Temp"
SRC = LOCAL / "clubb-wptest"
ENV = LOCAL / "swpa-wptest"
WP = ENV / "wordpress"
PHP = SRC / "php" / "php.exe"
PORT = 8098
URL = f"http://127.0.0.1:{PORT}"
PLUGIN = Path(__file__).resolve().parent.parent / "plugin" / "swp-anmeldung"
ADMIN = ("admin", "admin-test-pw")  # local test only

MU = r"""<?php
// TEST ONLY: write mails (and attachments) to files instead of sending.
add_filter('pre_wp_mail', function ($null, $atts) {
    $dir = WP_CONTENT_DIR . '/test-mails';
    @mkdir($dir);
    $att = [];
    foreach ((array) ($atts['attachments'] ?? []) as $f) { $n = $dir . '/' . time() . '_' . basename($f); copy($f, $n); $att[] = basename($n); }
    file_put_contents(WP_CONTENT_DIR . '/test-mails.txt', "=== To: {$atts['to']}\nSubject: {$atts['subject']}\n"
        . implode("\n", (array) $atts['headers']) . ($att ? "\nAttachments: " . implode(', ', $att) : '') . "\n\n{$atts['message']}\n", FILE_APPEND);
    return true;
}, 10, 2);
"""

ROUTER = r"""<?php
$root = __DIR__ . '/wordpress';
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path !== '/' && is_file($root . $path) && !str_ends_with($path, '.php')) return false;
if (str_ends_with($path, '.php') && is_file($root . $path)) { chdir(dirname($root . $path)); $_SERVER['SCRIPT_NAME'] = $path; require $root . $path; return; }
if (is_dir($root . $path) && is_file($root . rtrim($path, '/') . '/index.php')) { chdir($root . rtrim($path, '/')); require $root . rtrim($path, '/') . '/index.php'; return; }
chdir($root); $_SERVER['SCRIPT_NAME'] = '/index.php'; require $root . '/index.php';
"""


def setup():
    if ENV.exists():
        sys.exit(f"{ENV} exists already (delete it by hand to rebuild)")
    src = SRC / "wordpress"
    def ignore(d, names):
        d = Path(d)
        if d == src / "wp-content":
            return [n for n in names if n not in ("plugins", "themes", "index.php", "db.php")]
        if d == src / "wp-content" / "plugins":
            return [n for n in names if n not in ("sqlite-database-integration", "index.php")]
        if d == src / "wp-content" / "themes":
            return [n for n in names if n not in ("twentytwentyfive", "index.php")]
        return []
    shutil.copytree(src, WP, ignore=ignore)
    (WP / "wp-content" / "database").mkdir()
    (WP / "wp-content" / "mu-plugins").mkdir()
    (WP / "wp-content" / "mu-plugins" / "swpa-test.php").write_text(MU, encoding="utf-8")
    (ENV / "router.php").write_text(ROUTER, encoding="utf-8")
    keys = "\n".join(f"define('{k}', '{secrets.token_hex(24)}');" for k in
                     ["AUTH_KEY", "SECURE_AUTH_KEY", "LOGGED_IN_KEY", "NONCE_KEY", "AUTH_SALT", "SECURE_AUTH_SALT", "LOGGED_IN_SALT", "NONCE_SALT"])
    (WP / "wp-config.php").write_text(f"""<?php
define('DB_NAME', 'wp'); define('DB_USER', ''); define('DB_PASSWORD', ''); define('DB_HOST', '');
define('DB_CHARSET', 'utf8mb4'); define('DB_COLLATE', '');
{keys}
$table_prefix = 'wp_';
define('WP_DEBUG', true); define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false);
define('WP_HOME', '{URL}'); define('WP_SITEURL', '{URL}');
define('DISABLE_WP_CRON', true);
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
""", encoding="utf-8")
    link = WP / "wp-content" / "plugins" / "swp-anmeldung"
    subprocess.run(["cmd", "/c", "mklink", "/J", str(link), str(PLUGIN)], check=True, capture_output=True)
    start()
    data = urllib.parse.urlencode({"weblog_title": "SWP Test", "user_name": ADMIN[0], "admin_password": ADMIN[1],
                                   "admin_password2": ADMIN[1], "pw_weak": "1", "admin_email": "admin@example.org",
                                   "blog_public": "0", "language": ""}).encode()
    urllib.request.urlopen(f"{URL}/wp-admin/install.php?step=2", data, timeout=120).read()
    print("installed:", URL, "admin login:", ADMIN[0])


def start():
    try:
        urllib.request.urlopen(URL + "/wp-login.php", timeout=3); print("already running"); return
    except Exception:
        pass
    log = open(ENV / "server.log", "a")
    subprocess.Popen([str(PHP), "-S", f"127.0.0.1:{PORT}", str(ENV / "router.php")], cwd=str(WP),
                     stdout=log, stderr=log, creationflags=0x00000008 | 0x00000200)  # DETACHED, NEW_GROUP
    for _ in range(30):
        try:
            urllib.request.urlopen(URL + "/wp-login.php", timeout=3); print("server up", URL); return
        except Exception:
            time.sleep(0.5)
    sys.exit("server did not start, see server.log")


def stop():
    subprocess.run(["powershell", "-NoProfile", "-Command",
                    f"Get-NetTCPConnection -LocalPort {PORT} -State Listen -ErrorAction SilentlyContinue | "
                    "ForEach-Object { Stop-Process -Id $_.OwningProcess -Force }"])
    print("stopped")


if __name__ == "__main__":
    {"setup": setup, "start": start, "stop": stop}[sys.argv[1]]()
