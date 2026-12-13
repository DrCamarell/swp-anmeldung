"""TdS event shirt module: validation, price, label, form (Playwright), backend, print CSV in the exact format (local test WP :8098)."""
import csv, io, json, re, sys
import requests
from playwright.sync_api import sync_playwright
from wphelper import php as _php, php_json as _pj, URL
ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php_json = lambda c: _pj(ADM + c)

results = []
def ok(n, c, i=""):
    results.append((n, bool(c))); print(("PASS " if c else "FAIL ") + n + (f" [{i}]" if i and not c else ""))

r = php_json(r"""
$o = swpa_event_by_slug('tds-shirt-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'tds-shirt-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'tds-shirt-test'; $c['title_de'] = 'TdS Shirt-Test'; $c['abbr'] = 'TS'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['shirt'] = array_replace(swpa_shirt_defaults(), ['module' => 'tds', 'on' => true, 'price' => 25, 'max' => 3]);
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id); $s = swpa_shirt_cfg($cfg);
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$t = ''; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') { $t = $it['key']; break; }
$base = ['first' => 'Erika', 'last' => 'Shirt', 'email' => 'erika@example.org', 'nationality' => 'DE', 'club' => 'T', 'hr_id' => '000', 'ec_name' => 'M', 'ec_phone' => '+49 170 0000000',
  'bill_name' => 'E S', 'bill_street' => 'W 1', 'bill_zip' => '12345', 'bill_city' => 'O', 'bill_country' => 'DE', 'payment' => 'transfer', 'items' => [$t], 'answers' => $a, 'consents' => $cs];
$v = function ($shirts) use ($cfg, $base) { [$d, $e] = swpa_reg_validate($cfg, $base + ['shirts' => $shirts], 'de'); return ['d' => $d['shirts'], 'e' => (object) $e]; };
$out = ['id' => $id, 'cuts' => $s['cuts'], 'mod' => $s['module'], 'maxname' => $s['name_max'],
  'ok3' => $v([['size' => 'M', 'fechter' => '2', 'spruch' => '3', 'name' => "  Jörg  O'Neil-Ñ. & Co "]]),
  'ok1' => $v([['size' => '2XL', 'fechter' => '1', 'spruch' => '1', 'name' => 'ignored']]),
  'noname' => $v([['size' => 'M', 'fechter' => '1', 'spruch' => '3', 'name' => '']]),
  'badchar' => $v([['size' => 'M', 'fechter' => '1', 'spruch' => '3', 'name' => 'Jörg <b>']]),
  'long' => $v([['size' => 'M', 'fechter' => '1', 'spruch' => '3', 'name' => str_repeat('a', 25)]]),
  'badf' => $v([['size' => 'M', 'fechter' => '3', 'spruch' => '1']]),
  'bads' => $v([['size' => 'M', 'fechter' => '1', 'spruch' => '4']]),
  'badsize' => $v([['size' => '3XL', 'fechter' => '1', 'spruch' => '1']]),
  'nosize' => $v([['size' => '', 'fechter' => '1', 'spruch' => '3', 'name' => '']]),
  'empty' => $v([['size' => '', 'fechter' => '', 'spruch' => '', 'name' => '']]),
];
$sh = ['cut' => 'unisex', 'size' => 'M', 'fechter' => 2, 'spruch' => 3, 'name' => 'Jörg'];
$out['price'] = swpa_shirt_price($cfg, $sh); $out['label'] = swpa_shirt_label($cfg, $sh, 'de'); $out['label_en'] = swpa_shirt_label($cfg, ['size' => 'S', 'fechter' => 1, 'spruch' => 2] + $sh, 'en');
// registrations: one paid with 2 shirts, one cancelled, one test
$mk = function ($first, $shirts, $extra = []) use ($cfg, $base) { $r = swpa_reg_create($cfg, array_merge($base, ['first' => $first, 'shirts' => $shirts], $extra), 'de'); return $r['id']; };
$r1 = $mk('Anna', [['size' => 'M', 'fechter' => '1', 'spruch' => '3', 'name' => 'Jörg'], ['size' => 'L', 'fechter' => '2', 'spruch' => '1']]);
swpa_reg_set_flag($r1, 'paid', true);
$r2 = $mk('Berta', [['size' => 'S', 'fechter' => '1', 'spruch' => '2']]);
$r3 = $mk('Cora', [['size' => 'XL', 'fechter' => '2', 'spruch' => '1']]); update_post_meta($r3, '_swpa_status', 'cancelled');
$r4 = $mk('=Test', [['size' => 'XS', 'fechter' => '1', 'spruch' => '1']]); update_post_meta($r4, '_swpa_test', 1);
$out['regs'] = [$r1, $r2, $r3, $r4];
$out['stored'] = get_post_meta($r1, '_swpa_data', true)['shirts'];
$out['total_r1'] = (float) get_post_meta($r1, '_swpa_total', true);
$lines = swpa_reg_lines($cfg, swpa_reg_get($r1)); $out['lines'] = array_column($lines, 'label');
$out['csv'] = swpa_shirts_print_rows($cfg);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'TS', 'post_name' => 'tds-shirt-seite', 'post_content' => '[swp_anmeldung event="tds-shirt-test" lang="de"]']);
$out['url'] = get_permalink($page);
echo json_encode($out);""")
ok("TdS shirt: one cut Unisex, sizes XS-2XL", r["mod"] == "tds" and [c["key"] for c in r["cuts"]] == ["unisex"] and r["cuts"][0]["sizes"] == ["XS", "S", "M", "L", "XL", "2XL"], r["cuts"])
ok("slogan 3 with name accepted and normalised", not vars(r["ok3"]["e"]) if False else (r["ok3"]["e"] == {} and r["ok3"]["d"] == [{"cut": "unisex", "size": "M", "fechter": 2, "spruch": 3, "name": "Jörg O'Neil-Ñ. & Co"}]), r["ok3"])
ok("slogan 1: name cleared", r["ok1"]["e"] == {} and r["ok1"]["d"][0]["name"] == "" and r["ok1"]["d"][0]["size"] == "2XL", r["ok1"])
for k, label in [("noname", "slogan 3 without name refused"), ("badchar", "illegal characters refused"), ("long", "25 characters refused"),
                 ("badf", "fencers 3 refused"), ("bads", "slogan 4 refused"), ("badsize", "size 3XL refused"), ("nosize", "missing size refused")]:
    ok(label, "shirts" in r[k]["e"] and r[k]["d"] == [], r[k])
ok("completely empty row ignored", r["empty"]["e"] == {} and r["empty"]["d"] == [], r["empty"])
ok("price per shirt only (no name surcharge)", r["price"] == 25)
ok("label for invoice/mail", r["label"].startswith("Event-Shirt Navy, Gr. M, Fechter 2, Spruch 3 („Hello, my name is Jörg. You defeated my coach"), r["label"])
ok("label EN", "size S" in r["label_en"] and "slogan 2" in r["label_en"] and "I hate to beat you" in r["label_en"], r["label_en"])
ok("two shirts stored with fields", len(r["stored"]) == 2 and r["stored"][1]["fechter"] == 2 and r["stored"][1]["spruch"] == 1)
ok("two shirts add to the total (2 x 25 + ticket)", r["total_r1"] >= 50, r["total_r1"])
ok("invoice lines contain TdS shirts", sum("Event-Shirt Navy" in l for l in r["lines"]) == 2, r["lines"])
rows = r["csv"]
ok("print CSV header exactly", rows[0] == ["Anmeldung", "Teilnehmer", "Schnitt", "Größe", "Anzahl", "Fechter", "Spruch", "Name auf Shirt", "Status"], rows[0])
ok("print CSV: one line per shirt, no cancelled, no test", len(rows) == 4, rows)
ok("print CSV row content", rows[1][1:] == ["Anna Shirt", "Unisex", "M", 1, 1, 3, "Jörg", "bezahlt"] and rows[3][1:] == ["Berta Shirt", "Unisex", "S", 1, 1, 2, "", "offen"], rows[1:])
ok("name only with slogan 3", rows[2][7] == "")

# form + backend (browser)
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); errs = []
    pg.on("pageerror", lambda e: errs.append(str(e)))
    pg.goto(r["url"])
    pg.wait_for_selector(".swpa-tds-preview .tdss-mock")
    ok("configurator heading shown", pg.inner_text(".swpa-tds-title") == "Shirt-Konfigurator", pg.inner_text(".swpa-tds-title"))
    ok("preview visible before adding a shirt", pg.is_visible(".swpa-tds-preview .tdss-mock") and pg.locator(".swpa-shirt-row").count() == 0)
    pg.locator(".swpa-tds-preview .tdss-opt").nth(1).click()        # preview: fencers 2
    pg.locator('.swpa-tds-preview input[name$="s"][value="1"]').check(force=True)   # preview: slogan 1
    t_pre = pg.inner_text("[data-total]")
    pg.click(".swpa-shirt-add")
    pg.wait_for_selector(".swpa-shirt-row .tdss-mock")
    ok("module mounted in the shirt row (mockup canvas)", pg.locator(".swpa-shirt-row .tdss-mock").count() == 1)
    h = pg.eval_on_selector_all('.swpa-shirt-row input[type=hidden][data-f]', "els => Object.fromEntries(els.map(e => [e.dataset.f, e.value]))")
    ok("row takes over the preview choice", h.get("fechter") == "2" and h.get("spruch") == "1", h)
    ok("preview hidden while a shirt row exists", not pg.is_visible(".swpa-tds-preview"))
    ok("size select has XS..2XL", pg.locator('.swpa-shirt-row [data-f="size"] option').all_inner_texts() == ["–", "XS", "S", "M", "L", "XL", "2XL"])
    num = lambda s: float(s.replace("€", "").replace(".", "").replace(",", ".").split()[0])
    t0 = num(pg.inner_text("[data-total]"))
    pg.select_option('.swpa-shirt-row [data-f="size"]', "M")
    ok("price of one shirt in the form total", t0 >= 25 and pg.inner_text(".swpa-shirt-price") != "", (t0, pg.inner_text(".swpa-shirt-price")))
    pg.locator(".swpa-shirt-row .tdss-opt").nth(1).click()          # fencers 2
    pg.locator('.swpa-shirt-row input[name$="s"][value="1"]').check(force=True)   # slogan 1
    h = pg.eval_on_selector_all('.swpa-shirt-row input[type=hidden][data-f]', "els => Object.fromEntries(els.map(e => [e.dataset.f, e.value]))")
    ok("hidden fields follow the module", h.get("fechter") == "2" and h.get("spruch") == "1" and h.get("name") == "", h)
    pg.locator('.swpa-shirt-row input[name$="s"][value="3"]').check(force=True)
    pg.fill(".swpa-shirt-row .tdss-name", "Jörg")
    h = pg.eval_on_selector_all('.swpa-shirt-row input[type=hidden][data-f]', "els => Object.fromEntries(els.map(e => [e.dataset.f, e.value]))")
    ok("name goes into the hidden field", h.get("spruch") == "3" and h.get("name") == "Jörg", h)
    pg.fill(".swpa-shirt-row .tdss-name", "Jörg <x>")
    pg.click(".swpa-submit")
    ok("illegal name stops the submit with the module's message", "Shirt:" in pg.inner_text(".swpa-errors"), pg.inner_text(".swpa-errors"))
    pg.click(".swpa-shirt-del")
    ok("row removed", pg.locator(".swpa-shirt-row").count() == 0)
    ok("preview back after removing the last row", pg.is_visible(".swpa-tds-preview .tdss-mock"))
    ok("preview alone adds nothing to the total", pg.inner_text("[data-total]") == t_pre, (t_pre, pg.inner_text("[data-total]")))
    ok("no JS errors", not errs, errs)
    b.close()
    # backend
    b = pw.chromium.launch(); pg = b.new_page()
    pg.goto(URL + "/wp-login.php"); pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
    pg.goto(URL + f"/wp-admin/admin.php?page=swpa-shirts&event={r['id']}")
    txt = pg.inner_text(".swpa-admin")
    ok("shirts page: TdS columns and counts", "Fechter" in txt and "Spruch" in txt and "CSV für CamarellArts" in txt, txt[:300])
    pg.goto(URL + f"/wp-admin/admin.php?page=swpa-edit&id={r['regs'][0]}&event={r['id']}")
    ok("ticket edit: fencer/slogan selects", pg.locator('select[name="shirts[0][fechter]"]').count() == 1 and pg.locator('select[name="shirts[0][spruch]"]').count() == 1)
    # print CSV download via the admin link
    href = pg.goto(URL + f"/wp-admin/admin.php?page=swpa-shirts&event={r['id']}") and pg.get_attribute("a:has-text('CSV für CamarellArts')", "href")
    resp = pg.request.get(href if href.startswith("http") else URL + href)
    body = resp.body()
    ok("CSV download: plain UTF-8 without BOM", resp.status == 200 and not body.startswith(b"\xef\xbb\xbf") and "text/csv" in resp.headers.get("content-type", ""), resp.status)
    rd = list(csv.reader(io.StringIO(body.decode("utf-8")), delimiter=";"))
    ok("CSV download: header + 3 shirts", rd[0] == ["Anmeldung", "Teilnehmer", "Schnitt", "Größe", "Anzahl", "Fechter", "Spruch", "Name auf Shirt", "Status"] and len(rd) == 4, rd)
    ok("CSV download: umlaut intact", rd[1][7] == "Jörg", rd[1])
    b.close()
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
