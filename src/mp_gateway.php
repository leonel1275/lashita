<?php
declare(strict_types=1);

// Gateway MercadoPago real, acotado a propósito a staging + ambiente test.
//
// Alcance de esta rebanada:
// - Solo app_env=staging y conexión del salón en environment=test.
// - Credenciales de prueba TEST- legado o APP_USR- de prueba (MP migró
//   las de Checkout Pro a APP_USR- en 2025): el prefijo ya no distingue,
//   manda la guarda server-side GET /users/me antes de operar — en
//   ambiente test el titular debe ser test_user/TESTUSER... con
//   site_id=MLA y User ID coincidente si está cargado; titular real en
//   test se rechaza sin operar. En ambiente producción se rechaza
//   TEST- y titular test_user, y se exige titular real.
// - Producción (app_env=production o environment=production) queda fuera
//   de alcance y se bloquea con DomainException antes de cualquier red.
// - El token viaja solo en Authorization: Bearer, nunca a logs ni a
//   mensajes de error (los errores de MP se sanean antes de exponerse).
//
// Cliente HTTP inyectable para tests sin red:
//   callable(string $method, string $url, array $headers, ?string $body,
//            int $timeoutSeconds): array{status:int, body:string}
// $headers es asociativo nombre => valor.

require_once __DIR__ . '/integrations.php';

/**
 * Elegibilidad sandbox de un salón, sin exponer valores de credenciales.
 *
 * Acepta el id del tenant (lee mp_connections) o la fila de conexión ya
 * cargada (con access_token_enc cifrado, como la guarda la app).
 * Devuelve eligible/reason/code más metadatos no sensibles.
 */
function mp_sandbox_eligibility(int|array $tenant, ?string $appEnv = null, ?callable $httpClient = null, bool $verifyAccount = false): array
{
    $appEnv = $appEnv ?? (string)(config()['app_env'] ?? 'local');
    $result = [
        'eligible' => false,
        'reason' => '',
        'code' => '',
        'app_env' => $appEnv,
        'environment' => null,
        'connection_mode' => null,
        'credential_type' => 'missing',
    ];
    $deny = function (string $code, string $reason) use (&$result): array {
        $result['eligible'] = false;
        $result['code'] = $code;
        $result['reason'] = $reason;
        return $result;
    };

    if ($appEnv === 'production') {
        return $deny('app_env_production',
            'MercadoPago real bloqueado: producción está fuera de alcance de esta etapa (solo staging + test).');
    }
    if ($appEnv !== 'staging') {
        return $deny('app_env_not_staging',
            'MercadoPago real solo está habilitado en staging con ambiente test.');
    }

    if (is_int($tenant)) {
        if ($tenant <= 0) return $deny('tenant_invalid', 'Salón inválido.');
        $row = one('SELECT * FROM mp_connections WHERE tenant_id = ?', [$tenant]);
        if (!$row) return $deny('connection_missing', 'El salón no tiene conexión MercadoPago cargada.');
    } else {
        $row = $tenant;
    }

    $environment = (string)($row['environment'] ?? 'test');
    $mode = (string)($row['connection_mode'] ?? $row['mode'] ?? 'manual');
    $result['environment'] = $environment;
    $result['connection_mode'] = $mode;

    if ($environment === 'production') {
        return $deny('environment_production',
            'En staging está bloqueado el ambiente production de MercadoPago: cargá credenciales de prueba (test).');
    }
    if ($environment !== 'test') {
        return $deny('environment_not_test',
            'La conexión MercadoPago no está en ambiente test.');
    }
    if (!in_array($mode, ['manual', 'oauth'], true)) {
        return $deny('mode_unsupported',
            'Modo de conexión MercadoPago no soportado para el gateway real.');
    }
    if (!empty($row['revoked_at'])) {
        return $deny('connection_revoked', 'La conexión MercadoPago fue revocada.');
    }

    $access = null;
    if (!empty($row['access_token_enc'])) {
        try {
            $access = integration_decrypt((string)$row['access_token_enc']);
        } catch (Throwable) {
            return $deny('access_token_unreadable',
                'No se pudo leer el Access Token guardado del salón.');
        }
    } elseif (!empty($row['access_token']) && is_string($row['access_token'])) {
        // Solo para filas armadas en memoria (tests); la app guarda cifrado.
        $access = $row['access_token'];
    }
    if (!$access) {
        return $deny('access_token_missing',
            'Falta el Access Token de MercadoPago del salón.');
    }

    $publicKey = isset($row['public_key']) && is_string($row['public_key'])
        ? trim($row['public_key']) : '';
    if ($mode === 'manual' && $publicKey === '') {
        return $deny('public_key_missing',
            'Falta la Public Key de MercadoPago del salón.');
    }

    $accessType = mp_credential_type($access);
    $result['credential_type'] = $accessType;
    if (!in_array($accessType, ['test', 'app_usr'], true)) {
        return $deny('access_token_unknown_prefix',
            'El Access Token no tiene prefijo TEST- ni APP_USR-: no es una credencial reconocida.');
    }
    if ($publicKey !== '') {
        $publicType = mp_credential_type($publicKey);
        if (!in_array($publicType, ['test', 'app_usr'], true)) {
            return $deny('public_key_unknown_prefix',
                'La Public Key no tiene prefijo TEST- ni APP_USR-: no es una credencial reconocida.');
        }
        if ($publicType !== $accessType) {
            return $deny('credential_pair_mismatch',
                'La Public Key y el Access Token no son del mismo tipo de credencial: '
                . 'cargá el par completo del mismo ambiente (Prueba o Producción).');
        }
    }
    if ($verifyAccount) {
        $expectedUserId = trim((string)($row['provider_account_id'] ?? ''));
        $check = mp_verify_account($access, 'test',
            $expectedUserId !== '' ? $expectedUserId : null, $httpClient);
        $result['account'] = $check['account'];
        if (!$check['ok']) return $deny($check['code'], $check['detail']);
        $result['reason'] = $check['detail'];
    } else {
        $result['reason'] = 'Elegible para sandbox: staging + ambiente Prueba + credenciales '
            . ($accessType === 'test' ? 'TEST- legado.' : 'APP_USR- de prueba (titular a verificar antes de operar).');
    }
    $result['eligible'] = true;
    $result['code'] = 'ok';
    return $result;
}

/** Clasifica una credencial por prefijo sin devolver su valor. */
function mp_credential_type(string $credential): string
{
    $credential = trim($credential);
    if ($credential === '') return 'missing';
    if (str_starts_with($credential, 'TEST-')) return 'test';
    if (str_starts_with($credential, 'APP_USR-')) return 'app_usr';
    return 'unknown';
}


/**
 * Guarda de titular: GET /users/me con el token, antes de operar.
 * Ambiente test exige titular test_user/TESTUSER...; ambiente production
 * exige titular real y rechaza TEST-. site_id debe ser MLA y, si se conoce,
 * el User ID debe coincidir (provider_account_id cargado o sufijo del token
 * APP_USR-...-<user_id>). Nunca devuelve ni loguea el token.
 */
function mp_verify_account(string $accessToken, string $environment,
                           ?string $expectedUserId = null,
                           ?callable $httpClient = null, int $timeoutSeconds = 15): array
{
    $accessToken = trim($accessToken);
    $fail = fn(string $code, string $detail): array =>
        ['ok' => false, 'code' => $code, 'detail' => $detail, 'account' => null];
    if ($accessToken === '') return $fail('access_token_missing', 'Falta el Access Token de MercadoPago del salón.');
    if (!in_array($environment, ['test', 'production'], true)) {
        return $fail('environment_invalid', 'Ambiente MercadoPago inválido.');
    }
    $type = mp_credential_type($accessToken);
    if ($environment === 'production' && $type === 'test') {
        return $fail('test_credential_in_production',
            'La credencial es TEST- (prueba) y no sirve en ambiente Producción: cargá las credenciales de producción.');
    }
    if (!in_array($type, ['test', 'app_usr'], true)) {
        return $fail('access_token_unknown_prefix',
            'El Access Token no tiene prefijo TEST- ni APP_USR-: no es una credencial reconocida.');
    }
    $client = $httpClient ?? RealMercadoPagoGateway::curlClientPublic();
    try {
        $response = $client('GET', 'https://api.mercadopago.com/users/me', [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/json',
            'User-Agent' => 'Lashita/1.0 (+verificacion-titular)',
        ], null, $timeoutSeconds);
    } catch (Throwable) {
        return $fail('users_me_unreachable',
            'No se pudo verificar el titular en MercadoPago (/users/me no respondió): no se opera hasta verificar.');
    }
    $status = is_array($response) ? (int)($response['status'] ?? 0) : 0;
    $data = is_array($response['body'] ?? null) ? $response['body']
        : json_decode((string)($response['body'] ?? ''), true);
    if ($status !== 200 || !is_array($data) || empty($data['id'])) {
        return $fail('users_me_rejected',
            'MercadoPago rechazó la verificación del titular (HTTP ' . $status . '): no se opera.');
    }
    $siteId = (string)($data['site_id'] ?? '');
    if ($siteId !== 'MLA') {
        return $fail('site_not_mla',
            'La cuenta MercadoPago no es de Argentina (site_id ' . ($siteId !== '' ? $siteId : 'desconocido') . '): no se opera.');
    }
    $nickname = (string)($data['nickname'] ?? '');
    $tags = is_array($data['tags'] ?? null) ? $data['tags'] : [];
    $isTestUser = in_array('test_user', $tags, true)
        || str_starts_with(strtoupper($nickname), 'TESTUSER');
    $userId = (string)$data['id'];
    $expected = trim((string)($expectedUserId ?? ''));
    if ($expected === '' && preg_match('/-(\d{5,})$/', $accessToken, $m)) $expected = $m[1];
    if ($expected !== '' && $expected !== $userId) {
        return $fail('user_id_mismatch',
            'El User ID del titular verificado no coincide con el cargado: revisá que las credenciales sean de la misma aplicación.');
    }
    $masked = 'titular ' . ($isTestUser ? 'de prueba' : 'real')
        . ' · User ID …' . substr($userId, -4) . ' · MLA';
    if ($environment === 'test' && !$isTestUser) {
        return $fail('real_owner_in_test',
            'Parece credencial de producción: el titular verificado es una cuenta real y el ambiente es Prueba. '
            . 'No se opera; cargá las credenciales con el selector en Prueba.');
    }
    if ($environment === 'production' && $isTestUser) {
        return $fail('test_owner_in_production',
            'El titular verificado es un usuario de prueba y el ambiente es Producción: '
            . 'cargá las credenciales de producción de la cuenta real del salón.');
    }
    return ['ok' => true, 'code' => 'ok',
        'detail' => 'Titular verificado en MercadoPago: ' . $masked
            . ' · ambiente ' . ($environment === 'test' ? 'Prueba' : 'Producción') . '.',
        'account' => ['user_id' => $userId, 'is_test_user' => $isTestUser,
                      'site_id' => $siteId, 'masked' => $masked]];
}

/**
 * Factory tenant-specific. Bloquea antes de tocar la red si el salón no es
 * elegible para sandbox (ver mp_sandbox_eligibility).
 * $httpClient/$appEnv son inyectables solo para tests sin red.
 */
function mp_gateway_for_tenant(int $tenantId, ?callable $httpClient = null,
                               ?string $appEnv = null, int $timeoutSeconds = 15): MercadoPagoGateway
{
    if ($tenantId <= 0) throw new DomainException('Salón inválido.');
    $appEnv = $appEnv ?? (string)(config()['app_env'] ?? 'local');
    if ($appEnv === 'production') {
        throw new DomainException(
            'MercadoPago real bloqueado: producción está fuera de alcance de esta etapa (solo staging + test).');
    }
    if ($appEnv !== 'staging') {
        throw new DomainException(
            'MercadoPago real solo está habilitado en staging con ambiente test.');
    }
    $row = one('SELECT * FROM mp_connections WHERE tenant_id = ?', [$tenantId]);
    if (!$row) throw new DomainException('El salón no tiene conexión MercadoPago cargada.');
    $eligibility = mp_sandbox_eligibility($row, $appEnv, $httpClient, true);
    if (!$eligibility['eligible']) throw new DomainException($eligibility['reason']);

    $access = integration_decrypt($row['access_token_enc'] ?? null);
    if (!$access && !empty($row['access_token']) && is_string($row['access_token'])) {
        $access = $row['access_token'];
    }
    if (!$access) throw new DomainException('Falta el Access Token de MercadoPago del salón.');

    return new RealMercadoPagoGateway(
        $tenantId,
        $access,
        (string)($row['environment'] ?? 'test'),
        $appEnv,
        $httpClient,
        $timeoutSeconds,
        'https://api.mercadopago.com',
        isset($row['public_key']) && is_string($row['public_key']) ? $row['public_key'] : null,
        (string)($row['connection_mode'] ?? 'manual'),
    );
}

final class RealMercadoPagoGateway implements MercadoPagoGateway
{
    private const API_BASE = 'https://api.mercadopago.com';

    /** @var callable */
    private $httpClient;

    public function __construct(
        private int $tenantId,
        private string $accessToken,
        private string $environment = 'test',
        private string $appEnv = 'staging',
        ?callable $httpClient = null,
        private int $timeoutSeconds = 15,
        string $baseUrl = self::API_BASE,
        ?string $publicKey = null,
        string $connectionMode = 'manual',
    ) {
        if ($tenantId <= 0) throw new DomainException('Salón inválido.');
        if ($appEnv === 'production') {
            throw new DomainException(
                'MercadoPago real bloqueado: producción está fuera de alcance de esta etapa (solo staging + test).');
        }
        if ($appEnv !== 'staging') {
            throw new DomainException(
                'MercadoPago real solo está habilitado en staging con ambiente test.');
        }
        if ($environment === 'production') {
            throw new DomainException(
                'En staging está bloqueado el ambiente production de MercadoPago: cargá credenciales de prueba (test).');
        }
        if ($environment !== 'test') {
            throw new DomainException('La conexión MercadoPago no está en ambiente test.');
        }
        if (!in_array($connectionMode, ['manual', 'oauth'], true)) {
            throw new DomainException('Modo de conexión MercadoPago no soportado para el gateway real.');
        }
        $this->accessToken = trim($accessToken);
        if ($this->accessToken === '') {
            throw new DomainException('Falta el Access Token de MercadoPago del salón.');
        }
        // El prefijo no distingue prueba/producción desde 2025: la guarda
        // de titular (/users/me) la aplica la factory antes de construir.
        $accessType = mp_credential_type($this->accessToken);
        if (!in_array($accessType, ['test', 'app_usr'], true)) {
            throw new DomainException(
                'El Access Token no tiene prefijo TEST- ni APP_USR-: no es una credencial reconocida.');
        }
        if ($publicKey !== null && trim($publicKey) !== ''
            && mp_credential_type($publicKey) !== $accessType) {
            throw new DomainException(
                'La Public Key y el Access Token no son del mismo tipo: cargá el par completo del mismo ambiente.');
        }
        if ($timeoutSeconds < 1 || $timeoutSeconds > 60) {
            throw new DomainException('Timeout de MercadoPago inválido.');
        }
        // El token solo puede viajar al host oficial de la API.
        if (rtrim($baseUrl, '/') !== self::API_BASE) {
            throw new DomainException('Base URL de MercadoPago no permitida.');
        }
        $this->httpClient = $httpClient ?? self::curlClient();
    }

    public function createPreference(array $payload): array
    {
        if (empty($payload['items']) || !is_array($payload['items'])) {
            throw new DomainException('La preferencia MercadoPago no tiene ítems.');
        }
        $externalRef = (string)($payload['external_reference'] ?? '');
        // Idempotencia estable por intención: reintentar la misma preferencia
        // no crea otra en MP.
        $idempotencyKey = $externalRef !== ''
            ? 'lashita-pref-t' . $this->tenantId . '-'
                . substr(hash('sha256', $externalRef), 0, 40)
            : 'lashita-pref-t' . $this->tenantId . '-' . bin2hex(random_bytes(16));

        $data = $this->request('POST', '/checkout/preferences', $payload, $idempotencyKey);

        if (empty($data['id']) || !is_scalar($data['id'])) {
            throw new RuntimeException('MercadoPago no devolvió el id de la preferencia.');
        }
        $sandbox = isset($data['sandbox_init_point']) && is_string($data['sandbox_init_point'])
            ? trim($data['sandbox_init_point']) : '';
        $init = isset($data['init_point']) && is_string($data['init_point'])
            ? trim($data['init_point']) : '';
        // En test manda el sandbox_init_point; init_point es solo respaldo.
        $checkout = $sandbox !== '' ? $sandbox : $init;
        if ($checkout === '' || !self::isMercadoPagoCheckoutUrl($checkout)) {
            throw new RuntimeException('MercadoPago no devolvió un link de pago válido.');
        }
        $data['id'] = (string)$data['id'];
        $data['init_point'] = $checkout;
        $data['checkout_url'] = $checkout;
        $data['sandbox'] = true;
        return $data;
    }

    public function fetchPayment(string $paymentId): array
    {
        $paymentId = self::validPaymentId($paymentId);
        $data = $this->request('GET', '/v1/payments/' . rawurlencode($paymentId), null, null);
        if (isset($data['id']) && (string)$data['id'] !== $paymentId) {
            throw new RuntimeException('MercadoPago devolvió un pago distinto al consultado.');
        }
        if (empty($data['status']) || !is_string($data['status'])) {
            throw new RuntimeException('MercadoPago no devolvió el estado del pago.');
        }
        $data['sandbox'] = true;
        return $data;
    }

    public function refund(string $paymentId, int $amountCents, string $idempotencyKey): array
    {
        $paymentId = self::validPaymentId($paymentId);
        if ($amountCents <= 0) {
            throw new DomainException('El importe de devolución debe ser mayor a cero.');
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128
            || !preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)) {
            throw new DomainException('Clave de idempotencia de devolución inválida.');
        }
        $data = $this->request(
            'POST',
            '/v1/payments/' . rawurlencode($paymentId) . '/refunds',
            ['amount' => round($amountCents / 100, 2)],
            $idempotencyKey,
        );
        if ($data === []) {
            throw new RuntimeException('MercadoPago no devolvió la devolución.');
        }
        $data['payment_id'] = $data['payment_id'] ?? $paymentId;
        $data['sandbox'] = true;
        return $data;
    }

    private static function validPaymentId(string $paymentId): string
    {
        $paymentId = trim($paymentId);
        if ($paymentId === '' || !ctype_digit($paymentId) || strlen($paymentId) > 32
            || (int)$paymentId <= 0) {
            throw new DomainException('Id de pago MercadoPago inválido.');
        }
        return $paymentId;
    }

    private static function isMercadoPagoCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return false;
        }
        return (bool)preg_match('/(^|\.)mercadopago\.[a-z]{2,}(\.[a-z]{2})?$/', $parts['host']);
    }

    /**
     * @return array<string,mixed> cuerpo JSON decodificado
     */
    private function request(string $method, string $path, ?array $payload,
                             ?string $idempotencyKey): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->accessToken,
            'Accept' => 'application/json',
            'User-Agent' => 'Lashita/1.0 (+staging-sandbox)',
        ];
        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new DomainException('No se pudo armar el pedido a MercadoPago.');
            }
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['X-Idempotency-Key'] = $idempotencyKey;
        }

        try {
            $response = ($this->httpClient)(
                $method, self::API_BASE . $path, $headers, $body, $this->timeoutSeconds);
        } catch (Throwable $ex) {
            // Nunca propagar el mensaje crudo: podría contener el header.
            throw new RuntimeException(
                'No se pudo contactar a MercadoPago: ' . $this->sanitize($ex->getMessage()));
        }
        if (!is_array($response) || !isset($response['status'])
            || !is_numeric($response['status'])) {
            throw new RuntimeException('Respuesta inválida del cliente HTTP de MercadoPago.');
        }
        $status = (int)$response['status'];
        $rawBody = $response['body'] ?? '';
        if (is_array($rawBody)) {
            $data = $rawBody;
        } else {
            $data = json_decode((string)$rawBody, true);
        }

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException($this->httpErrorMessage($status, is_array($data) ? $data : []));
        }
        if (!is_array($data)) {
            throw new RuntimeException('MercadoPago devolvió una respuesta no válida (HTTP ' . $status . ').');
        }
        return $data;
    }

    private function httpErrorMessage(int $status, array $data): string
    {
        $detail = '';
        foreach (['message', 'error'] as $key) {
            if (!empty($data[$key]) && is_string($data[$key])) {
                $detail = $data[$key];
                break;
            }
        }
        if ($detail === '' && !empty($data['cause']) && is_array($data['cause'])) {
            foreach ($data['cause'] as $cause) {
                if (is_array($cause) && !empty($cause['description'])
                    && is_string($cause['description'])) {
                    $detail = $cause['description'];
                    break;
                }
            }
        }
        $message = 'MercadoPago rechazó el pedido (HTTP ' . $status . ').';
        $detail = $this->sanitize($detail);
        if ($detail !== '') $message .= ' ' . $detail;
        return $message;
    }

    /** Quita el token y cualquier credencial con forma conocida del texto. */
    private function sanitize(string $text): string
    {
        $text = str_replace($this->accessToken, '[redactado]', $text);
        $text = preg_replace('/\bBearer\s+\S+/i', 'Bearer [redactado]', $text) ?? $text;
        $text = preg_replace('/\b(?:TEST|APP_USR)-[A-Za-z0-9._-]+/', '[redactado]', $text) ?? $text;
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? $text;
        return trim(substr(trim($text), 0, 200));
    }

    public static function curlClientPublic(): callable { return self::curlClient(); }

    private static function curlClient(): callable
    {
        return function (string $method, string $url, array $headers,
                         ?string $body, int $timeoutSeconds): array {
            $headerLines = [];
            foreach ($headers as $name => $value) $headerLines[] = $name . ': ' . $value;
            $ch = curl_init($url);
            if ($ch === false) throw new RuntimeException('No se pudo iniciar el cliente HTTP.');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
                CURLOPT_FOLLOWLOCATION => false,
                // Verificación TLS por defecto de cURL: no desactivar.
            ]);
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $responseBody = curl_exec($ch);
            if ($responseBody === false) {
                $errno = curl_errno($ch);
                curl_close($ch);
                // Sin curl_error(): el mensaje puede traer datos del pedido.
                throw new RuntimeException('error de red (código ' . $errno . ')');
            }
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return ['status' => $status, 'body' => (string)$responseBody];
        };
    }
}
