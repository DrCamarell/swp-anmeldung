"""Roles (several per registration): automatic ones, manual ones, filter, bulk, edit form, mail recipients, CSV, purge.
Local test WP on :8098, Edge via Playwright. Creates its own event "roles-test" and removes it afterwards."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, URL

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


CLEAN = r"""
$e = swpa_event_by_slug('roles-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); }
"""
ids = php_json(CLEAN + r"""
$cfg = swpa_event_template(); $cfg['slug'] = 'roles-test'; $cfg['title_de'] = 'Roles-Test'; $cfg['abbr'] = 'ROL';
$eid = swpa_event_store(0, $cfg); $cfg = swpa_event_cfg($eid);
$item = fn($g) => array_values(array_filter($cfg['items'], fn($i) => $i['group'] === $g))[0]['key'];
[$dinner, $judge] = $cfg['questions'];
$mk = function ($last, $items, $judgeOpt, $type = 'participant') use ($cfg, $eid, $dinner, $judge) {
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "$last, Test"]);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => 'Test', 'last' => $last, 'email' => 'roles-' . $id . '@example.org', 'club' => '', 'payment' => 'cash',
        'items' => $items, 'answers' => [$dinner['key'] => $dinner['options'][0]['key'], $judge['key'] => $judge['options'][$judgeOpt]['key']], 'consents' => []]);
    update_post_meta($id, '_swpa_lang', 'de'); update_post_meta($id, '_swpa_total', 0); update_post_meta($id, '_swpa_status', 'registered');
    update_post_meta($id, '_swpa_type', $type);
    return $id;
};
echo json_encode(['eid' => $eid,
    'lic' => $mk('Lizenz', [$item('tournament'), $item('workshop')], 0),
    'nolic' => $mk('Ohne', [$item('workshop')], 1),
    'no' => $mk('Nein', [$item('tournament')], 2),
    'visit' => $mk('Besuch', [$item('other')], 2),
    'help' => $mk('Hilfe', [], 2, 'helper')]);
""")
EID = ids.pop("eid")
name_of = {str(v): k for k, v in ids.items()}
BASE = f"{URL}/wp-admin/admin.php?page=swpa&event={EID}"


def roles():
    return php_json(f"$c = swpa_event_cfg({EID}); $o = []; foreach (swpa_reg_ids({EID}) as $i) $o[$i] = swpa_reg_roles($c, swpa_reg_get($i)); echo json_encode($o);")


def listed(page):
    return sorted(name_of.get(i, i) for i in page.locator("table.swpa-table tbody tr[data-id]").evaluate_all("rs => rs.map(r => r.dataset.id)"))


def bulk(page, names, action):
    for n in names:
        page.check(f"input[name='ids[]'][value='{ids[n]}']")
    page.select_option("select[name=bulk]", action)
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")


with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    page = b.new_context(viewport={"width": 1600, "height": 1100}, accept_downloads=True).new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")

    r = roles()
    R = lambda n: r[str(ids[n])]
    ok("auto: licence + tournament + workshop", R("lic") == ["kari_maybe", "tournament", "workshop"], R("lic"))
    ok("auto: judge without licence", R("nolic") == ["kari_maybe", "workshop"], R("nolic"))
    ok("auto: 'Nein' is no possible judge (dinner 'Ja' ignored)", R("no") == ["tournament"], R("no"))
    ok("auto: visitor", R("visit") == ["visitor"], R("visit"))
    ok("auto: ticket type helper", R("help") == ["helper"], R("help"))

    page.goto(BASE)
    page.select_option("select[name=role]", "kari_maybe"); page.click(".swpa-filters button"); page.wait_for_load_state("networkidle")
    ok("filter KaRi möglich", listed(page) == ["lic", "nolic"], listed(page))
    ok("badge tooltip shows the answer", "mit KaRi-Lizenz" in (page.locator(f"tr[data-id='{ids['lic']}'] .swpa-role-kari_maybe").get_attribute("title") or ""))

    bulk(page, ["lic"], "roleadd_kari")
    ok("bulk add: back with filter, confirmed judge no longer 'möglich'", listed(page) == ["nolic"] and "role=kari_maybe" in page.url, page.url)
    ok("bulk add: notice", "1 Tickets geändert." in page.content())
    page.goto(BASE + "&role=kari")
    ok("filter KaRi bestätigt", listed(page) == ["lic"], listed(page))
    page.goto(BASE)
    page.screenshot(path="tests/shots/roles_list.png", full_page=True)
    bulk(page, ["lic", "no"], "roleadd_orga")
    r = roles()
    ok("several roles per person", R("lic") == ["kari", "orga", "tournament", "workshop"] and R("no") == ["orga", "tournament"], r)
    bulk(page, ["no"], "roledel_orga")
    r = roles()
    ok("bulk remove only for the checked row", "orga" not in R("no") and "orga" in R("lic"), r)
    bulk(page, ["visit"], "roledel_visitor")
    ok("removing an automatic role explains itself", "0 Tickets geändert. Bei 1 bleibt die Rolle" in page.content())
    bulk(page, ["help"], "roleadd_kari")
    r = roles()
    ok("confirmed judge with type helper/judge is not listed as helper", R("help") == ["kari"], R("help"))

    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-edit&event={EID}&id={ids['lic']}")
    page.screenshot(path="tests/shots/roles_edit.png", full_page=True)
    ok("edit form shows stored roles", page.locator("input[name='roles[]']:checked").evaluate_all("e => e.map(x => x.value)") == ["kari", "orga"])
    page.uncheck("input[name='roles[]'][value=orga]"); page.check("input[name='roles[]'][value=instructor]")
    page.click(".swpa-edit button.button-primary"); page.wait_for_load_state("networkidle")
    r = roles()
    ok("edit form stores roles", R("lic") == ["kari", "instructor", "tournament", "workshop"], R("lic"))
    reg = php_json(f"echo json_encode(swpa_reg_get({ids['lic']}));")
    ok("ticket type unchanged", reg["type"] == "participant", reg["type"])

    for i in page.locator("input[name='roles[]']").all():
        i.uncheck()
    page.click(".swpa-edit button.button-primary"); page.wait_for_load_state("networkidle")
    r = roles()
    ok("all manual roles can be removed", R("lic") == ["kari_maybe", "tournament", "workshop"], R("lic"))

    modes = php_json(f"require_once SWPA_DIR . '/includes/admin.php'; echo json_encode(array_column(swpa_mail_recipients(swpa_event_cfg({EID}), 'role:kari', []), 'id'));")
    ok("mail recipients by role", modes == [ids["help"]], modes)
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-mail&event={EID}")
    ok("mail page offers roles", page.locator("select[name=mode] option[value='role:kari']").count() == 1)

    page.goto(BASE)
    with page.expect_download() as dl:
        page.click("a.page-title-action:has-text('CSV-Export')")
    import csv
    rows = list(csv.DictReader(open(dl.value.path(), encoding="utf-8-sig", newline=""), delimiter=";"))
    ok("CSV column Rollen", {x["Nachname"]: x["Rollen"] for x in rows}.get("Ohne") == "KaRi möglich, Workshop", [x.get("Rollen") for x in rows])

    left = php_json(f"update_post_meta({ids['help']}, '_swpa_invoice', ['number' => 'X-1', 'date' => '2026-01-01']); swpa_reg_purge({ids['help']}); echo json_encode(swpa_reg_get({ids['help']})['roles']);")
    ok("purge removes roles", left == [], left)
    ok("no JS errors", not js_errors, js_errors)
    b.close()

php(CLEAN)
passed = sum(1 for _, c in results if c)
print(f"\n{passed}/{len(results)} passed")
sys.exit(0 if passed == len(results) else 1)
