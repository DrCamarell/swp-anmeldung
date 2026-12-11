"""Deleting registrations for good (bulk action and edit page), local test WP on :8098, Edge via Playwright."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, URL

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


ids = php_json(r"""
$e = swpa_event_by_slug('delete-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); }
$seq = get_option('swpa_invoice_seq', []); foreach (array_keys($seq) as $k) { if (str_starts_with($k, 'DEL')) unset($seq[$k]); } update_option('swpa_invoice_seq', $seq, false);
$cfg = swpa_event_template(); $cfg['slug'] = 'delete-test'; $cfg['title_de'] = 'Delete-Test'; $cfg['abbr'] = 'DEL';
$eid = swpa_event_store(0, $cfg); $cfg = swpa_event_cfg($eid);
$mk = function ($last, $inv) use ($cfg, $eid) {
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "$last, Test"]);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => 'Test', 'last' => $last, 'email' => "$last@example.org", 'club' => 'Club X',
        'bill_name' => "Test $last", 'payment' => 'transfer', 'items' => [$cfg['items'][0]['key']], 'consents' => []]);
    update_post_meta($id, '_swpa_lang', 'de'); update_post_meta($id, '_swpa_total', 40); update_post_meta($id, '_swpa_status', 'registered');
    if ($inv) { swpa_invoice_create($id); }
    return $id;
};
echo json_encode(['eid' => $eid, 'a' => $mk('Alpha', true), 'b' => $mk('Beta', false), 'c' => $mk('Gamma', true)]);
""")
EID = ids["eid"]
exists = lambda i: php(f"echo get_post({i}) ? 1 : 0;").strip() == "1"

with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    page = b.new_context(viewport={"width": 1400, "height": 1000}).new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")

    # bulk: cancel in the dialog keeps, accept deletes
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa&event={EID}&status=all")
    page.check(f"input[name='ids[]'][value='{ids['a']}']")
    page.check(f"input[name='ids[]'][value='{ids['b']}']")
    page.select_option("select[name=bulk]", "delete")
    msgs = []
    page.once("dialog", lambda d: (msgs.append(d.message), d.dismiss()))
    page.click("button.swpa-bulk-go"); page.wait_for_timeout(800)
    ok("bulk delete asks first", msgs and "2 markierte" in msgs[0], msgs)
    ok("cancel keeps registrations", exists(ids["a"]) and exists(ids["b"]))
    page.once("dialog", lambda d: d.accept())
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")
    ok("bulk delete removes both", not exists(ids["a"]) and not exists(ids["b"]))
    ok("bulk delete notice", "2 Anmeldungen endgültig gelöscht" in page.content())
    ok("other registration kept", exists(ids["c"]))

    # other bulk actions still without dialog
    page.check(f"input[name='ids[]'][value='{ids['c']}']")
    page.select_option("select[name=bulk]", "cancel")
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")
    ok("cancel (storno) still works", php(f"echo get_post_meta({ids['c']}, '_swpa_status', true);").strip() == "cancelled")

    # edit page button
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&id={ids['c']}&event={EID}")
    msgs = []
    page.once("dialog", lambda d: (msgs.append(d.message), d.accept()))
    page.click("button.swpa-delete"); page.wait_for_load_state("networkidle")
    ok("edit page delete names the invoice number", msgs and "-DEL20" in msgs[0], msgs)
    ok("edit page delete removes registration", not exists(ids["c"]))
    ok("back on the list with notice", "page=swpa" in page.url and "Anmeldung endgültig gelöscht" in page.content(), page.url)

    # invoice numbers are not given out again
    n = php_json(f"""$cfg = swpa_event_cfg({EID});
$id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => 'Delta']);
update_post_meta($id, '_swpa_event', {EID}); update_post_meta($id, '_swpa_data', ['first' => 'T', 'last' => 'Delta', 'bill_name' => 'T', 'items' => [$cfg['items'][0]['key']], 'consents' => []]);
update_post_meta($id, '_swpa_total', 40); update_post_meta($id, '_swpa_status', 'registered'); update_post_meta($id, '_swpa_lang', 'de');
swpa_invoice_create($id); echo json_encode([swpa_reg_get($id)['invoice']['number']]);""")
    ok("next invoice number continues (no reuse)", n[0].endswith("-003"), n)

    # wrong nonce is refused
    r = page.request.post(f"{URL}/wp-admin/admin-post.php", form={"action": "swpa_delete", "id": "1", "_wpnonce": "x"})
    ok("delete without valid nonce refused", r.status in (403, 200) and "endgültig gelöscht" not in r.text())
    # event list: switch mode off / by period / open now
    php(f"$c = swpa_event_cfg({EID}); $c['active'] = false; $c['open'] = '2099-01-01T00:00'; $c['close'] = '2099-02-01T00:00'; swpa_event_store({EID}, $c);")
    st = lambda: php_json(f"$c = swpa_event_cfg({EID}); echo json_encode([swpa_event_state($c), !empty($c['force_open'])]);")
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events")
    row = page.locator("tr", has=page.locator(f"a:has-text('Delete-Test')"))
    row.locator("a.swpa-mode[data-mode=period]").click(); page.wait_for_load_state("networkidle")
    ok("mode 'nach Zeitraum': active, waits for start", st() == ["before", False], st())
    page.once("dialog", lambda d: d.dismiss())
    row = page.locator("tr", has=page.locator(f"a:has-text('Delete-Test')"))
    row.locator("a.swpa-mode[data-mode=open]").click(); page.wait_for_timeout(800)
    ok("'jetzt offen' asks first (cancel keeps)", st() == ["before", False], st())
    page.once("dialog", lambda d: d.accept())
    row.locator("a.swpa-mode[data-mode=open]").click(); page.wait_for_load_state("networkidle")
    ok("mode 'jetzt offen': open despite period", st() == ["open", True], st())
    ok("list shows bridged period", "Zeitraum überbrückt" in page.content())
    row = page.locator("tr", has=page.locator(f"a:has-text('Delete-Test')"))
    ok("no delete button while active", row.locator("button.swpa-evdelete-btn").count() == 0)
    row.locator("a.swpa-mode[data-mode=off]").click(); page.wait_for_load_state("networkidle")
    ok("mode 'Aus': inactive", st() == ["inactive", False], st())

    # delete from the list: wrong slug refused, right slug deletes event + registrations
    regs = php_json(f"echo json_encode(swpa_reg_ids({EID}));")
    row = page.locator("tr", has=page.locator(f"a:has-text('Delete-Test')"))
    msgs = []
    def wrong(d):
        msgs.append(d.message)
        d.accept("falsch") if d.type == "prompt" else d.accept()
    page.on("dialog", wrong)
    row.locator("button.swpa-evdelete-btn").click(); page.wait_for_timeout(1000)
    page.remove_listener("dialog", wrong)
    ok("delete asks for the slug with counts", msgs and "delete-test" in msgs[0] and f"{len(regs)} Anmeldungen" in msgs[0], msgs)
    ok("wrong slug: nothing deleted", exists(EID))
    r = page.request.post(f"{URL}/wp-admin/admin-post.php", form={"action": "swpa_event_delete", "event_id": str(EID), "confirm": "",
        "_wpnonce": row.locator("input[name=_wpnonce]").get_attribute("value")})
    ok("server checks the slug too", exists(EID))
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-events")
    row = page.locator("tr", has=page.locator(f"a:has-text('Delete-Test')"))
    page.once("dialog", lambda d: d.accept("delete-test"))
    row.locator("button.swpa-evdelete-btn").click(); page.wait_for_load_state("networkidle")
    ok("event deleted", not exists(EID))
    ok("its registrations deleted", regs and not any(exists(r) for r in regs), regs)
    ok("event deleted notice", "Event gelöscht" in page.content())
    other = php("$e = swpa_event_by_slug('test'); echo $e ? 1 : 0;").strip()
    ok("other events untouched", other == "1")
    ok("no JS errors", not js_errors, js_errors)
    b.close()

php(f"foreach (swpa_reg_ids({EID}) as $r) wp_delete_post($r, true); if (get_post({EID})) wp_delete_post({EID}, true);")
passed = sum(1 for _, c in results if c)
print(f"\n{passed}/{len(results)} passed")
sys.exit(0 if passed == len(results) else 1)
