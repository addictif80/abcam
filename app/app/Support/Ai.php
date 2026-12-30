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
        'model' => 'Modèle local absent, altéré ou illisible : relancez l\'installation (./install.sh) pour le télécharger et le vérifier.',
    ];

    /** Fournisseurs : « 1min » = service tiers (des images quittent la maison) ; « local » = modèle sur cette machine (rien ne sort). */
    public const PROVIDERS = ['1min', 'local'];

    /** Modèles locaux : nom => libellé. Les fichiers et leurs sommes de contrôle sont ceux de core/nvr_core/localai.py. */
    public const LOCAL_MODELS = [
        'yolox_s' => 'YOLOX-s : précis (≈ 140 ms par image sur 4 cœurs)',
        'yolox_tiny' => 'YOLOX-tiny : léger (≈ 40 ms par image)',
    ];

    public static function provider(): string
    {
        $p = Settings::get('ai_provider', '1min');

        return in_array($p, self::PROVIDERS, true) ? $p : '1min';
    }

    public static function localModel(): string
    {
        $m = Settings::get('ai_local_model', 'yolox_s');

        return array_key_exists($m, self::LOCAL_MODELS) ? $m : 'yolox_s';
    }

    public static function localConf(): int
    {
        return max(20, min(90, (int) Settings::get('ai_local_conf', '45')));
    }

    public static function enabled(): bool
    {
        return Settings::get('ai_enabled', '0') === '1' && (self::provider() === 'local' || Settings::has('ai_api_key'));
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

        $local = self::provider() === 'local';

        return ['enabled' => true, 'provider' => self::provider(), 'api_key' => $local ? '' : (string) Settings::get('ai_api_key'), 'model' => self::model(), 'daily_quota' => self::quota(), 'tz' => (string) config('nvr.timezone'),
            'local_model' => self::localModel(), 'local_conf' => self::localConf()];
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

    /**
     * La caméra est-elle RÉELLEMENT analysée ? Avec le fournisseur tiers, il faut en plus que l'envoi d'images ait été reconnu (date et auteur) pour CETTE caméra : si l'on bascule du
     * modèle local vers 1min.ai, une caméra activée « en local » n'envoie donc rien tant que l'administrateur n'a pas coché la reconnaissance.
     */
    public static function effective(array $cfg): bool
    {
        return $cfg['enabled'] && (self::provider() === 'local' || ! empty($cfg['ack_at']));
    }

    /** Réglages d'une caméra tels qu'envoyés à nvr-core : « activée » seulement si elle l'est réellement. */
    public static function cameraForCore(?array $raw): array
    {
        $c = self::camera($raw);
        $c['enabled'] = self::effective($c);

        return $c;
    }

    public static function cameraActive(object $camera): bool
    {
        return self::enabled() && self::effective(self::camera(is_string($camera->ai ?? null) ? json_decode($camera->ai, true) : ($camera->ai ?? null)));
    }

    /** @return array<string,string> */
    public static function state(): array
    {
        return DB::table('ai_state')->pluck('v', 'k')->all();
    }
}
