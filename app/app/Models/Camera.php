<?php

namespace App\Models;

use App\Support\Crypto;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/** Les identifiants sont chiffrés et ne sortent jamais dans une réponse (Hidden) ni dans les journaux. */
#[Hidden(['credentials'])]
class Camera extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'record_audio' => 'boolean', 'capabilities' => 'array', 'record_schedule' => 'array', 'detect' => 'array', 'mode_profiles' => 'array', 'ai' => 'array', 'site' => 'array', 'light' => 'array', 'last_seen_at' => 'datetime'];
    }

    public function setCredentials(string $username, string $password): void
    {
        $this->credentials = Crypto::fromConfig()->encrypt(json_encode(['u' => $username, 'p' => $password]), 'cameras.credentials.'.$this->id);
        $this->save();
    }

    /** @return array{u:string,p:string}|null — usage interne uniquement (jamais à afficher). */
    public function credentialsPlain(): ?array
    {
        $plain = Crypto::fromConfig()->decrypt((string) $this->credentials, 'cameras.credentials.'.$this->id);

        return $plain ? json_decode($plain, true) : null;
    }

    public static function streamName(int $id, string $kind): string
    {
        return 'cam'.$id.'_'.$kind;
    }
}
