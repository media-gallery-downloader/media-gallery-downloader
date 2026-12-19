# Security Policy

## Supported Versions

Only the [latest release](https://github.com/media-gallery-downloader/media-gallery-downloader/releases/latest)
gets security fixes. Each fix is a new release, so update before you report a
problem.

## Reporting a Vulnerability

Please **do not** open a public issue for a security vulnerability.

Report it privately through GitHub instead:
<https://github.com/media-gallery-downloader/media-gallery-downloader/security/advisories/new>

Include what an attacker can do, the steps to reproduce it, and the version you
run (shown on the Stats page). Leave out your cookies, your `.env` file and
anything else private.

## What Counts

The app has no login of its own and is meant for a trusted, private network
(see [Security](README.md#security)). Anyone who can reach it can use every
page, so that alone is not a vulnerability. These are:

- A website, link, media file or archive that can run code in the app, or write
  outside the folders meant for it, when someone downloads or uploads it.
- Reading files the app doesn't offer, such as `.env` or a site's cookies.
- Another website acting on the app through the browser of someone who uses it.

Report problems in yt-dlp, gallery-dl, FFmpeg, Deno or another bundled tool to
that project. If a release of this app ships an affected version, tell us too.
