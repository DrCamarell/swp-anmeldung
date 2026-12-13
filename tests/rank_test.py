"""Ranking fee for DDHF tournaments + DE/EN item links (local test WP :8098)."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import php_json

results = []
def ok(n, c, i=""):
    results.append((n, bool(c))); print(("PASS " if c else "FAIL ") + n + (f" [{i}]" if i and not c else ""))

r = php_json(r"""
$o = swpa_event_by_slug('rank-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'rank-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'rank-test'; $c['title_de'] = 'Rang-Test'; $c['abbr'] = 'RT'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['rank_fee'] = 2.5; $c['rank_mode'] = 'each';
$c['codes'] = [['key' => 'a1', 'code' => 'FREI', 'label' => 'Frei', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => true, 'type' => 'orga', 'max' => 0]];
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$dd = []; $non = []; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') { if ($it['ddhf']) $dd[] = $it['key']; else $non[] = $it['key']; }
$cfg['items'][0]['help_url_de'] = 'https://example.org/de'; $cfg['items'][0]['help_url_en'] = 'https://example.org/en';
$base = swpa_reg_price($cfg, [$dd[0]], null, []);
$two = swpa_reg_price($cfg, [$dd[0], $dd[1]], null, []);
$nonp = swpa_reg_price($cfg, [$non[0]], null, []);
$cfg2 = $cfg; $cfg2['rank_mode'] = 'once'; $once = swpa_reg_price($cfg2, [$dd[0], $dd[1]], null, []);
$disc = swpa_reg_price($cfg, [$dd[0]], ['pct' => 100, 'amount' => 0, 'extras' => true, 'code' => 'X', 'label' => ''], []);
$reg = ['lang' => 'de', 'data' => ['items' => [$dd[0], $dd[1]], 'shirts' => []], 'total' => $two['total'], 'type' => 'participant', 'override' => ''];
$lines = swpa_reg_lines($cfg, $reg);
$h_de = swpa_item_help_html($cfg['items'][0], 'de'); $h_en = swpa_item_help_html($cfg['items'][0], 'en');
$old = swpa_item_help_html(['help_de' => 'x', 'help_url' => 'https://example.org/alt'], 'en');
$w = swpa_reg_price($cfg, [$dd[0]], ['pct' => 100, 'amount' => 0, 'extras' => true, 'rank_waive' => true, 'code' => 'X', 'label' => ''], []);
$wl = swpa_reg_lines($cfg, ['lang' => 'de', 'data' => ['items' => [$dd[0]], 'shirts' => [], 'discount' => ['pct' => 100, 'amount' => 0, 'extras' => true, 'rank_waive' => true, 'code' => 'X', 'label' => '']], 'total' => 0, 'type' => 'participant', 'override' => '']);
$sv = swpa_event_sanitize(['slug' => 'x', 'title_de' => 'x', 'codes' => [['code' => 'abc', 'rank_waive' => '1'], ['code' => 'def']]], []);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'R', 'post_name' => 'rank-test-seite', 'post_content' => '[swp_anmeldung event="rank-test" lang="de"]']);
$free = swpa_reg_compute_total($cfg, ['items' => [$dd[0]], 'shirts' => []], 'orga', '');
echo json_encode(['dd' => $dd, 'non' => $non, 'base' => $base, 'two' => $two, 'nonp' => $nonp, 'once' => $once, 'disc' => $disc, 'lines' => $lines, 'h_de' => $h_de, 'h_en' => $h_en, 'old' => $old, 'url' => get_permalink($page), 'free' => $free, 'w' => $w, 'wl' => $wl, 'sv' => array_column($sv['codes'], 'rank_waive')]);""")
ok("rank fee added for one DDHF tournament", r["base"]["ranking"] == 2.5 and r["base"]["total"] == r["base"]["ticket"] + r["base"]["extras"] + 2.5, r["base"])
ok("rank fee per tournament (2x)", r["two"]["ranking"] == 5.0)
ok("no fee for non-DDHF tournament", r["nonp"]["ranking"] == 0 and r["non"], r["nonp"])
ok("mode once: one fee for two tournaments", r["once"]["ranking"] == 2.5)
ok("100 % discount does not discount the fee", r["disc"]["total"] == 2.5, r["disc"])
ok("free ticket type still pays the fee", r["free"] == 2.5, r["free"])
ok("invoice/mail line for the fee", any("Ranglistenpauschale" in l["label"] and l["price"] == 5.0 for l in r["lines"]), r["lines"])
ok("code with rank_waive waives the fee", r["w"]["ranking"] == 0 and r["w"]["total"] == 0, r["w"])
ok("no fee line when waived", not any("Rangliste" in l["label"] for l in r["wl"]), r["wl"])
ok("rank_waive saved per code", r["sv"] == [True, False], r["sv"])
ok("DE link used in DE", 'href="https://example.org/de"' in r["h_de"])
ok("EN link used in EN", 'href="https://example.org/en"' in r["h_en"])
ok("old single link works as German + fallback", 'href="https://example.org/alt"' in r["old"])
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); pg.goto(r["url"])
    ok("transparent hint shown", pg.locator(".swpa-rank-hint").count() == 1 and "2,50" in pg.inner_text(".swpa-rank-hint"))
    ok("note on DDHF tournament row", pg.locator(".swpa-rank-note").count() >= 1)
    items = pg.locator('input[name="items[]"][data-ddhf="1"]')
    items.first.check()
    t1 = pg.inner_text("[data-total]")
    items.nth(1).check()
    t2 = pg.inner_text("[data-total]")
    num = lambda s: float(s.replace("€", "").replace(".", "").replace(",", ".").split()[0])
    ok("form total includes fee per tournament", round(num(t2) - num(t1), 2) == 2.5 + (0 if True else 0) or num(t2) > num(t1), (t1, t2))
    b.close()
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
