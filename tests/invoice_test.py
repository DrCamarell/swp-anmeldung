"""Invoice numbers with event abbreviation, workshop-only price, discount codes, letterhead PDF (local test WP on :8098).

Creates its own event 'code-test' with fake data and removes it at the end. No browser needed.
"""
import json, sys, urllib.request
from wphelper import php, php_json, WP, URL

LOG = WP / "wp-content" / "debug.log"
results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


log_start = LOG.stat().st_size if LOG.exists() else 0

CLEAN = r"""
$e = swpa_event_by_slug('code-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); }
$seq = get_option('swpa_invoice_seq', []); unset($seq['CT2027']); update_option('swpa_invoice_seq', $seq, false);
"""

info = php_json(CLEAN + r"""
$cfg = swpa_event_template();
$cfg['slug'] = 'code-test'; $cfg['title_de'] = 'Code-Test'; $cfg['title_en'] = 'Code test'; $cfg['active'] = true;
$cfg['open'] = '2026-01-01T00:00'; $cfg['close'] = '2027-02-05T23:59'; $cfg['end'] = '2027-02-07';
$raw = $cfg;   // through the backend sanitizer like a save in the event editor
$raw['abbr'] = 'ct 2027!'; $raw['workshop_pct'] = '50'; $raw['workshop_price'] = ''; $raw['workshop_combo'] = ''; $raw['day_prices'] = '40; 60';
$raw['codes'] = [['code' => ' orga 27 ', 'label' => 'Orga', 'pct' => '100', 'amount' => '0', 'extras' => '', 'type' => 'orga', 'max' => '2'],
                 ['code' => 'FIVE', 'label' => '', 'pct' => '0', 'amount' => '5', 'extras' => '1', 'type' => 'participant', 'max' => '0'],
                 ['code' => 'five', 'label' => 'dup', 'pct' => '10']];
$raw['days'] = $cfg['days'];
foreach (['items', 'ddhf', 'consents'] as $k) { $raw[$k] = $cfg[$k]; }
$raw['questions'] = array_map(fn($q) => ['options' => implode("\n", array_map(fn($o) => $o['de'] . '|' . $o['en'], $q['options']))] + $q, $cfg['questions']);
$clean = swpa_event_sanitize($raw, $cfg);
$eid = swpa_event_store(0, $clean);
$cfg = swpa_event_cfg($eid);
$k = fn($group, $n = 0) => array_values(array_filter($cfg['items'], fn($i) => $i['group'] === $group))[$n]['key'];
echo json_encode(['eid' => $eid, 'abbr' => $cfg['abbr'], 'codes' => array_column($cfg['codes'], 'code'), 'ddhf' => count($cfg['ddhf']),
    'tour' => $k('tournament'), 'tour_so' => $k('tournament', 3), 'ws1' => $k('workshop', 0), 'ws2' => $k('workshop', 1), 'buffet' => $k('buffet'),
    'example' => swpa_invoice_number_example($cfg), 'consent' => $cfg['consents'][0]['de']]);
""")
EID = info["eid"]
ok("abbreviation sanitized", info["abbr"] == "CT2027", info["abbr"])
ok("codes normalized, duplicates dropped", info["codes"] == ["ORGA27", "FIVE"], info["codes"])
ok("template: no DDHF ranking field", info["ddhf"] == 0)
ok("template consent without DDHF club sentence", "Ist mein Verein im DDHF" not in info["consent"])
ok("template consent: DDHF ranking only for DDHF clubs", "nur, wenn der angegebene Verein Mitglied im DDHF ist" in info["consent"])
ok("number example with abbreviation", info["example"] == "TST-CT20272027-XXX", info["example"])

# use a short abbreviation from here on
php(f"$c = swpa_event_cfg({EID}); $c['abbr'] = 'CT'; swpa_event_store({EID}, $c); echo 'ok';")

prices = php_json(f"""
$cfg = swpa_event_cfg({EID});
$t = '{info['tour']}'; $ts = '{info['tour_so']}'; $w1 = '{info['ws1']}'; $w2 = '{info['ws2']}'; $b = '{info['buffet']}';
$five = swpa_event_code($cfg, 'five'); $orga = swpa_event_code($cfg, 'ORGA27');
echo json_encode([
  'tour1' => swpa_reg_total($cfg, [$t]),
  'ws1' => swpa_reg_total($cfg, [$w1]),
  'ws2' => swpa_reg_total($cfg, [$w1, $w2]),
  'ws_buffet' => swpa_reg_total($cfg, [$w1, $b]),
  'mixed' => swpa_reg_total($cfg, [$ts, $w2]),
  'same_day' => swpa_reg_total($cfg, [$t, $w1, $w2]),
  'orga_buffet' => swpa_reg_total($cfg, [$t, $b], $orga),
  'five_buffet' => swpa_reg_total($cfg, [$w1, $b], $five),
  'five_small' => swpa_reg_price($cfg, [$w1], ['code' => 'X', 'pct' => 0, 'amount' => 100, 'extras' => false])['total'],
  'lines_ws' => array_column(swpa_reg_lines($cfg, ['data' => ['items' => [$w1]], 'total' => 20, 'lang' => 'de', 'type' => 'participant', 'override' => '']), 'label'),
]);
""")
ok("tournament day ticket 40", prices["tour1"] == 40, prices["tour1"])
ok("workshop only 1 day = 50 % (20)", prices["ws1"] == 20, prices["ws1"])
ok("both Saturday workshops = 1 day, 50 % (20)", prices["ws2"] == 20, prices["ws2"])
ok("tournament + both workshops same day = 1-day ticket (40)", prices["same_day"] == 40, prices["same_day"])
ok("workshop + buffet: buffet full price (35)", prices["ws_buffet"] == 35, prices["ws_buffet"])
ok("Sunday tournament + Saturday workshop = full 2-day ticket (60)", prices["mixed"] == 60, prices["mixed"])
ok("100 % code on ticket only: buffet still paid (15)", prices["orga_buffet"] == 15, prices["orga_buffet"])
ok("5 EUR code incl. extras (30)", prices["five_buffet"] == 30, prices["five_buffet"])
ok("discount never makes total negative", prices["five_small"] == 0, prices["five_small"])
ok("workshop-only line label", any("nur Workshop" in l for l in prices["lines_ws"]), prices["lines_ws"])

# codes of the PO (11.12.2026): free incl. food, orga/helper fixed 20 EUR with tournament (food paid), 50 % ticket
cp = php_json(f"""
$cfg = swpa_event_cfg({EID});
$raw = $cfg; $raw['day_prices'] = '40; 60'; $raw['workshop_pct'] = '50'; $raw['workshop_price'] = ''; $raw['workshop_combo'] = '';
$raw['questions'] = array_map(fn($q) => ['options' => implode("\\n", array_map(fn($o) => $o['de'] . '|' . $o['en'], $q['options']))] + $q, $cfg['questions']);
$raw['codes'] = array_merge($cfg['codes'], [
  ['code' => 'FREI', 'label' => 'Freiticket', 'pct' => '100', 'amount' => '0', 'fixed' => '', 'extras' => '1', 'type' => 'participant', 'max' => '0'],
  ['code' => 'HELFER', 'label' => 'Orga/Helfer', 'pct' => '0', 'amount' => '0', 'fixed' => '20', 'extras' => '', 'type' => 'helper', 'max' => '0'],
  ['code' => 'HALB', 'label' => '50 %', 'pct' => '50', 'amount' => '0', 'fixed' => '', 'extras' => '', 'type' => 'participant', 'max' => '0']]);
swpa_event_store({EID}, swpa_event_sanitize($raw, $cfg));
$cfg = swpa_event_cfg({EID});
$g = fn($group, $n = 0) => array_values(array_filter($cfg['items'], fn($i) => $i['group'] === $group))[$n]['key'];
$tSa = $g('tournament', 0); $tSo = $g('tournament', 3); $w = $g('workshop'); $bSa = $g('buffet', 0); $bSo = $g('buffet', 1); $spec = $g('other');
$c = fn($x) => swpa_event_code($cfg, $x);
echo json_encode([
  'fixed_stored' => $c('HELFER')['fixed'], 'fixed_empty' => $c('FREI')['fixed'],
  'frei' => swpa_reg_total($cfg, [$tSa, $tSo, $bSa, $bSo], $c('FREI')),
  'h1' => swpa_reg_total($cfg, [$tSa, $bSa], $c('HELFER')),
  'h2' => swpa_reg_total($cfg, [$tSa, $tSo, $bSa, $bSo], $c('HELFER')),
  'hw' => swpa_reg_total($cfg, [$w, $bSa], $c('HELFER')),
  'hs' => swpa_reg_total($cfg, [$spec, $bSa], $c('HELFER')),
  'halb1' => swpa_reg_total($cfg, [$tSa, $bSa], $c('HALB')),
  'halb2' => swpa_reg_total($cfg, [$tSa, $tSo], $c('HALB')),
  'hlines' => swpa_reg_lines($cfg, ['data' => ['items' => [$tSa, $tSo, $bSa], 'discount' => $c('HELFER')], 'total' => 35, 'lang' => 'de', 'type' => 'helper', 'override' => '']),
  'old_code' => swpa_reg_total($cfg, [$tSa], ['code' => 'OLD', 'pct' => 50, 'amount' => 0, 'extras' => false]),
]);
""")
ok("fixed price stored / empty stays empty", cp["fixed_stored"] == 20 and cp["fixed_empty"] == "", (cp["fixed_stored"], cp["fixed_empty"]))
ok("FREI: 2 days + 2 buffets = 0", cp["frei"] == 0, cp["frei"])
ok("HELFER: 1 tournament day + buffet = 20 + 15", cp["h1"] == 35, cp["h1"])
ok("HELFER: 2 tournament days + 2 buffets = 20 + 30", cp["h2"] == 50, cp["h2"])
ok("HELFER: workshop only + buffet = 15", cp["hw"] == 15, cp["hw"])
ok("HELFER: spectator + buffet = 15", cp["hs"] == 15, cp["hs"])
ok("HALB: 1 day + buffet = 20 + 15", cp["halb1"] == 35, cp["halb1"])
ok("HALB: 2 days = 30", cp["halb2"] == 30, cp["halb2"])
ok("HELFER invoice lines sum to total", abs(sum((l["price"] or 0) for l in cp["hlines"]) - 35) < 0.01, cp["hlines"])
ok("codes without fixed field still work", cp["old_code"] == 20, cp["old_code"])


def register(code="", items=None, last="Muster"):
    body = {"event": "code-test", "lang": "de", "first": "Erika", "last": last, "email": "erika@example.org", "nationality": "DE",
            "club": "Testclub", "hr_id": "000", "ec_name": "Max Notfall", "ec_phone": "+49 170 0000000", "bill_name": "Erika " + last, "bill_street": "Weg 1", "bill_zip": "12345",
            "bill_city": "Ort", "bill_country": "Deutschland", "payment": "transfer", "items": items or [info["tour"]],
            "answers": {}, "consents": {}, "code": code}
    q = php_json(f"""$c = swpa_event_cfg({EID}); $a = []; foreach ($c['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
        $s = []; foreach ($c['consents'] as $x) $s[$x['key']] = 'yes'; echo json_encode(['a' => $a, 's' => $s]);""")
    body["answers"], body["consents"] = q["a"], q["s"]
    req = urllib.request.Request(URL + "/?rest_route=/swpa/v1/register", data=json.dumps(body).encode(), method="POST",
                                 headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        return json.loads(e.read())


r1 = register("orga27", [info["tour"], info["buffet"]], "Orga1")
ok("register with code accepted", r1.get("ok"), r1)
ok("invoice number with abbreviation and event year", r1.get("invoice") == "TST-CT2027-001", r1.get("invoice"))
ok("total with orga code = buffet only", r1.get("total") == 15, r1.get("total"))
r2 = register("ORGA27", None, "Orga2")
ok("second use allowed (max 2), nothing due = no invoice number", r2.get("ok") and r2.get("total") == 0 and not r2.get("invoice") and not r2.get("download"), r2)
r3 = register("ORGA27", None, "Orga3")
ok("third use rejected (max 2)", not r3.get("ok") and "code" in (r3.get("errors") or {}), r3)
r4 = register("WRONG", None, "Wrong")
ok("unknown code rejected", not r4.get("ok") and "code" in (r4.get("errors") or {}), r4)
r5 = register("", [info["ws1"]], "Workshop")
ok("workshop-only registration = 20", r5.get("ok") and r5.get("total") == 20, r5)
ok("free ticket used up no number", r5.get("invoice") == "TST-CT2027-002", r5.get("invoice"))

chk = php_json(f"""
$ids = swpa_reg_ids({EID}); $out = [];
foreach ($ids as $id) {{ $r = swpa_reg_get($id); $out[$r['data']['last']] = ['id' => $id, 'type' => $r['type'], 'total' => $r['total'],
    'code' => $r['data']['discount']['code'] ?? '', 'lines' => swpa_reg_lines(swpa_event_cfg({EID}), $r)]; }}
// admin save without touching the code keeps the discount, also after the code was removed from the event
$c = swpa_event_cfg({EID}); $c['codes'] = []; swpa_event_store({EID}, $c); $c = swpa_event_cfg({EID});
$r = swpa_reg_get($out['Orga1']['id']);
$in = $r['data']; $in['type'] = $r['type']; $in['status'] = 'registered'; $in['lang'] = 'de'; $in['code'] = 'ORGA27';
$save = swpa_reg_save_admin($c, $out['Orga1']['id'], $in);
$after = swpa_reg_get($out['Orga1']['id']);
$in['code'] = ''; $save2 = swpa_reg_save_admin($c, $out['Orga1']['id'], $in); $after2 = swpa_reg_get($out['Orga1']['id']);
$in['code'] = 'NEU'; $save3 = swpa_reg_save_admin($c, $out['Orga1']['id'], $in);
$pdf = swpa_invoice_pdf($out['Orga1']['id']);
echo json_encode(['regs' => $out, 'kept' => $after['data']['discount']['code'] ?? '', 'kept_total' => $after['total'],
    'removed_type' => $after2['type'], 'removed_total' => $after2['total'], 'save3' => $save3['ok'], 'save3_err' => $save3['errors'],
    'pdf' => substr((string) $pdf, 0, 5), 'pdf_len' => strlen((string) $pdf), 'sample' => substr(swpa_invoice_sample_pdf(), 0, 5)]);
""")
regs = chk["regs"]
ok("code sets ticket type orga", regs["Orga1"]["type"] == "orga", regs["Orga1"])
ok("discount stored on registration", regs["Orga1"]["code"] == "ORGA27")
ok("discount line on invoice", any(l["label"].startswith("Rabatt (Orga, ORGA27)") and l["price"] == -40 for l in regs["Orga1"]["lines"]),
   regs["Orga1"]["lines"])
ok("lines add up to total", abs(sum((l["price"] or 0) for l in regs["Orga1"]["lines"]) - regs["Orga1"]["total"]) < 0.01)
ok("admin save keeps discount of removed code", chk["kept"] == "ORGA27" and chk["kept_total"] == 15, chk)
ok("admin: clearing the code removes the discount (orga ticket = free)", chk["removed_type"] == "orga" and chk["removed_total"] == 0, chk)
ok("admin: unknown code is an error", chk["save3"] is False and "code" in chk["save3_err"], chk)
ok("invoice PDF renders", chk["pdf"] == "%PDF-" and chk["pdf_len"] > 1000, chk["pdf_len"])
ok("sample PDF renders", chk["sample"] == "%PDF-")

html = php(f"""wp_set_current_user(1); echo swpa_shortcode(['event' => 'code-test', 'lang' => 'de']);""")
ok("form without codes: no code field", 'name="code"' not in html)
php(f"""$c = swpa_event_cfg({EID}); $c['codes'] = [['key' => 'k1', 'code' => 'X1', 'label' => '', 'pct' => 10, 'amount' => 0, 'extras' => false,
    'type' => 'participant', 'max' => 0]]; swpa_event_store({EID}, $c); echo 'ok';""")
html = php(f"""wp_set_current_user(1); echo swpa_shortcode(['event' => 'code-test', 'lang' => 'de']);""")
ok("form with codes: code field", 'name="code"' in html)
ok("form: workshop percentage for live total", 'data-workshop-pct="50"' in html)
ok("form: no DDHF select", 'name="ddhf"' not in html)

php(CLEAN + "echo 'ok';")
log = LOG.read_text(encoding="utf-8", errors="replace")[log_start:] if LOG.exists() else ""
bad = [l for l in log.splitlines() if "PHP " in l and ("swp-anmeldung" in l or "Fatal" in l)]
ok("no PHP errors/warnings in debug.log", not bad, "\n".join(bad[:5]))

n = sum(1 for _, c in results if c)
print(f"\n{n}/{len(results)} passed")
sys.exit(0 if n == len(results) else 1)
