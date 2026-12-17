"""Piranha export: participants and judges as .xlsx. Checks the page, saved names/codes/licences and the files,
and reads the files with Piranha's own import code if the Piranha project (with .venv) is next to this one.
Local test WP on :8098, Edge via Playwright. Creates its own event "piranha-test" and removes it afterwards."""
import io, json, subprocess, sys, zipfile, re
from pathlib import Path
from xml.etree import ElementTree as ET
from playwright.sync_api import sync_playwright
from wphelper import php, php_json, URL

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


CLEAN = r"""
$e = swpa_event_by_slug('piranha-test'); if ($e) { foreach (swpa_reg_ids($e['id']) as $r) wp_delete_post($r, true); delete_option('swpa_piranha_' . $e['id']); wp_delete_post($e['id'], true); }
"""
ids = php_json(CLEAN + r"""
$cfg = swpa_event_template(); $cfg['slug'] = 'piranha-test'; $cfg['title_de'] = 'Piranha-Test'; $cfg['abbr'] = 'PIR';
$eid = swpa_event_store(0, $cfg); $cfg = swpa_event_cfg($eid);
$t = array_values(array_filter($cfg['items'], fn($i) => $i['group'] === 'tournament'));
$ws = array_values(array_filter($cfg['items'], fn($i) => $i['group'] === 'workshop'))[0]['key'];
[$dinner, $judge] = $cfg['questions'];
$mk = function ($first, $last, $club, $nat, $hr, $items, $judgeOpt, $status = 'registered', $paid = true) use ($eid, $dinner, $judge) {
    $id = wp_insert_post(['post_type' => 'swpa_reg', 'post_status' => 'publish', 'post_title' => "$last, $first"]);
    update_post_meta($id, '_swpa_event', $eid);
    update_post_meta($id, '_swpa_data', ['first' => $first, 'last' => $last, 'email' => 'pir-' . $id . '@example.org', 'club' => $club, 'nationality' => $nat,
        'hr_id' => $hr, 'payment' => 'cash', 'items' => $items,
        'answers' => [$dinner['key'] => $dinner['options'][0]['key'], $judge['key'] => $judge['options'][$judgeOpt]['key']], 'consents' => []]);
    update_post_meta($id, '_swpa_lang', 'de'); update_post_meta($id, '_swpa_total', 0); update_post_meta($id, '_swpa_status', $status);
    update_post_meta($id, '_swpa_type', 'participant'); update_post_meta($id, '_swpa_paid', $paid ? 1 : 0);
    return $id;
};
echo json_encode(['eid' => $eid, 'items' => array_column($t, 'key'), 'labels' => array_column($t, 'de'),
    'anna' => $mk('Anna', 'Alpha', 'Fechtclub Test', 'Deutsch', '12345', [$t[0]['key'], $t[5]['key']], 0),
    'bert' => $mk('Bert', 'Beta', 'Klingen Test', 'Polen', 'https://hemaratings.com/fighters/details/678/', [$t[3]['key']], 2, 'registered', false),
    'carl' => $mk('Carl', 'Gamma', '', 'Atlantis', 'keine', [$t[2]['key']], 1),
    'dora' => $mk('Dora', 'Delta', 'Fechtclub Test', 'AT', '', [$ws], 0),
    'emil' => $mk('Emil', 'Storno', 'X', 'Deutsch', '', [$t[0]['key']], 2, 'cancelled')]);
""")
EID = ids.pop("eid"); ITEMS = ids.pop("items"); LABELS = ids.pop("labels")
php(f"swpa_reg_set_roles({ids['anna']}, ['kari']);")

split = php_json(r"""echo json_encode(array_map('swpa_piranha_split_label', ['Rapier Damen+', 'Seitschwert Anfänger (Nylonschwerter werden gestellt)',
    'Spada a la Bolognese – Begleitwaffen (Nylonwaffen werden gestellt)', 'Langschwert']));""")
ok("label split: weapon + competition", split == [["Rapier", "Damen+"], ["Seitschwert", "Anfänger"], ["Spada a la Bolognese", "Begleitwaffen"], ["Langschwert", ""]], split)
hr = php_json(r"""echo json_encode(array_map('swpa_piranha_hr_id', ['123', ' #45 ', 'ID: 7', 'https://hemaratings.com/fighters/details/678/', 'keine', '12a', '1234567890123']));""")
ok("HEMA ID: digits, link, else empty", hr == ["123", "45", "7", "678", "", "", ""], hr)


def sheet_rows(data: bytes):
    """Rows of the first sheet as lists of strings (inline strings), without openpyxl."""
    ns = {"m": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        root = ET.fromstring(z.read("xl/worksheets/sheet1.xml"))
        name = ET.fromstring(z.read("xl/workbook.xml")).find("m:sheets/m:sheet", ns).get("name")
    out = []
    for row in root.iter(f"{{{ns['m']}}}row"):
        cells = {}
        for c in row.findall("m:c", ns):
            col = re.match(r"[A-Z]+", c.get("r")).group(0)
            cells[ord(col) - 65] = "".join(t.text or "" for t in c.iter(f"{{{ns['m']}}}t"))
        out.append([cells.get(i, "") for i in range(6)])
    return name, out


PIRANHA = Path(__file__).resolve().parents[2] / "piranha"
PIRANHA_PY = PIRANHA / ".venv" / "Scripts" / "python.exe"


def piranha_parse(path: Path, kind: str):
    """Read the file with Piranha's xlsx reader and import parser; returns (rows, errors, file_error) or None."""
    if not PIRANHA_PY.exists():
        return None
    mod = "import_fighters" if kind == "fighters" else "import_judges"
    code = (f"import sys, json; sys.path.insert(0, {str(PIRANHA)!r})\n"
            "from piranha.infrastructure.xlsx import read_xlsx\n"
            f"from piranha.domain import {mod} as m\n"
            f"res = m.parse_table(read_xlsx(open({str(path)!r}, 'rb').read(), 1001))\n"
            "items = res.fighters if hasattr(res, 'fighters') else res.judges\n"
            "print(json.dumps({'items': [i.__dict__ if not hasattr(i, '__dataclass_fields__') else {k: getattr(i, k) for k in i.__dataclass_fields__ if k != 'merge_sources'} for i in items],"
            " 'errors': [e.message for e in res.errors], 'file_error': res.file_error}, default=str))\n")
    r = subprocess.run([str(PIRANHA_PY), "-c", code], capture_output=True, text=True, encoding="utf-8", cwd=str(PIRANHA))
    if r.returncode != 0:
        return {"crash": r.stderr[-1500:]}
    return json.loads(r.stdout)


with sync_playwright() as p:
    b = p.chromium.launch(channel="msedge", headless=True)
    page = b.new_context(viewport={"width": 1600, "height": 1100}, accept_downloads=True).new_page()
    js_errors = []
    page.on("pageerror", lambda e: js_errors.append(str(e)))
    page.goto(URL + "/wp-login.php")
    page.fill("#user_login", "admin"); page.fill("#user_pass", "admin-test-pw"); page.click("#wp-submit")
    page.wait_for_load_state("networkidle")
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-piranha&event={EID}")
    ok("menu entry", page.locator("#adminmenu a[href*='swpa-piranha']").count() == 1)
    ok("one row per tournament", page.locator(".swpa-piranha-items tbody tr").count() == len(ITEMS))
    ok("proposal prefilled", page.input_value(f"input[name='items[{ITEMS[0]}][weapon]']") == "Rapier"
       and page.input_value(f"input[name='items[{ITEMS[0]}][comp]']") == "Offen")
    nat = lambda k: page.locator(f".swpa-piranha-nations input[name='nations[{k}]']")
    ok("nations listed (cancelled not)", page.locator(".swpa-piranha-nations tbody tr").count() == 3,
       page.locator(".swpa-piranha-nations tbody").inner_text())
    ok("nation guess Deutsch -> DE, Polen -> PL", nat("deutsch").input_value() == "DE" and nat("polen").input_value() == "PL")
    ok("unknown nation marked", "swpa-missing" in (nat("atlantis").get_attribute("class") or ""))

    # rename one, leave out one, map Atlantis to nothing / code
    page.fill(f"input[name='items[{ITEMS[0]}][weapon]']", "Rapier & Dolch")
    page.fill(f"input[name='items[{ITEMS[0]}][comp]']", "Open")
    page.uncheck(f"input[name='items[{ITEMS[2]}][on]']")
    nat("atlantis").fill("xx")
    with page.expect_download() as dl:
        page.click(".swpa-piranha-fighters button[value=download]")
    f1 = Path(dl.value.path()); data = f1.read_bytes()
    ok("fighters: file name .xlsx", dl.value.suggested_filename.startswith("piranha-teilnehmende-piranha-test-") and dl.value.suggested_filename.endswith(".xlsx"))
    name, rows = sheet_rows(data)
    ok("fighters: sheet name", name == "Teilnehmende", name)
    ok("fighters: header", rows[0] == ["Anzeigename", "Verein", "Nation", "HEMA-Ratings-ID", "Kategorie", "Wettbewerb"], rows[0])
    w5, c5 = php_json(f"echo json_encode(swpa_piranha_split_label({json.dumps(LABELS[5], ensure_ascii=False)}));")
    w3, c3 = php_json(f"echo json_encode(swpa_piranha_split_label({json.dumps(LABELS[3], ensure_ascii=False)}));")
    expect = [["Anna Alpha", "Fechtclub Test", "DE", "12345", "Rapier & Dolch", "Open"],
              ["Anna Alpha", "Fechtclub Test", "DE", "12345", w5, c5],
              ["Bert Beta", "Klingen Test", "PL", "678", w3, c3]]
    ok("fighters: rows (no workshop-only, no cancelled, item left out, one row per tournament)", rows[1:] == expect, rows[1:])
    s = php_json(f"echo json_encode(get_option('swpa_piranha_{EID}'));")
    ok("settings stored", s["items"][ITEMS[0]]["weapon"] == "Rapier & Dolch" and s["items"][ITEMS[2]]["on"] is False and s["nations"]["atlantis"] == "XX", s)
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-piranha&event={EID}")
    ok("stored names shown again", page.input_value(f"input[name='items[{ITEMS[0]}][comp]']") == "Open" and nat("atlantis").input_value() == "XX")

    pr = piranha_parse(f1, "fighters")
    if pr is None:
        print("SKIP Piranha check (piranha/.venv not found)")
    else:
        ok("Piranha reads the participant file", "crash" not in pr and not pr["file_error"] and not pr["errors"], pr)
        names = sorted(i["display_name"] for i in pr.get("items", []))
        ok("Piranha merges Anna's two rows", names == ["Anna Alpha", "Bert Beta"], names)

    # only paid: Bert (unpaid) disappears
    page.check(".swpa-piranha-fighters input[name=paid_only]")
    with page.expect_download() as dl:
        page.click(".swpa-piranha-fighters button[value=download]")
    _, rows = sheet_rows(Path(dl.value.path()).read_bytes())
    ok("only paid", [r[0] for r in rows[1:]] == ["Anna Alpha", "Anna Alpha"], rows)

    # judges
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-piranha&event={EID}")
    jl = lambda: sorted(page.locator(".swpa-piranha-judgelist tbody tr").evaluate_all("rs => rs.map(r => r.dataset.id)"))
    ok("judges: confirmed only", jl() == [str(ids["anna"])], jl())
    page.select_option(".swpa-piranha-judges select[name=judges]", "all"); page.wait_for_load_state("networkidle")
    ok("judges: confirmed + possible (also without tournament)", jl() == sorted([str(ids["anna"]), str(ids["carl"]), str(ids["dora"])]), jl())
    page.uncheck(f"input[name='lic[{ids['dora']}][on]']")
    page.select_option(f"select[name='lic[{ids['anna']}][level]']", "Silber")
    page.fill(f"input[name='lic[{ids['carl']}][other]']", "ÖFHF Stufe B")
    page.check(".swpa-piranha-judges input[name=email]")
    with page.expect_download() as dl:
        page.click(".swpa-piranha-judges button.button-primary")
    f2 = Path(dl.value.path())
    name, rows = sheet_rows(f2.read_bytes())
    ok("judges: file + sheet", dl.value.suggested_filename.startswith("piranha-kampfrichter-") and name == "Kampfrichter", (dl.value.suggested_filename, name))
    ok("judges: rows", rows == [["Name", "DDHF (ja/nein)", "Stufe", "andere Lizenz", "Verein", "E-Mail"],
                                ["Anna Alpha", "ja", "Silber", "", "Fechtclub Test", f"pir-{ids['anna']}@example.org"],
                                ["Carl Gamma", "nein", "", "ÖFHF Stufe B", "", f"pir-{ids['carl']}@example.org"]], rows)
    pr = piranha_parse(f2, "judges")
    if pr is not None:
        ok("Piranha reads the judge file", "crash" not in pr and not pr["file_error"] and not pr["errors"] and len(pr["items"]) == 2, pr)
        ok("Piranha: level Silber", pr["items"][0]["ddhf_level"] == "SILVER", pr["items"][:1])

    # licence stored, leave one out, without e-mail
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-piranha&event={EID}")
    ok("licence stored", page.input_value(f"select[name='lic[{ids['anna']}][level]']") == "Silber")
    page.uncheck(f"input[name='lic[{ids['carl']}][on]']")
    page.uncheck(".swpa-piranha-judges input[name=email]")
    with page.expect_download() as dl:
        page.click(".swpa-piranha-judges button.button-primary")
    _, rows = sheet_rows(Path(dl.value.path()).read_bytes())
    ok("judge left out, no e-mail", rows[1:] == [["Anna Alpha", "ja", "Silber", "", "Fechtclub Test", ""]], rows)
    page.goto(f"{URL}/wp-admin/admin.php?page=swpa-piranha&event={EID}")
    page.click(".swpa-piranha-judges button:not(.button-primary)"); page.wait_for_load_state("networkidle")
    ok("save only: notice", "Gespeichert." in page.inner_text(".notice-success"))
    ok("no JS errors", not js_errors, js_errors)
    b.close()

php(CLEAN)
failed = [n for n, c in results if not c]
print(f"\n{len(results) - len(failed)}/{len(results)} passed")
sys.exit(1 if failed else 0)
