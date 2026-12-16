"""Transfer consents only with a matching tournament (local test WP on :8098): DDHF/HEMA Ratings and TdS league.

Run:  <venv-with-playwright>/python tests/consent_test.py
"""
import base64, json, sys
from playwright.sync_api import sync_playwright
from wphelper import php as _php, php_json as _php_json, URL

ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php = lambda c: _php(ADM + c)
php_json = lambda c: _php_json(ADM + c)
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def main():
    s = php_json("""
$o = swpa_event_by_slug('consent-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $r) wp_delete_post($r, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'consent-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'consent-test'; $c['title_de'] = 'Consent-Event'; $c['active'] = true; $c['force_open'] = true;
$id = swpa_event_store(0, $c); $c = swpa_event_cfg($id); $k = [];
foreach ($c['items'] as $it) { if (str_starts_with($it['de'], 'Rapier Offen')) $k['rapier'] = $it['key']; if (str_starts_with($it['de'], 'Seitschwert Anfänger')) $k['beg'] = $it['key'];
  if (str_starts_with($it['de'], 'Spada a la')) $k['bol'] = $it['key']; if (str_starts_with($it['de'], 'Besucher*in Samstag')) $k['vis'] = $it['key']; if (str_starts_with($it['de'], 'Workshop 1')) $k['ws'] = $it['key']; }
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Consent-Test', 'post_name' => 'consent-test-seite', 'post_content' => '[swp_anmeldung event="consent-test" lang="de"]']);
echo json_encode(['id' => $id, 'k' => $k, 'url' => get_permalink($page)]);""")
    eid, k = s["id"], s["k"]

    def errs(items, given):
        inp = {"first": "A", "last": "B", "email": "a@example.org", "nationality": "DE", "club": "C", "hr_id": "000", "ec_name": "N", "ec_phone": "+49 170 123456",
               "bill_name": "A B", "bill_street": "W 1", "bill_zip": "1", "bill_city": "O", "bill_country": "DE", "payment": "transfer", "items": items, "consents": given}
        b = base64.b64encode(json.dumps(inp).encode()).decode()
        return php_json(f"""$c = swpa_event_cfg({eid}); $in = json_decode(base64_decode('{b}'), true);
foreach ($c['questions'] as $q) $in['answers'][$q['key']] = $q['options'][0]['key'];
[$d, $e] = swpa_reg_validate($c, $in, 'de'); echo json_encode(['e' => (object) $e, 'c' => $d['consents']]);""")

    base = {x: "1" for x in ("haftung", "coc", "storno", "privacy")}
    base["photos"] = "no"
    r = errs([k["vis"]], base)
    ok("spectator: no DDHF/TdS consent needed", "consents" not in r["e"], r["e"])
    r = errs([k["ws"]], base)
    ok("workshop only: no DDHF/TdS consent needed", "consents" not in r["e"], r["e"])
    r = errs([k["beg"], k["bol"]], base)
    ok("beginner + Bolognese without TdS consent: rejected", "consents" in r["e"], r["e"])
    r = errs([k["beg"], k["bol"]], {**base, "liga": "1"})
    ok("beginner + Bolognese: TdS consent is enough", "consents" not in r["e"], r["e"])
    ok("... DDHF consent stored as not given", r["c"].get("ddhfhr") == "no", r["c"])
    r = errs([k["rapier"]], {**base, "liga": "1"})
    ok("Rapier Open without DDHF consent: rejected", "consents" in r["e"], r["e"])
    r = errs([k["rapier"]], {**base, "liga": "1", "ddhfhr": "1"})
    ok("Rapier Open with both consents: accepted", "consents" not in r["e"], r["e"])

    # old events (no condition stored) get the conditions for the template keys
    old = php_json(f"""$c = get_post_meta({eid}, '_swpa_cfg', true); foreach ($c['consents'] as &$x) unset($x['when']); unset($x);
update_post_meta({eid}, '_swpa_cfg', $c); $n = swpa_event_cfg({eid}); echo json_encode(array_column($n['consents'], 'when', 'key'));""")
    ok("old event: transfer consents get conditions", old.get("ddhfhr") == "ddhf" and old.get("liga") == "liga" and old.get("coc") == "", old)

    # editor keeps flags and conditions
    san = php_json(f"""$c = swpa_event_cfg({eid}); $raw = ['slug' => 'consent-test', 'title_de' => 'X',
  'items' => [['key' => 'aa11', 'group' => 'tournament', 'de' => 'T', 'liga' => '1']], 'consents' => [['key' => 'bb22', 'de' => 'Z', 'required' => '1', 'when' => 'liga'], ['key' => 'cc33', 'de' => 'Y', 'when' => 'bogus']]];
$x = swpa_event_sanitize($raw, $c); echo json_encode([$x['items'][0]['ddhf'], $x['items'][0]['liga'], $x['consents'][0]['when'], $x['consents'][1]['when']]);""")
    ok("editor: flags and conditions saved", san == [False, True, "liga", ""], san)

    with sync_playwright() as p:
        b = p.chromium.launch(channel="msedge", headless=True)
        pg = b.new_page(viewport={"width": 1280, "height": 900})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(s["url"])
        vis = lambda key: pg.locator(f"input[name='consents[{key}]']").is_visible()
        ok("nothing chosen: DDHF and TdS consents hidden", not vis("ddhfhr") and not vis("liga") and not vis("hranon") and vis("coc"))
        pg.locator(f"input[value='{k['beg']}']").check()
        ok("beginner: only TdS consents shown", vis("liga") and vis("ligaanon") and not vis("ddhfhr") and not vis("hranon"))
        pg.locator(f"input[value='{k['rapier']}']").check()
        ok("plus Rapier Open: DDHF consents shown too", vis("ddhfhr") and vis("hranon") and vis("liga"))
        pg.locator(f"input[value='{k['rapier']}']").uncheck()
        pg.locator(f"input[value='{k['beg']}']").uncheck()
        pg.locator(f"input[value='{k['vis']}']").check()
        ok("spectator: hidden again", not vis("ddhfhr") and not vis("liga"))
        ok("no JS errors", not errors, errors)
        b.close()

    php(f"foreach (swpa_reg_ids({eid}) as $r) wp_delete_post($r, true); wp_delete_post({eid}, true);"
        "foreach (get_posts(['post_type' => 'page', 'name' => 'consent-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);")
    passed = sum(1 for _, c in results if c)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
