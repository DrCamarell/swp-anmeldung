"""Consents-from-template button and deletion of registration data (local test WP on :8098, Edge via Playwright).

Creates its own events 'purge-test' and 'consent-test' with fake data and removes them at the end.
"""
import re, sys
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, WP, URL

LOG = WP / "wp-content" / "debug.log"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


log_start = LOG.stat().st_size if LOG.exists() else 0

# setup: past event with 3 registrations (2 with invoice, 1 without), event with old consent keys
ids = php_json(r"""
foreach (['purge-test', 'consent-test'] as $s) { $e = swpa_event_by_slug($s); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); } }
$cfg = swpa_event_template(); $cfg['slug'] = 'purge-test'; $cfg['title_de'] = 'Purge-Test'; $cfg['end'] = '2025-02-07';
$eid = swpa_event_store(0, $cfg); $cfg = swpa_event_cfg($eid);
$mk = function ($last, $inv) use ($cfg, $eid) {
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "$last, Test"]);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => 'Test', 'last' => $last, 'email' => "$last@example.org", 'nationality' => 'DE', 'club' => 'Club X',
        'ddhf' => 'x', 'hr_id' => '123', 'ec_name' => 'Kontakt', 'ec_phone' => '0331', 'note' => 'geheim', 'bill_name' => "Test $last", 'bill_street' => 'Weg 1', 'bill_zip' => '12345',
        'bill_city' => 'Ort', 'bill_country' => 'Deutschland', 'payment' => 'transfer', 'items' => [$cfg['items'][0]['key']],
        'answers' => ['a' => 'b'], 'consents' => ['photos' => 'yes']]);
    update_post_meta($id, '_swpa_lang', 'de'); update_post_meta($id, '_swpa_total', 40); update_post_meta($id, '_swpa_status', 'registered');
    update_post_meta($id, '_swpa_admin_note', 'intern'); update_post_meta($id, '_swpa_checkin', 1);
    update_post_meta($id, '_swpa_mails', [['date' => '2025-01-01', 'subject' => 'x', 'user' => 1]]);
    if ($inv) { swpa_invoice_create($id); }
    return $id;
};
$a = $mk('Alpha', true); $b = $mk('Beta', true); $c = $mk('Gamma', false);
$c2 = swpa_event_template(); $c2['slug'] = 'consent-test'; $c2['title_de'] = 'Consent-Test';
$c2['consents'] = [['key' => 'ddhf', 'type' => 'check', 'required' => true, 'url' => '', 'de' => 'alt DDHF', 'en' => 'old'],
                   ['key' => 'privacy', 'type' => 'check', 'required' => true, 'url' => '', 'de' => 'alt Datenschutz', 'en' => 'old']];
$c2['items'] = [['key' => 'olditem', 'group' => 'workshop', 'day' => $c2['days'][1]['key'], 'de' => 'Workshop Sonntag', 'en' => 'Workshop Sunday', 'price' => 0, 'cap' => 0, 'women' => false]];
$cid = swpa_event_store(0, $c2);
echo json_encode(['eid' => $eid, 'a' => $a, 'b' => $b, 'c' => $c, 'cid' => $cid,
                  'due' => wp_date('Y-m-d', swpa_event_purge_due_ts(swpa_event_cfg($eid)))]);
""")
EID, CID = ids["eid"], ids["cid"]
ok("purge due = end + 12 months", ids["due"] == "2026-02-07", ids["due"])

with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    page = b.new_context(viewport={"width": 1400, "height": 1000}).new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")

    # consents from template
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={CID}")
    ok("editor says consents differ", "Weicht von der aktuellen Vorlage ab" in page.content())
    page.once("dialog", lambda d: d.dismiss())
    page.locator("button.swpa-consents-tpl").click(); page.wait_for_timeout(800)
    keys = php_json(f"echo json_encode(array_column(swpa_event_cfg({CID})['consents'], 'key'));")
    ok("cancel in confirm keeps consents", keys == ["ddhf", "privacy"], keys)
    page.once("dialog", lambda d: d.accept())
    page.locator("button.swpa-consents-tpl").click(); page.wait_for_load_state("networkidle")
    keys = php_json(f"echo json_encode(array_column(swpa_event_cfg({CID})['consents'], 'key'));")
    tpl = php_json("echo json_encode(array_column(swpa_event_template()['consents'], 'key'));")
    ok("consents replaced by template", keys == tpl, keys)
    ok("success notice + 'entspricht'", "aus der aktuellen Vorlage übernommen" in page.content() and "Entspricht der Vorlage" in page.content())

    # items from template
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={CID}")
    ok("items button enabled without registrations", page.locator("button.swpa-items-tpl").is_enabled())
    page.once("dialog", lambda d: d.accept())
    page.locator("button.swpa-items-tpl").click(); page.wait_for_load_state("networkidle")
    it = php_json(f"""$c = swpa_event_cfg({CID}); $t = swpa_event_template(); $dk = array_column($c['days'], 'key');
    echo json_encode(['labels' => array_column($c['items'], 'de'), 'tpl' => array_column($t['items'], 'de'),
      'days_ok' => !array_filter($c['items'], fn($i) => !in_array($i['day'], $dk, true)),
      'rental' => array_values(array_map(fn($i) => array_search($i['day'], $dk), array_filter($c['items'], fn($i) => $i['group'] === 'rental')))]);""")
    ok("items replaced by template", it["labels"] == it["tpl"], it["labels"])
    ok("item days mapped to the event's days", it["days_ok"])
    ok("template without rental", it["rental"] == [], it["rental"])
    ok("items notice", "Positionen aus der aktuellen Vorlage übernommen" in page.content())
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={EID}")
    ok("items button disabled with registrations", page.locator("button.swpa-items-tpl").is_disabled())
    r = php(f"echo swpa_event_items_from_template({EID});")
    ok("items from template refused with registrations", r.strip() == "itemsused", r)

    # purge reminder + deletion
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa")
    ok("purge reminder on overview", "Speicherfrist" in page.content() and "Purge-Test" in page.content())
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={EID}")
    ok("purge box shows due date", "07.02.2026" in page.content())
    page.once("dialog", lambda d: d.accept())
    page.locator("button.swpa-purge-btn").click(); page.wait_for_load_state("networkidle")
    ok("purge result notice", "2 Anmeldungen mit Rechnung" in page.content() and "1 ohne Rechnung" in page.content())
    st = php_json(f"""$a = swpa_reg_get({ids['a']}); echo json_encode(['a' => $a, 'note' => get_post_meta({ids['a']}, '_swpa_admin_note', true),
        'mails' => get_post_meta({ids['a']}, '_swpa_mails', true), 'c' => (bool) get_post({ids['c']}), 'pdf' => substr((string) swpa_invoice_pdf({ids['a']}), 0, 4),
        'purged' => swpa_event_cfg({EID})['purged'], 'due' => count(swpa_events_purge_due())]);""")
    d = st["a"]["data"]
    ok("personal fields removed", not any(k in d for k in ("email", "nationality", "ddhf", "hr_id", "ec_name", "ec_phone", "note", "answers", "consents")), list(d))
    ok("invoice fields kept", d.get("bill_name") == "Test Alpha" and d.get("last") == "Alpha" and d.get("items") and st["a"]["invoice"])
    ok("note/mails/checkin removed", not st["note"] and not st["mails"] and not st["a"]["checkin"])
    ok("registration without invoice deleted", not st["c"])
    ok("invoice PDF still renders", st["pdf"] == "%PDF", st["pdf"])
    ok("event marked purged, no reminder", st["purged"] != "" and st["due"] == 0)
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&id={ids['a']}")
    ok("ticket shows purged notice", "Personendaten am" in page.content())
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa")
    ok("reminder gone", "Purge-Test" not in page.content() or "Speicherfrist" not in page.content())
    ok("no JS errors", not js_errors, "; ".join(js_errors)[:300])
    b.close()

php(r"""foreach (['purge-test', 'consent-test'] as $s) { $e = swpa_event_by_slug($s); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); } }""")
log = LOG.read_text(encoding="utf-8", errors="replace")[log_start:] if LOG.exists() else ""
ok("no PHP errors/warnings in debug.log", not re.search(r"PHP (Fatal|Warning|Notice|Deprecated|Parse)", log), log[:500])
n = sum(1 for _, c in results if c)
print(f"\n{n}/{len(results)} passed")
sys.exit(0 if n == len(results) else 1)
