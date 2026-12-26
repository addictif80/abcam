<?php

namespace App\Jobs;

use App\Support\Push\PushGateway;
use App\Support\Push\Subscriptions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Envoi d'UNE notification à UN appareil (file d'attente : un service lent ou en panne ne bloque ni la détection ni les autres appareils). */
class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [20, 120];
    }

    public function __construct(public int $subscriptionId, public array $payload, public int $ttl = 300)
    {
    }

    public function handle(PushGateway $gateway): void
    {
        $sub = Subscriptions::plain($this->subscriptionId);
        if (! $sub) {
            return;                                                          // supprimé entre-temps
        }
        $json = json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $topic = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($this->payload['tag'] ?? 'nvr')), 0, 32) ?: 'nvr';
        $r = $gateway->send($sub, $json, $this->ttl, $topic);
        if ($r->ok) {
            DB::table('push_subscriptions')->where('id', $this->subscriptionId)->update(['last_success_at' => now('UTC')->format('Y-m-d H:i:s'), 'failures' => 0]);

            return;
        }
        if ($r->gone || $r->status === 404 || $r->status === 410) {            // abonnement expiré ou révoqué : nettoyage immédiat
            DB::table('push_subscriptions')->where('id', $this->subscriptionId)->delete();

            return;
        }
        if (in_array($r->status, [400, 401, 403, 413], true)) {                // refus définitif (clé VAPID, requête) : inutile de réessayer
            DB::table('push_subscriptions')->where('id', $this->subscriptionId)->increment('failures');
            $this->fail(new \RuntimeException('refus du service de notification ('.$r->status.')'));

            return;
        }
        DB::table('push_subscriptions')->where('id', $this->subscriptionId)->increment('failures');
        throw new \RuntimeException('envoi impossible ('.$r->status.') '.$r->reason);   // réessayé (20 s, 120 s)
    }
}
