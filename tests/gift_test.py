"""0.4.0 gift tickets: switch per event, confirmation without prices (PDF), mails to the giver, download links, backend.

Local test WP on :8098, Edge via Playwright. Creates its own events 'gift-test', 'gift-off' and 'gift-free' and removes them. All names invented.
Run:  <venv>/python tests/gift_test.py
"""
import base64, re, sys, zlib
from pathlib import Path
import requests
from playwright.sync_api import sync_playwright
from wphelper import WP, URL, php, php_json

SHOTS = Path(__file__).parent / "shots"
SHOTS.mkdir(exist_ok=True)
MAILS = WP / "wp-content" / "test-mails.txt"
results = []
IBAN = "DE21 1234 5678 0000 0123 45"


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def pdf_text(data: bytes) -> str:
    """Text of the page streams of an FPDF document (Windows-1252), line by line."""
    out = []
    for m in re.findall(rb"stream\r?\n(.*?)\r?\nendstream", data, re.S):
        try:
            s = zlib.decompress(m)
        except zlib.error:
            continue
        if b" Tj" not in s and b" TJ" not in s:
            continue
        for t in re.findall(rb"\(((?:\\.|[^\\()])*)\)\s*Tj", s):
            out.append(re.sub(rb"\\(.)", rb"\1", t).decode("cp1252", "replace"))
    return "\n".join(out)


def pages(data: bytes) -> int:
    return len(re.findall(rb"/Type /Page\b", data))


def flat(s: str) -> str:
    return " ".join(s.split())


def money_free(data: bytes, number: str) -> list:
    """Everything that must not be on a gift confirmation and still is."""
    t = pdf_text(data)
    bad = [w for w in ["€", "EUR", "IBAN", "DE21", "Rabatt", "Discount", "Ranglistenpauschale", "Ranking fee", "Freiticket",
                       "Rechnung", "Invoice", "Preisanpassung", "TESTDEXX", "Testbank", "Steuer"] if w in t]
    for w in [number, number.split("-", 1)[-1] if number else "", "DE21 1234", "DE2112345678"]:
        if w and w.encode() in data:
            bad.append(w)
    if number and number in t:
        bad.append(number)
    return bad


def mails_since(start: int) -> list:
    return [b for b in MAILS.read_bytes()[start:].decode("utf-8", "replace").split("=== To: ") if b.strip()]


def mail_pos() -> int:
    return MAILS.stat().st_size if MAILS.exists() else 0


def attachments(block: str) -> list:
    m = re.search(r"^Attachments: (.*)$", block, re.M)
    return [re.sub(r"^\d+_", "", a.strip()) for a in m.group(1).split(",")] if m else []


SETUP = r"""
foreach (['gift-test', 'gift-off', 'gift-free'] as $slug) {
    $e = swpa_event_by_slug($slug); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); delete_post_meta($e['id'], '_swpa_wait'); wp_delete_post($e['id'], true); }
}
global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_%'"); wp_cache_flush();
if (get_option('swpa_gift_test_backup') === false) add_option('swpa_gift_test_backup', ['s' => get_option('swpa_settings', []), 'seq' => get_option('swpa_invoice_seq', []), 'tpl' => get_option('swpa_mail_tpl', [])], '', false);
update_option('swpa_settings', ['name' => 'Testverein e.V.', 'street' => 'Teststr. 1', 'city' => '12345 Teststadt', 'holder' => 'Testverein e.V.', 'bank' => 'Testbank',
    'iban' => '%IBAN%', 'bic' => 'TESTDEXX', 'prefix' => 'TST', 'notify' => 'orga@example.org', 'from_email' => 'events@example.org', 'reply_to' => 'orga@example.org',
    'email' => 'events@example.org', 'signature' => 'Das Orga-Team', 'girocode' => '1', 'tax_note' => 'Testhinweis Steuer.'], false);
delete_option('swpa_mail_tpl');
function mk($slug, $more) {
    $c = $more + ['slug' => $slug, 'title_de' => 'Turnier ' . $slug, 'title_en' => 'Tournament ' . $slug, 'active' => true, 'open' => '2026-01-01T00:00', 'close' => '',
        'end' => '2027-02-07', 'privacy_url' => 'https://example.org/datenschutz', 'emergency' => false, 'questions' => []] + swpa_event_template();
    foreach ($c['consents'] as $i => $x) if ($x['key'] === 'coc') { $c['consents'][$i]['url'] = 'https://example.org/kodex'; $c['consents'][$i]['url_en'] = 'https://example.org/code'; }
    $id = swpa_event_store(0, $c);
    return swpa_event_cfg($id);
}
$tpl = swpa_event_template();
$shirt = ['on' => true, 'price' => 25.0] + $tpl['shirt'];
$code = [['code' => 'FREUND10', 'label' => 'Rabatt Freundschaft', 'pct' => 10, 'amount' => 0, 'fixed' => '', 'extras' => ['buffet', 'shirts'], 'type' => 'participant', 'max' => 0]];
$tour = array_keys(array_filter($tpl['items'], fn($i) => $i['group'] === 'tournament'));
$items = $tpl['items'];
$items[$tour[0]]['ddhf'] = true;  $items[$tour[0]]['liga'] = false;     // only DDHF
$items[$tour[1]]['ddhf'] = false; $items[$tour[1]]['liga'] = true;      // only TdS league
$items[] = ['key' => 'leih', 'group' => 'rental', 'day' => $tpl['days'][0]['key'], 'de' => 'Leih-Seitschwert Samstag', 'en' => 'Loaner sidesword Saturday', 'price' => 20, 'cap' => 0];
$cfg = mk('gift-test', ['gift' => true, 'abbr' => 'GT', 'items' => $items, 'days' => $tpl['days'], 'consents' => $tpl['consents'], 'day_prices' => [40, 60], 'rank_fee' => 5, 'shirt' => $shirt, 'codes' => $code]);
$off = mk('gift-off', ['gift' => false, 'abbr' => 'GO', 'items' => $items, 'days' => $tpl['days'], 'consents' => $tpl['consents'], 'day_prices' => [40, 60], 'rank_fee' => 0]);
$free = mk('gift-free', ['gift' => true, 'abbr' => 'GF', 'days' => $tpl['days'], 'consents' => $tpl['consents'], 'day_prices' => [], 'rank_fee' => 0,
    'items' => array_map(fn($i) => ['price' => 0] + $i, $tpl['items']), 'shirt' => ['on' => false] + $tpl['shirt']]);
$k = fn($g) => array_values(array_map(fn($i) => $i['key'], array_filter($cfg['items'], fn($i) => $i['group'] === $g)));
$kf = fn($g) => array_values(array_map(fn($i) => $i['key'], array_filter($free['items'], fn($i) => $i['group'] === $g)));
$ko = fn($g) => array_values(array_map(fn($i) => $i['key'], array_filter($off['items'], fn($i) => $i['group'] === $g)));
echo json_encode(['eid' => $cfg['id'], 'off' => $off['id'], 'free' => $free['id'], 'tour' => $k('tournament'), 'ws' => $k('workshop'), 'buffet' => $k('buffet'),
    'rental' => $k('rental'), 'ftour' => $kf('tournament'), 'otour' => $ko('tournament'),
    'consents' => array_column($cfg['consents'], 'key'), 'items' => array_column($cfg['items'], 'de', 'key'), 'yn' => $cfg['consents']]);
""".replace("%IBAN%", IBAN)

E = php_json(SETUP)
TOUR, WS, BUF = E["tour"], E["ws"], E["buffet"]
CONS = {k: "yes" for k in E["consents"]}


def inp(**more):
    d = {"first": "Erika", "last": "Beschenkt", "email": "max@example.org", "nationality": "deutsch", "club": "Testclub", "hr_id": "000",
         "bill_name": "Max Schenker", "bill_street": "Testweg 1", "bill_zip": "12345", "bill_city": "Teststadt", "bill_country": "Deutschland",
         "payment": "transfer", "items": [TOUR[0]], "consents": dict(CONS), "gift": "1", "gift_from": "Onkel Max", "gift_msg": "Viel Spaß beim Fechten!"}
    d.update(more)
    return d


def pj(x) -> str:
    """Python value -> PHP expression."""
    import json
    return "json_decode(base64_decode('" + base64.b64encode(json.dumps(x).encode()).decode() + "'), true)"


def create(eid, data, lang="de"):
    r = php_json(f"""
$cfg = swpa_event_cfg({eid});
$res = swpa_reg_create($cfg, {pj(data)}, '{lang}');
if (!$res['ok']) {{ echo json_encode($res); return; }}
$reg = swpa_reg_get($res['id']);
$pdf = swpa_gift_pdf($res['id']);
echo json_encode($res + ['data' => $reg['data'], 'pdf' => $pdf === null ? '' : base64_encode($pdf)]);""")
    r["pdf"] = base64.b64decode(r.get("pdf", "") or "")
    return r


# ---------- 1. confirmation without any amount, two attachments, DE ----------
start = mail_pos()
full = inp(items=[TOUR[0], TOUR[1], WS[1], BUF[0], E["rental"][0]], code="FREUND10", shirts=[{"size": "M", "fechter": 1, "spruch": 3, "name": "Erika"}],
           consents={**CONS, "photos": "yes"})
r = create(E["eid"], full)
ok("gift registration accepted", r.get("ok"), r)
RID, NUM = r["id"], r["invoice"]
ok("gift data stored, design default = certificate", r["data"]["gift"]["from"] == "Onkel Max" and r["data"]["gift"]["design"] == "urkunde", r["data"].get("gift"))
ok("photo consent forced to 'no' although 'yes' was sent", r["data"]["consents"]["photos"] == "no", r["data"]["consents"])
ok("consent given by the giver with time", r["data"]["gift"]["consent_by"] == "Max Schenker" and r["data"]["gift"]["consent_at"], r["data"]["gift"])
t = flat(pdf_text(r["pdf"]))
ok("certificate: no price, code, fee, bank data or invoice number", not money_free(r["pdf"], NUM), money_free(r["pdf"], NUM))
ok("certificate: names, greeting, date", all(w in t for w in ["Erika Beschenkt", "Onkel Max", "Viel Spaß beim Fechten!", "6. und 7. Februar 2027", "Dein Ticket für"]), t[:600])
ok("certificate: all booked things listed", all(E["items"][k] in t for k in full["items"]) and "Gr. M" in t, t)
ok("hint names giver and both transfers", "Onkel Max hat bei der Anmeldung in deinem Auftrag" in t and "an den DDHF, HEMA Ratings und die TdS-Liga weiter" in t, t)
ok("consent list with photo: nein and document links", "Foto/Video: nein" in t and "https://example.org/datenschutz" in t and "https://example.org/kodex" in t, t)
ok("full booking fits on one page", pages(r["pdf"]) == 1, pages(r["pdf"]))
b = [m for m in mails_since(start) if m.startswith("max@example.org")]
ok("one mail to the giver with two PDFs", len(b) == 1 and sorted(attachments(b[0])) == sorted([f"Rechnung-{NUM}.pdf", "Ticketbestaetigung-Erika-Beschenkt.pdf"]), b and attachments(b[0]))
ok("confirmation: salutation giver, whose ticket, subject", b and "Hallo Max Schenker," in b[0] and "ein Ticket für Turnier gift-test an Erika Beschenkt" in b[0]
   and "Subject: Dein Geschenkticket für Turnier gift-test" in b[0] and "Hallo Erika" not in b[0], b and b[0][:700])
ok("confirmation to the giver keeps price and bank data", b and "IBAN" in b[0] and "€" in b[0])
ok("no mail to anybody else but the organisers", sorted(m.split("\n")[0] for m in mails_since(start)) == ["max@example.org", "orga@example.org"])
adm = [m for m in mails_since(start) if m.startswith("orga@")]
ok("organiser mail marks the gift", adm and "(Geschenk)" in adm[0] and "Geschenk von: Onkel Max" in adm[0], adm and adm[0][:600])

# ---------- 2. EN, letterhead design, no giver name, transfers per tournament ----------
start = mail_pos()
r2 = create(E["eid"], inp(first="Liam", gift_from="", gift_msg="", gift_design="brief", items=[TOUR[0]], email="eve@example.org", bill_name="Eve Payer"), "en")
t = flat(pdf_text(r2["pdf"]))
ok("EN letterhead: title, date, name", r2.get("ok") and "Your ticket for Tournament gift-test" in t and "6 and 7 February 2027" in t and "Ticket for:" in t and "Liam Beschenkt" in t, t[:500])
ok("EN: no giver line, neutral wording in the hint", "A gift from" not in t and "The person giving you this ticket accepted" in t, t)
ok("EN: only DDHF/HEMA for a DDHF tournament", "to the DDHF and HEMA Ratings." in t and "TdS league" not in t, t)
ok("EN: no price or bank data", not money_free(r2["pdf"], r2["invoice"]), money_free(r2["pdf"], r2["invoice"]))
b = [m for m in mails_since(start) if m.startswith("eve@")]
ok("EN confirmation mail to the giver", b and "Hi Eve Payer," in b[0] and "Subject: Your gift ticket for" in b[0] and "Ticket-confirmation-Liam-Beschenkt.pdf" in attachments(b[0]), b and b[0][:600])
r3 = create(E["eid"], inp(items=[TOUR[1]], email="liga@example.org"))
t = flat(pdf_text(r3["pdf"]))
ok("only TdS league for a league tournament", "an die TdS-Liga weiter" in t and "DDHF" not in t and "HEMA" not in t, t)
r4 = create(E["eid"], inp(items=[WS[0]], email="ws@example.org"))
t = flat(pdf_text(r4["pdf"]))
ok("workshop only: no transfer sentence at all", r4.get("ok") and "weiter." not in t and "DDHF" not in t and "TdS-Liga" not in t and "Beim Event wird fotografiert" in t, t)

# ---------- 3. strangers' free text, layout limits ----------
start = mail_pos()
evil = create(E["eid"], inp(email="evil@example.org", gift_from="<script>alert(1)</script>Max \r\nBcc: x@example.org",
                            gift_msg="Ich <3 Fechten \U0001F600\U0001F5E1️ Zażółć Ω\n\n\n\n\n<b>fett</b>\na\nb\nc\nd"))
g = evil["data"]["gift"]
ok("tags removed, no line break in the giver, '<3' kept", evil.get("ok") and "<script" not in g["from"] and "\n" not in g["from"] and "\r" not in g["from"] and "<3" in g["msg"] and "<b>" not in g["msg"], g)
ok("greeting limited to four lines", g["msg"].count("\n") <= 3, repr(g["msg"]))
t = pdf_text(evil["pdf"])
ok("emoji and foreign letters do not break the PDF", "Fechten" in t and "<3" in t and pages(evil["pdf"]) == 1, t[:600])
subjects = re.findall(r"^Subject: .*$", "".join("=== " + m for m in mails_since(start)), re.M)
ok("no injected header", not re.search(r"^Bcc:", MAILS.read_text(encoding="utf-8", errors="replace"), re.M), subjects)

big = create(E["eid"], inp(email="big@example.org", first="Maximiliane-Alexandra Theodora Wilhelmine", last="von und zu Hohenschildwachen-Beispielhausen",
                           gift_from="Die ganze Trainingsgruppe vom Dienstag samt Trainerin und allen Ehemaligen hier", gift_msg=("Wir wünschen dir ein großartiges Turnier und viele schöne Gefechte! " * 4)[:200],
                           items=TOUR + WS + BUF + E["rental"][:1], shirts=[{"size": "XL", "fechter": 2, "spruch": 3, "name": "Maximiliane"}] * 5))
ok("very full ticket: one page, nothing lost", big.get("ok") and pages(big["pdf"]) == 1 and "Verhaltenskodex" in pdf_text(big["pdf"]) and flat(pdf_text(big["pdf"])).count("Gr. XL") == 5,
   (big.get("errors"), pages(big.get("pdf", b""))))
(SHOTS / "gift_full.pdf").write_bytes(big["pdf"])
huge = php_json(f"""
$cfg = swpa_event_cfg({E['eid']}); $old = $cfg;
$cfg['gift_hint_de'] = str_repeat('Ein sehr langer eigener Hinweistext mit vielen Worten. ', 90) . 'ENDE DES HINWEISES'; swpa_event_store({E['eid']}, $cfg);
$p = swpa_gift_pdf({big['id']}); swpa_event_store({E['eid']}, $old);
echo json_encode(['p' => base64_encode($p)]);""")
p = base64.b64decode(huge["p"])
ok("oversized hint continues on a second page", pages(p) == 2 and "ENDE DES HINWEISES" in flat(pdf_text(p)) and "Verhaltenskodex" in pdf_text(p), pages(p))

# ---------- 4. every template and the recipient address ----------
TPL = php_json(r"""
$k = swpa_mail_tpl_save('', ['name' => 'Eigene', 'subject' => 'Hinweis {event} #### Note {event}', 'body' => "Liebe/r {vorname} {nachname},\n\nTreffpunkt 9 Uhr.\n####\nDear {vorname} {nachname},\n\nMeet at 9."]);
$m = swpa_mail_tpl_save('', ['name' => 'Geld', 'subject' => 'Buffet #### Buffet', 'body' => "Hallo {vorname},\n\ndas Buffet kostet 15 € vor Ort."]);
echo json_encode([$k, $m]);""")
own, money = TPL
for key in ["paid", "changed", "cancelled", "reminder", "info", own, money]:
    start = mail_pos()
    php(f"swpa_mail_send_tpl({RID}, '{key}'); swpa_mail_send_tpl({r2['id']}, '{key}');")
    ms = mails_since(start)
    de = [m for m in ms if m.startswith("max@")]
    en = [m for m in ms if m.startswith("eve@")]
    de_hi = "Liebe/r Max Schenker," if key == own else "Hallo Max Schenker,"
    en_hi = "Dear Eve Payer," if key == own else ("Hallo Eve Payer," if key == money else "Hi Eve Payer,")
    ok(f"template {key}: giver greeted, ticket named (DE + EN)", de and en and de_hi in de[0] and "das Ticket für Erika Beschenkt" in de[0] and "(Geschenkticket für Erika Beschenkt)" in de[0]
       and "Hallo Erika" not in de[0] and en_hi in en[0] and "Liam Beschenkt" in en[0] and "Hi Liam" not in en[0], (de[:1], en[:1]))
    if key == "changed":
        ok("changed mail: invoice + new confirmation", de and sorted(attachments(de[0])) == sorted([f"Rechnung-{NUM}.pdf", "Ticketbestaetigung-Erika-Beschenkt.pdf"]), de and attachments(de[0]))

# the gifted person's address was added in the backend
php(f"$d = get_post_meta({RID}, '_swpa_data', true); $d['gift']['email'] = 'erika@example.org'; update_post_meta({RID}, '_swpa_data', $d);")
for key, to in [("info", "erika"), (own, "erika"), (money, "max"), ("reminder", "max"), ("paid", "max"), ("changed", "max"), ("cancelled", "max")]:
    start = mail_pos()
    php(f"swpa_mail_send_tpl({RID}, '{key}');")
    ms = mails_since(start)
    good = len(ms) == 1 and ms[0].startswith(f"{to}@example.org")
    if to == "erika":
        good = good and ("Hallo Erika," in ms[0] or "Liebe/r Erika Beschenkt," in ms[0]) and "Attachments" not in ms[0] and "€" not in ms[0] and "Max Schenker" not in ms[0]
    ok(f"with her address: {key} goes to {to}", good, ms[:1])
ok("export address of a gift is never the giver's", php_json(f"echo json_encode([swpa_reg_participant_email(swpa_reg_get({RID})), swpa_reg_participant_email(swpa_reg_get({r2['id']}))]);") == ["erika@example.org", ""])
judges = php_json(f"""
foreach ([{RID}, {r2['id']}] as $i) swpa_reg_set_roles($i, ['kari']);
$cfg = swpa_event_cfg({E['eid']});
$rows = swpa_piranha_judge_rows($cfg, ['judges' => 'kari', 'email' => true]);
echo json_encode(array_column($rows, 5));""")
ok("Piranha judge export without the giver's address", sorted(judges) == ["", "erika@example.org"], judges)

# ---------- 5. backend save keeps the gift ----------
S = php_json(f"""
$cfg = swpa_event_cfg({E['eid']});
$reg = swpa_reg_get({RID}); $d = $reg['data'];
$form = $d; $form['code'] = $d['discount']['code']; $form['lang'] = 'de'; $form['type'] = 'participant'; $form['status'] = 'registered'; $form['no_mail'] = 1;
unset($form['gift']); $out = [];
$save = function ($more) use ($cfg, $form) {{ $r = swpa_reg_save_admin($cfg, {RID}, $more + $form); return [$r['ok'], swpa_reg_get({RID})['data'], array_keys($r['errors'])]; }};
$g = ['gift_form' => 1, 'gift' => 1, 'gift_from' => 'Onkel Max', 'gift_msg' => 'Neu', 'gift_design' => 'brief', 'gift_email' => 'erika@example.org', 'gift_checked' => 1];
$con = $d['consents']; $con['photos'] = 'yes';
$out['full'] = $save(['consents' => $con] + $g);
$out['pdf'] = base64_encode(swpa_gift_pdf({RID}));
$out['noform'] = $save([]);
$out['bad'] = $save(['gift_email' => 'kaputt'] + $g);
$off = $cfg; $off['gift'] = false; $r = swpa_reg_save_admin($off, {RID}, $g + $form); $out['switchoff'] = isset(swpa_reg_get({RID})['data']['gift']);
$out['unset'] = $save(['gift_form' => 1]);
$save($g);
$out['total'] = [$reg['total'], swpa_reg_get({RID})['total'], $reg['invoice']['number'], swpa_reg_get({RID})['invoice']['number']];
echo json_encode($out);""")
d = S["full"][1]
ok("backend save keeps and changes the gift fields", S["full"][0] and d["gift"]["msg"] == "Neu" and d["gift"]["design"] == "brief" and d["gift"]["email"] == "erika@example.org"
   and d["gift"]["checked"] and d["gift"]["consent_by"] == "Max Schenker", d.get("gift"))
ok("photo consent can be set in the ticket", d["consents"]["photos"] == "yes", d["consents"])
ok("save without gift fields keeps the gift", S["noform"][1].get("gift") == d["gift"], S["noform"][1].get("gift"))
ok("invalid address of the gifted person is reported", not S["bad"][0] and "gift_email" in S["bad"][2], S["bad"][2])
ok("switch off later: existing gift stays", S["switchoff"])
ok("unchecking removes the gift", "gift" not in S["unset"][1])
ok("price and invoice number untouched", S["total"][0] == S["total"][1] and S["total"][2] == S["total"][3], S["total"])
ok("after check-in confirmation the photo line says yes", "Foto/Video: ja" in flat(pdf_text(base64.b64decode(S["pdf"]))))

# ---------- 6. event without the switch = as before ----------
start = mail_pos()
o = create(E["off"], inp(items=[E["otour"][0]], email="normal@example.org", consents={**CONS, "photos": "yes"}, gift="1"))
ok("switch off: 'gift' from the request is ignored", o.get("ok") and "gift" not in o["data"] and o["data"]["consents"]["photos"] == "yes" and o["pdf"] == b"", o.get("data"))
b = [m for m in mails_since(start) if m.startswith("normal@")]
ok("switch off: normal confirmation, only the invoice", b and attachments(b[0]) == [f"Rechnung-{o['invoice']}.pdf"] and "Hallo Erika," in b[0]
   and "vielen Dank für deine Anmeldung" in b[0] and "Geschenk" not in b[0], b and b[0][:400])
html = php_json("echo json_encode(['on' => swpa_shortcode(['event' => 'gift-test']), 'off' => swpa_shortcode(['event' => 'gift-off'])]);")
ok("switch off: no gift fields in the form", "gift" not in html["off"].lower().replace("gift-off", "") and "Geschenk" not in html["off"])
ok("switch on: gift fields in the form", 'name="gift"' in html["on"] and "Geschenkurkunde" in html["on"])
ok("HEMA ID help in both forms", all("swpa-hrhelp" in h for h in html.values()))
ed = php_json(f"""
$c = swpa_event_cfg({E['eid']}); $raw = $c; $raw['day_prices'] = '40; 60';
$raw['questions'] = []; $raw['codes'] = []; unset($raw['shirt']);
$raw['gift'] = 1; $raw['gift_hint_de'] = str_replace(' ', ' ', SWPA_GIFT_HINT_DE); $raw['gift_hint_en'] = "Own text for {{name}}.";
$a = swpa_event_sanitize($raw, $c); unset($raw['gift']); $b = swpa_event_sanitize($raw, $c);
echo json_encode([$a['gift'], $a['gift_hint_de'], $a['gift_hint_en'], $b['gift'], swpa_event_template()['gift']]);""")
ok("event editor: switch and hint texts saved (default text stored empty)", ed == [True, "", "Own text for {name}.", False, False], ed)

# ---------- 7. free event: confirmation without invoice ----------
start = mail_pos()
f = create(E["free"], {"first": "Fini", "last": "Frei", "email": "pate@example.org", "club": "Testclub", "hr_id": "000", "items": [E["ftour"][0]],
                       "consents": dict(CONS), "gift": "1", "gift_from": "Pate"})
b = [m for m in mails_since(start) if m.startswith("pate@")]
ok("free gift: no invoice, confirmation PDF attached", f.get("ok") and f["invoice"] == "" and pages(f["pdf"]) == 1 and b and attachments(b[0]) == ["Ticketbestaetigung-Fini-Frei.pdf"], (f.get("errors"), b and attachments(b[0])))
ok("free gift: greeted by the giver name, no money talk", b and "Hallo Pate," in b[0] and "IBAN" not in b[0] and "Rechnung" not in b[0], b and b[0][:400])

# ---------- 8. download links over HTTP ----------
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_%'\"); wp_cache_flush();")
resp = requests.post(URL + "/?rest_route=/swpa/v1/register", json={**inp(email="dl@example.org"), "event": "gift-test", "lang": "de"}).json()
docs = resp.get("downloads") or []
ok("page after submit: two separate downloads, no combined one", resp.get("ok") and len(docs) == 2 and "download" not in resp and "Geschenkticket für Erika Beschenkt" in resp["message"], resp)
inv_url, gift_url = [d["url"].replace("localhost", "127.0.0.1") for d in docs]
a, g = requests.get(inv_url), requests.get(gift_url)
ok("invoice link gives the invoice only", a.status_code == 200 and resp["invoice"] in pdf_text(a.content) and pages(a.content) == 1, a.status_code)
ok("gift link gives the confirmation without amounts", g.status_code == 200 and not money_free(g.content, resp["invoice"]) and "Ticketbestaetigung" in g.headers["Content-Disposition"]
   and resp["invoice"] not in g.headers["Content-Disposition"], (g.status_code, g.headers.get("Content-Disposition")))
did = int(re.search(r"id=(\d+)", gift_url).group(1))
tries = [gift_url.replace("doc=gift", "doc=invoice"), gift_url.replace("doc=gift", "doc="), gift_url.replace("&doc=gift", ""),
         inv_url.replace("doc=invoice", "doc=gift"), gift_url.replace(f"id={did}", f"id={RID}"), gift_url + "&doc=invoice"]
legacy = php_json(f"echo json_encode([swpa_download_url({did})]);")[0].replace("localhost", "127.0.0.1")
codes = [requests.get(u).status_code for u in tries + [legacy]]
ok("gift token never opens the invoice (and no other mix-up)", codes == [404] * 7, codes)
normal = php_json(f"echo json_encode([swpa_download_url({o['id']})]);")[0].replace("localhost", "127.0.0.1")
n = requests.get(normal)
ok("normal tickets: combined link as before", n.status_code == 200 and pages(n.content) == 2)
php(f"update_post_meta({did}, '_swpa_status', 'cancelled');")
ok("cancelled gift is marked on the confirmation", "STORNIERT" in pdf_text(requests.get(gift_url).content))

cash = requests.post(URL + "/?rest_route=/swpa/v1/register", json={**inp(email="bar@example.org", payment="cash"), "event": "gift-test", "lang": "de"}).json()
cg = requests.get(cash["downloads"][-1]["url"].replace("localhost", "127.0.0.1"))
ok("cash on site: confirmation without amounts or payment method", cash.get("ok") and len(cash["downloads"]) == 2 and not money_free(cg.content, cash["invoice"])
   and not re.search(r"\bbar\b|vor Ort", flat(pdf_text(cg.content))), {k: v for k, v in cash.items() if k != "girocode"})

# ---------- 9. waiting list ----------
start = mail_pos()
php(f"$c = swpa_event_cfg({E['eid']}); swpa_wait_add($c, ['first' => 'Erika', 'last' => 'Warte', 'email' => 'w@example.org', 'gift' => '1'], 'de');"
    "$e = swpa_wait_get($c['id'])[0]; swpa_wait_mail_confirm($c, $e); swpa_wait_invite($c, $e['id']);")
w = mails_since(start)
ok("waiting list mails do not greet the giver with the other name", len(w) == 2 and all("Hallo Erika" not in m and "Geschenkticket für Erika Warte" in m for m in w), w)

# ---------- 10. browser: form and backend ----------
php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_%'\"); wp_cache_flush();"
    "foreach (['gift-anmeldung' => 'lang=\"de\"', 'gift-registration' => 'lang=\"en\"'] as $s => $l) { if (!get_page_by_path($s)) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $s, 'post_name' => $s, 'post_content' => \"[swp_anmeldung event=\\\"gift-test\\\" $l]\"]); }")
with sync_playwright() as p:
    br = p.chromium.launch(channel="msedge", headless=True)
    for lang, slug, width in [("de", "gift-anmeldung", 1280), ("en", "gift-registration", 390)]:
        pg = br.new_page(viewport={"width": width, "height": 900})
        errors = []
        pg.on("pageerror", lambda e: errors.append(str(e)))
        pg.goto(f"{URL}/{slug}/", wait_until="networkidle")
        form = pg.locator("form.swpa-form")
        box = pg.locator(".swpa-gift-box")
        photo = pg.locator("[data-nogift]")
        legend = form.locator("fieldset legend").first
        was = legend.inner_text()
        pg.fill("input[name=first]", "Erika")
        pg.fill("input[name=last]", "Browser")
        ok(f"{lang}: gift parts hidden at first, billing name follows", box.is_hidden() and photo.is_visible() and pg.input_value("input[name=bill_name]") == "Erika Browser")
        pg.check("input[name=gift]")
        ok(f"{lang}: gift parts shown, photo question gone", box.is_visible() and photo.is_hidden() and pg.locator(".swpa-gift-note").is_visible())
        ok(f"{lang}: headings and e-mail label changed", legend.inner_text() == ("Beschenkte Person" if lang == "de" else "Gift recipient")
           and ("Deine E-Mail (für Rechnung und Ticket)" if lang == "de" else "Your e-mail (for invoice and ticket)") in form.inner_text(), legend.inner_text())
        ok(f"{lang}: billing name no longer taken from the gifted person", pg.input_value("input[name=bill_name]") == "")
        pg.uncheck("input[name=gift]")
        ok(f"{lang}: unchecking restores the form", box.is_hidden() and photo.is_visible() and legend.inner_text() == was and pg.input_value("input[name=bill_name]") == "Erika Browser")
        pg.check("input[name=gift]")
        pg.locator(".swpa-hrhelp summary").click()
        ok(f"{lang}: HEMA ID help opens", pg.locator(".swpa-hrhelp ol").is_visible())
        pg.fill("input[name=email]", f"browser-{lang}@example.org")
        pg.fill("input[name=nationality]", "deutsch")
        pg.fill("input[name=club]", "Testclub")
        pg.fill("input[name=hr_id]", "000")
        pg.fill("input[name=gift_from]", "Mama & Papa")
        pg.fill("textarea[name=gift_msg]", "Alles Gute!\nBis bald")
        pg.fill("input[name=bill_name]", "Max Browser")
        pg.fill("input[name=bill_street]", "Weg 1")
        pg.fill("input[name=bill_zip]", "12345")
        pg.fill("input[name=bill_city]", "Ort")
        pg.locator(f"input[name='items[]'][value='{TOUR[0]}']").check()
        for cb in pg.locator("label.swpa-check:not(.swpa-gift-toggle) input[type=checkbox]").all():
            if cb.is_visible():
                cb.check()
        overflow = pg.evaluate("document.documentElement.scrollWidth - window.innerWidth")
        ok(f"{lang}: no horizontal scrolling at {width} px", overflow <= 0, overflow)
        pg.screenshot(path=str(SHOTS / f"gift_form_{lang}_{width}.png"), full_page=True)
        pg.click("button.swpa-submit")
        pg.wait_for_selector(".swpa-done a.swpa-download", timeout=30000)
        ok(f"{lang}: thank you with two downloads", pg.locator(".swpa-done a.swpa-download").count() == 2, pg.locator(".swpa-done").inner_text())
        pg.locator(".swpa-done").screenshot(path=str(SHOTS / f"gift_done_{lang}_{width}.png"))
        ok(f"{lang}: no JS errors", not errors, errors)
        got = php_json(f"""$o = []; foreach (swpa_reg_ids({E['eid']}) as $i) {{ $r = swpa_reg_get($i); if ($r['data']['email'] === 'browser-{lang}@example.org') $o = $r['data']; }} echo json_encode($o);""")
        ok(f"{lang}: stored as gift", got.get("gift", {}).get("from") == "Mama & Papa" and got["gift"]["msg"] == "Alles Gute!\nBis bald" and got["consents"]["photos"] == "no"
           and got["bill_name"] == "Max Browser", got)
        pg.close()

    # other width of each language, for the screenshots
    for lang, slug, width in [("de", "gift-anmeldung", 390), ("en", "gift-registration", 1280)]:
        pg = br.new_page(viewport={"width": width, "height": 900})
        pg.goto(f"{URL}/{slug}/", wait_until="networkidle")
        pg.check("input[name=gift]")
        overflow = pg.evaluate("document.documentElement.scrollWidth - window.innerWidth")
        ok(f"{lang}: no horizontal scrolling at {width} px", overflow <= 0, overflow)
        pg.screenshot(path=str(SHOTS / f"gift_form_{lang}_{width}.png"), full_page=True)
        pg.close()

    pg = br.new_context(viewport={"width": 1600, "height": 1000}, accept_downloads=True).new_page()
    errors = []
    pg.on("pageerror", lambda e: errors.append(str(e)))
    pg.goto(URL + "/wp-login.php")
    pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
    pg.wait_for_load_state("networkidle")
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={E['eid']}")
    rows = pg.locator(".swpa-table tbody tr").count()
    ok("list: gift marker and check-in reminder", pg.locator(".swpa-gift-tag").count() > 3 and "Zustimmungen und Foto kurz bestätigen lassen" in pg.locator(".swpa-table").inner_text())
    pg.screenshot(path=str(SHOTS / "gift_admin_list.png"))
    pg.select_option("select[name=gift]", "no")
    pg.click(".swpa-filters button")
    ok("list: filter 'without gifts'", pg.locator(".swpa-gift-tag").count() == 0 and pg.locator(".swpa-table tbody tr").count() < rows)
    with pg.expect_download() as dl:
        pg.click("a.page-title-action:has-text('CSV-Export')")
    csv = Path(dl.value.path()).read_text(encoding="utf-8-sig")
    ok("CSV: gift columns at the end", csv.split("\n")[0].rstrip().endswith('"Geschenk: beim Check-in bestätigt"') and "Onkel Max" in csv and "Max Schenker" in csv, csv[:400])
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&id={RID}&event={E['eid']}")
    ok("ticket: gift fields and PDF button", pg.input_value("input[name=gift_from]") == "Onkel Max" and pg.locator("a:has-text('Ticketbestätigung ohne Preis')").count() == 1)
    pg.screenshot(path=str(SHOTS / "gift_admin_ticket.png"), full_page=True)
    link = pg.locator("a:has-text('Ticketbestätigung ohne Preis')").get_attribute("href")
    res = pg.context.request.get(link.replace("localhost", "127.0.0.1"))
    ok("ticket: PDF button delivers the confirmation", res.ok and res.body()[:4] == b"%PDF" and not money_free(res.body(), NUM), res.status)
    pg.uncheck("input[name=gift_checked]")
    pg.click("button.button-primary:has-text('Speichern')")
    pg.wait_for_load_state("networkidle")
    ok("ticket: saved in the browser, gift kept", pg.input_value("input[name=gift_from]") == "Onkel Max" and pg.input_value("input[name=gift_email]") == "erika@example.org"
       and pg.locator(".notice-warning:has-text('Zustimmungen und Foto')").count() == 1)
    # group mail: info goes to the gifted person where known, else to the giver
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa-mail&event={E['eid']}&preset=info")
    pg.click("button[name=preview]")
    lst = pg.locator(".swpa-rcpt").inner_text()
    ok("group mail preview shows who gets it", "<erika@example.org> (Geschenk: an die beschenkte Person)" in lst and "<liga@example.org> (Geschenk: an die schenkende Person)" in lst, lst)
    start = mail_pos()
    pg.once("dialog", lambda d: d.accept())
    pg.click("button[name=action][value=swpa_mail_send]")
    pg.wait_for_load_state("networkidle")
    ms = mails_since(start)
    e1 = [m for m in ms if m.startswith("erika@")]
    l1 = [m for m in ms if m.startswith("liga@")]
    ok("group mail: salutations right", e1 and "Hallo Erika," in e1[0] and "Max Schenker" not in e1[0] and l1 and "Hallo Max Schenker," in l1[0] and "das Ticket für Erika Beschenkt" in l1[0],
       (e1[:1], l1[:1]))
    start = mail_pos()
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa-mail&event={E['eid']}&preset=reminder&mode=unpaid")
    pg.click("button[name=preview]")
    pg.once("dialog", lambda d: d.accept())
    pg.click("button[name=action][value=swpa_mail_send]")
    pg.wait_for_load_state("networkidle")
    ms = mails_since(start)
    ok("group reminder: never to the gifted person", ms and not [m for m in ms if m.startswith("erika@")] and any(m.startswith("max@") and "Hallo Max Schenker," in m for m in ms), [m[:80] for m in ms])
    pg.goto(f"{URL}/wp-admin/admin.php?page=swpa-events&edit={E['eid']}")
    ok("event editor: switch and hint text", pg.is_checked("input[name='cfg[gift]']") and "{weitergaben}" in pg.input_value("textarea[name='cfg[gift_hint_de]']"))
    ok("backend: no JS errors", not errors, errors)
    br.close()

# ---------- 11. deleting the personal data removes the gift ----------
left = php_json(f"swpa_reg_purge({RID}); $r = swpa_reg_get({RID}); echo json_encode([isset($r['data']['gift']), swpa_invoice_pdf({RID}) !== null, swpa_gift_pdf({RID}) === null]);")
ok("purge: gift data gone, invoice still there", left == [False, True, True], left)

php(r"""
foreach (['gift-test', 'gift-off', 'gift-free'] as $slug) {
    $e = swpa_event_by_slug($slug); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); delete_post_meta($e['id'], '_swpa_wait'); wp_delete_post($e['id'], true); }
}
foreach (['gift-anmeldung', 'gift-registration'] as $s) { $pg = get_page_by_path($s); if ($pg) wp_delete_post($pg->ID, true); }
$b = get_option('swpa_gift_test_backup');
if (is_array($b)) { update_option('swpa_settings', $b['s'], false); update_option('swpa_invoice_seq', $b['seq'], false); update_option('swpa_mail_tpl', $b['tpl'], false); delete_option('swpa_gift_test_backup'); }
global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%swpa_%'");
""")

fails = [n for n, c in results if not c]
print(f"\n{len(results) - len(fails)}/{len(results)} passed")
sys.exit(1 if fails else 0)
