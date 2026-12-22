<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A value that changes whenever a record is saved or removed, so a page left
 * open can tell it is out of date and refresh itself (HR, 2026-12-22). Every
 * page asks for it every 15 seconds (filament.live-refresh).
 */
final class DataVersion
{
    private const string KEY = 'data.version';

    public static function current(): string
    {
        return (string) Cache::get(self::KEY, '0');
    }

    /** After the commit, or a page refreshed in between would show the old records and never refresh again. */
    public static function bump(): void
    {
        DB::afterCommit(fn (): bool => Cache::forever(self::KEY, (string) Str::ulid()));
    }
}
