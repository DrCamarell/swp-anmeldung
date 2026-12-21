"""GiroCode (EPC QR) on the page after submitting, in the confirmation mail and on the invoice PDF; hook swpa_order_paid.
QR codes are decoded with zxing-cpp (test venv). Local test WP on :8098, all bank data invented.

Run:  <venv>/python tests/girocode_test.py   (after tests/setup_data.py)
"""
import base64, io, re, sys, zlib
from PIL import Image
import zxingcpp
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, WP, URL

MAILS = WP / "wp-content" / "test-mails.txt"
IBAN = "DE21123456780000012345"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def decode(png: bytes):
    r = zxingcpp.read_barcodes(Image.open(io.BytesIO(png)))
    return r[0] if r else None


def pdf_text(pdf: bytes) -> str:
    """Page contents of an FPDF file (streams are deflated)."""
    out = []
    for m in re.finditer(rb"stream\r?\n(.*?)\r?\nendstream", pdf, re.S):
        try:
            out.append(zlib.decompress(m.group(1)).decode("latin-1"))
        except zlib.error:
            out.append(m.group(1).decode("latin-1"))
    return "\n".join(out)


def reg_by_email(email):
    return php_json(f"""
$out = [];
foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {{
  $r = swpa_reg_get($id); if ($r['data']['email'] === '{email}') $out[] = $r;
}}
echo json_encode($out);""")


def expected_payload(reg):
    cents = round(reg["total"] * 100)
    return "\n".join(["BCD", "002", "1", "SCT", "TESTDEXX", "Testverein e.V.", IBAN, f"EUR{cents // 100}.{cents % 100:02d}", "", "",
                      f"{reg['invoice']['number']} {reg['data']['last']}"])


def main():
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_rl_%'\"); wp_cache_flush();"
        "foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {"
        " $d = get_post_meta($id, '_swpa_data', true); if (str_ends_with((string) ($d['email'] ?? ''), '@giro.example')) wp_delete_post($id, true); }")
    MAILS.write_text("", encoding="utf-8")

    # 1. every version (1-13) with every mask decodes to the same bytes
    codes = php_json(r"""
$out = [];
for ($v = 1; $v <= 13; $v++) {
  $len = [1 => 10, 2 => 20, 3 => 40, 4 => 60, 5 => 80, 6 => 100, 7 => 120, 8 => 150, 9 => 170, 10 => 200, 11 => 250, 12 => 270, 13 => 331][$v];
  $s = substr(str_repeat("BCD\n002\n1\nSCT\nÄÖÜß éè – Test ", 20), 0, $len);
  for ($m = 0; $m < 8; $m++) { $q = new SWPA_QR($s, $m); $out[] = ['v' => $q->version, 'm' => $m, 'data' => base64_encode($s), 'png' => base64_encode($q->png(3))]; }
}
echo json_encode($out);""")
    bad = []
    for c in codes:
        r = decode(base64.b64decode(c["png"]))
        if not r or r.bytes != base64.b64decode(c["data"]) or r.ec_level != "M":
            bad.append(f"v{c['v']}m{c['m']}")
    vers = sorted({c["v"] for c in codes})
    ok(f"all versions 1-13 x masks 0-7 decode with level M ({len(codes)} codes)", not bad and vers == list(range(1, 14)), (bad, vers))

    # 2. registration by bank transfer in the browser: code + bank details on the page
    with sync_playwright() as p:
        b = p.chromium.launch(channel="msedge", headless=True)
        pg = b.new_page(viewport={"width": 1100, "height": 900})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(URL + "/anmeldung/", wait_until="networkidle")
        pg.fill("input[name=first]", "Gina")
        pg.fill("input[name=last]", "Girocode")
        pg.fill("input[name=email]", "gina@giro.example")
        pg.fill("input[name=nationality]", "deutsch")
        pg.fill("input[name=club]", "Testverein")
        pg.fill("input[name=hr_id]", "000")
        if pg.locator("select[name=ddhf]").count():
            pg.select_option("select[name=ddhf]", index=1)
        pg.locator("label.swpa-item", has_text="Rapier Offen").locator("input").check()
        for q in pg.locator("fieldset .swpa-question").all():
            radios = q.locator("input[type=radio]")
            if radios.count() and radios.first.get_attribute("name").startswith("answers["):
                radios.first.check()
        pg.fill("input[name=bill_street]", "Teststraße 5")
        pg.fill("input[name=bill_zip]", "14469")
        pg.fill("input[name=bill_city]", "Potsdam")
        for cb in pg.locator("label.swpa-check input[type=checkbox]").all():
            if cb.is_visible():
                cb.check()
        pg.locator("input[name='consents[photos]'][value=yes]").check()
        pg.locator("input[name=payment][value=transfer]").check()
        pg.click("button.swpa-submit")
        pg.wait_for_selector(".swpa-done:not([hidden])", timeout=20000)
        box = pg.locator(".swpa-girocode")
        ok("page after submitting shows the GiroCode box", box.count() == 1 and box.is_visible())
        info = box.inner_text() if box.count() else ""
        ok("box says 'Mit Banking-App scannen'", "Mit Banking-App scannen" in info, info)
        ok("bank details as text (holder, IBAN, BIC)", "Testverein e.V." in info and "DE21 1234 5678 0000 0123 45" in info and "TESTDEXX" in info, info)
        regs = reg_by_email("gina@giro.example")
        reg = regs[0] if regs else None
        ok("registration stored", reg is not None)
        if reg:
            ok("reference = invoice number + last name", f"{reg['invoice']['number']} Girocode" in info, info)
            shot = pg.locator(".swpa-girocode-img svg").screenshot()
            r = decode(shot)
            ok("code on the page decodes to the EPC payload", r is not None and r.text == expected_payload(reg), (r.text if r else None, expected_payload(reg)))
        pg.screenshot(path=str((MAILS.parent / "girocode-page.png")))
        # mobile: box stays within the screen
        pg.set_viewport_size({"width": 380, "height": 800})
        bb = pg.locator(".swpa-girocode").bounding_box()
        ok("box fits on a phone (no horizontal overflow)", bb and bb["x"] >= 0 and bb["x"] + bb["width"] <= 380, bb)
        ok("no JS errors", not errors, errors)
        b.close()

    m = MAILS.read_text(encoding="utf-8")
    blk = m.split("=== To: gina@giro.example")[-1].split("=== To:")[0] if "gina@giro.example" in m else ""
    ok("confirmation mail text mentions the GiroCode", "Tipp: Mit dem GiroCode (QR-Code)" in blk, blk[:400])
    ok("bank details still as text in the mail", "IBAN: DE21 1234 5678 0000 0123 45" in blk)

    if not reg:
        return finish()
    rid = reg["id"]
    # 3. HTML part of the mail: built for this registration, block after the tip
    h = php_json(f"""
$reg = swpa_reg_get({rid}); $cfg = swpa_event_cfg($reg['event']);
[$s, $body, $pos] = swpa_confirmation_content($cfg, $reg);
$g = swpa_girocode_for_reg($reg);
$html = swpa_girocode_mail_html($body, $pos, $g, $reg['lang']);
echo json_encode(['pos' => $pos, 'tip_before' => strpos($html, 'Tipp: Mit dem GiroCode') < strpos($html, 'cid:swpa-girocode'),
  'png' => base64_encode($g['qr']->png(5))]);""")
    ok("HTML part: code right after the tip", h["pos"] > 0 and h["tip_before"], h)
    r = decode(base64.b64decode(h["png"]))
    ok("mail image (PNG) decodes to the EPC payload", r is not None and r.text == expected_payload(reg))

    # 4. invoice PDF: code while open, none once paid; hook fires once per switch to paid
    pdf = base64.b64decode(php_json(f"echo json_encode(['p' => base64_encode(swpa_invoice_pdf({rid}))]);")["p"])
    t = pdf_text(pdf)
    ok("invoice PDF shows the GiroCode note", "Mit Banking-App scannen" in t)
    ok("invoice PDF draws the code (many squares)", t.count(" re f") > 100, t.count(" re f"))
    res = php_json(f"""
$hits = 0; add_action('swpa_order_paid', function ($id) use (&$hits) {{ if ($id === {rid}) $hits++; }});
swpa_reg_set_flag({rid}, 'paid', true); $a = $hits;
swpa_reg_set_flag({rid}, 'paid', true); $b = $hits;
$none = swpa_girocode_for_reg(swpa_reg_get({rid})) === null;
$pdf = swpa_invoice_pdf({rid});
swpa_reg_set_flag({rid}, 'paid', false); swpa_reg_set_flag({rid}, 'paid', true); $c = $hits;
swpa_reg_set_flag({rid}, 'paid', false);
echo json_encode(['a' => $a, 'b' => $b, 'c' => $c, 'none' => $none, 'pdf' => base64_encode($pdf)]);""")
    ok("swpa_order_paid fires when switching to paid", res["a"] == 1, res)
    ok("not again while it stays paid", res["b"] == 1, res)
    ok("again after unpaid -> paid", res["c"] == 2, res)
    ok("no GiroCode once paid", res["none"])
    t2 = pdf_text(base64.b64decode(res["pdf"]))
    ok("paid invoice PDF has no code", "Mit Banking-App scannen" not in t2 and "dankend erhalten" in t2)

    # 5. no code: cash, test run, setting off, invalid IBAN
    res = php_json(r"""
$cfg = swpa_event_by_slug('test'); $out = [];
$reg = ['data' => ['payment' => 'cash', 'last' => 'X'], 'invoice' => ['number' => 'TST-1'], 'total' => 40.0, 'paid' => false, 'test' => false];
$out['cash'] = swpa_girocode_for_reg($reg) === null;
$reg['data']['payment'] = 'transfer'; $out['transfer'] = swpa_girocode_for_reg($reg) !== null;
$out['test'] = swpa_girocode_for_reg(['test' => true] + $reg) === null;
$out['free'] = swpa_girocode_for_reg(['total' => 0.0] + $reg) === null;
$out['cancelled'] = swpa_girocode_for_reg(['status' => 'cancelled'] + $reg) === null;
$s0 = get_option('swpa_settings'); $s = $s0;
$s['girocode'] = '0'; update_option('swpa_settings', $s); $out['off'] = swpa_girocode_for_reg($reg) === null;
$s['girocode'] = '1'; $s['iban'] = 'DE00 0000 0000 0000 0000 00'; update_option('swpa_settings', $s); $out['badiban'] = swpa_girocode_for_reg($reg) === null;
update_option('swpa_settings', $s0);
$out['sample'] = base64_encode(swpa_invoice_sample_pdf());
echo json_encode($out);""")
    for k in ("cash", "transfer", "test", "free", "cancelled", "off", "badiban"):
        ok(f"code shown only when it should: {k}", res[k])
    ok("sample invoice (settings page) shows the code", "Mit Banking-App scannen" in pdf_text(base64.b64decode(res["sample"])))
    return finish()


def finish():
    bad = [n for n, c in results if not c]
    print(f"{len(results) - len(bad)}/{len(results)}")
    sys.exit(1 if bad else 0)


if __name__ == "__main__":
    main()
