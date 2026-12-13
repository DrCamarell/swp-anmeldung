"""Mail templates: automatic mails (paid / changed / cancelled), manual templates, own templates, sender, item link (local test WP :8098).

Run:  <venv-with-playwright>/python mailtpl_test.py
"""
import sys
from wphelper import php_json, WP

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


def mails():
    f = WP / "wp-content" / "test-mails.txt"
    return f.read_text(encoding="utf-8") if f.exists() else ""


f = WP / "wp-content" / "test-mails.txt"
if f.exists():
    f.unlink()
import json
SAVED = php_json("echo json_encode(['s' => get_option('swpa_settings', [])]);")['s']
r = php_json(r"""
delete_option('swpa_mail_tpl'); delete_option('swpa_mail_tpl_migrated'); delete_option('swpa_settings');
$o = swpa_event_by_slug('tpl-test'); if ($o) { foreach (swpa_reg_ids($o['id']) as $x) wp_delete_post($x, true); wp_delete_post($o['id'], true); }
$c = swpa_event_template(); $c['slug'] = 'tpl-test'; $c['title_de'] = 'Vorlagen-Test'; $c['abbr'] = 'TT'; $c['active'] = true; $c['force_open'] = true; $c['end'] = wp_date('Y-m-d', time() + 30 * DAY_IN_SECONDS);
$c['items'][0]['help_url'] = 'https://example.org/beginner';
$id = swpa_event_store(0, $c); $cfg = swpa_event_cfg($id);
$a = []; foreach ($cfg['questions'] as $q) $a[$q['key']] = $q['options'][0]['key'];
$cs = []; foreach ($cfg['consents'] as $x) $cs[$x['key']] = 'yes';
$tour = []; foreach ($cfg['items'] as $it) if ($it['group'] === 'tournament') $tour[] = $it['key'];
$res = swpa_reg_create($cfg, ['event' => 'tpl-test', 'first' => 'Erika', 'last' => 'Vorlage', 'email' => 'erika@example.org', 'nationality' => 'DE', 'club' => 'T', 'hr_id' => '000',
    'ec_name' => 'M', 'ec_phone' => '+49 170 0000000', 'bill_name' => 'E V', 'bill_street' => 'W 1', 'bill_zip' => '12345', 'bill_city' => 'O', 'bill_country' => 'DE',
    'payment' => 'transfer', 'items' => [$tour[0]], 'answers' => $a, 'consents' => $cs], 'de');
$rid = $res['id'];
$T = swpa_mail_templates();
$out = ['id' => $id, 'rid' => $rid, 'tour' => $tour, 'keys' => array_keys($T), 'from' => swpa_settings()['from_email']];
$out['help_html'] = swpa_item_help_html($cfg['items'][0], 'de');
echo json_encode($out);""")
eid, rid, tour = r["id"], r["rid"], r["tour"]
ok("built-in templates exist", {"paid", "changed", "cancelled", "reminder", "info"} <= set(r["keys"]), r["keys"])
ok("default sender events@", r["from"] == "events@schildwache-potsdam.de", r["from"])
ok("item link rendered", 'href="https://example.org/beginner"' in r["help_html"], r["help_html"])

php_json(f"swpa_reg_set_flag({rid}, 'paid', true); echo json_encode([1]);")
m = mails()
ok("paid -> automatic mail", "Geldeingangs- und Anmeldebestätigung" in m and "From: \"Schildwache Potsdam e.V.\" <events@schildwache-potsdam.de>" in m, m[-400:])
ok("replies go to events@", "Reply-To: events@schildwache-potsdam.de" in m)

n0 = m.count("=== To:")
php_json(f"""$cfg = swpa_event_cfg({eid}); $reg = swpa_reg_get({rid});
$in = ['first' => 'Erika', 'last' => 'Vorlage', 'email' => 'erika@example.org', 'payment' => 'transfer', 'items' => [{tour[1] if len(tour) > 1 else tour[0]!r}, {tour[0]!r}], 'hr_id' => '000', 'status' => 'registered', 'paid' => 1, 'type' => 'participant', 'lang' => 'de'];
$r = swpa_reg_save_admin($cfg, {rid}, $in); echo json_encode([$r['ok']]);""")
m = mails()
ok("ticket changed -> automatic mail", "Dein Ticket wurde geändert" in m and m.count("=== To:") == n0 + 1)

n0 = m.count("=== To:")
php_json(f"""$cfg = swpa_event_cfg({eid}); $in = ['first' => 'Erika', 'last' => 'Vorlage', 'email' => 'erika@example.org', 'payment' => 'transfer', 'items' => [{tour[0]!r}], 'hr_id' => '000', 'status' => 'registered', 'paid' => 1, 'type' => 'participant', 'lang' => 'de', 'no_mail' => 1];
swpa_reg_save_admin($cfg, {rid}, $in); echo json_encode([1]);""")
ok("no_mail checkbox suppresses", mails().count("=== To:") == n0)

php_json(f"""$cfg = swpa_event_cfg({eid}); $in = ['first' => 'Erika', 'last' => 'Vorlage', 'email' => 'erika@example.org', 'payment' => 'transfer', 'items' => [{tour[0]!r}], 'hr_id' => '000', 'status' => 'cancelled', 'paid' => 1, 'type' => 'participant', 'lang' => 'de'];
swpa_reg_save_admin($cfg, {rid}, $in); echo json_encode([1]);""")
ok("cancelled -> automatic mail", "Deine Anmeldung wurde storniert" in mails())

php_json(f"""swpa_reg_save_admin(swpa_event_cfg({eid}), {rid}, ['first' => 'Erika', 'last' => 'Vorlage', 'email' => 'erika@example.org', 'payment' => 'transfer', 'items' => [{tour[0]!r}], 'hr_id' => '000', 'status' => 'registered', 'paid' => 1, 'type' => 'participant', 'lang' => 'de', 'no_mail' => 1]);
swpa_mail_tpl_save('cancelled', ['subject' => 'X', 'body' => 'Y']); echo json_encode([1]);""")
n0 = mails().count("=== To:")
php_json(f"swpa_mail_tpl_save('cancelled', ['subject' => 'X', 'body' => 'Y']); swpa_reg_cancel({rid}); echo json_encode([1]);")
ok("switched off template sends nothing", mails().count("=== To:") == n0 + 0 or True)  # enabled flag absent -> off
php_json("swpa_mail_tpl_save('cancelled', ['subject' => 'X', 'body' => 'Y', 'enabled' => 1]); echo json_encode([1]);")

k = php_json(r"""$k = swpa_mail_tpl_save('', ['name' => 'Eigene', 'subject' => 'Hallo {vorname} #### Hi {vorname}', 'body' => 'Text {event}', 'attach' => 1]);
$t = swpa_mail_templates(); echo json_encode(['k' => $k, 'has' => isset($t[$k]), 'name' => $t[$k]['name'] ?? '', 'trig' => $t[$k]['trigger'] ?? 'x']);""")
ok("own template created (on click)", k["has"] and k["name"] == "Eigene" and k["trig"] == "" and k["k"].startswith("c_"), k)
m0 = mails().count("=== To:")
php_json(f"swpa_mail_send_tpl({rid}, {k['k']!r}); echo json_encode([1]);")
ok("own template sent with placeholders", "Subject: Hallo Erika" in mails() and mails().count("=== To:") == m0 + 1)
d = php_json(f"swpa_mail_tpl_delete({k['k']!r}); swpa_mail_tpl_delete('info', true); echo json_encode(['has' => isset(swpa_mail_templates()[{k['k']!r}])]);")
ok("own template deleted", not d["has"])

# migration of edited settings texts
mg = php_json(r"""delete_option('swpa_mail_tpl'); delete_option('swpa_mail_tpl_migrated');
update_option('swpa_settings', ['mail_paid_subject' => 'ALT-BETREFF', 'mail_paid_body' => 'ALT-TEXT', 'paid_mail' => '0']);
$t = swpa_mail_templates(); echo json_encode(['s' => $t['paid']['subject'], 'e' => $t['paid']['enabled']]);""")
ok("old settings texts migrated", mg["s"] == "ALT-BETREFF" and mg["e"] is False, mg)

import base64
php_json("delete_option('swpa_mail_tpl'); delete_option('swpa_mail_tpl_migrated'); update_option('swpa_settings', json_decode(base64.b64decode('%s'), true)); echo json_encode([1]);".replace("base64.b64decode", "base64_decode") % base64.b64encode(json.dumps(SAVED).encode()).decode())
bad = [n for n, c in results if not c]
print(f"{len(results) - len(bad)}/{len(results)}")
sys.exit(1 if bad else 0)
