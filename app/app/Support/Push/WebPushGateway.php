<?php

namespace App\Support\Push;

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/** Envoi Web Push réel (VAPID, contenu chiffré aes128gcm) par minishlink/web-push. */
final class WebPushGateway implements PushGateway
{
    public function send(array $sub, string $payload, int $ttl, string $topic): PushResult
    {
        if (! extension_loaded('gmp') && ! extension_loaded('bcmath')) {
            return new PushResult(false, 0, false, 'extension PHP bcmath ou gmp manquante (relancez install.sh)');
        }
        try {
            // Client HTTP : certificat du service vérifié, délais courts, JAMAIS de redirection (un service de notification n'en renvoie pas ; cela évite d'être mené ailleurs).
            $http = new \GuzzleHttp\Client(['verify' => (bool) config('nvr.push_verify_tls', true), 'timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false,
                'proxy' => ['https' => getenv('https_proxy') ?: getenv('HTTPS_PROXY') ?: null, 'no' => array_filter(array_map('trim', explode(',', (string) config('nvr.push_extra_hosts', ''))))]]);     // (hôtes d'essai : jamais via le proxy)
            $wp = new WebPush(['VAPID' => Vapid::auth()], ['TTL' => $ttl, 'urgency' => 'high', 'topic' => $topic], $http);
            $r = $wp->sendOneNotification(Subscription::create(['endpoint' => $sub['endpoint'], 'publicKey' => $sub['p256dh'], 'authToken' => $sub['auth'], 'contentEncoding' => 'aes128gcm']), $payload);
            $code = $r->getResponse()?->getStatusCode() ?? 0;

            return new PushResult($r->isSuccess(), $code, $r->isSubscriptionExpired(), $r->isSuccess() ? '' : mb_substr((string) $r->getReason(), 0, 160));
        } catch (Throwable $e) {
            return new PushResult(false, 0, false, mb_substr($e->getMessage(), 0, 160));
        }
    }
}
