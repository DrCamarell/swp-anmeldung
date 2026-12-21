"""Zahlungsfrist (0.3.2): due date, "überfällig", daily job with reminder and cancellation (off by default, never with a
partial payment / cash / test), clean-up of old bank transactions, uninstall, overview filter and CSV. Invented data only.

Run:  <venv>/python tests/deadline_test.py   (after tests/setup_data.py)
"""
import re, sys
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, WP, URL

MAILS = WP / "wp-content" / "test-mails.txt"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


SETUP = r"""
global $wpdb;
foreach (['dl-test', 'dl-test2'] as $slug) { $o = swpa_event_by_slug($slug); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); } }
foreach (['alloc', 'tx', 'import'] as $t) $wpdb->query('DELETE FROM ' . swpa_pay_table($t));
delete_option('swpa_pay_settings'); delete_option('swpa_pay_last_run');
$mkEvent = function ($slug, $abbr, $endDays) {
  $c = swpa_event_template(); $c['slug'] = $slug; $c['title_de'] = 'Fristtest'; $c['abbr'] = $abbr; $c['active'] = true; $c['force_open'] = true;
  $c['end'] = wp_date('Y-m-d', time() + $endDays * DAY_IN_SECONDS); $c['pay_days'] = 14;
  return swpa_event_cfg(swpa_event_store(0, $c));
};
$cfg = $mkEvent('dl-test', 'DLT', 30); $cfg2 = $mkEvent('dl-test2', 'DLS', 4);
$mk = function ($cfg, $k, $first, $last, $pay = 'transfer', $ago = 0) {
  $a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
  $cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
  $t = ''; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') { $t = $it['key']; break; }
  $res = swpa_reg_create($cfg, ['event' => $cfg['slug'], 'first' => $first, 'last' => $last, 'email' => "$k@frist.example", 'nationality' => 'DE', 'club' => '-',
    'hr_id' => '000', 'ec_name' => 'Max', 'ec_phone' => '+49 170 0000000', 'bill_name' => "$first $last", 'bill_street' => 'Weg 1', 'bill_zip' => '12345',
    'bill_city' => 'Ort', 'bill_country' => 'DE', 'payment' => $pay, 'items' => [$t], 'answers' => $a, 'consents' => $cs], 'de');
  if ($ago) { $d = wp_date('Y-m-d H:i:s', time() - $ago * DAY_IN_SECONDS); wp_update_post(['ID' => $res['id'], 'post_date' => $d, 'post_date_gmt' => get_gmt_from_date($d)]); }
  return $res['id'];
};
$ids = ['old' => $mk($cfg, 'old', 'Olga', 'Offen', 'transfer', 20), 'new' => $mk($cfg, 'new', 'Nora', 'Neu'),
        'part' => $mk($cfg, 'part', 'Tina', 'Teil', 'transfer', 20), 'cash' => $mk($cfg, 'cash', 'Bruno', 'Bar', 'cash', 20),
        'test' => $mk($cfg, 'test', 'Toni', 'Test', 'transfer', 20), 'late' => $mk($cfg2, 'late', 'Lara', 'Spaet')];
update_post_meta($ids['test'], '_swpa_test', 1);
// partial bank payment for "part"
$r = swpa_reg_get($ids['part']);
$wpdb->insert(swpa_pay_table('tx'), ['booking_date' => wp_date('Y-m-d'), 'amount_cents' => 1000, 'name' => 'Tina Teil', 'purpose' => 'Teil',
  'status' => 'review', 'proposal' => '{}', 'created' => current_time('mysql')]);
swpa_pay_apply((int) $wpdb->insert_id, [[$ids['part'], 1000]], 0, 'manual');
echo json_encode(['ids' => $ids, 'event' => $cfg['id']]);"""


def state(i):
    return php_json(f"""$r = swpa_reg_get({i}); $st = swpa_pay_state($r); echo json_encode(['key' => $st['key'], 'label' => $st['label'], 'overdue' => $st['overdue'] ?? null,
      'due' => $st['due'] ?? null, 'due_s' => !empty($st['due']) ? wp_date('Y-m-d H:i:s', $st['due']) : '', 'status' => $r['status'],
      'created' => $r['created']]);""")


def main():
    s = php_json(SETUP)
    I = s["ids"]
    MAILS.write_text("", encoding="utf-8")
    st = {k: state(v) for k, v in I.items()}
    exp_old = php_json(f"echo json_encode([wp_date('Y-m-d', swpa_local_ts(swpa_reg_get({I['old']})['created']) + 14 * DAY_IN_SECONDS) . ' 23:59:59']);")[0]
    ok("due = registration + payment term (14 days)", st["old"]["due_s"] == exp_old, (st["old"], exp_old))
    ok("old open transfer is overdue", st["old"]["key"] == "overdue" and st["old"]["label"].startswith("überfällig seit"), st["old"])
    ok("new registration not overdue", st["new"]["key"] == "open" and not st["new"]["overdue"], st["new"])
    ok("partial payment: stays partial, flagged overdue", st["part"]["key"] == "partial" and st["part"]["overdue"], st["part"])
    ok("cash: no due date", st["cash"]["due"] is None and st["cash"]["key"] == "open", st["cash"])
    ok("test registration: no due date", st["test"]["due"] is None, st["test"])
    exp_late = php_json("echo json_encode([wp_date('Y-m-d', time() + 3 * DAY_IN_SECONDS) . ' 23:59:59']);")[0]
    ok("late registration shortly before the event: at least 3 days", st["late"]["due_s"] == exp_late, (st["late"], exp_late))
    php("$s = swpa_pay_settings(); $s['due_min'] = 0; update_option('swpa_pay_settings', $s, false);")
    exp_late2 = php_json("echo json_encode([wp_date('Y-m-d') . ' 23:59:59']);")[0]
    ok("without minimum: never before the registration day (7 days before the event would be earlier)", state(I["late"])["due_s"] == exp_late2, (state(I["late"]), exp_late2))
    php("$s = swpa_pay_settings(); $s['due_before'] = 2; update_option('swpa_pay_settings', $s, false);")
    exp_late3 = php_json(f"""$cfg = swpa_event_cfg(swpa_reg_get({I['late']})['event']); echo json_encode([wp_date('Y-m-d', swpa_pay_event_start($cfg) - 2 * DAY_IN_SECONDS) . ' 23:59:59']);""")[0]
    ok("due 2 days before the first event day", state(I["late"])["due_s"] == exp_late3, (state(I["late"]), exp_late3))
    php("delete_option('swpa_pay_settings');")

    # daily job: off by default
    r = php_json("echo json_encode(swpa_pay_daily_run());")
    ok("default: no reminders, no cancellations", r["reminded"] == 0 and r["cancelled"] == 0 and MAILS.read_text(encoding="utf-8") == "", r)
    php("$s = swpa_pay_settings(); $s['remind'] = '1'; $s['cancel_after'] = 5; update_option('swpa_pay_settings', $s, false);")
    r = php_json("echo json_encode(swpa_pay_daily_run());")
    m = MAILS.read_text(encoding="utf-8")
    ok("reminder sent once, only to the overdue one without payment", r["reminded"] == 1 and "To: old@frist.example" in m and "Zahlungserinnerung" in m
       and m.count("=== To:") == 1, (r, m[:300]))
    r = php_json("echo json_encode(swpa_pay_daily_run());")
    ok("second run: no second reminder", r["reminded"] == 0 and MAILS.read_text(encoding="utf-8").count("=== To:") == 1, r)
    r = php_json("echo json_encode(swpa_pay_daily_run(time() + 4 * DAY_IN_SECONDS));")
    ok("4 days after the reminder: not cancelled yet", r["cancelled"] == 0 and state(I["old"])["status"] == "registered", r)
    r = php_json("echo json_encode(swpa_pay_daily_run(time() + 6 * DAY_IN_SECONDS));")
    ok("after 5 days: cancelled", r["cancelled"] == 1 and state(I["old"])["status"] == "cancelled", r)
    ok("cancellation mail sent", MAILS.read_text(encoding="utf-8").count("=== To: old@frist.example") == 2)
    ok("partial payment never cancelled", state(I["part"])["status"] == "registered")
    ok("cash and test never cancelled", state(I["cash"])["status"] == "registered" and state(I["test"])["status"] == "registered")
    ok("not yet due not cancelled", state(I["new"])["status"] == "registered")
    ok("last run stored", php_json("echo json_encode(get_option('swpa_pay_last_run'));")["cancelled"] == 1)

    # clean-up of old bank transactions without allocation
    ids = php_json(r"""global $wpdb; $t = swpa_pay_table('tx'); $old = wp_date('Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS); $new = wp_date('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS);
$out = [];
foreach ([['unmatched', $old], ['ignored', $old], ['review', $old], ['unmatched', $new]] as $i => [$st, $c]) {
  $wpdb->insert($t, ['booking_date' => substr($c, 0, 10), 'amount_cents' => 777 + $i, 'name' => "Person $i", 'iban' => 'DE02120300000000202051', 'purpose' => "Zweck $i",
    'status' => $st, 'proposal' => '{"notes":["Auftraggeber*in Person"]}', 'created' => $c]);
  $out[] = (int) $wpdb->insert_id;
}
echo json_encode($out);""")
    n = php_json("echo json_encode([swpa_pay_cleanup()]);")[0]
    rows = php_json("global $wpdb; echo json_encode($wpdb->get_results('SELECT id, name, iban, purpose, amount_cents, anonymized, proposal FROM ' . swpa_pay_table('tx') . ' WHERE id IN (" + ",".join(map(str, ids)) + ")', OBJECT_K));")
    a, b, c, d = (rows[str(i)] for i in ids)
    ok("cleanup: 2 old ones (unmatched, ignored)", n == 2, n)
    ok("anonymised: name, IBAN, purpose, notes removed; amount kept", a["name"] == "" and a["iban"] == "" and a["purpose"] == "" and a["anonymized"]
       and a["amount_cents"] in (777, "777") and "Person" not in a["proposal"] and b["anonymized"], (a, b))
    ok("old 'zu prüfen' and recent ones untouched", c["name"] == "Person 2" and d["name"] == "Person 3" and not c["anonymized"], (c, d))
    ok("assigned transaction never touched", php_json(f"global $wpdb; echo json_encode([$wpdb->get_var('SELECT name FROM ' . swpa_pay_table('tx') . \" WHERE name = 'Tina Teil'\")]);")[0] == "Tina Teil")
    php("$s = swpa_pay_settings(); $s['retention_mode'] = 'delete'; $s['retention_days'] = 5; update_option('swpa_pay_settings', $s, false);")
    n = php_json("echo json_encode([swpa_pay_cleanup()]);")[0]
    left = php_json("global $wpdb; echo json_encode($wpdb->get_col('SELECT id FROM ' . swpa_pay_table('tx') . ' WHERE id IN (" + ",".join(map(str, ids)) + ")'));")
    ok("delete mode: recent unmatched one (older than 5 days) deleted, anonymised ones kept", n == 1 and str(ids[3]) not in map(str, left) and str(ids[2]) in map(str, left), (n, left))

    # backend: filter "überfällig", CSV, settings form
    php("$s = swpa_pay_settings(); $s['remind'] = '0'; $s['cancel_after'] = 0; update_option('swpa_pay_settings', $s, false);")
    with sync_playwright() as p:
        b_ = p.chromium.launch(channel="msedge", headless=True)
        pg = b_.new_page(viewport={"width": 1400, "height": 900})
        pg.goto(URL + "/wp-login.php"); pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit"); pg.wait_for_load_state()
        lst = URL + f"/wp-admin/admin.php?page=swpa&event={s['event']}"
        pg.goto(lst + "&paid=overdue")
        body = pg.locator("table.widefat").first.inner_text()
        ok("overview filter 'überfällig': partial one listed, new and cash not", "Teil" in body and "Neu" not in body and "Bar" not in body, body[:400])
        pg.goto(lst)
        ok("overview: overdue note", "überfällig" in pg.content())
        href = pg.locator("a[href*='action=swpa_csv']").first.get_attribute("href").replace("&amp;", "&")
        csv = pg.request.get(href).body().decode("utf-8-sig")
        ok("CSV: column Zahlungsfrist", csv.splitlines()[0].endswith(";Zahlungsfrist"))
        tina = [l for l in csv.splitlines() if "Tina" in l]
        ok("CSV: partial + overdue with due date", tina and "teilweise bezahlt, überfällig" in tina[0] and re.search(r"\d\d\.\d\d\.\d{4}$", tina[0]), tina[:1])
        pg.goto(URL + f"/wp-admin/admin.php?page=swpa-edit&id={I['new']}&event={s['event']}")
        ok("ticket page shows the due date", "Zahlungsfrist:" in pg.locator(".swpa-pay-regbox").inner_text())
        pg.goto(URL + "/wp-admin/admin.php?page=swpa-pay&tab=settings")
        pg.check('input[name="remind"]'); pg.fill('input[name="cancel_after"]', "4"); pg.fill('input[name="due_before"]', "10")
        pg.select_option('select[name="retention_mode"]', "anonymize"); pg.fill('input[name="retention_days"]', "60"); pg.check('input[name="uninstall_delete"]')
        pg.click(".swpa-pay-settings button.button-primary"); pg.wait_for_load_state()
        sv = php_json("echo json_encode(swpa_pay_dl_settings());")
        ok("settings saved", sv["remind"] == "1" and sv["cancel_after"] == 4 and sv["due_before"] == 10 and sv["retention_days"] == 60
           and sv["retention_mode"] == "anonymize" and sv["uninstall_delete"] == "1", sv)
        ok("settings page shows the last run", "Letzter Lauf" in pg.content())
        b_.close()

    # uninstall: only with the setting
    unin = (WP / "wp-content" / "plugins" / "swp-anmeldung" / "uninstall.php").as_posix()
    php("$s = swpa_pay_settings(); $s['uninstall_delete'] = '0'; update_option('swpa_pay_settings', $s, false);")
    php(f"define('WP_UNINSTALL_PLUGIN', 'swp-anmeldung/swp-anmeldung.php'); include '{unin}';")
    left = php_json("global $wpdb; echo json_encode([(int) $wpdb->get_var('SELECT COUNT(*) FROM ' . swpa_pay_table('tx')), get_option('swpa_pay_settings') !== false]);")
    ok("uninstall without the setting keeps the data", left[0] > 0 and left[1], left)
    php("$s = swpa_pay_settings(); $s['uninstall_delete'] = '1'; update_option('swpa_pay_settings', $s, false);")
    gone = php_json(f"""define('WP_UNINSTALL_PLUGIN', 'swp-anmeldung/swp-anmeldung.php'); include '{unin}';
global $wpdb; echo json_encode([$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', swpa_pay_table('tx'))), get_option('swpa_pay_settings'), get_option('swpa_pay_db'),
  (int) $wpdb->get_var("SELECT COUNT(*) FROM {{$wpdb->posts}} WHERE post_type = 'swpa_reg'")]);""")
    ok("uninstall with the setting: tables and settings deleted, registrations kept", gone[0] is None and gone[1] is False and gone[2] is False and gone[3] > 0, gone)
    again = php_json("global $wpdb; echo json_encode([get_option('swpa_pay_db'), (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . swpa_pay_table('tx'))]);")
    ok("tables come back on the next load (plugin still installed here)", again == ["1", 0], again)

    bad = [n for n, c in results if not c]
    print(f"\n{len(results) - len(bad)}/{len(results)} PASS")
    sys.exit(1 if bad else 0)


if __name__ == "__main__":
    main()
