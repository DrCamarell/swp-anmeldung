"""End-to-end test of the public registration form (local test WP on :8098, Edge via Playwright).

Run:  <venv-with-playwright>/python tests/form_test.py
Needs: python tools/testenv.py setup/start, then python tests/setup_data.py
"""
import json, re, sys, time
from pathlib import Path
import requests
from playwright.sync_api import sync_playwright, expect
from wphelper import php, php_json, WP, URL

SHOTS = Path(__file__).parent / "shots"
SHOTS.mkdir(exist_ok=True)
MAILS = WP / "wp-content" / "test-mails.txt"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def item(page, text):
    return page.locator("label.swpa-item", has_text=text).locator("input")


def total(page):
    return page.locator("[data-total]").inner_text().strip()


def fill_person(page, first, last, email, lang="de"):
    page.fill("input[name=first]", first)
    page.fill("input[name=last]", last)
    page.fill("input[name=email]", email)
    page.fill("input[name=nationality]", "deutsch" if lang == "de" else "Danish")
    page.fill("input[name=club]", "Testverein")
    page.fill("input[name=hr_id]", "000")
    page.select_option("select[name=ddhf]", index=1)


def answer_questions(page):
    for q in page.locator("fieldset .swpa-question").all():
        radios = q.locator("input[type=radio]")
        if radios.count() and radios.first.get_attribute("name").startswith("answers["):
            radios.first.check()


def fill_billing(page):
    page.fill("input[name=bill_street]", "Teststraße 5")
    page.fill("input[name=bill_zip]", "14469")
    page.fill("input[name=bill_city]", "Potsdam")


def consents(page, photos="yes"):
    for cb in page.locator("label.swpa-check input[type=checkbox]").all():
        if cb.is_visible():   # transfer consents are hidden without a matching tournament
            cb.check()
    page.locator(f"input[name='consents[photos]'][value={photos}]").check()


def reg_by_email(email):
    return php_json(f"""
$ids = get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']);
$out = [];
foreach ($ids as $id) {{ $r = swpa_reg_get($id); if ($r['data']['email'] === '{email}') $out[] = $r; }}
echo json_encode($out);""")


def main():
    php("foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) wp_delete_post($id, true);"
        "global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_rl_%'\"); wp_cache_flush();")
    MAILS.write_text("", encoding="utf-8")
    php("swpa_event_consents_from_template(swpa_event_by_slug('test')['id']);")

    with sync_playwright() as p:
        b = p.chromium.launch(channel="msedge", headless=True)

        # ---------- DE, desktop ----------
        pg = b.new_page(viewport={"width": 1280, "height": 900})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(URL + "/anmeldung/", wait_until="networkidle")
        ok("DE form rendered", pg.locator("form.swpa-form").count() == 1)
        ok("DE total starts at 0", total(pg) == "0,00 €", total(pg))
        ec = pg.locator(".swpa-emergency")
        ok("emergency contact hidden without tournament/workshop", ec.is_hidden())
        ok("liability consent shown and required", pg.locator("input[name='consents[haftung]'][required]").count() == 1)
        rental = item(pg, "Leih-Stahlseitschwert")
        ok("rental disabled without tournament", rental.is_disabled())
        item(pg, "Seitschwert Offen").check()
        ok("emergency contact shown with tournament", ec.is_visible())
        ok("1 day = 40", total(pg) == "40,00 €", total(pg))
        ok("rental enabled with Saturday tournament", rental.is_enabled())
        item(pg, "Workshop Samstag").check()
        ok("tournament + workshop same day still 40", total(pg) == "40,00 €", total(pg))
        item(pg, "Rapier Offen").check()
        ok("2 days = 60", total(pg) == "60,00 €", total(pg))
        item(pg, "Mittagsbuffet Samstag").check()
        ok("2 days + buffet = 75", total(pg) == "75,00 €", total(pg))
        rental.check()
        item(pg, "Seitschwert Offen").uncheck()
        item(pg, "Workshop Samstag").uncheck()
        ok("rental unchecked+disabled when Saturday tournament removed", rental.is_disabled() and not rental.is_checked())
        ok("1 day + buffet = 55", total(pg) == "55,00 €", total(pg))
        item(pg, "Seitschwert Offen").check()
        rental.check()

        # client-side validation
        pg.click("button.swpa-submit")
        err = pg.locator(".swpa-errors").inner_text()
        ok("client validation lists missing fields", "Vorname" in err and "Zustimmung" in err, err[:200])
        ok("emergency contact is optional on the client", "Notfallkontakt" not in err, err)
        pg.fill("input[name=ec_name]", "Max Notfall")
        pg.fill("input[name=ec_phone]", "keine")
        pg.click("button.swpa-submit")
        ok("client checks emergency phone", "Notfallkontakt" in pg.locator(".swpa-errors").inner_text())
        pg.fill("input[name=ec_phone]", "+49 170 0000000")
        fill_person(pg, "Erika", "Muster", "erika@example.org")
        ok("billing name prefilled", pg.input_value("input[name=bill_name]") == "Erika Muster")
        pg.fill("input[name=hr_id]", "abc")
        pg.click("button.swpa-submit")
        ok("hr_id digits check", "HEMA" in pg.locator(".swpa-errors").inner_text())
        pg.fill("input[name=hr_id]", "123456")
        answer_questions(pg)
        fill_billing(pg)
        consents(pg, "yes")
        pg.fill("textarea[name=note]", "Test <b>Anmerkung</b>")
        pg.screenshot(path=str(SHOTS / "form_de_desktop.png"), full_page=True)
        pg.click("button.swpa-submit")
        pg.wait_for_selector(".swpa-done:not([hidden])", timeout=20000)
        done = pg.locator(".swpa-done").inner_text()
        ok("DE submit success message", "Danke, Erika" in done, done)
        ok("form hidden after success", pg.locator("form.swpa-form").is_hidden())
        pg.screenshot(path=str(SHOTS / "form_de_done.png"))
        ok("no JS errors DE", not errors, errors)

        # ---------- EN, mobile ----------
        pg2 = b.new_page(viewport={"width": 390, "height": 844}, is_mobile=True)
        errors2 = []
        pg2.on("pageerror", lambda e: errors2.append(str(e)))
        pg2.goto(URL + "/registration/", wait_until="networkidle")
        ok("EN form rendered", "Register now" in pg2.locator("button.swpa-submit").inner_text())
        ok("EN money format", total(pg2) == "€0.00", total(pg2))
        item(pg2, "Spectator Sunday").check()
        item(pg2, "Lunch buffet Sunday").check()
        ok("no emergency contact for spectators", pg2.locator(".swpa-emergency").is_hidden())
        ok("spectator + buffet = 15", total(pg2) == "€15.00", total(pg2))
        pg2.click("button.swpa-submit")
        ok("EN client errors in English", "Please" in pg2.locator(".swpa-errors").inner_text())
        fill_person(pg2, "John", "Smith", "john@example.org", "en")
        answer_questions(pg2)
        fill_billing(pg2)
        pg2.locator("input[name=payment][value=cash]").check()
        consents(pg2, "no")
        pg2.screenshot(path=str(SHOTS / "form_en_mobile.png"), full_page=True)
        pg2.click("button.swpa-submit")
        pg2.wait_for_selector(".swpa-done:not([hidden])", timeout=20000)
        ok("EN submit success", "Thank you, John" in pg2.locator(".swpa-done").inner_text())
        ok("no JS errors EN", not errors2, errors2)

        # closed event page shows message, no form
        pg3 = b.new_page()
        pg3.goto(URL + "/anmeldung-zu/", wait_until="networkidle")
        ok("closed event: message, no form", pg3.locator("form.swpa-form").count() == 0 and "geschlossen" in pg3.content())
        b.close()

    # ---------- stored data ----------
    r = reg_by_email("erika@example.org")
    ok("DE registration stored once", len(r) == 1, len(r))
    if r:
        r = r[0]
        ok("DE total 95 (2 days + buffet + rental 20)", abs(r["total"] - 95) < 0.01, r["total"])
        ok("DE invoice number", bool(r["invoice"]) and re.match(r"^TST\d{4}-\d{4}$", r["invoice"]["number"]), r["invoice"])
        ok("DE items 4 (SS Offen, Rapier Offen, Buffet Sa, Leihschwert)", len(r["data"]["items"]) == 4, r["data"]["items"])
        ok("DE consents photos yes", r["data"]["consents"].get("photos") == "yes", r["data"]["consents"])
        ok("DE emergency contact stored", (r["data"]["ec_name"], r["data"]["ec_phone"]) == ("Max Notfall", "+49 170 0000000"), r["data"])
        ok("DE liability consent stored", r["data"]["consents"].get("haftung") == "yes", r["data"]["consents"])
        ok("DE answers stored", len(r["data"]["answers"]) == 2, r["data"]["answers"])
        ok("note sanitized", "<b>" not in r["data"]["note"], r["data"]["note"])
    r2 = reg_by_email("john@example.org")
    ok("EN registration stored", len(r2) == 1)
    if r2:
        r2 = r2[0]
        ok("EN total 15", abs(r2["total"] - 15) < 0.01, r2["total"])
        ok("EN lang en", r2["lang"] == "en")
        ok("EN photos no", r2["data"]["consents"].get("photos") == "no")
        ok("EN payment cash", r2["data"]["payment"] == "cash")

    mails = MAILS.read_text(encoding="utf-8")
    blocks = mails.split("=== To: ")
    ok("emergency contact not in any mail", "Max Notfall" not in mails and "170 0000000" not in mails)
    conf = [x for x in blocks if x.startswith("erika@example.org")]
    ok("DE confirmation mail", bool(conf))
    ok("DE confirmation has PDF attachment", bool(conf) and re.search(r"Attachments: .*Rechnung-TST\d{4}-\d{4}\.pdf", conf[0]), conf[:1])
    ok("DE confirmation has IBAN", bool(conf) and "IBAN" in conf[0])
    adm = [x for x in blocks if x.startswith("orga@example.org")]
    ok("admin mails (2)", len(adm) == 2, len(adm))
    en = [x for x in blocks if x.startswith("john@example.org")]
    ok("EN confirmation in English, invoice PDF attached (cash)", bool(en) and "thank you for registering" in en[0] and "Invoice-TST" in en[0], en[:1])
    pdfs = list((WP / "wp-content" / "test-mails").glob("*.pdf"))
    ok("PDF attachment is a PDF", bool(pdfs) and pdfs[-1].read_bytes()[:4] == b"%PDF")

    # ---------- REST negatives ----------
    base = {"event": "test", "lang": "de", "first": "A", "last": "B", "email": "neg@example.org", "nationality": "x",
            "club": "c", "hr_id": "000", "bill_name": "A B", "bill_street": "s", "bill_zip": "1", "bill_city": "c",
            "bill_country": "D", "payment": "transfer", "items": [], "consents": {}, "answers": {}}
    ep = URL + "/wp-json/swpa/v1/register"
    rr = requests.post(ep, json={**base, "website": "http://spam"}, timeout=30)
    ok("REST honeypot -> 400", rr.status_code == 400, rr.status_code)
    rr = requests.post(ep, json=base, timeout=30)
    ok("REST missing items/consents -> 422", rr.status_code == 422 and "consents" in rr.json().get("errors", {}) and "items" in rr.json()["errors"], rr.text[:300])
    tour = php_json("echo json_encode(array_values(array_filter(swpa_event_by_slug('test')['items'], fn($i) => $i['group'] === 'tournament')));")[0]["key"]
    er = requests.post(ep, json={**base, "items": [tour]}, timeout=30).json().get("errors", {})
    ok("REST tournament without emergency contact: optional, no emergency error", "ec_name" not in er and "ec_phone" not in er, er)
    er = requests.post(ep, json={**base, "items": [tour], "ec_name": "Nur Name"}, timeout=30).json().get("errors", {})
    ok("REST emergency contact half filled -> phone error", "ec_phone" in er and "ec_name" not in er, er)
    php_json("$c = swpa_event_by_slug('test'); $c['emergency_optional'] = false; swpa_event_store($c['id'], $c); echo '{}';")
    er = requests.post(ep, json={**base, "items": [tour]}, timeout=30).json().get("errors", {})
    ok("REST emergency contact required when not optional", "ec_name" in er and "ec_phone" in er, er)
    php_json("$c = swpa_event_by_slug('test'); $c['emergency_optional'] = true; swpa_event_store($c['id'], $c); echo '{}';")
    ok("REST spectator/no tournament: no emergency error", "ec_name" not in requests.post(ep, json=base, timeout=30).json().get("errors", {}))
    rr = requests.post(ep, json={**base, "event": "closed"}, timeout=30)
    ok("REST closed event -> 403", rr.status_code == 403, rr.status_code)
    rr = requests.post(ep, json={**base, "event": "nope"}, timeout=30)
    ok("REST unknown event -> 404", rr.status_code == 404, rr.status_code)
    ok("no negative registration stored", not reg_by_email("neg@example.org"))

    dbg = WP / "wp-content" / "debug.log"
    log = dbg.read_text(encoding="utf-8", errors="replace") if dbg.exists() else ""
    ok("no PHP errors/warnings in debug.log", not re.search(r"PHP (Fatal|Warning|Parse|Notice|Deprecated)", log), log[-1500:])

    n_fail = sum(1 for _, c in results if not c)
    print(f"\n{len(results) - n_fail}/{len(results)} passed")
    sys.exit(1 if n_fail else 0)


if __name__ == "__main__":
    main()
