"""Zahlungsabgleich (0.3.1): CAMT upload in the backend, automatic and proposed allocations, accept, undo, ignore,
manual split, refunds, duplicates, foreign credits not stored, paid mail, overview filter/CSV, ticket page box.
All names, IBANs and references are invented. Local test WP on :8098.

Run:  <venv>/python tests/payment_test.py   (after tests/setup_data.py)
"""
import os, re, sys, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, WP, URL

MAILS = WP / "wp-content" / "test-mails.txt"
OWN = "DE21123456780000012345"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def iban(n):
    """Valid fictitious German IBAN (bank code 99999999 does not exist)."""
    bban = "99999999" + f"{n:010d}"
    num = int("".join(str(int(c, 36)) for c in bban + "DE00"))
    return f"DE{98 - num % 97:02d}{bban}"


def entry(ref, cents, name, purpose, date="2027-01-05", cd="CRDT", sts="BOOK", ib=None, parts=None):
    amt = f"{cents // 100}.{cents % 100:02d}"
    if parts:
        details = "".join(f"<TxDtls><Amt Ccy=\"EUR\">{p[0] // 100}.{p[0] % 100:02d}</Amt><RltdPties><Dbtr><Nm>{p[1]}</Nm></Dbtr>"
                          f"<DbtrAcct><Id><IBAN>{p[2]}</IBAN></Id></DbtrAcct></RltdPties><RmtInf><Ustrd>{p[3]}</Ustrd></RmtInf></TxDtls>" for p in parts)
    else:
        details = (f"<TxDtls><Refs><AcctSvcrRef>{ref}</AcctSvcrRef><EndToEndId>NOTPROVIDED</EndToEndId></Refs><RltdPties><Dbtr><Nm>{name}</Nm></Dbtr>"
                   f"<DbtrAcct><Id><IBAN>{ib or iban(abs(hash(name)) % 10**9)}</IBAN></Id></DbtrAcct></RltdPties><RmtInf><Ustrd>{purpose}</Ustrd></RmtInf></TxDtls>")
    return (f"<Ntry><NtryRef>{ref}</NtryRef><Amt Ccy=\"EUR\">{amt}</Amt><CdtDbtInd>{cd}</CdtDbtInd><Sts>{sts}</Sts>"
            f"<BookgDt><Dt>{date}</Dt></BookgDt><ValDt><Dt>{date}</Dt></ValDt><AcctSvcrRef>{ref}</AcctSvcrRef>"
            f"<BkTxCd/><NtryDtls>{details}</NtryDtls></Ntry>")


def mt940(entries):
    """Invented MT940 statement (Windows-1252, structured :86: with 27-character lines). entries: (yymmdd, cents, name, purpose)."""
    out = [":20:STARTUMSE", f":25:{OWN}", ":28C:00001/001", ":60F:C270101EUR0,00"]
    for d, cents, name, purpose in entries:
        sv = "SVWZ+" + purpose
        lines = [sv[i:i + 27] for i in range(0, len(sv), 27)]
        f = "166?00SEPA-GUTSCHRIFT?109310" + "".join(f"?{20 + i}{l}" for i, l in enumerate(lines)) + f"?30TESTDEXX?31{iban(7)}?32{name[:27]}?34166"
        out += [f":61:{d}{d[2:]}C{cents // 100},{cents % 100:02d}NTRFNONREF", ":86:" + "\r\n".join(f[i:i + 65] for i in range(0, len(f), 65))]
    out += [":62F:C270109EUR0,00", "-"]
    return ("\r\n".join(out) + "\r\n").encode("cp1252")


def camt(entries):
    return ("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:camt.053.001.02\"><BkToCstmrStmt>"
            "<GrpHdr><MsgId>PAYTEST</MsgId><CreDtTm>2027-01-10T08:00:00</CreDtTm></GrpHdr><Stmt><Id>PAYTEST-1</Id>"
            "<CreDtTm>2027-01-10T08:00:00</CreDtTm><FrToDt><FrDtTm>2027-01-01T00:00:00</FrDtTm><ToDtTm>2027-01-09T23:59:59</ToDtTm></FrToDt>"
            f"<Acct><Id><IBAN>{OWN}</IBAN></Id></Acct>" + "".join(entries) + "</Stmt></BkToCstmrStmt></Document>")


PEOPLE = {  # key: (first, last, club)
    "exact": ("Erika", "Exakt", "Fechtclub Zahl"), "part": ("Tom", "Teil", ""), "over": ("Ulla", "Ueber", ""), "hand": ("Hanna", "Hand", ""),
    "two1": ("Kai", "Klein", ""), "two2": ("Gina", "Gross", ""), "storno": ("Sven", "Storno", ""), "split1": ("Paula", "Spalt", "Klingenbund Test"),
    "split2": ("Ida", "Spalt", "Klingenbund Test"), "gone": ("Gero", "Geloescht", ""), "typo": ("Bert", "Tippfehler", ""),
}


def setup():
    return php_json(r"""
global $wpdb;
$o = swpa_event_by_slug('pay-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
foreach (['alloc', 'tx', 'import'] as $t) $wpdb->query('DELETE FROM ' . swpa_pay_table($t));
delete_option('swpa_pay_settings');
$c = swpa_event_template(); $c['slug'] = 'pay-test'; $c['title_de'] = 'Zahltest Turnier'; $c['abbr'] = 'PAY'; $c['active'] = true; $c['force_open'] = true;
$c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$t = ''; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') { $t = $it['key']; break; }
$out = ['event' => $id, 'regs' => []];
foreach (json_decode('""" + __import__("json").dumps(PEOPLE) + r"""', true) as $k => [$f, $l, $club]) {
  $res = swpa_reg_create($cfg, ['event' => 'pay-test', 'first' => $f, 'last' => $l, 'email' => "$k@pay.example", 'nationality' => 'DE', 'club' => $club !== '' ? $club : '-',
    'hr_id' => '000', 'ec_name' => 'Max', 'ec_phone' => '+49 170 0000000', 'bill_name' => "$f $l", 'bill_street' => 'Weg 1', 'bill_zip' => '12345',
    'bill_city' => 'Ort', 'bill_country' => 'DE', 'payment' => 'transfer', 'items' => [$t], 'answers' => $a, 'consents' => $cs], 'de');
  $r = swpa_reg_get($res['id']);
  $out['regs'][$k] = ['id' => $res['id'], 'no' => $r['invoice']['number'], 'cents' => (int) round($r['total'] * 100)];
}
swpa_reg_set_flag($out['regs']['hand']['id'], 'paid', true);
swpa_reg_cancel($out['regs']['storno']['id']);
echo json_encode($out);""")


def tx_rows():
    return php_json("global $wpdb; echo json_encode($wpdb->get_results('SELECT id, name, amount_cents, status, refund_cents, refund_done, proposal FROM ' . swpa_pay_table('tx') . ' ORDER BY id', ARRAY_A));")


def reg_state(rid):
    return php_json(f"$r = swpa_reg_get({rid}); echo json_encode(['paid' => $r['paid'], 'state' => swpa_pay_state($r), 'src' => get_post_meta({rid}, '_swpa_paid_src', true)]);")


def mails_to(addr):
    return [b for b in MAILS.read_text(encoding="utf-8").split("=== To: ")[1:] if b.startswith(addr)]


def main():
    s = setup()
    R = s["regs"]
    T = R["exact"]["cents"]
    ok("registrations created (total > 0)", len(R) == len(PEOPLE) and T > 0, R)
    ok("tables exist", php_json("global $wpdb; echo json_encode([get_option('swpa_pay_db'), (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . swpa_pay_table('tx'))]);") == ["1", 0])
    MAILS.write_text("", encoding="utf-8")
    no = {k: v["no"] for k, v in R.items()}
    entries = [
        entry("PT-01", T, "Erika Exakt", f"{no['exact']} Exakt"),
        entry("PT-02", T - 1000, "Tom Teil", f"{no['part']} Teil"),
        entry("PT-03", T + 1000, "Ulla Ueber", f"{no['over']} Ueber"),
        entry("PT-04", T, "Hanna Hand", f"{no['hand']} Hand"),
        entry("PT-05", 2 * T, "Kai Klein", f"{no['two1']} Klein {no['two2']} Gross"),
        entry("PT-06", T, "Sven Storno", f"{no['storno']} Storno"),
        entry("PT-07", 2 * T, "Klingenbund Test e.V.", "Startgeld Klingenbund"),
        entry("PT-08", 2500, "Max Fremd", "Mitgliedsbeitrag Januar"),
        entry("PT-09", 1250, "Strom AG", "Abschlag", cd="DBIT"),
        entry("PT-10", 777, "Jonas Spender", "Spende Turnier"),
        entry("PT-11", T, "Gero Geloescht", f"{no['gone']} Geloescht"),
        entry("PT-12", T, "Bert Tippfehler", no['typo'][:-1] + ("8" if no['typo'][-1] != "8" else "7") + " Tippfehler"),
    ]
    tmp = Path(tempfile.mkdtemp())
    f1 = tmp / "auszug.xml"
    f1.write_text(camt(entries), encoding="utf-8")
    (tmp / "falsch.txt").write_text("Datum;Betrag\n", encoding="utf-8")
    (tmp / "xxe.xml").write_text('<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///c:/windows/win.ini">]><Document>&x;</Document>', encoding="utf-8")

    with sync_playwright() as p:
        b = p.chromium.launch(channel="msedge", headless=True)
        pg = b.new_page(viewport={"width": 1400, "height": 1000})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(URL + "/wp-login.php")
        pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
        pg.wait_for_load_state()
        page_url = URL + "/wp-admin/admin.php?page=swpa-pay"

        def upload(path):
            pg.goto(page_url)
            pg.set_input_files("input[name=camt]", str(path))
            pg.click(".swpa-pay-upload button")
            pg.wait_for_load_state()
            n = pg.locator(".swpa-pay .notice")
            return n.first.inner_text() if n.count() else ""

        pg.goto(page_url)
        ok("menu entry Zahlungsabgleich", pg.locator("#adminmenu a[href*='page=swpa-pay']").count() == 1)
        txt = upload(f1)
        ok("import result: 11 credits read", "11 Gutschriften gelesen" in txt, txt)
        ok("import result: foreign credit not stored", "1 ohne Bezug" in txt and "1 Abbuchungen" in txt, txt)
        ok("skipped list shown once", "Max Fremd" in (pg.locator(".swpa-pay-skipped").text_content() or "") if pg.locator(".swpa-pay-skipped").count() else False)
        rows = tx_rows()
        by = {r["name"]: r for r in rows}
        ok("foreign credit and debit not in the database", "Max Fremd" not in by and "Strom AG" not in by, list(by))
        ok("10 transactions stored", len(rows) == 10, len(rows))
        ok("exact: automatic", by["Erika Exakt"]["status"] == "auto")
        st = reg_state(R["exact"]["id"])
        ok("exact: registration paid (by bank)", st["paid"] and st["src"] == "bank" and st["state"]["key"] == "paid", st)
        pm = mails_to("exact@pay.example")
        ok("exact: payment confirmation mail sent", len(pm) == 1 and "Geldeingang" in pm[0], [m[:120] for m in pm])
        ok("two references: automatic", by["Kai Klein"]["status"] == "auto" and reg_state(R["two1"]["id"])["paid"] and reg_state(R["two2"]["id"])["paid"])
        ok("paid by hand: booked as proof, no second mail", by["Hanna Hand"]["status"] == "auto" and not mails_to("hand@pay.example"))
        ok("partial: to check", by["Tom Teil"]["status"] == "review")
        ok("overpaid: to check", by["Ulla Ueber"]["status"] == "review")
        ok("cancelled: to check with refund", by["Sven Storno"]["status"] == "review" and '"refund_cents":' + str(T) in by["Sven Storno"]["proposal"])
        ok("club payment without reference: proposal", by["Klingenbund Test e.V."]["status"] == "review")
        ok("keyword without registration: not assignable", by["Jonas Spender"]["status"] == "unmatched")
        ok("typo: proposal", by["Bert Tippfehler"]["status"] == "review" and "Tippfehler" in by["Bert Tippfehler"]["proposal"])
        ok("IBAN not in debug.log", not (WP / "wp-content" / "debug.log").exists() or "DE" + "21" not in (WP / "wp-content" / "debug.log").read_text(encoding="utf-8", errors="replace"))

        txt = upload(f1)
        ok("same file again: all duplicates", "0 neu" in txt and "10 schon importiert" in txt, txt)
        ok("duplicates: nothing new stored", len(tx_rows()) == 10)
        txt = upload(tmp / "falsch.txt")
        ok("other file type refused", "fehlgeschlagen" in txt, txt)
        txt = upload(tmp / "xxe.xml")
        ok("XML with entities refused", "fehlgeschlagen" in txt, txt)
        ok("uploaded files not kept in uploads", not any(p.name.lower().endswith((".xml", ".zip")) for p in (WP / "wp-content" / "uploads").rglob("*")))

        # tabs
        pg.goto(page_url)
        tabs = pg.locator(".nav-tab-wrapper").inner_text()
        ok("tab counts", "Zu prüfen (5)" in tabs and "Zugeordnet (4)" in tabs and "Nicht zuordenbar (1)" in tabs, tabs)

        def act(name, button, tab="review"):
            tid = by[name]["id"]
            pg.goto(page_url + "&tab=" + tab)
            if "Rückgängig" in button:
                pg.once("dialog", lambda d: d.accept())
            pg.locator(f'tr[data-tx="{tid}"] button:has-text("{button}")').click()
            pg.wait_for_load_state()
            n = pg.locator(".swpa-pay .notice")
            return n.first.inner_text() if n.count() else ""

        act("Tom Teil", "Vorschlag annehmen")
        st = reg_state(R["part"]["id"])
        ok("partial accepted: state partial, not paid", st["state"]["key"] == "partial" and not st["paid"] and st["state"]["rest"] == 1000, st)
        g = php_json(f"$g = swpa_girocode_for_reg(swpa_reg_get({R['part']['id']})); echo json_encode(['c' => $g['cents'] ?? 0]);")
        ok("GiroCode shows the rest only", g["c"] == 1000, g)
        act("Ulla Ueber", "Vorschlag annehmen")
        ok("overpaid accepted: paid", reg_state(R["over"]["id"])["paid"])
        act("Sven Storno", "Ganz erstatten")
        ok("cancelled registration not reactivated", php_json(f"echo json_encode([swpa_reg_get({R['storno']['id']})['status']]);") == ["cancelled"])
        pg.goto(page_url + "&tab=refund")
        rt = pg.locator(".swpa-pay-table").inner_text()
        ok("refund tab: overpayment 10 € and cancelled payment", "Ulla Ueber" in rt and "Sven Storno" in rt and "10,00" in rt, rt[:400])
        ok("refund tab shows the full IBAN", re.search(r"DE\d\d 9999 9999", rt) is not None, rt[:400])
        act("Ulla Ueber", "Als erstattet markieren", "refund")
        ok("refund marked as done", tx_rows()[[r["name"] for r in tx_rows()].index("Ulla Ueber")]["refund_done"])
        act("Jonas Spender", "Ignorieren", "unmatched")
        ok("ignored", {r["name"]: r for r in tx_rows()}["Jonas Spender"]["status"] == "ignored")
        act("Jonas Spender", "Wieder prüfen", "ignored")
        ok("ignore undone", {r["name"]: r for r in tx_rows()}["Jonas Spender"]["status"] == "review")

        # manual split of the club payment
        tid = by["Klingenbund Test e.V."]["id"]
        pg.goto(page_url + f"&assign={tid}&q=Spalt")
        for k in ("split1", "split2"):
            pg.locator(f'input[name="regs[]"][value="{R[k]["id"]}"]').check()
            pg.fill(f'input[name="cents[{R[k]["id"]}]"]', f"{T // 100},{T % 100:02d}")
        pg.click(".swpa-pay-assign button.button-primary")
        pg.wait_for_load_state()
        msg = pg.locator(".swpa-pay .notice").first.inner_text() if pg.locator(".swpa-pay .notice").count() else pg.url
        ok("manual split: both paid", reg_state(R["split1"]["id"])["paid"] and reg_state(R["split2"]["id"])["paid"], msg)
        kinds = php_json(f"global $wpdb; echo json_encode($wpdb->get_col($wpdb->prepare('SELECT kind FROM ' . swpa_pay_table('alloc') . ' WHERE tx_id = %d', {tid})));")
        ok("manual split stored as manual allocations", kinds == ["manual", "manual"], kinds)
        # too much: refused
        tid2 = by["Bert Tippfehler"]["id"]
        pg.goto(page_url + f"&assign={tid2}&q=Tippfehler")
        pg.locator(f'input[name="regs[]"][value="{R["typo"]["id"]}"]').check()
        pg.fill(f'input[name="cents[{R["typo"]["id"]}]"]', "9999,00")
        pg.click(".swpa-pay-assign button.button-primary")
        pg.wait_for_load_state()
        ok("allocation above the payment refused", "höher als die Zahlung" in pg.content() and not reg_state(R["typo"]["id"])["paid"])

        # undo the automatic booking
        act("Erika Exakt", "Rückgängig", "assigned")
        st = reg_state(R["exact"]["id"])
        ok("undo: paid flag removed (it was set by the matching)", not st["paid"] and st["state"]["key"] == "open", st)
        ok("undo: transaction back to review", {r["name"]: r for r in tx_rows()}["Erika Exakt"]["status"] == "review")
        act("Hanna Hand", "Rückgängig", "assigned")
        ok("undo keeps a paid flag set by hand", reg_state(R["hand"]["id"])["paid"])
        act("Erika Exakt", "Vorschlag annehmen")
        ok("accept after undo: paid again", reg_state(R["exact"]["id"])["paid"])

        # overview: filter, note, CSV, ticket page
        lst = URL + f"/wp-admin/admin.php?page=swpa&event={s['event']}"
        pg.goto(lst + "&paid=partial")
        body = pg.locator("table.wp-list-table, table.widefat").first.inner_text()
        ok("overview filter 'teilweise bezahlt'", "Teil" in body and "Exakt" not in body, body[:300])
        pg.goto(lst)
        ok("overview: rest shown under the paid toggle", "Rest 10,00" in pg.content())
        href = pg.locator("a[href*='action=swpa_csv']").first.get_attribute("href").replace("&amp;", "&")
        csv = pg.request.get(href).body().decode("utf-8-sig")
        head = csv.splitlines()[0]
        ok("CSV: payment columns", head.endswith('Zahlstatus;"Eingegangen (Bank)";"Rest offen";Zahlungsfrist'), head[-80:])
        tom = [l for l in csv.splitlines() if ";Teil;" in l or "Tom" in l]
        ok("CSV: partial row", tom and "teilweise bezahlt" in tom[0] and re.search(r";10,00;\d\d\.\d\d\.\d{4}$", tom[0]), tom[:1])
        pg.goto(URL + f"/wp-admin/admin.php?page=swpa-edit&id={R['part']['id']}&event={s['event']}")
        box = pg.locator(".swpa-pay-regbox")
        ok("ticket page: payment box", box.count() == 1 and "teilweise bezahlt" in box.inner_text() and "Tom Teil" in box.inner_text())
        pg.goto(page_url + "&tab=log")
        ok("import log lists the file twice", pg.locator("table.widefat tbody tr").count() == 2 and "auszug.xml" in pg.locator("table.widefat").inner_text())
        # MT940 export (many German online banking portals offer only MT940 or CSV)
        sta = tmp / "umsaetze.mta"
        sta.write_bytes(mt940([("270108", T, "Bert Tippfehler", f"{no['typo']} Tippfehler Startgebühr")]))
        txt = upload(sta)
        ok("MT940: imported and booked automatically", "1 Gutschriften gelesen" in txt and "davon 1 automatisch" in txt, txt)
        ok("MT940: registration paid", reg_state(R["typo"]["id"])["paid"])
        ok("MT940: umlaut kept", php_json("global $wpdb; echo json_encode([$wpdb->get_var('SELECT purpose FROM ' . swpa_pay_table('tx') . \" WHERE purpose LIKE '%Startgeb%'\")]);")[0].endswith("Startgebühr"))
        txt = upload(sta)
        ok("MT940: same file again is a duplicate", "1 schon importiert" in txt, txt)
        pg.goto(page_url + "&tab=settings")
        pg.check('input[name="manual"]')
        pg.click(".swpa-pay-settings button")
        pg.wait_for_load_state()
        ok("setting 'alles manuell' saved", php_json("echo json_encode([swpa_pay_settings()['manual']]);") == ["1"])
        ok("no JS errors", not errors, errors)
        b.close()

    # everything manual: an exact payment is only proposed
    f2 = tmp / "auszug2.xml"
    s2 = php_json(f"echo json_encode([swpa_reg_get({R['typo']['id']})['invoice']['number']]);")[0]
    f2.write_text(camt([entry("PT-21", T, "Bert Tippfehler", f"{s2} Tippfehler", date="2027-01-08")]), encoding="utf-8")
    r = php_json(r"""wp_set_current_user(1); $src = SWPA_Camt_Source::fromFile('""" + f2.as_posix() + r"""', 'auszug2.xml');
echo json_encode(swpa_pay_import($src));""")
    ok("manual mode: exact payment only proposed", r["auto"] == 0 and r["review"] == 1, r)

    # registration deleted: its booking comes back to review
    gone_tx = by["Gero Geloescht"]["id"]
    php(f"wp_delete_post({R['gone']['id']}, true);")
    gt = {x["id"]: x for x in tx_rows()}[gone_tx]
    ok("deleted registration: booking back to review", gt["status"] == "review", gt)
    lp = php_json(f"echo json_encode(swpa_pay_live_proposal(swpa_pay_tx({gone_tx})['proposal']));")
    ok("deleted registration: no longer proposed", lp["alloc"] == [] and "gelöscht" in " ".join(lp["notes"]), lp)
    php_json("delete_option('swpa_pay_settings'); echo json_encode([1]);")
    for f in tmp.iterdir():
        f.unlink()
    tmp.rmdir()

    bad = [n for n, c in results if not c]
    print(f"\n{len(results) - len(bad)}/{len(results)} PASS")
    sys.exit(1 if bad else 0)


if __name__ == "__main__":
    main()
