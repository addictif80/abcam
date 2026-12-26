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
    private function block(User $u, Camera $cam, string $type, ?array $prefs = null): ?string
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
        if (! in_array($type, Prefs::typesFor($prefs, $cam->id), true)) {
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
        $sent = 0;
        foreach (DB::table('push_subscriptions')->distinct()->pluck('user_id') as $uid) {
            $u = User::find($uid);
            if (! $u) {
                continue;
            }
            $prefs = Prefs::for($u);
            if ($why = $this->block($u, $cam, $type, $prefs)) {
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
            if ($u && $cam && $ev && ! $this->block($u, $cam, $this->typeOf($ev)) && HouseMode::effective($cam)['notify']) {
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

    /** Traite les nouveaux événements (au plus 50 par passage). Un événement sans image récente attend quelques secondes si quelqu'un veut l'image. */
    public function pump(): int
    {
        $last = $this->lastId();
        $n = 0;
        $wantImage = DB::table('notification_prefs')->where('with_image', true)->exists();
        foreach (DB::table('events')->where('id', '>', $last)->orderBy('id')->limit(50)->get() as $e) {
            $age = $this->now()->diffInSeconds(CarbonImmutable::parse($e->started_at, 'UTC'), true);
            if ($wantImage && ! $e->image_path && $age < self::IMAGE_WAIT) {
                break;                                                    // l'image est capturée dans la seconde qui suit la détection
            }
            $n += $this->handle($e);
            \App\Support\Settings::set('notifier_last_event_id', (string) $e->id);
        }

        return $n;
    }
}
