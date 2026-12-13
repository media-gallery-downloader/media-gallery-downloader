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
  source URL
- **Records with neither**, such as an upload or a bulk import whose file is
  gone, are skipped and listed after the restore: there is nothing to download
  them from
- **Albums** come back with their items in order; when the album is already
  here (the same post), the restored items join it
- **Tags** come back on the albums and media the restore adds; albums and media
  already here keep the tags they have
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
   - Go to Settings → Maintenance → Restore
   - Upload your backup file

3. **After restore:**
   - Videos with local files will be immediately available
   - Videos without local files (but with source URLs) will be queued for download
   - Check the queue status in the application to monitor re-downloads
   - Set up **Settings → Sites** again and paste each site's cookies: a restore
     only imports media, and cookies are never part of a backup (they live in
     `storage/app/cookies/`, outside the database). Do this before the queued
     re-downloads run if any of them need a login.
