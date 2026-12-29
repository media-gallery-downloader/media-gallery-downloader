# Configuration

Configuring a running instance: editing media, tags, sites (cookies and
per-site arguments), download limits, yt-dlp behaviour, galleries and images,
filenames, and playback/re-encoding. See also
[Bulk Import](BULK_IMPORT.md); for install and deployment see
[Deployment](DEPLOYMENT.md).

## Editing Media & Tags

Each gallery thumbnail, and the video player, has an info (ⓘ) button that opens an
**edit** modal. The menu beside it downloads or deletes the item.

- **Title** — the media's display name. Editing it does **not** rename the file
  on disk or change its URL (that stays `<title>-<timestamp>.<ext>` from when it
  was downloaded); only the shown title changes.
- **Source** — where the item came from (a URL or a note). A web address shows
  as a link that opens in a new tab; press **Edit** beside it to change it.
- **Tags** — type to search existing tags or add a new one; recently-used tags
  are suggested. An item can carry any number of tags.

**Filtering by tag:** a tag bar above the gallery lists your favorite tags.
**Show all tags** opens the others, and **Show fewer** closes them again; your
browser remembers which. Tags on no media and no album are left out. Click
tags to filter the grid to items that have **all** of the selected tags; click
again (or **Clear**) to remove them. The tag filter is preserved as you sort,
search, and page, and is reflected in the URL so it can be bookmarked. A tag
you filter by always shows.

**Favorite tags:** open **Show all tags** and click the star on a tag to make
it a favorite, or to stop it being one. Favorites are the same for everyone
who uses this installation. A new tag is not a favorite until you star it.
Tags from before favorites existed start as favorites.

## Sites (Cookies and Per-Site Arguments)

Some sites only hand over media to a logged-in session, some need special
yt-dlp arguments, and some block whoever downloads too fast.
**Settings → Sites** has the settings for that, per site. Each site has:

- **Domains**: a download uses the site whose domain matches its URL.
  Subdomains are included (`reddit.com` also covers `old.reddit.com`), so a
  leading `www.` is dropped. Add a site's short-link domains too, such as
  `youtu.be` for YouTube or `redd.it` for Reddit. The most specific domain wins
  when two sites match, and a domain can belong to one site only.
- **Simultaneous downloads** and **Wait time**: how fast mgd downloads from the
  site (see [Download Limits](#download-limits)).
- **Cookies**: sent to yt-dlp only for that site's downloads. There is no
  shared cookies file, so a URL that no site covers gets no cookies.
- **Extra yt-dlp arguments**: added to the global arguments or, with **Combine
  with the global arguments** unchecked, used instead of them (see
  [Order of arguments](#order-of-arguments)).

Common reasons to add cookies:

- **YouTube**: age-restricted videos.
- **Reddit**: Reddit links (including videos hosted on redgifs and other
  providers embedded in a Reddit post) need two things in the Reddit site:
  cookies from a logged-in account, and `--impersonate firefox` in its
  arguments. Reddit refuses yt-dlp's own requests even with valid cookies, and
  refuses everyone who isn't logged in.
- Any other site that gates content behind a login.

### Adding Cookies to a Site

1. Use Firefox (its cookies stay valid longer than Chrome's) and log into the site.
2. Export the site's cookies in Netscape `cookies.txt` format, e.g. with the
   "Get cookies.txt LOCALLY" extension.
3. In **Settings → Sites**, add the site (or edit it) and paste the export into
   **Paste cookies**, or upload the file. For a new site, uploading a file with
   one site's cookies also fills in an empty name and domains.

The cookies must belong to one of the site's domains (cookies for a parent
domain, such as `google.com` for `accounts.google.com`, count). Stored cookies
are never shown again: the list only says how many there are, when they were
added and when the login expires. Editing a site without pasting new cookies
keeps the stored ones, and **Clear cookies** removes them. To delete several
sites at once, tick them (the box in the header ticks them all) and choose
**Delete selected**; their cookies are deleted too.

> **⚠️ Warning**: If you keep using the browser and account you exported the cookies from, the site may invalidate them quickly. For best results, export from a browser and account you don't otherwise use.

**Note**: Cookies expire over time. If downloads from a site start failing with
an authentication / login error, export fresh cookies and paste them into the
site again. When the login in a site's cookies has expired, a failed download
from that site says so, with the date, whatever the site itself answered.

The expiry date is the latest the login can last. For YouTube and Reddit it
comes from the login cookie itself. For other sites it comes from the cookies
named like a login, so it says "seems to expire".

A site can end a login before that date, for example when you change your
password or log out in the browser the cookies came from. The cookies don't show
it, but when the site then refuses a download, the error can say that the login
may have ended. Paste fresh cookies to fix it.

**Upgrading from a single cookies file**: earlier versions sent one
`cookies.txt` to every site (`YTDLP_COOKIES_FILE`, default
`storage/app/cookies.txt`). On the first start after upgrading, that file is
split into one site for each domain something was downloaded from: a source URL
in the library, or a failed or queued download. Subdomains and short links
count, so a `youtu.be` link counts for YouTube. Subdomains are folded into
their parent domain, and `youtu.be`, `youtube-nocookie.com` and `redd.it` are
added to the YouTube and Reddit sites. Cookies for every other domain are
dropped (a full browser export also holds banks, shops and ad networks), the
log lists those domains, and the file is removed. Rename the generated sites as
you like; to combine two, paste both exports into one site and delete the
other. If the file can't be imported, it is left in place and the reason is
logged. Version 0.7.0 imported every domain in the file; if that left sites you
don't need, delete them together as described above.
`YTDLP_COOKIES_FROM_BROWSER` is no longer supported: it only worked with a
browser on the same machine as yt-dlp.

## Lists and Playlists

The field on the Home page takes one link, or a list with one link per line, as
browser extensions copy the open tabs. Enter starts what the field holds, and
Shift+Enter adds a line.

What you paste is checked first. Links that repeat, are already in your library
or already in the queue are skipped, and lines that are no links are named and
left out. YouTube links are compared by video and Reddit links by post, so
different addresses of the same one count as one. An album that lacks items
isn't skipped: downloading it again fetches them. For a single link you already
have, the button says **Download again**.

A list is one entry on the **Queue** page, with its own **Cancel**. Its links
wait behind the ones you add one by one. A download that fails stays listed
there with a **Retry** button, and one message tells you when the whole list is
done.

A **playlist** becomes such a group, too. Each video is downloaded by itself and
tagged with the playlist's name; videos you already have only get the tag. This
also works for other sites whose pages yt-dlp reads as a playlist, which can
include a user's page. A video opened from a YouTube playlist
(`watch?v=…&list=…`) stays a single video, and YouTube channels are refused.
Private and deleted videos are left out.

## Download Limits

Many sites block whoever downloads too much at once. So mgd downloads one link
at a time from each site, and after each one waits a random 10 to 100 seconds
before it starts the next. Links from other sites don't wait for that: they
download alongside, up to 4 downloads in all.

The **Queue** page lists each busy site with the number of downloads running
and waiting, and how long until the next one starts. A site's oldest link goes
first, but the links you start one by one, retries included, go before lists and
playlists, and those go before automatic retries and the files a
[restored backup](BACKUP.md#restoring-from-backup) downloads again.

An album counts as one download: the requests for its items follow each other
without these waits. Two mgd installations don't know of each other's
downloads, so a site sees the sum of both.

### Changing the Limits

The defaults are at the top of **Settings → Sites**, with a **Save** button of
their own:

- **Simultaneous downloads (all sites together)**: 1 to 10, normally 4. Links from
  different sites download side by side up to this number.
- **Default simultaneous downloads (per site)**: 1 to 10. A finished download
  still counts towards this number until its wait is over.
- **Default wait time**: the shortest and the longest wait, each from 0 to 3600
  seconds. The same number twice gives a fixed wait, and 0 twice none.

To give one site other limits, edit it in the list below the defaults and fill
in its **Simultaneous downloads** or **Wait time**. An empty field uses the
default, also when that changes later. The two wait times belong together: enter
both, or leave both empty.

Waiting links follow a change within a minute. A wait that has already begun
keeps its length.

A download shows **Starting** until its worker is ready, usually for a few
seconds.

### What Counts as One Site

- A site in **Settings → Sites** is one site, with all its domains and their
  subdomains.
- Any other link counts for its host name, without a leading `www.`. So
  `example.com` and `www.example.com` are one site, but `m.example.com` is
  another. YouTube and Reddit are the exception: their subdomains and short
  links count as the same site.

To have several addresses share one limit, add them as the domains of one site.
A download counts only for the site of its link, also when its files come from
another one, as in a Reddit post that links an Imgur album.

### Too Many Requests

When a site refuses a download because it got too many requests (HTTP error
429, or YouTube's own words for it), mgd pauses that site for 60 to 75 minutes.
Downloads that are already running go on, but no new one starts. The Queue page
shows until when, and **Resume** ends the pause at once.

The refused link goes back to its old place in line and is tried again after the
pause. That doesn't count as a failed attempt. When the site refuses the same
link a third time, the download fails and isn't retried by itself: retry it from
the Logs page. A site that refuses only a video's captions isn't paused.

A single file of a gallery that is refused is first asked for again, up to five
times over about four minutes. When it stays refused, the download makes no more
requests: an album keeps the files it has, and gets the rest after the pause.

mgd reads the whole post again on each try. So an album that needs more requests
at once than its site allows can't be finished, by a retry from the Logs page
either; it keeps the files it has.

Adding a site in **Settings → Sites** for an address that is paused ends the
pause.

### Cancelling Downloads

On the Queue page, the ✕ of a download cancels it, and **Cancel all** cancels
every waiting and running one, after asking.

- A waiting download is gone at once.
- A running one shows **Cancelling…** until it has stopped, which takes about 10
  seconds at most, unless a file is already being saved. The programs working on
  it are stopped too, and what they had fetched is deleted. The site's next link
  then starts after the usual wait.
- A file that is already being copied to the library stays there.
- An album keeps the items saved so far. Downloading the post again fetches the
  missing ones.
- On an entry that says **Failed** or **Skipped**, the ✕ only removes the
  message. The automatic retry of a failed download goes on.

A cancelled download is not a failure and isn't retried by itself. If it was a
retry, its entry stays on the Logs page, where you can still retry it. **Cancel
all** doesn't touch the failed downloads whose next retry isn't in line yet:
delete those on the Logs page. A cancelled download of a restored file is
[not tried again](BACKUP.md#how-long-downloading-again-takes) either.

## yt-dlp Configuration

The application uses [yt-dlp](https://github.com/yt-dlp/yt-dlp) to download media from various online platforms. You can customize the download behavior by passing additional command line arguments.

### Configuring Extra Arguments

1. Navigate to **Settings** in the application
2. Expand the **Configuration** section
3. In the **yt-dlp extra arguments** field, enter any additional arguments you want to pass to yt-dlp
4. Click **Save**

The arguments apply to every yt-dlp step of a download: the metadata lookup and
the download itself. Quote values that contain spaces, as you would in a shell
(`--add-headers "Referer: https://example.com"`). Lines starting with `#` are
comments.

### Order of Arguments

A download's yt-dlp arguments come from up to three places, applied in this
order (when two set the same option, the later one wins):

1. **Global**: Settings → Configuration → yt-dlp Extra Arguments.
2. **Site**: the matching site's arguments (Settings → Sites), added to the
   global ones or replacing them.
3. **This download**: the one-off arguments from the Home page (below), added
   to everything from Settings or replacing it.

### One-off Arguments for a Download

The gear button beside the URL field on the Home page opens a field for
arguments that apply only to downloads started there, to every link of a list
too. With
**Combine with Settings arguments** checked (the default) they are added to the
global and site arguments; unchecked, they replace them, and leaving the field
empty then runs the download without any extra arguments. The gear stays
highlighted while one-off settings are active, and they stay filled in for the
next URL. They are saved with each download, so its retries (automatic or from
the Logs page) use them again, while global and site arguments are read fresh
at retry time.

### Example Configurations

**Limit download speed:**

```text
--limit-rate 5M
```

**Download specific format:**

```text
-f "bestvideo[height<=1080]+bestaudio/best[height<=1080]"
```

**Use a proxy:**

```text
--proxy socks5://127.0.0.1:1080
```

**Look like a regular browser** (some sites, Reddit among them, refuse yt-dlp's
own requests; the image includes
[curl_cffi](https://github.com/lexiforest/curl_cffi) for this, and it suits a
site's own arguments in Settings → Sites):

```text
--impersonate firefox
```

**Multiple arguments:**

```text
--limit-rate 5M --sleep-interval 5 --max-sleep-interval 30
```

> **Restricted arguments**: Arguments are checked with yt-dlp's own option
> parser when you save them and again before every download, so every spelling
> or abbreviation of an option counts. Options that run programs, load code or
> config files, update yt-dlp, read or write local files, change where files are
> saved, rewrite metadata fields, or dump request traffic are rejected, as are
> `--alias` and anything that isn't an option (such as an extra URL). Options
> that a newer yt-dlp adds are refused until they have been reviewed. If the
> arguments can't be checked, the download fails with the reason. For
> authentication, add the site's cookies in Settings → Sites (see
> [Sites](#sites-cookies-and-per-site-arguments)) rather than passing
> `--cookies` here.

For a complete list of available options, see the [yt-dlp documentation](https://github.com/yt-dlp/yt-dlp#usage-and-options).

## Galleries and Images

Every URL is first shown to [gallery-dl](https://codeberg.org/mikf/gallery-dl),
which knows the image sites (Imgur, Reddit and many more). What happens next
depends on what it finds:

- **A site gallery-dl doesn't support**: yt-dlp downloads it, as before.
- **A post with one video**: yt-dlp downloads it, as before.
- **A post with one image**: it is saved as an image.
- **A post with several items** (an Imgur album, a Reddit gallery): it is saved
  as an **album**, one tile in the gallery. Videos in the post stay in the
  album as items of their own.
- **A collection** (a subreddit, a user's page, a search or tag page): it is
  refused with a message, because mgd downloads single posts. A refused URL is
  not retried.

A post that links to other posts, such as a Reddit post linking an Imgur album,
gets the linked posts' images and videos too, each fetched with its own site's
settings (cookies, proxy). Up to 20 linked posts are followed. A linked post
that can't be read leaves the album partly saved, and a retry tries it again;
when it was all the post had, the download fails with its reason. Links to
collections and to sites gallery-dl doesn't support are left out.

When gallery-dl supports a site but fails, the download fails; it is not
handed to yt-dlp instead. It then retries like any other failed download.
Uploads and bulk import still take videos only.

Images are kept as JPEG, PNG, GIF, WebP, AVIF or BMP, judged by what the file
contains rather than its name. Anything else, SVG included, is not saved; in an
album it counts as a missing item.

### Albums

An album tile shows its first item and a count badge: `▣ 12` for twelve items,
`▶ 2` when two of them are videos, and `▣ 10/12` when two items could not be
saved. Click the tile to step through the album with the arrows, the ← and →
keys, a swipe, or the strip of thumbnails along the bottom.

- A partly saved album keeps what it saved. Downloading the post again (a
  retry, or the same URL pasted again) fetches only the missing items. A
  complete album is reported as already downloaded.
- A middle click opens the album's first item on a page of its own, with the
  same arrows, ← and → keys and thumbnail strip to step through the album.
- The tile's info (ⓘ) button edits the album's title, source (the post it came
  from) and tags. Tags and search apply to the album, not to its items.
- The tile's menu (☰) → **Delete** removes the album with all of its items and
  their files.

### gallery-dl Settings

gallery-dl runs with its own defaults plus a few settings built into mgd:

- **Reddit**: `api: rest`, `ciphers: chrome` and `tls12: false`; without them
  Reddit refuses gallery-dl's requests. Reddit also needs a logged-in session:
  add your Reddit cookies to the Reddit site in **Settings → Sites** (see
  [Sites](#sites-cookies-and-per-site-arguments)).
- **Every site**: `retries: 5` for files, so one that fails is tried six times
  instead of five. mgd uses the last one to stop in time at a site that
  [gets too many requests](#too-many-requests). It also stops gallery-dl when it
  would wait until a site's rate limit is over, and pauses the site instead.

gallery-dl uses the matching site's cookies, as yt-dlp does. Of the yt-dlp
arguments (global, per-site and one-off), these also apply to gallery-dl:
`--proxy`, `--source-address`, `-4`/`--force-ipv4`, `-6`/`--force-ipv6` and
`--limit-rate`. The other yt-dlp options don't.

### Keeping gallery-dl Current

As with yt-dlp and Deno, the **Stats** page's System Health section shows the
installed gallery-dl and an **Update Now** button when a newer release is out,
and **Settings → Maintenance** can update it on a schedule. An update replaces
the installed copy only when its checksum matches the one PyPI publishes and it
runs here.

## Captions

Videos downloaded with yt-dlp come with captions when the site has them. Each
caption is kept twice: embedded in the video file, for video players that read
embedded captions, and as a WebVTT file beside the video, named after it:

```text
My Day at the Zoo-1749134400.mp4
My Day at the Zoo-1749134400.en.vtt
My Day at the Zoo-1749134400.de-orig.vtt
```

**Settings → Configuration** chooses which:

- **Download captions** turns them on or off.
- **Caption languages** is a list of language codes, such as `en`, `de` or
  `pt-BR`, in order of preference. English is the default. For each language a
  video gets the uploader's captions, or else the site's own: its
  speech-to-text, or a machine translation of it. `en` also takes regional
  captions such as `en-GB`, and TikTok's `eng-US`; `pt-BR` takes only
  Brazilian Portuguese. Use the two-letter [language codes][iso-639], with a
  [country code][iso-3166] after a hyphen for a region.
- **Also keep captions in the video's own language** adds the language the
  video is in, so a German video brings back German as well as English. On
  YouTube that is the uploader's German captions, or else YouTube's own German
  speech-to-text (`de-orig`).

[iso-639]: https://en.wikipedia.org/wiki/List_of_ISO_639_language_codes
[iso-3166]: https://en.wikipedia.org/wiki/ISO_3166-1_alpha-2

A caption the site refuses is logged and skipped, and the video is kept
without it. YouTube often refuses machine translations with "HTTP Error 429".

A site or a single download can ask for other captions with `--sub-langs` in
its yt-dlp arguments, which replaces the languages above for those downloads.
yt-dlp reads each code there as a pattern that must match a whole code, so
`en` doesn't take `en-GB`, and `en.*` takes every code that starts with
`en`:

```text
--sub-langs en.*,de
```

The caption files go with their video. Deleting the video deletes them, a
backup records them, and a video that a restore downloads again brings its
captions back. `media:reencode` keeps only a video's picture and sound, so a
re-encoded video's captions are in its caption files only.

### Captions Embedded in Older Videos

Videos downloaded before mgd kept caption files may have their captions
embedded only, where the browser player can't show them. **Caption
extraction** in **Settings → Maintenance** copies them out to caption files,
or from the command line:

```bash
docker compose exec app php artisan media:extract-captions
```

It queues a job for each video without caption files, so a large library
works through the queue in the background, and it can run again safely. Each
text caption track becomes a caption file named after its language tag
(`eng` becomes `en`), one per language. Picture-based subtitles, such as
those ripped from DVDs and Blu-rays, are skipped, as are videos that already
have caption files.

## Failed Downloads & Retries

Downloads that fail are recorded on the **Logs** page, and a red badge on its
nav item shows how many failed downloads/uploads are outstanding (it disappears
at zero). A failed download is retried automatically up to twice: at the
earliest 10 minutes after it failed, and 40 minutes after the first retry
failed. An hourly task puts the retries that are due in line, 10 at most each
time, where they wait behind the links you started (see
[Download Limits](#download-limits)). After **3 attempts** in total the item is
marked permanently failed and left for manual retry from the Logs page.

Some downloads are not retried automatically: a link to a
[collection](#galleries-and-images), such as a subreddit or a user's page, one
its site [refused three times](#too-many-requests), and one you
[cancelled](#cancelling-downloads).

The files a [restored backup](BACKUP.md#how-long-downloading-again-takes)
downloads again are an exception: one that fails is only reported in the
application's log, and isn't retried.

A later successful download of the same URL resolves its failure record, also
one that isn't retried any more. The badge no longer counts it then, but the
entry stays listed until you delete it or use the section's **Clear all**. A
failed download started with one-off yt-dlp arguments shows them, since its
retries use them again. A file that a restored backup downloads again doesn't
resolve an earlier failure record of its URL.

Restarting or updating mgd interrupts the running downloads. They go back to
their old place in line and start again by themselves, which doesn't count as a
failed attempt. But when the same download is interrupted a third time, it fails
and is retried like any other: it may be what stops its worker, for example by
using up the memory, and would hold up its site for good.

Slow hosts are given time: a single download may run for up to 100 minutes
before it is stopped and recorded as failed.

## Media Filenames

Media is stored on disk using the item's title plus the unix timestamp (seconds)
of when it was added, e.g. a video titled "My Day at the Zoo" becomes:

```text
My Day at the Zoo-1749134400.mkv
```

This applies to every way media enters the app — downloads, uploads, bulk
imports, and backup restores. The display name shown in the gallery is unchanged.

Titles are made safe for the filesystem and for serving over HTTP:

- Path separators (`/`, `\`), Windows-reserved characters (`: * ? " < > |`), and
  control characters are removed; runs of whitespace are collapsed. Unicode
  letters and emoji are kept.
- The filename is capped at 255 bytes (Linux `NAME_MAX`), without splitting a
  multi-byte character.
- If two items would produce the same name, a `-2`, `-3`, … suffix is added.
- The on-disk name keeps spaces/readable characters; the URL used to serve the
  file is URL-encoded, so spaces and special characters work in the browser.

### Migrating existing files

If you have a library that predates this scheme (files named with a UUID), a
one-off command renames the existing files (and their thumbnails) and updates
the database records. It is safe to re-run (already-renamed files are skipped).

```bash
# Preview every planned rename without changing anything
docker compose exec app php artisan media:rename-files --dry-run

# Apply the renames
docker compose exec app php artisan media:rename-files
```

The command moves each file, then updates its record (rolling the file move back
if the database update fails), and reports how many were renamed, skipped,
missing, or had collisions resolved. Files whose source is missing on disk are
left untouched.

## Video Playback & Media Maintenance

The in-app preview uses a self-hosted [Vidstack](https://vidstack.io) player
(bundled via Vite — no CDN, no telemetry). It recovers from network stalls and
errors, and tears its connection down cleanly when the modal closes. Its
controls sit in a black band below the video instead of overlaying it, so
burned-in subtitles are never covered. Media is
still stored and served as a **single, plain file** (e.g. `mp4`), so it remains
directly downloadable and playable from an SMB/NFS share — nothing is repackaged
into segmented streams.

For smooth seeking over HTTP, downloaded/imported videos are **faststarted** (the
`moov` atom is moved to the front of the file) automatically on ingestion. Three
maintenance commands cover existing libraries:

```bash
# 1. Faststart any pre-existing files (moov atom -> front). Safe, lossless,
#    in-place; already-optimised files are skipped.
docker compose exec app php artisan media:remux-faststart --dry-run
docker compose exec app php artisan media:remux-faststart

# 2. Report files whose video/audio codec is OUTSIDE the browser baseline
#    (config: config/mgd.php -> codecs, env MGD_BASELINE_VIDEO/AUDIO).
docker compose exec app php artisan media:probe-codecs
docker compose exec app php artisan media:probe-codecs --json

# 3. Re-encode. Two modes (always --dry-run first):
#    a) compatibility (default): non-baseline codec -> H.264/AAC so it plays
#       everywhere.
docker compose exec app php artisan media:reencode --dry-run
docker compose exec app php artisan media:reencode

#    b) --shrink: re-encode large, already-compatible files to a smaller codec
#       (HEVC by default). LOSSY + CPU-heavy, so it is opt-in and gated by
#       --min-size. HEVC stays in the baseline because modern clients (incl.
#       Firefox on Windows) play it.
docker compose exec app php artisan media:reencode --shrink --min-size=500M --dry-run
```

`media:reencode` flags: `--id=` (limit to specific media IDs), `--to=h264|hevc`,
`--min-size=` (e.g. `500M`, `2G`), `--crf=` (quality; lower = better/larger;
defaults to 26 for HEVC and 21 for H.264 with every `--accel`, see
[how hardware encoders read it](#how---crf-maps-onto-hardware-encoders)),
`--accel=none|vaapi|nvenc`. The re-encoded file replaces the original in place
(its size — and, if the container changed, its name/URL — are updated).

### Hardware-accelerated re-encoding (optional)

Re-encoding runs in **software by default** (`--accel=none`) and works on any
host. The published `latest` image is GPU-neutral — hardware encode is opt-in, so
it never assumes a particular vendor. First see what's actually available inside
the container:

```bash
docker compose exec app php artisan media:encoders
```

Then enable your GPU:

- **Intel / AMD (VAAPI):** use the `latest-vaapi` image tag (it bundles VAAPI
  drivers for both Intel and AMD) and pass `/dev/dri` into the container in
  your compose file. Then run with `--accel=vaapi`. The render node (default
  `/dev/dri/renderD128`) is set by `MGD_VAAPI_DEVICE`.
- **NVIDIA (NVENC):** works on the plain image — `ffmpeg`'s `*_nvenc` encoders
  load the host driver at runtime via the [NVIDIA Container Toolkit](https://docs.nvidia.com/datacenter/cloud-native/container-toolkit/latest/install-guide.html).
  Add the toolkit on the host + a GPU reservation in compose, then `--accel=nvenc`.
  Decoding runs on the GPU as well (NVDEC) and falls back to the CPU for input
  it can't decode (e.g. 10-bit or 4:2:2 H.264, ProRes).

```bash
docker compose exec app php artisan media:reencode --shrink --accel=vaapi --min-size=1G
```

#### How `--crf` maps onto hardware encoders

Every `--accel` takes the same `--crf` value and default, passed 1:1 to the
encoder's own quality option:

| `--accel` | ffmpeg option | What `--crf N` means |
| --- | --- | --- |
| `none` | `-crf N` | libx264 / libx265 constant rate factor |
| `nvenc` | `-rc vbr -cq N` | NVENC constant-quality target |
| `vaapi` | `-global_quality N` | ICQ (the driver's CRF-like constant-quality mode) at quality N where the driver supports it, as Intel's iHD driver does; otherwise CQP, a fixed quantizer (QP) of N, e.g. on AMD's Mesa driver |

The scale is the same (0–51), but the same number doesn't give the same file:
hardware encoders trade compression efficiency for speed. Measured on an Intel
Iris Xe iGPU with two 1080p test clips:

- **ICQ at the CRF number** (the `vaapi` default on Intel): 0.8–1.3× the size of
  libx264/libx265 at that CRF, with somewhat lower quality (0.1–0.4 dB PSNR
  below libx264, 0.2–1.9 dB below libx265).
- **ICQ two below the CRF number** (e.g. `--crf=24` for HEVC): roughly
  libx264/libx265 quality (within 0.6 dB) at 1.15–1.5× their size.
- **CQP at the CRF number**: 1.0–1.7× the size, at −0.8 to +1.3 dB PSNR
  against libx264/libx265. If CQP is what your driver uses and `--shrink` saves
  less than expected, raise `--crf`.
