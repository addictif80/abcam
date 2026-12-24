<?php

use App\Support\CoreClient;

class FakeCore extends CoreClient
{
    public array $calls = [];

    public array $replies = [];

    public bool $down = false;

    /** @var array<string, list<array>> réponses successives par « MÉTHODE /chemin » */
    public array $sequence = [];

    public function __construct()
    {
        parent::__construct('/nonexistent');
    }

    public function request(string $method, string $path, ?array $body = null, int $timeout = 20): array
    {
        if ($this->down) {
            throw new \App\Support\CoreUnavailable('down');
        }
        $this->calls[] = [$method, $path, $body];
        $key = $method.' '.$path;
        if (! empty($this->sequence[$key])) {
            return array_shift($this->sequence[$key]);
        }
        foreach ($this->replies as $prefix => $reply) {
            if (str_starts_with($method.' '.$path, $prefix)) {
                return $reply;
            }
        }

        return [200, ['added' => 0]];
    }
}
