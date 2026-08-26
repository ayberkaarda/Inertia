<?php

namespace App\Services\Vault;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The one place that knows WHERE vault files live.
 *
 * The disk name and the "dropbox/{sprintId}" layout were previously repeated
 * as string literals in DropboxController (upload, download, delete). The
 * orphan sweeper and the delete observers need exactly the same knowledge, and
 * a sweeper that disagrees with the writer about the layout would either miss
 * every orphan or, far worse, delete live files. Hence a single definition.
 */
class VaultStorage
{
    /**
     * Private disk (storage/app/private). Deliberately NOT configurable:
     * the C-1 fix depends on this never silently becoming the public disk.
     */
    public const DISK = 'local';

    /**
     * Root folder of every vault file, relative to the disk.
     */
    public const DIRECTORY = 'dropbox';

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Folder holding one sprint's files. The segment is the integer primary
     * key, so no user input ever reaches the path.
     */
    public static function sprintDirectory(int $sprintId): string
    {
        return self::DIRECTORY.'/'.$sprintId;
    }

    /**
     * Human readable byte count, used in quota error messages.
     */
    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) max($bytes, 0);
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return round($value, $value < 10 && $unit > 0 ? 1 : 0).' '.$units[$unit];
    }
}
