<?php

namespace App\Services\Maintenance;

use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\Album;
use App\Models\Media;
use App\Services\ThumbnailService;
use App\Settings\MaintenanceSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Handles database backup and restore operations
 */
class BackupService extends BaseMaintenanceService
{
    public function __construct(
        protected ThumbnailService $thumbnailService
    ) {}

    /**
     * Create database backup
     */
    public function createDatabaseBackup(): ?string
    {
        $backupDir = config('mgd.backups_path');
        if (! File::exists($backupDir)) {
            File::makeDirectory($backupDir, 0755, true);
        }

        // Use .sqlite extension for SQLite backups, .sql for MySQL dumps
        $extension = config('database.default') === 'sqlite' ? 'sqlite' : 'sql';
        $filename = 'backup_'.now()->format('Y-m-d_His').'.'.$extension;
        $filepath = $backupDir.'/'.$filename;

        $database = config('database.connections.sqlite.database');

        if (config('database.default') === 'sqlite' && $database) {
            // Resolve relative paths from base_path() for consistent behavior
            // (CLI runs from /app, web runs from /app/public)
            if (! str_starts_with($database, '/')) {
                $database = base_path($database);
            }

            if ($this->snapshotSqliteDatabase($database, $filepath)) {
                Cache::put('last_database_backup', now());
                $this->cleanupOldBackups();
                $this->sendNotification('Database Backup', "Backup created: {$filename}", true);

                return $filepath;
            }
        } else {
            // MySQL backup using mysqldump
            $filepath = $this->createMysqlBackup($filepath);
            if ($filepath) {
                return $filepath;
            }
        }

        $this->sendNotification('Database Backup', 'Backup failed!', false);

        return null;
    }

    /**
     * Write a point-in-time snapshot of a SQLite database to a single file.
     *
     * The app runs SQLite in WAL mode, where recent changes live in
     * database.sqlite-wal until a checkpoint moves them into the main file.
     * Copying the main file would miss them (and could catch a checkpoint
     * half-way), so SQLite writes the snapshot itself: VACUUM INTO (SQLite
     * 3.27+) reads the whole database, WAL included, in one read transaction.
     *
     * It gets its own connection because VACUUM cannot run inside a
     * transaction, which the app's connection may have open.
     */
    protected function snapshotSqliteDatabase(string $database, string $filepath): bool
    {
        // VACUUM INTO refuses to write over an existing file, so the snapshot
        // is built next to its destination and then moved into place. That
        // also means a file with a backup's name is always a complete one.
        $partial = $filepath.'.'.uniqid().'.tmp';

        try {
            // Opening a missing SQLite file creates it, and an empty database
            // must not pass for a backup.
            if (! File::exists($database)) {
                throw new \RuntimeException("{$database} does not exist");
            }

            $connection = new \PDO('sqlite:'.$database);
            $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $connection->prepare('VACUUM INTO ?')->execute([$partial]);

            return File::move($partial, $filepath);
        } catch (\Throwable $e) {
            Log::error('Database backup failed: '.$e->getMessage());

            return false;
        } finally {
            // Already gone if the move worked.
            File::delete($partial);
        }
    }

    /**
     * Create MySQL backup using mysqldump
     */
    protected function createMysqlBackup(string $filepath): ?string
    {
        $connection = config('database.default');
        $host = config("database.connections.{$connection}.host");
        $port = config("database.connections.{$connection}.port");
        $database = config("database.connections.{$connection}.database");
        $username = config("database.connections.{$connection}.username");
        $password = config("database.connections.{$connection}.password");

        $command = sprintf(
            'mysqldump --host=%s --port=%s --user=%s --password=%s %s > %s',
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($password),
            escapeshellarg($database),
            escapeshellarg($filepath)
        );

        exec($command, $output, $returnCode);

        if ($returnCode === 0) {
            Cache::put('last_database_backup', now());
            $this->cleanupOldBackups();
            $filename = basename($filepath);
            $this->sendNotification('Database Backup', "Backup created: {$filename}", true);

            return $filepath;
        }

        return null;
    }

    /**
     * Clean up old database backups
     */
    public function cleanupOldBackups(): int
    {
        $settings = app(MaintenanceSettings::class);
        $retentionDays = $settings->database_backup_retention_days ?? 30;

        $backupDir = config('mgd.backups_path');
        if (! File::exists($backupDir)) {
            return 0;
        }

        $cutoffTime = now()->subDays($retentionDays)->timestamp;
        $deletedCount = 0;

        foreach (File::files($backupDir) as $file) {
            if ($file->getMTime() < $cutoffTime) {
                File::delete($file->getPathname());
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    /**
     * Get list of database backups
     */
    public function getBackups(): array
    {
        $backupDir = storage_path('app/backups');
        if (! File::exists($backupDir)) {
            return [];
        }

        $backups = [];
        foreach (File::files($backupDir) as $file) {
            $backups[] = [
                'name' => $file->getFilename(),
                'path' => $file->getPathname(),
                'size' => $file->getSize(),
                'created_at' => Carbon::createFromTimestamp($file->getMTime()),
            ];
        }

        // Sort by date descending
        usort($backups, fn ($a, $b) => $b['created_at']->timestamp - $a['created_at']->timestamp);

        return $backups;
    }

    /**
     * Restore media records from a SQL backup file
     *
     * @param  string  $sqlContent  The SQL content from backup file
     * @return array ['imported' => int, 'skipped' => int, 'queued' => int]
     */
    public function restoreFromBackup(string $sqlContent): array
    {
        // Check if this is a SQLite database file (starts with "SQLite format 3")
        if (str_starts_with($sqlContent, 'SQLite format 3')) {
            return $this->restoreFromSqliteBackup($sqlContent);
        }

        // Otherwise, try to parse as SQL INSERT statements
        return $this->restoreFromSqlDump($sqlContent);
    }

    /**
     * Restore from a SQLite database backup
     */
    protected function restoreFromSqliteBackup(string $dbContent): array
    {
        $imported = 0;
        $skipped = 0;
        $queued = 0;
        $duplicateRecords = [];
        $noSourceRecords = [];

        // Create a temporary file for the backup database
        $tempDbPath = storage_path('app/temp/restore_'.uniqid().'.db');
        if (! File::exists(dirname($tempDbPath))) {
            File::makeDirectory(dirname($tempDbPath), 0755, true);
        }

        try {
            file_put_contents($tempDbPath, $dbContent);

            // Connect to the backup database
            $backupDb = new \PDO('sqlite:'.$tempDbPath);
            $backupDb->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            // Albums first, so their items can be linked as they come in.
            // A backup from before albums has no albums table and no
            // album_id column, and restores as it always did.
            $albumIds = $this->restoreAlbums($backupDb);

            // Get all media records from backup
            $stmt = $backupDb->query('SELECT * FROM media');
            $backupRecords = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($backupRecords as $record) {
                $albumId = isset($record['album_id']) ? ($albumIds[(int) $record['album_id']] ?? null) : null;
                $result = $this->processBackupRecord($record, $albumId);
                $imported += $result['imported'];
                $skipped += $result['skipped'];
                $queued += $result['queued'];
                if ($result['no_source']) {
                    $noSourceRecords[] = $result['no_source'];
                }
                if ($result['duplicate']) {
                    $duplicateRecords[] = $result['duplicate'];
                }
            }

            Log::info('Restored from SQLite backup', [
                'imported' => $imported,
                'skipped' => $skipped,
                'queued' => $queued,
                'no_source' => count($noSourceRecords),
                'duplicates' => count($duplicateRecords),
            ]);
        } finally {
            // Clean up temp file
            if (File::exists($tempDbPath)) {
                File::delete($tempDbPath);
            }
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'queued' => $queued,
            'no_source' => $noSourceRecords,
            'duplicates' => $duplicateRecords,
        ];
    }

    /**
     * Restore a backup's albums: an album already here (same site key, or
     * same post URL for one without a key) is reused, any other is created with its title, source, site key, expected
     * item count and tags.
     *
     * @return array<int, int> the backup's album IDs mapped to this database's
     */
    protected function restoreAlbums(\PDO $backupDb): array
    {
        if (! $this->backupHasTable($backupDb, 'albums')) {
            return [];
        }

        $albumIds = [];
        foreach ($backupDb->query('SELECT * FROM albums')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $siteKey = ($row['site_key'] ?? null) ?: null;
            $expected = (int) ($row['expected_count'] ?? 0);
            $album = Album::findForPost($siteKey, (string) ($row['source'] ?? ''));

            if ($album !== null) {
                if ($expected > $album->expected_count) {
                    $album->update(['expected_count' => $expected]);
                }
            } else {
                $album = Album::create([
                    'title' => ($row['title'] ?? null) ?: 'Album',
                    'source' => (string) ($row['source'] ?? ''),
                    'site_key' => $siteKey,
                    'expected_count' => $expected,
                ]);

                $tags = $this->backupTagNames($backupDb, Album::class, (int) $row['id']);
                if ($tags !== []) {
                    $album->attachTags($tags);
                }
            }

            $albumIds[(int) $row['id']] = $album->id;
        }

        return $albumIds;
    }

    /**
     * Tag names a backup gives one model (spatie/laravel-tags stores each
     * name as JSON keyed by locale).
     *
     * @return list<string>
     */
    private function backupTagNames(\PDO $backupDb, string $type, int $id): array
    {
        if (! $this->backupHasTable($backupDb, 'tags') || ! $this->backupHasTable($backupDb, 'taggables')) {
            return [];
        }

        $stmt = $backupDb->prepare('SELECT tags.name FROM tags JOIN taggables ON taggables.tag_id = tags.id WHERE taggables.taggable_type = ? AND taggables.taggable_id = ?');
        $stmt->execute([$type, $id]);

        $names = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $decoded = json_decode((string) $name, true);
            $name = is_array($decoded) ? ($decoded[app()->getLocale()] ?? reset($decoded)) : $name;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function backupHasTable(\PDO $backupDb, string $table): bool
    {
        $stmt = $backupDb->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Process a single backup record for import; $albumId links it to its
     * restored album, at its backed-up position.
     */
    protected function processBackupRecord(array $record, ?int $albumId = null): array
    {
        $result = ['imported' => 0, 'skipped' => 0, 'queued' => 0, 'no_source' => null, 'duplicate' => null];

        // Skip records without source URL - they can't be re-downloaded
        if (empty($record['source'])) {
            $result['no_source'] = $record['name'] ?? 'Unknown';

            return $result;
        }

        // Check if record already exists (by name + size, or by source URL)
        $existing = Media::where(function ($query) use ($record) {
            $query->where('name', $record['name'])
                ->where('size', $record['size']);
        })->orWhere(function ($query) use ($record) {
            // $record['source'] is guaranteed non-empty here (checked above).
            $query->where('source', $record['source']);
        })->first();

        if ($existing) {
            $result['duplicate'] = $record['name'] ?? 'Unknown';
            $result['skipped'] = 1;

            return $result;
        }

        // Create new media record
        $media = Media::create([
            'name' => $record['name'],
            'mime_type' => $record['mime_type'],
            'size' => $record['size'] ?? 0,
            'file_name' => $record['file_name'] ?? null,
            'path' => $record['path'] ?? null,
            'url' => $record['url'] ?? null,
            'source' => $record['source'],
            'thumbnail_path' => null,
            'album_id' => $albumId,
            'position' => $albumId !== null && isset($record['position']) ? (int) $record['position'] : null,
            'created_at' => $record['created_at'] ?? now(),
            'updated_at' => $record['updated_at'] ?? now(),
        ]);

        $result['imported'] = 1;

        // Check if file exists locally
        $fileExists = ! empty($record['path']) && Storage::disk('public')->exists($record['path']);

        if ($fileExists) {
            // Regenerate thumbnail if needed
            if ($media->needsThumbnail()) {
                $thumbnailPath = $this->thumbnailService->generateThumbnail($record['path'], $record['mime_type']);
                if ($thumbnailPath) {
                    $media->update(['thumbnail_path' => $thumbnailPath]);
                }
            }
        } else {
            // No local file, but $record['source'] is guaranteed (checked above):
            // queue it for re-download.
            ProcessRestoreDownloadJob::dispatch($media->id)->onQueue('imports');
            $result['queued'] = 1;
        }

        return $result;
    }

    /**
     * Restore from SQL dump (INSERT statements)
     */
    protected function restoreFromSqlDump(string $sqlContent): array
    {
        $imported = 0;
        $skipped = 0;
        $queued = 0;
        $noSourceRecords = [];
        $duplicateRecords = [];

        // Parse INSERT statements for the media table
        preg_match_all(
            '/INSERT\s+INTO\s+["\']?media["\']?\s*(?:\([^)]+\))?\s*VALUES\s*\(([^;]+)\);/i',
            $sqlContent,
            $matches
        );

        if (empty($matches[1])) {
            Log::warning('No media INSERT statements found in SQL dump');

            return ['imported' => 0, 'skipped' => 0, 'queued' => 0, 'no_source' => []];
        }

        foreach ($matches[1] as $valuesStr) {
            $values = str_getcsv($valuesStr, ',', "'");

            if (count($values) < 5) {
                continue;
            }

            $record = [
                'name' => trim($values[1] ?? '', "'\""),
                'mime_type' => trim($values[2] ?? '', "'\""),
                'size' => (int) ($values[3] ?? 0),
                'file_name' => trim($values[4] ?? '', "'\"") ?: null,
                'path' => trim($values[5] ?? '', "'\"") ?: null,
                'source' => trim($values[7] ?? '', "'\"") ?: null,
            ];

            $result = $this->processBackupRecordFromDump($record);
            $imported += $result['imported'];
            $skipped += $result['skipped'];
            $queued += $result['queued'];
            if ($result['no_source']) {
                $noSourceRecords[] = $result['no_source'];
            }
            if ($result['duplicate']) {
                $duplicateRecords[] = $result['duplicate'];
            }
        }

        Log::info('Restored from SQL dump', [
            'imported' => $imported,
            'skipped' => $skipped,
            'queued' => $queued,
            'no_source' => count($noSourceRecords),
            'duplicates' => count($duplicateRecords),
        ]);

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'queued' => $queued,
            'no_source' => $noSourceRecords,
            'duplicates' => $duplicateRecords,
        ];
    }

    /**
     * Process a single backup record from SQL dump
     */
    protected function processBackupRecordFromDump(array $record): array
    {
        $result = ['imported' => 0, 'skipped' => 0, 'queued' => 0, 'no_source' => null, 'duplicate' => null];

        // Skip records without source URL
        if (empty($record['source'])) {
            $result['no_source'] = $record['name'] ?: 'Unknown';

            return $result;
        }

        // Check for duplicates
        $existing = Media::where('name', $record['name'])
            ->where('size', $record['size'])
            ->first();

        if ($existing) {
            $result['duplicate'] = $record['name'] ?: 'Unknown';
            $result['skipped'] = 1;

            return $result;
        }

        $media = Media::create([
            'name' => $record['name'],
            'mime_type' => $record['mime_type'],
            'size' => $record['size'],
            'file_name' => $record['file_name'],
            'path' => $record['path'],
            'url' => $record['path'] ? Storage::url($record['path']) : null,
            'source' => $record['source'],
        ]);

        $result['imported'] = 1;

        // Check if file exists, queue download if not
        $fileExists = ! empty($record['path']) && Storage::disk('public')->exists($record['path']);

        if (! $fileExists) {
            // $record['source'] is guaranteed non-empty here (checked above).
            ProcessRestoreDownloadJob::dispatch($media->id)->onQueue('imports');
            $result['queued'] = 1;
        } elseif ($fileExists && $media->needsThumbnail()) {
            $thumbnailPath = $this->thumbnailService->generateThumbnail($record['path'], $record['mime_type']);
            if ($thumbnailPath) {
                $media->update(['thumbnail_path' => $thumbnailPath]);
            }
        }

        return $result;
    }
}
