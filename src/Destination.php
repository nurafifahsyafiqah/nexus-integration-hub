<?php
declare(strict_types=1);

namespace Nexus;

interface Destination
{
    /** @return array{status: int, body: string, error: ?string} status 0 means no response */
    public function send(string $url, string $secret, string $idempotencyKey, array $payload): array;
}
