<?php

namespace App\Support;

use RuntimeException;

/**
 * Chiffrement des secrets au repos : AES-256-GCM, identifiant de clé (rotation) et AAD liée à
 * l'emplacement du secret (table.colonne.id) pour qu'un chiffré ne soit pas rejouable ailleurs.
 * Format : "v2:<kid>:<base64(iv|tag|ct)>". Une valeur sans ce préfixe est REFUSÉE (pas de repli en clair).
 * Les clés vivent hors base et hors dépôt (config nvr.key_dir), une par fichier "<kid>.key" (32 octets).
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly string $keyDir, private readonly string $activeKid)
    {
    }

    public static function fromConfig(): self
    {
        return new self((string) config('nvr.key_dir'), (string) config('nvr.active_kid'));
    }

    /** Crée la clé active si absente (installation) ; ne remplace jamais une clé existante. */
    public function ensureKey(): void
    {
        $path = $this->path($this->activeKid);
        if (is_file($path)) {
            return;
        }
        if (! is_dir($this->keyDir) && ! mkdir($this->keyDir, 0750, true) && ! is_dir($this->keyDir)) {
            throw new RuntimeException('Dossier de clés impossible à créer.');
        }
        file_put_contents($path, random_bytes(32), LOCK_EX);
        chmod($path, 0640);
    }

    public function encrypt(string $plain, string $aad): string
    {
        $key = $this->key($this->activeKid);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $this->aad($this->activeKid, $aad), 16);
        if ($ct === false) {
            throw new RuntimeException('Chiffrement impossible.');
        }

        return 'v2:'.$this->activeKid.':'.base64_encode($iv.$tag.$ct);
    }

    /** @return string|null null si la valeur est invalide, corrompue, mal liée (AAD) ou si la clé manque. */
    public function decrypt(string $value, string $aad): ?string
    {
        if (! preg_match('/^v2:([A-Za-z0-9_-]{1,32}):([A-Za-z0-9+\/=]+)$/', $value, $m)) {
            return null;
        }
        $raw = base64_decode($m[2], true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        try {
            $key = $this->key($m[1]);
        } catch (RuntimeException) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $this->aad($m[1], $aad));

        return $plain === false ? null : $plain;
    }

    /** Vrai si la valeur n'est pas chiffrée avec la clé active (à ré-écrire après rotation). */
    public function needsRotation(string $value): bool
    {
        return ! str_starts_with($value, 'v2:'.$this->activeKid.':');
    }

    private function aad(string $kid, string $aad): string
    {
        return $kid.'|'.$aad;
    }

    private function path(string $kid): string
    {
        return rtrim($this->keyDir, '/').'/'.$kid.'.key';
    }

    private function key(string $kid): string
    {
        $key = @file_get_contents($this->path($kid));
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException("Clé de chiffrement « $kid » absente ou invalide.");
        }

        return $key;
    }
}
