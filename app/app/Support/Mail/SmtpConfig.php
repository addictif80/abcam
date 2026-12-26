<?php

namespace App\Support\Mail;

use App\Support\Net;
use App\Support\Settings;

/** Réglages SMTP (mot de passe chiffré, jamais renvoyé à l'écran). */
final class SmtpConfig
{
    public const DEFAULTS = ['host' => '', 'port' => '587', 'security' => 'starttls', 'username' => '', 'from' => '', 'from_name' => 'NVR', 'tls_verify' => '1'];

    private function __construct(private readonly array $v, public readonly string $password)
    {
    }

    public static function load(): self
    {
        $v = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v[$k] = Settings::get('smtp_'.$k, $d) ?? $d;
        }

        return new self($v, Settings::get('smtp_password', '') ?? '');
    }

    public static function fromInput(array $in): self
    {
        $v = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v[$k] = isset($in[$k]) ? trim((string) $in[$k]) : $d;
        }
        $pw = (string) ($in['password'] ?? '');

        return new self($v, $pw !== '' ? $pw : (Settings::get('smtp_password', '') ?? ''));
    }

    public static function forDisplay(): array
    {
        return self::load()->v + ['password_set' => Settings::has('smtp_password') ? '1' : '0'];
    }

    public function get(string $k): string
    {
        return $this->v[$k];
    }

    public function configured(): bool
    {
        return $this->v['host'] !== '' && $this->v['from'] !== '';
    }

    public function verify(): bool
    {
        return $this->v['tls_verify'] !== '0';
    }

    /** @param array<string,mixed> $in  @return list<string> */
    public static function validate(array $in): array
    {
        $e = [];
        $host = trim((string) ($in['host'] ?? ''));
        if ($host === '' || ! preg_match('/^[A-Za-z0-9.\-:\[\]]{1,253}$/', $host)) {
            $e[] = 'Serveur SMTP invalide (nom ou IP).';
        }
        $port = (string) ($in['port'] ?? '');
        if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            $e[] = 'Port invalide.';
        }
        $sec = $in['security'] ?? '';
        if (! in_array($sec, ['starttls', 'tls', 'none'], true)) {
            $e[] = 'Sécurité : STARTTLS, TLS (SMTPS) ou aucune.';
        }
        $trusted = $host !== '' && Net::hostIsTrustedLink($host);
        if ($sec === 'none' && ! $trusted) {
            $e[] = 'Un SMTP sans chiffrement n\'est accepté que sur une adresse privée ou Tailscale.';
        }
        if (($in['tls_verify'] ?? '1') === '0' && ! $trusted) {
            $e[] = 'La vérification du certificat ne peut être désactivée que pour un serveur sur adresse privée ou Tailscale.';
        }
        $u = (string) ($in['username'] ?? '');
        if (strlen($u) > 190 || preg_match('/[\x00-\x1f]/', $u)) {
            $e[] = 'Identifiant SMTP invalide.';
        }
        $from = (string) ($in['from'] ?? '');
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || strlen($from) > 190) {
            $e[] = 'Adresse d\'expédition invalide.';
        }
        $n = (string) ($in['from_name'] ?? '');
        if (strlen($n) > 80 || preg_match('/[\x00-\x1f<>"]/', $n)) {
            $e[] = 'Nom d\'expéditeur invalide.';
        }

        return array_values(array_unique($e));
    }
}
