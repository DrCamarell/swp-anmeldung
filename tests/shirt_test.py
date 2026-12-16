"""Event shirt (local test WP on :8098): settings, deadline, prices, validation, backend, overview/CSV and the form (Playwright).

Run:  <venv-with-playwright>/python tests/shirt_test.py
"""
import base64, json, sys
from pathlib import Path
from playwright.sync_api import sync_playwright
from wphelper import php as _php, php_json as _php_json, URL
from form_test import answer_questions, fill_billing, consents, item

ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php = lambda c: _php(ADM + c)
php_json = lambda c: _php_json(ADM + c)
SHOTS = Path(__file__).parent / "shots"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def b64(o):
    return base64.b64encode(json.dumps(o).encode()).decode()


def setup():
    """Event 'shirt-test' (open, last day in 30 days), shirt on (25 €, text +5 €, max 3), a back mockup and a page with the form."""
    return php_json("""
$o = swpa_event_by_slug('shirt-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $r) wp_delete_post($r, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'shirt-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$q = (array) get_option('swpa_invoice_seq', []); unset($q['ST' . wp_date('Y')], $q['ST' . wp_date('Y', time() + 30 * DAY_IN_SECONDS)]); update_option('swpa_invoice_seq', $q, false);
$c = swpa_event_template(); $c['slug'] = 'shirt-test'; $c['title_de'] = 'Shirt-Event'; $c['title_en'] = 'Shirt event'; $c['abbr'] = 'ST';
$c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['codes'] = [['key' => 'frei1', 'code' => 'FREI', 'label' => 'Frei', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => true, 'type' => 'participant', 'max' => 0]];
// mockup image (simple PNG) in the media library
$im = imagecreatetruecolor(400, 500); imagefill($im, 0, 0, imagecolorallocate($im, 30, 50, 110)); ob_start(); imagepng($im); $png = ob_get_clean();
$up = wp_upload_bits('shirt-back-test.png', null, $png);
$att = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Shirt hinten (Test)', 'post_status' => 'inherit'], $up['file']);
require_once ABSPATH . 'wp-admin/includes/image.php'; wp_update_attachment_metadata($att, wp_generate_attachment_metadata($att, $up['file']));
$c['shirt'] = array_replace(swpa_shirt_defaults(), ['on' => true, 'price' => 25, 'name_price' => 5, 'max' => 3, 'img_back' => $att]);
$id = swpa_event_store(0, $c);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Shirt-Test', 'post_name' => 'shirt-test-seite',
    'post_content' => '[swp_anmeldung event="shirt-test" lang="de"]']);
echo json_encode(['id' => $id, 'att' => $att, 'url' => get_permalink($page)]);""")


def base_in(eid, shirts, **kw):
    return php_json(f"""$c = swpa_event_cfg({eid}); $a = []; foreach ($c['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$s = []; foreach ($c['consents'] as $x) $s[$x['key']] = 'yes'; $t = '';
foreach ($c['items'] as $it) if ($it['group'] === 'tournament') {{ $t = $it['key']; break; }}
echo json_encode(['event' => 'shirt-test', 'lang' => 'de', 'first' => 'Erika', 'last' => 'Shirt', 'email' => 'erika@example.org', 'nationality' => 'DE',
  'club' => 'Testclub', 'hr_id' => '000', 'ec_name' => 'Max', 'ec_phone' => '+49 170 0000000', 'bill_name' => 'Erika Shirt', 'bill_street' => 'Weg 1',
  'bill_zip' => '12345', 'bill_city' => 'Ort', 'bill_country' => 'DE', 'payment' => 'transfer', 'items' => [$t], 'answers' => $a, 'consents' => $s,
  'shirts' => json_decode(base64_decode('{b64(shirts)}'), true)] + json_decode(base64_decode('{b64(kw or {})}'), true));""")


def validate(eid, inp):
    return php_json(f"""$c = swpa_event_cfg({eid}); [$d, $e] = swpa_reg_validate($c, json_decode(base64_decode('{b64(inp)}'), true), 'de');
echo json_encode(['d' => $d, 'e' => (object) $e, 'price' => swpa_reg_price($c, $d['items'], $d['discount'], $d['shirts'])]);""")


def main():
    s = setup()
    eid = s["id"]

    # settings, defaults, deadline
    cfg = php_json(f"$c = swpa_event_cfg({eid}); echo json_encode(['s' => swpa_shirt_cfg($c), 'until' => wp_date('Y-m-d', swpa_shirt_until_ts($c)), "
                   f"'want' => wp_date('Y-m-d', time() + 16 * DAY_IN_SECONDS), 'open' => swpa_shirt_open($c)]);")
    ok("two default cuts (Unisex, Tailliert)", [c["de"] for c in cfg["s"]["cuts"]] == ["Unisex", "Tailliert"], cfg["s"]["cuts"])
    ok("deadline = last day minus 14 days", cfg["until"] == cfg["want"], cfg)
    ok("shirt order open", cfg["open"] is True)
    old = php_json("$c = swpa_event_template(); unset($c['shirt']); echo json_encode(swpa_shirt_cfg($c));")
    ok("events without shirt settings: shirt off, TdS shirt type", old["on"] is False and old["module"] == "tds" and len(old["cuts"]) == 1)

    # validation and prices
    two = [{"cut": "unisex", "size": "M", "name": "Erika"}, {"cut": "fitted", "size": "S", "name": ""}]
    v = validate(eid, base_in(eid, two))
    ok("two shirts accepted", not v["e"] and len(v["d"]["shirts"]) == 2, v["e"])
    ok("shirt prices: 25 + 5 (text) + 25", v["price"]["shirts"] == 55, v["price"])
    ok("total = ticket 40 + shirts 55", v["price"]["total"] == 95, v["price"])
    v = validate(eid, base_in(eid, [{"cut": "fitted", "size": "3XL", "name": ""}]))
    ok("size not in cut rejected", "shirts" in v["e"], v["e"])
    v = validate(eid, base_in(eid, [{"cut": "unisex", "size": "M", "name": ""}] * 4))
    ok("more than max (3) rejected", "shirts" in v["e"], v["e"])
    v = validate(eid, base_in(eid, [{"cut": "unisex", "size": "L", "name": "X" * 40}]))
    ok("text cut to max length (15)", v["d"]["shirts"][0]["name"] == "X" * 15, v["d"]["shirts"])
    v = validate(eid, base_in(eid, [{"cut": "unisex", "size": "", "name": ""}]))
    ok("empty row ignored", not v["e"] and v["d"]["shirts"] == [], v)
    v = validate(eid, base_in(eid, [{"cut": "unisex", "size": "M", "name": ""}], code="FREI"))
    ok("100 % code incl. extras: shirt still paid", v["price"]["total"] == 25, v["price"])
    lines = php_json(f"""$c = swpa_event_cfg({eid}); $d = ['items' => [], 'shirts' => json_decode(base64_decode('{b64(two)}'), true)];
$reg = ['data' => $d, 'lang' => 'de', 'total' => swpa_reg_compute_total($c, $d, 'helper', ''), 'type' => 'helper', 'override' => ''];
echo json_encode(['total' => $reg['total'], 'lines' => swpa_reg_lines($c, $reg), 'en' => swpa_shirt_label($c, $d['shirts'][0], 'en')]);""")
    ok("free ticket type pays its shirts", lines["total"] == 55, lines)
    ok("invoice line with cut, size and text", any(l["label"] == "Event-Shirt Unisex, Gr. M, Aufdruck: „Erika“" and l["price"] == 30 for l in lines["lines"]), lines["lines"])
    ok("English label", lines["en"] == "Event shirt Unisex, size M, print: “Erika”", lines["en"])

    # form markup
    html = php("echo do_shortcode('[swp_anmeldung event=\"shirt-test\" lang=\"de\"]');")
    ok("form has shirt section with mockup", "swpa-shirts" in html and "swpa-mockup-back" in html and "swpa-print" in html)
    ok("beginner item shows requirement hint", "weniger als 2 Jahre Fechterfahrung" in html)
    ok("discount field hint (judge/orga/instructor, ask the team)", "Kampfrichter*innen-, Orga- und Instruktor*innen-Tickets" in html)

    # browser: add shirts, live preview, total, submit
    with sync_playwright() as p:
        b = p.chromium.launch(channel="msedge", headless=True)
        pg = b.new_page(viewport={"width": 1280, "height": 900})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_rl_%'\"); wp_cache_flush();")
        pg.goto(s["url"])
        item(pg, "Rapier Offen").check()
        pg.click(".swpa-shirt-add")
        pg.click(".swpa-shirt-add")
        rows = pg.locator(".swpa-shirt-row")
        ok("two shirt rows added", rows.count() == 2)
        rows.nth(0).locator("[data-f=cut]").select_option("unisex")
        sizes = rows.nth(0).locator("[data-f=size] option").all_inner_texts()
        ok("sizes follow the cut", "3XL" in sizes, sizes)
        rows.nth(0).locator("[data-f=size]").select_option("M")
        rows.nth(0).locator("[data-f=name]").fill("Erika")
        ok("live preview shows the text", pg.locator(".swpa-print").text_content() == "Erika" and "swpa-print-on" in pg.locator(".swpa-print").get_attribute("class"))
        rows.nth(1).locator("[data-f=cut]").select_option("fitted")
        rows.nth(1).locator("[data-f=size]").select_option("S")
        pg.wait_for_timeout(100)
        ok("total incl. shirts 40 + 30 + 25", pg.locator("[data-total]").inner_text().strip().startswith("95,00"), pg.locator("[data-total]").inner_text())
        pg.click(".swpa-shirt-add")
        ok("max 3 shirts: add button hidden", rows.count() == 3 and pg.locator(".swpa-shirt-add").is_hidden())
        rows.nth(2).locator(".swpa-shirt-del").click()
        ok("remove a shirt row", rows.count() == 2)
        pg.screenshot(path=str(SHOTS / "shirt_form.png"), full_page=True)
        for k, v in {"first": "Erika", "last": "Shirtform", "email": "shirtform@example.org", "nationality": "deutsch", "club": "Testverein", "hr_id": "000"}.items():
            pg.fill(f"input[name={k}]", v)
        answer_questions(pg)
        pg.fill("input[name=ec_name]", "Max Notfall")
        pg.fill("input[name=ec_phone]", "+49 170 1234567")
        fill_billing(pg)
        consents(pg)
        pg.click(".swpa-submit")
        pg.wait_for_selector(".swpa-done:not([hidden])", timeout=30000)
        ok("no JS errors", not errors, errors)
        b.close()
    reg = php_json(f"""$o = null; foreach (swpa_reg_ids({eid}) as $r) {{ $x = swpa_reg_get($r); if ($x['data']['last'] === 'Shirtform') $o = $x; }} echo json_encode($o);""")
    ok("registration saved with two shirts", reg and reg["data"]["shirts"] == [{"cut": "unisex", "size": "M", "name": "Erika"}, {"cut": "fitted", "size": "S", "name": ""}], reg and reg["data"].get("shirts"))
    ok("stored total 95", reg and reg["total"] == 95, reg and reg["total"])

    # overview page and CSV rows
    page = php(f"wp_set_current_user(1); $_REQUEST['event'] = {eid}; ob_start(); swpa_admin_shirts_page(); echo ob_get_clean();")
    ok("overview: counts per cut and size", "Unisex" in page and "M: <strong>1</strong>" in page and "S: <strong>1</strong>" in page, page[:600])
    ok("overview: row with text", "Erika</td>" in page)
    rows = php_json(f"echo json_encode(array_map(fn($r) => [$r['cut'], $r['size'], $r['name']], swpa_shirt_rows(swpa_event_cfg({eid}))));")
    ok("shirt rows for CSV", rows == [["Unisex", "M", "Erika"], ["Tailliert", "S", ""]], rows)

    # deadline passed: no shirt section, public validation rejects, backend still saves
    php(f"$c = swpa_event_cfg({eid}); $c['shirt']['until'] = wp_date('Y-m-d', time() - DAY_IN_SECONDS); swpa_event_store({eid}, $c);")
    html = php("echo do_shortcode('[swp_anmeldung event=\"shirt-test\" lang=\"de\"]');")
    ok("after deadline: no shirt section", "swpa-shirts" not in html and "<form" in html)
    v = validate(eid, base_in(eid, [{"cut": "unisex", "size": "M", "name": ""}]))
    ok("after deadline: public order rejected", "shirts_closed" in v["e"], v["e"])
    adm = php_json(f"""$c = swpa_event_cfg({eid}); $id = 0; foreach (swpa_reg_ids({eid}) as $r) if (swpa_reg_get($r)['data']['last'] === 'Shirtform') $id = $r;
$x = swpa_reg_get($id); $in = $x['data']; $in['type'] = 'participant'; $in['status'] = 'registered'; $in['lang'] = 'de';
$in['shirts'][] = ['cut' => 'unisex', 'size' => 'XL', 'name' => 'Nachtrag']; $in['shirts'][] = ['cut' => 'unisex', 'size' => '', 'name' => ''];
$res = swpa_reg_save_admin($c, $id, $in); echo json_encode(['ok' => $res['ok'], 'n' => count(swpa_reg_get($id)['data']['shirts']), 'total' => swpa_reg_get($id)['total']]);""")
    ok("backend adds a shirt after the deadline", adm["ok"] and adm["n"] == 3 and adm["total"] == 125, adm)

    # editor sanitize
    san = php_json(f"""$c = swpa_event_cfg({eid}); $raw = ['slug' => 'shirt-test', 'title_de' => 'Shirt-Event',
  'shirt' => ['on' => '1', 'de' => 'Turniershirt', 'price' => '22,50', 'name_price' => '4', 'name_max' => '12', 'max' => '2', 'until' => '2030-01-20', 'text_color' => '#000000', 'text_y' => '30'],
  'shirt_cuts' => [['key' => 'unisex', 'de' => 'Unisex', 'en' => 'Unisex', 'sizes' => 'S, M , L,M'], ['key' => '', 'de' => 'Kinder', 'en' => 'Kids', 'sizes' => '128,140'], ['de' => '', 'sizes' => 'X']]];
echo json_encode(swpa_event_sanitize($raw, $c)['shirt']);""")
    ok("editor: price with comma, sizes trimmed and unique", san["price"] == 22.5 and san["cuts"][0]["sizes"] == ["S", "M", "L"], san)
    ok("editor: new cut gets a key, empty cut dropped", len(san["cuts"]) == 2 and san["cuts"][1]["key"] and san["cuts"][0]["key"] == "unisex", san["cuts"])
    ok("editor: deadline, text settings", san["until"] == "2030-01-20" and san["text_color"] == "#000000" and san["text_y"] == 30, san)

    php(f"foreach (swpa_reg_ids({eid}) as $r) wp_delete_post($r, true); wp_delete_post({eid}, true); wp_delete_attachment({s['att']}, true);"
        "foreach (get_posts(['post_type' => 'page', 'name' => 'shirt-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);")
    passed = sum(1 for _, c in results if c)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
