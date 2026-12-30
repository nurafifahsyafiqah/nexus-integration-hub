<?php
declare(strict_types=1);

namespace Nexus;

final class HttpDestination implements Destination
{
    public function send(string $url, string $secret, string $idempotencyKey, array $payload): array
    {
        return $this->request($url, $secret, ["Idempotency-Key: $idempotencyKey"], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return array{status: int, body: string, error: ?string} */
    public function request(string $url, string $secret, array $headers = [], ?string $body = null): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, // a redirect could lead to a host that is not allowed
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $secret", ...$headers],
        ]);
        if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        $response = curl_exec($curl);
        return [
            'status' => $response === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'body' => $response === false ? '' : substr($response, 0, 10_000),
            'error' => $response === false ? curl_error($curl) : null,
        ];
    }
}
