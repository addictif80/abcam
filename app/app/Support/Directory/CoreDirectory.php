<?php

namespace App\Support\Directory;

use App\Support\CoreClient;
use App\Support\CoreUnavailable;

/**
 * Annuaire LDAP (lecture seule) servi par nvr-core : chaque connexion LDAP y a son propre contexte TLS, ce qu'une extension PHP ne sait pas faire
 * (réglage TLS global au processus, figé après la première connexion). Le panel envoie la configuration et l'identifiant sur le socket Unix local.
 */
class CoreDirectory implements Directory
{
    public function __construct(private readonly CoreClient $core, private readonly ?LdapConfig $cfg = null)
    {
    }

    private function cfg(): LdapConfig
    {
        return $this->cfg ?? LdapConfig::load();
    }

    public function enabled(): bool
    {
        return $this->cfg()->enabled();
    }

    /** @return array{0:int,1:array} */
    private function call(string $path, array $extra, int $timeout = 20): array
    {
        try {
            return $this->core->post($path, ['config' => $this->cfg()->forCore()] + $extra, $timeout);
        } catch (CoreUnavailable) {
            throw new DirectoryUnavailable('Le service nvr-core est injoignable : l\'annuaire ne peut pas être interrogé.');
        }
    }

    private function identity(array $r): Identity
    {
        $i = $r['identity'];

        return new Identity((string) $i['login'], (string) $i['dn'], $i['email'] ?? null, (string) $i['name'], (string) $i['role'], array_values($i['groups'] ?? []));
    }

    public function authenticate(string $login, string $password): Identity
    {
        [$code, $r] = $this->call('/ldap/authenticate', ['login' => $login, 'password' => $password]);

        return match (true) {
            $code === 200 && isset($r['identity']) => $this->identity($r),
            $code === 401 => throw new DirectoryRefused('identifiants refusés'),
            default => throw new DirectoryUnavailable((string) ($r['error'] ?? 'Réponse inattendue du service.')),
        };
    }

    public function lookup(string $login): ?Identity
    {
        [$code, $r] = $this->call('/ldap/lookup', ['login' => $login]);

        return match (true) {
            $code === 200 && isset($r['identity']) => $this->identity($r),
            $code === 404 => null,
            default => throw new DirectoryUnavailable((string) ($r['error'] ?? 'Réponse inattendue du service.')),
        };
    }

    public function findByMail(string $mail): ?DirectoryMatch
    {
        [$code, $r] = $this->call('/ldap/find-by-mail', ['mail' => $mail]);
        if ($code === 404) {
            return null;
        }
        if ($code === 409) {
            throw new DirectoryAmbiguous('Plusieurs comptes de l\'annuaire ont cette adresse.');
        }
        if ($code !== 200 || ! isset($r['identity'])) {
            throw new DirectoryUnavailable((string) ($r['error'] ?? 'Réponse inattendue du service.'));
        }
        $i = $r['identity'];

        return new DirectoryMatch((string) $i['login'], (string) ($i['name'] ?? $i['login']), (string) ($i['email'] ?? $mail), ! empty($i['authorized']), $i['role'] ?? null);
    }

    /** @return list<string> @throws DirectoryUnavailable */
    public function selfTest(): array
    {
        [$code, $r] = $this->call('/ldap/test', [], 30);
        if ($code !== 200) {
            throw new DirectoryUnavailable((string) ($r['error'] ?? 'Réponse inattendue du service.'));
        }

        return array_values($r['steps'] ?? []);
    }
}
