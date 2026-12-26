<?php

namespace App\Support\Directory;

use App\Support\Net;
use App\Support\Settings;

/** Réglages LDAP stockés dans `settings` (le mot de passe du compte de service est chiffré). Lecture seule de l'annuaire : aucune écriture n'existe dans ce code. */
final class LdapConfig
{
    public const DEFAULTS = [
        'enabled' => '0', 'host' => '', 'port' => '636', 'security' => 'ldaps', 'tls_verify' => '1',
        'base_dn' => '', 'bind_dn' => '', 'user_base' => '', 'user_filter' => '(&(objectClass=posixAccount)(uid={login}))', 'group_base' => '',
        'group_admin' => 'nvr_admins', 'group_user' => 'nvr_users', 'group_viewer' => 'nvr_viewers', 'attr_mail' => 'mail', 'attr_name' => 'cn',
    ];

    /** @param array<string,string> $v */
    private function __construct(private readonly array $v, public readonly string $bindPassword)
    {
    }

    public static function load(): self
    {
        $v = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v[$k] = Settings::get('ldap_'.$k, $d) ?? $d;
        }

        return new self($v, Settings::get('ldap_bind_password', '') ?? '');
    }

    /** Réglages saisis dans le formulaire (pas encore enregistrés), pour tester avant de sauvegarder. Mot de passe vide = celui déjà enregistré. */
    public static function fromInput(array $in): self
    {
        $v = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v[$k] = isset($in[$k]) ? trim((string) $in[$k]) : $d;
        }
        $pw = (string) ($in['bind_password'] ?? '');

        return new self($v, $pw !== '' ? $pw : (Settings::get('ldap_bind_password', '') ?? ''));
    }

    /** Valeurs pour l'écran d'administration : JAMAIS le mot de passe. */
    public static function forDisplay(): array
    {
        return self::load()->v + ['bind_password_set' => Settings::has('ldap_bind_password') ? '1' : '0'];
    }

    /** Configuration envoyée à nvr-core (socket Unix local) : contient le mot de passe du compte de service, jamais journalisée. */
    public function forCore(): array
    {
        return ['host' => $this->v['host'], 'port' => (int) $this->v['port'], 'security' => $this->v['security'], 'verify' => $this->verify(), 'base_dn' => $this->v['base_dn'],
            'bind_dn' => $this->v['bind_dn'], 'bind_password' => $this->bindPassword, 'user_base' => $this->userBase(), 'user_filter' => $this->v['user_filter'], 'group_base' => $this->groupBase(),
            'groups' => $this->groupNames(), 'attr_mail' => $this->v['attr_mail'], 'attr_name' => $this->v['attr_name']];
    }

    public function get(string $k): string
    {
        return $this->v[$k];
    }

    public function enabled(): bool
    {
        return $this->v['enabled'] === '1' && $this->v['host'] !== '' && $this->v['base_dn'] !== '';
    }

    public function verify(): bool
    {
        return $this->v['tls_verify'] !== '0';
    }

    public function userBase(): string
    {
        return $this->v['user_base'] !== '' ? $this->v['user_base'] : 'cn=users,'.$this->v['base_dn'];
    }

    public function groupBase(): string
    {
        return $this->v['group_base'] !== '' ? $this->v['group_base'] : 'cn=groups,'.$this->v['base_dn'];
    }

    /** @return array<string,string> rôle => nom de groupe */
    public function groupNames(): array
    {
        return ['admin' => $this->v['group_admin'], 'user' => $this->v['group_user'], 'viewer' => $this->v['group_viewer']];
    }

    /**
     * Valide un jeu de réglages venant du formulaire. @return list<string> erreurs lisibles (vide = valide).
     * @param array<string,mixed> $in
     */
    public static function validate(array $in): array
    {
        $e = [];
        $host = trim((string) ($in['host'] ?? ''));
        if ($host === '' || ! preg_match('/^[A-Za-z0-9.\-:\[\]]{1,253}$/', $host)) {
            $e[] = 'Adresse du serveur invalide (nom ou IP, sans « ldaps:// »).';
        }
        $port = (string) ($in['port'] ?? '');
        if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            $e[] = 'Port invalide.';
        }
        if (! in_array($in['security'] ?? '', ['ldaps', 'starttls'], true)) {
            $e[] = 'Sécurité : LDAPS ou StartTLS (le LDAP en clair est refusé).';
        }
        if (($in['tls_verify'] ?? '1') === '0' && ! Net::hostIsTrustedLink($host)) {
            $e[] = 'La vérification du certificat ne peut être désactivée que pour un serveur joint par une adresse privée ou Tailscale (10.x, 172.16-31.x, 192.168.x, 100.64-127.x). '
                .'Ici l\'adresse n\'en est pas une, ou le nom ne se résout pas ainsi.';
        }
        foreach (['base_dn' => 'DN de base', 'bind_dn' => 'DN du compte de service'] as $k => $label) {
            $v = (string) ($in[$k] ?? '');
            if ($v === '' || strlen($v) > 255 || preg_match('/[\x00-\x1f]/', $v) || ! str_contains($v, '=')) {
                $e[] = "$label invalide.";
            }
        }
        foreach (['user_base' => 'Base des utilisateurs', 'group_base' => 'Base des groupes'] as $k => $label) {
            $v = (string) ($in[$k] ?? '');
            if ($v !== '' && (strlen($v) > 255 || preg_match('/[\x00-\x1f]/', $v) || ! str_contains($v, '='))) {
                $e[] = "$label invalide.";
            }
        }
        $f = (string) ($in['user_filter'] ?? '');
        if (substr_count($f, '{login}') !== 1 || substr_count($f, '(') !== substr_count($f, ')') || $f[0] !== '(' || strlen($f) > 300 || preg_match('/[\x00-\x1f]/', $f)) {
            $e[] = 'Filtre utilisateur invalide : il doit être entre parenthèses et contenir {login} exactement une fois.';
        }
        $groups = [];
        foreach (['group_admin', 'group_user', 'group_viewer'] as $k) {
            $g = (string) ($in[$k] ?? '');
            if (! preg_match('/^[A-Za-z0-9._ -]{1,64}$/', $g)) {
                $e[] = 'Nom de groupe invalide (lettres, chiffres, . _ - et espace).';
            }
            $groups[] = mb_strtolower($g);
        }
        if (count(array_unique($groups)) !== 3) {
            $e[] = 'Les trois groupes doivent être différents.';
        }
        foreach (['attr_mail', 'attr_name'] as $k) {
            if (! preg_match('/^[A-Za-z][A-Za-z0-9-]{0,31}$/', (string) ($in[$k] ?? ''))) {
                $e[] = 'Nom d\'attribut LDAP invalide.';
            }
        }

        return array_values(array_unique($e));
    }
}
