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
