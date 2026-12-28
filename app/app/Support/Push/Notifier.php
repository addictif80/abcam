<?php

namespace App\Support\Push;

use App\Jobs\SendPush;
use App\Models\Camera;
use App\Models\User;
use App\Support\Auth\UserGuard;
use App\Support\CameraAccess;
use App\Support\HouseMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Transforme les événements détectés en notifications.
 * Pour chaque personne abonnée : compte actif et toujours autorisé (annuaire relu), droit « voir » sur la caméra, notifications actives, pas de pause,
 * hors heures calmes, type d'événement choisi pour cette caméra, mode Maison / Absent qui laisse passer les notifications de cette caméra.
 * Anti-rafale : la première détection part tout de suite et ouvre une fenêtre d'une minute par (personne, caméra) ; les suivantes y sont comptées
 * et résumées en UNE notification à la fin de la fenêtre. L'envoi lui-même passe par la file d'attente.
 */
final class Notifier
{
    /** Durée de la fenêtre anti-rafale (secondes) : réglable par NVR_NOTIFY_WINDOW (10 à 600), 60 par défaut. */
    public static function window(): int
    {
        return max(10, min(600, (int) config('nvr.notify_window', 60)));
    }

    public const STALE = 300;

    public const IMAGE_WAIT = 6;

    /** Attente maximale de l'analyse par IA (secondes) : au-delà, l'événement est notifié tel quel (« mouvement »). L'IA ne retarde jamais une alerte de plus que cela. */
    public const AI_WAIT = 12;

    /** Durée maximale pendant laquelle l'alerte attend la reconnaissance de visages (nom de la personne) : jamais plus, une panne ne retarde pas l'alerte. */
    public const FACES_WAIT = 9;

    private const LABELS = ['motion' => 'Mouvement détecté', 'person' => 'Personne détectée', 'vehicle' => 'Véhicule détecté', 'animal' => 'Animal détecté', 'package' => 'Colis détecté'];

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    private function log(int $user, ?int $event, ?int $camera, string $kind, string $outcome): void
    {
        DB::table('notification_log')->insert(['user_id' => $user, 'event_id' => $event, 'camera_id' => $camera, 'kind' => $kind, 'outcome' => $outcome]);
    }

    private function typeOf(object $event): string
    {
        return array_key_exists((string) $event->type, Prefs::TYPES) ? (string) $event->type : 'motion';
    }

    /** Types de l'événement : tout ce que l'IA a reconnu (une personne ET un véhicule), sinon son type. @return list<string> */
    private function typesOf(object $event): array
    {
        $labels = ! empty($event->labels) ? (json_decode((string) $event->labels, true) ?: []) : [];
        $t = array_values(array_filter(array_keys(Prefs::TYPES), fn ($k) => ($labels[$k] ?? false) === true));

        return $t !== [] ? $t : [$this->typeOf($event)];
    }

    /**
     * Verdict de l'IA applicable à cet événement : 'done' | 'none' | null (pas de verdict). Un événement que l'IA n'a pas analysé parce qu'une analyse
     * venait d'avoir lieu sur la même caméra (délai minimal) hérite du verdict de celle-ci : une rafale de feuilles agitées ne réveille donc personne.
     */
    private function verdict(object $event, Camera $cam, array $cfg): ?string
    {
        $s = $event->ai_status ?? null;
        if ($s === 'done' || $s === 'none') {
            return $s;
        }
        if ($s === 'skipped:interval' && $cfg['gate'] && \App\Support\Ai::cameraActive($cam)) {
            $since = CarbonImmutable::parse($event->started_at, 'UTC')->subSeconds(max(60, $cfg['min_interval_s'] * 2))->format('Y-m-d H:i:s');
            $prev = DB::table('events')->where('camera_id', $cam->id)->where('id', '<', $event->id)->where('started_at', '>=', $since)->whereIn('ai_status', ['done', 'none'])->orderByDesc('id')->value('ai_status');

            return $prev ?: null;
        }

        return null;
    }

    /** Durée pendant laquelle on attend le verdict de l'IA avant d'alerter : longue si l'alerte est conditionnée à l'IA, courte sinon. */
    private function aiWait(Camera $cam): int
    {
        $cfg = \App\Support\Ai::camera(is_array($cam->ai) ? $cam->ai : null);

        return $cfg['gate'] && \App\Support\Ai::cameraActive($cam) ? $cfg['gate_wait_s'] : self::AI_WAIT;
    }

    /** L'analyse par IA de cette caméra est-elle active (global + caméra) ? */
    private function aiActive(Camera $cam): bool
    {
        return \App\Support\Ai::cameraActive($cam);
    }

    /** Dernier événement déjà traité. Au premier démarrage on ne notifie pas l'historique. */
    private function lastId(): int
    {
        $v = \App\Support\Settings::get('notifier_last_event_id');
        if ($v === null) {
            $v = (string) (DB::table('events')->max('id') ?? 0);
            \App\Support\Settings::set('notifier_last_event_id', $v);
        }

        return (int) $v;
    }

    /** Raison pour laquelle cette personne ne doit pas être notifiée, ou null. */
    private function block(User $u, Camera $cam, array|string $types, ?array $prefs = null): ?string
    {
        $prefs ??= Prefs::for($u);
        if ($u->isDisabled() || ! UserGuard::valid($u) || ! CameraAccess::can($u, $cam->id, 'view')) {
            return 'access';
        }
        if (! $prefs['enabled']) {
            return 'prefs';
        }
        if ($prefs['paused_until'] && $prefs['paused_until'] > $this->now()->format('Y-m-d H:i:s')) {
            return 'paused';
        }
        if (Prefs::inQuiet($prefs['quiet_start'], $prefs['quiet_end'], $this->now()->setTimezone((string) config('nvr.timezone')))) {
            return 'quiet';
        }
        if (array_intersect((array) $types, Prefs::typesFor($prefs, $cam->id)) === []) {
            return 'type';
        }

        return null;
    }

    private function payload(Camera $cam, string $title, string $body, object $event, array $prefs, int $userId, ?CarbonImmutable $at = null): array
    {
        $start = CarbonImmutable::parse($event->started_at, 'UTC');
        $p = ['title' => $cam->name, 'body' => $body, 'tag' => 'cam-'.$cam->id, 'renotify' => true, 'ts' => $start->getTimestamp(), 'event' => $event->id,
            'url' => '/lecture?camera='.$cam->id.'&t='.rawurlencode($start->subSeconds(5)->format('Y-m-d\TH:i:s\Z'))];
        if ($prefs['with_image'] && $event->image_path) {
            // Image : URL signée relative, valable 5 minutes, liée à la personne (le navigateur la charge sans session). Jamais d'image par défaut.
            $p['image'] = URL::temporarySignedRoute('notif.image', $this->now()->addMinutes(5), ['event' => $event->id, 'u' => $userId], absolute: false);
        }

        return $p;
    }

    private function queue(int $userId, array $payload, int $ttl = 300): int
    {
        $n = 0;
        foreach (DB::table('push_subscriptions')->where('user_id', $userId)->pluck('id') as $id) {
            SendPush::dispatch($id, $payload, $ttl);
            $n++;
        }

        return $n;
    }

    /**
     * Alerte système (sauvegarde, intégrité) à TOUS les administrateurs, quelles que soient leurs préférences de caméra et heures calmes : c'est de la sécurité.
     * Dédoublonnée par `$key` pendant `$hours` heures pour ne pas harceler. @return int notifications mises en file
     */
    public function alertAdmins(string $title, string $body, string $url, string $key, int $hours = 12): int
    {
        if (! \Illuminate\Support\Facades\Cache::add('alert:'.sha1($key), 1, $hours * 3600)) {
            return 0;
        }
        $n = 0;
        foreach (User::whereIn('role', ['admin'])->get() as $u) {
            if (! $u->isDisabled()) {
                $n += $this->queue($u->id, ['title' => $title, 'body' => $body, 'tag' => 'sys-'.substr(sha1($key), 0, 8), 'renotify' => true, 'ts' => $this->now()->getTimestamp(), 'url' => $url], 3600);
            }
        }

        return $n;
    }

    /** @return int nombre de notifications mises en file */
    public function handle(object $event): int
    {
        $cam = Camera::find($event->camera_id);
        $started = CarbonImmutable::parse($event->started_at, 'UTC');
        if (! $cam || ! $cam->enabled || $this->now()->diffInSeconds($started, true) > self::STALE) {
            return 0;
        }
        if (! HouseMode::effective($cam)['notify']) {
            return 0;                                                       // le mode Maison / Absent coupe les notifications de cette caméra
        }
        $type = $this->typeOf($event);
        $types = $this->typesOf($event);
        $sent = 0;
        $aiCfg = \App\Support\Ai::camera(is_array($cam->ai) ? $cam->ai : null);
        $verdict = $this->verdict($event, $cam, $aiCfg);
        // « Après analyse » (gate) ou « ne pas notifier quand rien n'est reconnu » : l'IA a vu le mouvement et n'y a rien trouvé → pas d'alerte.
        // Toute autre issue (panne, délai, quota, coupure, pas d'IA) laisse partir l'alerte : une défaillance de l'IA ne fait JAMAIS perdre une alerte.
        if ($verdict === 'none' && \App\Support\Ai::cameraActive($cam) && ($aiCfg['gate'] || $aiCfg['suppress_none'])) {
            $this->log(0, $event->id, $cam->id, 'alert', 'skipped:ai-none');                      // trace (personne 0 = toutes) : « alerte retenue par l'IA »

            return 0;
        }
        foreach (DB::table('push_subscriptions')->distinct()->pluck('user_id') as $uid) {
            $u = User::find($uid);
            if (! $u) {
                continue;
            }
            $prefs = Prefs::for($u);
            if ($why = $this->block($u, $cam, $types, $prefs)) {
                if (in_array($why, ['paused', 'quiet'], true)) {
                    $this->log($u->id, $event->id, $cam->id, 'alert', 'skipped:'.$why);
                }

                continue;
            }
            $st = DB::table('notification_state')->where('user_id', $u->id)->where('camera_id', $cam->id)->first();
            if ($st && $st->window_until > $this->now()->format('Y-m-d H:i:s')) {                  // dans la fenêtre : on compte, on résume plus tard
                DB::table('notification_state')->where('user_id', $u->id)->where('camera_id', $cam->id)->update(['suppressed' => $st->suppressed + 1, 'last_event_id' => $event->id]);
                $this->log($u->id, $event->id, $cam->id, 'alert', 'skipped:grouped');

                continue;
            }
            $pending = $st ? (int) $st->suppressed : 0;                      // détections comptées dans la fenêtre précédente, pas encore résumées : on ne les perd jamais
            DB::table('notification_state')->updateOrInsert(['user_id' => $u->id, 'camera_id' => $cam->id], ['window_until' => $this->now()->addSeconds(self::window())->format('Y-m-d H:i:s'), 'suppressed' => 0, 'last_event_id' => $event->id]);
            $body = self::LABELS[$type].' · '.$started->setTimezone((string) config('nvr.timezone'))->format('H:i').($pending > 0 ? ' (+'.$pending.' avant)' : '');
            if (in_array($event->faces_status ?? null, ['done'], true)) {
                $line = \App\Support\Faces::line(\App\Support\Faces::forEvent($event), (bool) ($prefs['hide_names'] ?? false));
                if ($line !== null) {
                    $body .= "\n".$line;                                                      // noms des personnes que VOUS avez nommées + numéro de passage du jour
                }
            }
            if (! empty($event->description) && ($event->ai_status ?? null) === 'done') {
                $body .= "\n".$event->description;                                          // description de l'IA : texte brut, jamais interprété
            }
            $n = $this->queue($u->id, $this->payload($cam, $cam->name, $body, $event, $prefs, $u->id));
            $this->log($u->id, $event->id, $cam->id, 'alert', $n ? 'queued' : 'skipped:no-device');
            $sent += $n;
        }

        return $sent;
    }

    /** Fin de fenêtre : une notification résume les détections supprimées pendant la minute écoulée. */
    public function flushSummaries(): int
    {
        $sent = 0;
        $now = $this->now()->format('Y-m-d H:i:s');
        foreach (DB::table('notification_state')->where('window_until', '<=', $now)->where('suppressed', '>', 0)->get() as $st) {
            $u = User::find($st->user_id);
            $cam = Camera::find($st->camera_id);
            $ev = $st->last_event_id ? DB::table('events')->where('id', $st->last_event_id)->first() : null;
            if ($u && $cam && $ev && ! $this->block($u, $cam, $this->typesOf($ev)) && HouseMode::effective($cam)['notify']) {
                $n = $st->suppressed;
                $sent += $this->queue($u->id, $this->payload($cam, $cam->name, $n.' autre'.($n > 1 ? 's' : '').' détection'.($n > 1 ? 's' : '').' sur cette caméra', $ev, Prefs::for($u), $u->id));
                $this->log($u->id, $ev->id, $cam->id, 'summary', 'queued');
            }
            DB::table('notification_state')->where('user_id', $st->user_id)->where('camera_id', $st->camera_id)
                ->update(['suppressed' => 0, 'window_until' => $this->now()->addSeconds(self::window())->format('Y-m-d H:i:s')]);   // la fenêtre se prolonge tant que ça continue
        }
        DB::table('notification_state')->where('suppressed', 0)->where('window_until', '<', $this->now()->subDay()->format('Y-m-d H:i:s'))->delete();

        return $sent;
    }

    /**
     * Traite les nouveaux événements (au plus 50 par passage). Un événement dont l'image ou le verdict de l'IA est attendu est REPORTÉ sans bloquer les
     * suivants (d'autres caméras ne doivent pas attendre l'IA d'une caméra lente) : le curseur n'avance que sur la suite continue des événements traités.
     */
    public function pump(): int
    {
        $last = $this->lastId();
        $n = 0;
        $blocked = false;
        $cams = [];
        $wantImage = DB::table('notification_prefs')->where('with_image', true)->exists();
        foreach (DB::table('events')->where('id', '>', $last)->orderBy('id')->limit(50)->get() as $e) {
            if (\Illuminate\Support\Facades\Cache::has('notifier:done:'.$e->id)) {
                if (! $blocked) {
                    \App\Support\Settings::set('notifier_last_event_id', (string) $e->id);
                }

                continue;
            }
            $age = $this->now()->diffInSeconds(CarbonImmutable::parse($e->started_at, 'UTC'), true);
            $cam = $cams[$e->camera_id] ??= Camera::find($e->camera_id);
            $wait = (($e->faces_status ?? null) === 'pending' && $age < self::FACES_WAIT)                          // reconnaissance de visages en cours : le nom accompagne l'alerte
                || ($wantImage && ! $e->image_path && $age < self::IMAGE_WAIT)                                   // l'image est capturée dans la seconde qui suit la détection
                || (($e->ai_status ?? null) === 'pending' && $cam && $age < $this->aiWait($cam));                // l'IA analyse : on lui laisse le temps prévu pour cette caméra, jamais plus
            if ($wait) {
                $blocked = true;

                continue;
            }
            $n += $this->handle($e);
            if ($blocked) {
                \Illuminate\Support\Facades\Cache::put('notifier:done:'.$e->id, 1, 3600);
            } else {
                \App\Support\Settings::set('notifier_last_event_id', (string) $e->id);
            }
        }

        return $n;
    }
}
