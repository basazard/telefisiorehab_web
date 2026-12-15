<?php

namespace App\Support;

/**
 * The commit the server runs (PRD 11 E6): scripts/deploy.sh writes its short hash to storage/app/revision.txt. Shown as
 * "v<hash>" in the staff footer, in error alerts and in /health. "dev" when the file is missing (local, tests).
 */
class Revision
{
    public static function path(): string
    {
        return storage_path('app/revision.txt');
    }

    public static function current(): string
    {
        $file = self::path();
        $revision = is_file($file) ? trim((string) @file_get_contents($file)) : '';

        return preg_match('/^[0-9a-f]{4,40}$/', $revision) === 1 ? $revision : 'dev';
    }
}
