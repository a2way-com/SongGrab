# SongGrab Compose App

SongGrab downloads YouTube and YouTube Music links as M4A files. Share a link to it from Android's share sheet, or paste one into its installable PWA; a single background worker expands playlists, downloads the best audio stream, then runs the Songbook engine as an added-value pass to find cover art, lyrics and the rest of the metadata and write each finished file to a separate output directory. Built for ComposeDeck, published on loopback. Unofficial, no wrappers, no lock-in.

## Access

- UI: <http://localhost:8090> (or your `PORT_UI`)
- Tailscale: <https://songgrab.<tailnet>.ts.net/> when the Tailscale Service is configured (see Tailscale below)
- Published on `127.0.0.1` only.
- App state inside the container: `/data`.
- Finished files inside the container: `/output` (mounted from `OUTPUT_DIR` on the host).

## First run

1. Copy the environment template and point it at your folders:

   ```sh
   cp -n .env.example .env
   ```

   `DATA_ROOT` holds the job database and engine caches; `OUTPUT_DIR` is where finished M4A files land. Both accept absolute host paths. Keep `OUTPUT_DIR` separate from your music library if you want to inspect and move files yourself. `HOST_UID` and `HOST_GID` must match the account that owns both directories. Make sure the directories exist and are writable by that account.

2. Start it in ComposeDeck, or from this folder:

   ```sh
   podman compose up -d --build
   ```

   The image build installs the `songbook/engine` package from
   [a2way-com/songbook-engine](https://github.com/a2way-com/songbook-engine)
   through Composer, pinned in `composer.lock`. That repository must be public
   (and the tagged engine commit reachable) for the build to fetch it.

3. Open <http://localhost:8090>. In Chrome on Android, use **Install app** / **Add to Home Screen** once you are on the Tailscale HTTPS address (see below).

4. Share a link to **SongGrab** from YouTube or YouTube Music, or paste one into the app. The shared job opens highlighted and updates while it downloads.

## Install on Android (PWA)

The PWA and its Android share target need a secure HTTPS address, which the Tailscale Service provides. After deploying it:

1. Open `https://songgrab.<your-tailnet>.ts.net/` in Chrome on the phone.
2. Install it from Chrome's menu (or the in-app **Install** button when Chrome offers it). A plain home-screen shortcut does not register as a share target; it must be an installed PWA/WebAPK.
3. In YouTube or YouTube Music, tap **Share** and choose **SongGrab**. SongGrab opens on the new job and shows each track's progress.
4. For a playlist or album link, SongGrab expands it into its tracks. A song link that also carries a mix/radio `list` parameter is treated as that one song.

If SongGrab does not appear in the share sheet, reinstall the PWA from the HTTPS URL and check that you installed it as an app, not a bookmark.

## Configuration

`.env` is gitignored; `.env.example` is the template.

| Variable | Default | Purpose |
| --- | --- | --- |
| `DATA_ROOT` | `./data` | Host path for the SQLite job database and engine caches, mounted at `/data`. |
| `OUTPUT_DIR` | `./output` | Host path for finished M4A files, mounted at `/output`. Kept separate from your music library. |
| `HOST_UID` | `1000` | Host UID that runs SongGrab and owns `DATA_ROOT` and `OUTPUT_DIR`. |
| `HOST_GID` | `1000` | Host GID for the same account. |
| `PORT_UI` | `8090` | Host port for the web UI and API, published on loopback. |

Inside the container, `SONGGRAB_DATA=/data` and `SONGGRAB_OUTPUT=/output` are set by `compose.yaml`. The worker and HTTP server share those paths.

### Cookies (optional)

To get past YouTube's bot checks, or for private/liked playlists and age-restricted tracks, put a Netscape-format `cookies.txt` at `DATA_ROOT/cookies.txt` (inside the container: `/data/cookies.txt`). `SONGGRAB_COOKIES` can point somewhere else. Restart the container after adding or replacing the file so the worker picks it up: `podman compose restart songgrab`. Cookies expire; replace the file if downloads start failing after it worked before.

## Data and output

- `DATA_ROOT` (default `./data`) → `/data` — `songgrab.sqlite` (job history and queue), `engine/` (metadata and genre caches, temporary covers/thumbnails), and optional `cookies.txt`. Back it up with the container stopped; deleting it only resets SongGrab's own state.
- `OUTPUT_DIR` (default `./output`) → `/output` — finished, fully tagged `.m4a` files. SongGrab never scans, indexes or modifies a music library. Move files wherever you like; if you later share the same link while the file is still in `OUTPUT_DIR`, the new job item is marked **Skipped** and shows the existing file name. If you have already moved the file away, SongGrab downloads it again.

A hidden `.<videoId>.tagged.m4a` staging file can appear in `OUTPUT_DIR` while a track is being remuxed; it is renamed into place atomically as soon as tagging succeeds. If a track fails during tagging, its raw downloaded file may remain as `<videoId>.m4a` so **Retry failed** can finish it without downloading the audio again; delete it if you do not intend to retry. If a raw download has no embedded cover yet, that is expected — only finished files have the full tag set.

## How a shared link is handled

1. **Share target** — the installed PWA's manifest registers `POST /share` with Android's share sheet. The server takes the first YouTube or YouTube Music URL from the shared `url`, `text` or `title` fields, creates a job, and answers `303` to `/?job=<id>` so reloading the app never creates a second job.
2. **Link check** — accepted forms are `youtube.com/watch?v=…`, `music.youtube.com/watch?v=…`, `m.youtube.com/watch?v=…`, `youtu.be/…`, `youtube.com/shorts/…`, `youtube.com/embed/…`, `youtube.com/live/…`, and YouTube / YouTube Music `/playlist?list=…` links. Other sites and channel links are rejected with a message.
3. **Queue** — jobs live in SQLite. One worker processes jobs in arrival order, one track at a time. A playlist is expanded with `yt-dlp --flat-playlist --dump-single-json`; a single video becomes one item. On worker start, anything left mid-flight is put back in the queue.
4. **Seed metadata** — for each item, `yt-dlp` probes the video's own YouTube / YouTube Music metadata (`track`/`title`, `album`, `artists`/`artist`/`uploader`). Those values seed the Songbook engine. This is the fallback when upstream lookups find no confident match: the YTM title, album and artists stay on the file, and fields that cannot be found are left out.
5. **Songbook engine** — the separate [`songbook/engine`](https://github.com/a2way-com/songbook-engine) package (`TrackProcessor`) downloads the best audio stream as M4A without re-encoding AAC when available, embeds YouTube Music artwork (or the video thumbnail), looks up lyrics from lrclib, genre from iTunes and extra fields from iTunes, Deezer and MusicBrainz, then writes tags with ffmpeg and extended MP4 atoms (BPM, advisory, sort names, ISRC, label, credits, MusicBrainz IDs and more) with AtomicParsley. The audio stream is never re-encoded. See that repository's README for the full class and field list.
6. **Name and report** — the file gets Songbook's sanitised title-based name (`Title`, then `Title (Album)`, then with `[VideoID]`, then a counter), capped at 180 UTF-8 bytes. The PWA shows each item's state and error, and a **Retry failed** button re-queues only the failed tracks. A job ends **Completed**, **Partial** (some tracks failed) or **Failed**.

The PWA polls the job list while a job is active, registers a small service worker for the installable app shell, and stays usable offline for viewing the shell (downloads need the server).

## Security

- The web UI and API are published on `127.0.0.1` only.
- SongGrab has no login of its own; it relies on the tailnet boundary. Anyone who can reach it can queue downloads and write files into `OUTPUT_DIR`. Use Tailscale ACLs and do not enable Funnel.
- The share target and API only accept YouTube / YouTube Music URLs. External binaries (`yt-dlp`, `ffmpeg`, `AtomicParsley`, `deno`) are invoked with argument arrays, never a shell; uploads/paths from the network are never passed to commands.

## Tailscale

SongGrab can be published through a Tailscale Service, which gives it the stable address `https://songgrab.<your-tailnet>.ts.net/` with no port or path. This uses the host's Tailscale client and the existing `127.0.0.1:8090` port. The HTTPS address is what makes the PWA installable and the Android share target work.

A Tailscale Service host must authenticate with a tagged identity (not a user account) and run Tailscale 1.86 or later. Adding a tag to a node removes the associated user account, so use a server or another node you are comfortable tagging.

1. In the Tailscale admin console, open **Services**, choose **Advertise** → **Define a Service**, and create a service named `songgrab` with endpoint `tcp:443`. Its CLI name is `svc:songgrab`.
2. Verify the host is tagged (`sudo tailscale status --json | jq '.Self.Tags'`) and advertise SongGrab on the service:

   ```sh
   sudo tailscale serve --service=svc:songgrab --https=443 http://127.0.0.1:8090
   ```

3. Approve the host under **Services** → **svc:songgrab** → **Service hosts** if it is not auto-approved. If tailnet ACLs restrict access, allow the phone to reach `svc:songgrab` on port 443.
4. Use `https://songgrab.<your-tailnet>.ts.net` in Chrome on the phone and install the PWA. Replace `8090` if you changed `PORT_UI`.

Tailscale Serve reaches SongGrab over host loopback at the root path, so no reverse proxy or base-path setting is required.

`tailscale funnel` gives a public URL, but SongGrab has no login and lets callers write files into `OUTPUT_DIR`. Keep it on the tailnet.

## Troubleshooting

`Permission denied` while writing to `DATA_ROOT` or `OUTPUT_DIR` means `HOST_UID`/`HOST_GID` do not match the folder owner, the folder does not exist, or Podman's `keep-id` mapping is missing. Run Compose as the folder owner. Under Docker, remove `userns_mode` (Docker rejects Podman's `keep-id` mode) and make sure both folders are writable by `HOST_UID:HOST_GID` (or set those variables to the folder owner).

`Address already in use` at startup means `PORT_UI` collides with another app. Change it in `.env` and recreate.

The image build fails fetching `songbook/engine`: [a2way-com/songbook-engine](https://github.com/a2way-com/songbook-engine) is not public yet, the commit pinned in `composer.lock` is unavailable, or GitHub's API rate-limited the build. Make the engine repository public with its `v0.1.0` tag pushed, then rebuild. After changing engine code, publish a new commit/tag, run `composer update songbook/engine` here, commit the updated lock, and rebuild.

Downloads fail with YouTube sign-in / bot-check or 403 errors: add `DATA_ROOT/cookies.txt` (see Cookies above), and rebuild to pick up a current `yt-dlp` (`podman compose build --no-cache`). YouTube changes its player often; Deno is included so yt-dlp can solve its JavaScript challenges.

A track finishes as **Failed** with a metadata/cover error: the error text is shown on the item and kept in the job history; use **Retry failed** after fixing the cause (for example an expired cookies file or a temporary network failure).

Logs: `podman compose logs -f songgrab`.

## Upgrade

Pull this repo and rebuild; `DATA_ROOT` and `OUTPUT_DIR` survive:

```sh
podman compose build --no-cache
podman compose up -d --force-recreate
```

`--no-cache` also refreshes the `yt-dlp` binary downloaded during the image build. To pick up a newer Songbook engine, publish it in `songbook-engine`, run `composer update songbook/engine` here to update `composer.lock`, commit the lock, and rebuild.

## Development

The app is plain PHP 8.4 (SQLite3, mbstring, no framework) plus a static PWA, and uses the `songbook/engine` package. With PHP, Composer, Deno, `yt-dlp`, `ffmpeg` and `AtomicParsley` available locally:

```sh
composer install

SONGGRAB_DATA=./data SONGGRAB_OUTPUT=./output php bin/worker.php &
SONGGRAB_DATA=./data SONGGRAB_OUTPUT=./output php -S 127.0.0.1:8090 -t public public/index.php
```

`composer install` fetches `songbook/engine` from GitHub as pinned in `composer.lock`. To work against a local engine checkout before publishing it, temporarily add a Composer `path` repository for that checkout and update the lock; do not commit the path repository.

Run the Pest suite with `vendor/bin/pest`. An end-to-end check with the real Songbook engine needs the external binaries and network access; run it on the host via Compose (or `bin/songbook` in Songbook for the engine side).

## Image and credits

Built from the official `php:8.4-cli` image with `ffmpeg`, `AtomicParsley`, the standalone `yt-dlp` binary and Deno (for yt-dlp's YouTube challenge solver). The download, metadata, tagging and naming pipeline is the MIT-licensed, separately versioned [Songbook engine](https://github.com/a2way-com/songbook-engine), shared with the Songbook CLI and used by SongGrab as a Composer dependency. The SongGrab icon is original to this project. SongGrab is unofficial and not affiliated with YouTube, Google or Tailscale.
