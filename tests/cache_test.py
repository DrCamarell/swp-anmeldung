"""Page cache handling (IONOS Performance) on the local test WP on :8098: form pages not cached, old copies deleted."""
import sys, urllib.request
from wphelper import php, php_json, WP, URL

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


BASE = WP / "wp-content" / "cache" / "ionos-performance" / "127.0.0.1"


def fake_copies():
    files = {}
    for path in ("anmeldung", "registration", "andere-seite"):
        d = BASE / path
        d.mkdir(parents=True, exist_ok=True)
        f = d / "index.html"
        f.write_text("<html>alte Kopie</html>", encoding="utf-8")
        files[path] = f
    sub = BASE / "anmeldung" / "unterseite"
    sub.mkdir(parents=True, exist_ok=True)
    (sub / "index.html").write_text("x", encoding="utf-8")
    files["sub"] = sub / "index.html"
    return files


def main():
    paths = php_json("delete_transient('swpa_form_paths'); echo json_encode(swpa_form_page_paths());")
    ok("form pages found by shortcode", "anmeldung" in paths and "registration" in paths, paths)
    ok("page without form not listed", "andere-seite" not in paths, paths)

    f = fake_copies()
    n = php("echo swpa_page_cache_purge();").strip()
    ok("purge deletes copies of the form pages", not f["anmeldung"].exists() and not f["registration"].exists(), n)
    ok("purge keeps other pages", f["andere-seite"].exists())
    ok("purge keeps pages below a form page", f["sub"].exists())

    f = fake_copies()
    php("update_option('swpa_cache_version', '0.0.1'); do_action('admin_init');")
    ok("first admin request after an update purges", not f["anmeldung"].exists())
    ok("version remembered", php("echo get_option('swpa_cache_version');").strip() == php("echo SWPA_VERSION;").strip())
    f = fake_copies()
    php("do_action('admin_init');")
    ok("no purge without version change", f["anmeldung"].exists())

    php("$e = swpa_event_by_slug('test'); swpa_event_store($e['id'], swpa_event_cfg($e['id']));")
    ok("saving an event purges", not f["anmeldung"].exists())

    skip = php_json("""
$_SERVER['REQUEST_URI'] = '/anmeldung/'; $a = apply_filters('ionos_performance_skip_cache', false);
$_SERVER['REQUEST_URI'] = '/andere-seite/'; $b = apply_filters('ionos_performance_skip_cache', false);
echo json_encode([$a, $b]);""")
    ok("IONOS skip filter: form page skipped", skip[0] is True, skip)
    ok("IONOS skip filter: other page cached", skip[1] is False, skip)

    with urllib.request.urlopen(URL + "/anmeldung/") as r:
        cc = r.headers.get("Cache-Control", "")
    ok("form page sends no-cache headers", "no-cache" in cc or "no-store" in cc, cc)

    for p in ("anmeldung", "registration", "andere-seite"):
        for x in sorted((BASE / p).rglob("*"), reverse=True):
            x.unlink() if x.is_file() else x.rmdir()
        (BASE / p).rmdir()

    passed = sum(1 for _, c in results if c)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
