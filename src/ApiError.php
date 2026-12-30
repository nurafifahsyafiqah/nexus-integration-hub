<?php
declare(strict_types=1);

namespace Nexus;

/** An error that is safe to show to the caller. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found', 'Not found.');
    }
}
