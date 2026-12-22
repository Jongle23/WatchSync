# Nighthawk Watch Sync — working notes

Group watch-progress tracker for nighthawk.club. Tracks where each member is in
a TV show / anime / movie so a group can stay spoiler-safe and in sync, with
optional Plex integration that reads each member's own watch history.

Live at `https://nighthawk.club/?watchsync=1`, installed as a WordPress **Code
Snippets** snippet (moving to the WordPress plugin build, `dist/watchsync.zip`). Owner: Jongle (also the primary tester — this project has
no staging environment).

---

## 1. The golden rule

**`watchsync.php` is the only file you edit. Everything in `dist/` is
generated — never touch it by hand.**

```bash
python3 build.py          # regenerate dist/ + lint all builds
python3 build.py --check  # fail if dist/ is stale (use in CI / before commit)
```

Three builds exist because the app ships three ways:

| | `watchsync.php` | `dist/watchsync-snippet.php` | `dist/watchsync/` (+ `.zip`) |
|---|---|---|---|
| Install | drop on any PHP host as `index.php` | paste into Code Snippets | upload as a WordPress plugin |
| URL | `nighthawk.club/sync/` | `nighthawk.club/?watchsync=1` | `nighthawk.club/?watchsync=1` |
| Database | `watchsync.sqlite` beside the file | `wp-content/uploads/watchsync.sqlite` (web-reachable!) | random private folder in uploads, `.htaccess` deny |
| Status | kept working, not deployed | **what's running now** | replacement for the snippet |

The plugin is the snippet transform plus a header and WordPress glue
(`PLUGIN_GLUE` in `build.py`): Settings → WatchSync for the TMDB key (option
`watchsync_tmdb_key`), and `watchsync_db_file()`, which moves an existing
snippet database into the private folder on first run. Bump `PLUGIN_VERSION`
in `build.py` for each plugin release. `dist/watchsync.zip` is gitignored;
`.github/workflows/release.yml` builds it and publishes release `vX.Y.Z` on any
push to `main` that carries a new `PLUGIN_VERSION`. The plugin's `SELF-UPDATER`
(`PLUGIN_UPDATER` in `build.py`) reads those releases with a read-only GitHub
token saved in Settings → WatchSync (the repo is private) and auto-installs
them. The token only ever goes to api.github.com; the zip is fetched from
GitHub's signed link without it and checked against the release SHA-256.

`build.py` applies exactly three substitutions (bootstrap wrapper, the XHR URL
that must retain `?watchsync=1`, header docs) plus a trailing `exit; });`. If an
anchor stops matching, the build aborts with a message — fix the anchor in
`build.py`, never the output.

The snippet route is slower (every click boots WordPress) and dies if the Code
Snippets plugin is deactivated. The standalone is faster and independent. Both
are maintained; the user chose the snippet for convenience.

---

## 2. Verify before you ship

There is no test suite and no staging site. The user deploys by pasting into
production. So: **always lint before handing anything over.**

`build.py` does both checks automatically (`php -l`, and `node --check` on the
extracted inline `<script>`). If `php` or `node` is missing it skips that check
and says so — don't treat a skip as a pass.

A naive paren/brace counter will report a false imbalance on this file: regex
literals in the JS contain unbalanced `\)`. Use `node --check`, not counting.

---

## 3. How to edit this file safely

It is one ~3,400-line PHP file with inline HTML/CSS/JS. Large rewrites go wrong;
small anchored replacements work. The pattern used throughout:

```python
# edit.py — scratch script, not committed
src = open('watchsync.php').read()
def rep(old, new):
    global src
    assert src.count(old) == 1, "NOT UNIQUE OR MISSING:\n" + old[:150]
    src = src.replace(old, new)

rep("""<exact existing text>""", """<replacement>""")
open('watchsync.php','w').write(src)
```

The `assert` is the point: it fails loudly when an anchor is ambiguous or has
drifted, instead of silently corrupting the file or editing the wrong instance.
Write **all** edits into one script and save only at the end — if any anchor
fails, nothing is written and you can retry cleanly.

Hard-won lessons:
- **Grep the real text first.** Several bugs came from assuming an anchor's
  wording. `sed -n 'START,ENDp'` the region before writing the anchor.
- **Don't re-apply a batch that already partially ran.** The script saves only
  at the end, so a mid-script failure means *nothing* was written — rerun the
  whole thing after fixing.
- **Beware CSS specificity when adding elements inside `.show` cards.** A badge
  `<img>` inherited `.show img { width:62px; height:88px }` and rendered
  enormous. New images inside cards need a higher-specificity selector.
- **Escaping backslashes through Python → PHP → SQL is a trap.** A `LIKE ...
  ESCAPE '\\'` ended up quadruple-escaped. That query now uses `ESCAPE '!'`
  precisely to avoid backslash layers. Prefer non-backslash escape characters.

---

## 4. Layout of `watchsync.php`

Navigate by section banner (`grep -n "^/\* ={6,}" watchsync.php`), not line
number — they drift.

| Banner | Holds |
|---|---|
| `BOOTSTRAP` | config constants, session setup, `watchsync_db()` + full schema/migrations, JSON helpers (`watchsync_jout`/`watchsync_jerr`), `watchsync_uid()`, `watchsync_member_of()` |
| `SHOW SEARCH (PROXIED)` | TVmaze / AniList / TMDB / iTunes search + `watchsync_fetch_show_meta`, `watchsync_upsert_show` |
| `PERSISTENT SIGN-IN` | `watchsync_remember_issue` / `watchsync_remember_forget` / `watchsync_remember_restore` |
| `PLEX` | everything Plex — see §6 |
| `API` | one `switch ($api)` with ~45 endpoints; each `case` ends in `watchsync_jout()` |
| `FRONT-END (SPA)` | `<head>` + meta, inline CSS, HTML panes, inline JS |

**Request flow:** every request hits the same file. `?api=<action>` → JSON API
(and `watchsync_remember_restore()` runs first, rebuilding the session from the login
cookie). No `?api=` → the SPA HTML. The front end is vanilla JS, no build step,
no framework, no dependencies.

**Front-end tabs:** Now Showing (`pane-shows`), Screening Rooms (`pane-rooms` →
`pane-room`), Members (`pane-members`), You (`pane-you`). `selectTab()` toggles
them; every tab name must be registered in its `tabs` map or that pane will
never hide.

---

## 5. Database

SQLite, auto-created on first run. **Migrations are additive only**, done as
`ALTER TABLE ... ADD COLUMN` wrapped in `try/catch(PDOException)` so re-running
is harmless. Keep that pattern — the live database holds real data and there is
no migration tooling or backup story.

Migrations live in `watchsync_migrate()` and only run when `PRAGMA user_version`
is below `WATCHSYNC_SCHEMA` (they used to run ~20 statements on every request).
**Adding a migration step means bumping `WATCHSYNC_SCHEMA`**, or it never runs
on existing databases.

| Table | Purpose |
|---|---|
| `users` | name, bcrypt pass, placeholder fields (`placeholder`, `ph_name`, `ph_owner`), Plex fields (`plex_id`, `plex_token`, `plex_username`, `plex_server_uri`, `plex_server_token`, `plex_machine_id`) |
| `auth_tokens` | SHA-256 hashes of 90-day login cookies |
| `shows` | one row per title; `seasons` JSON map `{"1":13,"2":10}`, `airing` 1/0/NULL |
| `progress` | per user+show: season, episode, watched, `status` (watching/watched/stalled), `plex_key`, `plex_auto`, `last_plex_sync` |
| `groups_` | rooms; `is_direct=1` marks a 1:1 share. Trailing underscore — `groups` is reserved |
| `members`, `room_shows` | membership; room programme with `sort_order` |
| `plex_cache` | per-user watch history JSON, 15-minute TTL |
| `meta` | key/value: `plex_cid` (stable Plex client id), `last_sweep` |

**`shows.source = 'jikan'` means "MyAnimeList id"**, not the Jikan API (shut
down October 2026). Anime now comes from AniList, which carries MAL ids, so new
results reuse that key and match titles people already track. `'anilist'` is only
for anime with no MAL id. Don't rename or "clean up" the value.

**Placeholders** are `users` rows with `placeholder=1`: a seat in a room for
someone without an account, positioned via the projectionist. Their login
`name` is a random `~ph…` token (registration can't produce `~`), and the
display name is in `ph_name` — so a placeholder never blocks the real person
from registering that name. Select names with `WATCHSYNC_DISPLAY_NAME`. Every
by-name lookup (login, user search, add-by-name, 1:1) must exclude them.
`watchsync_placeholder_merge()` folds one into a real member (further-along
position wins, they inherit its room seats); only the room creator or
`ph_owner` may merge or remove one. `watchsync_prune_placeholders()` deletes
placeholders left in no room — call it after anything that removes members.

**Rooms vs 1:1 shares differ in a way that's easy to break:** a room shows only
titles explicitly added to `room_shows` (its "programme"); a 1:1 share
automatically mirrors both members' whole reels and has no programme. Several
code paths branch on `is_direct` — check both when changing room behaviour.

---

## 6. Plex — read this before touching anything Plex

This took many rounds of live debugging against the user's server. The
non-obvious findings, all of which cost real time:

**The account token is not the server token.** `plex.tv/api/v2/user` gives an
account token that works against plex.tv but returns **401 from the media
server** for anyone who isn't the server's owner (the user is a *shared* user on
someone else's server). The server wants the per-server `accessToken` from the
resources list. `watchsync_plex_connect()` collects candidates — v2 `accessToken`, then
the **older `plex.tv/api/resources` v1 XML endpoint** (which carries
`accessToken` when v2 omits it, as it did here), then the account token — and
probes each until one is accepted. Caches the winner in `users.plex_server_token`.

**`/identity` requires no token.** Do not use it to prove authentication — that
mistake made the app report "server reachable ✓" while every real call 401'd.
`watchsync_plex_probe()` tests reachability with `/identity` and *authentication* with `/`,
and judges by **HTTP status code**, not by whether the body parses.

**Plex may answer XML even when you ask for JSON.** `watchsync_plex_http()` parses JSON
first, then falls back to `watchsync_plex_xml_to_array()`. That fallback **must** verify
the root element is `MediaContainer` — an early version happily parsed a 401
HTML error page as valid data, producing phantom successes.

**History gives you the episode's id, not the show's.** `grandparentRatingKey`
is often absent; derive the show id from the `grandparentKey` path
(`/library/metadata/(\d+)`). Storing an episode id as a show's `plex_key` makes
`allLeaves` return nothing, which surfaces as "no watched episodes yet" on a show
you're three seasons into. `watchsync_plex_show_key()` climbs episode→show, and
`watchsync_plex_positions_healed()` detects the bad-key signature, repairs the stored key
in place, and continues — so existing damage self-heals on next sync.

**Server addresses must be tested, not assumed.** The resources list returns LAN,
IPv6, remote and relay addresses; a web host can only reach some. Try remote →
local → relay, probing each. (The working one here is a `plex.direct` URL on port
32400 — some shared hosts firewall that port outbound.)

**One stable client identifier for the whole site**, stored in `meta.plex_cid`.
It was per-session at first, which made Plex treat every sign-in as a new device:
repeated "another device is trying to sign in" warnings and a pile of junk
entries in users' Plex device lists.

**In-app browsers (Discord especially) break the popup flow.** Discord's webview
treats the Plex tab as *the* window, so Plex's "you can close this" kills the
whole view and the pending session with it. `isInAppBrowser()` detects webviews
and switches to a same-tab flow using Plex's `forwardUrl`, with the pending PIN
held **server-side** so the sign-in survives the page being destroyed. Three
recovery paths exist, in order: Plex forwards back (retried 4× over ~5s, since
Plex lags in marking a PIN approved) → auto-resume on next load if a PIN is still
pending → a manual "I approved on Plex" button. Don't collapse these; each one
catches a real failure.

**Diagnostics button** (You tab, visible when Plex is linked) runs the whole
chain and prints HTTP status + body snippet per step, including whether the
token in play is account-scoped or server-scoped. **Use it before theorising** —
it's what finally located the 401.

**Automation is forward-only.** `watchsync_plex_autosync_for()` never moves anyone
backwards; only the manual sync modal can, and it warns in red first. This is
deliberate: the group watches together, so Plex history is routinely *behind*
everyone's real position. Don't "fix" this.

---

## 7. Design language

Dark theater / cinema. Tokens are CSS variables on `:root` — use them, don't
hardcode hex:

`--house` #0c0a08 (background) · `--velvet` #171110 (cards) · `--marquee`
#e0a93c (gold accent) · `--bulb` #ffe2a1 · `--curtain` #7e2733 (red/danger) ·
`--screen` #efe6d3 (text) · `--dust` #978872 (muted) · `--line` #2c221d

Fonts: **Limelight** (marquee title), **Oswald** (letterspaced uppercase labels:
`.eyebrow`, `.kind-tag`, tabs), **Alegreya Sans** (body).

Signature element: `.strip`, a sprocketed film-strip progress bar. `.strip.lit`
adds a pulsing gold glow, used for "caught up on an airing show" and "everyone in
sync". Honour `prefers-reduced-motion` — existing animations all do.

Cards share one anatomy: poster → title → `.kind-tag` → progress → controls →
`.card-tools` (uniform toolbar below a divider). Room cards deliberately mirror
reel cards, plus member pins on the bar. Keep them visually parallel; the user
asked for that explicitly.

**The user has asked to be consulted on visual direction** rather than having an
aesthetic assumed — ask before any significant restyle.

---

## 8. Conventions worth keeping

- **Optimistic UI.** Position changes repaint instantly and save in the
  background (`saveProgress`). The app is on WordPress, so round trips are slow —
  never block the UI on a save. Wrap background saves in `trackSave()`: reel
  reloads wait for them and refetch if you edited mid-flight, so a stale fetch
  never paints an old position back.
- **Loading is built around WordPress being slow per request.** First paint is
  one `boot` call (me + reel + rooms). The last boot is cached in localStorage
  (`nh_boot`, cleared on sign-out/delete) so repeat visits paint instantly, then
  `applyLive()` swaps in live data, repainting only what changed. The page HTML
  is buffered and served with an ETag, so revisits get a 304.
- **Release the session lock.** PHP serialises a browser's requests on the
  session file. The API dispatcher calls `session_write_close()` up front for
  every action that doesn't write the session — keep new actions out of that
  allow-list unless they set `$_SESSION`. Plex auto-sync is also throttled to
  once per 10 minutes per user (`meta.autosync_<uid>`).
- **Every async control shows a spinner** via `withBusy(btn, fn)`, which also
  disables the button against double-fires. `loadingIn(el)` fills a container.
- **Escape all interpolated text** with `esc()`. Server output is JSON-only and
  never echoes user input into HTML.
- **All SQL uses prepared statements.** No exceptions — keep it that way.
- **Every PHP function is prefixed `watchsync_`.** The WordPress builds declare
  them globally inside the `init` hook, so a generic name (`db`, `body`, `uid`)
  would fatal-error on a site where another plugin already defines it.
- **Caching is deliberate**: Plex history 15 min server-side (`plex_cache`, with
  a `force` flag for Refresh); login posters in `localStorage` for instant paint,
  refreshed in the background and re-drawn only if changed.
- Errors reach the user through `flash()`, and Plex errors say *what* failed and
  what to do, rather than failing silently. Silent empties caused the longest
  debugging detour in this project — prefer a loud, specific error.

---

## 9. Known gaps / honest state

- **Untested by me, verified only by the user in production**: everything Plex.
  This environment cannot reach a Plex server.
- **TVmaze/AniList may be blocked outbound from the host.** Never confirmed. Shows
  sometimes arrive with no season structure, which is why Plex is now the primary
  structure source and why numeric S/E input fields exist as a fallback. If
  external search seems dead, test the host's outbound access before debugging
  app logic.
- **Anime matching is weakest** — AniList vs Plex naming and season splits differ.
  The manual "search your Plex library" picker is the intended escape hatch.
- **No rate limiting on login**, 4-character minimum password. Acceptable for a
  private friend group, not for a public URL. Registration is open to anyone who
  finds the link.
- **Plex tokens are stored in plaintext** in SQLite. Same trust assumption.
- **The login page reveals** what the group is watching (poster backdrop) before
  sign-in. Known and accepted.
- **No backups of `watchsync.sqlite`.** Worth setting up — it holds all progress,
  rooms and Plex links.
- **`?watchsync=1` is query-string based**; some security plugins dislike that.
  The standalone build is the fallback if that ever bites.
- **Deep links** (`app.plex.tv/desktop/#!/server/<machineId>/details?key=...`)
  require the viewer to be signed into Plex in that browser.

---

## 10. Deploying

1. Edit `watchsync.php`.
2. `python3 build.py` — confirm "all checks passed".
3. Plugin: bump `PLUGIN_VERSION` + changelog, commit, push to `main`. The
   release workflow publishes it and the site updates itself (or the user
   clicks "Check for updates now"). Manual fallback: upload `dist/watchsync.zip`
   (Plugins → Add New → Upload, which replaces the installed version). Snippet: give the user
   `dist/watchsync-snippet.php`. They replace the snippet body in
   WordPress → Snippets, **omitting the opening `<?php` line**, set to "Run
   snippet everywhere", and save.
4. Schema migrations apply themselves on the next page load.

If the app ever white-screens after a paste, it's almost always the `<?php` line
being included, or a PHP fatal — check `php -l` output and the host error log.
Recovery: deactivate the snippet (or add
`define('CODE_SNIPPETS_SAFE_MODE', true);` to `wp-config.php` if locked out of
admin).
