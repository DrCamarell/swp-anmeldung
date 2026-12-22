"""0.3.8: no invoice when nothing is due; booked lines and price stay when the event's prices change (local test WP on :8098).

Run:  <venv>/python tests/invoice_freeze_test.py
"""
import re, sys, zlib
from wphelper import WP, php_json

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


mails = WP / "wp-content" / "test-mails.txt"
start = mails.stat().st_size if mails.exists() else 0

r = php_json(r"""
$seq0 = get_option('swpa_invoice_seq', []);
$cfg = swpa_event_template();
$cfg = ['slug' => 'freeze', 'abbr' => 'FZ', 'end' => '2031-02-02', 'active' => true, 'open' => '2026-01-01T00:00', 'close' => '', 'title_de' => 'Freeze', 'title_en' => 'Freeze',
        'day_prices' => [40, 60], 'rank_fee' => 0, 'consents' => [], 'questions' => [], 'type_caps' => [],
        'codes' => [['key' => 'a', 'code' => 'FREI', 'label' => 'Frei', 'pct' => 100, 'amount' => 0, 'fixed' => '', 'extras' => ['buffet', 'rental', 'other', 'shirts'], 'type' => 'participant', 'max' => 0]]] + $cfg;
$eid = wp_insert_post(['post_type' => 'swpa_event', 'post_status' => 'publish', 'post_title' => 'Freeze']);
update_post_meta($eid, '_swpa_slug', 'freeze'); update_post_meta($eid, '_swpa_cfg', $cfg);
$cfg = swpa_event_cfg($eid);
$tour = array_values(array_filter($cfg['items'], fn($i) => $i['group'] === 'tournament'));
$in = fn($last, $more = []) => $more + ['first' => 'Test', 'last' => $last, 'email' => strtolower($last) . '@example.org', 'club' => 'Testclub', 'nationality' => 'deutsch',
    'ddhf' => $cfg['ddhf'][0]['key'] ?? '', 'hr_id' => '000', 'bill_name' => "Test $last", 'bill_street' => 'Testweg 1', 'bill_zip' => '12345', 'bill_city' => 'Teststadt',
    'bill_country' => 'Deutschland', 'payment' => 'transfer', 'items' => [$tour[0]['key']]];
$num = fn($x) => $x['invoice']['number'] ?? null;
$setcfg = function ($c) use ($eid) { update_post_meta($eid, '_swpa_cfg', $c); return swpa_event_cfg($eid); };
$o = ['err' => []];

// 1. nothing due -> no invoice, next paid one takes the first number
$free = swpa_reg_create($cfg, $in('Gratis', ['code' => 'FREI']), 'de');
$cash = swpa_reg_create($cfg, $in('Bargratis', ['code' => 'FREI', 'payment' => 'cash']), 'en');
$paid = swpa_reg_create($cfg, $in('Zahler'), 'de');
foreach ([$free, $cash, $paid] as $x) { $o['err'][] = $x['errors'] ?? []; }
$o['free_inv'] = $num(swpa_reg_get($free['id'])); $o['free_total'] = $free['total']; $o['cash_inv'] = $num(swpa_reg_get($cash['id'])); $o['paid_inv'] = $num(swpa_reg_get($paid['id']));
$o['free_pdf'] = swpa_invoice_pdf($free['id']) === null;

// 2. older registration without frozen lines: migration
delete_post_meta($paid['id'], '_swpa_lines'); delete_option('swpa_lines_frozen');
swpa_lines_migrate();
$before = swpa_reg_get($paid['id']);
$o['migrated'] = is_array($before['lines']) && isset($before['lines']['de'], $before['lines']['en']);
$o['lines_before'] = swpa_reg_lines($cfg, $before);

// 3. prices and texts change afterwards
$c2 = $cfg; $c2['day_prices'] = [55, 90]; foreach ($c2['items'] as $i => $it) { $c2['items'][$i]['de'] = 'NEU ' . $it['de']; }
$cfg = $setcfg($c2);
$after = swpa_reg_get($paid['id']);
$o['lines_after'] = swpa_reg_lines($cfg, $after);
$o['calc_after'] = swpa_reg_calc_lines($cfg, $after, 'de');
$o['pdf'] = base64_encode(swpa_invoice_pdf($paid['id']));
$new = swpa_reg_create($cfg, $in('Neupreis'), 'de');
$o['new_total'] = $new['total'];

// 4. saving a note keeps price and lines; a changed booking is priced again
$s1 = swpa_reg_save_admin($cfg, $paid['id'], $in('Zahler', ['admin_note' => 'nur Notiz', 'type' => 'participant', 'no_mail' => 1]));
$x = swpa_reg_get($paid['id']);
$o['note'] = [$s1['ok'], $s1['changed_total'], $x['total'], $x['admin_note'], swpa_reg_lines($cfg, $x) === $o['lines_before'], $num($x)];
$other = array_values(array_filter($tour, fn($i) => $i['day'] !== $tour[0]['day']))[0];
$s2 = swpa_reg_save_admin($cfg, $paid['id'], $in('Zahler', ['items' => [$tour[0]['key'], $other['key']], 'type' => 'participant', 'no_mail' => 1]));
$x = swpa_reg_get($paid['id']);
$o['change'] = [$s2['ok'], $s2['changed_total'], $x['total'], round(array_sum(array_column(swpa_reg_lines($cfg, $x), 'price')), 2), count(swpa_reg_lines($cfg, $x))];
$s3 = swpa_reg_save_admin($cfg, $paid['id'], $in('Zahler', ['items' => [$tour[0]['key'], $other['key']], 'type' => 'participant', 'override' => '12,50', 'no_mail' => 1]));
$x = swpa_reg_get($paid['id']);
$o['override'] = [$x['total'], round(array_sum(array_column(swpa_reg_lines($cfg, $x), 'price')), 2)];
swpa_mail_send_tpl($free['id'], 'changed');

// 5. purge keeps the lines of the invoice
$l = swpa_reg_lines($cfg, $x);
$o['purge'] = [swpa_reg_purge($paid['id']), swpa_reg_lines($cfg, swpa_reg_get($paid['id'])) === $l, swpa_reg_purge($free['id'])];

foreach (swpa_reg_ids($eid) as $i) { wp_delete_post($i, true); }
wp_delete_post($eid, true); update_option('swpa_invoice_seq', $seq0, false);
echo json_encode($o);""")

ok("test registrations accepted", not any(r["err"]), r["err"])
ok("free ticket: total 0, no invoice", r["free_total"] == 0 and r["free_inv"] is None and r["free_pdf"], r["free_inv"])
ok("free cash ticket: no invoice", r["cash_inv"] is None, r["cash_inv"])
ok("paid ticket gets the first number", (r["paid_inv"] or "").endswith("FZ2031-001"), r["paid_inv"])
ok("older registration migrated (DE + EN)", r["migrated"])
ok("lines unchanged after price/text change", r["lines_after"] == r["lines_before"] and r["lines_before"][0]["price"] == 40, r["lines_after"])
ok("(calculation itself would have changed)", r["calc_after"] != r["lines_before"])
import base64
pdf = base64.b64decode(r["pdf"])
txt = b"".join(zlib.decompress(m) if m[:1] == b"x" else m for m in re.findall(rb"stream\r?\n(.*?)\r?\nendstream", pdf, re.S) if m[:2] != b"\xff\xd8" and (m[:1] != b"x" or m[:2] in (b"\x78\x9c", b"\x78\xda", b"\x78\x01")))
ok("invoice PDF: old price, no new price/text/adjustment", b"40,00" in txt and b"55,00" not in txt and b"NEU " not in txt and b"Preisanpassung" not in txt)
ok("new registration pays the new price", r["new_total"] == 55, r["new_total"])
ok("saving a note keeps total, lines and number", r["note"] == [True, False, 40, "nur Notiz", True, r["paid_inv"]], r["note"])
ok("changed booking is priced again, lines = total", r["change"][:4] == [True, True, 90, 90] and r["change"][4] >= 3, r["change"])
ok("manual price: lines = total", r["override"] == [12.5, 12.5], r["override"])
ok("purge: invoice lines kept, free ticket deleted completely", r["purge"] == ["anon", True, "deleted"], r["purge"])

m = mails.read_bytes()[start:].decode("utf-8", "replace")
blk = [b for b in m.split("=== To: ")]
g = [b for b in blk if b.startswith("gratis@")]
b = [b for b in blk if b.startswith("bargratis@")]
z = [b for b in blk if b.startswith("zahler@")]
ok("free confirmation: no attachment, no bank details, 'nichts zu bezahlen'", g and "Attachments" not in g[0] and "IBAN" not in g[0] and "Es ist nichts zu bezahlen" in g[0], g[:1])
ok("free cash confirmation: no 'pay in cash'", b and "Nothing is due" in b[0] and "pay in cash" not in b[0], b[:1])
ok("paid confirmation: invoice + bank details as before", z and "Attachments" in z[0] and "IBAN" in z[0], z[:1])
ok("'ticket changed' mail does not announce an invoice", len(g) > 1 and "Rechnung hängt an" not in g[1] and "Wenn etwas nicht stimmt" in g[1], g[1:])

fails = [n for n, c in results if not c]
print(f"\n{len(results) - len(fails)}/{len(results)} passed")
sys.exit(1 if fails else 0)
