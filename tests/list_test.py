"""Ticket list: sorting by any column, extra filters, per-row mail link, selected count, bulk actions keep the view.
Local test WP on :8098, Edge via Playwright. Creates its own event "list-test" and removes it afterwards."""
import sys
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, URL

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


CLEAN = r"""
$e = swpa_event_by_slug('list-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); wp_delete_post($e['id'], true); }
"""
ids = php_json(CLEAN + r"""
$cfg = swpa_event_template(); $cfg['slug'] = 'list-test'; $cfg['title_de'] = 'List-Test'; $cfg['abbr'] = 'LST';
$eid = swpa_event_store(0, $cfg); $cfg = swpa_event_cfg($eid);
$mk = function ($last, $club, $total, $pay, $checkin, $date) use ($cfg, $eid) {
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "$last, Test", 'post_date' => $date]);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => 'Test', 'last' => $last, 'email' => 'list-' . $id . '@example.org', 'club' => $club,
        'bill_name' => "Test $last", 'payment' => $pay, 'items' => [$cfg['items'][0]['key']], 'consents' => []]);
    update_post_meta($id, '_swpa_lang', 'de'); update_post_meta($id, '_swpa_total', $total); update_post_meta($id, '_swpa_status', 'registered');
    update_post_meta($id, '_swpa_checkin', $checkin ? 1 : 0);
    return $id;
};
echo json_encode(['eid' => $eid,
    'zander' => $mk('Zander', 'Club Nord', 100, 'transfer', false, '2025-12-01 10:00:00'),
    'aepfel' => $mk('Äpfel', 'Club Süd', 40, 'cash', true, '2025-12-03 09:30:00'),
    'berg' => $mk('Berg', 'Club Nord', 5, 'transfer', true, '2025-11-20 08:00:00'),
    'mueller' => $mk('müller', '', 20, 'cash', false, '2025-12-05 18:45:00')]);
""")
EID = ids.pop("eid")
name_of = {str(v): k for k, v in ids.items()}
BASE = f"{URL}/wp-admin/admin.php?page=swpa&event={EID}"


def order(page):
    return [name_of.get(i, i) for i in page.locator("table.swpa-table tbody tr[data-id]").evaluate_all("rs => rs.map(r => r.dataset.id)")]


def q(page):
    return {k: v[0] for k, v in parse_qs(urlparse(page.url).query).items()}


with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    page = b.new_context(viewport={"width": 1500, "height": 1000}).new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")

    page.goto(BASE)
    ok("all 4 registrations listed", sorted(order(page)) == sorted(ids), order(page))
    heads = page.locator("table.swpa-table thead th.swpa-sort").evaluate_all("hs => hs.map(h => h.dataset.col)")
    ok("every column sortable incl. Angemeldet", heads == ["inv", "name", "club", "type", "roles", "pos", "amount", "pay", "paid", "status", "checkin", "date"], heads)
    ok("registration date shown dd.mm.YYYY HH:MM", page.locator(f"tr[data-id='{ids['aepfel']}'] td.swpa-date").inner_text().strip() == "03.12.2025 09:30")

    # sorting
    th = lambda c: page.locator(f"table.swpa-table th.swpa-sort[data-col={c}]")
    th("name").click()
    ok("name ascending (German collation)", order(page) == ["aepfel", "berg", "mueller", "zander"], order(page))
    ok("ascending indicator", "▲" in th("name").inner_text())
    ok("sort stored in URL", q(page).get("orderby") == "name" and q(page).get("order") == "asc", page.url)
    th("name").click()
    ok("name descending on second click", order(page) == ["zander", "mueller", "berg", "aepfel"], order(page))
    ok("descending indicator", "▼" in th("name").inner_text() and "▲" not in th("amount").inner_text())
    th("amount").click()
    ok("amount sorted numerically", order(page) == ["berg", "mueller", "aepfel", "zander"], order(page))
    th("date").click()
    ok("date ascending", order(page) == ["berg", "zander", "aepfel", "mueller"], order(page))
    th("date").click()
    ok("date descending", order(page) == ["mueller", "aepfel", "zander", "berg"], order(page))
    th("club").click()
    ok("club ascending, empty last", order(page)[-1] == "mueller" and order(page)[2] == "aepfel", order(page))
    th("amount").click(); th("amount").click()
    page.reload(); page.wait_for_load_state("networkidle")
    ok("sort kept after reload", order(page) == ["zander", "aepfel", "mueller", "berg"] and "▼" in th("amount").inner_text(), order(page))

    # filters (sort kept)
    page.select_option("select[name=pay]", "cash"); page.click(".swpa-filters button"); page.wait_for_load_state("networkidle")
    ok("filter Zahlung bar", order(page) == ["aepfel", "mueller"], order(page))
    ok("filter keeps sort in URL", q(page).get("orderby") == "amount" and q(page).get("order") == "desc", page.url)
    page.goto(BASE + "&pay=transfer")
    ok("filter Zahlung Überweisung", sorted(order(page)) == ["berg", "zander"], order(page))
    page.goto(BASE + "&checkin=yes")
    ok("filter Check-in ja", sorted(order(page)) == ["aepfel", "berg"], order(page))
    page.goto(BASE + "&checkin=no")
    ok("filter Check-in nein", sorted(order(page)) == ["mueller", "zander"], order(page))
    clubs = page.locator("select[name=club] option").evaluate_all("os => os.map(o => o.value)")
    ok("Verein dropdown lists clubs of the event", clubs == ["", "Club Nord", "Club Süd"], clubs)
    page.goto(BASE)
    page.select_option("select[name=club]", "Club Nord"); page.click(".swpa-filters button"); page.wait_for_load_state("networkidle")
    ok("filter Verein", sorted(order(page)) == ["berg", "zander"], order(page))
    page.goto(BASE + "&pay=cash&club=Club+S%C3%BCd&checkin=yes&orderby=name&order=desc")
    ok("filters combined", order(page) == ["aepfel"], order(page))
    page.click("a.swpa-reset"); page.wait_for_load_state("networkidle")
    qq = q(page)
    ok("Filter zurücksetzen clears filters, keeps sort", "pay" not in qq and "club" not in qq and "checkin" not in qq
       and qq.get("orderby") == "name" and len(order(page)) == 4 and order(page)[0] == "zander", page.url)

    # per-row mail link
    a = page.locator(f"tr[data-id='{ids['berg']}'] a.swpa-maillink")
    hq = {k: v[0] for k, v in parse_qs(urlparse(a.get_attribute("href")).query).items()}
    ok("row E-Mail link targets mail page for this registration", hq == {"page": "swpa-mail", "event": str(EID), "ids": str(ids["berg"])}, hq)
    a.click(); page.wait_for_load_state("networkidle")
    # (WordPress strips "ids" from the visible URL via its removable query args; the page still got it)
    ok("mail page preselects 1 ticket", page.locator("select[name=mode] option:checked").inner_text().strip() == "1 ausgewählte Tickets")
    page.fill("input[name=subject]", "Test"); page.fill("textarea[name=body]", "Hallo {vorname}")
    page.click("button[name=preview]"); page.wait_for_load_state("networkidle")
    rc = page.locator("ul.swpa-rcpt li").all_inner_texts()
    ok("mail recipients = only this registration", len(rc) == 1 and f"list-{ids['berg']}@example.org" in rc[0], rc)

    # selected count
    page.goto(BASE + "&orderby=amount&order=desc")
    ok("selected count starts at 0", page.locator(".swpa-selcount").inner_text().strip() == "0 markiert")
    page.check(f"input[name='ids[]'][value='{ids['berg']}']"); page.check(f"input[name='ids[]'][value='{ids['zander']}']")
    ok("selected count 2", page.locator(".swpa-selcount").inner_text().strip() == "2 markiert", page.locator(".swpa-selcount").inner_text())
    page.check(".swpa-all")
    ok("select all counts 4", page.locator(".swpa-selcount").inner_text().strip() == "4 markiert")
    page.uncheck(".swpa-all")

    # bulk paid keeps filter and sort (sort changed by click after load -> referer must follow)
    page.goto(BASE + "&pay=cash")
    th("amount").click(); th("amount").click()
    page.check(".swpa-all")
    page.select_option("select[name=bulk]", "paid")
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")
    qq = q(page)
    ok("bulk paid: back with filter + sort", qq.get("pay") == "cash" and qq.get("orderby") == "amount" and qq.get("order") == "desc", page.url)
    ok("bulk paid: notice", "2 Tickets geändert" in page.content())
    ok("bulk paid: list still filtered and sorted", order(page) == ["aepfel", "mueller"], order(page))
    paid = php_json(f"echo json_encode(array_map(fn($i) => swpa_reg_get($i)['paid'], [{ids['aepfel']}, {ids['mueller']}, {ids['zander']}]));")
    ok("bulk paid stored (only selected)", paid == [True, True, False], paid)
    page.check(f"input[name='ids[]'][value='{ids['mueller']}']")
    page.select_option("select[name=bulk]", "unpaid")
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")
    ok("second bulk action: no stacked notices", page.content().count("Tickets geändert") == 1 and q(page).get("orderby") == "amount", page.url)

    # bulk mail uses checked rows
    page.check(f"input[name='ids[]'][value='{ids['aepfel']}']")
    page.select_option("select[name=bulk]", "mail")
    locs = []
    grab = lambda r: locs.append(r.headers.get("location", "")) if "admin-post.php" in r.url else None
    page.on("response", grab)
    page.click("button.swpa-bulk-go"); page.wait_for_load_state("networkidle")
    page.remove_listener("response", grab)
    lq = {k: v[0] for k, v in parse_qs(urlparse(locs[0] if locs else "").query).items()}
    ok("bulk E-Mail uses checked rows", lq.get("page") == "swpa-mail" and lq.get("ids") == str(ids["aepfel"]), lq)
    ok("bulk E-Mail page preselects them", page.locator("select[name=mode] option:checked").inner_text().strip() == "1 ausgewählte Tickets")

    # paid toggle updates its sort value
    page.goto(BASE + "&orderby=paid&order=asc")
    t = page.locator(f"tr[data-id='{ids['zander']}'] .swpa-toggle[data-flag=paid]")
    t.click()
    try:
        page.wait_for_function(f"document.querySelector(\"tr[data-id='{ids['zander']}'] .swpa-toggle[data-flag=paid]\").closest('td').dataset.sort === '1'", timeout=10000)
        upd = True
    except Exception:
        upd = False
    ok("toggle updates sort value", upd and t.inner_text().strip() == "✔ ja")
    ok("no JS errors", not js_errors, js_errors)
    b.close()

php(CLEAN)
passed = sum(1 for _, c in results if c)
print(f"\n{passed}/{len(results)} passed")
sys.exit(0 if passed == len(results) else 1)
