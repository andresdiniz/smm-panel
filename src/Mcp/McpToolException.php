<?php

declare(strict_types=1);

namespace App\Mcp;

final class McpToolException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(private readonly string $errorCode, string $message, private readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string, mixed> */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
