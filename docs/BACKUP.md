# Backup and Restore

The application includes built-in backup and restore functionality to help you safeguard your media database and migrate between installations.

## Creating Backups

Backups can be created automatically on a schedule or manually:

1. Navigate to **Settings** in the application
2. Expand the **Maintenance** section
3. Find the **Database backup** row
4. Select days and time for automatic backups, then click **Save**
5. Click **Run Now** to create an immediate backup

Backups are stored in `storage/app/data/backups/` and are automatically cleaned up based on the retention period (default: 30 days).

Each SQLite backup is a single, self-contained file: a snapshot of the whole database at the moment it was taken, including changes SQLite still holds in its write-ahead log (`database.sqlite-wal`). Copying `database.sqlite` by hand while the application runs does not give you that.

## Downloading Backups

To download a backup for offsite storage or migration:

1. In **Settings** → **Maintenance**, find the **Database backup** row
2. Click the **Download** button
3. Select the backup you want to download from the list

## Restoring from Backup

To restore your media database from a backup:

1. In **Settings** → **Maintenance**, find the **Database backup** row
2. Click the **Restore** button
3. Select your backup file (`.sql`, `.sqlite`, or `.db`)
4. Review the warning and click to upload

**What happens during restore:**

- **Existing records** with the same name and size, or the same source URL, are
  skipped (no duplicates created), so restoring a backup twice adds nothing
  the second time
- **Records whose files are here** are restored, and their thumbnails
  regenerated
- **Records whose files are missing** are queued to download again from their
  source URL, which can take hours or days (see
  [below](#how-long-downloading-again-takes))
- **Records with neither**, such as an upload or a bulk import whose file is
  gone, are skipped and listed after the restore: there is nothing to download
  them from
- **Albums** come back with their items in order; when the album is already
  here (the same post), the restored items join it
- **Tags** come back on the albums and media the restore adds; albums and media
  already here keep the tags they have
- **Favorite tags** in the backup become favorites here, and no tag stops
  being one. The tags a backup from before favorites adds become favorites
- **Captions** come back with their video: a video whose file is here gets
  back the caption files that are here too, and a video downloaded again
  brings its captions with it
- The restore process is additive - it won't delete any existing data
- **Notifications** show a summary of imported, queued, skipped duplicates, and skipped no-source records

**Supported backup formats:**

- SQLite database files (backups created by this application)
- SQL dumps made by `mysqldump`, or standard SQL dumps such as the output of
  `sqlite3`'s `.dump`. Rows are read by column name, so a dump needs its
  `CREATE TABLE` statements, or `INSERT` statements that name their columns.
  A dump the restore can't read fails with a message saying why, before
  anything is added.

### How Long Downloading Again Takes

Files that are downloaded again follow the [download limits](CONFIGURATION.md#download-limits): by default one at a time from each site, with a random wait of 10 to 100 seconds after each, 55 on average. For 1,000 links from one site, the waits alone take 1,000 × 55 = 55,000 seconds, a little over 15 hours. The downloads themselves come on top of that.

- Each site has its own waits, so links from several sites download alongside each other.
- Every item of an album is a download of its own here, also when the album was one download at first.
- Links you start in the meantime go first.
- To make it faster, allow the site more simultaneous downloads or a shorter wait in **Settings → Sites**. A site that is asked too often may refuse downloads, though.

A file that can't be downloaded again is only reported in the application's log, and isn't retried. Nor is one whose download you cancel on the **Queue** page. The item stays in the library without its file, and restoring the backup again skips it because it is there. To try again:

- **An item that isn't in an album**: delete it, and restore the backup once more.
- **An item in an album** can't be deleted by itself, only the whole album with all its files. So first check that each of the album's other files is in your own copy of `storage/app/data/media/`, or can still be downloaded from its source. Also create a new backup: it lists every item the album has now, but holds no files. Then delete the album, put the copied files back, and restore the new backup. The files that are missing are downloaded again.

## Migration to a New Server

To migrate your media library to a new server (e.g., Synology NAS):

1. **On the old server:**
   - Create a fresh backup via Settings → Maintenance → Run Now
   - Download the backup file
   - Copy your `storage/app/data/media/` directory (the actual video files and
     their caption files)

2. **On the new server:**
   - Set up the application following the Quick Start guide
   - Copy the media files to `./data/media/` (or `./storage/app/data/media/` for development)
   - Set up **Settings → Sites** again: paste each site's cookies and enter its
     download limits. A restore only imports media, and cookies are never part
     of a backup (they live in `storage/app/cookies/`, outside the database).
     Do this first, because downloading missing files again starts right after
     the restore, and one that fails for want of a login isn't retried
   - Go to Settings → Maintenance → Restore
   - Upload your backup file

3. **After restore:**
   - Videos with local files will be immediately available
   - Videos without local files (but with source URLs) will be queued for download
   - Check the **Queue** page to follow those downloads
