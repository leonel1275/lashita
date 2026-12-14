<?php
declare(strict_types=1);

/**
 * Cliente Panel Gestor -> Lashita. Listo para copiar al Panel Gestor cuando
 * Leonel apruebe conectarlo (hoy NO está desplegado en clientes.hostintiva.com).
 *
 * El secreto HMAC se lee de la config del panel (fuera del docroot), nunca
 * se hardcodea. Cada mutación lleva clave de idempotencia estable por
 * operación comercial: reintentar con la misma clave no duplica el salón
 * ni repite la suspensión.
 */
final class LashitaPanelClient
{
    public function __construct(
        private string $baseUrl,
        private string $hmacSecret,
        private int $timeoutSeconds = 15,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function health(): array
    {
        return $this->request('GET', '/api/panel/health');
    }

    /** Alta de salón. Devuelve tenant + owner_temp_password (solo 1ª vez). */
    public function createTenant(string $idempotencyKey, string $externalId, string $slug,
                                 string $name, ?string $plan,
                                 string $ownerName, string $ownerEmail): array
    {
        return $this->request('POST', '/api/panel/tenants', [
            'external_id' => $externalId, 'slug' => $slug, 'name' => $name,
            'plan' => $plan, 'owner' => ['name' => $ownerName, 'email' => $ownerEmail],
        ], $idempotencyKey);
    }

    public function getTenant(string $externalId): array
    {
        return $this->request('GET', '/api/panel/tenants/' . rawurlencode($externalId));
    }

    public function suspend(string $idempotencyKey, string $externalId, string $reason): array
    {
        return $this->request('POST',
            '/api/panel/tenants/' . rawurlencode($externalId) . '/suspend',
            ['reason' => $reason], $idempotencyKey);
    }

    public function reactivate(string $idempotencyKey, string $externalId): array
    {
        return $this->request('POST',
            '/api/panel/tenants/' . rawurlencode($externalId) . '/reactivate',
            [], $idempotencyKey);
    }

    public function archive(string $idempotencyKey, string $externalId, string $reason): array
    {
        return $this->request('POST',
            '/api/panel/tenants/' . rawurlencode($externalId) . '/archive',
            ['reason' => $reason], $idempotencyKey);
    }

    public function setPlan(string $idempotencyKey, string $externalId, ?string $plan): array
    {
        return $this->request('POST',
            '/api/panel/tenants/' . rawurlencode($externalId) . '/plan',
            ['plan' => $plan], $idempotencyKey);
    }

    /** Devuelve [statusCode, payloadArray]. */
    public function request(string $method, string $path, ?array $payload = null,
                            ?string $idempotencyKey = null): array
    {
        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_UNICODE);
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256',
            $timestamp . '.' . $nonce . '.' . $method . '.' . $path . '.' . $body,
            $this->hmacSecret);
        $headers = [
            'Content-Type: application/json',
            'X-Lashita-Timestamp: ' . $timestamp,
            'X-Lashita-Nonce: ' . $nonce,
            'X-Lashita-Signature: ' . $signature,
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'X-Lashita-Idempotency-Key: ' . $idempotencyKey;
        }
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);
        if ($method !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Lashita no respondió: ' . $err);
        }
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = json_decode((string)$raw, true);
        return [$code, is_array($data) ? $data : ['ok' => false, 'error' => 'bad_response']];
    }
}
