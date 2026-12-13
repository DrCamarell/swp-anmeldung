"""Placeholder legend in the mail template editor (admin login in the local test WP :8098)."""
import sys
from playwright.sync_api import sync_playwright
from wphelper import URL

results = []
def ok(n, c, i=""):
    results.append((n, bool(c))); print(("PASS " if c else "FAIL ") + n + (f" [{i}]" if i and not c else ""))

with sync_playwright() as pw:
    b = pw.chromium.launch(); pg = b.new_page(); errs = []
    pg.on("pageerror", lambda e: errs.append(str(e)))
    pg.goto(URL + "/wp-login.php"); pg.fill("#user_login", "admin"); pg.fill("#user_pass", "admin-test-pw"); pg.click("#wp-submit")
    pg.goto(URL + "/wp-admin/admin.php?page=swpa-mailtpl&edit=new")
    ok("legend shown", pg.locator(".swpa-legend .swpa-ph").count() >= 10)
    pg.click("textarea[name=body]")
    pg.fill("textarea[name=body]", "Hallo ")
    pg.click(".swpa-ph[data-ph='{vorname}']")
    ok("click inserts placeholder in text", pg.input_value("textarea[name=body]") == "Hallo {vorname}", pg.input_value("textarea[name=body]"))
    pg.click("input[name=subject]"); pg.click(".swpa-ph[data-ph='{event}']")
    ok("click inserts in subject (last focused)", pg.input_value("input[name=subject]") == "{event}")
    pg.click("textarea[name=body]"); pg.click(".swpa-ph >> nth=-1")
    ok("#### separator inserted", "####" in pg.input_value("textarea[name=body]"))
    ok("no JS errors", not errs, errs)
    b.close()
sys.exit(0 if all(c for _, c in results) else 1)
