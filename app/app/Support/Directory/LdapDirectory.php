<?php

namespace App\Support\Directory;

/**
 * Authentification par BIND sur un annuaire LDAP (Synology « Serveur LDAP » ou tout OpenLDAP), en LECTURE SEULE.
 * - LDAPS ou StartTLS obligatoire (jamais de mot de passe en clair) ; certificat vérifié, sauf réglage explicite (serveur sur réseau privé / Tailscale).
 * - Compte de service : sert uniquement à chercher l'utilisateur et ses groupes ; le mot de passe de la personne est vérifié par un bind à son nom.
 * - Un mot de passe vide est refusé AVANT tout appel réseau : un bind LDAP avec mot de passe vide réussit comme bind « anonyme ».
 * - Tout ce qui entre dans un filtre passe par ldap_escape ; l'identifiant est en plus limité à un jeu de caractères sûr.
 */
class LdapDirectory implements Directory
{
    private const LOGIN_RE = '/^[A-Za-z0-9._@-]{1,64}$/D';

    public function __construct(private readonly ?LdapConfig $cfg = null)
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

    public function authenticate(string $login, string $password): Identity
    {
        $cfg = $this->cfg();
        $login = mb_strtolower($login);
        if ($password === '' || str_contains($password, "\0") || strlen($password) > 1000 || preg_match(self::LOGIN_RE, $login) !== 1) {
            throw new DirectoryRefused('identifiants refusés');
        }
        $svc = $this->serviceConnection($cfg);
        [$dn, $entry] = $this->findUser($svc, $cfg, $login);
        // Bind au nom de la personne, sur une connexion à part.
        $conn = $this->connect($cfg);
        $ok = @ldap_bind($conn, $dn, $password);
        @ldap_unbind($conn);
        if (! $ok) {
            throw new DirectoryRefused('identifiants refusés');
        }

        return $this->identity($svc, $cfg, $login, $dn, $entry) ?? throw new DirectoryRefused('aucun groupe autorisé');
    }

    public function lookup(string $login): ?Identity
    {
        $cfg = $this->cfg();
        $login = mb_strtolower($login);
        if (preg_match(self::LOGIN_RE, $login) !== 1) {
            return null;
        }
        $svc = $this->serviceConnection($cfg);
        try {
            [$dn, $entry] = $this->findUser($svc, $cfg, $login);
        } catch (DirectoryRefused) {
            return null;
        }

        return $this->identity($svc, $cfg, $login, $dn, $entry);
    }

    /**
     * Test d'administration : connexion TLS + bind du compte de service + recherche. Renvoie les étapes réussies ou lève DirectoryUnavailable avec la cause.
     * @return list<string>
     */
    public function selfTest(): array
    {
        $cfg = $this->cfg();
        $steps = [];
        $c = $this->connect($cfg);
        $this->bindService($c, $cfg);
        $steps[] = ($cfg->get('security') === 'starttls' ? 'StartTLS' : 'LDAPS').' établi'.($cfg->verify() ? ' (certificat vérifié)' : ' (certificat NON vérifié, par choix)');
        $steps[] = 'compte de service accepté';
        $r = @ldap_search($c, $cfg->userBase(), '(objectClass=*)', ['dn'], 0, 1, 5);
        if ($r === false) {
            throw new DirectoryUnavailable('Base des utilisateurs illisible : '.$this->err($c));
        }
        $steps[] = 'base des utilisateurs lisible';
        $found = [];
        foreach ($cfg->groupNames() as $role => $name) {
            $g = @ldap_search($c, $cfg->groupBase(), '(cn='.ldap_escape($name, '', LDAP_ESCAPE_FILTER).')', ['cn'], 0, 1, 5);
            $found[$role] = $g !== false && ldap_count_entries($c, $g) > 0;
        }
        foreach ($found as $role => $ok) {
            $steps[] = 'groupe « '.$cfg->groupNames()[$role].' » '.($ok ? 'trouvé' : 'INTROUVABLE');
        }
        @ldap_unbind($c);

        return $steps;
    }

    // ---------------------------------------------------------------------------------------------------------------------------------

    /** @return \LDAP\Connection */
    private function connect(LdapConfig $cfg)
    {
        if (! extension_loaded('ldap')) {
            throw new DirectoryUnavailable('L\'extension PHP « ldap » n\'est pas installée (paquet php-ldap).');
        }
        $host = $cfg->get('host');
        $uri = ($cfg->get('security') === 'ldaps' ? 'ldaps' : 'ldap').'://'.(str_contains($host, ':') && ! str_starts_with($host, '[') ? "[$host]" : $host).':'.(int) $cfg->get('port');
        // Option PROCESS-WIDE, à poser AVANT la création de la connexion (PHP-FPM : chaque requête la repose).
        @ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $cfg->verify() ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER);
        $c = @ldap_connect($uri);
        if ($c === false) {
            throw new DirectoryUnavailable('Adresse LDAP invalide.');
        }
        ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($c, LDAP_OPT_NETWORK_TIMEOUT, 5);
        ldap_set_option($c, LDAP_OPT_TIMELIMIT, 8);
        if ($cfg->get('security') === 'starttls' && ! @ldap_start_tls($c)) {
            throw new DirectoryUnavailable('StartTLS impossible : '.$this->tlsHint($c, $cfg));
        }
        return $c;
    }

    private function tlsHint($c, LdapConfig $cfg): string
    {
        $m = $this->err($c);

        return $m.($cfg->verify() ? ' — si le serveur utilise un certificat auto-signé (cas du Serveur LDAP Synology par défaut), décochez « Vérifier le certificat » (réseau privé / Tailscale uniquement).' : '');
    }

    private function err($c): string
    {
        return ldap_error($c) ?: 'erreur inconnue';
    }

    /** Bind du compte de service ; distingue « serveur / TLS injoignable » (erreur -1) de « compte refusé ». */
    private function bindService($c, LdapConfig $cfg): void
    {
        if ($cfg->bindPassword === '') {
            throw new DirectoryUnavailable('Aucun mot de passe n\'est enregistré pour le compte de service.');
        }
        if (! @ldap_bind($c, $cfg->get('bind_dn'), $cfg->bindPassword)) {
            if (ldap_errno($c) === -1) {
                throw new DirectoryUnavailable('Connexion '.($cfg->get('security') === 'starttls' ? 'StartTLS' : 'LDAPS').' impossible : '.$this->tlsHint($c, $cfg));
            }
            throw new DirectoryUnavailable('Le compte de service est refusé : '.$this->err($c));
        }
    }

    private function serviceConnection(LdapConfig $cfg)
    {
        $c = $this->connect($cfg);
        $this->bindService($c, $cfg);

        return $c;
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function findUser($svc, LdapConfig $cfg, string $login): array
    {
        $filter = str_replace('{login}', ldap_escape($login, '', LDAP_ESCAPE_FILTER), $cfg->get('user_filter'));
        $r = @ldap_search($svc, $cfg->userBase(), $filter, ['dn', 'uid', $cfg->get('attr_mail'), $cfg->get('attr_name')], 0, 2, 8);
        if ($r === false) {
            throw new DirectoryUnavailable('Recherche d\'utilisateur impossible : '.$this->err($svc));
        }
        $entries = ldap_get_entries($svc, $r);
        if (($entries['count'] ?? 0) !== 1) {                // aucun, ou plusieurs : jamais d'ambiguïté sur qui se connecte
            throw new DirectoryRefused('identifiants refusés');
        }

        return [$entries[0]['dn'], $entries[0]];
    }

    private function first(array $entry, string $attr): ?string
    {
        $a = strtolower($attr);

        return isset($entry[$a][0]) && is_string($entry[$a][0]) && $entry[$a][0] !== '' ? $entry[$a][0] : null;
    }

    private function identity($svc, LdapConfig $cfg, string $login, string $dn, array $entry): ?Identity
    {
        $uid = mb_strtolower($this->first($entry, 'uid') ?? $login);
        $filter = '(|(&(objectClass=posixGroup)(memberUid='.ldap_escape($uid, '', LDAP_ESCAPE_FILTER).'))'
            .'(&(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames))(|(member='.ldap_escape($dn, '', LDAP_ESCAPE_FILTER).')(uniqueMember='.ldap_escape($dn, '', LDAP_ESCAPE_FILTER).'))))';
        $r = @ldap_search($svc, $cfg->groupBase(), $filter, ['cn'], 0, 200, 8);
        if ($r === false) {
            throw new DirectoryUnavailable('Recherche des groupes impossible : '.$this->err($svc));
        }
        $have = [];
        $g = ldap_get_entries($svc, $r);
        for ($i = 0; $i < ($g['count'] ?? 0); $i++) {
            $have[mb_strtolower((string) ($g[$i]['cn'][0] ?? ''))] = true;
        }
        $groups = [];
        $role = null;
        foreach (['admin', 'user', 'viewer'] as $r_) {                    // du plus au moins privilégié
            $name = $cfg->groupNames()[$r_];
            if (isset($have[mb_strtolower($name)])) {
                $groups[] = $name;
                $role ??= $r_;
            }
        }
        if ($role === null) {
            return null;
        }
        $name = $this->first($entry, $cfg->get('attr_name')) ?? $uid;

        return new Identity($uid, $dn, $this->first($entry, $cfg->get('attr_mail')), mb_substr($name, 0, 120), $role, $groups);
    }
}
