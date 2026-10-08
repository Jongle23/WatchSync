#!/usr/bin/env python3
"""
Generate dist/watchsync-snippet.php (WordPress Code Snippets build)
from watchsync.php (the standalone source of truth).

    python3 build.py           # build
    python3 build.py --check   # verify dist/ matches source, change nothing

NEVER edit dist/watchsync-snippet.php by hand — it is overwritten.
Edit watchsync.php, then run this.

The two builds differ in exactly three places:
  1. Bootstrap     — the standalone runs top-level; the snippet wraps
                     everything in an `init` hook gated on ?watchsync=1,
                     puts the SQLite file in wp-content/uploads, and uses
                     WordPress's is_ssl() instead of reading $_SERVER.
  2. API fetch URL — the snippet must keep the ?watchsync=1 parameter on
                     every XHR or the hook won't fire for API calls.
  3. Header doc    — install instructions differ per build.
Plus a trailing `exit; });` to close the hook and stop WordPress from
rendering its own page after the app.

If an anchor below stops matching, the source changed in that region:
fix the anchor here rather than hand-editing dist/.
"""

import sys
import pathlib
import subprocess

ROOT = pathlib.Path(__file__).parent
SRC = ROOT / "watchsync.php"
OUT = ROOT / "dist" / "watchsync-snippet.php"

OLD_HEAD = """define('TMDB_API_KEY', '');           // optional
define('DB_FILE', __DIR__ . '/watchsync.sqlite');

/* ============================ BOOTSTRAP ============================ */

ini_set('session.gc_maxlifetime', '2592000');
session_set_cookie_params([
    'lifetime' => 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']),
]);
session_start();"""

NEW_HEAD = """add_action('init', function () {
    if (!isset($_GET['watchsync'])) return;   // app lives at yoursite.com/?watchsync=1

    if (!defined('TMDB_API_KEY')) define('TMDB_API_KEY', '');   // optional
    if (!defined('DB_FILE')) {
        $up = wp_upload_dir();
        define('DB_FILE', trailingslashit($up['basedir']) . 'watchsync.sqlite');
    }

    /* ========================== BOOTSTRAP ========================== */

    if (session_status() === PHP_SESSION_NONE) {
        @ini_set('session.gc_maxlifetime', '2592000');
        session_set_cookie_params([
            'lifetime' => 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => is_ssl(),
        ]);
        session_start();
    }"""

OLD_FETCH = 'const res = await fetch("?api=" + encodeURIComponent(action), {'
NEW_FETCH = 'const res = await fetch("?watchsync=1&api=" + encodeURIComponent(action), {'

OLD_DOC = """ * Drop this file anywhere on your PHP host (e.g. nighthawk.club/sync/)
 * and open it in a browser. It creates its own SQLite database
 * (watchsync.sqlite) in the same folder on first run."""

NEW_DOC = """ * CODE SNIPPETS VERSION - paste into a new PHP snippet (skip the
 * opening <?php line), set to "Run snippet everywhere", activate.
 * App URL: https://nighthawk.club/?watchsync=1
 * Database: wp-content/uploads/watchsync.sqlite"""

TAIL = "<?php\nexit;   // stop WordPress from rendering anything after the app\n});\n"


def transform(src: str) -> str:
    for name, anchor, count in (
        ("bootstrap head", OLD_HEAD, 1),
        ("api fetch url", OLD_FETCH, 1),
        ("header doc", OLD_DOC, 1),
    ):
        found = src.count(anchor)
        if found != count:
            sys.exit(
                f"build.py: anchor '{name}' matched {found}x, expected {count}.\n"
                f"The source changed in that region — update the anchor in build.py.\n"
                f"Do NOT hand-edit dist/watchsync-snippet.php."
            )
    out = src.replace(OLD_HEAD, NEW_HEAD)
    out = out.replace(OLD_FETCH, NEW_FETCH)
    out = out.replace(OLD_DOC, NEW_DOC)
    return out + TAIL


def extract_js(src: str) -> str:
    """Pull the inline <script> body out for node --check."""
    return src.split("<script>")[1].split("</script>")[0]


def lint(path: pathlib.Path, label: str) -> bool:
    """php -l the file and node --check its inline JS. Both are optional tools."""
    ok = True
    try:
        r = subprocess.run(["php", "-l", str(path)], capture_output=True, text=True)
        if r.returncode != 0:
            print(f"  {label}: PHP SYNTAX ERROR\n{r.stdout}{r.stderr}")
            ok = False
        else:
            print(f"  {label}: php ok")
    except FileNotFoundError:
        print(f"  {label}: php not installed, skipped")

    js = extract_js(path.read_text())
    tmp = pathlib.Path("/tmp/_watchsync_check.js")
    tmp.write_text(js)
    try:
        r = subprocess.run(["node", "--check", str(tmp)], capture_output=True, text=True)
        if r.returncode != 0:
            print(f"  {label}: JS SYNTAX ERROR\n{r.stderr}")
            ok = False
        else:
            print(f"  {label}: js ok")
    except FileNotFoundError:
        print(f"  {label}: node not installed, skipped")
    finally:
        tmp.unlink(missing_ok=True)
    return ok


def main() -> None:
    check_only = "--check" in sys.argv
    src = SRC.read_text()
    built = transform(src)

    if check_only:
        current = OUT.read_text() if OUT.exists() else None
        if current != built:
            sys.exit("build.py --check: dist/ is STALE. Run `python3 build.py`.")
        print("dist/ is up to date with watchsync.php")
    else:
        OUT.parent.mkdir(exist_ok=True)
        OUT.write_text(built)
        print(f"wrote {OUT.relative_to(ROOT)}  ({len(built.splitlines())} lines)")

    print("linting:")
    good = lint(SRC, "watchsync.php") & lint(OUT, "dist/watchsync-snippet.php")
    if not good:
        sys.exit("SYNTAX ERRORS — do not deploy.")
    print("all checks passed")


if __name__ == "__main__":
    main()
