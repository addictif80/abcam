<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Réglages de l'analyse par IA (1min.ai). La clé est chiffrée, n'est jamais renvoyée à l'écran et ne va qu'à nvr-core (socket Unix local, en mémoire). */
final class Ai
{
    public const DEFAULT_MODEL = 'gpt-4o-mini';

    public const CODES = [
        'auth' => 'Clé API refusée : vérifiez-la dans votre compte 1min.ai.',
        'credits' => 'Crédits 1min.ai épuisés : les analyses reprendront après recharge.',
        'rate' => 'Trop de requêtes : 1min.ai limite le débit.',
        'request' => 'Requête refusée par 1min.ai : modèle inconnu, ou non compatible avec les images ?',
        'timeout' => 'Délai dépassé : 1min.ai n\'a pas répondu à temps.',
        'server' => 'Erreur côté 1min.ai.',
        'network' => '1min.ai est injoignable depuis le serveur (réseau, pare-feu).',
        'bad_response' => 'Réponse de 1min.ai inattendue.',
        'config' => 'Configuration incomplète (clé absente ou image inutilisable).',
    ];

    public static function enabled(): bool
    {
        return Settings::get('ai_enabled', '0') === '1' && Settings::has('ai_api_key');
    }

    public static function model(): string
    {
        return Settings::get('ai_model', self::DEFAULT_MODEL) ?: self::DEFAULT_MODEL;
    }

    public static function quota(): int
    {
        return max(0, (int) Settings::get('ai_daily_quota', '200'));
    }

    /** Envoyé à nvr-core à chaque synchronisation (la clé n'y reste qu'en mémoire). null = IA coupée. */
    public static function forCore(): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return ['enabled' => true, 'api_key' => (string) Settings::get('ai_api_key'), 'model' => self::model(), 'daily_quota' => self::quota(), 'tz' => (string) config('nvr.timezone')];
    }

    /** @return array{enabled:bool,images:int,min_interval_s:int,suppress_none:bool,ack_at:?string,ack_by:?string,gate:bool,gate_wait_s:int,tune:string,tune_baseline:?int,tune_last_at:?string,tune_lock_until:?string} */
    public static function camera(?array $raw): array
    {
        $r = is_array($raw) ? $raw : [];

        return ['enabled' => (bool) ($r['enabled'] ?? false), 'images' => max(1, min(3, (int) ($r['images'] ?? 2))), 'min_interval_s' => max(5, min(3600, (int) ($r['min_interval_s'] ?? 30))),
            'suppress_none' => (bool) ($r['suppress_none'] ?? false), 'ack_at' => $r['ack_at'] ?? null, 'ack_by' => $r['ack_by'] ?? null,
            // Alerte « après analyse » : la notification attend le verdict de l'IA (au plus gate_wait_s) et n'est PAS envoyée si l'IA ne reconnaît rien. En cas de doute (panne, délai, quota) l'alerte part quand même.
            'gate' => (bool) ($r['gate'] ?? false), 'gate_wait_s' => max(5, min(60, (int) ($r['gate_wait_s'] ?? 20))),
            // Réglage automatique de la sensibilité d'après les verdicts : off | suggest | auto (voir AiTuner).
            'tune' => in_array($t = $r['tune'] ?? 'off', ['off', 'suggest', 'auto'], true) ? $t : 'off', 'tune_baseline' => isset($r['tune_baseline']) ? (int) $r['tune_baseline'] : null,
            'tune_last_at' => $r['tune_last_at'] ?? null, 'tune_lock_until' => $r['tune_lock_until'] ?? null];
    }

    public static function cameraActive(object $camera): bool
    {
        return self::enabled() && self::camera(is_string($camera->ai ?? null) ? json_decode($camera->ai, true) : ($camera->ai ?? null))['enabled'];
    }

    /** @return array<string,string> */
    public static function state(): array
    {
        return DB::table('ai_state')->pluck('v', 'k')->all();
    }
}
