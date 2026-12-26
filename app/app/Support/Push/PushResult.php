<?php

namespace App\Support\Push;

final class PushResult
{
    public function __construct(public readonly bool $ok, public readonly int $status, public readonly bool $gone, public readonly string $reason = '')
    {
    }
}
