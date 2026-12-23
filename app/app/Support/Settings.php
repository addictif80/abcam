<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Réglages clé/valeur ; les secrets sont chiffrés (AAD "settings.value.<clé>") et jamais renvoyés tels quels. */
final class Settings
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $row = DB::table('settings')->where('key', $key)->first();
        if (! $row || $row->value === null) {
            return $default;
        }
        if ($row->is_secret) {
            return Crypto::fromConfig()->decrypt($row->value, "settings.value.$key") ?? $default;
        }

        return $row->value;
    }

    public static function set(string $key, ?string $value, bool $secret = false): void
    {
        $stored = ($secret && $value !== null) ? Crypto::fromConfig()->encrypt($value, "settings.value.$key") : $value;
        DB::table('settings')->upsert(
            [['key' => $key, 'value' => $stored, 'is_secret' => $secret, 'created_at' => now(), 'updated_at' => now()]],
            ['key'],
            ['value', 'is_secret', 'updated_at']
        );
    }

    public static function has(string $key): bool
    {
        return DB::table('settings')->where('key', $key)->whereNotNull('value')->exists();
    }
}
