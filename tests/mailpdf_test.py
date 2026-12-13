"""Sender address, confirmation PDF (page 1) + invoice, spam hint (local test WP on :8098).

Run:  <venv-with-playwright>/python mailpdf_test.py
"""
import os, re, sys
from pathlib import Path
from wphelper import php_json, ENV, WP

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def mails():
    f = WP / "wp-content" / "test-mails.txt"
    return f.read_text(encoding="utf-8") if f.exists() else ""


r = php_json(r"""
$o = swpa_event_by_slug('mailpdf-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
$s = swpa_settings(); $s['from_email'] = 'events@example.org'; $s['from_name'] = 'Test Verein'; $s['reply_to'] = 'antwort@example.org'; update_option('swpa_settings', $s, false);
$c = swpa_event_template(); $c['slug'] = 'mailpdf-test'; $c['title_de'] = 'Mail-Test'; $c['abbr'] = 'MT'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$t = ''; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') { $t = $it['key']; break; }
$out = [];
foreach (['transfer', 'cash'] as $pay) {
  $res = swpa_reg_create($cfg, ['event' => 'mailpdf-test', 'first' => 'Erika', 'last' => 'Mail', 'email' => "$pay@example.org", 'nationality' => 'DE', 'club' => 'Testclub', 'hr_id' => '000',
    'ec_name' => 'Max', 'ec_phone' => '+49 170 0000000', 'bill_name' => 'Erika Mail', 'bill_street' => 'Weg 1', 'bill_zip' => '12345', 'bill_city' => 'Ort', 'bill_country' => 'DE',
    'payment' => $pay, 'items' => [$t], 'answers' => $a, 'consents' => $cs], 'de');
  $out[$pay] = $res['ok'] ?? false;
}
$id1 = swpa_reg_ids($id)[0];
$pdf = swpa_invoice_pdf($id1, true); $plain = swpa_invoice_pdf($id1, false);
$out['pages_conf'] = preg_match_all('/\/Type \/Page\b/', $pdf); $out['pages_plain'] = preg_match_all('/\/Type \/Page\b/', $plain);
$out['id'] = $id;
echo json_encode($out);""")
ok("registrations created", r["transfer"] and r["cash"])
ok("PDF with confirmation has one more page", r["pages_conf"] == r["pages_plain"] + 1, r)
m = mails()
ok("From header with own address", 'From: "Test Verein" <events@example.org>' in m)
ok("Reply-To kept", "Reply-To: antwort@example.org" in m)
ok("body mentions invoice PDF attachment", "Im Anhang findest du die Rechnung als PDF" in m)
for pay in ("transfer", "cash"):
    blk = m.split(f"=== To: {pay}@example.org")[-1].split("=== To:")[0]
    ok(f"{pay}: invoice PDF attached (invoice only)", re.search(r"Attachments: \d+_Rechnung-[A-Z]+-MT", blk) is not None and "Anmeldebestaetigung" not in blk, blk[:300])
# download link (as the form returns it): signed, gives the combined PDF; wrong token is refused
import requests
dl = php_json("$id = swpa_reg_ids(swpa_event_by_slug('mailpdf-test')['id'])[0]; echo json_encode(['u' => swpa_download_url($id)]);")["u"]
resp = requests.get(dl.replace("localhost", "127.0.0.1"))
ok("download link gives a PDF", resp.status_code == 200 and resp.headers.get("Content-Type", "").startswith("application/pdf") and resp.content[:4] == b"%PDF", resp.status_code)
ok("download PDF has confirmation + invoice (2 pages)", len(re.findall(rb"/Type /Page\b", resp.content)) == 2)
bad_resp = requests.get(re.sub(r"t=[0-9a-f]+", "t=deadbeef", dl).replace("localhost", "127.0.0.1"))
ok("wrong token refused", bad_resp.status_code == 404)
php_json("""$s = swpa_settings(); $s['from_email'] = 'events@schildwache-potsdam.de'; $s['from_name'] = ''; $s['reply_to'] = 'orga@example.org'; update_option('swpa_settings', $s, false); echo json_encode([1]);""")
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
