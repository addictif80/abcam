<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** 10 codes de récupération (secours si l'e-mail est inaccessible) : 10 caractères aléatoires, empreinte HMAC, à usage unique. */
final class RecoveryCodes
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';        // sans 0 O 1 I L

    public static function hash(string $code): string
    {
        return hash_hmac('sha256', 'recovery|'.self::normalize($code), (string) config('app.key'));
    }

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public static function looksLikeOne(string $input): bool
    {
        return strlen(self::normalize($input)) === 10 && ! ctype_digit(self::normalize($input));
    }

    /** Remplace tous les codes existants. @return list<string> les nouveaux codes, au format XXXXX-XXXXX : visibles UNE seule fois. */
    public static function regenerate(User $u): array
    {
        $out = [];
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $raw = '';
            for ($k = 0; $k < 10; $k++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $out[] = substr($raw, 0, 5).'-'.substr($raw, 5);
            $rows[] = ['user_id' => $u->id, 'code_hash' => self::hash($raw), 'created_at' => now()];
        }
        DB::transaction(function () use ($u, $rows) {
            DB::table('recovery_codes')->where('user_id', $u->id)->delete();
            DB::table('recovery_codes')->insert($rows);
        });

        return $out;
    }

    public static function remaining(User $u): int
    {
        return DB::table('recovery_codes')->where('user_id', $u->id)->whereNull('used_at')->count();
    }

    /** La personne a-t-elle déjà reçu des codes (même tous utilisés) ? On ne les régénère jamais à son insu. */
    public static function ever(User $u): bool
    {
        return DB::table('recovery_codes')->where('user_id', $u->id)->exists();
    }

    /** Consomme le code s'il est valable (atomique). */
    public static function consume(User $u, string $input): bool
    {
        $h = self::hash($input);

        return DB::table('recovery_codes')->where('user_id', $u->id)->where('code_hash', $h)->whereNull('used_at')->update(['used_at' => now('UTC')->format('Y-m-d H:i:s')]) === 1;
    }
}
