<?php
/**
 * Plugin Name:       WatchSync
 * Plugin URI:        https://github.com/Jongle23/WatchSync
 * Description:       Group watch-progress tracker for TV, anime and movies, with optional Plex sync. The app lives at yoursite.com/?watchsync=1.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Jongle
 * Author URI:        https://jongle.me
 * License:           WatchSync Source Available License
 * Text Domain:       watchsync
 * Update URI:        https://github.com/Jongle23/WatchSync
 */

defined('ABSPATH') || exit;

define('WATCHSYNC_VERSION', '1.2.0');

/* ========================= WORDPRESS GLUE ========================= */

/** Private data folder in uploads: unguessable name, web access denied. */
function watchsync_data_dir(): string {
    $slug = get_option('watchsync_data_slug');
    if (!$slug) {
        $slug = 'watchsync-' . wp_generate_password(24, false);
        update_option('watchsync_data_slug', $slug, false);
    }
    $dir = trailingslashit(wp_upload_dir(null, false)['basedir']) . $slug;
    if (!is_dir($dir)) wp_mkdir_p($dir);
    if (!is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess",
            "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (!is_file("$dir/index.php")) @file_put_contents("$dir/index.php", "<?php // Silence is golden.\n");
    return $dir;
}

/** Database path. First run moves the Code Snippets database (public uploads root) in. */
function watchsync_db_file(): string {
    $new = watchsync_data_dir() . '/watchsync.sqlite';
    if (!is_file($new)) {
        $old = trailingslashit(wp_upload_dir(null, false)['basedir']) . 'watchsync.sqlite';
        if (is_file($old)) {
            foreach (['', '-wal', '-shm'] as $sfx) {
                if (is_file($old . $sfx)) @rename($old . $sfx, $new . $sfx);
            }
        }
    }
    return $new;
}
register_activation_hook(__FILE__, 'watchsync_db_file');

add_action('admin_init', function () {
    register_setting('watchsync', 'watchsync_tmdb_key', [
        'type' => 'string', 'default' => '',
        'sanitize_callback' => fn($v) => preg_replace('/[^A-Za-z0-9]/', '', (string) $v),
    ]);
    // Never shown back on the page: blank keeps the saved token, the checkbox removes it.
    register_setting('watchsync', 'watchsync_github_token', [
        'type' => 'string', 'default' => '',
        'sanitize_callback' => function ($v) {
            if (!empty($_POST['watchsync_github_token_clear'])) return '';
            $v = substr(preg_replace('/[^A-Za-z0-9_]/', '', (string) $v), 0, 255);
            return $v !== '' ? $v : (string) get_option('watchsync_github_token', '');
        },
    ]);
});

add_action('admin_menu', function () {
    add_options_page('WatchSync', 'WatchSync', 'manage_options', 'watchsync', 'watchsync_settings_page');
});

function watchsync_settings_page(): void {
    if (!current_user_can('manage_options')) return;
    $app = home_url('/?watchsync=1');
    ?>
    <div class="wrap">
      <h1>WatchSync</h1>
      <p>Open the app: <a href="<?php echo esc_url($app); ?>" target="_blank" rel="noopener"><?php echo esc_html($app); ?></a></p>
      <form method="post" action="options.php">
        <?php settings_fields('watchsync'); ?>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="watchsync_tmdb_key">TMDB API key</label></th>
            <td>
              <input type="password" id="watchsync_tmdb_key" name="watchsync_tmdb_key" class="regular-text" autocomplete="off"
                     value="<?php echo esc_attr(get_option('watchsync_tmdb_key', '')); ?>">
              <p class="description">Optional. Improves movie and TV search. Get a free key at
                <a href="https://www.themoviedb.org/settings/api" target="_blank" rel="noopener">themoviedb.org</a>.</p>
            </td>
          </tr>
          <?php $tok = watchsync_gh_token(); ?>
          <tr>
            <th scope="row"><label for="watchsync_github_token">GitHub token</label></th>
            <td>
              <input type="password" id="watchsync_github_token" name="watchsync_github_token" class="regular-text" autocomplete="new-password"
                     placeholder="<?php echo esc_attr($tok !== '' ? 'Saved (ends ' . substr($tok, -4) . '). Leave blank to keep it' : 'github_pat_...'); ?>">
              <?php if ($tok !== ''): ?>
                <label><input type="checkbox" name="watchsync_github_token_clear" value="1"> Remove saved token</label>
              <?php endif; ?>
              <p class="description">For automatic updates from the private WatchSync repo. Create a
                <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">fine-grained token</a>
                with access to only that repository and <em>Contents: Read-only</em>.</p>
            </td>
          </tr>
        </table>
        <?php submit_button(); ?>
      </form>
      <h2>Updates</h2>
      <?php $rel = watchsync_gh_latest(); ?>
      <p>Installed: <strong><?php echo esc_html(WATCHSYNC_VERSION); ?></strong>.
        <?php if (!empty($rel['version'])): ?>
          Latest release: <strong><?php echo esc_html($rel['version']); ?></strong>.
          <?php echo version_compare($rel['version'], WATCHSYNC_VERSION, '>')
              ? 'An update is waiting. It installs automatically, or from the Plugins page.' : 'Up to date.'; ?>
        <?php else: ?>
          Can't check for updates: <?php echo esc_html($rel['error'] ?? 'unknown error'); ?>
        <?php endif; ?>
      </p>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="watchsync_check_updates">
        <?php wp_nonce_field('watchsync_check_updates'); ?>
        <?php submit_button('Check for updates now', 'secondary', 'submit', false); ?>
      </form>
      <p class="description">Built by <a href="https://jongle.me" target="_blank" rel="noopener">Jongle</a></p>
    </div>
    <?php
}

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function (array $links): array {
    array_unshift($links,
        '<a href="' . esc_url(admin_url('options-general.php?page=watchsync')) . '">Settings</a>',
        '<a href="' . esc_url(home_url('/?watchsync=1')) . '" target="_blank" rel="noopener">Open app</a>');
    return $links;
});

/* ========================== SELF-UPDATER ========================== */
/* Updates come from GitHub releases of the private Jongle23/WatchSync repo:
   a tag vX.Y.Z with a watchsync.zip asset, published by
   .github/workflows/release.yml whenever PLUGIN_VERSION in build.py goes up.
   The read-only token (Settings > WatchSync) is only ever sent to
   api.github.com; the zip itself comes from GitHub's signed download link,
   which needs no token, and is checked against the release's SHA-256. */

define('WATCHSYNC_REPO', 'Jongle23/WatchSync');
define('WATCHSYNC_ASSET_PREFIX', 'https://api.github.com/repos/' . WATCHSYNC_REPO . '/releases/assets/');

function watchsync_gh_token(): string {
    return (string) get_option('watchsync_github_token', '');
}

function watchsync_gh_headers(string $accept): array {
    return [
        'Authorization'        => 'Bearer ' . watchsync_gh_token(),
        'Accept'               => $accept,
        'X-GitHub-Api-Version' => '2022-11-28',
    ];
}

/** Latest release as ['version','package','sha256','notes','date'], or ['error' => why]. Cached 6 h, failures 30 min. */
function watchsync_gh_latest(bool $force = false): array {
    $cached = get_site_transient('watchsync_gh_release');
    if (!$force && is_array($cached)) return $cached;
    if (watchsync_gh_token() === '') return ['error' => 'No GitHub token saved.'];

    $res = wp_remote_get('https://api.github.com/repos/' . WATCHSYNC_REPO . '/releases/latest',
        ['timeout' => 10, 'headers' => watchsync_gh_headers('application/vnd.github+json')]);
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $d = $code === 200 ? json_decode(wp_remote_retrieve_body($res), true) : null;

    if (is_array($d)) {
        $ver = ltrim((string) ($d['tag_name'] ?? ''), 'vV');
        $asset = null;
        foreach ((array) ($d['assets'] ?? []) as $a) {
            if (($a['name'] ?? '') === 'watchsync.zip'
                && str_starts_with((string) ($a['url'] ?? ''), WATCHSYNC_ASSET_PREFIX)) $asset = $a;
        }
        $out = (preg_match('/^\d+\.\d+\.\d+$/', $ver) && $asset) ? [
            'version' => $ver,
            'package' => (string) $asset['url'],
            'sha256'  => preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($asset['digest'] ?? ''), $m) ? $m[1] : '',
            'notes'   => (string) ($d['body'] ?? ''),
            'date'    => (string) ($d['published_at'] ?? ''),
        ] : ['error' => 'The latest GitHub release has no watchsync.zip.'];
    } else {
        $out = ['error' => is_wp_error($res) ? 'Could not reach GitHub: ' . $res->get_error_message()
            : ($code === 401 ? 'GitHub rejected the token. It may have expired or been revoked.'
            : ($code === 404 ? 'No release found, or the token cannot read ' . WATCHSYNC_REPO . '.'
            : 'GitHub answered HTTP ' . $code . '.'))];
    }
    set_site_transient('watchsync_gh_release', $out, isset($out['error']) ? 30 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS);
    return $out;
}

/* Tell WordPress about new versions. "Update URI" in the header routes the check here
   and stops WordPress.org from offering some other plugin that happens to share the name. */
add_filter('update_plugins_github.com', function ($update, $data, $file) {
    if ($file !== plugin_basename(__FILE__)) return $update;
    $rel = watchsync_gh_latest();
    if (empty($rel['version'])) return $update;
    return [
        'id' => 'github.com/' . WATCHSYNC_REPO, 'slug' => 'watchsync', 'plugin' => $file,
        'version' => $rel['version'], 'url' => 'https://github.com/' . WATCHSYNC_REPO,
        'package' => $rel['package'], 'requires' => '6.0', 'requires_php' => '8.0',
    ];
}, 10, 3);

/* Download the zip: ask the API (with the token) for the asset, which answers with a
   short-lived signed link; fetch that without the token, then verify the checksum. */
add_filter('upgrader_pre_download', function ($reply, $package) {
    if ($reply !== false || !is_string($package) || !str_starts_with($package, WATCHSYNC_ASSET_PREFIX)) return $reply;
    if (watchsync_gh_token() === '') return new WP_Error('watchsync_token', 'WatchSync: no GitHub token saved (Settings > WatchSync).');

    $res = wp_remote_get($package, ['timeout' => 15, 'redirection' => 0,
        'headers' => watchsync_gh_headers('application/octet-stream')]);
    if (is_wp_error($res)) return $res;
    $code = (int) wp_remote_retrieve_response_code($res);
    $loc = wp_remote_retrieve_header($res, 'location');
    $loc = is_array($loc) ? (string) reset($loc) : (string) $loc;

    if ($code >= 300 && $code < 400 && str_starts_with($loc, 'https://')) {
        $file = download_url($loc, 300);
    } elseif ($code === 200) {
        $file = wp_tempnam('watchsync.zip');
        file_put_contents($file, wp_remote_retrieve_body($res));
    } else {
        return new WP_Error('watchsync_download', 'WatchSync: GitHub answered HTTP ' . $code . ' for the update.');
    }
    if (is_wp_error($file)) return $file;

    $rel = watchsync_gh_latest();
    if (($rel['package'] ?? '') === $package && !empty($rel['sha256'])
        && !hash_equals($rel['sha256'], (string) hash_file('sha256', $file))) {
        @unlink($file);
        return new WP_Error('watchsync_checksum', 'WatchSync: the downloaded update failed its checksum, so it was not installed.');
    }
    return $file;
}, 10, 2);

/* Install new versions automatically (WordPress checks twice a day). */
add_filter('auto_update_plugin', function ($update, $item) {
    return (is_object($item) && ($item->plugin ?? '') === plugin_basename(__FILE__)) ? true : $update;
}, 10, 2);

/* "View details" in the plugin list. */
add_filter('plugins_api', function ($res, $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'watchsync') return $res;
    $rel = watchsync_gh_latest();
    return (object) [
        'name' => 'WatchSync', 'slug' => 'watchsync',
        'version' => $rel['version'] ?? WATCHSYNC_VERSION,
        'author' => '<a href="https://jongle.me">Jongle</a>',
        'homepage' => 'https://github.com/' . WATCHSYNC_REPO,
        'requires' => '6.0', 'requires_php' => '8.0',
        'last_updated' => $rel['date'] ?? '',
        'sections' => ['changelog' => nl2br(esc_html($rel['notes'] ?? ($rel['error'] ?? '')))],
    ];
}, 10, 3);

add_action('update_option_watchsync_github_token', fn() => delete_site_transient('watchsync_gh_release'));
add_action('add_option_watchsync_github_token', fn() => delete_site_transient('watchsync_gh_release'));

add_action('admin_post_watchsync_check_updates', function () {
    if (!current_user_can('update_plugins')) wp_die('Not allowed.', 403);
    check_admin_referer('watchsync_check_updates');
    watchsync_gh_latest(true);
    delete_site_transient('update_plugins');
    wp_update_plugins();
    wp_safe_redirect(admin_url('options-general.php?page=watchsync'));
    exit;
});

/* ============================== APP =============================== */
/**
 * NIGHTHAWK · WATCH SYNC
 * ----------------------------------------------------------------
 * Single-file group watch-progress tracker.
 * WORDPRESS PLUGIN VERSION - generated by build.py from watchsync.php.
 * App URL: https://yoursite.com/?watchsync=1
 * Database: a private folder in wp-content/uploads (web access denied).
 * TMDB key: Settings > WatchSync.
 *
 * Show data sources (server-side proxy, with automatic fallback):
 *   TV     : TVmaze (no key)            -> TMDB TV (if key below)
 *   Anime  : AniList (no key)           -> TVmaze
 *   Movies : TMDB (if key below)        -> iTunes Search (no key)
 *
 * OPTIONAL: paste a free TMDB API key below for best movie results.
 * Get one at https://www.themoviedb.org/settings/api
 *
 * (c) 2026 Jongle - WatchSync Source Available License, see LICENSE.md
 */
add_action('plugins_loaded', function () {
    if (!isset($_GET['watchsync'])) return;   // app lives at yoursite.com/?watchsync=1

    if (!defined('TMDB_API_KEY')) define('TMDB_API_KEY', (string) get_option('watchsync_tmdb_key', ''));
    if (!defined('DB_FILE')) define('DB_FILE', watchsync_db_file());

    /* ========================== BOOTSTRAP ========================== */

    if (session_status() === PHP_SESSION_NONE) {
        @ini_set('session.gc_maxlifetime', '2592000');
        session_set_cookie_params([
            'lifetime' => 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => is_ssl(),
        ]);
        session_start();
    }

define('WATCHSYNC_SCHEMA', 2);   // bump whenever watchsync_migrate() gains a step

function watchsync_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('PRAGMA synchronous=NORMAL');   // safe under WAL, much faster commits
    // schema work only when the file is behind, not on every request
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < WATCHSYNC_SCHEMA) watchsync_migrate($pdo);
    return $pdo;
}

/* Every step is idempotent, so two requests racing through here is harmless. */
function watchsync_migrate(PDO $pdo): void {
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT UNIQUE COLLATE NOCASE NOT NULL,
        pass TEXT NOT NULL,
        plex_id TEXT,
        plex_token TEXT,
        plex_username TEXT,
        plex_server_uri TEXT,
        plex_server_token TEXT,
        plex_machine_id TEXT,
        created TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS groups_ (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        code TEXT UNIQUE NOT NULL,
        is_direct INTEGER DEFAULT 0,
        created_by INTEGER NOT NULL,
        created TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS members (
        group_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        joined TEXT DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (group_id, user_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS shows (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source TEXT NOT NULL,
        source_id TEXT NOT NULL,
        kind TEXT NOT NULL,            -- tv | anime | movie
        title TEXT NOT NULL,
        image TEXT,
        year TEXT,
        total_eps INTEGER,
        seasons TEXT,                  -- JSON map: {"1":13,"2":10}
        airing INTEGER,                -- 1 airing, 0 ended, NULL unknown
        UNIQUE (source, source_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS progress (
        user_id INTEGER NOT NULL,
        show_id INTEGER NOT NULL,
        season INTEGER DEFAULT 1,
        episode INTEGER DEFAULT 0,
        watched INTEGER DEFAULT 0,     -- movies: 0/1
        status TEXT DEFAULT \'watching\',  -- watching | watched | stalled
        plex_key TEXT,                 -- matched Plex ratingKey
        plex_auto INTEGER DEFAULT 0,   -- auto-sync this show for this user
        last_plex_sync TEXT,
        updated TEXT DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, show_id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS auth_tokens (
        token TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        created TEXT DEFAULT CURRENT_TIMESTAMP,
        last_used TEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS plex_cache (
        user_id INTEGER PRIMARY KEY,
        history TEXT,
        fetched TEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS room_shows (
        group_id INTEGER NOT NULL,
        show_id INTEGER NOT NULL,
        added_by INTEGER,
        sort_order INTEGER,
        added TEXT DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (group_id, show_id))');
    try { $pdo->exec('ALTER TABLE shows ADD COLUMN seasons TEXT'); } catch (PDOException $e) { /* exists */ }
    try { $pdo->exec('ALTER TABLE shows ADD COLUMN airing INTEGER'); } catch (PDOException $e) { /* exists */ }
    try { $pdo->exec('ALTER TABLE room_shows ADD COLUMN sort_order INTEGER'); } catch (PDOException $e) { /* exists */ }
    foreach (['plex_id TEXT', 'plex_token TEXT', 'plex_username TEXT', 'plex_server_uri TEXT', 'plex_server_token TEXT', 'plex_machine_id TEXT'] as $col) {
        try { $pdo->exec('ALTER TABLE users ADD COLUMN ' . $col); } catch (PDOException $e) { /* exists */ }
    }
    foreach (["status TEXT DEFAULT 'watching'", 'plex_key TEXT', 'plex_auto INTEGER DEFAULT 0', 'last_plex_sync TEXT'] as $col) {
        try { $pdo->exec('ALTER TABLE progress ADD COLUMN ' . $col); } catch (PDOException $e) { /* exists */ }
    }
    // v2: placeholder members — managed seats with no login (see watchsync_placeholder_merge)
    foreach (['placeholder INTEGER DEFAULT 0', 'ph_name TEXT', 'ph_owner INTEGER'] as $col) {
        try { $pdo->exec('ALTER TABLE users ADD COLUMN ' . $col); } catch (PDOException $e) { /* exists */ }
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS members_user ON members (user_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS progress_show ON progress (show_id)');
    $pdo->exec('PRAGMA user_version=' . WATCHSYNC_SCHEMA);
}

function watchsync_jout($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}
function watchsync_jerr(string $msg, int $status = 400): void { watchsync_jout(['error' => $msg], $status); }
function watchsync_body(): array {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw ?: '[]', true);
    return is_array($d) ? $d : [];
}
function watchsync_uid(): int {
    if (empty($_SESSION['uid'])) watchsync_jerr('Sign in first.', 401);
    return (int)$_SESSION['uid'];
}
function watchsync_member_of(int $gid, int $u): bool {
    $s = watchsync_db()->prepare('SELECT 1 FROM members WHERE group_id=? AND user_id=?');
    $s->execute([$gid, $u]);
    return (bool)$s->fetchColumn();
}
/* Placeholders are stored as users with an unguessable login name (`~ph…`, which
   registration can't produce) and the display name in ph_name, so they never block
   a real person from taking that name later. Use this for display. */
define('WATCHSYNC_DISPLAY_NAME', 'CASE WHEN u.placeholder=1 THEN u.ph_name ELSE u.name END');

/* Fold a placeholder into a real member: progress moves over (keeping whichever
   position is further along), they take the placeholder's seat in every room,
   and the placeholder is deleted. */
function watchsync_placeholder_merge(int $pid, int $rid): void {
    $d = watchsync_db();
    $d->beginTransaction();
    try {
        $s = $d->prepare('SELECT show_id, season, episode, watched FROM progress WHERE user_id=?');
        $s->execute([$pid]);
        $theirs = $d->prepare('SELECT season, episode, watched FROM progress WHERE user_id=? AND show_id=?');
        $move = $d->prepare('UPDATE progress SET user_id=? WHERE user_id=? AND show_id=?');
        $upd = $d->prepare('UPDATE progress SET season=?, episode=?, watched=?, updated=CURRENT_TIMESTAMP
                            WHERE user_id=? AND show_id=?');
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $theirs->execute([$rid, (int)$p['show_id']]);
            $r = $theirs->fetch(PDO::FETCH_ASSOC);
            if (!$r) { $move->execute([$rid, $pid, (int)$p['show_id']]); continue; }
            $ahead = (int)$p['season'] > (int)$r['season']
                || ((int)$p['season'] === (int)$r['season'] && (int)$p['episode'] > (int)$r['episode']);
            $upd->execute([$ahead ? (int)$p['season'] : (int)$r['season'],
                           $ahead ? (int)$p['episode'] : (int)$r['episode'],
                           max((int)$p['watched'], (int)$r['watched']), $rid, (int)$p['show_id']]);
        }
        $d->prepare('DELETE FROM progress WHERE user_id=?')->execute([$pid]);
        $d->prepare('INSERT OR IGNORE INTO members (group_id, user_id) SELECT group_id, ? FROM members WHERE user_id=?')
          ->execute([$rid, $pid]);
        $d->prepare('DELETE FROM members WHERE user_id=?')->execute([$pid]);
        $d->prepare('DELETE FROM users WHERE id=? AND placeholder=1')->execute([$pid]);
        $d->commit();
    } catch (Throwable $e) {
        $d->rollBack();
        throw $e;
    }
}
/* Placeholders live only inside rooms; once they're in none, they go. */
function watchsync_prune_placeholders(): void {
    $d = watchsync_db();
    $orphans = 'SELECT id FROM users WHERE placeholder=1 AND id NOT IN (SELECT user_id FROM members)';
    $d->exec("DELETE FROM progress WHERE user_id IN ($orphans)");
    $d->exec("DELETE FROM users WHERE id IN ($orphans)");
}

/* ---- payloads shared by their own endpoints and the one-shot `boot` ---- */
function watchsync_me_payload(array $u): array {
    return ['id' => (int)$u['id'], 'name' => $u['name'],
            'plex' => ['connected' => !empty($u['plex_token']),
                       'username' => $u['plex_username'] ?: null,
                       'machine' => $u['plex_machine_id'] ?: null]];
}
function watchsync_my_shows(int $u): array {
    $s = watchsync_db()->prepare('SELECT s.*, p.season, p.episode, p.watched, p.status,
                               p.plex_key, p.plex_auto, p.updated
                        FROM progress p JOIN shows s ON s.id = p.show_id
                        WHERE p.user_id=? ORDER BY p.updated DESC');
    $s->execute([$u]);
    $shows = $s->fetchAll(PDO::FETCH_ASSOC);
    // which of your rooms have this title on their programme
    $r = watchsync_db()->prepare('SELECT rs.show_id, g.id, g.name FROM members m
                        JOIN groups_ g ON g.id = m.group_id
                        JOIN room_shows rs ON rs.group_id = g.id
                        WHERE m.user_id = ?
                        ORDER BY g.name COLLATE NOCASE');
    $r->execute([$u]);
    $byShow = [];
    foreach ($r->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byShow[(int)$row['show_id']][] = ['id' => (int)$row['id'], 'name' => $row['name']];
    }
    foreach ($shows as &$sh) $sh['rooms'] = $byShow[(int)$sh['id']] ?? [];
    unset($sh);
    return $shows;
}
function watchsync_groups(int $u): array {
    $s = watchsync_db()->prepare('SELECT g.id, g.name, g.code, g.is_direct, g.created_by,
                               (SELECT COUNT(*) FROM members m2 WHERE m2.group_id=g.id) AS member_count
                        FROM groups_ g JOIN members m ON m.group_id=g.id
                        WHERE m.user_id=? ORDER BY g.is_direct, g.name COLLATE NOCASE');
    $s->execute([$u]);
    $groups = $s->fetchAll(PDO::FETCH_ASSOC);
    $roomQ = watchsync_db()->prepare('SELECT s.image FROM room_shows rs JOIN shows s ON s.id=rs.show_id
                            WHERE rs.group_id=? AND s.image IS NOT NULL
                            ORDER BY rs.added DESC LIMIT 5');
    $directQ = watchsync_db()->prepare('SELECT s.image, MAX(p.updated) AS u FROM members m
                              JOIN progress p ON p.user_id=m.user_id
                              JOIN shows s ON s.id=p.show_id
                              WHERE m.group_id=? AND s.image IS NOT NULL
                              GROUP BY s.id ORDER BY u DESC LIMIT 5');
    foreach ($groups as &$g) {
        $q = ((int)$g['is_direct'] === 1) ? $directQ : $roomQ;
        $q->execute([(int)$g['id']]);
        $g['posters'] = array_column($q->fetchAll(PDO::FETCH_ASSOC), 'image');
    }
    unset($g);
    return $groups;
}

function watchsync_invite_code(): string {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    do {
        $c = '';
        for ($i = 0; $i < 6; $i++) $c .= $chars[random_int(0, strlen($chars) - 1)];
        $s = watchsync_db()->prepare('SELECT 1 FROM groups_ WHERE code=?');
        $s->execute([$c]);
    } while ($s->fetchColumn());
    return $c;
}

/* HTTP GET (or JSON POST, when $json is given) with timeout; tries streams, falls back to cURL. */
function watchsync_http_get(string $url, ?string $json = null): ?string {
    $http = ['timeout' => 8, 'header' => "User-Agent: NighthawkWatchSync/1.0\r\n"];
    if ($json !== null) {
        $http['method'] = 'POST';
        $http['header'] .= "Content-Type: application/json\r\nAccept: application/json\r\n";
        $http['content'] = $json;
    }
    $ctx = stream_context_create(['http' => $http]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out !== false) return $out;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'NighthawkWatchSync/1.0',
        ]);
        if ($json !== null) {
            curl_setopt_array($ch, [
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            ]);
        }
        $out = curl_exec($ch);
        curl_close($ch);
        if ($out !== false) return $out;
    }
    return null;
}
/* AniList GraphQL (keyless, ~30 requests/min per server); returns `data` or null. */
function watchsync_anilist(string $query, array $vars): ?array {
    $j = watchsync_http_get('https://graphql.anilist.co', json_encode(['query' => $query, 'variables' => $vars]));
    $d = $j ? json_decode($j, true) : null;
    return is_array($d['data'] ?? null) ? $d['data'] : null;
}

/* Fetch real season/episode structure; returns JSON string like {"1":13,"2":10} or null. */
function watchsync_fetch_seasons(string $source, string $source_id, ?int $total_eps): ?string {
    $map = [];
    if ($source === 'tvmaze') {
        $j = watchsync_http_get('https://api.tvmaze.com/shows/' . rawurlencode($source_id) . '/episodes');
        $d = $j ? json_decode($j, true) : null;
        if (is_array($d)) foreach ($d as $ep) {
            $se = (int)($ep['season'] ?? 0); $no = (int)($ep['number'] ?? 0);
            if ($se > 0 && $no > 0) $map[$se] = max($map[$se] ?? 0, $no);
        }
    } elseif ($source === 'tmdb-tv' && TMDB_API_KEY !== '') {
        $j = watchsync_http_get('https://api.themoviedb.org/3/tv/' . rawurlencode($source_id)
            . '?api_key=' . rawurlencode(TMDB_API_KEY));
        $d = $j ? json_decode($j, true) : null;
        if (!empty($d['seasons']) && is_array($d['seasons'])) foreach ($d['seasons'] as $s) {
            $se = (int)($s['season_number'] ?? 0);
            if ($se > 0 && !empty($s['episode_count'])) $map[$se] = (int)$s['episode_count'];
        }
    }
    if (!$map) return null;
    ksort($map);
    return json_encode((object)$map);
}

/* Structure + airing status from the external source. */
function watchsync_fetch_show_meta(string $source, string $source_id, ?int $total_eps): array {
    $seasons = null; $airing = null;
    if ($source === 'tvmaze') {
        $j = watchsync_http_get('https://api.tvmaze.com/shows/' . rawurlencode($source_id));
        $d = $j ? json_decode($j, true) : null;
        if (is_array($d) && isset($d['status'])) $airing = $d['status'] === 'Running' ? 1 : 0;
        $seasons = watchsync_fetch_seasons($source, $source_id, $total_eps);
    } elseif ($source === 'jikan' || $source === 'anilist') {   // 'jikan' ids are MyAnimeList's — see watchsync_search_anilist
        $d = watchsync_anilist('query ($id: Int) { Media(' . ($source === 'jikan' ? 'idMal' : 'id')
            . ': $id, type: ANIME) { episodes status } }', ['id' => (int)$source_id]);
        if (isset($d['Media']['status'])) $airing = $d['Media']['status'] === 'RELEASING' ? 1 : 0;
        $eps = $total_eps ?: (int)($d['Media']['episodes'] ?? 0);
        if ($eps > 0) $seasons = json_encode((object)[1 => $eps]);
    } elseif ($source === 'tmdb-tv' && TMDB_API_KEY !== '') {
        $j = watchsync_http_get('https://api.themoviedb.org/3/tv/' . rawurlencode($source_id)
            . '?api_key=' . rawurlencode(TMDB_API_KEY));
        $d = $j ? json_decode($j, true) : null;
        if (is_array($d)) {
            if (isset($d['status'])) $airing = in_array($d['status'], ['Returning Series', 'In Production'], true) ? 1 : 0;
            $map = [];
            foreach ($d['seasons'] ?? [] as $s2) {
                $se = (int)($s2['season_number'] ?? 0);
                if ($se > 0 && !empty($s2['episode_count'])) $map[$se] = (int)$s2['episode_count'];
            }
            if ($map) { ksort($map); $seasons = json_encode((object)$map); }
        }
    } else {
        $seasons = watchsync_fetch_seasons($source, $source_id, $total_eps);
    }
    return ['seasons' => $seasons, 'airing' => $airing];
}
/* Insert a show if new (fetching its season structure + airing status); return its id. */
function watchsync_upsert_show(array $sh): int {
    $d = watchsync_db();
    $tot = isset($sh['total_eps']) && $sh['total_eps'] !== '' ? (int)$sh['total_eps'] : null;
    $s = $d->prepare('SELECT id, seasons, airing, kind FROM shows WHERE source=? AND source_id=?');
    $s->execute([$sh['source'], $sh['source_id']]);
    if ($row = $s->fetch(PDO::FETCH_ASSOC)) {
        if (($row['seasons'] === null || $row['airing'] === null) && $row['kind'] !== 'movie') {   // heal older rows
            $meta = watchsync_fetch_show_meta($sh['source'], (string)$sh['source_id'], $tot);
            $sets = []; $vals = [];
            if ($row['seasons'] === null && $meta['seasons'] !== null) { $sets[] = 'seasons=?'; $vals[] = $meta['seasons']; }
            if ($row['airing'] === null && $meta['airing'] !== null) { $sets[] = 'airing=?'; $vals[] = $meta['airing']; }
            if ($sets) {
                $vals[] = (int)$row['id'];
                $d->prepare('UPDATE shows SET ' . implode(', ', $sets) . ' WHERE id=?')->execute($vals);
            }
        }
        return (int)$row['id'];
    }
    $meta = $sh['kind'] === 'movie' ? ['seasons' => null, 'airing' => null]
          : watchsync_fetch_show_meta($sh['source'], (string)$sh['source_id'], $tot);
    $sea = $meta['seasons'];
    if ($tot === null && $sea) $tot = array_sum(json_decode($sea, true));
    $s = $d->prepare('INSERT INTO shows (source, source_id, kind, title, image, year, total_eps, seasons, airing)
                      VALUES (?,?,?,?,?,?,?,?,?)');
    $s->execute([$sh['source'], $sh['source_id'], $sh['kind'], $sh['title'],
                 $sh['image'] ?? null, $sh['year'] ?? null, $tot, $sea, $meta['airing']]);
    return (int)$d->lastInsertId();
}

/* ======================= SHOW SEARCH (PROXIED) ===================== */

function watchsync_search_tvmaze(string $q): array {
    $j = watchsync_http_get('https://api.tvmaze.com/search/shows?q=' . rawurlencode($q));
    $d = $j ? json_decode($j, true) : null;
    if (!is_array($d)) return [];
    $out = [];
    foreach (array_slice($d, 0, 10) as $row) {
        $s = $row['show'] ?? [];
        if (empty($s['id'])) continue;
        $out[] = [
            'source' => 'tvmaze', 'source_id' => (string)$s['id'],
            'title' => $s['name'] ?? '?',
            'image' => $s['image']['medium'] ?? null,
            'year' => substr((string)($s['premiered'] ?? ''), 0, 4),
            'total_eps' => null,
        ];
    }
    return $out;
}
/* Anime used to come from Jikan (shut down Oct 2026), stored as source 'jikan' + MyAnimeList id.
   AniList carries the same MAL ids, so results keep that key: titles already on someone's
   reel stay one show instead of splitting in two. No MAL id yet -> AniList's own. */
function watchsync_search_anilist(string $q): array {
    $d = watchsync_anilist('query ($q: String) { Page(perPage: 10) {
        media(search: $q, type: ANIME, isAdult: false, sort: SEARCH_MATCH) {
            id idMal title { romaji english } episodes seasonYear startDate { year } coverImage { large }
        } } }', ['q' => $q]);
    if (empty($d['Page']['media']) || !is_array($d['Page']['media'])) return [];
    $out = [];
    foreach ($d['Page']['media'] as $s) {
        if (empty($s['id'])) continue;
        $out[] = [
            'source' => !empty($s['idMal']) ? 'jikan' : 'anilist',
            'source_id' => (string)($s['idMal'] ?? $s['id']),
            'title' => $s['title']['romaji'] ?? $s['title']['english'] ?? '?',
            'image' => $s['coverImage']['large'] ?? null,
            'year' => (string)($s['seasonYear'] ?? $s['startDate']['year'] ?? ''),
            'total_eps' => isset($s['episodes']) ? (int)$s['episodes'] : null,
        ];
    }
    return $out;
}
function watchsync_search_tmdb(string $q, string $type): array {  // $type: 'movie' | 'tv'
    if (TMDB_API_KEY === '') return [];
    $j = watchsync_http_get('https://api.themoviedb.org/3/search/' . $type
        . '?api_key=' . rawurlencode(TMDB_API_KEY) . '&query=' . rawurlencode($q));
    $d = $j ? json_decode($j, true) : null;
    if (empty($d['results']) || !is_array($d['results'])) return [];
    $out = [];
    foreach (array_slice($d['results'], 0, 10) as $s) {
        if (empty($s['id'])) continue;
        $out[] = [
            'source' => 'tmdb-' . $type, 'source_id' => (string)$s['id'],
            'title' => $s['title'] ?? $s['name'] ?? '?',
            'image' => !empty($s['poster_path']) ? 'https://image.tmdb.org/t/p/w185' . $s['poster_path'] : null,
            'year' => substr((string)($s['release_date'] ?? $s['first_air_date'] ?? ''), 0, 4),
            'total_eps' => null,
        ];
    }
    return $out;
}
function watchsync_search_itunes(string $q): array {
    $j = watchsync_http_get('https://itunes.apple.com/search?media=movie&limit=10&term=' . rawurlencode($q));
    $d = $j ? json_decode($j, true) : null;
    if (empty($d['results']) || !is_array($d['results'])) return [];
    $out = [];
    foreach ($d['results'] as $s) {
        if (empty($s['trackId'])) continue;
        $out[] = [
            'source' => 'itunes', 'source_id' => (string)$s['trackId'],
            'title' => $s['trackName'] ?? '?',
            'image' => isset($s['artworkUrl100']) ? str_replace('100x100', '200x200', $s['artworkUrl100']) : null,
            'year' => substr((string)($s['releaseDate'] ?? ''), 0, 4),
            'total_eps' => null,
        ];
    }
    return $out;
}
function watchsync_do_search(string $q, string $kind): array {
    $q = trim($q);
    if ($q === '') return [];
    switch ($kind) {
        case 'anime':
            $r = watchsync_search_anilist($q);
            if (!$r) $r = watchsync_search_tvmaze($q);          // backup
            return $r;
        case 'movie':
            $r = watchsync_search_tmdb($q, 'movie');
            if (!$r) $r = watchsync_search_itunes($q);          // keyless backup
            return $r;
        default: // tv
            $r = watchsync_search_tvmaze($q);
            if (!$r) $r = watchsync_search_tmdb($q, 'tv');      // backup (needs key)
            return $r;
    }
}

/* ====================== PERSISTENT SIGN-IN ======================== */

define('REMEMBER_DAYS', 90);
define('REMEMBER_COOKIE', 'nh_watchsync');

function watchsync_remember_issue(int $userId): void {
    $raw = bin2hex(random_bytes(32));
    watchsync_db()->prepare('INSERT INTO auth_tokens (token, user_id, last_used) VALUES (?, ?, CURRENT_TIMESTAMP)')
        ->execute([hash('sha256', $raw), $userId]);
    setcookie(REMEMBER_COOKIE, $raw, [
        'expires' => time() + REMEMBER_DAYS * 86400, 'path' => '/',
        'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']),
    ]);
    $_COOKIE[REMEMBER_COOKIE] = $raw;
}
function watchsync_remember_forget(): void {
    if (!empty($_COOKIE[REMEMBER_COOKIE])) {
        watchsync_db()->prepare('DELETE FROM auth_tokens WHERE token=?')
            ->execute([hash('sha256', (string)$_COOKIE[REMEMBER_COOKIE])]);
    }
    setcookie(REMEMBER_COOKIE, '', [
        'expires' => time() - 3600, 'path' => '/',
        'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']),
    ]);
    unset($_COOKIE[REMEMBER_COOKIE]);
}
/* Rebuild the session from the long-lived cookie when PHP's session has expired. */
function watchsync_remember_restore(): void {
    if (!empty($_SESSION['uid']) || empty($_COOKIE[REMEMBER_COOKIE])) return;
    $hash = hash('sha256', (string)$_COOKIE[REMEMBER_COOKIE]);
    $s = watchsync_db()->prepare('SELECT t.user_id, u.name FROM auth_tokens t JOIN users u ON u.id=t.user_id
                        WHERE t.token=? AND t.created > datetime("now", ?)');
    $s->execute([$hash, '-' . REMEMBER_DAYS . ' days']);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    $_SESSION['uid'] = (int)$row['user_id'];
    $_SESSION['name'] = $row['name'];
    watchsync_db()->prepare('UPDATE auth_tokens SET last_used=CURRENT_TIMESTAMP WHERE token=?')->execute([$hash]);
}

/* ============================ PLEX ================================ */

function watchsync_user_row(int $id): ?array {
    $s = watchsync_db()->prepare('SELECT * FROM users WHERE id=?');
    $s->execute([$id]);
    $u = $s->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}
function watchsync_plex_cid(): string {
    if (!empty($_SESSION['plex_cid'])) return $_SESSION['plex_cid'];
    $d = watchsync_db();
    $cid = $d->query("SELECT v FROM meta WHERE k='plex_cid'")->fetchColumn();
    if (!$cid) {
        $cid = bin2hex(random_bytes(12));
        $s = $d->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES ('plex_cid', ?)");
        $s->execute([$cid]);
    }
    $_SESSION['plex_cid'] = $cid;
    return $cid;
}
function watchsync_plex_headers(?string $token): array {
    $h = [
        'Accept: application/json',
        'X-Plex-Product: Nighthawk Watch Sync',
        'X-Plex-Version: 1.0',
        'X-Plex-Client-Identifier: ' . watchsync_plex_cid(),
        'X-Plex-Platform: Web',
        'X-Plex-Device: Nighthawk',
    ];
    if ($token) $h[] = 'X-Plex-Token: ' . $token;
    return $h;
}
function watchsync_plex_http_raw(string $url, string $method = 'GET', ?string $token = null, int $timeout = 10): array {
    // token goes in BOTH header and query — some proxies strip custom headers
    if ($token) $url .= (strpos($url, '?') !== false ? '&' : '?') . 'X-Plex-Token=' . rawurlencode($token);
    $headers = watchsync_plex_headers($token);
    $status = 0;
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => implode("\r\n", $headers) . "\r\n",
    ]]);
    $out = @file_get_contents($url, false, $ctx);
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})(\s|$)/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    if ($out === false && function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $out = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    return [$status, $out === false || $out === null ? '' : (string)$out];
}
function watchsync_plex_xml_to_array(string $s): ?array {
    if (strpos(ltrim($s), '<') !== 0) return null;
    $xml = @simplexml_load_string($s);
    if (!$xml || $xml->getName() !== 'MediaContainer') return null;   // never mistake an HTML error page for data
    $meta = [];
    foreach ($xml->children() as $child) {
        $row = [];
        foreach ($child->attributes() as $k => $v) $row[(string)$k] = (string)$v;
        $meta[] = $row;
    }
    $attrs = [];
    foreach ($xml->attributes() as $k => $v) $attrs[(string)$k] = (string)$v;
    $attrs['Metadata'] = $meta;
    return ['MediaContainer' => $attrs];
}
function watchsync_plex_http(string $url, string $method = 'GET', ?string $token = null, int $timeout = 10): ?array {
    [$st, $body] = watchsync_plex_http_raw($url, $method, $token, $timeout);
    if ($st >= 400 || $body === '') return null;   // 401/403/404 are failures, whatever the body says
    $d = json_decode($body, true);
    if (is_array($d)) return $d;
    return watchsync_plex_xml_to_array($body);   // older/proxied servers answer XML regardless of Accept
}
function watchsync_plex_login_or_create(array $acct): array {
    $d = watchsync_db();
    $pid = (string)$acct['id'];
    $s = $d->prepare('SELECT * FROM users WHERE plex_id=?');
    $s->execute([$pid]);
    if ($u = $s->fetch(PDO::FETCH_ASSOC)) {
        $d->prepare('UPDATE users SET plex_token=?, plex_username=? WHERE id=?')
          ->execute([$acct['token'], $acct['username'], (int)$u['id']]);
        return $u;
    }
    $name = preg_replace('/[^\w .\-]/u', '', (string)($acct['username'] ?: ''));
    if ($name === '' || mb_strlen($name) < 2) $name = 'plex' . $pid;
    $name = mb_substr($name, 0, 24);
    $base = $name; $i = 1;
    while (true) {
        $s = $d->prepare('SELECT 1 FROM users WHERE name=?');
        $s->execute([$name]);
        if (!$s->fetchColumn()) break;
        $suffix = (string)(++$i);
        $name = mb_substr($base, 0, 24 - strlen($suffix)) . $suffix;
    }
    $d->prepare('INSERT INTO users (name, pass, plex_id, plex_token, plex_username) VALUES (?,?,?,?,?)')
      ->execute([$name, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                 $pid, $acct['token'], $acct['username']]);
    return watchsync_user_row((int)$d->lastInsertId());
}
function watchsync_plex_probe(string $uri, string $token): string {   // 'ok' | 'denied' | 'unreachable'
    [$st] = watchsync_plex_http_raw($uri . '/identity', 'GET', null, 6);
    if ($st === 0) return 'unreachable';
    [$st2] = watchsync_plex_http_raw($uri . '/', 'GET', $token, 6);   // root requires auth, unlike /identity
    return ($st2 >= 200 && $st2 < 300) ? 'ok' : 'denied';
}
/* The older v1 resources endpoint reliably carries per-server accessToken attributes
   that v2 sometimes omits. Match the server by its machine/client identifier. */
function watchsync_plex_v1_access_token(array $user, string $machine): ?string {
    if ($machine === '') return null;
    [$st, $body] = watchsync_plex_http_raw('https://plex.tv/api/resources?includeHttps=1', 'GET', $user['plex_token'], 8);
    if ($st < 200 || $st >= 300 || strpos(ltrim($body), '<') !== 0) return null;
    $xml = @simplexml_load_string($body);
    if (!$xml) return null;
    foreach ($xml->children() as $dev) {
        $a = $dev->attributes();
        if ((string)($a['clientIdentifier'] ?? '') === $machine && !empty($a['accessToken'])) {
            return (string)$a['accessToken'];
        }
    }
    return null;
}
/* Resolve AND live-test a working server address + the right token for it.
   Shared (non-owner) accounts need the per-server accessToken from the resources
   list — their plain account token gets 401 from the server.
   Returns [uri|null, serverToken|null, error|null]. */
function watchsync_plex_connect(array $user): array {
    if (empty($user['plex_token'])) return [null, null, 'Plex is not connected.'];
    $cached = (string)($user['plex_server_uri'] ?? '');
    $ctok = (string)($user['plex_server_token'] ?? '');
    if ($ctok === '') $ctok = (string)$user['plex_token'];
    if ($cached !== '' && watchsync_plex_probe($cached, $ctok) === 'ok') {
        if (empty($user['plex_machine_id'])) {
            $ident = watchsync_plex_http($cached . '/identity', 'GET', null, 6);
            $mach = (string)($ident['MediaContainer']['machineIdentifier'] ?? '');
            if ($mach !== '') watchsync_db()->prepare('UPDATE users SET plex_machine_id=? WHERE id=?')
                ->execute([$mach, (int)$user['id']]);
        }
        return [$cached, $ctok, null];
    }
    // cache miss, unreachable, or rotated access token — re-resolve from plex.tv
    $d = watchsync_plex_http('https://plex.tv/api/v2/resources?includeHttps=1&includeRelay=1', 'GET', $user['plex_token']);
    if (!is_array($d)) return [null, null, 'Could not reach plex.tv with your token — try disconnecting and reconnecting Plex.'];
    $tried = 0; $foundServer = false; $denied = false;
    foreach ($d as $res) {
        if (strpos((string)($res['provides'] ?? ''), 'server') === false) continue;
        $foundServer = true;
        $tokens = [];
        if (!empty($res['accessToken'])) $tokens[] = (string)$res['accessToken'];
        $v1 = watchsync_plex_v1_access_token($user, (string)($res['clientIdentifier'] ?? ''));
        if ($v1 !== null && !in_array($v1, $tokens, true)) $tokens[] = $v1;
        if (!in_array((string)$user['plex_token'], $tokens, true)) $tokens[] = (string)$user['plex_token'];
        $remote = []; $local = []; $relay = [];
        foreach ($res['connections'] ?? [] as $c) {
            if (empty($c['uri'])) continue;
            if (!empty($c['relay'])) $relay[] = $c['uri'];
            elseif (!empty($c['local'])) $local[] = $c['uri'];
            else $remote[] = $c['uri'];
        }
        foreach (array_merge($remote, $local, $relay) as $uri) {
            $tried++;
            $reachable = false;
            foreach ($tokens as $tk) {
                $probe = watchsync_plex_probe($uri, $tk);
                if ($probe === 'unreachable') break;   // no point trying other tokens on a dead address
                $reachable = true;
                if ($probe === 'ok') {
                    $ident = watchsync_plex_http($uri . '/identity', 'GET', null, 6);
                    $mach = (string)($ident['MediaContainer']['machineIdentifier'] ?? '');
                    watchsync_db()->prepare('UPDATE users SET plex_server_uri=?, plex_server_token=?, plex_machine_id=? WHERE id=?')
                        ->execute([$uri, $tk, $mach !== '' ? $mach : null, (int)$user['id']]);
                    return [$uri, $tk, null];
                }
            }
            if ($reachable) $denied = true;
        }
    }
    if (!$foundServer) return [null, null, 'Your Plex account has no server shared with it.'];
    if ($denied) return [null, null, 'Your Plex server rejected even its own access token for you — disconnect and reconnect Plex on the You tab.'];
    return [null, null, 'Found your Plex server but this website could not reach any of its ' . $tried
        . ' addresses. Check that Remote Access is enabled in the server settings.'];
}
function watchsync_plex_candidates(array $user, string $uri, string $q, string $kind): array {
    if ($q === '') return [];
    $type = $kind === 'movie' ? 1 : 2;
    $want = $kind === 'movie' ? 'movie' : 'show';
    $items = [];
    $d = watchsync_plex_http($uri . '/library/all?title=' . rawurlencode($q) . '&type=' . $type, 'GET', $user['plex_token']);
    foreach ($d['MediaContainer']['Metadata'] ?? [] as $m) $items[] = $m;
    if (!$items) {
        $d = watchsync_plex_http($uri . '/search?query=' . rawurlencode($q), 'GET', $user['plex_token']);
        foreach ($d['MediaContainer']['Metadata'] ?? [] as $m)
            if (($m['type'] ?? '') === $want) $items[] = $m;
    }
    $out = [];
    foreach ($items as $m) {
        if (empty($m['ratingKey'])) continue;
        $out[(string)$m['ratingKey']] = ['ratingKey' => (string)$m['ratingKey'],
            'title' => $m['title'] ?? '?', 'year' => isset($m['year']) ? (string)$m['year'] : null];
    }
    return array_values($out);
}
function watchsync_plex_find_show(array $user, string $uri, array $show): array {
    $title = (string)$show['title'];
    $cands = watchsync_plex_candidates($user, $uri, $title, $show['kind']);
    if (!$cands && strpos($title, ':') !== false) {   // "Monarch: Legacy of Monsters" -> "Monarch"
        $cands = watchsync_plex_candidates($user, $uri, trim(explode(':', $title, 2)[0]), $show['kind']);
    }
    $cands = array_slice($cands, 0, 8);
    $match = null;
    foreach ($cands as $c) {
        if (mb_strtolower($c['title']) === mb_strtolower($title)) {
            if ($match !== null) { $match = null; break; }  // ambiguous
            $match = $c['ratingKey'];
        }
    }
    if ($match === null && count($cands) === 1) $match = $cands[0]['ratingKey'];
    return ['match' => $match, 'candidates' => $cands];
}
function watchsync_plex_show_positions(array $user, string $uri, string $rk, int $curS, int $curE): ?array {
    $d = watchsync_plex_http($uri . '/library/metadata/' . rawurlencode($rk) . '/allLeaves', 'GET', $user['plex_token']);
    if (!isset($d['MediaContainer'])) return null;
    $far = null; $curTitle = null; $map = [];
    foreach ($d['MediaContainer']['Metadata'] ?? [] as $e) {
        $se = (int)($e['parentIndex'] ?? 0); $no = (int)($e['index'] ?? 0);
        if ($se > 0 && $no > 0) $map[$se] = max($map[$se] ?? 0, $no);
        if ($se === $curS && $no === $curE) $curTitle = $e['title'] ?? null;
        if (!empty($e['viewCount']) && $se > 0) {
            if (!$far || $se > $far['season'] || ($se === $far['season'] && $no > $far['episode']))
                $far = ['season' => $se, 'episode' => $no, 'title' => $e['title'] ?? ''];
        }
    }
    return ['far' => $far, 'current_title' => $curTitle, 'seasons' => $map];
}
/* If the key points at an episode or season, climb to the show it belongs to. */
function watchsync_plex_show_key(array $user, string $uri, string $key): string {
    $d = watchsync_plex_http($uri . '/library/metadata/' . rawurlencode($key), 'GET', $user['plex_token'], 8);
    $m = $d['MediaContainer']['Metadata'][0] ?? null;
    if (!$m) return $key;
    $type = $m['type'] ?? '';
    if ($type === 'show' || $type === 'movie') return $key;
    $gk = (string)($m['grandparentRatingKey'] ?? '');
    if ($gk === '') {
        foreach (['grandparentKey', 'parentKey'] as $kk) {
            if (!empty($m[$kk]) && preg_match('~/library/metadata/(\d+)~', (string)$m[$kk], $mm)) { $gk = $mm[1]; break; }
        }
    }
    return $gk !== '' ? $gk : $key;
}
/* Fetch positions; if the stored key yields nothing, try correcting it to the show key.
   Returns [key, positions]; calls $onFix(newKey) when it repaired a stale key. */
function watchsync_plex_positions_healed(array $user, string $uri, string $key, int $curS, int $curE, ?callable $onFix = null): array {
    $pos = watchsync_plex_show_positions($user, $uri, $key, $curS, $curE);
    if ($pos === null || (empty($pos['far']) && empty($pos['seasons']))) {
        $fixed = watchsync_plex_show_key($user, $uri, $key);
        if ($fixed !== $key) {
            $p2 = watchsync_plex_show_positions($user, $uri, $fixed, $curS, $curE);
            if ($p2 !== null && (!empty($p2['far']) || !empty($p2['seasons']))) {
                if ($onFix) $onFix($fixed);
                return [$fixed, $p2];
            }
        }
    }
    return [$key, $pos];
}
/* Merge Plex's structure into what we already know (keep the larger episode count per season). */
function watchsync_merge_seasons(?string $existingJson, array $plexMap): array {
    $ex = $existingJson ? (json_decode($existingJson, true) ?: []) : [];
    foreach ($plexMap as $se => $n) {
        $se = (string)(int)$se;
        $ex[$se] = max((int)($ex[$se] ?? 0), (int)$n);
    }
    uksort($ex, function ($a, $b) { return (int)$a <=> (int)$b; });
    return $ex;
}
function watchsync_save_seasons(int $showId, array $map): void {
    if (!$map) return;
    watchsync_db()->prepare('UPDATE shows SET seasons=?, total_eps=? WHERE id=?')
        ->execute([json_encode((object)$map), array_sum($map), $showId]);
}
function watchsync_plex_movie_watched(array $user, string $uri, string $rk): ?array {
    $d = watchsync_plex_http($uri . '/library/metadata/' . rawurlencode($rk), 'GET', $user['plex_token']);
    $m = $d['MediaContainer']['Metadata'][0] ?? null;
    if (!$m) return null;
    return ['watched' => !empty($m['viewCount']) ? 1 : 0, 'title' => $m['title'] ?? ''];
}
function watchsync_plex_autosync_for(int $uid): int {
    $d = watchsync_db();
    $user = watchsync_user_row($uid);
    if (!$user || empty($user['plex_token'])) return 0;
    [$uri, $stoken, $perr] = watchsync_plex_connect($user);
    if (!$uri) return 0;
    $user['plex_token'] = $stoken;   // PMS calls below use the server-scoped token
    $s = $d->prepare('SELECT p.*, s.kind, s.seasons FROM progress p JOIN shows s ON s.id=p.show_id
                      WHERE p.user_id=? AND p.plex_auto=1 AND p.plex_key IS NOT NULL LIMIT 50');
    $s->execute([$uid]);
    $n = 0;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($p['kind'] === 'movie') {
            $m = watchsync_plex_movie_watched($user, $uri, $p['plex_key']);
            if ($m && !empty($m['watched']) && empty($p['watched'])) {
                $d->prepare('UPDATE progress SET watched=1, last_plex_sync=CURRENT_TIMESTAMP,
                             updated=CURRENT_TIMESTAMP WHERE user_id=? AND show_id=?')
                  ->execute([$uid, (int)$p['show_id']]);
                $n++;
            }
            continue;
        }
        [$hk, $pos] = watchsync_plex_positions_healed($user, $uri, (string)$p['plex_key'], 0, 0,
            function ($fixed) use ($d, $uid, $p) {
                $d->prepare('UPDATE progress SET plex_key=? WHERE user_id=? AND show_id=?')
                  ->execute([$fixed, $uid, (int)$p['show_id']]);
            });
        if ($pos && !empty($pos['seasons'])) {
            watchsync_save_seasons((int)$p['show_id'], watchsync_merge_seasons($p['seasons'] ?? null, $pos['seasons']));
        }
        $far = $pos['far'] ?? null;
        if (!$far) continue;
        // forward only: automation never moves anyone backwards
        if ($far['season'] > (int)$p['season']
            || ($far['season'] === (int)$p['season'] && $far['episode'] > (int)$p['episode'])) {
            $d->prepare('UPDATE progress SET season=?, episode=?, last_plex_sync=CURRENT_TIMESTAMP,
                         updated=CURRENT_TIMESTAMP WHERE user_id=? AND show_id=?')
              ->execute([$far['season'], $far['episode'], $uid, (int)$p['show_id']]);
            $n++;
        }
    }
    return $n;
}
function watchsync_plex_sweep_if_due(): void {
    $d = watchsync_db();
    $last = $d->query("SELECT v FROM meta WHERE k='last_sweep'")->fetchColumn();
    if ($last && strtotime($last) > time() - 86400) return;
    $d->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('last_sweep', datetime('now'))");
    $u = $d->query('SELECT DISTINCT user_id FROM progress WHERE plex_auto=1');
    foreach ($u->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        try { watchsync_plex_autosync_for((int)$uid); } catch (Throwable $e) { /* one bad account never blocks the rest */ }
    }
}

/* ============================== API ================================ */

$api = $_GET['api'] ?? null;
if ($api !== null) {
    $in = watchsync_body();
    watchsync_remember_restore();
    // PHP holds the session file locked for the whole request, so one slow call
    // (a Plex probe) would queue every other call from the same browser behind it.
    // Only these actions write the session; everything else releases it now.
    if (!in_array($api, ['register', 'login', 'logout', 'me', 'boot', 'account_delete',
                         'plex_pin_start', 'plex_pin_resume', 'plex_pin_check'], true)) {
        session_write_close();
    }
    switch ($api) {

    case 'register': {
        $name = trim($in['name'] ?? '');
        $pass = (string)($in['pass'] ?? '');
        if (!preg_match('/^[\w .\-]{2,24}$/u', $name)) watchsync_jerr('Name: 2–24 letters, numbers, spaces.');
        if (strlen($pass) < 4) watchsync_jerr('Password needs at least 4 characters.');
        try {
            $s = watchsync_db()->prepare('INSERT INTO users (name, pass) VALUES (?, ?)');
            $s->execute([$name, password_hash($pass, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) { watchsync_jerr('That name is taken.'); }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)watchsync_db()->lastInsertId();
        $_SESSION['name'] = $name;
        watchsync_remember_issue((int)$_SESSION['uid']);
        watchsync_jout(['ok' => true, 'name' => $name]);
    }

    case 'login': {
        $s = watchsync_db()->prepare('SELECT * FROM users WHERE name=? AND COALESCE(placeholder,0)=0');
        $s->execute([trim($in['name'] ?? '')]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        if (!$u || !password_verify((string)($in['pass'] ?? ''), $u['pass'])) watchsync_jerr('Wrong name or password.', 401);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['name'] = $u['name'];
        watchsync_remember_issue((int)$u['id']);
        watchsync_jout(['ok' => true, 'name' => $u['name']]);
    }

    case 'logout': { watchsync_remember_forget(); session_destroy(); watchsync_jout(['ok' => true]); }

    case 'login_posters': {   // public: recent poster art for the box-office backdrop
        $s = watchsync_db()->query('SELECT s.image FROM shows s JOIN progress p ON p.show_id = s.id
                          WHERE s.image IS NOT NULL
                          GROUP BY s.id ORDER BY MAX(p.updated) DESC LIMIT 14');
        watchsync_jout(['posters' => array_column($s->fetchAll(PDO::FETCH_ASSOC), 'image')]);
    }

    case 'user_search': {
        $u = watchsync_uid();
        $q = trim($in['q'] ?? '');
        if ($q === '') {
            $s = watchsync_db()->prepare('SELECT id, name FROM users WHERE id != ? AND COALESCE(placeholder,0)=0
                                ORDER BY name COLLATE NOCASE LIMIT 50');
            $s->execute([$u]);
        } else {
            $s = watchsync_db()->prepare("SELECT id, name FROM users WHERE id != ? AND COALESCE(placeholder,0)=0 AND name LIKE ? ESCAPE '!'"
                . " ORDER BY name COLLATE NOCASE LIMIT 20");
            $s->execute([$u, '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%']);
        }
        watchsync_jout(['users' => $s->fetchAll(PDO::FETCH_ASSOC)]);
    }

    case 'me': {
        $pend = !empty($_SESSION['plex_pin'])
             && (time() - (int)($_SESSION['plex_pin_at'] ?? 0)) < 1800;
        if (empty($_SESSION['uid'])) watchsync_jout(['user' => null, 'plex_pending' => $pend]);
        $u = watchsync_user_row((int)$_SESSION['uid']);
        if (!$u) { session_destroy(); watchsync_jout(['user' => null]); }
        watchsync_jout(['user' => watchsync_me_payload($u)]);
    }

    case 'boot': {   // first paint in one round trip: me + reel + rooms (each boots WordPress)
        $pend = !empty($_SESSION['plex_pin'])
             && (time() - (int)($_SESSION['plex_pin_at'] ?? 0)) < 1800;
        if (empty($_SESSION['uid'])) watchsync_jout(['user' => null, 'plex_pending' => $pend]);
        $u = watchsync_user_row((int)$_SESSION['uid']);
        if (!$u) { session_destroy(); watchsync_jout(['user' => null]); }
        session_write_close();
        $uid = (int)$u['id'];
        watchsync_jout(['user' => watchsync_me_payload($u),
                        'shows' => watchsync_my_shows($uid), 'groups' => watchsync_groups($uid)]);
    }

    case 'plex_pin_start': {   // public — begins the Plex sign-in / link flow
        $d = watchsync_plex_http('https://plex.tv/api/v2/pins?strong=true', 'POST');
        if (empty($d['id']) || empty($d['code'])) watchsync_jerr('Could not reach Plex — try again in a moment.', 502);
        $_SESSION['plex_pin'] = (int)$d['id'];
        $_SESSION['plex_pin_link'] = !empty($in['link']) ? 1 : 0;
        $_SESSION['plex_pin_at'] = time();
        $auth = 'https://app.plex.tv/auth#?clientID=' . rawurlencode(watchsync_plex_cid())
              . '&code=' . rawurlencode($d['code'])
              . '&context%5Bdevice%5D%5Bproduct%5D=' . rawurlencode('Nighthawk Watch Sync');
        // forwardUrl brings the SAME tab back here — in-app browsers (Discord, etc.)
        // close popups aggressively, which would strand the sign-in
        $fwd = trim((string)($in['return_url'] ?? ''));
        if ($fwd !== '' && preg_match('~^https?://~', $fwd)) {
            $auth .= '&forwardUrl=' . rawurlencode($fwd);
        }
        watchsync_jout(['pin_id' => (int)$d['id'], 'auth_url' => $auth]);
    }

    case 'plex_pin_resume': {   // finish a same-tab sign-in after Plex forwards back
        $pid = (int)($_SESSION['plex_pin'] ?? 0);
        if (!$pid || (time() - (int)($_SESSION['plex_pin_at'] ?? 0)) > 1800) watchsync_jerr('That sign-in expired — try again.', 400);
        $in['link'] = !empty($_SESSION['plex_pin_link']);
        $d = watchsync_plex_http('https://plex.tv/api/v2/pins/' . $pid, 'GET');
        if (!is_array($d)) watchsync_jerr('Could not reach Plex — try again.', 502);
        // keep the pin alive until it actually succeeds, so a retry can finish it
        if (empty($d['authToken'])) watchsync_jout(['pending' => true]);
        $_SESSION['plex_pin'] = 0;
        $token = $d['authToken'];
        $acct = watchsync_plex_http('https://plex.tv/api/v2/user', 'GET', $token);
        if (empty($acct['id'])) watchsync_jerr('Plex sign-in failed — try again.', 502);
        if (!empty($in['link']) && !empty($_SESSION['uid'])) {
            $s = watchsync_db()->prepare('SELECT id FROM users WHERE plex_id=? AND id != ?');
            $s->execute([(string)$acct['id'], (int)$_SESSION['uid']]);
            if ($s->fetchColumn()) watchsync_jerr('That Plex account is already linked to another member.');
            watchsync_db()->prepare('UPDATE users SET plex_id=?, plex_token=?, plex_username=?, plex_server_uri=NULL, plex_server_token=NULL, plex_machine_id=NULL WHERE id=?')
                ->execute([(string)$acct['id'], $token, (string)($acct['username'] ?? ''), (int)$_SESSION['uid']]);
            watchsync_jout(['ok' => true, 'linked' => true, 'plex_username' => $acct['username'] ?? '']);
        }
        $u = watchsync_plex_login_or_create(['id' => $acct['id'], 'username' => (string)($acct['username'] ?? ''), 'token' => $token]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['name'] = $u['name'];
        watchsync_remember_issue((int)$u['id']);
        watchsync_jout(['ok' => true, 'name' => $u['name']]);
    }

    case 'plex_pin_check': {   // public — poll until approved; signs in or links
        $pid = (int)($in['pin_id'] ?? 0);
        $d = watchsync_plex_http('https://plex.tv/api/v2/pins/' . $pid, 'GET');
        if (!is_array($d)) watchsync_jerr('Could not reach Plex — try again.', 502);
        if (empty($d['authToken'])) watchsync_jout(['pending' => true]);
        $token = $d['authToken'];
        $acct = watchsync_plex_http('https://plex.tv/api/v2/user', 'GET', $token);
        if (empty($acct['id'])) watchsync_jerr('Plex sign-in failed — try again.', 502);
        if (!empty($in['link']) && !empty($_SESSION['uid'])) {
            $s = watchsync_db()->prepare('SELECT id FROM users WHERE plex_id=? AND id != ?');
            $s->execute([(string)$acct['id'], (int)$_SESSION['uid']]);
            if ($s->fetchColumn()) watchsync_jerr('That Plex account is already linked to another member.');
            watchsync_db()->prepare('UPDATE users SET plex_id=?, plex_token=?, plex_username=?, plex_server_uri=NULL, plex_server_token=NULL, plex_machine_id=NULL WHERE id=?')
                ->execute([(string)$acct['id'], $token, (string)($acct['username'] ?? ''), (int)$_SESSION['uid']]);
            watchsync_jout(['ok' => true, 'linked' => true, 'plex_username' => $acct['username'] ?? '']);
        }
        $u = watchsync_plex_login_or_create(['id' => $acct['id'], 'username' => (string)($acct['username'] ?? ''), 'token' => $token]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['name'] = $u['name'];
        watchsync_remember_issue((int)$u['id']);
        watchsync_jout(['ok' => true, 'name' => $u['name']]);
    }

    case 'plex_disconnect': {
        $u = watchsync_uid();
        watchsync_db()->prepare('UPDATE users SET plex_id=NULL, plex_token=NULL, plex_username=NULL, plex_server_uri=NULL, plex_server_token=NULL, plex_machine_id=NULL WHERE id=?')
            ->execute([$u]);
        watchsync_db()->prepare('UPDATE progress SET plex_auto=0 WHERE user_id=?')->execute([$u]);
        watchsync_jout(['ok' => true]);
    }

    case 'plex_debug': {   // step-by-step connectivity report
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first.');
        $steps = [];
        $r = watchsync_plex_http_raw('https://plex.tv/api/v2/user', 'GET', $user['plex_token'], 8);
        $steps[] = ['step' => 'plex.tv account check', 'status' => $r[0], 'body' => mb_substr($r[1], 0, 160)];
        $rr = watchsync_plex_http('https://plex.tv/api/v2/resources?includeHttps=1&includeRelay=1', 'GET', $user['plex_token']);
        if (is_array($rr)) {
            foreach ($rr as $res) {
                if (strpos((string)($res['provides'] ?? ''), 'server') === false) continue;
                $v1 = watchsync_plex_v1_access_token($user, (string)($res['clientIdentifier'] ?? ''));
                $steps[] = ['step' => 'resource: ' . ($res['name'] ?? '?'), 'status' => 200,
                            'body' => 'owned=' . (!empty($res['owned']) ? 'yes' : 'NO')
                                . ' · v2 accessToken ' . (!empty($res['accessToken']) ? 'present' : 'MISSING')
                                . ' · v1 accessToken ' . ($v1 !== null ? 'present' : 'MISSING')];
            }
        } else {
            $steps[] = ['step' => 'resources list', 'status' => 0, 'body' => 'could not read plex.tv resources'];
        }
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        $steps[] = ['step' => 'server address', 'status' => $uri ? 200 : 0, 'body' => $uri ?: (string)$perr];
        $steps[] = ['step' => 'token type', 'status' => $uri ? 200 : 0,
                    'body' => $stoken && $stoken !== $user['plex_token'] ? 'server-scoped access token' : 'account token'];
        if ($uri) {
            foreach (['/identity', '/', '/library/sections',
                      '/status/sessions/history/all?sort=viewedAt:desc&X-Plex-Container-Size=5'] as $ep) {
                $r = watchsync_plex_http_raw($uri . $ep, 'GET', $stoken, 8);
                $steps[] = ['step' => $ep, 'status' => $r[0],
                            'body' => mb_substr(preg_replace('/\s+/', ' ', $r[1]), 0, 160)];
            }
        }
        watchsync_jout(['steps' => $steps]);
    }

    case 'plex_status': {   // linked? and can we actually reach the server?
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jout(['connected' => false]);
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        watchsync_jout(['connected' => true, 'username' => $user['plex_username'] ?: null,
              'server_ok' => $uri !== null, 'error' => $perr]);
    }

    case 'plex_history': {   // recent watch history — cached 15 min to spare the server
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first.');
        if (empty($in['force'])) {
            $c = watchsync_db()->prepare('SELECT history, fetched FROM plex_cache WHERE user_id=?');
            $c->execute([$u]);
            if ($row = $c->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['fetched']) && strtotime($row['fetched'] . ' UTC') > time() - 900 && !empty($row['history'])) {
                    watchsync_jout(['history' => json_decode($row['history'], true) ?: [], 'cached' => true]);
                }
            }
        }
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        if (!$uri) watchsync_jerr($perr, 502);
        $d = watchsync_plex_http($uri . '/status/sessions/history/all?sort=viewedAt:desc&X-Plex-Container-Size=30',
                       'GET', $stoken);
        if (!isset($d['MediaContainer'])) watchsync_jerr('Reached your Plex server but the history query failed — your token may lack access.', 502);
        $rows = [];
        foreach ($d['MediaContainer']['Metadata'] ?? [] as $m) {
            $rows[] = ['type' => $m['type'] ?? '',
                       'show' => $m['grandparentTitle'] ?? null,
                       'season' => isset($m['parentIndex']) ? (int)$m['parentIndex'] : null,
                       'episode' => isset($m['index']) ? (int)$m['index'] : null,
                       'title' => $m['title'] ?? '',
                       'key' => (function ($m) {
                           $gk = (string)($m['grandparentRatingKey'] ?? '');
                           if ($gk === '' && !empty($m['grandparentKey'])
                               && preg_match('~/library/metadata/(\d+)~', (string)$m['grandparentKey'], $mm)) $gk = $mm[1];
                           return $gk !== '' ? $gk : (string)($m['ratingKey'] ?? '');
                       })($m),
                       'viewedAt' => isset($m['viewedAt']) ? (int)$m['viewedAt'] : null];
        }
        watchsync_db()->prepare("INSERT OR REPLACE INTO plex_cache (user_id, history, fetched) VALUES (?, ?, datetime('now'))")
            ->execute([$u, json_encode($rows)]);
        watchsync_jout(['history' => $rows, 'cached' => false]);
    }

    case 'plex_history_track': {   // track a title straight off your watch history
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first.');
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        if (!$uri) watchsync_jerr($perr, 502);
        $user['plex_token'] = $stoken;
        $key = trim((string)($in['key'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));
        $kind = ($in['kind'] ?? '') === 'movie' ? 'movie' : 'tv';
        if ($key === '' || $title === '') watchsync_jerr('Missing show info.');
        if ($kind !== 'movie') $key = watchsync_plex_show_key($user, $uri, $key);   // never store an episode's id as the show
        // try external sources first so the card gets a poster; fall back to a Plex-sourced entry
        $sh = null;
        foreach (watchsync_do_search($title, $kind) as $cand) {
            if (mb_strtolower($cand['title']) === mb_strtolower($title)) { $sh = $cand; break; }
        }
        if ($sh) { $sh['kind'] = $kind; $sid = watchsync_upsert_show($sh); }
        else {
            $sid = watchsync_upsert_show(['source' => 'plex', 'source_id' => $key, 'kind' => $kind,
                                'title' => $title, 'image' => null, 'year' => null]);
        }
        watchsync_db()->prepare('INSERT OR IGNORE INTO progress (user_id, show_id) VALUES (?,?)')->execute([$u, $sid]);
        if ($kind === 'movie') {
            watchsync_db()->prepare('UPDATE progress SET watched=1, plex_key=?, last_plex_sync=CURRENT_TIMESTAMP,
                           updated=CURRENT_TIMESTAMP WHERE user_id=? AND show_id=?')
                ->execute([$key, $u, $sid]);
        } else {
            $pos = watchsync_plex_show_positions($user, $uri, $key, 0, 0);
            $cur = watchsync_db()->prepare('SELECT seasons FROM shows WHERE id=?');
            $cur->execute([$sid]);
            $curSeasons = $cur->fetchColumn() ?: null;
            if ($pos && !empty($pos['seasons'])) watchsync_save_seasons($sid, watchsync_merge_seasons($curSeasons, $pos['seasons']));
            $far = $pos['far'] ?? null;
            if ($far) {
                watchsync_db()->prepare('UPDATE progress SET season=?, episode=?, plex_key=?, last_plex_sync=CURRENT_TIMESTAMP,
                               updated=CURRENT_TIMESTAMP WHERE user_id=? AND show_id=?')
                    ->execute([$far['season'], $far['episode'], $key, $u, $sid]);
            } else {
                watchsync_db()->prepare('UPDATE progress SET plex_key=? WHERE user_id=? AND show_id=?')
                    ->execute([$key, $u, $sid]);
            }
        }
        watchsync_jout(['ok' => true, 'show_id' => $sid]);
    }

    case 'plex_search': {   // manual library search for the match picker
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first — see the You tab.');
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        if (!$uri) watchsync_jerr($perr, 502);
        $user['plex_token'] = $stoken;   // downstream PMS calls use the server-scoped token
        $kind = in_array(($in['kind'] ?? ''), ['tv', 'anime', 'movie'], true) ? $in['kind'] : 'tv';
        watchsync_jout(['candidates' => array_slice(
            watchsync_plex_candidates($user, $uri, trim((string)($in['q'] ?? '')), $kind), 0, 10)]);
    }

    case 'plex_sync_preview': {
        $u = watchsync_uid();
        $sid = (int)($in['show_id'] ?? 0);
        $s = watchsync_db()->prepare('SELECT p.*, s.kind, s.title, s.seasons FROM progress p JOIN shows s ON s.id=p.show_id
                            WHERE p.user_id=? AND p.show_id=?');
        $s->execute([$u, $sid]);
        $p = $s->fetch(PDO::FETCH_ASSOC);
        if (!$p) watchsync_jerr('Not on your reel.');
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first — see the You tab.');
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        if (!$uri) watchsync_jerr($perr, 502);
        $user['plex_token'] = $stoken;   // downstream PMS calls use the server-scoped token
        $key = trim((string)($in['plex_key'] ?? ''));
        if ($key === '') $key = (string)($p['plex_key'] ?? '');
        $cands = [];
        if ($key === '') {
            $f = watchsync_plex_find_show($user, $uri, $p);
            $key = (string)($f['match'] ?? '');
            $cands = $f['candidates'];
            if ($key === '') watchsync_jout(['matched' => false, 'candidates' => $cands]);
        }
        if ($p['kind'] === 'movie') {
            $m = watchsync_plex_movie_watched($user, $uri, $key);
            if (!$m) {
                $f = watchsync_plex_find_show($user, $uri, $p);
                watchsync_jout(['matched' => false, 'candidates' => $f['candidates']]);
            }
            watchsync_jout(['matched' => true, 'plex_key' => $key, 'kind' => 'movie',
                  'current' => ['watched' => (int)$p['watched']],
                  'plex' => ['watched' => $m['watched'], 'title' => $m['title']]]);
        }
        [$key, $pos] = watchsync_plex_positions_healed($user, $uri, $key, (int)$p['season'], (int)$p['episode'],
            function ($fixed) use ($u, $sid) {
                watchsync_db()->prepare('UPDATE progress SET plex_key=? WHERE user_id=? AND show_id=?')
                    ->execute([$fixed, $u, $sid]);
            });
        if ($pos === null) {
            $f = watchsync_plex_find_show($user, $uri, $p);
            watchsync_jout(['matched' => false, 'candidates' => $f['candidates']]);
        }
        if (!empty($pos['seasons'])) {   // free structure data — save it for everyone
            watchsync_save_seasons((int)$p['show_id'], watchsync_merge_seasons($p['seasons'] ?? null, $pos['seasons']));
        }
        watchsync_jout(['matched' => true, 'plex_key' => $key, 'kind' => $p['kind'],
              'current' => ['season' => (int)$p['season'], 'episode' => (int)$p['episode'],
                            'title' => $pos['current_title']],
              'plex' => $pos['far']]);
    }

    case 'plex_sync_apply': {
        $u = watchsync_uid();
        $key = trim((string)($in['plex_key'] ?? ''));
        if ($key === '') watchsync_jerr('Missing Plex match.');
        watchsync_db()->prepare('UPDATE progress SET season=?, episode=?, watched=?, plex_key=?,
                       last_plex_sync=CURRENT_TIMESTAMP, updated=CURRENT_TIMESTAMP
                       WHERE user_id=? AND show_id=?')
            ->execute([max(1, (int)($in['season'] ?? 1)), max(0, (int)($in['episode'] ?? 0)),
                       !empty($in['watched']) ? 1 : 0, $key, $u, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'plex_refresh_structures': {   // pull season/episode structure from Plex for your reel
        $u = watchsync_uid();
        $user = watchsync_user_row($u);
        if (empty($user['plex_token'])) watchsync_jerr('Connect Plex first — see the You tab.');
        [$uri, $stoken, $perr] = watchsync_plex_connect($user);
        if (!$uri) watchsync_jerr($perr, 502);
        $user['plex_token'] = $stoken;
        $s = watchsync_db()->prepare("SELECT p.show_id, p.plex_key, s.title, s.kind, s.seasons
                            FROM progress p JOIN shows s ON s.id=p.show_id
                            WHERE p.user_id=? AND s.kind != 'movie' LIMIT 25");
        $s->execute([$u]);
        $updated = 0; $matched = 0; $missed = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)($row['plex_key'] ?? '');
            if ($key === '') {
                $f = watchsync_plex_find_show($user, $uri, $row);
                $key = (string)($f['match'] ?? '');
                if ($key === '') { $missed[] = $row['title']; continue; }
                watchsync_db()->prepare('UPDATE progress SET plex_key=? WHERE user_id=? AND show_id=?')
                    ->execute([$key, $u, (int)$row['show_id']]);
                $matched++;
            }
            [$key, $pos] = watchsync_plex_positions_healed($user, $uri, $key, 0, 0,
                function ($fixed) use ($u, $row) {
                    watchsync_db()->prepare('UPDATE progress SET plex_key=? WHERE user_id=? AND show_id=?')
                        ->execute([$fixed, $u, (int)$row['show_id']]);
                });
            if ($pos && !empty($pos['seasons'])) {
                watchsync_save_seasons((int)$row['show_id'], watchsync_merge_seasons($row['seasons'], $pos['seasons']));
                $updated++;
            }
        }
        watchsync_jout(['ok' => true, 'updated' => $updated, 'matched' => $matched, 'missed' => $missed]);
    }

    case 'plex_auto_set': {
        $u = watchsync_uid();
        watchsync_db()->prepare('UPDATE progress SET plex_auto=? WHERE user_id=? AND show_id=?')
            ->execute([!empty($in['on']) ? 1 : 0, $u, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'plex_autosync': {   // runs on sign-in; piggybacks the daily all-user sweep
        $u = watchsync_uid();
        $n = 0;
        // every page load asks; Plex is only actually polled once per 10 minutes per person
        $k = 'autosync_' . $u;
        $s = watchsync_db()->prepare('SELECT v FROM meta WHERE k=?');
        $s->execute([$k]);
        if ((int)$s->fetchColumn() > time() - 600) watchsync_jout(['ok' => true, 'updated' => 0, 'skipped' => true]);
        watchsync_db()->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)')->execute([$k, (string)time()]);
        try { $n = watchsync_plex_autosync_for($u); } catch (Throwable $e) { /* non-fatal */ }
        try { watchsync_plex_sweep_if_due(); } catch (Throwable $e) { /* non-fatal */ }
        watchsync_jout(['ok' => true, 'updated' => $n]);
    }

    case 'progress_status': {
        $u = watchsync_uid();
        $st = (string)($in['status'] ?? '');
        if (!in_array($st, ['watching', 'watched', 'stalled'], true)) watchsync_jerr('Bad status.');
        watchsync_db()->prepare('UPDATE progress SET status=?, updated=CURRENT_TIMESTAMP WHERE user_id=? AND show_id=?')
            ->execute([$st, $u, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'account_delete': {
        $u = watchsync_uid();
        if (mb_strtolower(trim((string)($in['confirm_name'] ?? ''))) !== mb_strtolower($_SESSION['name']))
            watchsync_jerr('Type your exact name to confirm.');
        $d = watchsync_db();
        $s = $d->prepare('SELECT group_id FROM members WHERE user_id=?');
        $s->execute([$u]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $gid) {
            $gid = (int)$gid;
            $d->prepare('DELETE FROM members WHERE group_id=? AND user_id=?')->execute([$gid, $u]);
            $g = $d->prepare('SELECT is_direct, created_by FROM groups_ WHERE id=?');
            $g->execute([$gid]);
            $row = $g->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $c = $d->prepare('SELECT COUNT(*) FROM members WHERE group_id=?');
            $c->execute([$gid]);
            $left = (int)$c->fetchColumn();
            if ($left === 0 || (!empty($row['is_direct']) && $left < 2)) {
                $d->prepare('DELETE FROM members WHERE group_id=?')->execute([$gid]);
                $d->prepare('DELETE FROM groups_ WHERE id=?')->execute([$gid]);
            } elseif ((int)$row['created_by'] === $u) {
                $d->prepare('UPDATE groups_ SET created_by=(SELECT MIN(user_id) FROM members WHERE group_id=?) WHERE id=?')
                  ->execute([$gid, $gid]);
            }
        }
        $d->prepare('DELETE FROM progress WHERE user_id=?')->execute([$u]);
        $d->prepare('DELETE FROM auth_tokens WHERE user_id=?')->execute([$u]);
        $d->prepare('DELETE FROM users WHERE id=?')->execute([$u]);
        watchsync_prune_placeholders();
        watchsync_remember_forget();
        session_destroy();
        watchsync_jout(['ok' => true]);
    }

    case 'search': {
        watchsync_uid();
        watchsync_jout(['results' => watchsync_do_search((string)($in['q'] ?? ''), (string)($in['kind'] ?? 'tv')),
              'movie_key' => TMDB_API_KEY !== '']);
    }

    case 'track': {
        $u = watchsync_uid(); $sh = $in['show'] ?? [];
        foreach (['source','source_id','kind','title'] as $k) if (empty($sh[$k])) watchsync_jerr('Bad show data.');
        if (!in_array($sh['kind'], ['tv','anime','movie'], true)) watchsync_jerr('Bad kind.');
        $sid = watchsync_upsert_show($sh);
        watchsync_db()->prepare('INSERT OR IGNORE INTO progress (user_id, show_id) VALUES (?,?)')->execute([$u, $sid]);
        watchsync_jout(['ok' => true, 'show_id' => $sid]);
    }

    case 'track_existing': {   // start tracking a title already in the room's programme
        $u = watchsync_uid(); $sid = (int)($in['show_id'] ?? 0);
        $s = watchsync_db()->prepare('SELECT id FROM shows WHERE id=?');
        $s->execute([$sid]);
        if (!$s->fetchColumn()) watchsync_jerr('Unknown title.');
        watchsync_db()->prepare('INSERT OR IGNORE INTO progress (user_id, show_id) VALUES (?,?)')->execute([$u, $sid]);
        watchsync_jout(['ok' => true]);
    }

    case 'room_show_add': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        if (!empty($in['show_id'])) {
            $sid = (int)$in['show_id'];
            $s = watchsync_db()->prepare('SELECT id FROM shows WHERE id=?');
            $s->execute([$sid]);
            if (!$s->fetchColumn()) watchsync_jerr('Unknown title.');
        } else {
            $sh = $in['show'] ?? [];
            foreach (['source','source_id','kind','title'] as $k) if (empty($sh[$k])) watchsync_jerr('Bad show data.');
            if (!in_array($sh['kind'], ['tv','anime','movie'], true)) watchsync_jerr('Bad kind.');
            $sid = watchsync_upsert_show($sh);
        }
        watchsync_db()->prepare('INSERT OR IGNORE INTO room_shows (group_id, show_id, added_by, sort_order)
                       VALUES (?,?,?, (SELECT COALESCE(MAX(sort_order),0)+1 FROM room_shows WHERE group_id=?))')
            ->execute([$gid, $sid, $u, $gid]);
        watchsync_jout(['ok' => true, 'show_id' => $sid]);
    }

    case 'room_set_progress': {   // any member moves everyone (or one person) to a position
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $sid = (int)($in['show_id'] ?? 0);
        $s = watchsync_db()->prepare('SELECT id FROM shows WHERE id=?');
        $s->execute([$sid]);
        if (!$s->fetchColumn()) watchsync_jerr('Unknown title.');
        $season  = max(1, (int)($in['season'] ?? 1));
        $episode = max(0, (int)($in['episode'] ?? 0));
        $watched = !empty($in['watched']) ? 1 : 0;
        $target = $in['user_id'] ?? 'all';
        if ($target === 'all') {
            $s = watchsync_db()->prepare('SELECT user_id FROM members WHERE group_id=?');
            $s->execute([$gid]);
            $targets = array_map('intval', array_column($s->fetchAll(PDO::FETCH_ASSOC), 'user_id'));
        } else {
            $t = (int)$target;
            if (!watchsync_member_of($gid, $t)) watchsync_jerr('They are not in this room.');
            $targets = [$t];
        }
        $ins = watchsync_db()->prepare('INSERT OR IGNORE INTO progress (user_id, show_id) VALUES (?,?)');
        $upd = watchsync_db()->prepare('UPDATE progress SET season=?, episode=?, watched=?, updated=CURRENT_TIMESTAMP
                              WHERE user_id=? AND show_id=?');
        foreach ($targets as $t) {
            $ins->execute([$t, $sid]);
            $upd->execute([$season, $episode, $watched, $t, $sid]);
        }
        watchsync_jout(['ok' => true]);
    }

    case 'room_reorder': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $order = $in['order'] ?? [];
        if (!is_array($order)) watchsync_jerr('Bad order.');
        $s = watchsync_db()->prepare('UPDATE room_shows SET sort_order=? WHERE group_id=? AND show_id=?');
        foreach (array_values($order) as $i => $sid) $s->execute([$i + 1, $gid, (int)$sid]);
        watchsync_jout(['ok' => true]);
    }

    case 'room_show_remove': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        watchsync_db()->prepare('DELETE FROM room_shows WHERE group_id=? AND show_id=?')
            ->execute([$gid, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'untrack': {
        $u = watchsync_uid();
        $s = watchsync_db()->prepare('DELETE FROM progress WHERE user_id=? AND show_id=?');
        $s->execute([$u, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'progress': {
        $u = watchsync_uid();
        $s = watchsync_db()->prepare('UPDATE progress SET season=?, episode=?, watched=?, updated=CURRENT_TIMESTAMP
                            WHERE user_id=? AND show_id=?');
        $s->execute([max(1, (int)($in['season'] ?? 1)), max(0, (int)($in['episode'] ?? 0)),
                     !empty($in['watched']) ? 1 : 0, $u, (int)($in['show_id'] ?? 0)]);
        watchsync_jout(['ok' => true]);
    }

    case 'my_shows': { watchsync_jout(['shows' => watchsync_my_shows(watchsync_uid())]); }

    case 'group_create': {
        $u = watchsync_uid();
        $name = trim($in['name'] ?? '');
        if ($name === '' || mb_strlen($name) > 40) watchsync_jerr('Room name: 1–40 characters.');
        $d = watchsync_db();
        $s = $d->prepare('INSERT INTO groups_ (name, code, is_direct, created_by) VALUES (?,?,0,?)');
        $s->execute([$name, watchsync_invite_code(), $u]);
        $gid = (int)$d->lastInsertId();
        $d->prepare('INSERT INTO members (group_id, user_id) VALUES (?,?)')->execute([$gid, $u]);
        watchsync_jout(['ok' => true, 'group_id' => $gid]);
    }

    case 'direct_create': {
        $u = watchsync_uid();
        $s = watchsync_db()->prepare('SELECT id, name FROM users WHERE name=? AND COALESCE(placeholder,0)=0');
        $s->execute([trim($in['username'] ?? '')]);
        $other = $s->fetch(PDO::FETCH_ASSOC);
        if (!$other) watchsync_jerr('No one by that name here yet.');
        if ((int)$other['id'] === $u) watchsync_jerr("That's you.");
        // reuse an existing direct share between the two, if any
        $s = watchsync_db()->prepare('SELECT g.id FROM groups_ g
                            JOIN members a ON a.group_id=g.id AND a.user_id=?
                            JOIN members b ON b.group_id=g.id AND b.user_id=?
                            WHERE g.is_direct=1');
        $s->execute([$u, (int)$other['id']]);
        if ($gid = $s->fetchColumn()) watchsync_jout(['ok' => true, 'group_id' => (int)$gid, 'existing' => true]);
        $d = watchsync_db();
        $name = $_SESSION['name'] . ' & ' . $other['name'];
        $s = $d->prepare('INSERT INTO groups_ (name, code, is_direct, created_by) VALUES (?,?,1,?)');
        $s->execute([$name, watchsync_invite_code(), $u]);
        $gid = (int)$d->lastInsertId();
        $m = $d->prepare('INSERT INTO members (group_id, user_id) VALUES (?,?)');
        $m->execute([$gid, $u]);
        $m->execute([$gid, (int)$other['id']]);
        watchsync_jout(['ok' => true, 'group_id' => $gid]);
    }

    case 'group_join': {
        $u = watchsync_uid();
        $s = watchsync_db()->prepare('SELECT id, is_direct FROM groups_ WHERE code=?');
        $s->execute([strtoupper(trim($in['code'] ?? ''))]);
        $g = $s->fetch(PDO::FETCH_ASSOC);
        if (!$g) watchsync_jerr('No room with that code.');
        if ($g['is_direct']) watchsync_jerr('That is a private one-to-one share.');
        watchsync_db()->prepare('INSERT OR IGNORE INTO members (group_id, user_id) VALUES (?,?)')
            ->execute([(int)$g['id'], $u]);
        watchsync_jout(['ok' => true, 'group_id' => (int)$g['id']]);
    }

    case 'group_add': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $s = watchsync_db()->prepare('SELECT is_direct FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        if ($s->fetchColumn()) watchsync_jerr('One-to-one shares stay one-to-one.');
        $s = watchsync_db()->prepare('SELECT id FROM users WHERE name=? AND COALESCE(placeholder,0)=0');
        $s->execute([trim($in['username'] ?? '')]);
        $oid = $s->fetchColumn();
        if (!$oid) watchsync_jerr('No one by that name here yet.');
        watchsync_db()->prepare('INSERT OR IGNORE INTO members (group_id, user_id) VALUES (?,?)')
            ->execute([$gid, (int)$oid]);
        watchsync_jout(['ok' => true]);
    }

    case 'group_remove': {   // remove someone (creator) or leave (self)
        $u = watchsync_uid();
        $gid = (int)($in['group_id'] ?? 0);
        $target = (int)($in['user_id'] ?? 0);
        $s = watchsync_db()->prepare('SELECT created_by, is_direct FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        $g = $s->fetch(PDO::FETCH_ASSOC);
        if (!$g || !watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        if ($target !== $u && (int)$g['created_by'] !== $u) {
            // whoever added a placeholder can also take it back out
            $s = watchsync_db()->prepare('SELECT ph_owner FROM users WHERE id=? AND placeholder=1');
            $s->execute([$target]);
            if ((int)$s->fetchColumn() !== $u) watchsync_jerr('Only the room creator can remove others.', 403);
        }
        watchsync_db()->prepare('DELETE FROM members WHERE group_id=? AND user_id=?')->execute([$gid, $target]);
        // dissolve empty rooms and broken direct shares
        $s = watchsync_db()->prepare('SELECT COUNT(*) FROM members WHERE group_id=?');
        $s->execute([$gid]);
        $left = (int)$s->fetchColumn();
        if ($left === 0 || ($g['is_direct'] && $left < 2)) {
            watchsync_db()->prepare('DELETE FROM members WHERE group_id=?')->execute([$gid]);
            watchsync_db()->prepare('DELETE FROM groups_ WHERE id=?')->execute([$gid]);
        }
        watchsync_prune_placeholders();
        watchsync_jout(['ok' => true]);
    }

    case 'placeholder_add': {   // a seat for someone without an account, managed by the room
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $d = watchsync_db();
        $s = $d->prepare('SELECT is_direct FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        if ($s->fetchColumn()) watchsync_jerr('One-to-one shares stay one-to-one.');
        $name = trim($in['name'] ?? '');
        if (!preg_match('/^[\w .\-]{2,24}$/u', $name)) watchsync_jerr('Name: 2–24 letters, numbers, spaces.');
        $s = $d->prepare('SELECT COUNT(*), SUM(u.ph_name = ? COLLATE NOCASE) FROM members m JOIN users u ON u.id=m.user_id
                          WHERE m.group_id=? AND u.placeholder=1');
        $s->execute([$name, $gid]);
        [$count, $dupe] = $s->fetch(PDO::FETCH_NUM);
        if ((int)$dupe) watchsync_jerr('There is already a placeholder called that in this room.');
        if ((int)$count >= 30) watchsync_jerr('A room can hold up to 30 placeholders.');
        $d->prepare("INSERT INTO users (name, pass, placeholder, ph_name, ph_owner) VALUES (?, '', 1, ?, ?)")
          ->execute(['~ph' . bin2hex(random_bytes(8)), $name, $u]);
        $pid = (int)$d->lastInsertId();
        $d->prepare('INSERT INTO members (group_id, user_id) VALUES (?,?)')->execute([$gid, $pid]);
        watchsync_jout(['ok' => true, 'user_id' => $pid]);
    }

    case 'placeholder_merge': {   // the real person joined: fold the placeholder into them
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        $pid = (int)($in['placeholder_id'] ?? 0); $rid = (int)($in['user_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $d = watchsync_db();
        $s = $d->prepare('SELECT created_by FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        $creator = (int)$s->fetchColumn();
        $s = $d->prepare('SELECT ph_owner FROM users WHERE id=? AND placeholder=1');
        $s->execute([$pid]);
        $owner = $s->fetchColumn();
        if ($owner === false || !watchsync_member_of($gid, $pid)) watchsync_jerr('That placeholder is not in this room.');
        if ($creator !== $u && (int)$owner !== $u)
            watchsync_jerr('Only the room creator, or whoever added this placeholder, can merge it.', 403);
        $s = $d->prepare('SELECT 1 FROM users WHERE id=? AND COALESCE(placeholder,0)=0');
        $s->execute([$rid]);
        if (!$s->fetchColumn() || !watchsync_member_of($gid, $rid)) watchsync_jerr('Pick someone who has joined this room.');
        watchsync_placeholder_merge($pid, $rid);
        watchsync_jout(['ok' => true]);
    }

    case 'group_rename': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        $name = trim($in['name'] ?? '');
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        if ($name === '' || mb_strlen($name) > 40) watchsync_jerr('Room name: 1–40 characters.');
        watchsync_db()->prepare('UPDATE groups_ SET name=? WHERE id=?')->execute([$name, $gid]);
        watchsync_jout(['ok' => true]);
    }

    case 'group_delete': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        $s = watchsync_db()->prepare('SELECT created_by FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        if ((int)$s->fetchColumn() !== $u) watchsync_jerr('Only the room creator can close it.', 403);
        watchsync_db()->prepare('DELETE FROM members WHERE group_id=?')->execute([$gid]);
        watchsync_db()->prepare('DELETE FROM groups_ WHERE id=?')->execute([$gid]);
        watchsync_prune_placeholders();
        watchsync_jout(['ok' => true]);
    }

    case 'groups': { watchsync_jout(['groups' => watchsync_groups(watchsync_uid())]); }

    case 'group_detail': {
        $u = watchsync_uid(); $gid = (int)($in['group_id'] ?? 0);
        if (!watchsync_member_of($gid, $u)) watchsync_jerr('Not your room.', 403);
        $d = watchsync_db();
        $s = $d->prepare('SELECT id, name, code, is_direct, created_by FROM groups_ WHERE id=?');
        $s->execute([$gid]);
        $g = $s->fetch(PDO::FETCH_ASSOC);
        $s = $d->prepare('SELECT u.id, ' . WATCHSYNC_DISPLAY_NAME . ' AS name,
                                 COALESCE(u.placeholder,0) AS placeholder, u.ph_owner
                          FROM members m JOIN users u ON u.id=m.user_id
                          WHERE m.group_id=? ORDER BY COALESCE(u.placeholder,0), name COLLATE NOCASE');
        $s->execute([$gid]);
        $members = $s->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_column($members, 'id');
        $shows = [];
        $rows = [];
        if ((int)$g['is_direct'] === 1) {
            // 1:1 shares automatically mirror both reels
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $s = $d->prepare("SELECT s.id, s.kind, s.title, s.image, s.year, s.total_eps, s.seasons, s.airing,
                                         p.user_id, p.season, p.episode, p.watched, p.plex_key
                                  FROM progress p JOIN shows s ON s.id=p.show_id
                                  WHERE p.user_id IN ($ph)
                                  ORDER BY s.title COLLATE NOCASE");
                $s->execute($ids);
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);
            }
        } else {
            // rooms screen only their assigned programme
            $s = $d->prepare('SELECT show_id FROM room_shows WHERE group_id=?
                              ORDER BY COALESCE(sort_order, 999999), added');
            $s->execute([$gid]);
            $rsids = array_map('intval', array_column($s->fetchAll(PDO::FETCH_ASSOC), 'show_id'));
            if ($rsids) {
                $phS = implode(',', array_fill(0, count($rsids), '?'));
                $s = $d->prepare("SELECT id, kind, title, image, year, total_eps, seasons, airing FROM shows
                                  WHERE id IN ($phS)");
                $s->execute($rsids);
                $byId = [];
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $b) $byId[(int)$b['id']] = $b;
                $base = [];
                foreach ($rsids as $rid) if (isset($byId[$rid])) $base[] = $byId[$rid];
                foreach ($base as $b) { $b['user_id'] = null; $rows[] = $b; }  // show appears even w/ no progress
                if ($ids) {
                    $phU = implode(',', array_fill(0, count($ids), '?'));
                    $s = $d->prepare("SELECT * FROM progress WHERE show_id IN ($phS) AND user_id IN ($phU)");
                    $s->execute(array_merge($rsids, $ids));
                    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
                        foreach ($base as $b) if ((int)$b['id'] === (int)$p['show_id']) {
                            $rows[] = array_merge($b, ['user_id' => $p['user_id'], 'season' => $p['season'],
                                                       'episode' => $p['episode'], 'watched' => $p['watched'],
                                                       'plex_key' => $p['plex_key'] ?? null]);
                            break;
                        }
                    }
                }
            }
        }
        foreach ($rows as $r) {
            $sid = (int)$r['id'];
            if (!isset($shows[$sid])) {
                $shows[$sid] = ['id' => $sid, 'kind' => $r['kind'], 'title' => $r['title'],
                                'image' => $r['image'], 'year' => $r['year'],
                                'total_eps' => $r['total_eps'], 'seasons' => $r['seasons'] ?? null,
                                'airing' => $r['airing'] ?? null,
                                'plex_key' => null,
                                'progress' => []];
            }
            if (!empty($r['user_id'])) {
                $shows[$sid]['progress'][(string)$r['user_id']] =
                    ['season' => (int)$r['season'], 'episode' => (int)$r['episode'], 'watched' => (int)$r['watched']];
                // your own match drives the Plex link/badge; fall back to any member's
                if ((int)$r['user_id'] === $u && !empty($r['plex_key'])) $shows[$sid]['plex_key'] = $r['plex_key'];
                elseif (empty($shows[$sid]['plex_key']) && !empty($r['plex_key'])) $shows[$sid]['plex_key'] = $r['plex_key'];
            }
        }
        watchsync_jout(['group' => $g, 'members' => $members, 'shows' => array_values($shows), 'you' => $u]);
    }

    default: watchsync_jerr('Unknown action.', 404);
    }
}

/* ======================= FRONT-END (SPA) =========================== */

// The page holds no personal data (that all arrives over the API), so it's
// buffered and hashed: repeat visits revalidate with a 304 instead of
// re-downloading ~150 KB. Hashing the output (not the file's mtime) keeps
// this correct in the Code Snippets build, which has no real file.
session_write_close();
ob_start();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nighthawk Watch Sync — Keep the whole room on the same episode</title>
<meta name="description" content="Keep the whole room on the same episode. Track where everyone is across TV, anime, and movies, synced with our Plex server.">
<link rel="canonical" href="https://nighthawk.club/?watchsync=1">
<link rel="icon" href="https://nighthawk.club/wp-content/uploads/2020/03/cropped-plexnighthawk-2000-1-300x300.png">

<!-- social / SEO preview -->
<meta property="og:type" content="website">
<meta property="og:site_name" content="Nighthawk Club">
<meta property="og:title" content="Nighthawk Watch Sync">
<meta property="og:description" content="Keep the whole room on the same episode.">
<meta property="og:url" content="https://nighthawk.club/?watchsync=1">
<meta property="og:image" content="https://nighthawk.club/wp-content/uploads/2026/08/file_0000000098d881fb8ca9a3bc41d577c5.png">
<meta property="og:image:secure_url" content="https://nighthawk.club/wp-content/uploads/2026/08/file_0000000098d881fb8ca9a3bc41d577c5.png">
<meta property="og:image:alt" content="Nighthawk Watch Sync">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Nighthawk Watch Sync">
<meta name="twitter:description" content="Keep the whole room on the same episode.">
<meta name="twitter:image" content="https://nighthawk.club/wp-content/uploads/2026/08/file_0000000098d881fb8ca9a3bc41d577c5.png">
<meta name="theme-color" content="#0c0a08">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<!-- fonts load without blocking first paint; display=swap shows fallbacks meanwhile -->
<link rel="preload" as="style" href="https://fonts.googleapis.com/css2?family=Limelight&family=Alegreya+Sans:ital,wght@0,400;0,500;0,700;1,400&family=Oswald:wght@400;500&display=swap" onload="this.onload=null;this.rel='stylesheet'">
<noscript><link href="https://fonts.googleapis.com/css2?family=Limelight&family=Alegreya+Sans:ital,wght@0,400;0,500;0,700;1,400&family=Oswald:wght@400;500&display=swap" rel="stylesheet"></noscript>
<style>
:root {
  --house:   #0c0a08;   /* lights-down black */
  --velvet:  #171110;   /* seat-back surface  */
  --velvet2: #201715;
  --curtain: #7e2733;   /* velvet red         */
  --marquee: #e0a93c;   /* marquee gold       */
  --bulb:    #ffe2a1;   /* lit bulb           */
  --screen:  #efe6d3;   /* projector white    */
  --dust:    #978872;   /* dim text           */
  --line:    #2c221d;
  --radius: 10px;
}
* { box-sizing: border-box; }
html, body { margin: 0; }
body {
  background: var(--house);
  background-image: radial-gradient(ellipse 120% 60% at 50% -10%, #1a1310 0%, var(--house) 60%);
  color: var(--screen);
  font: 16px/1.55 "Alegreya Sans", system-ui, sans-serif;
  min-height: 100vh;
}
.wrap { max-width: 960px; margin: 0 auto; padding: 20px 16px 80px; position: relative; z-index: 1; }

.backlink {
  display: inline-block; margin-bottom: 12px; padding: 6px 12px;
  border: 1px solid var(--line); border-radius: 8px;
  color: var(--dust); text-decoration: none; font-size: 14px;
}
.backlink:hover { color: var(--marquee); border-color: var(--marquee); }
.site-foot {
  margin-top: 52px; padding-top: 18px; border-top: 1px solid var(--line);
  text-align: center; color: var(--dust); font-size: 13px;
}
.site-foot p { margin: 4px 0; }
.site-foot a { color: var(--marquee); text-decoration: none; }
.site-foot a:hover { color: var(--bulb); }
.foot-brand {
  font-family: Oswald, sans-serif; letter-spacing: .32em; text-transform: uppercase;
  font-size: 11px; color: var(--dust); margin-bottom: 9px;
}

/* ---------- box-office backdrop ---------- */
#poster-field { position: fixed; inset: 0; overflow: hidden; z-index: 0; pointer-events: none; }
#poster-field img {
  position: absolute; width: clamp(120px, 18vw, 190px); opacity: 0;
  border-radius: 8px; border: 1px solid var(--line);
  box-shadow: 0 12px 34px rgba(0,0,0,.6);
  animation: bob var(--dur, 9s) ease-in-out var(--delay, 0s) infinite alternate,
             fadein 1.4s ease var(--delay, 0s) forwards;
}
@keyframes bob {
  from { transform: translateY(-12px) rotate(-1.6deg); }
  to   { transform: translateY(12px)  rotate(1.6deg); }
}
@keyframes fadein { to { opacity: .45; } }
@media (prefers-reduced-motion: reduce) {
  #poster-field img { animation: fadein 1.4s ease var(--delay, 0s) forwards; }
}

/* ---------- marquee header ---------- */
header.marquee {
  border: 3px solid var(--marquee);
  border-radius: 14px;
  padding: 22px 16px 18px;
  margin-bottom: 26px;
  text-align: center;
  position: relative;
  background: linear-gradient(180deg, #1c1410, #120d0a);
  box-shadow: 0 0 40px rgba(224,169,60,.12), inset 0 0 30px rgba(0,0,0,.6);
}
header.marquee::before, header.marquee::after {
  content: ""; position: absolute; left: 8px; right: 8px; height: 8px;
  background-image: radial-gradient(circle 3px at 8px 4px, var(--bulb) 0 2.6px, transparent 3px);
  background-size: 22px 8px; background-repeat: repeat-x;
  filter: drop-shadow(0 0 4px rgba(255,226,161,.8));
}
header.marquee::before { top: 6px; }
header.marquee::after  { bottom: 6px; }
@media (prefers-reduced-motion: no-preference) {
  header.marquee::before { animation: chase 1.6s steps(2) infinite; }
  header.marquee::after  { animation: chase 1.6s steps(2) infinite reverse; }
  @keyframes chase { 50% { background-position-x: 11px; } }
}
h1.title {
  font-family: Limelight, serif; font-weight: 400;
  font-size: clamp(28px, 6vw, 46px);
  letter-spacing: .08em; margin: 6px 0 2px;
  color: var(--marquee);
  text-shadow: 0 0 18px rgba(224,169,60,.45);
}
.tagline {
  font-family: Oswald, sans-serif; font-size: 12px; letter-spacing: .35em;
  text-transform: uppercase; color: var(--dust); margin: 0;
}

/* ---------- shared bits ---------- */
.eyebrow {
  font-family: Oswald, sans-serif; font-size: 11px; letter-spacing: .3em;
  text-transform: uppercase; color: var(--marquee); margin: 0 0 8px;
}
.card {
  background: var(--velvet); border: 1px solid var(--line);
  border-radius: var(--radius); padding: 16px; margin-bottom: 16px;
}
input, select, button {
  font: inherit; color: var(--screen); border-radius: 8px;
}
input, select {
  background: var(--velvet2); border: 1px solid var(--line);
  padding: 9px 12px; width: 100%;
}
input:focus-visible, select:focus-visible, button:focus-visible {
  outline: 2px solid var(--marquee); outline-offset: 2px;
}
button {
  background: var(--marquee); color: #1b1206; border: 0;
  padding: 9px 16px; font-weight: 700; cursor: pointer;
}
button:hover { background: var(--bulb); }
button.ghost {
  background: transparent; color: var(--screen);
  border: 1px solid var(--line); font-weight: 500;
}
button.ghost:hover { border-color: var(--marquee); color: var(--marquee); }
button.danger { background: var(--curtain); color: var(--screen); }
button.danger:hover { background: #9a3341; }
.row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.stack { display: flex; flex-direction: column; gap: 8px; }
.row > input { flex: 1 1 160px; width: auto; }
.muted { color: var(--dust); }
.small { font-size: 13px; }
.hidden { display: none !important; }
.notice {
  border-left: 3px solid var(--curtain); padding: 8px 12px; margin: 10px 0;
  background: rgba(126,39,51,.12); border-radius: 0 8px 8px 0; font-size: 14px;
}
.notice.ok { border-color: var(--marquee); background: rgba(224,169,60,.08); }

/* ---------- tabs ---------- */
nav.tabs { display: flex; gap: 8px; margin-bottom: 18px; }
nav.tabs button {
  flex: 1; background: var(--velvet); color: var(--dust);
  border: 1px solid var(--line);
  font-family: Oswald, sans-serif; letter-spacing: .18em; text-transform: uppercase;
  font-size: 13px; font-weight: 500; padding: 11px 0;
}
nav.tabs button[aria-selected="true"] {
  color: var(--marquee); border-color: var(--marquee);
  box-shadow: 0 0 14px rgba(224,169,60,.15), inset 0 -2px 0 var(--marquee);
}

/* ---------- show cards + film strip ---------- */
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 12px; }
.show {
  display: grid; grid-template-columns: 62px 1fr; gap: 12px;
  background: var(--velvet); border: 1px solid var(--line);
  border-radius: var(--radius); padding: 12px;
}
.show img, .poster-fallback {
  width: 62px; height: 88px; object-fit: cover; border-radius: 6px;
  background: var(--velvet2); border: 1px solid var(--line);
}
.poster-fallback { display: flex; align-items: center; justify-content: center;
  font-family: Limelight, serif; color: var(--dust); font-size: 22px; }
.show h3 { margin: 0 0 2px; font-size: 16px; line-height: 1.3; }
.kind-tag {
  font-family: Oswald, sans-serif; font-size: 10px; letter-spacing: .2em;
  text-transform: uppercase; color: var(--dust);
}
.kind-tag b { color: var(--marquee); font-weight: 500; }
.nh-badge, .show img.nh-badge {
  width: 15px; height: 15px; vertical-align: -3px; margin-right: 5px;
  border-radius: 3px; object-fit: cover; border: 0;
}

/* signature: sprocketed film-strip progress */
.strip {
  --fill: 0%;
  position: relative; height: 22px; margin: 8px 0 6px;
  background:
    repeating-linear-gradient(90deg, transparent 0 5px, var(--house) 5px 9px, transparent 9px 14px) top / 100% 5px no-repeat,
    repeating-linear-gradient(90deg, transparent 0 5px, var(--house) 5px 9px, transparent 9px 14px) bottom / 100% 5px no-repeat,
    linear-gradient(90deg, var(--marquee) var(--fill), var(--velvet2) var(--fill));
  border: 1px solid var(--line); border-radius: 4px;
}
.strip.indet {
  background:
    repeating-linear-gradient(90deg, transparent 0 5px, var(--house) 5px 9px, transparent 9px 14px) top / 100% 5px no-repeat,
    repeating-linear-gradient(90deg, transparent 0 5px, var(--house) 5px 9px, transparent 9px 14px) bottom / 100% 5px no-repeat,
    linear-gradient(90deg, var(--velvet2), #33271f, var(--velvet2));
}
.stepper { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.stepper button { padding: 3px 10px; font-size: 14px; }
.stepper select { flex: 1 1 0; width: auto; min-width: 0; padding: 6px 8px; font-size: 14px; }
.pull { background: none; border: 0; color: var(--dust); cursor: pointer; font-size: 16px; padding: 0 4px; line-height: 1; }
.pull:hover { color: var(--curtain); }
.tinybtn { padding: 3px 10px; font-size: 12px; }
.barwrap { position: relative; margin-top: 4px; }
.pin {
  position: absolute; top: 4px; width: 12px; height: 30px;
  transform: translateX(-50%); cursor: pointer; z-index: 2;
}
.pin::before {
  content: ""; position: absolute; left: 50%; top: 0; transform: translateX(-50%);
  width: 3px; height: 100%; background: var(--bulb); border-radius: 2px;
  box-shadow: 0 0 6px rgba(255,226,161,.65);
}
.pin.me::before { background: var(--screen); width: 4px; }
.pin .pin-tip {
  display: none; position: absolute; bottom: calc(100% + 5px); left: 50%;
  transform: translateX(-50%); background: var(--velvet2);
  border: 1px solid var(--marquee); color: var(--screen);
  padding: 4px 9px; border-radius: 6px; font-size: 12px; white-space: nowrap; z-index: 6;
}
.pin:hover, .pin:focus { top: 0; height: 34px; }
.pin:hover .pin-tip, .pin:focus .pin-tip { display: block; }
.queue-num {
  display: inline-block; margin-bottom: 3px; padding: 1px 7px;
  border: 1px solid var(--line); border-radius: 5px;
  font-family: Oswald, sans-serif; font-size: 10px; letter-spacing: .18em;
  color: var(--marquee); background: rgba(224,169,60,.06);
}
.room-strip { display: flex; gap: 5px; margin-top: 10px; }
.room-strip img {
  width: 34px; height: 48px; object-fit: cover;
  border-radius: 4px; border: 1px solid var(--line);
}
.titlecell { display: flex; gap: 8px; align-items: flex-start; }
.titlecell .num {
  font-family: Oswald, sans-serif; font-size: 12px; letter-spacing: .1em;
  color: var(--marquee); padding-top: 2px; min-width: 18px;
}
.titleposter {
  width: 34px; height: 48px; object-fit: cover; border-radius: 4px;
  border: 1px solid var(--line); flex: 0 0 auto;
}
.orderbtns { display: flex; gap: 4px; margin-top: 6px; align-items: center; }

/* ---------- plex, status, modal ---------- */
.spin-lg { width: 26px; height: 26px; border-width: 3px; }
.plexbtn { background: #e5a00d; color: #1b1206; font-weight: 700; }
.plexbtn:hover { background: #f4b62a; }
.divider {
  display: flex; align-items: center; gap: 10px; color: var(--dust);
  font-family: Oswald, sans-serif; font-size: 11px; letter-spacing: .25em; text-transform: uppercase;
}
.divider::before, .divider::after { content: ""; flex: 1; border-top: 1px solid var(--line); }
.card-tools {
  display: flex; gap: 6px; align-items: center; flex-wrap: wrap;
  margin-top: 10px; padding-top: 9px; border-top: 1px solid var(--line);
}
.card-tools .spacer { flex: 1 1 auto; }
.card-tools select, .card-tools button { padding: 4px 9px; font-size: 12px; border-radius: 7px; width: auto; }
.card-tools .switch { border: 1px solid var(--line); border-radius: 7px; padding: 3px 8px; }
.roomrow { margin-top: 8px; }
.roompill {
  display: inline-block; width: auto; cursor: pointer;
  background: rgba(224,169,60,.08); color: var(--marquee);
  border: 1px solid var(--marquee); border-radius: 999px;
  padding: 3px 11px; font-size: 12px; font-weight: 500;
  font-family: "Alegreya Sans", system-ui, sans-serif; letter-spacing: .02em;
}
select.roompill { padding-right: 8px; }
.roompill:hover { background: rgba(224,169,60,.2); color: var(--bulb); border-color: var(--bulb); }
.switch { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: var(--dust); cursor: pointer; }
.switch input { width: auto; accent-color: var(--marquee); }
.vault .show { opacity: .72; }
.numin { width: 62px; padding: 6px 8px; font-size: 14px; }
.strip.lit {
  border-color: var(--marquee);
  box-shadow: 0 0 14px rgba(224,169,60,.55), inset 0 0 6px rgba(255,226,161,.35);
}
@media (prefers-reduced-motion: no-preference) {
  .strip.lit { animation: marquee-pulse 2.4s ease-in-out infinite; }
  @keyframes marquee-pulse {
    50% { box-shadow: 0 0 22px rgba(224,169,60,.85), inset 0 0 9px rgba(255,226,161,.5); }
  }
}
.airing-note {
  color: var(--marquee); margin-top: 3px;
  font-family: Oswald, sans-serif; letter-spacing: .14em; text-transform: uppercase; font-size: 10px;
}
.plexlink { color: inherit; text-decoration: none; }
.plexlink:hover, .plexlink:hover b { color: var(--marquee); }
.hist { padding: 7px 0; border-bottom: 1px solid var(--line); font-size: 14px; }
.hist:last-child { border-bottom: 0; }
#modal-back {
  position: fixed; inset: 0; background: rgba(6,5,3,.78); z-index: 50;
  display: flex; align-items: center; justify-content: center; padding: 16px;
}
#modal {
  background: var(--velvet); border: 1px solid var(--marquee); border-radius: var(--radius);
  padding: 18px; width: 100%; max-width: 470px; box-shadow: 0 0 60px rgba(224,169,60,.15);
}
.cmp { display: grid; grid-template-columns: 90px 1fr; gap: 8px 12px; font-size: 15px; margin: 12px 0; }
.cmp .lab {
  font-family: Oswald, sans-serif; font-size: 11px; letter-spacing: .2em;
  text-transform: uppercase; color: var(--dust); padding-top: 2px;
}
.delta { font-family: Oswald, sans-serif; letter-spacing: .06em; padding: 8px 12px; border-radius: 0 8px 8px 0; margin: 6px 0; }
.delta.fwd { color: var(--marquee); background: rgba(224,169,60,.08); border-left: 3px solid var(--marquee); }
.delta.back { color: #ff9f9f; background: rgba(126,39,51,.2); border-left: 3px solid var(--curtain); }
button.apply-back { background: var(--curtain); color: var(--screen); }
button.apply-back:hover { background: #9a3341; }

/* ---------- loading feedback ---------- */
.spin {
  display: inline-block; width: 14px; height: 14px;
  border: 2px dashed currentColor; border-radius: 50%;
  vertical-align: -2px;
  animation: reel .9s linear infinite;
}
@keyframes reel { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation-duration: 3s; } }
.load-row {
  display: flex; align-items: center; justify-content: center;
  padding: 26px 0; color: var(--marquee);
}
.load-row .spin { width: 22px; height: 22px; }
.load-row span.lbl { margin-left: 10px; color: var(--dust); font-size: 13px; }
button:disabled { opacity: .7; cursor: wait; }
.stepper .val {
  font-family: Oswald, sans-serif; letter-spacing: .08em; min-width: 74px; text-align: center;
}

/* ---------- room detail ---------- */
.chips { display: flex; gap: 8px; flex-wrap: wrap; margin: 8px 0; }
.chip {
  display: inline-flex; gap: 8px; align-items: center;
  border: 1px solid var(--line); background: var(--velvet2);
  border-radius: 999px; padding: 4px 12px; font-size: 14px;
}
.chip .x { cursor: pointer; color: var(--dust); border: 0; background: none; padding: 0 2px; font-weight: 700; }
.chip .x:hover { color: var(--curtain); }
.chip.ph { border-style: dashed; background: transparent; }
.chip .tag {
  font-family: Oswald, sans-serif; font-size: 9px; letter-spacing: .2em;
  text-transform: uppercase; color: var(--dust);
}
.chip .merge { cursor: pointer; color: var(--marquee); border: 0; background: none; padding: 0 2px; font-size: 13px; }
.chip .merge:hover { color: var(--bulb); }

/* ---------- skeletons: card-shaped placeholders while the first load runs ---------- */
.skel .sk {
  background: linear-gradient(90deg, var(--velvet2) 0%, #2a1f1a 50%, var(--velvet2) 100%);
  background-size: 200% 100%; border-radius: 4px;
}
.skel .sk.poster { width: 62px; height: 88px; border-radius: 6px; }
.skel .sk.line { height: 12px; margin: 6px 0; }
.skel .sk.bar { height: 22px; margin: 10px 0 6px; }
@media (prefers-reduced-motion: no-preference) {
  .skel .sk { animation: shimmer 1.3s linear infinite; }
  @keyframes shimmer { to { background-position: -200% 0; } }
}
.code-pill {
  font-family: Oswald, sans-serif; letter-spacing: .3em; color: var(--marquee);
  border: 1px dashed var(--marquee); border-radius: 8px; padding: 4px 10px 4px 13px;
  background: rgba(224,169,60,.06); cursor: pointer; font-size: 14px;
}
table.sync { width: 100%; border-collapse: collapse; font-size: 14px; }
table.sync th {
  font-family: Oswald, sans-serif; font-size: 11px; letter-spacing: .18em;
  text-transform: uppercase; color: var(--dust); text-align: left;
  padding: 8px 8px; border-bottom: 1px solid var(--line);
}
table.sync td { padding: 9px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
.behind { color: var(--curtain); font-weight: 700; }
.ahead { color: var(--dust); }
.safe {
  font-family: Oswald, sans-serif; letter-spacing: .06em;
  color: var(--marquee); white-space: nowrap;
}
.backbtn { margin-bottom: 12px; }
@media (max-width: 640px) {
  .tbl-scroll { overflow-x: auto; }
  table.sync { min-width: 520px; }
}
</style>
</head>
<body>
<div id="poster-field" class="hidden" aria-hidden="true"></div>
<div class="wrap">
  <a class="backlink" href="https://nighthawk.club">&larr; Nighthawk.club</a>
  <header class="marquee">
    <p class="tagline">nighthawk.club presents</p>
    <h1 class="title">WATCH SYNC</h1>
    <p class="tagline" id="hdr-sub">Keep the whole room on the same episode</p>
  </header>

  <div id="msg"></div>

  <!-- ================= AUTH ================= -->
  <section id="view-boot">
    <div class="card" style="max-width:420px;margin:0 auto;text-align:center;">
      <span class="spin spin-lg" aria-hidden="true"></span>
      <p class="small muted" style="margin:10px 0 0;">Rolling the reel…</p>
    </div>
  </section>

  <section id="view-auth" class="hidden">
    <div class="card" style="max-width:420px;margin:0 auto;">
      <p class="eyebrow" id="auth-eyebrow">Box office</p>
      <div class="stack">
        <button id="btn-plex" class="plexbtn">Sign in with Plex</button>
        <p id="plex-wait" class="small muted hidden" style="text-align:center;margin:0;">Taking you to Plex…</p>
        <button id="btn-plex-finish" class="ghost hidden">I approved on Plex — finish signing in</button>
        <p id="inapp-note" class="small muted hidden" style="text-align:center;margin:0;">
          In an app browser? If sign-in keeps looping, tap the &#8942; menu and choose
          &ldquo;Open in browser&rdquo; — <a class="plexlink" style="color:var(--marquee)" id="copy-app-link" href="#">or copy this link</a>.
        </p>
        <div class="divider"><span>or with just a name</span></div>
        <input id="auth-name" placeholder="Your name" autocomplete="username" maxlength="24">
        <input id="auth-pass" type="password" placeholder="Password" autocomplete="current-password">
        <button id="btn-login" class="ghost">Sign in</button>
        <button id="btn-register" class="ghost">New here? Create an account</button>
      </div>
      <p class="small muted" style="margin-bottom:0">One seat per person — Plex sign-in can also pull your watch history.</p>
    </div>
  </section>

  <!-- ================= MAIN ================= -->
  <section id="view-main" class="hidden">
    <div class="row" style="justify-content:space-between;margin-bottom:14px;">
      <span class="small muted">Seated: <b id="me-name" style="color:var(--screen)"></b></span>
      <button class="ghost small" id="btn-logout">Sign out</button>
    </div>

    <nav class="tabs" role="tablist">
      <button id="tab-shows" role="tab" aria-selected="true">Now Showing</button>
      <button id="tab-rooms" role="tab" aria-selected="false">Screening Rooms</button>
      <button id="tab-members" role="tab" aria-selected="false">Members</button>
      <button id="tab-you" role="tab" aria-selected="false">You</button>
    </nav>

    <!-- ---- MY SHOWS ---- -->
    <div id="pane-shows">
      <div class="card">
        <p class="eyebrow">Add to your reel</p>
        <div class="row">
          <select id="search-kind" style="width:auto;flex:0 0 auto;">
            <option value="tv">TV show</option>
            <option value="anime">Anime</option>
            <option value="movie">Movie</option>
          </select>
          <input id="search-q" placeholder="Search a title…">
          <button id="btn-search">Search</button>
        </div>
        <div id="search-note" class="small muted" style="margin-top:8px;"></div>
        <div id="search-results" class="grid" style="margin-top:12px;"></div>
      </div>
      <p class="eyebrow">Your reel</p>
      <div id="my-shows" class="grid"></div>
      <p id="my-shows-empty" class="muted hidden">Nothing on your reel yet — search a title above to start tracking.</p>
      <div id="vault-sec" class="hidden">
        <p class="eyebrow" style="margin-top:24px;">The vault — watched &amp; stalled</p>
        <div id="vault" class="grid vault"></div>
      </div>
    </div>

    <!-- ---- ROOMS LIST ---- -->
    <div id="pane-rooms" class="hidden">
      <div class="card">
        <p class="eyebrow">Open a room</p>
        <div class="row" style="margin-bottom:8px;">
          <input id="new-room-name" placeholder="Name a room (2+ people)" maxlength="40">
          <button id="btn-create-room">Create room</button>
        </div>
        <div class="row" style="margin-bottom:8px;">
          <input id="direct-name" placeholder="Share one-to-one with… (their name)" maxlength="24">
          <button id="btn-direct" class="ghost">Start 1:1 share</button>
        </div>
        <div class="row">
          <input id="join-code" placeholder="Have an invite code?" maxlength="6" style="text-transform:uppercase;">
          <button id="btn-join" class="ghost">Join room</button>
        </div>
      </div>
      <p class="eyebrow">Your rooms</p>
      <div id="rooms-list"></div>
      <p id="rooms-empty" class="muted hidden">No rooms yet. Create one and hand out the invite code, or start a 1:1 share.</p>
    </div>

    <!-- ---- MEMBERS ---- -->
    <div id="pane-members" class="hidden">
      <div class="card">
        <p class="eyebrow">Find members</p>
        <div class="row">
          <input id="member-q" placeholder="Search by name — or leave blank to browse everyone">
          <button id="btn-member-search">Search</button>
        </div>
        <p class="small muted" style="margin-bottom:0;">Add people straight into one of your rooms, or start a 1:1 share.</p>
      </div>
      <div id="members-list"></div>
    </div>

    <!-- ---- YOU ---- -->
    <div id="pane-you" class="hidden">
      <div class="card">
        <p class="eyebrow">Plex</p>
        <div class="row" style="justify-content:space-between;">
          <span id="plex-status" class="small"></span>
          <span class="row">
            <button class="small" id="btn-plex-link">Connect Plex</button>
            <button class="ghost small hidden" id="btn-plex-pull">Pull show data</button>
            <button class="ghost small hidden" id="btn-plex-debug">Diagnostics</button>
            <button class="ghost small hidden" id="btn-plex-unlink">Disconnect</button>
          </span>
        </div>
        <p id="plex-wait2" class="small muted hidden" style="margin:8px 0 0;">Waiting for Plex — finish approving in the tab that opened…</p>
        <div id="plex-conn-note"></div>
      </div>
      <div class="card hidden" id="you-history-card">
        <div class="row" style="justify-content:space-between;">
          <p class="eyebrow" style="margin:0;">Your Plex watch history</p>
          <button class="ghost small" id="btn-history-refresh">Refresh</button>
        </div>
        <p class="small muted" style="margin:8px 0;">The last 30 plays your Plex account can see. (Server owners see the whole server's history — that's how Plex works.)</p>
        <div id="you-history"></div>
      </div>
      <div class="card">
        <p class="eyebrow">Danger zone</p>
        <div class="row" style="justify-content:space-between;">
          <span class="small muted">Leaving for good? This erases your seat, progress, and shares.</span>
          <button class="danger small" id="btn-del-account">Delete account</button>
        </div>
      </div>
    </div>

    <!-- ---- ROOM DETAIL ---- -->
    <div id="pane-room" class="hidden">
      <button class="ghost backbtn" id="btn-back">&larr; All rooms</button>
      <div class="card">
        <div class="row" style="justify-content:space-between;">
          <div>
            <p class="eyebrow" id="room-kind">Screening room</p>
            <h2 id="room-name" style="margin:0 0 4px;font-family:Limelight,serif;font-weight:400;color:var(--marquee);"></h2>
          </div>
          <div class="row">
            <span class="code-pill hidden" id="room-code" title="Tap to copy invite code"></span>
            <button class="ghost small hidden" id="btn-invite-link">Copy invite link</button>
          </div>
        </div>
        <div class="chips" id="room-members"></div>
        <div class="row hidden" id="room-add-row">
          <input id="room-add-name" placeholder="Add someone by name" maxlength="24">
          <button id="btn-room-add" class="ghost">Add</button>
        </div>
        <div class="hidden" id="room-ph-row" style="margin-top:8px;">
          <div class="row">
            <input id="room-ph-name" placeholder="No account? Add a placeholder" maxlength="24">
            <button id="btn-room-ph" class="ghost">Add placeholder</button>
          </div>
          <p class="small muted" style="margin:6px 0 0;">Placeholders can't sign in — set their position with the projectionist below.
            When they join for real, use &#8644; on their chip to merge.</p>
        </div>
        <div class="row" style="margin-top:8px;">
          <button class="ghost small" id="btn-rename">Rename</button>
          <button class="ghost small" id="btn-leave">Leave room</button>
          <button class="danger small hidden" id="btn-delete-room">Close room</button>
        </div>
      </div>
      <div class="card" id="programme-card">
        <p class="eyebrow">Programme — what this room is watching</p>
        <div class="row" style="margin-bottom:8px;">
          <select id="room-reel-pick"></select>
          <button id="btn-room-reel-add" class="ghost">Add from your reel</button>
        </div>
        <div class="row">
          <select id="room-search-kind" style="width:auto;flex:0 0 auto;">
            <option value="tv">TV show</option>
            <option value="anime">Anime</option>
            <option value="movie">Movie</option>
          </select>
          <input id="room-search-q" placeholder="Or search a new title…">
          <button id="btn-room-search" class="ghost">Search</button>
        </div>
        <div id="room-search-results" class="grid" style="margin-top:12px;"></div>
      </div>
      <div class="card hidden" id="sync-card">
        <p class="eyebrow">Projectionist — move people to a scene</p>
        <div class="row">
          <select id="sync-show" style="flex:2 1 160px;"></select>
          <select id="sync-season" style="width:auto;flex:0 0 auto;"></select>
          <select id="sync-episode" style="width:auto;flex:0 0 auto;"></select>
          <select id="sync-watched" class="hidden" style="width:auto;flex:0 0 auto;">
            <option value="1">Watched</option><option value="0">Not watched</option>
          </select>
          <select id="sync-target" style="width:auto;flex:0 0 auto;"></select>
          <button id="btn-sync-apply">Apply</button>
        </div>
        <p class="small muted" style="margin:8px 0 0;">Any member can set everyone — or one person, placeholders included — to an exact position on a title.</p>
      </div>
      <p class="eyebrow">Where everyone is</p>
      <p class="small muted" style="margin-top:-4px;">“Safe through” is the furthest point <em>everyone</em> tracking a title has reached — spoil nothing past it.</p>
      <div class="tbl-scroll"><div id="room-shows"></div></div>
    </div>
  </section>

  <footer class="site-foot">
    <p class="foot-brand">Dill Powered Entertainment</p>
    <p>Copyright &copy; <?php echo date('Y'); ?> <a href="https://nighthawk.club">Nighthawk Club</a></p>
    <p>Hosted by Nighthawk | <a href="https://cyaonda.net" rel="noopener">Nick Dill Jr.</a></p>
    <p>Built by <a href="https://jongle.me" rel="noopener">Jongle</a></p>
  </footer>
</div>

<div id="modal-back" class="hidden">
  <div id="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
    <p class="eyebrow" id="modal-title">Sync from Plex</p>
    <div id="modal-body"></div>
    <div class="row" style="justify-content:flex-end;margin-top:14px;">
      <button class="ghost" id="modal-cancel">Cancel</button>
      <button id="modal-apply" class="hidden">Apply</button>
    </div>
  </div>
</div>

<script>
(function () {
"use strict";
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? "").replace(/[&<>"']/g,
  (c) => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));

let ME = null, CURRENT_ROOM = null;

async function api(action, data) {
  const res = await fetch("?watchsync=1&api=" + encodeURIComponent(action), {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(data || {})
  });
  const j = await res.json().catch(() => ({ error: "Server hiccup — try again." }));
  if (!res.ok) throw new Error(j.error || "Something went wrong.");
  return j;
}
function flash(text, ok) {
  $("msg").innerHTML = '<div class="notice' + (ok ? " ok" : "") + '">' + esc(text) + "</div>";
  clearTimeout(flash.t);
  flash.t = setTimeout(() => { $("msg").innerHTML = ""; }, 4000);
}
const SPIN = '<span class="spin" aria-hidden="true"></span>';
function loadingIn(el, label) {
  el.innerHTML = '<div class="load-row" role="status" aria-label="Loading">' + SPIN +
    (label ? '<span class="lbl">' + esc(label) + "</span>" : "") + "</div>";
}
/* Disable a button and show a spinner in it while fn runs. */
async function withBusy(btn, fn) {
  if (!btn || btn.disabled) return;
  const old = btn.innerHTML;
  btn.style.minWidth = btn.offsetWidth + "px";
  btn.disabled = true;
  btn.innerHTML = SPIN;
  try { return await fn(); }
  finally {
    btn.disabled = false;
    btn.innerHTML = old;
    btn.style.minWidth = "";
  }
}
/* Card-shaped stand-ins for the very first load (no cached copy yet). */
function skeletonIn(el, n) {
  el.innerHTML = Array.from({ length: n }, () =>
    '<div class="show skel" aria-hidden="true"><div class="sk poster"></div><div>' +
    '<div class="sk line" style="width:72%"></div><div class="sk line" style="width:38%"></div>' +
    '<div class="sk bar"></div></div></div>').join("");
}
function skeletonRooms(el) {
  el.innerHTML = '<div class="card skel" aria-hidden="true"><div class="sk line" style="width:40%"></div>' +
    '<div class="sk line" style="width:22%"></div></div>';
}

/* ---------------- first-paint cache ----------------
   The last reel + rooms live in localStorage so a repeat visit paints at once;
   the live copy replaces it a moment later. Cleared on sign-out. */
const CACHE_KEY = "nh_boot";
function cacheRead() {
  try {
    const c = JSON.parse(localStorage.getItem(CACHE_KEY) || "null");
    return c && c.user && Array.isArray(c.shows) && Array.isArray(c.groups) ? c : null;
  } catch (e) { return null; }
}
function cacheWrite() {
  if (!ME || !ME.id) return;
  try { localStorage.setItem(CACHE_KEY, JSON.stringify({ user: ME, shows: MY, groups: GROUPS })); }
  catch (e) { /* storage full or blocked — the cache is only a head start */ }
}
function cacheClear() { try { localStorage.removeItem(CACHE_KEY); } catch (e) { /* fine */ } }

/* Your own edits save in the background. A reel fetched while one is in flight
   would paint the old position back over it, so reloads wait for saves and
   start over if you changed something meanwhile. */
let EDITS = 0;
const PENDING = new Set();
function trackSave(p) {
  EDITS++;
  PENDING.add(p);
  const done = () => PENDING.delete(p);
  p.then(done, done);
  return p;
}

/* ---------------- box-office backdrop ---------------- */
let POSTERS_DONE = false;
function drawPosters(list) {
  const f = $("poster-field");
  f.innerHTML = "";
  list.forEach((url, i) => {
    const img = document.createElement("img");
    img.src = url; img.alt = ""; img.loading = "lazy";
    const col = i % 5, row = Math.floor(i / 5);
    img.style.left = (2 + col * 19 + Math.random() * 5) + "%";
    img.style.top = (4 + row * 30 + Math.random() * 9) + "%";
    img.style.setProperty("--dur", (7 + Math.random() * 6).toFixed(1) + "s");
    img.style.setProperty("--delay", (Math.random() * 2.5).toFixed(1) + "s");
    f.appendChild(img);
  });
}
async function paintPosters() {
  $("poster-field").classList.remove("hidden");
  let shown = null;
  try {   // instant paint from the last visit — browser has these images cached
    const saved = JSON.parse(localStorage.getItem("nh_posters") || "null");
    if (Array.isArray(saved) && saved.length) { shown = saved; drawPosters(saved); }
  } catch (e) { /* storage unavailable — just fetch */ }
  if (POSTERS_DONE) return;
  try {   // then pull fresh data in the background and swap only if it changed
    const j = await api("login_posters");
    const fresh = j.posters || [];
    POSTERS_DONE = fresh.length > 0;
    try { localStorage.setItem("nh_posters", JSON.stringify(fresh)); } catch (e) { /* fine */ }
    if (fresh.length && JSON.stringify(fresh) !== JSON.stringify(shown)) drawPosters(fresh);
  } catch (e) { /* backdrop is decorative — never block sign-in */ }
}

/* ---------------- auth ---------------- */
function showAuth() {
  STARTED = false;
  $("view-boot").classList.add("hidden");
  $("view-auth").classList.remove("hidden"); $("view-main").classList.add("hidden");
  if (pendingJoin()) {
    $("auth-eyebrow").textContent = "You've been invited — sign in to take your seat";
  }
  if (isInAppBrowser()) {
    $("inapp-note").classList.remove("hidden");
    $("copy-app-link").onclick = (e) => {
      e.preventDefault();
      copyText(window.location.href, "Link copied — paste it into your normal browser.");
    };
  }
  paintPosters();
}
/* Paint the signed-in app from ME / MY / GROUPS as they stand (cached or live). */
function showMain() {
  $("view-boot").classList.add("hidden");
  $("poster-field").classList.add("hidden");
  $("view-auth").classList.add("hidden"); $("view-main").classList.remove("hidden");
  $("me-name").textContent = ME.name;
  paintAccount();
  renderMyList();
  renderRooms();
}
/* Just signed in: show the app's shape straight away, then fill it in. */
async function enterMain() {
  $("view-boot").classList.add("hidden");
  $("poster-field").classList.add("hidden");
  $("view-auth").classList.add("hidden"); $("view-main").classList.remove("hidden");
  $("me-name").textContent = (ME && ME.name) || "";
  skeletonIn($("my-shows"), 3);
  skeletonRooms($("rooms-list"));
  const seq = EDITS;
  try {
    const j = await api("boot");
    if (!j.user) { showAuth(); return; }
    applyLive(j, seq);
  } catch (e) { flash(e.message); }
}
/* Live boot payload in: swap it in, repainting only what actually changed. */
function applyLive(j, seq) {
  const onScreen = !$("view-main").classList.contains("hidden") && ME && +ME.id === +j.user.id;
  const fresh = (j.shows || []).map(normalizeShow);
  const editedMeanwhile = seq !== EDITS;
  const reelSame = JSON.stringify(fresh) === JSON.stringify(MY);
  const roomsSame = JSON.stringify(j.groups || []) === JSON.stringify(GROUPS);
  ME = j.user;
  if (!editedMeanwhile) MY = fresh;
  GROUPS = j.groups || [];
  if (!onScreen) showMain();
  else {
    $("me-name").textContent = ME.name;
    paintAccount();
    if (!reelSame && !editedMeanwhile) renderMyList();
    if (!roomsSame) renderRooms();
  }
  if (editedMeanwhile) loadMyShows();
  else cacheWrite();
  afterSignIn();
}
/* Once per sign-in, after the live check: invite links and Plex auto-sync. */
let STARTED = false;
function afterSignIn() {
  if (STARTED) return;
  STARTED = true;
  consumeInvite();
  if (ME.plex && ME.plex.connected) {
    api("plex_autosync").then((r) => {
      if (r.updated) {
        flash("Plex auto-sync moved " + r.updated + " title" + (r.updated > 1 ? "s" : "") + " forward.", true);
        loadMyShows();
      }
    }).catch(() => {});
  }
}
function pendingJoin() {
  const p = new URLSearchParams(window.location.search).get("join");
  if (p) { try { sessionStorage.setItem("nh_join", p); } catch (e) { /* fine */ } return p.toUpperCase(); }
  try { return (sessionStorage.getItem("nh_join") || "").toUpperCase() || null; } catch (e) { return null; }
}
function clearJoin() {
  try { sessionStorage.removeItem("nh_join"); } catch (e) { /* fine */ }
  const u = new URL(window.location.href);
  if (u.searchParams.has("join")) {
    u.searchParams.delete("join");
    history.replaceState(null, "", u.toString());
  }
}
async function consumeInvite() {
  const code = pendingJoin();
  if (!code) return false;
  try {
    const j = await api("group_join", { code });
    clearJoin();
    flash("You're in the room.", true);
    await openRoom(j.group_id);
    return true;
  } catch (e) {
    clearJoin();
    flash(e.message);
    return false;
  }
}
async function boot() {
  try {
    if (new URLSearchParams(window.location.search).has("plexreturn")) {
      if (await finishPlexReturn()) return;
    }
    const cached = cacheRead();
    if (cached) {   // paint the last visit's reel at once; the live copy follows
      ME = cached.user;
      MY = cached.shows.map(normalizeShow);
      GROUPS = cached.groups;
      showMain();
    }
    const seq = EDITS;
    let j;
    try { j = await api("boot"); }
    catch (e) {
      if (ME) { flash("Couldn't reach the server — showing your reel from last time."); return; }
      throw e;
    }
    if (j.user) { applyLive(j, seq); return; }
    cacheClear(); ME = null; MY = []; GROUPS = [];
    if (j.plex_pending && await resumePlex(true)) return;   // Plex never bounced back — finish it here
    showAuth();
    if (j.plex_pending) $("btn-plex-finish").classList.remove("hidden");
  } catch (e) { showAuth(); }
}
async function doAuth(action, btn) {
  const name = $("auth-name").value.trim(), pass = $("auth-pass").value;
  if (!name || !pass) { flash("Name and password, please."); return; }
  await withBusy(btn, async () => {
    try {
      const j = await api(action, { name, pass });
      ME = { name: j.name };
      await enterMain();
    } catch (e) { flash(e.message); }
  });
}
$("btn-login").onclick = (e) => doAuth("login", e.currentTarget);
$("btn-register").onclick = (e) => doAuth("register", e.currentTarget);
$("auth-pass").addEventListener("keydown", (e) => { if (e.key === "Enter") doAuth("login", $("btn-login")); });
$("btn-logout").onclick = async () => {
  cacheClear(); ME = null; MY = []; GROUPS = []; CURRENT_ROOM = null;
  await api("logout").catch(() => {});
  showAuth();
};

/* ---------------- tabs ---------------- */
function selectTab(which) {
  const tabs = { shows: "tab-shows", rooms: "tab-rooms", members: "tab-members", you: "tab-you" };
  Object.keys(tabs).forEach((k) => $(tabs[k]).setAttribute("aria-selected", k === which));
  $("pane-shows").classList.toggle("hidden", which !== "shows");
  $("pane-rooms").classList.toggle("hidden", which !== "rooms");
  $("pane-members").classList.toggle("hidden", which !== "members");
  $("pane-you").classList.toggle("hidden", which !== "you");
  $("pane-room").classList.add("hidden");
}
$("tab-shows").onclick = () => selectTab("shows");
$("tab-rooms").onclick = () => showRoomsList();
$("tab-members").onclick = () => {
  selectTab("members");
  if (!$("members-list").innerHTML) doMemberSearch();
};
$("tab-you").onclick = () => { selectTab("you"); refreshYou(); };

/* ---------------- search ---------------- */
async function doSearch() {
  const q = $("search-q").value.trim(), kind = $("search-kind").value;
  if (!q) return;
  await withBusy($("btn-search"), async () => {
    $("search-note").textContent = "";
    loadingIn($("search-results"), "Rolling film…");
    try {
      const j = await api("search", { q, kind });
      $("search-note").textContent = j.results.length
        ? "" : "No matches. Try another spelling — or a different category.";
      if (kind === "movie" && !j.movie_key && j.results.length === 0)
        $("search-note").textContent = "No matches. Tip: adding a free TMDB key inside the file improves movie search.";
      $("search-results").innerHTML = j.results.map((s, i) => renderResult(s, i, kind)).join("");
      $("search-results").querySelectorAll("button[data-i]").forEach((b) => {
        b.onclick = () => withBusy(b, () => trackShow(j.results[+b.dataset.i], kind));
      });
    } catch (e) { $("search-results").innerHTML = ""; flash(e.message); }
  });
}
function poster(img, title) {
  return img
    ? '<img src="' + esc(img) + '" alt="" width="62" height="88" loading="lazy" decoding="async">'
    : '<div class="poster-fallback">' + esc((title || "?")[0].toUpperCase()) + "</div>";
}
function renderResult(s, i, kind, label) {
  return '<div class="show">' + poster(s.image, s.title) +
    '<div><h3>' + esc(s.title) + '</h3>' +
    '<div class="kind-tag"><b>' + esc(kind) + '</b>' + (s.year ? " · " + esc(s.year) : "") +
    (s.total_eps ? " · " + s.total_eps + " eps" : "") + "</div>" +
    '<div style="margin-top:8px;"><button class="small" data-i="' + i + '">' + esc(label || "Track this") + '</button></div>' +
    "</div></div>";
}
async function trackShow(s, kind) {
  try {
    await api("track", { show: { ...s, kind } });
    flash("Added to your reel.", true);
    loadMyShows();
  } catch (e) { flash(e.message); }
}
$("btn-search").onclick = doSearch;
$("search-q").addEventListener("keydown", (e) => { if (e.key === "Enter") doSearch(); });

/* ---------------- my shows ---------------- */
function stripHTML(pct, indet, lit) {
  if (indet) return '<div class="strip indet" aria-hidden="true"></div>';
  return '<div class="strip' + (lit ? " lit" : "") + '" style="--fill:' +
    Math.max(0, Math.min(100, pct)) + '%" aria-hidden="true"></div>';
}
function knownTotals(s) {
  const map = seasonsMap(s);
  if (!map) return null;
  let total = 0, done = 0;
  Object.keys(map).forEach((k) => {
    const n = +map[k]; total += n;
    if (+k < s.season) done += n;
    else if (+k === s.season) done += Math.min(s.episode, n);
  });
  return { total, done };
}
function seasonsMap(s) {
  if (!s.seasons) return null;
  try {
    const m = typeof s.seasons === "string" ? JSON.parse(s.seasons) : s.seasons;
    return m && Object.keys(m).length ? m : null;
  } catch (e) { return null; }
}
function pctFor(s) {
  const map = seasonsMap(s);
  if (map) {
    let total = 0, done = 0;
    Object.keys(map).forEach((k) => {
      const n = +map[k]; total += n;
      if (+k < s.season) done += n;
      else if (+k === s.season) done += Math.min(s.episode, n);
    });
    return total ? (done / total) * 100 : null;
  }
  if (s.total_eps) return (s.episode / s.total_eps) * 100;
  return null;
}
function selectorsHTML(s) {
  const map = seasonsMap(s);
  const seasonNums = map ? Object.keys(map).map(Number).sort((a, b) => a - b) : null;
  let sOpts = "";
  if (seasonNums) {
    seasonNums.forEach((n) => {
      sOpts += '<option value="' + n + '"' + (n === s.season ? " selected" : "") + ">Season " + n + "</option>";
    });
  } else {
    const maxS = Math.max(25, s.season);
    for (let i = 1; i <= maxS; i++)
      sOpts += '<option value="' + i + '"' + (i === s.season ? " selected" : "") + ">Season " + i + "</option>";
  }
  const maxE = map ? (+map[s.season] || 24) : (s.total_eps || 60);
  const epCap = Math.max(maxE, s.episode) + (s.airing === 1 ? 5 : 0);
  let eOpts = '<option value="0"' + (s.episode === 0 ? " selected" : "") + ">Not started</option>";
  for (let i = 1; i <= epCap; i++)
    eOpts += '<option value="' + i + '"' + (i === s.episode ? " selected" : "") + ">Episode " + i +
      (i > maxE ? " (new)" : "") + "</option>";
  return '<div class="stepper">' +
    '<select data-sel="season" data-id="' + s.id + '" aria-label="Season">' + sOpts + "</select>" +
    '<select data-sel="episode" data-id="' + s.id + '" aria-label="Episode">' + eOpts + "</select>" +
    "</div>";
}
function plexUrl(key) {
  const m = ME && ME.plex && ME.plex.machine;
  if (!m || !key) return null;
  return "https://app.plex.tv/desktop/#!/server/" + m + "/details?key=" +
    encodeURIComponent("/library/metadata/" + key);
}
function renderMyShow(s) {
  const isMovie = s.kind === "movie";
  let controls, strip;
  if (isMovie) {
    strip = stripHTML(s.watched ? 100 : 0, false);
    controls = '<div class="stepper">' +
      '<button class="' + (s.watched ? "" : "ghost") + '" data-act="toggle" data-id="' + s.id + '">' +
      (s.watched ? "Watched ✓" : "Mark watched") + "</button></div>";
  } else {
    const map = seasonsMap(s);
    const pct = pctFor(s);
    const kt = knownTotals(s);
    const caughtUp = s.airing === 1 && kt && kt.total > 0 && kt.done >= kt.total;
    strip = pct === null ? "" : stripHTML(pct, false, caughtUp);
    const airingNote = s.airing === 1
      ? '<div class="airing-note">' + (caughtUp ? "Caught up — currently airing" : "Currently airing") + "</div>"
      : "";
    controls = (map ? selectorsHTML(s) :
      '<div class="stepper">' +
      '<label class="switch">S&nbsp;<input type="number" min="1" inputmode="numeric" class="numin" data-num="season" data-id="' + s.id + '" value="' + s.season + '" aria-label="Season"></label>' +
      '<label class="switch">E&nbsp;<input type="number" min="0" inputmode="numeric" class="numin" data-num="episode" data-id="' + s.id + '" value="' + s.episode + '" aria-label="Episode"></label>' +
      (s.airing === 1 ? "" : '<span class="muted small">no episode data yet</span>') +
      "</div>") + airingNote;
  }
  const stat = s.status || "watching";
  const statusSel = '<select data-status="' + s.id + '" aria-label="Status">' +
    [["watching", "Watching"], ["watched", "Watched"], ["stalled", "Stalled"]].map((o) =>
      '<option value="' + o[0] + '"' + (o[0] === stat ? " selected" : "") + ">" + o[1] + "</option>").join("") +
    "</select>";
  let plexBits = "";
  if (ME && ME.plex && ME.plex.connected && stat === "watching") {
    plexBits = '<button class="ghost tinybtn" data-act="plexsync" data-id="' + s.id + '">Sync Plex</button>' +
      (s.plex_key
        ? '<label class="switch"><input type="checkbox" data-auto="' + s.id + '"' +
          (s.plex_auto ? " checked" : "") + '> auto</label>'
        : "");
  }
  const purl = plexUrl(s.plex_key);
  const linked = (h) => purl
    ? '<a class="plexlink" href="' + purl + '" target="_blank" rel="noopener" title="Open in Plex">' + h + "</a>"
    : h;
  const nhBadge = s.plex_key
    ? '<img class="nh-badge" src="https://nighthawk.club/wp-content/uploads/2020/03/cropped-plexnighthawk-2000-1-300x300.png" alt="" title="On our Plex server" loading="lazy">'
    : "";
  let roomPill = "";
  if (s.rooms && s.rooms.length === 1) {
    roomPill = '<button class="roompill" data-goroom="' + s.rooms[0].id + '" title="Open this room">' +
      "&#9673; " + esc(s.rooms[0].name) + "</button>";
  } else if (s.rooms && s.rooms.length > 1) {
    roomPill = '<select class="roompill" data-goroomsel="' + s.id + '" aria-label="Rooms watching this">' +
      '<option value="">&#9673; In ' + s.rooms.length + " rooms…</option>" +
      s.rooms.map((r) => '<option value="' + r.id + '">' + esc(r.name) + "</option>").join("") +
      "</select>";
  }
  return '<div class="show" data-card="' + s.id + '">' + linked(poster(s.image, s.title)) +
    "<div><h3>" + linked(esc(s.title)) + "</h3>" +
    '<div class="kind-tag">' + nhBadge + "<b>" + esc(s.kind) + "</b>" + (s.year ? " · " + esc(s.year) : "") + "</div>" +
    strip + controls +
    (roomPill ? '<div class="roomrow">' + roomPill + "</div>" : "") +
    '<div class="card-tools">' + statusSel + plexBits +
    '<span class="spacer"></span>' +
    '<button class="ghost tinybtn" data-act="untrack" data-id="' + s.id + '">Remove</button></div>' +
    "</div></div>";
}
let MY = [];
function normalizeShow(s) {
  return { ...s, id: +s.id, season: +s.season, episode: +s.episode,
           watched: +s.watched, total_eps: s.total_eps ? +s.total_eps : null,
           status: s.status || "watching", plex_key: s.plex_key || null,
           plex_auto: +s.plex_auto || 0,
           rooms: Array.isArray(s.rooms) ? s.rooms : [],
           airing: s.airing === null || s.airing === undefined ? null : +s.airing };
}
function renderMyList() {
  const active = MY.filter((s) => (s.status || "watching") === "watching");
  const vault = MY.filter((s) => (s.status || "watching") !== "watching");
  $("my-shows").innerHTML = active.map(renderMyShow).join("");
  $("my-shows-empty").classList.toggle("hidden", active.length > 0);
  $("vault-sec").classList.toggle("hidden", vault.length === 0);
  $("vault").innerHTML = vault.map(renderMyShow).join("");
}
async function loadMyShows() {
  await Promise.allSettled([...PENDING]);   // never fetch a reel older than your own edits
  const seq = EDITS;
  let j;
  try { j = await api("my_shows"); }
  catch (e) { flash("Couldn't refresh your reel — " + e.message); renderMyList(); return; }
  if (seq !== EDITS) return loadMyShows();   // you changed something mid-fetch: go again
  MY = j.shows.map(normalizeShow);
  renderMyList();
  cacheWrite();
}
function updateCard(s) {
  const card = document.querySelector('#my-shows [data-card="' + s.id + '"], #vault [data-card="' + s.id + '"]');
  if (card) card.outerHTML = renderMyShow(s);
}
function saveProgress(s) {   // fire-and-forget: UI already updated
  trackSave(api("progress", { show_id: s.id, season: s.season, episode: s.episode, watched: s.watched }))
    .then(cacheWrite, (e) => flash(e.message));
}
function reelChange(e) {
  const st = e.target.closest("select[data-status]");
  if (st) {
    const s = MY.find((x) => x.id === +st.dataset.status);
    if (!s) return;
    s.status = st.value;
    renderMyList();   // card moves between reel and vault instantly
    trackSave(api("progress_status", { show_id: s.id, status: st.value }))
      .then(cacheWrite, (e2) => flash(e2.message));
    return;
  }
  const rs = e.target.closest("select[data-goroomsel]");
  if (rs) {
    const gid = +rs.value;
    rs.value = "";
    if (gid) openRoom(gid);
    return;
  }
  const ni = e.target.closest("input[data-num]");
  if (ni) {
    const s = MY.find((x) => x.id === +ni.dataset.id);
    if (!s) return;
    const v = parseInt(ni.value, 10);
    if (isNaN(v)) return;
    if (ni.dataset.num === "season") s.season = Math.max(1, v);
    else s.episode = Math.max(0, v);
    ni.value = ni.dataset.num === "season" ? s.season : s.episode;
    saveProgress(s);
    return;
  }
  const au = e.target.closest("input[data-auto]");
  if (au) {
    const s = MY.find((x) => x.id === +au.dataset.auto);
    if (!s) return;
    s.plex_auto = au.checked ? 1 : 0;
    trackSave(api("plex_auto_set", { show_id: s.id, on: au.checked }))
      .then(cacheWrite, (e2) => flash(e2.message));
    return;
  }
  const sel = e.target.closest("select[data-sel]");
  if (!sel) return;
  const s = MY.find((x) => x.id === +sel.dataset.id);
  if (!s) return;
  if (sel.dataset.sel === "season") { s.season = +sel.value; s.episode = 0; }
  else s.episode = +sel.value;
  updateCard(s);
  saveProgress(s);
}
function reelClick(e) {
  const rp = e.target.closest("[data-goroom]");
  if (rp) { openRoom(+rp.dataset.goroom); return; }
  const b = e.target.closest("button[data-act]");
  if (!b) return;
  const s = MY.find((x) => x.id === +b.dataset.id);
  if (!s) return;
  if (b.dataset.act === "toggle") {
    s.watched = s.watched ? 0 : 1;
    updateCard(s);
    saveProgress(s);
  } else if (b.dataset.act === "plexsync") {
    openPlexSync(s.id);
  } else if (b.dataset.act === "untrack") {
    if (!confirm("Remove “" + s.title + "” from your reel?")) return;
    MY = MY.filter((x) => x.id !== s.id);
    renderMyList();
    trackSave(api("untrack", { show_id: s.id })).then(cacheWrite, (e2) => flash(e2.message));
  }
}
["my-shows", "vault"].forEach((id) => {
  $(id).addEventListener("change", reelChange);
  $(id).addEventListener("click", reelClick);
});

/* ---------------- rooms ---------------- */
let GROUPS = [];
async function loadRooms() {
  const j = await api("groups").catch(() => null);
  if (!j) return;   // keep what's on screen
  if (JSON.stringify(j.groups) === JSON.stringify(GROUPS)) return;
  GROUPS = j.groups;
  renderRooms();
  cacheWrite();
}
/* Back to the rooms list: paint what we have now, refresh behind it. */
function showRoomsList(droppedId) {
  if (droppedId) GROUPS = GROUPS.filter((g) => +g.id !== +droppedId);
  selectTab("rooms");
  renderRooms();
  loadRooms();
}
function renderRooms() {
  const gs = GROUPS;
  $("rooms-empty").classList.toggle("hidden", gs.length > 0);
  $("rooms-list").innerHTML = gs.map((g) =>
    '<div class="card" style="cursor:pointer;" data-gid="' + g.id + '" role="button" tabindex="0">' +
    '<div class="row" style="justify-content:space-between;">' +
    "<div><b>" + esc(g.name) + "</b>" +
    '<div class="kind-tag">' + (g.is_direct == 1 ? "<b>1:1 share</b>" : "<b>room</b> · " + g.member_count + " seated") + "</div></div>" +
    '<span class="muted">&rarr;</span></div>' +
    (g.posters && g.posters.length
      ? '<div class="room-strip">' + g.posters.map((p) =>
          '<img src="' + esc(p) + '" alt="" width="34" height="48" loading="lazy" decoding="async">').join("") + "</div>"
      : "") +
    "</div>").join("");
  $("rooms-list").querySelectorAll("[data-gid]").forEach((el) => {
    const open = () => openRoom(+el.dataset.gid);
    el.onclick = open;
    el.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); open(); } };
  });
}
$("btn-create-room").onclick = (e) => {
  const name = $("new-room-name").value.trim();
  if (!name) { flash("Give the room a name."); return; }
  withBusy(e.currentTarget, async () => {
    try {
      const j = await api("group_create", { name });
      $("new-room-name").value = "";
      await openRoom(j.group_id);
    } catch (e2) { flash(e2.message); }
  });
};
$("btn-direct").onclick = (e) => {
  const username = $("direct-name").value.trim();
  if (!username) { flash("Whose name?"); return; }
  withBusy(e.currentTarget, async () => {
    try {
      const j = await api("direct_create", { username });
      $("direct-name").value = "";
      if (j.existing) flash("You two already share — opening it.", true);
      await openRoom(j.group_id);
    } catch (e2) { flash(e2.message); }
  });
};
$("btn-join").onclick = (e) => {
  const code = $("join-code").value.trim();
  if (!code) { flash("Enter the invite code."); return; }
  withBusy(e.currentTarget, async () => {
    try {
      const j = await api("group_join", { code });
      $("join-code").value = "";
      await openRoom(j.group_id);
    } catch (e2) { flash(e2.message); }
  });
};

/* ---------------- members ---------------- */
async function doMemberSearch() {
  loadingIn($("members-list"));
  try {
    const j = await api("user_search", { q: $("member-q").value.trim() });
    if (!j.users.length) {
      $("members-list").innerHTML = '<p class="muted">No one found by that name yet.</p>';
      return;
    }
    const rooms = GROUPS.filter((g) => +g.is_direct !== 1);
    $("members-list").innerHTML = j.users.map((m) =>
      '<div class="card"><div class="row" style="justify-content:space-between;">' +
      "<b>" + esc(m.name) + "</b>" +
      '<div class="row">' +
      (rooms.length
        ? '<select data-roomsel="' + m.id + '" style="width:auto;">' +
          rooms.map((g) => '<option value="' + g.id + '">' + esc(g.name) + "</option>").join("") +
          '</select><button class="ghost" data-addroom="' + m.id + '">Add to room</button>'
        : "") +
      '<button data-share="' + m.id + '">1:1 share</button>' +
      "</div></div></div>").join("");
    $("members-list").querySelectorAll("[data-addroom]").forEach((b) => {
      b.onclick = () => withBusy(b, async () => {
        const user = j.users.find((x) => +x.id === +b.dataset.addroom);
        const sel = $("members-list").querySelector('[data-roomsel="' + b.dataset.addroom + '"]');
        if (!user || !sel) return;
        try {
          await api("group_add", { group_id: +sel.value, username: user.name });
          flash("Added " + user.name + " to the room.", true);
        } catch (e) { flash(e.message); }
      });
    });
    $("members-list").querySelectorAll("[data-share]").forEach((b) => {
      b.onclick = () => withBusy(b, async () => {
        const user = j.users.find((x) => +x.id === +b.dataset.share);
        if (!user) return;
        try {
          const r = await api("direct_create", { username: user.name });
          await openRoom(r.group_id);
        } catch (e) { flash(e.message); }
      });
    });
  } catch (e) { $("members-list").innerHTML = ""; flash(e.message); }
}
$("btn-member-search").onclick = (e) => withBusy(e.currentTarget, doMemberSearch);
$("member-q").addEventListener("keydown", (e) => { if (e.key === "Enter") doMemberSearch(); });

/* ---------------- room detail ---------------- */
function progLabel(p, kind) {
  if (!p) return '<span class="ahead">not started</span>';
  if (kind === "movie") return p.watched ? "Watched ✓" : '<span class="behind">not yet</span>';
  return "S" + p.season + " · E" + p.episode;
}
function cmpProg(a, b) { return a.season !== b.season ? a.season - b.season : a.episode - b.episode; }
function roomPct(show, p) {
  if (show.kind === "movie") return +p.watched ? 100 : 0;
  const map = seasonsMap(show);
  if (!map) return null;
  let total = 0, done = 0;
  Object.keys(map).forEach((k) => {
    const n = +map[k]; total += n;
    if (+k < p.season) done += n;
    else if (+k === p.season) done += Math.min(p.episode, n);
  });
  return total ? Math.min(100, (done / total) * 100) : null;
}
function posLabel(kind, p) {
  if (!p) return "not started";
  if (kind === "movie") return +p.watched ? "Watched" : "Not watched";
  return "S" + p.season + " · E" + p.episode;
}
async function openRoom(gid) {
  const fresh = !CURRENT_ROOM || +CURRENT_ROOM.group.id !== +gid || $("pane-room").classList.contains("hidden");
  if (fresh) {
    selectTab("rooms");
    $("pane-rooms").classList.add("hidden");
    $("pane-room").classList.remove("hidden");
    $("room-kind").textContent = "Taking your seat…";
    $("room-name").textContent = "";
    $("room-members").innerHTML = "";
    $("room-code").classList.add("hidden");
    $("programme-card").classList.add("hidden");
    $("sync-card").classList.add("hidden");
    loadingIn($("room-shows"));
  }
  try {
    const j = await api("group_detail", { group_id: gid });
    CURRENT_ROOM = j;
    renderRoom();
    selectTab("rooms");
    $("pane-rooms").classList.add("hidden");
    $("pane-room").classList.remove("hidden");
  } catch (e) {
    flash(e.message);
    showRoomsList();
  }
}
function renderRoom() {
  const { group: g, members, shows, you } = CURRENT_ROOM;
  const isCreator = +g.created_by === +you;
  const isDirect = +g.is_direct === 1;
  $("room-kind").textContent = isDirect ? "One-to-one share" : "Screening room";
  $("room-name").textContent = g.name;
  const codeEl = $("room-code");
  codeEl.classList.toggle("hidden", isDirect);
  $("btn-invite-link").classList.toggle("hidden", isDirect);
  if (!isDirect) {
    codeEl.textContent = g.code;
    codeEl.onclick = () => copyText(g.code, "Invite code copied — hand it out.");
    $("btn-invite-link").onclick = () =>
      copyText(inviteLink(g.code), "Invite link copied — anyone who opens it joins this room.");
  }
  const isPh = (m) => +m.placeholder === 1;
  // placeholders are managed by the room creator and whoever added them
  const managesPh = (m) => isPh(m) && (isCreator || +m.ph_owner === +you);
  const joined = members.filter((m) => !isPh(m));
  $("room-members").innerHTML = members.map((m) => {
    const removable = !isDirect && +m.id !== +you && (isCreator || managesPh(m));
    return '<span class="chip' + (isPh(m) ? " ph" : "") + '">' + esc(m.name) +
      (isPh(m) ? ' <span class="tag">placeholder</span>' : "") +
      (+m.id === +you ? ' <span class="muted small">(you)</span>' : "") +
      (managesPh(m) && joined.length
        ? ' <button class="merge" title="Merge into someone who has joined" aria-label="Merge ' + esc(m.name) +
          ' into a member" data-merge="' + m.id + '">&#8644;</button>' : "") +
      (removable ? ' <button class="x" title="Remove" aria-label="Remove ' + esc(m.name) + '" data-rm="' + m.id + '">&times;</button>' : "") +
      "</span>";
  }).join("");
  $("room-members").querySelectorAll("[data-rm]").forEach((b) => {
    b.onclick = async () => {
      const m = members.find((x) => +x.id === +b.dataset.rm);
      if (!confirm(m && isPh(m)
        ? "Remove the placeholder “" + m.name + "”? Their tracked progress goes with them."
        : "Remove this person from the room?")) return;
      await api("group_remove", { group_id: g.id, user_id: +b.dataset.rm }).catch((e) => flash(e.message));
      openRoom(g.id);
    };
  });
  $("room-members").querySelectorAll("[data-merge]").forEach((b) => {
    b.onclick = () => openMerge(members.find((x) => +x.id === +b.dataset.merge));
  });
  $("room-add-row").classList.toggle("hidden", isDirect);
  $("room-ph-row").classList.toggle("hidden", isDirect);
  $("btn-delete-room").classList.toggle("hidden", !isCreator);

  /* programme panel (rooms only) */
  $("programme-card").classList.toggle("hidden", isDirect);
  if (!isDirect) {
    const inRoom = new Set(shows.map((s) => +s.id));
    const picks = MY.filter((s) => !inRoom.has(+s.id));
    $("room-reel-pick").innerHTML = picks.length
      ? picks.map((s) => '<option value="' + s.id + '">' + esc(s.title) + "</option>").join("")
      : '<option value="">Your whole reel is already on the programme</option>';
    $("room-reel-pick").disabled = !picks.length;
    $("btn-room-reel-add").disabled = !picks.length;
    $("room-search-results").innerHTML = "";
  }

  /* projectionist panel */
  $("sync-card").classList.toggle("hidden", !shows.length);
  if (shows.length) {
    $("sync-show").innerHTML = shows.map((s) =>
      '<option value="' + s.id + '">' + esc(s.title) + "</option>").join("");
    $("sync-target").innerHTML = '<option value="all">Everyone</option>' +
      members.map((m) => '<option value="' + m.id + '">' + esc(m.name) +
        (+m.id === +you ? " (you)" : "") + (isPh(m) ? " (placeholder)" : "") + "</option>").join("");
    syncPanelFill();
  }

  /* programme cards */
  if (!shows.length) {
    $("room-shows").innerHTML = '<p class="muted">' + (isDirect
      ? "Neither of you is tracking anything yet — titles appear as you add them to your reels."
      : "Nothing on the programme yet. Add titles above, build it out, then hand out the invite code.") + "</p>";
  } else {
    const active = [], finished = [];
    shows.forEach((s) => {
      const trackers = members.filter((m) => s.progress[m.id]);
      let done = false;
      if (trackers.length) {
        const pcts = trackers.map((m) => roomPct(s, s.progress[m.id]));
        done = pcts.every((pc) => pc !== null && pc >= 100) && +s.airing !== 1;
      }
      (done ? finished : active).push(s);
    });
    const roomCard = (s, idx, vaulted) => {
      const trackers = members.filter((m) => s.progress[m.id]);
      const isMovie = s.kind === "movie";
      const map = seasonsMap(s);
      // group members standing on the same spot into one pin
      const spots = {};
      trackers.forEach((m) => {
        const p = s.progress[m.id];
        const kk = isMovie ? "w" + (+p.watched) : p.season + ":" + p.episode;
        if (!spots[kk]) spots[kk] = { pct: roomPct(s, p), names: [], label: posLabel(s.kind, p), me: false, p };
        spots[kk].names.push(m.name);
        if (+m.id === +you) spots[kk].me = true;
      });
      const positions = Object.values(spots);
      const started = positions.some((pp) => isMovie ? pp.pct > 0 : (pp.p.season > 1 || pp.p.episode > 0));
      const allSync = trackers.length >= 2 && positions.length === 1 && started;
      // filled portion of the strip = the point EVERYONE has reached (the safe zone)
      let fill = null;
      if (trackers.length) {
        fill = 100;
        for (const pp of positions) {
          if (pp.pct === null) { fill = null; break; }
          fill = Math.min(fill, pp.pct);
        }
      }
      const lit = (allSync || (fill !== null && fill >= 100)) && started;
      const bar = fill === null ? "" :
        '<div class="barwrap">' + stripHTML(fill, false, lit) +
        positions.filter((pp) => pp.pct !== null).map((pp) =>
          '<span class="pin' + (pp.me ? " me" : "") + '" style="left:' + pp.pct.toFixed(1) + '%" tabindex="0">' +
          '<span class="pin-tip">' + esc(pp.names.join(", ")) + " — " + esc(pp.label) + "</span></span>").join("") +
        "</div>";
      let note;
      if (!trackers.length) note = '<div class="small muted">no one tracking yet</div>';
      else if (allSync) note = '<div class="airing-note">All in sync — ' + esc(positions[0].label) + "!</div>";
      else if (isMovie) {
        const waiting = trackers.filter((m) => !+s.progress[m.id].watched).map((m) => m.name);
        note = '<div class="small muted">' + (waiting.length ? "waiting on " + esc(waiting.join(", ")) : "everyone&#39;s seen it") + "</div>";
      } else {
        let min = null;
        trackers.forEach((m) => { const p = s.progress[m.id]; if (!min || cmpProg(p, min) < 0) min = p; });
        note = '<div class="small muted">Safe through S' + min.season + " · E" + min.episode + "</div>";
      }
      if (fill === null && trackers.length) {   // no structure data — list positions as text
        note += '<div class="small muted">' + trackers.map((m) =>
          esc(m.name) + ": " + esc(posLabel(s.kind, s.progress[m.id]))).join(" · ") + "</div>";
      }
      if (+s.airing === 1) note += '<div class="airing-note">Currently airing</div>';
      const tools = '<div class="card-tools">' +
        (!s.progress[you] ? '<button class="ghost tinybtn" data-trackx="' + s.id + '">+ track</button>' : "") +
        '<span class="spacer"></span>' +
        (!isDirect && !vaulted
          ? '<button class="ghost tinybtn" data-move="-1" data-sid="' + s.id + '" aria-label="Move up">&uarr;</button>' +
            '<button class="ghost tinybtn" data-move="1" data-sid="' + s.id + '" aria-label="Move down">&darr;</button>'
          : "") +
        (!isDirect ? '<button class="pull" title="Pull from programme" aria-label="Pull from programme" data-pull="' + s.id + '">&times;</button>' : "") +
        "</div>";
      const purl = plexUrl(s.plex_key);
      const linked = (h) => purl
        ? '<a class="plexlink" href="' + purl + '" target="_blank" rel="noopener" title="Open in Plex">' + h + "</a>"
        : h;
      const badge = s.plex_key
        ? '<img class="nh-badge" src="https://nighthawk.club/wp-content/uploads/2020/03/cropped-plexnighthawk-2000-1-300x300.png" alt="" title="On our Plex server" loading="lazy">'
        : "";
      const seat = (!isDirect && !vaulted)
        ? '<span class="queue-num">' + String(idx + 1).padStart(2, "0") + "</span>" : "";
      return '<div class="show">' + linked(poster(s.image, s.title)) +
        "<div>" + seat + "<h3>" + linked(esc(s.title)) + "</h3>" +
        '<div class="kind-tag">' + badge + "<b>" + esc(s.kind) + "</b>" + (s.year ? " · " + esc(s.year) : "") + "</div>" +
        bar + note + tools + "</div></div>";
    };
    let html = '<div class="grid">' + active.map((s, i) => roomCard(s, i, false)).join("") + "</div>";
    if (finished.length) {
      html += '<p class="eyebrow" style="margin-top:22px;">Finished — room vault</p>' +
        '<div class="grid vault">' + finished.map((s, i) => roomCard(s, i, true)).join("") + "</div>";
    }
    $("room-shows").innerHTML = html;
    $("room-shows").querySelectorAll("[data-move]").forEach((b) => {
      b.onclick = () => moveShow(+b.dataset.sid, +b.dataset.move);
    });
    $("room-shows").querySelectorAll("[data-pull]").forEach((b) => {
      b.onclick = () => {
        if (!confirm("Pull this title from the room's programme? (No one's personal progress is deleted.)")) return;
        withBusy(b, async () => {
          try {
            await api("room_show_remove", { group_id: CURRENT_ROOM.group.id, show_id: +b.dataset.pull });
            openRoom(CURRENT_ROOM.group.id);
          } catch (e) { flash(e.message); }
        });
      };
    });
    $("room-shows").querySelectorAll("[data-trackx]").forEach((b) => {
      b.onclick = () => withBusy(b, async () => {
        try {
          await api("track_existing", { show_id: +b.dataset.trackx });
          loadMyShows();
          openRoom(CURRENT_ROOM.group.id);
        } catch (e) { flash(e.message); }
      });
    });
  }
}
$("btn-back").onclick = () => showRoomsList();
$("btn-rename").onclick = (e) => {
  const name = prompt("New room name:", CURRENT_ROOM.group.name);
  if (!name) return;
  withBusy(e.currentTarget, async () => {
    await api("group_rename", { group_id: CURRENT_ROOM.group.id, name }).catch((e2) => flash(e2.message));
    await openRoom(CURRENT_ROOM.group.id);
  });
};
$("btn-room-add").onclick = (e) => {
  const username = $("room-add-name").value.trim();
  if (!username) return;
  withBusy(e.currentTarget, async () => {
    try {
      await api("group_add", { group_id: CURRENT_ROOM.group.id, username });
      $("room-add-name").value = "";
      await openRoom(CURRENT_ROOM.group.id);
    } catch (e2) { flash(e2.message); }
  });
};
function addPlaceholder() {
  const name = $("room-ph-name").value.trim();
  if (!name) { flash("Name the placeholder."); return; }
  withBusy($("btn-room-ph"), async () => {
    try {
      await api("placeholder_add", { group_id: CURRENT_ROOM.group.id, name });
      $("room-ph-name").value = "";
      flash(name + " has a seat — set their position with the projectionist.", true);
      await openRoom(CURRENT_ROOM.group.id);
    } catch (e2) { flash(e2.message); }
  });
}
$("btn-room-ph").onclick = addPlaceholder;
$("room-ph-name").addEventListener("keydown", (e) => { if (e.key === "Enter") addPlaceholder(); });
/* The real person joined: fold the placeholder's progress and seats into them. */
function openMerge(ph) {
  if (!ph || !CURRENT_ROOM) return;
  const gid = CURRENT_ROOM.group.id, you = CURRENT_ROOM.you;
  const joined = CURRENT_ROOM.members.filter((m) => +m.placeholder !== 1);
  SYNC = null;
  $("modal-title").textContent = "Merge placeholder — " + ph.name;
  $("modal-body").innerHTML =
    '<p class="small muted" style="margin-top:0;">Who did ' + esc(ph.name) + " turn out to be? Their progress moves to that member " +
    "(where both tracked a title, the further-along position wins), and that member takes this placeholder&#39;s " +
    "seat in every room it was in. The placeholder is then removed.</p>" +
    '<select id="merge-into" aria-label="Member to merge into">' + joined.map((m) =>
      '<option value="' + m.id + '"' + (m.name.toLowerCase() === ph.name.toLowerCase() ? " selected" : "") + ">" +
      esc(m.name) + (+m.id === +you ? " (you)" : "") + "</option>").join("") + "</select>" +
    '<div id="merge-err"></div>';
  const ap = $("modal-apply");
  ap.classList.remove("hidden", "apply-back");
  ap.textContent = "Merge";
  ap.onclick = (e) => withBusy(e.currentTarget, async () => {
    try {
      await api("placeholder_merge", { group_id: gid, placeholder_id: +ph.id, user_id: +$("merge-into").value });
      closeModal();
      flash(ph.name + " merged.", true);
      loadMyShows();   // in case it was merged into you
      await openRoom(gid);
    } catch (e2) {
      $("merge-err").innerHTML = '<div class="notice">' + esc(e2.message) + "</div>";
    }
  });
  $("modal-back").classList.remove("hidden");
}
$("btn-leave").onclick = (e) => {
  if (!confirm("Leave this room?")) return;
  withBusy(e.currentTarget, async () => {
    try {
      await api("group_remove", { group_id: CURRENT_ROOM.group.id, user_id: CURRENT_ROOM.you });
      showRoomsList(CURRENT_ROOM.group.id);
    } catch (e2) { flash(e2.message); }
  });
};
$("btn-delete-room").onclick = (e) => {
  if (!confirm("Close this room for everyone? This can't be undone.")) return;
  withBusy(e.currentTarget, async () => {
    try {
      await api("group_delete", { group_id: CURRENT_ROOM.group.id });
      showRoomsList(CURRENT_ROOM.group.id);
    } catch (e2) { flash(e2.message); }
  });
};

function moveShow(sid, dir) {
  const arr = CURRENT_ROOM.shows;
  const i = arr.findIndex((s) => +s.id === sid);
  const j = i + dir;
  if (i < 0 || j < 0 || j >= arr.length) return;
  [arr[i], arr[j]] = [arr[j], arr[i]];
  renderRoom();   // instant; save order in the background
  api("room_reorder", { group_id: CURRENT_ROOM.group.id, order: arr.map((s) => +s.id) })
    .catch((e) => flash(e.message));
}
function syncPanelFill() {
  if (!CURRENT_ROOM) return;
  const s = CURRENT_ROOM.shows.find((x) => +x.id === +$("sync-show").value);
  if (!s) return;
  const isMovie = s.kind === "movie";
  $("sync-season").classList.toggle("hidden", isMovie);
  $("sync-episode").classList.toggle("hidden", isMovie);
  $("sync-watched").classList.toggle("hidden", !isMovie);
  if (isMovie) return;
  const map = seasonsMap(s);
  const list = map ? Object.keys(map).map(Number).sort((a, b) => a - b)
                   : Array.from({ length: 25 }, (_, i) => i + 1);
  $("sync-season").innerHTML = list.map((n) => '<option value="' + n + '">S' + n + "</option>").join("");
  syncEpisodeFill();
}
function syncEpisodeFill() {
  if (!CURRENT_ROOM) return;
  const s = CURRENT_ROOM.shows.find((x) => +x.id === +$("sync-show").value);
  if (!s || s.kind === "movie") return;
  const map = seasonsMap(s);
  const season = +$("sync-season").value || 1;
  const maxE = map ? (+map[season] || 24) : (s.total_eps || 60);
  let h = '<option value="0">Not started</option>';
  for (let i = 1; i <= maxE; i++) h += '<option value="' + i + '">E' + i + "</option>";
  $("sync-episode").innerHTML = h;
}
$("sync-show").addEventListener("change", syncPanelFill);
$("sync-season").addEventListener("change", syncEpisodeFill);
$("btn-sync-apply").onclick = (e) => withBusy(e.currentTarget, async () => {
  if (!CURRENT_ROOM) return;
  const s = CURRENT_ROOM.shows.find((x) => +x.id === +$("sync-show").value);
  if (!s) return;
  const payload = { group_id: CURRENT_ROOM.group.id, show_id: +s.id, user_id: $("sync-target").value };
  if (s.kind === "movie") payload.watched = $("sync-watched").value === "1";
  else { payload.season = +$("sync-season").value; payload.episode = +$("sync-episode").value; }
  try {
    await api("room_set_progress", payload);
    flash("Positions updated.", true);
    loadMyShows();
    await openRoom(CURRENT_ROOM.group.id);
  } catch (e2) { flash(e2.message); }
});
$("btn-room-reel-add").onclick = (e) => {
  const sid = +$("room-reel-pick").value;
  if (!sid || !CURRENT_ROOM) return;
  withBusy(e.currentTarget, async () => {
    try {
      await api("room_show_add", { group_id: CURRENT_ROOM.group.id, show_id: sid });
      await openRoom(CURRENT_ROOM.group.id);
    } catch (e2) { flash(e2.message); }
  });
};
async function doRoomSearch() {
  const q = $("room-search-q").value.trim(), kind = $("room-search-kind").value;
  if (!q || !CURRENT_ROOM) return;
  await withBusy($("btn-room-search"), async () => {
    loadingIn($("room-search-results"), "Rolling film…");
    try {
      const j = await api("search", { q, kind });
      $("room-search-results").innerHTML = j.results.length
        ? j.results.map((s, i) => renderResult(s, i, kind, "Add to room")).join("")
        : '<p class="muted small">No matches — try another spelling or category.</p>';
      $("room-search-results").querySelectorAll("button[data-i]").forEach((b) => {
        b.onclick = () => withBusy(b, async () => {
          try {
            await api("room_show_add", { group_id: CURRENT_ROOM.group.id,
                                         show: { ...j.results[+b.dataset.i], kind } });
            $("room-search-q").value = "";
            await openRoom(CURRENT_ROOM.group.id);
          } catch (e) { flash(e.message); }
        });
      });
    } catch (e) { $("room-search-results").innerHTML = ""; flash(e.message); }
  });
}
$("btn-room-search").onclick = doRoomSearch;
$("room-search-q").addEventListener("keydown", (e) => { if (e.key === "Enter") doRoomSearch(); });

/* ---------------- plex sign-in & account ---------------- */
let PLEX_POLL = null;
function isInAppBrowser() {
  const ua = navigator.userAgent || "";
  // Discord/Slack/Messenger/Instagram/etc. webviews kill popups on Plex's "you can close this"
  if (/(Discord|Slack|FBAN|FBAV|Instagram|Twitter|Line\/|MicroMessenger|GSA\/)/i.test(ua)) return true;
  if (/Android/i.test(ua) && /; wv\)/i.test(ua)) return true;                       // Android WebView
  if (/iPhone|iPad/i.test(ua) && !/Safari/i.test(ua) && /AppleWebKit/i.test(ua)) return true;  // iOS webview
  return false;
}
async function plexFlow(link, waitEl) {
  if (isInAppBrowser()) return plexFlowSameTab(link, waitEl);
  let st;
  try {
    st = await api("plex_pin_start", { link: !!link });
  } catch (e) {
    waitEl.classList.add("hidden");
    flash(e.message);
    return;
  }
  const win = window.open(st.auth_url, "_blank", "noopener");
  if (!win) return plexFlowSameTab(link, waitEl);   // popup blocked
  waitEl.classList.remove("hidden");
  const started = Date.now();
  clearInterval(PLEX_POLL);
  // the button's spinner keeps turning until this promise settles
  await new Promise((done) => {
    PLEX_POLL = setInterval(async () => {
      if (Date.now() - started > 150000) {
        clearInterval(PLEX_POLL);
        waitEl.classList.add("hidden");
        flash("Plex sign-in timed out — give it another go.");
        return done();
      }
      try {
        const r = await api("plex_pin_check", { pin_id: st.pin_id, link: !!link });
        if (r.pending) return;
        clearInterval(PLEX_POLL);
        waitEl.classList.add("hidden");
        if (link) {
          const me = await api("me");
          ME = me.user;
          flash("Plex connected as " + (r.plex_username || "your account") + ".", true);
          loadMyShows();   // cards grow their Sync Plex buttons
          selectTab("you");
          refreshYou();
        } else {
          ME = { name: r.name };
          await enterMain();
        }
        done();
      } catch (e) {
        clearInterval(PLEX_POLL);
        waitEl.classList.add("hidden");
        flash(e.message);
        done();
      }
    }, 2500);
  });
}
/* Same-tab: Plex forwards the browser back to us, then we finish from the server-side pin. */
async function plexFlowSameTab(link, waitEl) {
  try {
    waitEl.classList.remove("hidden");
    const back = new URL(window.location.href);
    back.hash = "";
    back.searchParams.set("plexreturn", "1");
    const st = await api("plex_pin_start", { link: !!link, return_url: back.toString() });
    window.location.href = st.auth_url;
  } catch (e) {
    waitEl.classList.add("hidden");
    flash(e.message);
  }
}
async function resumePlex(quiet) {
  try {
    const r = await api("plex_pin_resume");
    if (r.pending) {   // approved too slowly, or Plex hasn't registered it yet
      if (!quiet) flash("Plex hasn't confirmed that sign-in yet — try once more.");
      return false;
    }
    ME = r.name ? { name: r.name } : ME;
    await enterMain();
    if (r.linked) {
      flash("Plex connected as " + (r.plex_username || "your account") + ".", true);
      selectTab("you");
      refreshYou();
    }
    return true;
  } catch (e) {
    if (!quiet) flash(e.message);
    return false;
  }
}
async function finishPlexReturn() {
  const u = new URL(window.location.href);
  if (!u.searchParams.has("plexreturn")) return false;
  u.searchParams.delete("plexreturn");
  history.replaceState(null, "", u.toString());
  // Plex can take a beat to mark the pin as authorized — give it a few tries
  for (let i = 0; i < 4; i++) {
    if (await resumePlex(true)) return true;
    await new Promise((r) => setTimeout(r, 1200));
  }
  flash("Plex sign-in didn't complete — tap the button to finish.");
  return false;
}
$("btn-plex-finish").onclick = (e) => withBusy(e.currentTarget, () => resumePlex(false));
$("btn-plex").onclick = (e) => withBusy(e.currentTarget, () => plexFlow(false, $("plex-wait")));
$("btn-plex-link").onclick = (e) => withBusy(e.currentTarget, () => plexFlow(true, $("plex-wait2")));
function paintAccount() {
  const p = ME && ME.plex;
  $("plex-status").innerHTML = p && p.connected
    ? 'Plex: <b style="color:var(--marquee)">' + esc(p.username || "connected") + "</b> ✓"
    : '<span class="muted">Plex not connected — connect to sync your watch history.</span>';
  $("btn-plex-link").classList.toggle("hidden", !!(p && p.connected));
  $("btn-plex-unlink").classList.toggle("hidden", !(p && p.connected));
  $("btn-plex-debug").classList.toggle("hidden", !(p && p.connected));
  $("btn-plex-pull").classList.toggle("hidden", !(p && p.connected));
}
$("btn-plex-unlink").onclick = (e) => withBusy(e.currentTarget, async () => {
  if (!confirm("Disconnect Plex? Auto-sync switches off for all your shows.")) return;
  try {
    await api("plex_disconnect");
    const me = await api("me"); ME = me.user;
    refreshYou();
    loadMyShows();
  } catch (e2) { flash(e2.message); }
});
async function refreshYou(force) {
  paintAccount();
  $("plex-conn-note").innerHTML = "";
  const p = ME && ME.plex;
  $("you-history-card").classList.toggle("hidden", !(p && p.connected));
  if (!(p && p.connected)) return;
  loadingIn($("you-history"), "Fetching your Plex history…");
  try {
    const h = await api("plex_history", { force: !!force });
    LAST_HISTORY = h.history;
    renderHistory(h.history, h.cached);
  } catch (e) {
    $("plex-conn-note").innerHTML =
      '<div class="notice">Plex is linked, but nothing is loading: ' + esc(e.message) + "</div>";
    $("you-history").innerHTML = "";
  }
}
let LAST_HISTORY = [];
function historyTracked(r) {
  const t = (r.type === "episode" ? (r.show || "") : (r.title || "")).toLowerCase();
  return MY.some((m) =>
    (m.plex_key && r.key && String(m.plex_key) === String(r.key)) ||
    m.title.toLowerCase() === t);
}
function ago(ts) {
  if (!ts) return "";
  const d = Math.floor((Date.now() / 1000 - ts) / 86400);
  return d < 1 ? "today" : d === 1 ? "yesterday" : d + "d ago";
}
function renderHistory(rows, cached) {
  const note = cached
    ? '<p class="small muted" style="margin:0 0 8px;">Cached from your last pull — Refresh gets live data.</p>' : "";
  $("you-history").innerHTML = note + (rows.length
    ? rows.map((r, i) => {
        const purl = plexUrl(r.key);
        const wrap = (h) => purl
          ? '<a class="plexlink" href="' + purl + '" target="_blank" rel="noopener" title="Open in Plex">' + h + "</a>"
          : h;
        const what = r.type === "episode"
          ? wrap("<b>" + esc(r.show || "?") + "</b>") + " S" + r.season + " · E" + r.episode +
            ' <span class="muted">— “' + esc(r.title) + "”</span>"
          : wrap("<b>" + esc(r.title) + "</b>");
        const action = !r.key ? "" : historyTracked(r)
          ? ' <span class="muted small">on your reel ✓</span>'
          : ' <button class="ghost tinybtn" data-htrack="' + i + '">+ track</button>';
        return '<div class="hist"><span class="muted small">' + ago(r.viewedAt) + "</span> &nbsp;" + what + action + "</div>";
      }).join("")
    : '<p class="muted">Plex reports no watch history for your account yet.</p>');
  $("you-history").querySelectorAll("[data-htrack]").forEach((b) => {
    b.onclick = () => withBusy(b, async () => {
      const r = rows[+b.dataset.htrack];
      try {
        await api("plex_history_track", {
          key: String(r.key),
          title: r.type === "episode" ? (r.show || "") : r.title,
          kind: r.type === "episode" ? "tv" : "movie"
        });
        flash("Tracking — position set straight from your Plex history.", true);
        await loadMyShows();
        renderHistory(LAST_HISTORY, cached);
      } catch (e2) { flash(e2.message); }
    });
  });
}
$("btn-history-refresh").onclick = (e) => withBusy(e.currentTarget, () => refreshYou(true));
$("btn-plex-pull").onclick = (e) => withBusy(e.currentTarget, async () => {
  try {
    const r = await api("plex_refresh_structures");
    let msg = "Pulled structure for " + r.updated + " title" + (r.updated !== 1 ? "s" : "") + " from Plex";
    if (r.matched) msg += " (" + r.matched + " newly matched)";
    flash(msg + ".", true);
    if (r.missed && r.missed.length) {
      $("plex-conn-note").innerHTML = '<div class="notice">Not found on Plex: ' +
        esc(r.missed.join(", ")) + ". Use each card&#39;s Sync Plex button to match those by hand.</div>";
    } else {
      $("plex-conn-note").innerHTML = "";
    }
    loadMyShows();
  } catch (e2) { flash(e2.message); }
});
$("btn-plex-debug").onclick = (e) => withBusy(e.currentTarget, async () => {
  loadingIn($("plex-conn-note"), "Testing every step…");
  try {
    const r = await api("plex_debug");
    $("plex-conn-note").innerHTML = r.steps.map((s) => {
      const ok = s.status >= 200 && s.status < 300;
      return '<div class="hist"><b style="color:' + (ok ? "var(--marquee)" : "#ff9f9f") + '">' +
        (s.status || "FAIL") + "</b> " + esc(s.step) +
        (s.body ? ' <span class="muted small" style="word-break:break-all;">' + esc(s.body) + "</span>" : "") +
        "</div>";
    }).join("");
  } catch (e2) { $("plex-conn-note").innerHTML = ""; flash(e2.message); }
});
$("btn-del-account").onclick = async () => {
  const typed = prompt('This permanently deletes your seat — progress, rooms, and shares included.\nType your name ("' + ME.name + '") to confirm:');
  if (typed === null) return;
  try {
    await api("account_delete", { confirm_name: typed });
    cacheClear();
    ME = null; CURRENT_ROOM = null; MY = []; GROUPS = [];
    flash("Your seat has been cleared. Goodbye.", true);
    showAuth();
  } catch (e) { flash(e.message); }
};

/* ---------------- plex sync modal ---------------- */
let SYNC = null;
function inviteLink(code) {
  const u = new URL(window.location.href);
  u.hash = "";
  u.searchParams.set("join", code);
  return u.toString();
}
function copyText(text, okMsg) {
  const done = () => flash(okMsg, true);
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(done).catch(() => prompt("Copy this:", text));
  } else {
    prompt("Copy this:", text);   // http or older browsers
  }
}
function closeModal() { $("modal-back").classList.add("hidden"); SYNC = null; }
$("modal-cancel").onclick = closeModal;
$("modal-back").addEventListener("click", (e) => { if (e.target === $("modal-back")) closeModal(); });
document.addEventListener("keydown", (e) => {
  if (e.key === "Escape" && !$("modal-back").classList.contains("hidden")) closeModal();
});
async function openPlexSync(showId, plexKey) {
  const s = MY.find((x) => x.id === showId);
  if (!s) return;
  $("modal-title").textContent = "Sync from Plex — " + s.title;
  $("modal-apply").classList.add("hidden");
  $("modal-back").classList.remove("hidden");
  loadingIn($("modal-body"), "Asking Plex…");
  try {
    const j = await api("plex_sync_preview", { show_id: showId, plex_key: plexKey || "" });
    if (!j.matched) { renderCandidates(showId, j.candidates); return; }
    SYNC = { showId, plexKey: j.plex_key, kind: j.kind, plex: j.plex };
    renderCompare(j);
  } catch (e) {
    $("modal-body").innerHTML = '<div class="notice">' + esc(e.message) + "</div>";
  }
}
function candButtons(cands) {
  return cands.map((c) =>
    '<button class="ghost small" style="margin:3px 6px 3px 0;" data-cand="' + esc(c.ratingKey) + '">' +
    esc(c.title) + (c.year ? " (" + esc(c.year) + ")" : "") + "</button>").join("");
}
function bindCands(showId, root) {
  root.querySelectorAll("[data-cand]").forEach((b) => {
    b.onclick = () => openPlexSync(showId, b.dataset.cand);
  });
}
function renderCandidates(showId, cands) {
  const s = MY.find((x) => x.id === showId);
  const intro = (cands && cands.length)
    ? '<p class="small muted">Couldn&#39;t auto-match — pick the right title, or search below:</p>' + candButtons(cands)
    : '<p class="muted">Couldn&#39;t auto-find this on your Plex server — search your library:</p>';
  $("modal-body").innerHTML = intro +
    '<div class="row" style="margin-top:10px;">' +
    '<input id="plex-manual-q" placeholder="Search your Plex library…" value="' + esc(s ? s.title : "") + '">' +
    '<button class="ghost" id="btn-plex-manual">Search</button></div>' +
    '<div id="plex-manual-out" style="margin-top:8px;"></div>';
  bindCands(showId, $("modal-body"));
  const go = () => withBusy($("btn-plex-manual"), async () => {
    try {
      const r = await api("plex_search", { q: $("plex-manual-q").value.trim(), kind: s ? s.kind : "tv" });
      $("plex-manual-out").innerHTML = r.candidates.length
        ? candButtons(r.candidates)
        : '<p class="small muted">Nothing on Plex matched that — try fewer words.</p>';
      bindCands(showId, $("plex-manual-out"));
    } catch (e2) { flash(e2.message); }
  });
  $("btn-plex-manual").onclick = go;
  $("plex-manual-q").addEventListener("keydown", (e) => { if (e.key === "Enter") go(); });
}
function fmtPos(kind, p, title) {
  if (!p) return "—";
  if (kind === "movie") return (p.watched ? "Watched ✓" : "Not watched") + (title ? " — “" + esc(title) + "”" : "");
  return "S" + p.season + " · E" + p.episode + (title ? " — “" + esc(title) + "”" : "");
}
function deltaWords(dS, dE) {
  const parts = [];
  if (dS) parts.push(Math.abs(dS) + " season" + (Math.abs(dS) !== 1 ? "s" : ""));
  if (dE) parts.push(Math.abs(dE) + " episode" + (Math.abs(dE) !== 1 ? "s" : ""));
  return parts.join(", ") || "position change";
}
function renderCompare(j) {
  let deltaHtml = "", canApply = true, backward = false;
  if (j.kind === "movie") {
    const cur = +j.current.watched, px = +j.plex.watched;
    if (cur === px) { deltaHtml = '<div class="delta fwd">Already in sync.</div>'; canApply = false; }
    else if (px && !cur) deltaHtml = '<div class="delta fwd">&#9650; This marks it watched.</div>';
    else { backward = true; deltaHtml = '<div class="delta back">&#9660; This would mark it NOT watched.</div>'; }
    $("modal-body").innerHTML =
      '<div class="cmp"><span class="lab">Current</span><span>' + fmtPos("movie", j.current) + "</span>" +
      '<span class="lab">From Plex</span><span>' + fmtPos("movie", j.plex, j.plex.title) + "</span></div>" + deltaHtml;
  } else if (!j.plex) {
    $("modal-body").innerHTML =
      '<div class="cmp"><span class="lab">Current</span><span>' + fmtPos(j.kind, j.current, j.current.title) + "</span>" +
      '<span class="lab">From Plex</span><span class="muted">no watched episodes yet</span></div>';
    canApply = false;
  } else {
    const dS = j.plex.season - j.current.season;
    const dE = j.plex.episode - j.current.episode;
    const fwd = dS > 0 || (dS === 0 && dE > 0);
    if (dS === 0 && dE === 0) { deltaHtml = '<div class="delta fwd">Already in sync.</div>'; canApply = false; }
    else if (fwd) deltaHtml = '<div class="delta fwd">&#9650; Moving forward: ' + deltaWords(dS, dE) + "</div>";
    else { backward = true; deltaHtml = '<div class="delta back">&#9660; This would move you BACK: ' + deltaWords(dS, dE) + "</div>"; }
    $("modal-body").innerHTML =
      '<div class="cmp"><span class="lab">Current</span><span>' + fmtPos(j.kind, j.current, j.current.title) + "</span>" +
      '<span class="lab">From Plex</span><span>' + fmtPos(j.kind, j.plex, j.plex.title) + "</span></div>" + deltaHtml;
  }
  const ap = $("modal-apply");
  ap.classList.toggle("hidden", !canApply);
  ap.classList.toggle("apply-back", backward);
  ap.textContent = backward ? "Apply anyway" : "Apply";
  ap.onclick = (e) => withBusy(e.currentTarget, async () => {
    try {
      const pay = { show_id: SYNC.showId, plex_key: SYNC.plexKey };
      if (SYNC.kind === "movie") pay.watched = +SYNC.plex.watched;
      else { pay.season = SYNC.plex.season; pay.episode = SYNC.plex.episode; }
      await api("plex_sync_apply", pay);
      closeModal();
      flash("Synced from Plex.", true);
      loadMyShows();   // the auto-sync toggle appears now that it's matched
    } catch (e2) { flash(e2.message); }
  });
}

boot();
})();
</script>
</body>
</html>
<?php
$watchsync_page = ob_get_clean();
$watchsync_etag = '"ws-' . md5($watchsync_page) . '"';
header('Cache-Control: private, no-cache');
header_remove('Pragma');
header_remove('Expires');
header('ETag: ' . $watchsync_etag);
if (str_replace('W/', '', trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $watchsync_etag) {
    http_response_code(304);
} else {
    echo $watchsync_page;
}
?>
<?php
exit;   // stop WordPress from rendering anything after the app
});
