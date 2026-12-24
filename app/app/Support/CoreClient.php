<?php

namespace App\Support;

use RuntimeException;

class CoreUnavailable extends RuntimeException
{
}

/** Client JSON du service nvr-core par socket Unix (jamais par le réseau). */
class CoreClient
{
    public function __construct(private readonly string $socket)
    {
    }

    public static function fromConfig(): static
    {
        return new static((string) config('nvr.core_socket'));
    }

    /** @return array{0:int,1:array} */
    public function request(string $method, string $path, ?array $body = null, int $timeout = 20): array
    {
        $ch = curl_init('http://nvr-core'.$path);
        curl_setopt_array($ch, [
            CURLOPT_UNIX_SOCKET_PATH => $this->socket,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        if ($body !== null) {
            // Un tableau vide doit devenir {} (objet JSON) et non [] : nvr-core n'accepte que des objets.
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body === [] ? new \stdClass : $body));
        }
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) {
            throw new CoreUnavailable('Le service nvr-core est injoignable.');
        }
        $data = json_decode((string) $raw, true);

        return [$code, is_array($data) ? $data : []];
    }

    public function get(string $path, int $timeout = 20): array
    {
        return $this->request('GET', $path, null, $timeout);
    }

    public function post(string $path, array $body = [], int $timeout = 20): array
    {
        return $this->request('POST', $path, $body, $timeout);
    }
}
