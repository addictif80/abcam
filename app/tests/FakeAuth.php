<?php

use App\Support\Directory\Directory;
use App\Support\Directory\DirectoryRefused;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Directory\Identity;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailUnavailable;

/** Annuaire simulé : login => ['pw' => ..., 'role' => admin|user|viewer|null, 'email' => ..., 'name' => ...]. */
class FakeDirectory implements Directory
{
    public bool $on = true;

    public bool $down = false;

    public array $users = [];

    public int $lookups = 0;

    public function enabled(): bool
    {
        return $this->on;
    }

    private function identity(string $login): ?Identity
    {
        $u = $this->users[$login] ?? null;
        if (! $u || ($u['role'] ?? null) === null) {
            return null;
        }

        return new Identity($login, "uid=$login,cn=users,dc=t", $u['email'] ?? null, $u['name'] ?? ucfirst($login), $u['role'], ['nvr_'.$u['role'].'s']);
    }

    public function authenticate(string $login, string $password): Identity
    {
        if ($this->down) {
            throw new DirectoryUnavailable('annuaire en panne (simulé)');
        }
        $u = $this->users[$login] ?? null;
        if ($password === '' || ! $u || ! hash_equals($u['pw'], $password) || ! ($id = $this->identity($login))) {
            throw new DirectoryRefused('refusé');
        }

        return $id;
    }

    public function lookup(string $login): ?Identity
    {
        $this->lookups++;
        if ($this->down) {
            throw new DirectoryUnavailable('annuaire en panne (simulé)');
        }

        return $this->identity($login);
    }
}

/** SMTP simulé : garde les messages envoyés. */
class FakeMailer extends MailSender
{
    public array $sent = [];

    public bool $ok = true;

    public bool $isConfigured = true;

    public function __construct()
    {
    }

    public function configured(): bool
    {
        return $this->isConfigured;
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (! $this->ok) {
            throw new MailUnavailable('SMTP en panne (simulé)');
        }
        $this->sent[] = compact('to', 'subject', 'body');
    }

    /** Dernier code à 6 chiffres envoyé. */
    public function lastCode(): ?string
    {
        $last = end($this->sent);

        return $last && preg_match('/\b(\d{6})\b/', $last['body'], $m) ? $m[1] : null;
    }
}
