<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Journal d'audit. `detail` ne reçoit jamais de mot de passe, de code ni de secret. */
final class Audit
{
    public static function record(string $action, ?int $userId = null, ?string $login = null, ?string $detail = null): void
    {
        Security::failure($action, $login);                      // échec d'authentification : signalé aussi au journal système pour fail2ban
        DB::table('audit_log')->insert([
            'created_at' => now(),
            'user_id' => $userId,
            'login' => $login !== null ? mb_substr($login, 0, 64) : null,
            'ip' => request()?->ip(),
            'action' => $action,
            'detail' => $detail !== null ? mb_substr($detail, 0, 255) : null,
        ]);
    }
}
