<?php

namespace App\Models;

use App\Support\Crypto;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Hidden(['password', 'remember_token', 'totp_secret'])]
class User extends Authenticatable
{
    public const ROLES = ['admin', 'user', 'viewer'];

    protected $guarded = ['id']; // jamais d'affectation de masse depuis une requête : les contrôleurs choisissent leurs champs

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'totp_enabled_at' => 'datetime',
            'disabled_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Super-administrateur : compte LOCAL de rôle admin. Seul lui règle LDAP et SMTP : un administrateur issu de l'annuaire ne peut pas modifier l'annuaire qui l'authentifie. */
    public function isSuperAdmin(): bool
    {
        return $this->source === 'local' && $this->role === 'admin';
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function totpSecret(): ?string
    {
        return $this->totp_secret ? Crypto::fromConfig()->decrypt($this->totp_secret, 'users.totp_secret.'.$this->id) : null;
    }

    public function setTotpSecret(string $secret): void
    {
        $this->totp_secret = Crypto::fromConfig()->encrypt($secret, 'users.totp_secret.'.$this->id);
        $this->totp_enabled_at = now();
        $this->totp_last_counter = null;
        $this->save();
    }
}
