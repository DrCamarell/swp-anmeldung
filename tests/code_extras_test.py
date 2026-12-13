"""Discount codes per extra (buffet, rental, other, shirts): price, invoice lines, old flag "auch Extras", event editor (local test WP :8098).

Run:  <venv-with-playwright>/python tests/code_extras_test.py
"""
import sys
from wphelper import php_json as _pj

ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php_json = lambda c: _pj(ADM + c)
results = []


def ok(n, c, i=""):
    results.append((n, bool(c)))
    print(("PASS " if c else "FAIL ") + n + (f"  [{i}]" if i and not c else ""))


r = php_json(r"""
$o = swpa_event_by_slug('code-extras-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
$c = swpa_event_template(); $c['slug'] = 'code-extras-test'; $c['title_de'] = 'Code-Extras-Test'; $c['abbr'] = 'CX'; $c['active'] = true; $c['force_open'] = true;
$c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS); $c['rank_fee'] = 0;
$sa = $c['days'][0]['key'];
$c['items'][] = ['key' => 'cxrent', 'group' => 'rental', 'day' => $sa, 'de' => 'Leihschwert', 'en' => 'Loaner', 'price' => 20, 'cap' => 0, 'women' => false,
                 'help_de' => '', 'help_en' => '', 'help_url_de' => '', 'help_url_en' => '', 'ddhf' => false, 'liga' => false];
$c['items'][] = ['key' => 'cxother', 'group' => 'other', 'day' => $sa, 'de' => 'Party', 'en' => 'Party', 'price' => 8, 'cap' => 0, 'women' => false,
                 'help_de' => '', 'help_en' => '', 'help_url_de' => '', 'help_url_en' => '', 'ddhf' => false, 'liga' => false];
$c['shirt'] = array_replace(swpa_shirt_defaults(), ['on' => true, 'price' => 25, 'name_price' => 0, 'max' => 3]);
// codes through the backend sanitizer like a save in the event editor (checkbox list, old flag, nothing)
$raw = $c;
$raw['codes'] = [
  ['code' => 'ESSEN', 'label' => 'Orga', 'pct' => '100', 'amount' => '0', 'fixed' => '', 'extras' => ['buffet'], 'type' => 'orga', 'max' => '0'],
  ['code' => 'SHIRT', 'label' => '', 'pct' => '100', 'amount' => '0', 'fixed' => '', 'extras' => ['shirts', 'bogus'], 'type' => 'participant', 'max' => '0'],
  ['code' => 'ALT', 'label' => '', 'pct' => '100', 'amount' => '0', 'fixed' => '', 'extras' => '1', 'type' => 'participant', 'max' => '0'],
  ['code' => 'NUR', 'label' => '', 'pct' => '100', 'amount' => '0', 'fixed' => '', 'type' => 'participant', 'max' => '0'],
  ['code' => 'ZEHN', 'label' => '', 'pct' => '0', 'amount' => '50', 'fixed' => '', 'extras' => ['buffet', 'shirts'], 'type' => 'participant', 'max' => '0'],
  ['code' => 'FEST', 'label' => '', 'pct' => '50', 'amount' => '0', 'fixed' => '20', 'extras' => ['shirts'], 'type' => 'helper', 'max' => '0'],
];
$raw['questions'] = array_map(fn($q) => ['options' => implode("\n", array_map(fn($o) => $o['de'] . '|' . $o['en'], $q['options']))] + $q, $c['questions']);
$raw['shirt'] = $c['shirt']; $raw['day_prices'] = '40; 60';
$clean = swpa_event_sanitize($raw, $c);
$clean['shirt'] = $c['shirt']; $clean['force_open'] = true; $clean['active'] = true; $clean['end'] = $c['end'];
$id = swpa_event_store(0, $clean); $cfg = swpa_event_cfg($id);
$codes = []; foreach ($cfg['codes'] as $x) $codes[$x['code']] = $x['extras'];
$k = fn($group) => array_values(array_filter($cfg['items'], fn($i) => $i['group'] === $group && $i['day'] === $cfg['days'][0]['key']))[0]['key'];
$items = [$k('tournament'), $k('buffet'), 'cxrent', 'cxother'];
$shirts = [['cut' => 'unisex', 'size' => 'M', 'name' => '']];
$p = fn($code) => swpa_reg_price($cfg, $items, $code === '' ? null : swpa_event_code($cfg, $code), $shirts);
$out = ['codes' => $codes, 'base' => $p('')];
foreach (['ESSEN', 'SHIRT', 'ALT', 'NUR', 'ZEHN', 'FEST'] as $x) $out[$x] = $p($x);
// stored discount of an older registration (flag true) keeps its meaning
$out['legacy_flag'] = swpa_reg_price($cfg, $items, ['code' => 'X', 'label' => '', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => true], $shirts);
$out['legacy_none'] = swpa_reg_price($cfg, $items, ['code' => 'X', 'label' => '', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => false], $shirts);
// registrations: invoice lines must add up to the total (discount line includes the shirt)
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$base = ['first' => 'Erika', 'last' => 'Code', 'email' => 'erika@example.org', 'nationality' => 'DE', 'club' => 'T', 'hr_id' => '000', 'ec_name' => 'M', 'ec_phone' => '+49 170 0000000',
  'bill_name' => 'E C', 'bill_street' => 'W 1', 'bill_zip' => '12345', 'bill_city' => 'O', 'bill_country' => 'DE', 'payment' => 'transfer',
  'items' => [$k('tournament'), $k('buffet')], 'answers' => $a, 'consents' => $cs, 'shirts' => [['cut' => 'unisex', 'size' => 'L', 'name' => '']]];
foreach (['SHIRT', 'ESSEN', 'FEST'] as $x) {
  $res = swpa_reg_create($cfg, $base + ['code' => $x], 'de');
  $reg = swpa_reg_get($res['id'] ?? 0);
  $out['reg_' . $x] = $reg ? ['total' => $reg['total'], 'type' => $reg['type'], 'lines' => swpa_reg_lines($cfg, $reg)] : $res;
}
// event editor: checkboxes per extra; an old code (flag true) shows buffet, rental, other ticked
$ed = $cfg; $ed['codes'][] = ['key' => 'oldx', 'code' => 'OLDFLAG', 'label' => '', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => true, 'rank_waive' => false, 'type' => 'participant', 'max' => 0];
ob_start(); swpa_admin_event_form($ed); $html = ob_get_clean();
preg_match_all('/<input type="checkbox" name="cfg\[codes\]\[(\d+)\]\[extras\]\[\]" value="(\w+)"( checked)?/', $html, $m, PREG_SET_ORDER);
$on = []; foreach ($m as $x) { if (!empty($x[3])) $on[$x[1]][] = $x[2]; }
$out['editor'] = ['n' => count($m), 'on' => $on, 'idx' => array_search('OLDFLAG', array_column($ed['codes'], 'code')), 'head' => str_contains($html, 'Rabatt auch auf')];
echo json_encode($out);""")

c = r["codes"]
ok("saved: checkbox list kept, unknown value dropped", c["ESSEN"] == ["buffet"] and c["SHIRT"] == ["shirts"], c)
ok("saved: old flag '1' = buffet, rental, other", c["ALT"] == ["buffet", "rental", "other"], c)
ok("saved: nothing ticked = ticket only", c["NUR"] == [], c)
b = r["base"]
ticket, extras, shirts = b["ticket"], b["extras"], b["shirts"]
ok("base: ticket, extras 15+20+8, shirt 25", extras == 43 and shirts == 25 and b["discount"] == 0 and b["total"] == ticket + 43 + 25, b)
ok("100 % on buffet: ticket + buffet free, rental/other/shirt paid", r["ESSEN"]["discount"] == ticket + 15 and r["ESSEN"]["total"] == 20 + 8 + 25, r["ESSEN"])
ok("100 % on shirts: ticket + shirt free, extras paid", r["SHIRT"]["discount"] == ticket + 25 and r["SHIRT"]["total"] == 43, r["SHIRT"])
ok("old flag: all extras free, shirt paid", r["ALT"]["total"] == 25, r["ALT"])
ok("nothing ticked: only the ticket free", r["NUR"]["total"] == 43 + 25, r["NUR"])
ok("50 EUR on ticket + buffet + shirt (rental/other untouched)", r["ZEHN"]["discount"] == min(50, ticket + 15 + 25) and r["ZEHN"]["total"] == b["total"] - r["ZEHN"]["discount"], r["ZEHN"])
ok("fixed price 20 + 50 % on the shirt", r["FEST"]["total"] == 20 + 43 + 12.5, r["FEST"])
ok("stored discount of older registrations: flag true unchanged", r["legacy_flag"]["total"] == 25, r["legacy_flag"])
ok("stored discount of older registrations: flag false unchanged", r["legacy_none"]["total"] == 43 + 25, r["legacy_none"])
for code, total in [("SHIRT", 15), ("ESSEN", 25), ("FEST", 20 + 15 + 12.5)]:
    reg = r["reg_" + code]
    ok(f"registration with {code}: total {total}", reg.get("total") == total, reg)
    lines = reg.get("lines", [])
    ok(f"registration with {code}: invoice lines add up, no correction line",
       abs(sum(l["price"] or 0 for l in lines) - total) < 0.005 and not any(l["label"] in ("Preisanpassung",) or l["label"].startswith("Freiticket") for l in lines), lines)
e = r["editor"]
ok("editor: column 'Rabatt auch auf' with 4 boxes per code", e["head"] and e["n"] == 4 * 7, e)
ok("editor: old flag shows buffet, rental, other ticked", e["on"].get(str(e["idx"])) == ["buffet", "rental", "other"], e)
ok("editor: SHIRT code shows only shirts ticked", e["on"].get("1") == ["shirts"], e)

# event editor in the browser: tick/untick and save, the event stores exactly the ticked extras
from playwright.sync_api import sync_playwright
from wphelper import URL
eid = php_json("echo json_encode(['id' => swpa_event_by_slug('code-extras-test')['id']]);")["id"]
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(viewport={"width": 1500, "height": 900}); errs = []
    pg.on("pageerror", lambda e: errs.append(str(e)))
    pg.goto(URL + "/wp-login.php"); pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={eid}")
    row = pg.locator("#swpa-rep-codes tbody tr").nth(0)                       # ESSEN: buffet -> rental + shirts
    row.locator('input[value="buffet"]').uncheck(); row.locator('input[value="rental"]').check(); row.locator('input[value="shirts"]').check()
    pg.locator("#swpa-rep-codes").screenshot(path=str(__import__("pathlib").Path(__file__).parent / "shots" / "code_extras_editor.png"))
    pg.click('button.swpa-add[data-rep="codes"]')                           # new code row via the template
    new = pg.locator("#swpa-rep-codes tbody tr").last
    new.locator('input[name$="[code]"]').fill("neu1"); new.locator('input[value="other"]').check(); new.locator('input[value="shirts"]').check()
    pg.locator("button:has-text('Event speichern')").click(); pg.wait_for_load_state("networkidle")
    b.close()
saved = php_json(f"$c = swpa_event_cfg({eid}); $o = []; foreach ($c['codes'] as $x) $o[$x['code']] = $x['extras']; echo json_encode($o);")
ok("editor save: ESSEN now rental + shirts", saved.get("ESSEN") == ["rental", "shirts"], saved)
ok("editor save: untouched codes keep their extras", saved.get("SHIRT") == ["shirts"] and saved.get("ALT") == ["buffet", "rental", "other"] and saved.get("NUR") == [], saved)
ok("editor save: new code row with other + shirts", saved.get("NEU1") == ["other", "shirts"], saved)
ok("editor: no JS errors", not errs, errs)

bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
