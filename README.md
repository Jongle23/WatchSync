# Nighthawk Watch Sync

*Keep the whole room on the same episode.*

A single-file group watch-progress tracker for TV, anime and movies. Everyone
tracks their own position; rooms show where the whole group is, so nobody gets
spoiled. Optionally syncs each person's progress from their own Plex watch
history.

Built for [nighthawk.club](https://nighthawk.club). No framework, no build step,
no dependencies — PHP + SQLite + vanilla JS in one file.

## What it does

- **Track anything** — TV, anime and movies, searched from TVmaze, MyAnimeList
  (Jikan), TMDB and iTunes, with real season/episode structure.
- **Screening rooms** — named groups with invite links, a shared programme you
  can build and reorder before anyone joins, and 1:1 shares that mirror two
  reels automatically.
- **See the whole room** — each title's progress bar carries a pin per member;
  the filled portion is the point *everyone* has reached ("safe through"), and
  the bar lights up when everybody's in sync.
- **Plex integration** — sign in with Plex, sync any show from your own watch
  history with a before/after confirmation, and optionally keep it updating
  daily and at sign-in (forward-only, so group viewings are never clobbered).
- **Stay organised** — watched/stalled statuses archive finished shows to a
  vault, airing shows get live-status treatment, and anything on the server is
  badged and deep-links into Plex.

## Install

### WordPress (Code Snippets) — current deployment

1. Open `dist/watchsync-snippet.php`.
2. Copy everything **except the opening `<?php` line**.
3. WordPress → Snippets → Add New → PHP, paste, set **Run snippet everywhere**,
   activate.
4. Visit `https://yoursite.com/?watchsync=1`.

Database lands at `wp-content/uploads/watchsync.sqlite`.

### Standalone PHP host

1. Upload `watchsync.php` to a folder as `index.php` (e.g. `/sync/`).
2. Visit `https://yoursite.com/sync/`.

Database is created beside the file. Faster than the snippet route, and
independent of WordPress.

### Optional

Paste a free [TMDB API key](https://www.themoviedb.org/settings/api) into the
`TMDB_API_KEY` constant at the top for better movie and TV search. Everything
else works without any key.

## Requirements

PHP 8 with PDO SQLite, and outbound HTTPS. A writable directory for the database.
Plex features additionally need the web host to be able to reach the Plex server
(remote access on, port reachable).

## Development

Edit `watchsync.php` only — the snippet build is generated:

```bash
python3 build.py          # regenerate dist/ and lint both builds
python3 build.py --check  # fail if dist/ is stale
```

See [CLAUDE.md](CLAUDE.md) for architecture, the Plex integration's many
gotchas, and conventions before making changes.
