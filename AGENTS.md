# AGENTS.md

Instructions for any AI agent (Claude Code, GitHub Copilot, Codex, etc.) working
on this repository. This is the single source of truth; tool-specific files
(e.g. `.github/copilot-instructions.md`) point here.

## Verifying changes

- Use the Docker dev stack (`docker compose -f docker-compose.dev.yml up -d --build`)
  for manual or browser-based verification — it mirrors production (FrankenPHP,
  Valkey, baked config). Don't stand up ad-hoc servers.
- **Never preview media playback through `php artisan serve`.** PHP's built-in
  server breaks the Vidstack player's time/duration state (frozen at 0:00 while
  the video plays), producing false player "bugs" that don't reproduce under a
  real server.
- Frontend tooling is Deno (`deno task build` / `deno task dev`), not npm/bun.
  PHP quality gates: Laravel Pint + PHPStan (level 5). Tests: Pest, plus
  Playwright E2E under `tests/e2e` (headless; against the dev stack set
  `APP_URL=http://localhost:<HTTP_PORT>`).
- The dev stack bind-mounts the repo, `storage/` included, so tests run in it
  share the dev app's live data (cookies, backups, temp files, logs). Keep tests on
  throwaway paths; see "Unit Tests" in `docs/DEVELOPMENT.md`. Never delete
  `storage/app/temp`: it is PHP's temp and upload directory.
- Don't run one-off npm tools with `deno run npm:…` from the repo root: Deno
  installs them into the repo's `node_modules` and rewrites `deno.lock`. Run
  them from another directory.

## Gotchas

- Bumping `YTDLP_VERSION` means reviewing yt-dlp's new option destinations and
  regenerating `resources/python/ytdlp_known_destinations.json`; see "When
  yt-dlp Changes" in `docs/DEVELOPMENT.md`.
- Bumping `GALLERYDL_VERSION` also needs `GALLERYDL_SHA256` (see "Bundled
  Tool Versions" in `docs/DEVELOPMENT.md`). A new gallery-dl can change its
  JSON message format: compare a real `--dump-json` listing with
  `tests/Fixtures/gallery-dl/` and re-run `tests/Unit/GalleryDlPostTest.php`
  and `tests/Unit/GalleryDlTest.php` (its expression test runs the installed
  wheel).
- `resources/views/vendor/` holds published package views that override the
  installed ones and go stale. If a Filament component misbehaves after an
  update, compare them with `vendor/filament/*/resources/views/` first.
- Queue time limits are a chain: a job's `$timeout` < the Horizon supervisor
  `timeout` (`config/horizon.php`) < the queue's `retry_after`
  (`config/queue.php`). Horizon kills a worker it is scaling down once the
  supervisor timeout passes, mid-job or not, and the job then fails as "has
  been attempted too many times". Temp cleanup (`mgd.timeouts.stale_temp`)
  also has to wait longer than the longest job, and the download line's
  `STALE_STARTING_HOURS` (`app/Services/Line/DownloadLine.php`) longer than
  `retry_after`. Raise a job's `$timeout` and the rest have to follow;
  `tests/Unit/QueueTimeoutsTest.php` guards the order.
- Only `DownloadLine::start()` dispatches download jobs, and only outside its
  lock: on the `sync` queue the job runs at once and takes that lock too.
- Cookie files under `storage/app/cookies/` are secrets: never render, log or
  copy their contents (only counts, domains and when the login expires).
- `symfony/filesystem` looks unused, but production needs it: the container's
  start script runs `storage:link --relative`. Without it the link is never
  created and every media URL returns 404.
  `tests/Unit/ProductionDependenciesTest.php` guards it.

## CI & releases

- Every push to `master` builds multi-arch images (amd64 + arm64, ~35 minutes)
  for the next version (a Conventional-Commit-driven bump), then tags and
  publishes the release. The tag and release wait for the images, so a failed
  build creates neither; once a rerun of the failed jobs passes, the release
  follows. Docs-only commits should include `[skip ci]` in the message to avoid
  an extra build and release.
- Before pushing work that will merge to `master`, bring the bundled tools to
  their latest releases: `YTDLP_VERSION` (the latest yt-dlp nightly),
  `GALLERYDL_VERSION` with `GALLERYDL_SHA256`, and `DENO_VERSION` with the
  `denoland/deno` `FROM` line and `deno-version` in `ci.yml`. Every merge
  publishes an image, and one built with old tools makes users update them
  straight after installing. Follow "Bundled Tool Versions" and "When yt-dlp
  Changes" in `docs/DEVELOPMENT.md`, then rebuild the dev stack and run the
  suite before pushing.
- Pull requests build the image without pushing it, and only when one of its
  inputs changes: `.docker/`, `.dockerignore`, the Composer and Deno
  manifests, the other files the Dockerfile copies by name, or `ci.yml`. When
  the Dockerfile starts copying another file by name, add it to the `changes`
  job's list.
- The arm64 image leg builds under qemu emulation. If a stage dies with exit
  132 (`qemu: uncaught target signal 4`), that is a known GitHub-runner flake —
  rerun the job before investigating. The frontend stage is pinned to
  `--platform=$BUILDPLATFORM` so deno (V8) never runs emulated; keep it that
  way.
- `composer audit` is its own check (`.github/workflows/audit.yml`): part of
  every CI run, and daily against `master`. It follows the advisory feed, not
  the diff, so when it fails on a pull request that doesn't touch
  `composer.lock`, `master` itself is affected and every open pull request
  fails the same way. The daily run's `fix` job then opens a `fix(deps): …`
  pull request from `fix/composer-audit` with the lock file update; see
  "Security Advisories" in `docs/DEVELOPMENT.md`. That branch belongs to the
  workflow, which overwrites and deletes it: never commit there. If the job
  reports that it could not, fix `master` by hand from a branch of your own
  (`composer update <package>` for each package the audit names, transitive
  ones included). Once `master` is fixed, rebase the others (comment
  `@dependabot rebase` on Dependabot's).
