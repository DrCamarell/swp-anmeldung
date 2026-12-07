"""Run PHP code inside the local test WordPress (wp-load) with the portable PHP. Test env only."""
import os, subprocess, tempfile, json
from pathlib import Path

LOCAL = Path(os.environ["LOCALAPPDATA"]) / "Temp"
ENV = LOCAL / "swpa-wptest"
WP = ENV / "wordpress"
PHP = LOCAL / "clubb-wptest" / "php" / "php.exe"
URL = "http://127.0.0.1:8098"

def php(code: str) -> str:
    """Run code after loading WordPress; returns stdout. Use echo json_encode(...) for data."""
    src = "<?php\n$_SERVER['HTTP_HOST'] = '127.0.0.1:8098'; $_SERVER['REQUEST_URI'] = '/';\n" \
          f"require '{WP.as_posix()}/wp-load.php';\n" + code
    with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False, encoding="utf-8", dir=ENV) as f:
        f.write(src)
    try:
        r = subprocess.run([str(PHP), f.name], capture_output=True, text=True, encoding="utf-8", cwd=str(WP), timeout=120)
    finally:
        os.unlink(f.name)
    if r.returncode != 0:
        raise RuntimeError(f"php failed ({r.returncode}): {r.stdout[-2000:]} {r.stderr[-2000:]}")
    return r.stdout

def php_json(code: str):
    out = php(code)
    i = min([p for p in (out.find("{"), out.find("[")) if p >= 0])
    return json.loads(out[i:])
