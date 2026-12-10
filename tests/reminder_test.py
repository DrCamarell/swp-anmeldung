"""Mail reminder before/after the deletion deadline (local test WP on :8098). Fake data, removed at the end."""
import re, sys
from wphelper import php, php_json, WP

MAILS, LOG = WP / "wp-content" / "test-mails.txt", WP / "wp-content" / "debug.log"
results = []


def ok(name, cond, info=""):
    results.append(bool(cond))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if not cond else ""))


CLEAN = r"""$e = swpa_event_by_slug('remind-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); }"""
mail_start = MAILS.stat().st_size if MAILS.exists() else 0
log_start = LOG.stat().st_size if LOG.exists() else 0
try:
    r = php_json(CLEAN + r"""
    // other events of the test site must not influence the counts
    $cfg = swpa_event_template(); $cfg['slug'] = 'remind-test'; $cfg['title_de'] = 'Remind-Test'; $cfg['end'] = '2031-02-07';
    $eid = swpa_event_store(0, $cfg); $due = swpa_event_purge_due_ts(swpa_event_cfg($eid)); $D = DAY_IN_SECONDS;
    foreach (swpa_event_list() as $e) { if ($e['id'] !== $eid) { $skip[] = $e['id']; } }
    add_filter('pre_wp_mail', fn($x, $a) => str_contains($a['subject'], 'Remind-Test') ? $x : true, 99, 2);
    add_filter('update_post_metadata', fn($x, $id, $k) => $k === '_swpa_purge_reminder' && $id !== $eid ? true : $x, 10, 3);
    add_filter('add_post_metadata', fn($x, $id, $k) => $k === '_swpa_purge_reminder' && $id !== $eid ? true : $x, 10, 3);
    $c = 0; add_filter('pre_wp_mail', function ($x, $a) use (&$c) { $c += str_contains($a['subject'], 'Remind-Test') ? 1 : 0; return $x; }, 100, 2);
    $run = function ($t) use (&$c) { $c = 0; swpa_purge_reminders_send($t); return $c; };
    $o['noregs'] = $run($due);
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => 'Geheim, Test']);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => 'Test', 'last' => 'Geheim', 'email' => 'geheim@example.org', 'items' => []]);
    $o['early'] = $run($due - 29 * $D);
    $fail = fn($x) => false; add_filter('pre_wp_mail', $fail, 98);
    $run($due - 28 * $D); remove_filter('pre_wp_mail', $fail, 98);
    $o['mark_after_fail'] = get_post_meta($eid, '_swpa_purge_reminder', true);
    $o['d28'] = $run($due - 28 * $D); $o['d27'] = $run($due - 27 * $D);
    $o['d7'] = $run($due - 7 * $D); $o['d6'] = $run($due - 6 * $D);
    $o['o0'] = $run($due); $o['o0b'] = $run($due + 6 * $D); $o['o1'] = $run($due + 7 * $D);
    swpa_event_purge($eid); $o['purged'] = $run($due + 30 * $D);
    $o['date'] = wp_date('d.m.Y', $due); $o['cron'] = wp_get_schedule(SWPA_REMINDER_HOOK); $o['hook'] = has_action(SWPA_REMINDER_HOOK);
    echo json_encode($o);""")
finally:
    php(CLEAN)
mails = MAILS.read_bytes()[mail_start:].decode("utf-8", "replace")
ok("no mail without registrations", r["noregs"] == 0, r)
ok("no mail 29 days before", r["early"] == 0, r)
ok("failed mail is not marked as sent", r["mark_after_fail"] == "", r)
ok("one mail 28 days before", (r["d28"], r["d27"]) == (1, 0), r)
ok("one mail 7 days before", (r["d7"], r["d6"]) == (1, 0), r)
ok("weekly after the deadline", (r["o0"], r["o0b"], r["o1"]) == (1, 0, 1), r)
ok("no mail after deletion", r["purged"] == 0, r)
ok("daily cron scheduled", r["cron"] == "daily" and r["hook"], r)
ok("subject, date and link", "Erinnerung: Anmeldedaten löschen" in mails and "Überfällig: " in mails and r["date"] == "07.02.2032"
   and r["date"] in mails and "#swpa-purge" in mails, mails[:600])
ok("no participant data in the mail", "eheim" not in mails.replace("Geheimnis", ""), mails[:600])
log = LOG.read_bytes()[log_start:].decode("utf-8", "replace") if LOG.exists() else ""
ok("no PHP errors/warnings", not re.search(r"PHP (Fatal|Warning|Notice|Deprecated|Parse)", log), log[:500])
print(f"\n{sum(results)}/{len(results)} passed")
sys.exit(0 if all(results) else 1)
