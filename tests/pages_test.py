"""Registration pages created from the event list (DE + EN, published, cross-linked) on the local test WP on :8098."""
import sys, urllib.request
from wphelper import php as _php, php_json as _php_json, URL

ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php = lambda c: _php(ADM + c)
php_json = lambda c: _php_json(ADM + c)

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def cleanup():
    php("""$e = swpa_event_by_slug('test'); foreach (swpa_event_form_pages($e['id']) as $p) wp_delete_post($p->ID, true);""")


def main():
    cleanup()
    r = php_json("""wp_set_current_user(1); $e = swpa_event_by_slug('test'); $r = swpa_event_create_form_pages($e);
$o = ['created' => $r['created']];
foreach ($r['pages'] as $l => $p) $o[$l] = ['status' => $p->post_status, 'name' => $p->post_name, 'title' => $p->post_title,
    'url' => get_permalink($p), 'content' => get_post($p->ID)->post_content];
echo json_encode($o);""")
    ok("two pages created", r.get("created") == 2, r)
    de, en = r.get("de", {}), r.get("en", {})
    ok("pages published", de.get("status") == "publish" and en.get("status") == "publish", r)
    ok("slugs anmeldung-/registration-<event>", de.get("name") == "anmeldung-test" and en.get("name") == "registration-test", r)
    ok("DE page has DE shortcode", '[swp_anmeldung event="test" lang="de"]' in de.get("content", ""))
    ok("EN page has EN shortcode", '[swp_anmeldung event="test" lang="en"]' in en.get("content", ""))
    ok("DE links to EN page", f'href="{en.get("url")}"' in de.get("content", ""), de.get("content"))
    ok("EN links to DE page", f'href="{de.get("url")}"' in en.get("content", ""), en.get("content"))

    again = php_json("""$e = swpa_event_by_slug('test'); echo json_encode([swpa_event_create_form_pages($e)['created']]);""")
    ok("second call creates nothing", again == [0], again)

    with urllib.request.urlopen(de["url"]) as resp:
        html = resp.read().decode("utf-8")
        cc = resp.headers.get("Cache-Control", "")
    ok("DE page shows the form", 'class="swpa-form' in html or "swpa-form" in html)
    ok("DE page not cached", "no-cache" in cc or "no-store" in cc, cc)
    with urllib.request.urlopen(en["url"]) as resp:
        html = resp.read().decode("utf-8")
    ok("EN page shows EN form", 'data-lang="en"' in html)

    cell = php("""$e = swpa_event_by_slug('test'); echo swpa_admin_event_pages_cell($e, fn($a, $x = []) => '#');""")
    ok("list shows page links, no create button", "anmeldung-test" in cell and "swpa-pages-btn" not in cell, cell)

    php("""$e = swpa_event_by_slug('test'); wp_trash_post(swpa_event_form_pages($e['id'])['en']->ID);""")
    cell = php("""$e = swpa_event_by_slug('test'); echo swpa_admin_event_pages_cell($e, fn($a, $x = []) => '#');""")
    ok("trashed page: button for the missing one", "Fehlende Anmeldeseite anlegen" in cell, cell)
    php("""$e = swpa_event_by_slug('test'); foreach (get_posts(['post_type'=>'page','post_status'=>'trash','meta_key'=>'_swpa_form_event','meta_value'=>(string)$e['id']]) as $p) wp_delete_post($p->ID, true);""")
    cleanup()

    passed = sum(1 for _, c in results if c)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
