# swp-anmeldung

WordPress plugin for event registration and ticket management of Schildwache Potsdam e.V.

## Shortcode

`[swp_anmeldung event="<slug>" lang="de|en"]` – public form; REST endpoint `POST /wp-json/swpa/v1/register`.

## Local test

```
python tools/testenv.py setup      # once: %LOCALAPPDATA%\Temp\swpa-wptest, http://127.0.0.1:8098 (admin / admin-test-pw)
python tools/testenv.py start|stop
cd tests && python setup_data.py   # activate plugin, test events "test" + "closed", pages /anmeldung/, /registration/, /anmeldung-zu/
<venv with playwright>/python form_test.py   # end-to-end form test (Edge), screenshots in tests/shots/
```

## Build

`python tools/build_zip.py` → `dist/swp-anmeldung-<version>.zip` (upload in WP: Plugins → Installieren → Plugin hochladen).

## Release (updates in WordPress)

The plugin header has `Update URI: https://github.com/DrCamarell/swp-anmeldung`; WordPress asks the latest GitHub release
(`includes/updater.php`, public API, cached 6 h) instead of wordpress.org.

1. Raise the version in `plugin/swp-anmeldung/swp-anmeldung.php` (header `Version:` and `SWPA_VERSION`), commit, push.
2. `python tools/build_zip.py` → `dist/swp-anmeldung-<version>.zip`.
3. `gh release create v<version> dist/swp-anmeldung-<version>.zip --target main --title <version> --notes "..."`
   (GitHub CLI, logged in as the repo owner), or on GitHub: Releases → Draft a new release → tag `v<version>` → attach the ZIP (name must stay `swp-anmeldung-<version>.zip`)
   → short notes (shown under "Details ansehen") → Publish.
4. In WordPress: Dashboard → Aktualisierungen → „Erneut prüfen“ (or wait up to 12 h) → update the plugin.
