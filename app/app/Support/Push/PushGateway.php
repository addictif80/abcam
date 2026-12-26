<?php

namespace App\Support\Push;

interface PushGateway
{
    /** @param array{endpoint:string,p256dh:string,auth:string} $sub */
    public function send(array $sub, string $payload, int $ttl, string $topic): PushResult;
}
