# Development

Architecture, local development, and testing. For deploying see
[DEPLOYMENT.md](DEPLOYMENT.md); for configuring a running instance see
[CONFIGURATION.md](CONFIGURATION.md).

## File Structure

```text
media-gallery-downloader/
├── .docker/
│   ├── Caddyfile               # Web server configuration
│   ├── Dockerfile              # Multi-stage container definition
│   ├── php.ini                 # PHP configuration (production)
│   ├── php.dev.ini             # PHP configuration (development)
│   ├── start.sh                # Container startup script
│   ├── supervisord.conf        # Process management
│   └── utilities.sh            # Shell utility functions
├── .dockerignore               # Files excluded from Docker builds
├── .husky/                     # Git hooks (pre-commit)
├── deno.json                   # Deno config, tasks, and npm imports
├── vite.config.js              # Vite bundler configuration
├── tailwind.config.js          # Tailwind CSS content paths
├── postcss.config.js           # PostCSS plugins
├── phpstan.neon                # PHPStan static analysis config
├── lint-staged.config.js       # Lint-staged file patterns
├── app/                        # Laravel application code
├── config/                     # Laravel configuration files
├── database/                   # Migrations, factories, and seeds
├── lang/                       # Language files
├── public/                     # Web-accessible files
├── resources/                  # Views and frontend assets
├── routes/                     # Route definitions
├── storage/                    # File storage and logs
│   └── app/
│       └── data/               # Persistent data (bind mounted)
│           ├── media/          # Video files
│           ├── thumbnails/     # Generated thumbnails
│           ├── backups/        # Database backups
│           └── import/         # Bulk import directories
├── tests/                      # Pest and Playwright tests
└── docker-compose.yml          # Container orchestration
```

## Docker Architecture

The Docker stack is designed with security and performance in mind:

### Security Features

- **Network isolation** - Valkey on internal-only network, not exposed to host
- **Non-root user** - Application runs as `app` user (UID 1000)
- **Minimal attack surface** - Production image excludes dev tools (vim, git, wget)
- **Dropped capabilities** - All Linux capabilities dropped
- **No privilege escalation** - `no-new-privileges` security option enabled
- **Log rotation** - Automatic log file size limits prevent disk exhaustion

### Volumes and Data Persistence

| Path (Production) | Path (Development) | Type | Persists `down -v` | Purpose |
| --- | --- | --- | --- | --- |
| `./storage` | `./storage` | Bind mount | ✅ Yes | All app data: database, media, logs, cache |
| `<project>_valkey_data` | `<project>_valkey_data` | Named volume | ❌ No | Session, cache, queue data |

### Networks

| Network | Type | Purpose |
| --- | --- | --- |
| `<project>_internal` | Internal bridge | App ↔ Valkey communication (no external access) |
| `<project>_external` | Bridge | App ↔ Internet (HTTP/HTTPS traffic) |

### Services

- **app** - FrankenPHP application server with Horizon queue workers
- **valkey** - Redis-compatible cache/session/queue store (Valkey 9 Alpine, read-only)

### Running Multiple Instances

You can run multiple independent stacks on the same system. Each stack gets isolated resources (networks, volumes) based on its directory name:

```bash
# Instance 1 - Personal media
mkdir mgd-personal && cd mgd-personal
curl -fsSL https://raw.githubusercontent.com/media-gallery-downloader/media-gallery-downloader/master/mgd.sh -o mgd.sh
chmod +x mgd.sh && ./mgd.sh install
# Edit .env: HTTP_PORT=8080

# Instance 2 - Family media
mkdir ../mgd-family && cd ../mgd-family
curl -fsSL https://raw.githubusercontent.com/media-gallery-downloader/media-gallery-downloader/master/mgd.sh -o mgd.sh
chmod +x mgd.sh && ./mgd.sh install
# Edit .env: HTTP_PORT=8081
```

Each directory becomes its own isolated stack with prefixed resources like `mgd-personal_valkey_data`, `mgd-family_valkey_data`, etc.

## Local Development Setup

For development, first clone the repository:

```bash
git clone https://github.com/media-gallery-downloader/media-gallery-downloader.git
cd media-gallery-downloader
cp .env.development .env
```

Then build and start using the development compose file:

```bash
docker compose -f docker-compose.dev.yml up -d --build
```

The development build:

- Installs dev dependencies (Composer, Deno)
- Enables PHP error display
- Disables opcache optimization for faster code changes

```bash
# View logs
docker compose -f docker-compose.dev.yml logs -f app

# Watch for frontend changes (hot reload for CSS/JS)
docker compose -f docker-compose.dev.yml exec app deno task dev

# Or run Vite dev server outside container if you have Deno installed
deno task dev
```

## Frontend Build

The frontend uses **Deno + Vite** with the Laravel Vite plugin for asset bundling:

```bash
# Development (hot reload)
deno task dev

# Production build
deno task build

# Preview production build
deno task preview
```

**Build Configuration:**

| File | Purpose |
| --- | --- |
| `deno.json` | Deno tasks and npm package imports |
| `vite.config.js` | Vite config with Laravel and Tailwind v4 plugins |
| `tailwind.config.js` | Content paths for Blade, JS, Vue, Filament |
| `postcss.config.js` | PostCSS with autoprefixer |

> **Note**: In Docker, the frontend is built during the image build (production) or at container startup (development). You don't need Deno installed locally unless doing frontend development outside Docker.

## Linting & Code Quality

The project uses automated linting for both PHP and JavaScript with pre-commit hooks.

### Setup (First Time)

After cloning the repository, initialize the git hooks:

```bash
deno task prepare
```

### PHP Linting

```bash
# Check code style + run static analysis
composer lint

# Auto-fix code style with Laravel Pint
composer lint:fix

# Run PHPStan static analysis only
composer analyse
```

### JavaScript Linting

```bash
# Lint JS files
deno task lint

# Lint + auto-fix
deno task lint:fix

# Format JS files
deno task fmt

# Check formatting without changes
deno task fmt:check
```

### Pre-commit Hook

The pre-commit hook automatically runs on staged files:

- **PHP files**: Auto-fixed with Laravel Pint
- **JS/TS files**: Formatted with Deno fmt, then linted

**Configuration Files:**

| File | Purpose |
| --- | --- |
| `phpstan.neon` | PHPStan static analysis config (level 5) |
| `lint-staged.config.js` | Lint-staged file patterns |
| `.husky/pre-commit` | Git pre-commit hook |

### Production vs Development Comparison

| Feature | Production | Development |
| --- | --- | --- |
| Compose file | `docker-compose.yml` | `docker-compose.dev.yml` |
| Dependencies | Pre-built in image | Installed at startup |
| Frontend assets | Pre-built in image | Built at startup |
| Dev tools | None (minimal image) | vim, git, wget, deno, composer |
| Opcache | JIT enabled | Validates timestamps |
| Error display | Off | On |
| Startup time | ~5s | ~30s (installs deps) |
| `php artisan optimize` | Runs automatically | Skipped |
| Image size | ~1.1GB | ~1.5GB |

### Testing Production Build Locally

```bash
# Ensure .env has production settings
unset APP_DEBUG
docker compose up -d --build
```

## Testing

### Unit Tests

Unit tests are written using Pest PHP and cover services, models, and Filament pages.

```bash
# Run all unit tests
docker compose exec app php vendor/bin/pest

# Run only unit tests
docker compose exec app php vendor/bin/pest tests/Unit

# Run only feature tests
docker compose exec app php vendor/bin/pest tests/Feature

# Run tests with coverage
docker compose exec app php vendor/bin/pest --coverage
```

`php artisan test --parallel` (what CI runs) works in the container too.

The dev stack bind-mounts the repository, `storage/` included, so tests run
there share the dev app's live data. Keep tests on throwaway paths:
`phpunit.xml` points the cookie paths (`MGD_COOKIES_PATH`,
`YTDLP_COOKIES_FILE`) and the database backups directory (`MGD_BACKUPS_PATH`)
at `storage/framework/testing/` (guarded by `TestEnvironmentIsolationTest`),
`useTemporaryCookiesDirectory()` and `useTemporaryBackupsDirectory()` give a
test its own site-cookie or backups directory, and `app()->useStoragePath()`
moves `storage_path()` for anything else. A test that creates a backup needs
its own backups directory: creating one also prunes the old ones in it. Never
delete `storage/app/temp`: it is PHP's temp and upload directory
(`.docker/php.ini`).

### Acceptance Tests

Acceptance tests use Deno with Playwright for browser-based end-to-end testing. Tests run in both Chromium and Firefox.

**Prerequisites:**

- Deno 2.2 or newer installed locally (`backup_restore_test.ts` uses
  `node:sqlite`)
- Application running via Docker

```bash
# Install browser binaries (first time only)
cd tests/e2e
deno task install:browsers

# Run acceptance tests
deno task test

# Run specific test file
deno test -A app_test.ts
```

The tests default to `https://mgd.localhost`. Against the dev stack, point
them at its port: `APP_URL=http://localhost:8080 deno task test` (or your
`HTTP_PORT`). They drive the running app, which in the dev stack shares your
live data, so they stay on throwaway data and clean up after themselves
(through `docker compose exec`):

- `app_test.ts` downloads a short YouTube video and deletes it again, leaving
  alone any copy that was already in the library. It does so in both browsers,
  so the second download first waits its turn (see
  [Download Limits](CONFIGURATION.md#download-limits)): up to 100 seconds at the
  default limits, which the test allows for.
- `backup_restore_test.ts` creates a database backup and deletes it again. What
  it restores is a copy of that backup with the media table emptied, so nothing
  is imported.
- `duplicates_test.ts` only checks that the Duplicate removal controls are
  there: running the removal would delete duplicates from the whole library.
- `home_download_row_test.ts` queues a harmless `example.com` download, which
  then shows up on the Logs page as failed.

**Test Structure:**

- `tests/Unit/` - Pest unit tests for services and models
- `tests/Feature/` - Pest feature tests for Filament pages
- `tests/e2e/` - Deno acceptance tests for browser interactions

## Download Line

Downloads wait in a line of mgd's own (`app/Services/Line/`), not in the job
queue. `DownloadLine` keeps each one as a row of `queue_items` and hands it to a
worker only when its site has room. For what a user sees of it, see
[Download Limits](CONFIGURATION.md#download-limits).

`LaneResolver` finds the lane a URL waits in: `site:<id>` when a site in the
settings covers it, else `host:<name>`. `SiteLimits` holds a lane's limits.
Within a lane, rows go by `priority` (lower first), then by age.
`download_max_running` caps what runs in all lanes together; the lanes' next rows
share it in the same order. Horizon has a supervisor of its own for these jobs,
with a worker for each download that setting can allow.

`DownloadLine::start()` hands over every download that is due. It is called
whenever that may have changed: after links were added, when a download ends or
is cancelled, on Resume, by `StartDownloadsJob` (queued for the moment a wait or
pause ends), and by the scheduler every minute, which catches whatever the
others missed.

Code that adds links calls `add()` for each and then `start()` once. The `add()`
calls may be in a database transaction, but call `start()` only after it is
committed: a worker could otherwise get a job whose row it can't see yet.

A pasted list or a playlist is a group: `addGroup()` creates a `download_groups`
row, and the rows of its downloads point to it. The group only counts what left
the line (`done`, `skipped`). A failed row of a group stays until it is retried
in place (`retryInGroup()`) or dismissed, and `endedGroups()` hands out each
group's summary once. A row's `tags` go to whatever it saves.

`PastedLinks` checks what was pasted, and `LinkKey` decides when two links are
the same. A playlist is recognised by the download job: yt-dlp's metadata run
lists it flat, `YtDlpPlaylist` reads that, and the job puts the videos in line.

### Statuses

| Status | Meaning | Set by |
| --- | --- | --- |
| `queued` | Waits in line | `add()`; `finish()` when the site refused it; `recover()` and `recoverStale()`; `start()` when the job queue can't be reached |
| `starting` | Handed to a worker that hasn't begun | `start()` |
| `downloading` | Its job is at work | `claim()`, which the job calls first |
| `cancelling` | Cancelled, but its job is still at work | `cancel()` and `cancelAll()` |
| `failed`, `skipped` | Over, kept for its message only | `finish()`; for `failed` also `recover()` and `recoverStale()` |

A lane has as many slots as it may run downloads at once. A download that is
`starting`, `downloading` or `cancelling` takes up one of them.

A download that worked or was cancelled has no row any more, nor has a restore,
however it ended. The nav icon shows the message of a `failed` or `skipped` one
and removes the row with `dismiss()`.

### Run Token

`start()` gives every run a new random `run_token`, and the job carries it.
`claim()`, `progress()`, `finish()` and `isCancelled()` only act on a row that
still has that token. When the line gives up on a job, it starts the download
again with a new token. The old job then changes nothing, and stops if it is
still at work.

A job that is run again, as with Horizon's retry button, has the same token.
`claim()` refuses it, because the row is no longer `starting`.

The token doesn't protect a download that outlives the queue's `retry_after`.
The queue then hands its job out a second time, and since the job may be tried
only once, Laravel calls `failed()` instead of running it. That ends the row, and
with it the download still at work. So `retry_after` has to stay above every job
timeout, which `QueueTimeoutsTest` checks.

### Lock

Whatever decides over the line (`start()`, `finish()`, `cancel()`,
`cancelAll()`, `resume()`, `recover()`, `recoverStale()`) runs in a transaction
while it holds one lock. The lock is in the `database` cache store, so that a
download that ended is recorded even while Valkey is down. `claim()` and
`progress()` are single conditional updates and need no lock.

Jobs are dispatched after the lock is released. On the `sync` queue, which the
tests use, a dispatched job runs right there and takes the same lock. On any
other queue a worker could look for the row before the transaction is committed.

### Waits and Pauses

`lane_states` has a row for each lane a download has ended in. `finish()` adds the
time the wait ends to its `cooldowns`. A lane has a free slot while its running
downloads and its unfinished waits together are fewer than its limit.

`Throttling::detected()` recognises from an error message that a site refused a
download for asking too often. The job then reports `Outcome::Throttled`:
`finish()` also sets the lane's `paused_until` and puts the row back in line, or
ends it as failed the third time (`MAX_PAUSES`). It returns the outcome it
applied, which isn't always the one reported: a cancelled download always ends
as `Cancelled`.

gallery-dl would wait for a rate limit to end, often for longer than its run may
take. So `GalleryDl::run()` reads its log messages as they come. It stops the
program as soon as one says that it waits for a rate limit or a 429, or that a
file got a 429 again and has one more try at most. The run then fails with an
error that `Throttling` recognises, whatever gallery-dl has listed until then:
its extractors often leave out what they were refused, and report nothing.

A file's last try has no wait after it, so gallery-dl could ask for the next file
before it is stopped. That is why `retries` in `resources/gallery-dl/config.json`
is one more than the five tries a refused file gets: the run ends in the wait
before the sixth.

If an update changes those log messages, a refused run goes on. When it reaches
its time limit, the error quotes what gallery-dl last reported, which `Throttling`
usually recognises too. But a listing that ends earlier can then lack items.

### Recovery

`.docker/start.sh` runs `php artisan downloads:recover` before any worker
starts. It puts the downloads that ran when the container stopped back in line,
in their old place, and drops those that were being cancelled.

The scheduler does the same every minute (`recoverStale()`) for downloads that
show no sign of life: after 30 minutes for one at work, whose `isCancelled()`
calls keep the row's `updated_at` fresh, and after 3 hours for one no worker has
begun. The latter has to be longer than the queue's `retry_after`.

Both count the interruptions of a download that was at work, in `interrupted` in
the row's `meta`. The third time (`MAX_INTERRUPTIONS`) they end it as failed, as
its job would have: they record it for a retry, or only log it when it is a
restore, and its site waits as after any other download. Otherwise a download
that kills its worker would start again for ever and hold up its site.

### Cancelling

`cancel()` only marks the row of a running download. Its job holds a
`Cancellation`, bound in the container while it runs. Whatever takes long calls
its `check()`, which asks the line every 2 seconds at most and throws a
`DownloadCancelledException` once the download is cancelled:

- `StoppableProcess`, which runs yt-dlp, gallery-dl and the faststart remux
  (ffmpeg). It interrupts the program with SIGINT, gives it 5 seconds to stop,
  and then kills it. The programs it started, such as yt-dlp's ffmpeg, are
  killed too. mgd's other ffmpeg runs, such as those for thumbnails, come after
  the file is saved and aren't stopped.
- The direct download, about once a second.
- `GalleryDownloader`, before each item of an album.
- `MediaStorer` and the restore job, right before they copy a file into the
  library. After that the file stays.

### Adding Another Kind of Download Job

1. Put it in line with `add()` and `start()`. `add()` has no parameter for other
   data yet: extend it with what tells the new kind apart, as `$restoreMediaId`
   does for restores. That goes in the row's `meta`. Name its key in
   `LASTING_META`, or it is lost when the row goes back in line.
2. Build the job in `DownloadLine::handOver()`, with the row's `queue_id` and
   `run_token`. Dispatch it nowhere else.
3. Begin `handle()` with `claim()`, and return when it says no. Bind a
   `Deadline` and a `Cancellation` for the run, and forget both in a `finally`.
4. Run programs through `StoppableProcess`, and call `Cancellation::check()`
   before storing a file. Let `DownloadCancelledException` through wherever
   other exceptions are caught.
5. End every run with `finish()`, and go by what it returns: record a failure
   for `Failed` only, and nothing for null, when the row isn't this run's any
   more. A download that worked or was cancelled must not fail the job, even
   when `finish()` throws.
6. Call `finish()` from `failed()` too, because the queue can fail a job without
   running it. Give the job `$tries = 1` and a `$timeout`
   (`tests/Unit/QueueTimeoutsTest.php` checks how the time limits fit together).
7. A failed download's row is kept for its message. If the new kind has none to
   show, remove its row in `DownloadLine::applyOutcome()`, as for restores.

## Image Galleries

Downloads ask gallery-dl first (`app/Services/GalleryDl/`).
`GalleryDl::listPost()` lists the URL with `--dump-json`, capped at two posts.
Links to other posts are listed, not followed, up to 21 of them: gallery-dl
stops listing at the cap, one past the 20 mgd follows. Two different posts, or
a page of nothing but links, mean a collection, which is refused. A page of
nothing but one link (Imgur's `/gallery/` page points at its `/a/` album) is
listed as the page it points at. When the first listing may have cut a post
short, it lists again without the post cap.

`GalleryPlanner` lists each linked post on its own, with that link's site
settings, and adds its media to the post's. Links gallery-dl doesn't support,
links to collections and links inside linked posts are left out and logged. A
linked post gallery-dl can't read is named in the post's `failedLinks`: the
album keeps the rest and counts as partial, so a retry tries again, and when
it was all the post had, the download fails with its reason. The planner then
turns the listing into a plan: an unsupported URL or a single video goes to
yt-dlp, one image becomes an image item, and several items become an album.

`GalleryDownloader` saves the plan: one gallery-dl run per page the items were
listed from (the post, and each linked post), with that page's site settings,
fetches the images and direct video files. A per-run config names each file
`item_NNNN` and turns gallery-dl's own link following off. `ytdl:` items go
through yt-dlp with their page's site settings. Files are chosen, and saved
items found again, by URL path, so a re-signed URL or another CDN host is still
the same file; when two files of the post share a path, by the whole URL
(`GalleryDlItem::key()`, mirrored in Python in `GalleryDl`).

An `Album` holds its items as ordinary `Media` rows (`album_id`, `position`).
Each item keeps its own file URL as `source`, which restore and duplicate checks
go by. The album keeps the post URL and a `site_key` (`<category>:<post id>`)
that finds it again on a retry. The gallery grid lists albums and standalone
media together (`App\Support\GalleryListing`), loading each album's counts and
cover but not its items. Each tile's media links to the full-size file, and an
album tile to `GET /api/albums/{id}` (its items as JSON), for hover-zoom browser
extensions. The album viewer fetches the items from the same endpoint when it
opens.

Images are judged by their contents, never their names
(`App\Support\ImageType`): `MediaStorer` keeps only JPEG, PNG, GIF, WebP, AVIF
and BMP, and `ThumbnailService` names ImageMagick's decoder so it never picks
one from a file's bytes.

gallery-dl runs from its PyPI wheel (`/usr/local/lib/gallery-dl/gallery_dl.whl`)
through the `.docker/gallery-dl` wrapper, with `--config-ignore` plus
`resources/gallery-dl/config.json`, which holds the built-in per-site settings.
Its runs also set `OPENSSL_CONF` to `resources/gallery-dl/openssl.cnf`, a
TLS 1.2 minimum. gallery-dl uses Debian's urllib3 1.26, which sets no minimum,
and OpenSSL turns off every version above a gap, so Reddit's `tls12: false`
would otherwise leave only TLS 1.0 and 1.1. A listing error names its Python
error type when it isn't one of gallery-dl's own, carries gallery-dl's warning
lines, and says when the URL's site has no cookies.

Without a working gallery-dl (outside Docker, in CI, or a broken install) every
URL counts as unsupported and downloads take the yt-dlp path.

## Maintenance

### Bundled Tool Versions

The image pins its tools so each build states exactly what it ships:

- `.docker/Dockerfile` `FROM` lines (FrankenPHP/PHP/Debian, Deno for the
  frontend build, Composer). Dependabot proposes bumps for these, but not PHP
  patch releases: the FrankenPHP tag embeds the PHP version
  (`1.13.2-php8.4.27-bookworm`), so bump that tag by hand for PHP security
  releases.
- `ARG`s Dependabot doesn't track: `YTDLP_VERSION` (nightly),
  `DENO_VERSION` (runtime; bump it together with the `denoland/deno` `FROM`
  line and `deno-version` in `.github/workflows/ci.yml`), and
  `CURL_CFFI_VERSION` (keep it inside the `curl-cffi` range in yt-dlp's
  `pyproject.toml`, or yt-dlp silently loses browser impersonation), and
  `GALLERYDL_VERSION` with `GALLERYDL_SHA256` (the SHA-256 of the
  `py3-none-any` wheel, from `https://pypi.org/pypi/gallery-dl/<version>/json`;
  the build refuses a wheel that doesn't match).

The in-app updater still moves yt-dlp, Deno and gallery-dl to their latest
releases at runtime; the pins only decide what a fresh container starts with.
Bring all three to their latest releases before pushing work that will merge to
`master`: every merge publishes an image, and one built with old tools makes
users update them straight after installing.

`composer.json` pins `config.platform.php` (e.g. `8.4.27`): Composer and
Dependabot resolve PHP packages against that version, not the machine's. Bump it
together with the FrankenPHP `FROM` line. When `require.php` allowed versions
older than the lock really needed, Dependabot quietly gave up on every Composer
update while its runs still showed green. Dependabot also covers the Deno
packages (`deno.json` at the root and in `tests/e2e`).

### Security Advisories

`composer audit` runs as its own CI check and daily against `master`
(`.github/workflows/audit.yml`). A newly published advisory makes it fail, which
blocks the CI image build (and so the release) until the affected packages are
updated. Open pull requests fail with it whatever they change, because they
share `master`'s lock file.

When the daily run fails, its `fix` job prepares the update and opens a pull
request named `fix(deps): …` from the `fix/composer-audit` branch. The pull
request lists the advisories and the version changes, and CI runs on it like on
any other; merging it is left to a person. The job changes `composer.lock`
only, for the packages the audit names and whatever they require. To get the
update without waiting for the next daily run, start the "Composer Audit"
workflow by hand from the Actions tab.

The `fix/composer-audit` branch belongs to the workflow. The `fix` job
overwrites it whenever its proposal changes, so make any fix by hand on a branch
of your own. If the audit passes while the pull request is still open (the fix
reached `master` another way, or the advisory was withdrawn), the `close` job of
the next daily run closes the pull request with a comment and deletes the
branch: its lock file was worked out for an older `master`.

The job stays red, with Composer's explanation in its summary, when a package
has no safe version that `composer.json` allows. That needs a decision: a wider
version constraint, a replacement package, or an ignore entry in Composer's
advisory settings.

To do the same by hand, run `.github/scripts/composer-audit-fix.sh <output-dir>`
from the repository root (it needs `jq`, and Composer 2.9 or later for a
complete result), or `composer update <package>` for each package the audit
names.

Opening and closing the pull request needs a GitHub App, set up once per
repository:

1. Create a GitHub App owned by the account that owns the repository, with the
   repository permissions "Contents: Read and write" and "Pull requests: Read
   and write". It needs no webhook.
2. Generate a private key for the App and install the App on this repository
   only.
3. In the repository's Actions settings, add the App's client ID as the
   variable `AUDIT_FIX_APP_CLIENT_ID` and the contents of the private key file
   as the secret `AUDIT_FIX_APP_PRIVATE_KEY`.

Without them the job still works out the update and shows it in its summary,
but opens nothing. The workflow's own token is not used on purpose: pull
requests opened with it do not trigger CI.

Dependabot's weekly Composer group includes transitive packages
(`allow: dependency-type: all` in `.github/dependabot.yml`), so its next update
normally carries the fix. Its separate security updates follow GitHub's advisory
database, which can lag behind the Packagist feed `composer audit` reads, so
don't wait on them.

### Code Scanning

Findings appear under the repository's code scanning alerts. Two scanners
report there:

- **CodeQL** runs through GitHub's default setup, so it has no workflow file
  here. It covers JavaScript, TypeScript, Python and the workflow files, but
  not PHP. The repository property `github-codeql-config-file` points it to
  `.github/codeql/codeql-config.yml`, which leaves out Filament's published
  assets.
- **Psalm** covers the PHP (`.github/workflows/psalm.yml`). It reports only
  places where input from outside reaches something sensitive, such as a file
  path or a request; types are PHPStan's job. To run it locally:

  ```bash
  vendor/bin/psalm --taint-analysis --no-cache
  ```

### When yt-dlp Changes

User-supplied yt-dlp arguments are checked with yt-dlp's own option parser
(`resources/python/inspect_ytdlp_args.py`). Option destinations missing from
the reviewed snapshot, `resources/python/ytdlp_known_destinations.json`, are
refused until someone reviews them. After bumping `YTDLP_VERSION`, run
`tests/Feature/YtDlpArgumentHelperTest.php`: its snapshot test fails when the
installed yt-dlp has new or removed destinations. Then:

1. List the destinations:
   `docker compose -f docker-compose.dev.yml exec app python3 -I resources/python/inspect_ytdlp_args.py --list-destinations`
2. Review each new one. If it runs programs, loads code or config, reads or
   writes local files, changes where files are saved, or exposes cookies, add
   it to `YtDlpArguments::DENIED_DESTINATIONS` with a reason.
3. Regenerate the snapshot from that output (the `destinations` list, plus
   `yt_dlp_version`).

### Published Vendor Views

`resources/views/vendor/` holds published copies of Filament (and other
packages') views. They override the installed views and do not follow package
updates, so they slowly go stale. If a Filament component renders oddly or
crashes after an update, compare the published copy with
`vendor/filament/*/resources/views/` first. The stale `filament-tables` copies
were removed for this reason; the remaining directories have not been audited.
