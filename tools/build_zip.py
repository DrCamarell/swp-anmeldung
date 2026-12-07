"""Build dist/swp-anmeldung-<version>.zip for upload in WP-Backend (Plugins -> Installieren -> Plugin hochladen)."""
import re, zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "plugin" / "swp-anmeldung"
SKIP_DIRS = {"__pycache__", ".git", "tests", "node_modules"}
SKIP_SUFFIX = {".py", ".pyc", ".log", ".bak", ".md"}

def main():
    head = (SRC / "swp-anmeldung.php").read_text(encoding="utf-8")
    version = re.search(r"^\s*\*\s*Version:\s*([\w.\-]+)", head, re.M).group(1)
    const = re.search(r"SWPA_VERSION\s*=\s*'([^']+)'", head)
    if const and const.group(1) != version:
        raise SystemExit(f"version mismatch: header {version} vs SWPA_VERSION {const.group(1)}")
    out = ROOT / "dist" / f"swp-anmeldung-{version}.zip"
    out.parent.mkdir(exist_ok=True)
    n = 0
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for f in sorted(SRC.rglob("*")):
            rel = f.relative_to(SRC)
            if f.is_dir() or set(rel.parts) & SKIP_DIRS or f.suffix.lower() in SKIP_SUFFIX or f.name.startswith("."):
                continue
            z.write(f, Path("swp-anmeldung") / rel)
            n += 1
    print(f"{out} ({n} files, {out.stat().st_size // 1024} KB)")

if __name__ == "__main__":
    main()
