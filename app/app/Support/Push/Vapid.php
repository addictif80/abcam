<?php

namespace App\Support\Push;

use App\Support\Settings;
use Minishlink\WebPush\VAPID as VapidLib;

/** Clés VAPID du serveur : créées au premier usage, la clé privée chiffrée (AES-256-GCM) ; seule la clé publique sort du serveur. */
final class Vapid
{
    public static function ensure(): void
    {
        if (Settings::has('push_vapid_public') && Settings::has('push_vapid_private')) {
            return;
        }
        $k = VapidLib::createVapidKeys();
        Settings::set('push_vapid_public', $k['publicKey']);
        Settings::set('push_vapid_private', $k['privateKey'], true);
    }

    public static function publicKey(): string
    {
        self::ensure();

        return (string) Settings::get('push_vapid_public');
    }

    /** @return array{subject:string,publicKey:string,privateKey:string} */
    public static function auth(): array
    {
        self::ensure();
        $domain = Settings::get('domain');

        return ['subject' => $domain ? 'https://'.$domain : 'mailto:admin@localhost.invalid', 'publicKey' => (string) Settings::get('push_vapid_public'), 'privateKey' => (string) Settings::get('push_vapid_private')];
    }
}
