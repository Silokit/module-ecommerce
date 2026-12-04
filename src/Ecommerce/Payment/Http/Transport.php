<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment\Http;

/**
 * How an adapter reaches a provider's API. Called outside any database transaction. A response with
 * any status code is returned; only a failure to get one (connection, timeout, TLS) throws, and the
 * adapter reads that as an unknown outcome, never a failure.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @throws TransportFailure when no response arrived
     */
    public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): Response;
}
