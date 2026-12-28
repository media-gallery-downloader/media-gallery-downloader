# Media Gallery Downloader

A web application built with Laravel and FrankenPHP for downloading and managing media content from various online sources.

![Screenshot](.github/images/screenshot.jpg)

## Features

- **Multi-source Media Downloading**: Download content from various online platforms
- **Image Galleries**: Imgur albums, Reddit galleries and other posts [gallery-dl](https://codeberg.org/mikf/gallery-dl) supports are saved as albums you step through; single images are saved as images (see [Galleries and Images](docs/CONFIGURATION.md#galleries-and-images))
- **Direct File Upload**: Upload videos, or archives of them, to the gallery
- **Gallery Management**: Organize downloaded media in a gallery interface, with tags to filter by; your favorite tags stay in view (see [Editing Media & Tags](docs/CONFIGURATION.md#editing-media--tags))
- **Captions**: Downloaded videos keep their captions in the languages you choose, the uploader's or the site's, embedded and as WebVTT files beside them; the captions embedded in older videos can be copied out too (see [Captions](docs/CONFIGURATION.md#captions))
- **Readable Filenames**: Files are stored as `<title>-<timestamp>.<ext>` (see [Media Filenames](docs/CONFIGURATION.md#media-filenames))
- **High Performance**: Built on FrankenPHP for optimal performance
- **Secure**: Rootless containerized deployment with proper security headers
- **Responsive Design**: Works seamlessly on desktop and mobile devices
- **Background Processing**: Queue-based processing for downloads and uploads
- **Lists and Playlists**: Paste a list of links, one per line, or a playlist, and each video is downloaded in turn; links you already have are skipped, and a playlist's videos are tagged with its name (see [Lists and Playlists](docs/CONFIGURATION.md#lists-and-playlists))
- **Download Limits**: Different sites download side by side, up to four downloads in all, and each site gets one at a time with a random wait in between; mgd pauses a site that gets too many requests, and any download can be cancelled. All limits can be changed, also for a single site (see [Download Limits](docs/CONFIGURATION.md#download-limits))
- **Resilient Downloads**: Failed downloads retry automatically with exponential backoff; the Logs page tracks outstanding failures
- **Per-site Cookies & Arguments**: Give each site its own login cookies and yt-dlp arguments, and add one-off arguments to a single download (see [Sites](docs/CONFIGURATION.md#sites-cookies-and-per-site-arguments))
- **SQLite Database**: Lightweight, file-based database for easy deployment

## Technology Stack

- **Backend**: Laravel 12, PHP 8.4, FrankenPHP
- **Frontend**: Filament 3, Alpine.js, Tailwind CSS v4
- **Frontend Build**: Deno + Vite + Laravel Vite Plugin
- **Gallery Downloads**: gallery-dl
- **Unit Testing**: Pest PHP
- **Acceptance Testing**: Deno with Playwright
- **Database**: SQLite
- **Web Server**: Caddy (via FrankenPHP)
- **Container**: Docker with multi-stage builds
- **Process Management**: Supervisor for background services

## Prerequisites

- Docker and Docker Compose
- Linux/macOS/Windows with WSL2

## Quick Start

The fastest way — download the management script and install:

```bash
curl -fsSL https://raw.githubusercontent.com/media-gallery-downloader/media-gallery-downloader/master/mgd.sh -o mgd.sh
chmod +x mgd.sh
./mgd.sh install
```

### Management Commands

```bash
./mgd.sh              # Show available commands
./mgd.sh install      # Fresh install (downloads docker-compose.yml and .env)
./mgd.sh update       # Pull latest image and restart
./mgd.sh up           # Create and start containers
./mgd.sh down         # Stop and remove containers
./mgd.sh start        # Start existing containers
./mgd.sh stop         # Stop containers (without removing)
./mgd.sh logs         # View logs
./mgd.sh fixperms     # Fix storage directory permissions
./mgd.sh selfupdate   # Update the mgd.sh script
```

## Manual Setup

The manual way to run Media Gallery Downloader using the pre-built Docker image from GitHub Container Registry.

### 1. Create Project Directory

```bash
mkdir -p media-gallery-downloader/storage && cd media-gallery-downloader
```

`storage/` holds all persistent data. Create it yourself rather than leaving it to Docker: a directory Docker creates is owned by root, and the container, which runs as UID 1000, cannot write to it. If your own UID is not 1000 (check with `id -u`), give the directory to the container's user:

```bash
sudo chown 1000:1000 storage
```

### 2. Download Docker Compose File

```bash
curl -O https://raw.githubusercontent.com/media-gallery-downloader/media-gallery-downloader/master/docker-compose.yml
```

### 3. (Optional) Configure Environment

To customize settings like port, timezone, or data paths:

```bash
curl -O https://raw.githubusercontent.com/media-gallery-downloader/media-gallery-downloader/master/.env.docker.example
mv .env.docker.example .env
```

Edit `.env` to adjust settings. See [Environment Variables](docs/DEPLOYMENT.md#environment-variables) for available options. If you change `DATA_PATH`, create that directory the same way as `storage/` in step 1.

### 4. Start the Application

```bash
docker compose up -d
```

## Access the Application

- **HTTP**: <http://localhost:8080>

The application serves HTTP only by default. For HTTPS, place behind a reverse proxy (see below).

The application will automatically:

- Set up the database
- Run migrations and seeders
- Start background services

## Security

> [!WARNING]
> **This application has no built-in authentication.** The admin panel and all of
> its pages — Home, Queue, Logs, Settings, Stats, media management — as well as
> the routes that delete media and albums and download database backups are
> accessible to anyone who can reach the app over the network. The app is
> designed to run on a trusted, private network.
>
> **Do NOT expose this app directly to the public internet.** Put it behind an
> authentication layer such as:
>
> - Reverse-proxy basic auth (Caddy `basicauth`, nginx `auth_basic`)
> - An identity-aware proxy (Authelia, Authentik, oauth2-proxy)
> - A private network / VPN (Tailscale, WireGuard)
>
> See [Using a Reverse Proxy](docs/DEPLOYMENT.md#using-a-reverse-proxy-recommended-for-production)
> for a starting point.

To report a vulnerability, see the [security policy](SECURITY.md).

## Documentation

- **[Deployment](docs/DEPLOYMENT.md)** — production setup, environment variables, reverse proxy, updating.
- **[Backup & Restore](docs/BACKUP.md)** — creating and downloading backups, restoring, migrating to a new server.
- **[Configuration](docs/CONFIGURATION.md)** — editing media & tags, sites (per-site cookies and arguments), download limits, yt-dlp options (global, per-site and per-download), galleries & images, failed downloads & retries, filenames, playback & hardware re-encoding.
- **[Bulk Import](docs/BULK_IMPORT.md)** — importing large numbers of files from a directory.
- **[Development](docs/DEVELOPMENT.md)** — architecture, local development, frontend build, linting, testing.

## AI Disclaimer

See [AI_DISCLAIMER.md](AI_DISCLAIMER.md) for information about AI assistance used in development.

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## Legal Notice

The Docker image includes third-party software under its own licenses. mgd's own
code is MIT; it runs yt-dlp, gallery-dl, FFmpeg and Deno as separate programs
rather than building them into itself.

- **From the official FrankenPHP image:** FrankenPHP (MIT), which includes Caddy
  (Apache-2.0), and PHP (PHP License). The PHP extensions mgd adds are built
  from their own sources and keep their own licenses.
- **Installed from outside Debian:** yt-dlp (Unlicense), gallery-dl (GPL-2.0; its
  source is the installed package), Deno (MIT), and curl_cffi (MIT, with its own
  build of curl) along with the Python packages it needs: cffi (MIT-0),
  pycparser (BSD-3-Clause) and certifi (MPL-2.0).
- **mgd's libraries:** the PHP libraries (Laravel, Filament and others) and the
  JavaScript built into its pages keep their own licenses, mostly MIT.
- **Everything else**, FFmpeg included, comes from Debian packages, whose
  licenses are in `/usr/share/doc/<package>/copyright` and whose source is in
  Debian's archive. The `-vaapi` image adds GPU drivers from Debian, including
  the non-free Intel Media Driver.

You are responsible for following the terms of the sites you download from and the copyright law where you live. Some codecs used by FFmpeg and the GPU drivers may be covered by patents.
