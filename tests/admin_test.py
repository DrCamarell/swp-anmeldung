"""Backend smoke/function test (local test WP on :8098, Edge via Playwright).

Run after tests/setup_data.py and tests/form_test.py (needs registrations in event "test").
"""
import re, sys
from pathlib import Path
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, WP, URL

SHOTS = Path(__file__).parent / "shots"
SHOTS.mkdir(exist_ok=True)
LOG = WP / "wp-content" / "debug.log"
MAILS = WP / "wp-content" / "test-mails.txt"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def no_php_error(page, name):
    html = page.content()
    bad = re.search(r"(Fatal error|Parse error|Warning</b>|Notice</b>|kritischen Fehler|critical error)", html)
    ok(f"{name}: no PHP error on page", not bad, bad.group(0) if bad else "")


log_start = LOG.stat().st_size if LOG.exists() else 0
mail_start = MAILS.stat().st_size if MAILS.exists() else 0
ev = php_json("echo json_encode(swpa_event_by_slug('test'));")
EID = ev["id"]

with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    ctx = b.new_context(viewport={"width": 1400, "height": 1000}, accept_downloads=True)
    page = ctx.new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")

    # overview
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={EID}")
    no_php_error(page, "overview")
    ok("overview lists registrations", page.locator("table").count() >= 1 and "TST" in page.content())
    page.screenshot(path=str(SHOTS / "admin_overview.png"), full_page=True)

    # capacity card: traffic light thresholds and one bar per limited item/type
    lv = php_json("echo json_encode([swpa_capacity_level(0, 10), swpa_capacity_level(6, 10), swpa_capacity_level(7, 10), swpa_capacity_level(8, 10), swpa_capacity_level(9, 10), swpa_capacity_level(12, 10)]);")
    ok("capacity levels green/yellow/red", lv == ["green", "green", "yellow", "yellow", "red", "red"], lv)
    n_lim = php_json(f"$c = swpa_event_cfg({EID}); echo json_encode([count(array_filter($c['items'], fn($i) => (int) $i['cap'] > 0)) + count(array_filter(array_keys(SWPA_TYPES), fn($k) => swpa_type_cap($c, $k) > 0))]);")[0]
    bars = page.locator(".swpa-card-capacity .swpa-bar").count()
    ok("capacity card has one bar per limited position", bars == n_lim, f"{bars} bars, {n_lim} limited")
    # temporarily limit two items and a ticket type (one full, others roomy), check colours, then restore the config
    php(f"""$id = {EID}; $raw = get_post_meta($id, '_swpa_cfg', true); update_option('swpa_test_cfg_backup', $raw);
$st = swpa_event_stats(swpa_event_cfg($id)); $c = $raw;
$c['items'][0]['cap'] = max(1, $st['items'][$c['items'][0]['key']] ?? 0);
$c['items'][1]['cap'] = 1000;
$c['type_caps'] = ['participant' => 1000];
update_post_meta($id, '_swpa_cfg', $c);""")
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={EID}")
    no_php_error(page, "overview with capacities")
    card = page.locator(".swpa-card-capacity")
    ok("capacity card shows 3 bars", card.locator(".swpa-bar").count() == 3, card.locator(".swpa-bar").count())
    ok("full item is red", card.locator(".swpa-bar-red").count() >= 1)
    ok("roomy items are green", card.locator(".swpa-bar-green").count() >= 2)
    ok("type bar labelled", "Ticketart: " in card.inner_text())
    card.screenshot(path=str(SHOTS / "admin_capacity.png"))
    php(f"update_post_meta({EID}, '_swpa_cfg', get_option('swpa_test_cfg_backup')); delete_option('swpa_test_cfg_backup');")
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={EID}")

    # toggle paid via AJAX on first row
    reg_ids = php_json(f"echo json_encode(array_values(array_filter(swpa_reg_ids({EID}), fn($i) => swpa_reg_get($i)['status'] === 'registered' && swpa_reg_get($i)['total'] > 0)));")
    rid = reg_ids[0]
    before = php_json(f"echo json_encode([swpa_reg_get({rid})['paid']]);")
    tog = page.locator(f"[data-id='{rid}'][data-flag='paid'], tr[data-id='{rid}'] .swpa-toggle-paid, tr#swpa-row-{rid} [data-flag='paid']").first
    if tog.count():
        tog.click(); page.wait_for_timeout(1500)
        after = php_json(f"echo json_encode([swpa_reg_get({rid})['paid']]);")
        ok("toggle paid changes flag", after != before, f"{before}->{after}")
    else:
        ok("toggle paid control found", False, "no toggle element for first row")

    # edit existing ticket: change type to instructor -> total 0
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&id={rid}")
    no_php_error(page, "edit page")
    page.select_option("select[name=type]", "instructor")
    page.locator("button.button-primary:has-text('Speichern')").first.click()
    page.wait_for_load_state("networkidle")
    no_php_error(page, "after save")
    r = php_json(f"echo json_encode(swpa_reg_get({rid}));")
    ok("instructor ticket total 0", float(r["total"]) == 0.0, r["total"])
    ok("type stored", r["type"] == "instructor", r["type"])

    # new ticket (orga) for a late guest
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&event={EID}&new=1")
    no_php_error(page, "new ticket page")
    page.fill("input[name=first]", "Spontan"); page.fill("input[name=last]", "Gast")
    page.fill("input[name=email]", "gast@example.org")
    hr = page.locator("input[name=hr_id]")
    if hr.count():
        hr.fill("000")
    page.fill("input[name=ec_name]", "Eva Kontakt"); page.fill("input[name=ec_phone]", "0331 000000")
    page.locator("input[name='items[]']").first.check()
    page.locator("button.button-primary:has-text('Speichern')").first.click()
    page.wait_for_load_state("networkidle")
    no_php_error(page, "after new ticket")
    gid = php_json(f"""$r = array_values(array_filter(swpa_reg_ids({EID}), fn($i) => swpa_reg_get($i)['data']['last'] === 'Gast'));
        echo json_encode($r ? swpa_reg_get($r[0]) : null);""")
    ok("late guest ticket created", gid is not None)
    if gid:
        ok("late guest is participant with ticket price", float(gid["total"]) > 0, gid["total"])

    # PDF + CSV downloads
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={EID}")
    pdf_link = page.locator("a[href*='action=swpa_pdf']").first
    if pdf_link.count():
        resp = page.request.get(pdf_link.get_attribute("href").replace("&amp;", "&"))
        data = resp.body()
        ok("invoice PDF downloads", data[:4] == b"%PDF")
        pages = len(re.findall(rb"/Type\s*/Page[^s]", data))
        ok("invoice PDF has 1 page", pages == 1, str(pages))
    else:
        ok("PDF link present", False)
    csv_link = page.locator("a[href*='action=swpa_csv']").first
    csv = page.request.get(csv_link.get_attribute("href").replace("&amp;", "&")).body().decode("utf-8-sig")
    ok("CSV has header + rows", csv.count("\n") >= 3 and ";" in csv.splitlines()[0])
    ok("CSV contains late guest", "Gast" in csv)
    ok("CSV has emergency contact", "Notfalltelefon" in csv and "Eva Kontakt" in csv and "0331 000000" in csv)

    # mail page: reminder to unpaid, preview then send
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-mail&event={EID}")
    no_php_error(page, "mail page")
    page.screenshot(path=str(SHOTS / "admin_mail.png"), full_page=True)
    mode = page.locator("select[name=mode]")
    if mode.count():
        opts = mode.locator("option").all_inner_texts()
        page.select_option("select[name=mode]", index=0)
    page.fill("input[name=subject]", "Test {event}")
    page.fill("textarea[name=body]", "Hallo {vorname}, Betrag {betrag}, Rechnung {rechnung}.")
    page.locator("button[name=preview], input[name=preview]").first.click()
    page.wait_for_load_state("networkidle")
    no_php_error(page, "mail preview")
    page.once("dialog", lambda d: d.accept())
    send = page.locator("button[value=swpa_mail_send]")
    if send.count():
        send.first.click(); page.wait_for_load_state("networkidle")
        no_php_error(page, "mail sent")
        new_mails = MAILS.read_text(encoding="utf-8", errors="replace")[mail_start:]
        ok("bulk mail sent with placeholders replaced", "Subject: Test " in new_mails and "{vorname}" not in new_mails)
    else:
        ok("send button present after preview", False)

    # events: list, seed TdS 2027, open editor, save unchanged
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events")
    no_php_error(page, "events list")
    seed = page.locator("a:has-text('TdS 2027 anlegen')")
    if seed.count():
        seed.first.click(); page.wait_for_load_state("networkidle")
    tds = php_json("echo json_encode([swpa_event_by_slug('tds-2027')]);")[0]
    ok("TdS 2027 seeded", tds is not None and tds["close"] == "2027-02-05T23:59" and not tds["active"])
    if tds:
        ok("TdS 2027 has items", len(tds["items"]) > 0)
        page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={tds['id']}")
        no_php_error(page, "event editor")
        page.screenshot(path=str(SHOTS / "admin_event_editor.png"), full_page=True)
        page.locator("button:has-text('Event speichern')").click(); page.wait_for_load_state("networkidle")
        no_php_error(page, "event saved")
        tds2 = php_json("echo json_encode([swpa_event_by_slug('tds-2027')]);")[0]
        norm = lambda its: [{k: v for k, v in i.items() if k not in ("help_de", "help_en", "help_url_de", "help_url_en", "help_url", "ddhf", "liga") or v not in ("", True)} for i in its]
        consents_n = lambda cs: [{k: v for k, v in x.items() if k != "when"} for x in cs]
        same = lambda c: (norm(c["items"]), c["days"], consents_n(c["consents"]), [ (q["key"], [o["key"] for o in q["options"]]) for q in c["questions"]], c["day_prices"])
        ok("event save keeps config (keys stable)", same(tds) == same(tds2))

    # admin preview: form without page, submit = dry run (nothing saved, no mail)
    from form_test import fill_person, answer_questions, fill_billing, consents, item
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events")
    ok("preview button in event list", page.locator("a:has-text('Vorschau DE')").count() >= 1)
    n_before = len(php_json(f"echo json_encode(array_values(swpa_reg_ids({EID})));"))
    m_before = MAILS.stat().st_size
    page.goto(f"{URL}/?swpa_preview=test&lang=de")
    no_php_error(page, "preview page")
    ok("preview page shows form", page.locator("form.swpa-form input[name=preview]").count() == 1)
    fill_person(page, "Vor", "Schau", "vorschau@example.org")
    page.locator("label.swpa-item input").first.check()
    page.fill("input[name=ec_name]", "Eva Kontakt"); page.fill("input[name=ec_phone]", "0331 000000")
    answer_questions(page); fill_billing(page); consents(page)
    page.locator("form.swpa-form button[type=submit]").click()
    page.wait_for_selector(".swpa-mailpreview", timeout=10000)
    txt = page.locator(".swpa-mailpreview").inner_text()
    page.screenshot(path=str(SHOTS / "admin_preview.png"), full_page=True)
    ok("preview shows confirmation mail", "Hallo Vor" in txt and "Betreff:" in txt, txt[:200])
    n_after = len(php_json(f"echo json_encode(array_values(swpa_reg_ids({EID})));"))
    ok("preview saves nothing", n_after == n_before, f"{n_before}->{n_after}")
    ok("preview sends no mail", MAILS.stat().st_size == m_before)
    ctx2 = b.new_context(); p2 = ctx2.new_page(); p2.goto(f"{URL}/?swpa_preview=test&lang=de")
    ok("preview needs login", "swpa-form" not in p2.content()); ctx2.close()

    # settings
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-settings")
    no_php_error(page, "settings")
    ok("no JS errors in admin", not js_errors, "; ".join(js_errors)[:300])
    b.close()

log = LOG.read_text(encoding="utf-8", errors="replace")[log_start:] if LOG.exists() else ""
ok("no PHP errors/warnings in debug.log", not re.search(r"PHP (Fatal|Warning|Notice|Deprecated|Parse)", log), log[:500])
n = sum(1 for _, c in results if c)
print(f"\n{n}/{len(results)} passed")
sys.exit(0 if n == len(results) else 1)
