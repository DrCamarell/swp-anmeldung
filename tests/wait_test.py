"""Ticket-type caps and waiting list (local test WP :8098)."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import php_json as _pj, URL, WP
ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php_json = lambda c: _pj(ADM + c)
results = []
def ok(n, c, i=""):
    results.append((n, bool(c))); print(("PASS " if c else "FAIL ") + n + (f" [{i}]" if i and not c else ""))
MF = WP / "wp-content" / "test-mails.txt"
if MF.exists(): MF.unlink()

r = php_json(r"""
$o = swpa_event_by_slug('wait-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (get_posts(['post_type' => 'page', 'name' => 'wait-seite', 'post_status' => 'any', 'numberposts' => -1]) as $p) wp_delete_post($p->ID, true);
$c = swpa_event_template(); $c['slug'] = 'wait-test'; $c['title_de'] = 'Warte-Test'; $c['abbr'] = 'WT'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['shirt']['on'] = false; $c['type_caps'] = ['participant' => 2, 'orga' => 0];
$c['codes'] = [['code' => 'ORGA1', 'label' => 'o', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => false, 'rank_waive' => false, 'type' => 'helper', 'max' => 0]];
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$t = ''; foreach ($cfg['items'] as $it) if ($it['group'] === 'other') { $t = $it['key']; break; }
$base = ['first' => 'Erika', 'last' => 'Warte', 'email' => 'erika@example.org', 'nationality' => 'DE', 'club' => 'T', 'hr_id' => '000', 'ec_name' => 'M', 'ec_phone' => '+49 170 0000000',
  'bill_name' => 'E W', 'bill_street' => 'W 1', 'bill_zip' => '12345', 'bill_city' => 'O', 'bill_country' => 'DE', 'payment' => 'transfer', 'items' => [$t], 'answers' => $a, 'consents' => $cs];
$mk = fn($f, $x = []) => swpa_reg_create($cfg, array_merge($base, ['first' => $f], $x), 'de');
$o = ['id' => $id, 'cap' => swpa_event_cfg($id)['type_caps']];
$o['a'] = $mk('A')['ok']; $o['b'] = $mk('B')['ok']; $c3 = $mk('C'); $o['c'] = $c3;
$o['helper_ok'] = $mk('H', ['code' => 'ORGA1'])['ok'];
$regs = swpa_reg_ids($id); update_post_meta($regs[0], '_swpa_status', 'cancelled');
$o['after_cancel'] = $mk('D')['ok'];
$o['counts'] = swpa_type_counts($id);
$w1 = swpa_wait_add($cfg, ['first' => 'Wanda', 'last' => 'Liste', 'email' => 'wanda@example.org', 'note' => 'Rapier', 'page' => 'https://evil.example/x', 'lang' => 'de'], 'de');
$w2 = swpa_wait_add($cfg, ['first' => 'Wanda', 'last' => 'Liste', 'email' => 'WANDA@example.org'], 'de');
$w3 = swpa_wait_add($cfg, ['first' => '', 'last' => 'x', 'email' => 'bad'], 'de');
$w4 = swpa_wait_add($cfg, ['first' => 'Willi', 'last' => 'Liste', 'email' => 'willi@example.org', 'page' => home_url('/anmeldung/'), 'lang' => 'en'], 'en');
$o['w'] = [$w1, $w2, $w3['ok'], $w4];
$o['list'] = swpa_wait_get($id);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'WS', 'post_name' => 'wait-seite', 'post_content' => '[swp_anmeldung event="wait-test" lang="de"]']);
$o['url'] = get_permalink($page);
echo json_encode($o);""")
ok("type cap saved", r["cap"].get("participant") == 2, r["cap"])
ok("first two tickets accepted", r["a"] and r["b"])
ok("third participant refused with waitlist flag", r["c"]["ok"] is False and r["c"].get("waitlist") is True and "type" in r["c"]["errors"], r["c"])
ok("other ticket type (helper via code) unaffected by cap", r["helper_ok"])
ok("cancelled ticket frees a place", r["after_cancel"])
ok("counts per type", r["counts"].get("participant") == 2 and r["counts"].get("helper") == 1, r["counts"])
ok("waitlist: add, duplicate (case-insensitive) and invalid", r["w"][0]["ok"] and r["w"][0]["pos"] == 1 and r["w"][1]["dup"] and r["w"][2] is False and r["w"][3]["pos"] == 2, r["w"])
ok("foreign host page URL dropped, own kept", r["list"][0]["page"] == "" and r["list"][1]["page"].endswith("/anmeldung/"), r["list"])

with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page()
    pg.goto(r["url"])
    ok("waitlist box hidden at first", not pg.locator(".swpa-wait").is_visible())
    # fill the form minimally via direct API call to see waitlist flag, then use the box
    pg.evaluate("""() => { const f = document.querySelector('form.swpa-form'); f.querySelector('[name=first]').value='Paula'; f.querySelector('[name=last]').value='Platz'; f.querySelector('[name=email]').value='paula@example.org'; }""")
    pg.evaluate("() => { document.querySelector('.swpa-wait').hidden = false; }")
    pg.fill('[name="wait_note"]', "Egal")
    pg.click(".swpa-wait-btn")
    pg.wait_for_selector(".swpa-done:not([hidden])")
    ok("form flow: confirmation text shown", "Warteliste" in pg.inner_text(".swpa-done"), pg.inner_text(".swpa-done"))
    # login + admin page
    pg.goto(URL + "/wp-login.php"); pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
    pg.goto(URL + f"/wp-admin/admin.php?page=swpa-wait&event={r['id']}")
    t = pg.inner_text(".swpa-admin")
    ok("admin page lists the three people and type usage", all(x in t for x in ["Wanda", "Willi", "Paula"]) and "2 / 2" in t, t[:400])
    pg.locator("tr:has-text('Willi') button:has-text('Platz frei')").click()
    ok("invite sets status", "eingeladen" in pg.inner_text("tr:has-text('Willi')"))
    pg.locator("tr:has-text('Wanda') button:has-text('Löschen')").click()
    ok("entry removed", "Wanda" not in pg.inner_text(".swpa-admin"))
    b.close()
m = MF.read_text(encoding="utf-8") if MF.exists() else ""
ok("confirmation mail to waiting person", "paula@example.org" in m and "Warteliste" in m)
ok("invite mail (English) with form link", "willi@example.org" in m and "A place is free" in m and "/anmeldung/" in m)
p = php_json("$c = swpa_event_by_slug('wait-test'); echo json_encode(['n' => swpa_wait_purge($c['id']), 'after' => swpa_wait_get($c['id'])]);")
ok("purge deletes the list", p["n"] == 2 and p["after"] == [], p)
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
