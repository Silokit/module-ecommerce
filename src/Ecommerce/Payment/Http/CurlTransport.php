<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment\Http;

/** HTTPS through ext-curl, with certificate verification always on and no redirects followed. */
final class CurlTransport implements Transport
{
    public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): Response
    {
        if (!str_starts_with($url, 'https://')) {
            throw new TransportFailure('Provider APIs are reached over HTTPS only.');
        }
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($answer === false || $errno !== 0 || $status === 0) {
            throw new TransportFailure("No response from the provider (curl error {$errno}).");
        }

        return new Response($status, (string) $answer);
    }
}
