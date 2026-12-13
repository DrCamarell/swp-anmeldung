"""Workshop prices: workshop only fixed, tournament + workshop on another day, same day (local test WP :8098)."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import php_json

results = []
def ok(n, c, i=""):
    results.append((n, bool(c))); print(("PASS " if c else "FAIL ") + n + (f" [{i}]" if i and not c else ""))

r = php_json(r"""
$o = swpa_event_by_slug('ws-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'ws-test-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'ws-test'; $c['title_de'] = 'WS-Test'; $c['abbr'] = 'WT'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['day_prices'] = [40, 60]; $c['workshop_price'] = 30; $c['workshop_combo'] = 50;
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$d1 = $cfg['days'][0]['key']; $d2 = $cfg['days'][1]['key'];
$pick = function ($group, $day) use ($cfg) { foreach ($cfg['items'] as $it) if ($it['group'] === $group && $it['day'] === $day && $it['price'] == 0) return $it['key']; return null; };
$t1 = $pick('tournament', $d1); $t2 = $pick('tournament', $d2); $w1 = $pick('workshop', $d1); $w2 = $pick('workshop', $d2);
$tk = fn($items) => swpa_reg_ticket($cfg, array_values(array_filter($items)));
$cfg0 = $cfg; $cfg0['workshop_price'] = ''; $cfg0['workshop_combo'] = '';
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'W', 'post_name' => 'ws-test-seite', 'post_content' => '[swp_anmeldung event="ws-test" lang="de"]']);
echo json_encode(['w_only' => $tk([$w1]), 't1' => $tk([$t1]), 't1w1' => $tk([$t1, $w1]), 't2w1' => $tk([$t2, $w1]), 't1t2' => $tk([$t1, $t2]),
  'old_pct' => swpa_reg_ticket($cfg0, [$w1]), 'old_mixed' => swpa_reg_ticket($cfg0, [$t2, $w1]), 'has_w2' => (bool) $w2, 'url' => get_permalink($page), 't2' => $t2, 'w1' => $w1,
  'lbl' => array_column(swpa_reg_lines($cfg, ['lang' => 'de', 'data' => ['items' => array_values(array_filter([$t2, $w1]))], 'total' => 50, 'type' => 'participant', 'override' => '']), 'label'),
  'lblw' => array_column(swpa_reg_lines($cfg, ['lang' => 'de', 'data' => ['items' => array_values(array_filter([$w1]))], 'total' => 30, 'type' => 'participant', 'override' => '']), 'label')]);""")
ok("workshop only = 30", r["w_only"] == 30, r)
ok("tournament only = 1-day price", r["t1"] == 40)
ok("tournament + workshop same day = day ticket 40", r["t1w1"] == 40, r["t1w1"])
ok("tournament other day + workshop = 50", r["t2w1"] == 50, r["t2w1"])
ok("tournament on both days = 60", r["t1t2"] == 60)
ok("unset prices keep the old percentage logic (50 % of 40 = 20)", r["old_pct"] == 20 and r["old_mixed"] == 60, (r["old_pct"], r["old_mixed"]))
ok("invoice label for combo", any("Workshop an einem anderen Tag" in l for l in r["lbl"]), r["lbl"])
ok("invoice label for workshop only", any("nur Workshop, ohne Turnier" in l for l in r["lblw"]), r["lblw"])
with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); pg.goto(r["url"])
    txt = pg.inner_text(".swpa-form .swpa-hint")
    ok("form hint shows fixed prices", "30,00" in txt and "50,00" in txt, txt)
    bp = pg.inner_text(".swpa-baseprice")
    ok("base price box at the top", "Grundticketpreis" in bp and "40,00" in bp and "60,00" in bp and "individuell" in bp, bp)
    pg.screenshot(path="shots/baseprice.png", clip={"x": 0, "y": 0, "width": 900, "height": 500})
    num = lambda s: float(s.replace("€", "").replace(".", "").replace(",", ".").split()[0])
    pg.check(f'input[name="items[]"][value="{r["w1"]}"]')
    ok("live total workshop only", num(pg.inner_text("[data-total]")) == 30, pg.inner_text("[data-total]"))
    pg.check(f'input[name="items[]"][value="{r["t2"]}"]')
    ok("live total tournament other day + workshop", num(pg.inner_text("[data-total]")) == 50, pg.inner_text("[data-total]"))
    b.close()
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
