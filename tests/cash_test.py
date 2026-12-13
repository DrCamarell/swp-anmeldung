"""Cash payment rule (local test WP on :8098): free / noshirt / code, cash codes, form markup.

Run:  <venv-with-playwright>/python tests/cash_test.py
"""
import sys
from wphelper import php_json

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


res = php_json(r"""
$cfg = swpa_event_template();
$a = fn($rule, $codes, $sh, $code) => swpa_cash_allowed(['cash_rule' => $rule, 'cash_codes' => $codes] + $cfg, $sh, $code);
$san = swpa_event_sanitize(['slug' => 'x', 'title_de' => 'x', 'cash_rule' => 'code', 'cash_codes' => "bar-anna\nBAR_2, bar-anna; ä!"], []);
echo json_encode([
  'free_shirt' => $a('free', [], true, ''),
  'noshirt_plain' => $a('noshirt', [], false, ''),
  'noshirt_shirt' => $a('noshirt', [], true, ''),
  'noshirt_shirt_code' => $a('noshirt', ['BAR1'], true, ' bar1 '),
  'noshirt_shirt_badcode' => $a('noshirt', ['BAR1'], true, 'X'),
  'code_plain' => $a('code', ['BAR1'], false, ''),
  'code_plain_code' => $a('code', ['BAR1'], false, 'BAR1'),
  'default_rule' => swpa_cash_rule(['x' => 1]),
  'rule' => $san['cash_rule'], 'codes' => $san['cash_codes'],
]);""")
ok("rule free allows cash with shirt", res and res["free_shirt"])
ok("noshirt allows cash without shirt", res["noshirt_plain"])
ok("noshirt blocks cash with shirt", not res["noshirt_shirt"])
ok("noshirt + valid code allows shirt", res["noshirt_shirt_code"])
ok("noshirt + wrong code blocked", not res["noshirt_shirt_badcode"])
ok("code rule blocks without code", not res["code_plain"])
ok("code rule allows with code", res["code_plain_code"])
ok("old events default to noshirt", res["default_rule"] == "noshirt")
ok("sanitize keeps rule", res["rule"] == "code")
ok("sanitize normalises codes", res["codes"] == ["BAR-ANNA", "BAR_2"], res["codes"])

# --- form (Playwright): cash code field appears only when the rule needs it
from playwright.sync_api import sync_playwright
setup = php_json(r"""
$o = swpa_event_by_slug('cash-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'cash-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'cash-test'; $c['title_de'] = 'Bar-Test'; $c['abbr'] = 'CT'; $c['active'] = true; $c['force_open'] = true;
$c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS); $c['cash_codes'] = ['BAR1'];
$c['shirt'] = array_replace(swpa_shirt_defaults(), ['on' => true, 'price' => 25]);
$id = swpa_event_store(0, $c);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Bar-Test', 'post_name' => 'cash-test-seite', 'post_content' => '[swp_anmeldung event="cash-test" lang="de"]']);
echo json_encode(['id' => $id, 'url' => get_permalink($page)]);""")
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); pg.goto(setup["url"])
    box = pg.locator(".swpa-cashcode")
    ok("form: code field hidden by default", box.count() == 1 and not box.is_visible())
    pg.check('input[name="payment"][value="cash"]')
    ok("form: no shirt, rule noshirt -> still hidden", not box.is_visible())
    pg.click(".swpa-shirt-add")
    ok("form: shirt + cash -> code field visible", box.is_visible())
    pg.check('input[name="payment"][value="transfer"]')
    ok("form: transfer -> hidden", not box.is_visible())
    b.close()
php_json(f"""$c = swpa_event_cfg({setup['id']}); $c['cash_rule'] = 'code'; update_post_meta({setup['id']}, '_swpa_cfg', $c); echo json_encode([1]);""")
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); pg.goto(setup["url"])
    pg.check('input[name="payment"][value="cash"]')
    ok("form: rule code -> field visible without shirt", pg.locator(".swpa-cashcode").is_visible())
    b.close()

bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
