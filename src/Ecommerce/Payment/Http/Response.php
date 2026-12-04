<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment\Http;

final class Response
{
    public function __construct(public readonly int $status, public readonly string $body)
    {
    }

    /** The body as a JSON object, or null when it is not one. @return array<string, mixed>|null */
    public function json(): ?array
    {
        try {
            $decoded = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }
}
