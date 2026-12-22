=== WatchSync ===
Contributors: jongle
Tags: watch party, tv tracker, anime, plex, progress
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 1.2.0
License: WatchSync Source Available License

Keep the whole room on the same episode. Group watch-progress tracking for TV, anime and movies, with optional Plex sync.

== Description ==

Everyone tracks their own position; screening rooms show where the whole group is, so nobody gets spoiled. Optionally syncs each person's progress from their own Plex watch history.

The app lives at yoursite.com/?watchsync=1. Its accounts are separate from WordPress users.

Requires the PDO SQLite PHP extension and outbound HTTPS.

== Installation ==

1. If you used the Code Snippets version, deactivate that snippet first.
2. Plugins > Add New > Upload Plugin, choose watchsync.zip, then Activate.
3. Visit yoursite.com/?watchsync=1.
4. Optional: add a TMDB API key under Settings > WatchSync.
5. For automatic updates, add a read-only GitHub token under Settings > WatchSync.

An existing Code Snippets database (wp-content/uploads/watchsync.sqlite) is moved into a private folder on activation, keeping all accounts, rooms and progress.

== Changelog ==

= 1.2.0 =
* Automatic updates from the WatchSync GitHub releases (add a read-only GitHub token under Settings > WatchSync).

= 1.1.1 =
* Anime search works again: now uses AniList, replacing the Jikan API that shut down in October 2026. Anime already tracked is unaffected.

= 1.1.0 =
* Placeholder members: add people to a room without an account, then merge them into the real person when they join.
* Faster loading: one request for first paint, cached reel on repeat visits, no session queueing behind Plex, starts before the theme loads.

= 1.0.0 =
* First release as a WordPress plugin.

Built by Jongle - https://jongle.me
