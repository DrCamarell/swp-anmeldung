"""Test mode of an event on the local test WP on :8098: open form, TEST invoice numbers, TESTLAUF on PDF and mails, delete tests."""
import sys, json, re, zlib, urllib.request, urllib.error
from wphelper import php as _php, php_json as _php_json, URL, WP

ADM = "require_once SWPA_DIR . '/includes/admin.php'; require_once SWPA_DIR . '/includes/admin_event.php';\n"
php = lambda c: _php(ADM + c)
php_json = lambda c: _php_json(ADM + c)
MAILS = WP / "wp-content" / "test-mails.txt"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def register(eid, last, admin=False):
    php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_rl_%'\"); wp_cache_flush();")
    q = php_json(f"""$c = swpa_event_cfg({eid}); $a = []; foreach ($c['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
        $s = []; foreach ($c['consents'] as $x) $s[$x['key']] = 'yes';
        $t = ''; foreach ($c['items'] as $it) if ($it['group'] === 'tournament') {{ $t = $it['key']; break; }}
        echo json_encode(['a' => $a, 's' => $s, 't' => $t]);""")
    body = {"event": "tm-test", "lang": "de", "first": "Erika", "last": last, "email": "erika@example.org", "nationality": "DE",
            "club": "Testclub", "hr_id": "000", "ec_name": "Max Notfall", "ec_phone": "+49 170 0000000", "bill_name": "Erika " + last,
            "bill_street": "Weg 1", "bill_zip": "12345", "bill_city": "Ort", "bill_country": "Deutschland", "payment": "transfer",
            "items": [q["t"]], "answers": q["a"], "consents": q["s"], "code": ""}
    if admin:   # logged-in admin (test mode is only open for admins)
        return php_json("wp_set_current_user(1); $r = new WP_REST_Request('POST', '/swpa/v1/register'); $r->set_body_params(json_decode(base64_decode('"
                        + __import__('base64').b64encode(json.dumps(body).encode()).decode() + "'), true)); echo json_encode(swpa_rest_register($r)->get_data());")
    req = urllib.request.Request(URL + "/?rest_route=/swpa/v1/register", data=json.dumps(body).encode(), method="POST",
                                 headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        return json.loads(e.read())


def pdf_text(raw: bytes) -> bytes:
    out = raw
    for m in re.finditer(rb"stream\r?\n(.*?)\r?\nendstream", raw, re.S):
        try:
            out += zlib.decompress(m.group(1))
        except zlib.error:
            pass
    return out


def main():
    eid = int(php("""$o = swpa_event_by_slug('tm-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $r) wp_delete_post($r, true); wp_delete_post($o['id'], true); }
$q = (array) get_option('swpa_invoice_seq', []); unset($q['TM2030'], $q['TEST-TM2030']); update_option('swpa_invoice_seq', $q, false);
$c = swpa_event_template(); $c['slug'] = 'tm-test'; $c['title_de'] = 'Testmodus-Event'; $c['abbr'] = 'TM';
$c['open'] = '2030-01-01T20:00'; $c['close'] = '2030-02-01T20:00'; $c['end'] = '2030-02-03'; $c['active'] = true; $c['test'] = false;
echo swpa_event_store(0, $c);""").strip())
    ok("without test mode: waiting for start", php(f"echo swpa_event_state(swpa_event_cfg({eid}));").strip() == "before")
    php(f"$c = swpa_event_cfg({eid}); $c['test'] = true; swpa_event_store({eid}, $c);")
    ok("test mode: open for admins", php(f"wp_set_current_user(1); echo swpa_event_state(swpa_event_cfg({eid}));").strip() == "open")
    ok("test mode: visitors still wait for start", php(f"echo swpa_event_state(swpa_event_cfg({eid}));").strip() == "before")
    html = php("wp_set_current_user(1); echo do_shortcode('[swp_anmeldung event=\"tm-test\" lang=\"de\"]');")
    ok("admin sees form with test notice", "swpa-testmode" in html and "<form" in html)
    pub = php("echo do_shortcode('[swp_anmeldung event=\"tm-test\" lang=\"de\"]');")
    ok("visitor sees 'opens on', no form", "öffnet am" in pub and "<form" not in pub, pub[:200])
    rp = register(eid, "Besucher")
    ok("visitor cannot register in test mode", not rp.get("ok"), rp)

    seq_before = php_json("echo json_encode((array) get_option('swpa_invoice_seq', []));")
    MAILS.write_text("", encoding="utf-8") if MAILS.exists() else None
    r1 = register(eid, "Testlauf1", True)
    ok("registration accepted", r1.get("ok"), r1)
    ok("test invoice number", str(r1.get("invoice", "")).startswith("TEST-") and r1["invoice"].endswith("-TM2030-001"), r1.get("invoice"))
    r2 = register(eid, "Testlauf2", True)
    ok("test numbers count up", str(r2.get("invoice", "")).endswith("-TM2030-002"), r2.get("invoice"))
    seq_after = php_json("echo json_encode((array) get_option('swpa_invoice_seq', []));")
    real = [k for k in seq_after if not k.startswith("TEST-")]
    ok("real number series untouched", {k: seq_after[k] for k in real} == {k: v for k, v in seq_before.items() if not k.startswith("TEST-")}
       and "TM2030" not in seq_after, seq_after)

    mails = MAILS.read_text(encoding="utf-8", errors="replace") if MAILS.exists() else ""
    ok("confirmation mail subject [TEST]", "[TEST] Anmeldung Testmodus-Event" in mails, mails[:500])
    ok("confirmation mail says TESTLAUF", "TESTLAUF" in mails)
    ok("admin mail subject [TEST]", "[TEST] Neue Anmeldung" in mails)

    pdf = php(f"""$id = 0; foreach (swpa_reg_ids({eid}) as $r) {{ $id = $r; break; }} echo base64_encode(swpa_invoice_pdf($id));""").strip()
    import base64
    txt = pdf_text(base64.b64decode(pdf))
    ok("invoice PDF shows TESTLAUF", b"TESTLAUF" in txt)

    reg = php_json(f"""$id = swpa_reg_ids({eid})[0]; echo json_encode(swpa_reg_get($id));""")
    ok("registration marked as test", reg.get("test") is True)

    cell = php(f"echo swpa_admin_event_tests_cell(swpa_event_cfg({eid}), fn($a, $x = []) => '#');")
    ok("event list shows test count + delete button", "davon 2 Test" in cell and "swpa-deltests" in cell, cell)
    links = php(f"echo swpa_admin_event_mode_links(swpa_event_cfg({eid}), fn($a, $x = []) => '#');")
    ok("mode links: Test is current", '<strong class="swpa-mode-cur">Test</strong>' in links, links)

    # test mode on while the period is open: visitors register for real (not marked as test)
    php(f"$c = swpa_event_cfg({eid}); $c['open'] = '2020-01-01T00:00'; swpa_event_store({eid}, $c);")
    rv = register(eid, "Echt0")
    ok("visitor in open period during test mode: real number", rv.get("ok") and not str(rv.get("invoice", "")).startswith("TEST"), rv)
    php(f"foreach (swpa_reg_ids({eid}) as $r) if (swpa_reg_get($r)['data']['last'] === 'Echt0') wp_delete_post($r, true);"
        "$q = (array) get_option('swpa_invoice_seq', []); unset($q['TM2030']); update_option('swpa_invoice_seq', $q, false);")
    # switching to the real mode, then a real registration gets a real number
    php(f"$c = swpa_event_cfg({eid}); $c['test'] = false; $c['force_open'] = true; swpa_event_store({eid}, $c);")
    r3 = register(eid, "Echt")
    ok("after test mode: real number", r3.get("invoice") == "SWP-TM2030-001" or (r3.get("invoice", "").endswith("-TM2030-001") and not r3["invoice"].startswith("TEST")), r3.get("invoice"))
    n = php(f"echo swpa_event_delete_tests({eid});").strip()
    ok("delete tests removes 2", n == "2", n)
    left = php_json(f"""$o = []; foreach (swpa_reg_ids({eid}) as $r) $o[] = swpa_reg_get($r)['data']['last']; echo json_encode($o);""")
    ok("real registration kept", left == ["Echt"], left)

    # editor save keeps the checkbox value
    t = php(f"""$c = swpa_event_cfg({eid}); $raw = ['slug' => 'tm-test', 'title_de' => 'Testmodus-Event', 'test' => '1', 'active' => '1'];
$s = swpa_event_sanitize($raw, $c); echo $s['test'] ? 'y' : 'n';""").strip()
    ok("editor checkbox sets test mode", t == "y", t)

    php(f"foreach (swpa_reg_ids({eid}) as $r) wp_delete_post($r, true); wp_delete_post({eid}, true); $q = (array) get_option('swpa_invoice_seq', []); unset($q['TM2030'], $q['TEST-TM2030']); update_option('swpa_invoice_seq', $q, false);")
    passed = sum(1 for _, c in results if c)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
