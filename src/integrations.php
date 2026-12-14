<?php
declare(strict_types=1);

// Rebanada 5: MercadoPago + WhatsApp PREPARADOS, sin cuentas reales.
// En staging/local el adaptador es fake: no cobra, no envía mensajes y no
// guarda credenciales reales. El camino real queda detrás de configuración
// del servidor (fuera del repo) y de la conexión OAuth del salón.
//
// Fuentes oficiales consultadas 2026-12-13:
// - Mercado Pago Checkout Pro (preferencias, back URLs, notificaciones):
//   https://www.mercadopago.com.ar/developers/es/docs/checkout-pro/overview.md
// - Mercado Pago preferencias / external_reference / notification_url:
//   https://www.mercadopago.com.ar/developers/es/docs/checkout-bricks/wallet-brick/advanced-features/preferences
// - Mercado Pago webhooks y firma secreta:
//   https://www.mercadopago.com.br/developers/es/docs/adobe-commerce/resources/notifications/webhooks
//   https://www.mercadopago.com.ar/developers/es/news/2024/01/11/Webhooks-Notifications-Simulator-and-Secret-Signature
// - WhatsApp Business Platform / Cloud API (Meta):
//   https://developers.facebook.com/documentation/business-messaging/whatsapp

function integrations_mode(): string
{
    $mode = (string)(config()['integrations_mode'] ?? 'fake');
    // Sin credenciales completas nunca se intenta el camino real.
    if ($mode !== 'fake' && !mp_real_configured() && !wa_real_configured()) return 'fake';
    return $mode;
}
function mp_real_configured(): bool
{
    $c = config();
    return !empty($c['mp_client_id']) && !empty($c['mp_client_secret'])
        && !empty($c['mp_webhook_secret']) && !empty($c['integration_encryption_key']);
}
function wa_real_configured(): bool
{
    $c = config();
    return !empty($c['wa_phone_number_id']) && !empty($c['wa_access_token'])
        && !empty($c['wa_app_secret']) && !empty($c['wa_verify_token']);
}
function integrations_base_url(): string
{
    $base = rtrim((string)(config()['base_url'] ?? ''), '/');
    if ($base !== '') return $base;
    $host = $_SERVER['HTTP_HOST'] ?? 'staging.lash.hostintiva.com';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host;
}

// ---------- Cifrado de tokens en reposo (AES-256-GCM) ----------
// La clave vive en config del servidor fuera de DB/docroot, nunca en el repo.
function integration_key(): string
{
    $raw = (string)(config()['integration_encryption_key'] ?? '');
    if ($raw === '') throw new DomainException('Falta la clave de cifrado de integraciones en el servidor.');
    $decoded = base64_decode($raw, true);
    if ($decoded !== false && strlen($decoded) === 32) return $decoded;
    return hash('sha256', $raw, true);
}
function integration_encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', integration_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new DomainException('No se pudo cifrar el token.');
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}
function integration_decrypt(?string $stored): ?string
{
    if (!$stored || !str_starts_with($stored, 'v1:')) return null;
    $bin = base64_decode(substr($stored, 3), true);
    if ($bin === false || strlen($bin) < 29) return null;
    $plain = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', integration_key(),
        OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return $plain === false ? null : $plain;
}
function integration_redact(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    $out = [];
    foreach ($value as $k => $v) {
        if (preg_match('/token|secret|password|authorization|credential/i', (string)$k)) {
            $out[$k] = '[redactado]';
        } else {
            $out[$k] = integration_redact($v);
        }
    }
    return $out;
}

// ---------- Tareas manuales cuando una integración falla ----------
function integration_task(int $tenantId, string $type, string $title, string $body,
                          string $dedupe, ?int $appointmentId = null, ?int $clientId = null,
                          ?int $saleId = null): int
{
    $existing = one('SELECT id FROM integration_tasks WHERE dedupe_key = ?', [$dedupe]);
    if ($existing) return (int)$existing['id'];
    q('INSERT INTO integration_tasks (tenant_id,type,title,body,status,appointment_id,client_id,sale_id,dedupe_key,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $type, $title, $body, 'pending', $appointmentId, $clientId, $saleId, $dedupe, now_str()]);
    $id = last_id();
    if (function_exists('notify')) {
        notify($tenantId, null, 'owner', null, 'integration_task', $title, $body, $saleId, $appointmentId);
        notify($tenantId, null, 'reception', null, 'integration_task', $title, $body, $saleId, $appointmentId);
    }
    return $id;
}

// ============================ MercadoPago ============================

function mp_connection(int $tenantId): array
{
    $row = one('SELECT * FROM mp_connections WHERE tenant_id = ?', [$tenantId]);
    if (!$row) {
        q('INSERT INTO mp_connections (tenant_id,status,created_at,updated_at) VALUES (?,?,?,?)',
            [$tenantId, 'disconnected', now_str(), now_str()]);
        $row = one('SELECT * FROM mp_connections WHERE tenant_id = ?', [$tenantId]);
    }
    return $row;
}
function mp_mask_last4(?string $last4): string
{
    return $last4 ? '••••' . $last4 : 'sin cargar';
}
function mp_connection_public(array $row): array
{
    $hasAccess = !empty($row['access_token_enc']);
    $hasWebhook = !empty($row['webhook_secret_enc']);
    unset($row['access_token_enc'], $row['refresh_token_enc'], $row['webhook_secret_enc']);
    $row['has_tokens'] = $hasAccess ? 1 : 0;
    $row['has_webhook_secret'] = $hasWebhook ? 1 : 0;
    $row['public_key_masked'] = !empty($row['public_key'])
        ? mp_mask_last4(substr((string)$row['public_key'], -4)) : 'sin cargar';
    $row['access_token_masked'] = mp_mask_last4($row['access_token_last4'] ?? null);
    $row['webhook_secret_masked'] = mp_mask_last4($row['webhook_secret_last4'] ?? null);
    unset($row['public_key']);
    return $row;
}
function mp_validate_credential(string $label, string $value): string
{
    $value = trim($value);
    if (strlen($value) < 8 || strlen($value) > 1000 || preg_match('/\s|[\x00-\x1F\x7F]/', $value)) {
        throw new DomainException($label . ' no tiene un formato válido. Copialo completo, sin espacios.');
    }
    return $value;
}
// Credenciales propias del salón. Los secretos se guardan solo cifrados;
// campos vacíos conservan el valor anterior para poder rotar de a uno.
function mp_save_manual_credentials(int $tenantId, ?int $userId, string $environment,
                                    string $publicKey, string $accessToken,
                                    string $webhookSecret, bool $rotate = false): array
{
    $row = mp_connection($tenantId);
    $environment = in_array($environment, ['test', 'production'], true) ? $environment : 'test';
    $publicKey = trim($publicKey) !== '' ? mp_validate_credential('La Public Key', $publicKey)
        : (string)($row['public_key'] ?? '');
    if ($publicKey === '') throw new DomainException('Falta la Public Key de MercadoPago.');
    $accessPlain = trim($accessToken) !== '' ? mp_validate_credential('El Access Token', $accessToken) : null;
    $webhookPlain = trim($webhookSecret) !== '' ? mp_validate_credential('El secreto de webhook', $webhookSecret) : null;
    if (!$accessPlain && empty($row['access_token_enc'])) {
        throw new DomainException('Falta el Access Token de MercadoPago.');
    }
    if (!$webhookPlain && empty($row['webhook_secret_enc'])) {
        throw new DomainException('Falta el secreto de webhook de MercadoPago.');
    }
    $hadCredentials = !empty($row['access_token_enc']) || !empty($row['webhook_secret_enc']);
    q("UPDATE mp_connections SET status = 'pending', connection_mode = 'manual', environment = ?,
       public_key = ?, access_token_enc = COALESCE(?, access_token_enc),
       webhook_secret_enc = COALESCE(?, webhook_secret_enc),
       access_token_last4 = COALESCE(?, access_token_last4),
       webhook_secret_last4 = COALESCE(?, webhook_secret_last4),
       refresh_token_enc = NULL, token_expires_at = NULL, revoked_at = NULL,
       last_error = NULL, last_check_status = 'pending',
       last_check_detail = 'Credenciales guardadas; falta probar la conexión.',
       updated_at = ? WHERE tenant_id = ?",
        [$environment, $publicKey,
         $accessPlain ? integration_encrypt($accessPlain) : null,
         $webhookPlain ? integration_encrypt($webhookPlain) : null,
         $accessPlain ? substr($accessPlain, -4) : null,
         $webhookPlain ? substr($webhookPlain, -4) : null,
         now_str(), $tenantId]);
    audit($tenantId, $userId,
        ($rotate || $hadCredentials) ? 'mp_credentials_rotated' : 'mp_credentials_saved',
        'mp_connection', $tenantId,
        ['mode' => 'manual', 'environment' => $environment,
         'public_key_last4' => substr($publicKey, -4),
         'access_token_changed' => $accessPlain ? 1 : 0,
         'webhook_secret_changed' => $webhookPlain ? 1 : 0]);
    return mp_connection($tenantId);
}
// Prueba de conexión. En staging/test/fake es simulada y nunca sale a la red.
// En producción consulta la cuenta con el token del salón (sin cobrar).
function mp_test_connection(int $tenantId, ?int $userId): array
{
    $row = mp_connection($tenantId);
    $access = integration_decrypt($row['access_token_enc'] ?? null);
    $webhook = integration_decrypt($row['webhook_secret_enc'] ?? null);
    $ok = false; $detail = '';
    if (($row['connection_mode'] ?? 'manual') === 'oauth' && $access) {
        $ok = true; $detail = 'Cuenta autorizada por OAuth.';
    } elseif (!$access || !$webhook || empty($row['public_key'])) {
        $detail = 'Faltan credenciales completas del salón.';
    } elseif (config()['app_env'] === 'test') {
        $ok = true;
        $detail = 'Prueba simulada en staging: formato y cifrado correctos; no se llamó a MercadoPago ni se cobró.';
    } elseif (is_staging()) {
        // Staging solo habla con sandbox y solo con credenciales TEST-.
        $eligibility = function_exists('mp_sandbox_eligibility')
            ? mp_sandbox_eligibility($row, 'staging')
            : ['eligible' => false, 'reason' => 'Gateway sandbox no disponible.'];
        if (!$eligibility['eligible']) {
            $ok = false;
            $detail = $eligibility['reason'];
        } else {
            $ch = curl_init('https://api.mercadopago.com/users/me');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Accept: application/json']]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $data = json_decode((string)$body, true) ?: [];
            $ok = $code === 200 && !empty($data['id']);
            $detail = $ok ? 'MercadoPago sandbox aceptó las credenciales TEST- del salón.'
                : 'MercadoPago sandbox rechazó las credenciales (HTTP ' . $code . ').';
            if ($ok) {
                q('UPDATE mp_connections SET provider_account_id = ? WHERE tenant_id = ?',
                    [(string)$data['id'], $tenantId]);
            }
        }
    } else {
        // Gateway real preparado para producción: valida el token contra la
        // cuenta del salón. El token viaja solo en el header, nunca a logs.
        $ch = curl_init('https://api.mercadopago.com/users/me');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = json_decode((string)$body, true) ?: [];
        $ok = $code === 200 && !empty($data['id']);
        $detail = $ok ? 'MercadoPago aceptó las credenciales del salón.'
            : 'MercadoPago rechazó las credenciales (HTTP ' . $code . '). Revisá ambiente y valores.';
        if ($ok) {
            q('UPDATE mp_connections SET provider_account_id = ? WHERE tenant_id = ?',
                [(string)$data['id'], $tenantId]);
        }
    }
    q("UPDATE mp_connections SET status = ?, last_checked_at = ?, last_check_status = ?,
       last_check_detail = ?, last_error = ?, connected_at = CASE WHEN ? = 1 THEN ? ELSE connected_at END,
       updated_at = ? WHERE tenant_id = ?",
        [$ok ? 'connected' : 'error', now_str(), $ok ? 'ok' : 'error', $detail,
         $ok ? null : $detail, $ok ? 1 : 0, now_str(), now_str(), $tenantId]);
    audit($tenantId, $userId, 'mp_connection_tested', 'mp_connection', $tenantId,
        ['mode' => $row['connection_mode'] ?? 'manual',
         'environment' => $row['environment'] ?? 'test', 'ok' => $ok ? 1 : 0,
         'simulated' => (is_staging() || config()['app_env'] === 'test') ? 1 : 0]);
    return ['ok' => $ok, 'detail' => $detail, 'connection' => mp_connection($tenantId)];
}
// URL OAuth de marketplace. Sin client_id/redirect configurados no hay conexión.
function mp_oauth_url(int $tenantId, string $state): ?string
{
    $c = config();
    if (empty($c['mp_client_id']) || empty($c['mp_redirect_uri'])) return null;
    return 'https://auth.mercadopago.com/authorization?' . http_build_query([
        'client_id' => $c['mp_client_id'],
        'response_type' => 'code',
        'platform_id' => 'mp',
        'state' => $state,
        'redirect_uri' => $c['mp_redirect_uri'],
    ]);
}
function mp_mark_pending(int $tenantId, ?int $userId): array
{
    mp_connection($tenantId);
    q("UPDATE mp_connections SET status = 'pending', last_error = NULL, updated_at = ? WHERE tenant_id = ?",
        [now_str(), $tenantId]);
    audit($tenantId, $userId, 'mp_connection_pending', 'mp_connection', $tenantId);
    return mp_connection($tenantId);
}
function mp_revoke_connection(int $tenantId, ?int $userId): array
{
    mp_connection($tenantId);
    q("UPDATE mp_connections SET status = 'disconnected', access_token_enc = NULL,
       refresh_token_enc = NULL, webhook_secret_enc = NULL, public_key = NULL,
       access_token_last4 = NULL, webhook_secret_last4 = NULL,
       last_checked_at = NULL, last_check_status = NULL, last_check_detail = NULL,
       token_expires_at = NULL, revoked_at = ?, updated_at = ?
       WHERE tenant_id = ?", [now_str(), now_str(), $tenantId]);
    audit($tenantId, $userId, 'mp_connection_revoked', 'mp_connection', $tenantId);
    return mp_connection($tenantId);
}
// Solo para tests/fake y para el callback real futuro: guarda tokens cifrados.
function mp_store_tokens(int $tenantId, string $accountId, string $accessToken,
                         ?string $refreshToken, ?string $expiresAt, string $scopes = ''): array
{
    mp_connection($tenantId);
    q("UPDATE mp_connections SET status = 'connected', connection_mode = 'oauth',
       environment = 'production', provider_account_id = ?, scopes = ?,
       access_token_enc = ?, refresh_token_enc = ?, access_token_last4 = ?,
       token_expires_at = ?, connected_at = ?, revoked_at = NULL, last_error = NULL,
       last_checked_at = ?, last_check_status = 'ok',
       last_check_detail = 'Cuenta autorizada por OAuth.', updated_at = ? WHERE tenant_id = ?",
        [$accountId, $scopes, integration_encrypt($accessToken),
         $refreshToken ? integration_encrypt($refreshToken) : null,
         substr($accessToken, -4), $expiresAt, now_str(), now_str(), now_str(), $tenantId]);
    return mp_connection($tenantId);
}

interface MercadoPagoGateway
{
    public function createPreference(array $payload): array;
    public function fetchPayment(string $paymentId): array;
    public function refund(string $paymentId, int $amountCents, string $idempotencyKey): array;
}

// Fake local: imita forma de respuesta, nunca llama a MercadoPago.
final class FakeMercadoPagoGateway implements MercadoPagoGateway
{
    public function createPreference(array $payload): array
    {
        $id = 'fake-pref-' . substr(hash('sha256', json_encode($payload)), 0, 20);
        return [
            'id' => $id,
            'init_point' => integrations_base_url() . '/pago-fake/' . $id,
            'sandbox_init_point' => integrations_base_url() . '/pago-fake/' . $id,
            'external_reference' => $payload['external_reference'] ?? null,
            'fake' => true,
        ];
    }
    public function fetchPayment(string $paymentId): array
    {
        $intent = one('SELECT * FROM mp_payment_intents WHERE payment_id = ?', [$paymentId]);
        if (!$intent) throw new DomainException('Pago fake inexistente.');
        return mp_payment_payload_from_intent($intent, $intent['status']);
    }
    public function refund(string $paymentId, int $amountCents, string $idempotencyKey): array
    {
        return ['id' => 'fake-refund-' . substr(hash('sha256', $idempotencyKey), 0, 16),
                'payment_id' => $paymentId, 'amount' => $amountCents / 100,
                'status' => 'approved', 'fake' => true];
    }
}
function mp_gateway(?int $tenantId = null): MercadoPagoGateway
{
    // Real solo staging + ambiente test + credenciales TEST- del salón.
    // Cualquier otro caso sigue fake explícito y no sale a la red.
    if ($tenantId && function_exists('mp_gateway_for_tenant')
        && function_exists('mp_sandbox_eligibility')
        && mp_sandbox_eligibility($tenantId)['eligible']) {
        return mp_gateway_for_tenant($tenantId);
    }
    return new FakeMercadoPagoGateway();
}

function mp_external_reference(int $tenantId, string $kind, ?int $appointmentId, ?int $saleId): string
{
    return 'lashita:t' . $tenantId . ':' . $kind
        . ':a' . ($appointmentId ?: 0) . ':s' . ($saleId ?: 0)
        . ':' . bin2hex(random_bytes(6));
}
function mp_parse_external_reference(string $ref): ?array
{
    if (!preg_match('/^lashita:t(\d+):(deposit|final):a(\d+):s(\d+):[a-f0-9]+$/', $ref, $m)) return null;
    return ['tenant_id' => (int)$m[1], 'kind' => $m[2],
            'appointment_id' => (int)$m[3] ?: null, 'sale_id' => (int)$m[4] ?: null];
}

function mp_preference_payload(array $intent, array $tenant, string $title): array
{
    $base = integrations_base_url();
    return [
        'items' => [[
            'title' => $title,
            'quantity' => 1,
            'currency_id' => $intent['currency'] ?: 'ARS',
            'unit_price' => round(((int)$intent['amount_cents']) / 100, 2),
        ]],
        'external_reference' => $intent['external_reference'],
        'notification_url' => $base . '/webhooks/mercadopago?salon=' . urlencode((string)($tenant['slug'] ?? $tenant['id'])),
        'back_urls' => [
            'success' => $base . '/pago/retorno?estado=aprobado',
            'pending' => $base . '/pago/retorno?estado=pendiente',
            'failure' => $base . '/pago/retorno?estado=rechazado',
        ],
        'auto_return' => 'approved',
        'expires' => true,
        'expiration_date_from' => date('c'),
        'expiration_date_to' => date('c', strtotime($intent['expires_at'])),
        'metadata' => [
            'tenant_id' => (int)$intent['tenant_id'],
            'appointment_id' => $intent['appointment_id'] ? (int)$intent['appointment_id'] : null,
            'sale_id' => $intent['sale_id'] ? (int)$intent['sale_id'] : null,
            'kind' => $intent['kind'],
            'salon' => $tenant['name'],
        ],
    ];
}

// Crea (o devuelve) la intención de pago fake para seña o cobro final.
function mp_create_intent(int $tenantId, string $kind, ?int $appointmentId, ?int $saleId,
                          int $amountCents, ?int $userId = null, int $ttlMinutes = 120): array
{
    if (!in_array($kind, ['deposit', 'final'], true)) throw new DomainException('Tipo de pago inválido.');
    if ($amountCents <= 0) throw new DomainException('El importe debe ser mayor a cero.');
    $tenant = one('SELECT * FROM tenants WHERE id = ?', [$tenantId]);
    if (!$tenant) throw new DomainException('Salón inexistente.');
    if ($appointmentId) {
        $a = one('SELECT id FROM appointments WHERE id = ? AND tenant_id = ?', [$appointmentId, $tenantId]);
        if (!$a) throw new DomainException('Turno de otro salón o inexistente.');
    }
    if ($saleId) {
        $s = one('SELECT id FROM sales WHERE id = ? AND tenant_id = ?', [$saleId, $tenantId]);
        if (!$s) throw new DomainException('Venta de otro salón o inexistente.');
    }
    $idem = 'mp-' . $kind . '-t' . $tenantId . '-a' . ($appointmentId ?: 0)
        . '-s' . ($saleId ?: 0) . '-' . $amountCents;
    $existing = one('SELECT * FROM mp_payment_intents WHERE idempotency_key = ?', [$idem]);
    if ($existing && in_array($existing['status'], ['pending', 'approved'], true)
        && $existing['expires_at'] > now_str()) {
        return $existing;
    }
    if ($existing) $idem .= '-' . bin2hex(random_bytes(4));
    $ref = mp_external_reference($tenantId, $kind, $appointmentId, $saleId);
    $token = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', time() + max(5, $ttlMinutes) * 60);
    q('INSERT INTO mp_payment_intents
       (tenant_id,appointment_id,sale_id,kind,external_reference,amount_cents,currency,status,
        public_token_hash,idempotency_key,expires_at,created_by,created_at,updated_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $appointmentId, $saleId, $kind, $ref, $amountCents, 'ARS', 'pending',
         hash('sha256', $token), $idem, $expires, $userId, now_str(), now_str()]);
    $intent = one('SELECT * FROM mp_payment_intents WHERE id = ?', [last_id()]);
    $title = ($kind === 'deposit' ? 'Seña · ' : 'Cobro · ') . $tenant['name'];
    $payload = mp_preference_payload($intent, $tenant, $title);
    $gateway = mp_gateway($tenantId);
    $pref = $gateway->createPreference($payload);
    $isFake = $gateway instanceof FakeMercadoPagoGateway;
    $initPoint = $isFake ? integrations_base_url() . '/pago-fake/' . $token
        : (string)($pref['sandbox_init_point'] ?? $pref['init_point']);
    q('UPDATE mp_payment_intents SET preference_id = ?, init_point = ?, metadata_json = ?, updated_at = ? WHERE id = ?',
        [$pref['id'], $initPoint, json_encode(['preference_payload' => $payload, 'fake' => $isFake, 'sandbox' => !$isFake],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), now_str(), $intent['id']]);
    $intent = one('SELECT * FROM mp_payment_intents WHERE id = ?', [$intent['id']]);
    $intent['public_token'] = $token;
    audit($tenantId, $userId, $isFake ? 'mp_intent_created_fake' : 'mp_intent_created_sandbox', 'mp_payment_intent', (int)$intent['id'],
        ['kind' => $kind, 'amount_cents' => $amountCents, 'fake' => $isFake ? 1 : 0]);
    return $intent;
}

function mp_payment_payload_from_intent(array $intent, string $status, ?int $amountCents = null,
                                        ?string $currency = null, ?int $tenantOverride = null): array
{
    $ref = $intent['external_reference'];
    if ($tenantOverride !== null) {
        $ref = preg_replace('/^lashita:t\d+:/', 'lashita:t' . $tenantOverride . ':', $ref);
    }
    return [
        'id' => $intent['payment_id'] ?: ('fake-pay-' . $intent['id']),
        'status' => $status,
        'external_reference' => $ref,
        'transaction_amount' => ($amountCents ?? (int)$intent['amount_cents']) / 100,
        'currency_id' => $currency ?: ($intent['currency'] ?: 'ARS'),
        'preference_id' => $intent['preference_id'],
        'fake' => true,
    ];
}

// Firma oficial: manifest id:{data.id};request-id:{x-request-id};ts:{ts};
// HMAC-SHA256 con la clave secreta del webhook. En fake, secreto de staging.
function mp_webhook_secret(?int $tenantId = null): string
{
    if ($tenantId) {
        $row = one('SELECT webhook_secret_enc FROM mp_connections WHERE tenant_id = ?', [$tenantId]);
        $own = integration_decrypt($row['webhook_secret_enc'] ?? null);
        if ($own) return $own;
    }
    $secret = (string)(config()['mp_webhook_secret'] ?? '');
    if ($secret !== '') return $secret;
    if (integrations_mode() === 'fake') return 'fake-webhook-secret-staging';
    throw new DomainException('Falta el secreto de webhook de MercadoPago.');
}
function mp_webhook_tenant_id(array $payload, string $dataId, array $query = []): ?int
{
    if (!empty($query['salon'])) {
        $t = one('SELECT id FROM tenants WHERE slug = ?', [(string)$query['salon']]);
        if ($t) return (int)$t['id'];
    }
    $ref = (string)($payload['payment']['external_reference'] ?? '');
    $parsed = $ref !== '' ? mp_parse_external_reference($ref) : null;
    if ($parsed) return $parsed['tenant_id'];
    if ($dataId !== '') {
        $intent = one('SELECT tenant_id FROM mp_payment_intents WHERE payment_id = ?', [$dataId]);
        if ($intent) return (int)$intent['tenant_id'];
    }
    return null;
}
function mp_sign_webhook(string $dataId, string $requestId, int $ts, ?int $tenantId = null): string
{
    $manifest = 'id:' . $dataId . ';request-id:' . $requestId . ';ts:' . $ts . ';';
    return 'ts=' . $ts . ',v1=' . hash_hmac('sha256', $manifest, mp_webhook_secret($tenantId));
}
function mp_verify_webhook_signature(?string $signature, ?string $requestId, string $dataId, ?int $tenantId = null): bool
{
    if (!$signature || !$requestId || $dataId === '') return false;
    $parts = [];
    foreach (explode(',', $signature) as $piece) {
        [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
        $parts[$k] = $v;
    }
    if (empty($parts['ts']) || empty($parts['v1'])) return false;
    if (abs(time() - (int)$parts['ts']) > 900) return false;
    $manifest = 'id:' . $dataId . ';request-id:' . $requestId . ';ts:' . $parts['ts'] . ';';
    $expected = hash_hmac('sha256', $manifest, mp_webhook_secret($tenantId));
    return hash_equals($expected, $parts['v1']);
}

function mp_apply_payment(array $payment): array
{
    $ref = (string)($payment['external_reference'] ?? '');
    $parsed = mp_parse_external_reference($ref);
    if (!$parsed) throw new DomainException('external_reference inválida.');
    $intent = one('SELECT * FROM mp_payment_intents WHERE external_reference = ?', [$ref]);
    if (!$intent) {
        // Referencia bien formada pero de otro tenant/intención: no se aplica.
        throw new DomainException('Intención de pago inexistente para esta referencia.');
    }
    if ((int)$intent['tenant_id'] !== $parsed['tenant_id']) {
        throw new DomainException('Tenant de la referencia no coincide con la intención.');
    }
    $amount = (int)round(((float)($payment['transaction_amount'] ?? 0)) * 100);
    $currency = (string)($payment['currency_id'] ?? '');
    $isRefundStatus = in_array((string)($payment['status'] ?? ''), ['refunded', 'charged_back'], true);
    $amountOk = $isRefundStatus
        ? ($amount > 0 && $amount <= (int)$intent['amount_cents'])
        : $amount === (int)$intent['amount_cents'];
    if (!$amountOk || $currency !== (string)$intent['currency']) {
        integration_task((int)$intent['tenant_id'], 'mp_amount_mismatch',
            'MercadoPago: importe no coincide',
            'Llegó un aviso por ' . money($amount) . ' ' . $currency
            . ' y el turno esperaba ' . money((int)$intent['amount_cents']) . ' ARS. Revisar antes de confirmar.',
            'mp-mismatch-' . $intent['id'] . '-' . ($payment['id'] ?? ''),
            $intent['appointment_id'] ? (int)$intent['appointment_id'] : null, null,
            $intent['sale_id'] ? (int)$intent['sale_id'] : null);
        throw new DomainException('Importe o moneda no coinciden con el turno.');
    }
    $status = (string)($payment['status'] ?? 'pending');
    $allowed = ['approved', 'pending', 'in_process', 'rejected', 'cancelled', 'expired',
                'refunded', 'charged_back'];
    if (!in_array($status, $allowed, true)) $status = 'pending';
    if ($status === 'in_process') $status = 'pending';
    if ($status === 'cancelled') $status = 'expired';

    return tx(function () use ($intent, $payment, $status, $amount) {
        $fresh = lock_row('SELECT * FROM mp_payment_intents WHERE id = ?', [$intent['id']]);
        $paymentId = (string)($payment['id'] ?? $fresh['payment_id'] ?? '');
        if ($fresh['status'] === 'approved' && $status === 'approved') {
            return ['intent' => $fresh, 'duplicate' => true];
        }
        q('UPDATE mp_payment_intents SET status = ?, payment_id = COALESCE(NULLIF(?, \'\'), payment_id),
           updated_at = ?, resolved_at = CASE WHEN ? IN (\'approved\',\'rejected\',\'expired\',\'refunded\',\'charged_back\')
           THEN ? ELSE resolved_at END WHERE id = ?',
            [$status, $paymentId, now_str(), $status, now_str(), $fresh['id']]);
        $fresh = one('SELECT * FROM mp_payment_intents WHERE id = ?', [$fresh['id']]);

        if ($status === 'approved' && $fresh['kind'] === 'deposit' && $fresh['appointment_id']) {
            $a = lock_row('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
                [$fresh['appointment_id'], $fresh['tenant_id']]);
            if ($a && $a['status'] === 'pending_deposit') {
                $paidTotal = min((int)$a['deposit_cents'], (int)$a['deposit_paid_cents'] + $amount);
                q("UPDATE appointments SET deposit_paid_cents = ?, status = 'confirmed' WHERE id = ?",
                    [$paidTotal, $a['id']]);
                audit((int)$fresh['tenant_id'], null, 'mp_deposit_approved', 'appointment', (int)$a['id'],
                    ['amount_cents' => $amount, 'fake' => integrations_mode() === 'fake' ? 1 : 0]);
                wa_enqueue_for_appointment((int)$a['id'], 'confirmacion_turno', [
                    'fecha' => fmt_dt($a['starts_at']),
                ], 'wa-confirm-appt-' . $a['id']);
            }
        }
        if ($status === 'approved' && $fresh['kind'] === 'final' && $fresh['sale_id']) {
            $sale = one('SELECT * FROM sales WHERE id = ? AND tenant_id = ?',
                [$fresh['sale_id'], $fresh['tenant_id']]);
            if ($sale && $sale['status'] !== 'void') {
                register_sale_payment($sale, 'mercadopago', $amount,
                    'mp-approved-' . $fresh['id'], null, $paymentId);
                q("UPDATE payment_links SET status = 'approved', resolved_at = ?
                   WHERE sale_id = ? AND status = 'waiting'", [now_str(), $sale['id']]);
                if (function_exists('notify')) {
                    foreach (['reception', 'owner'] as $role) {
                        notify((int)$fresh['tenant_id'], null, $role, null, 'payment_approved',
                            'Pago MercadoPago aprobado', money($amount) . ' acreditado al salón.',
                            (int)$sale['id'], $sale['appointment_id'] ? (int)$sale['appointment_id'] : null);
                    }
                    $empUser = one("SELECT id FROM users WHERE tenant_id = ? AND professional_id = ?
                                    AND role = 'employee' AND active = 1",
                        [$fresh['tenant_id'], $sale['professional_id']]);
                    if ($empUser) {
                        notify((int)$fresh['tenant_id'], (int)$empUser['id'], null,
                            (int)$sale['professional_id'], 'payment_approved',
                            'Pago aprobado', 'La clienta pagó ' . money($amount) . '. Turno cerrado.',
                            (int)$sale['id'], $sale['appointment_id'] ? (int)$sale['appointment_id'] : null);
                    }
                }
            }
        }
        if (in_array($status, ['refunded', 'charged_back'], true)) {
            mp_apply_refund_locked($fresh, $amount, $status === 'charged_back' ? 'Contracargo' : 'Devolución');
        }
        if (in_array($status, ['rejected', 'expired'], true)) {
            integration_task((int)$fresh['tenant_id'], 'mp_payment_' . $status,
                'MercadoPago: pago ' . ($status === 'rejected' ? 'rechazado' : 'vencido'),
                'El link de ' . money($amount) . ' no se acreditó. Coordinar otro medio con la clienta.',
                'mp-' . $status . '-' . $fresh['id'],
                $fresh['appointment_id'] ? (int)$fresh['appointment_id'] : null, null,
                $fresh['sale_id'] ? (int)$fresh['sale_id'] : null);
        }
        return ['intent' => $fresh, 'duplicate' => false];
    });
}

// Reversa de devolución/contracargo. Debe llamarse dentro de tx().
function mp_apply_refund_locked(array $intent, int $amount, string $reason): void
{
    $already = (int)$intent['refunded_cents'];
    $delta = max(0, min($amount, (int)$intent['amount_cents']) - $already);
    if ($delta <= 0) return;
    q('UPDATE mp_payment_intents SET refunded_cents = refunded_cents + ?, updated_at = ? WHERE id = ?',
        [$delta, now_str(), $intent['id']]);
    $idem = 'mp-refund-' . $intent['id'] . '-' . ($already + $delta);
    $exists = one('SELECT id FROM mp_refunds WHERE idempotency_key = ?', [$idem]);
    if (!$exists) {
        q('INSERT INTO mp_refunds (tenant_id,intent_id,amount_cents,status,reason,external_ref,idempotency_key,created_at,resolved_at)
           VALUES (?,?,?,?,?,?,?,?,?)',
            [$intent['tenant_id'], $intent['id'], $delta, 'approved', $reason,
             $intent['payment_id'], $idem, now_str(), now_str()]);
    }
    if ($intent['kind'] === 'deposit' && $intent['appointment_id']) {
        q('UPDATE appointments SET deposit_paid_cents = CASE WHEN deposit_paid_cents - ? < 0 THEN 0 ELSE deposit_paid_cents - ? END
           WHERE id = ? AND tenant_id = ?',
            [$delta, $delta, $intent['appointment_id'], $intent['tenant_id']]);
    }
    if ($intent['kind'] === 'final' && $intent['sale_id']) {
        $pay = one("SELECT * FROM sale_payments WHERE sale_id = ? AND method = 'mercadopago'
                    AND status = 'approved' ORDER BY id DESC LIMIT 1", [$intent['sale_id']]);
        if ($pay) {
            $refundAmount = min($delta, (int)$pay['amount_cents']);
            add_cash_movement((int)$intent['tenant_id'], date('Y-m-d'), 'out', 'mp_refund',
                'mercadopago', $refundAmount, 'Devolución MercadoPago', $reason,
                null, null, 'cash-mp-refund-' . $intent['id'] . '-' . ($already + $delta), null);
            if ($refundAmount >= (int)$pay['amount_cents']) {
                q("UPDATE sale_payments SET status = 'refunded' WHERE id = ?", [$pay['id']]);
            } else {
                q('UPDATE sale_payments SET amount_cents = amount_cents - ? WHERE id = ?',
                    [$refundAmount, $pay['id']]);
            }
            $sale = refresh_sale_totals((int)$intent['sale_id']);
            sync_sale_commission($sale, (int)$pay['id'], null);
        }
    }
    audit((int)$intent['tenant_id'], null, 'mp_refund_applied', 'mp_payment_intent', (int)$intent['id'],
        ['amount_cents' => $delta, 'reason' => $reason]);
}

function mp_request_refund(array $user, int $intentId, int $amountCents, string $reason): array
{
    require_role($user, ['owner']);
    $intent = one('SELECT * FROM mp_payment_intents WHERE id = ? AND tenant_id = ?',
        [$intentId, $user['tenant_id']]);
    if (!$intent) forbid();
    if ($intent['status'] !== 'approved') throw new DomainException('Solo se devuelve un pago aprobado.');
    $remaining = (int)$intent['amount_cents'] - (int)$intent['refunded_cents'];
    if ($amountCents <= 0 || $amountCents > $remaining) throw new DomainException('Importe de devolución inválido.');
    $idem = 'mp-refund-req-' . $intentId . '-' . $amountCents . '-' . bin2hex(random_bytes(4));
    $gateway = mp_gateway((int)$intent['tenant_id']);
    $res = $gateway->refund((string)($intent['payment_id'] ?: 'fake-pay-' . $intentId), $amountCents, $idem);
    if ($gateway instanceof FakeMercadoPagoGateway) {
        // En fake se aplica al instante; en sandbox real manda el webhook.
        $payment = mp_payment_payload_from_intent($intent, 'refunded',
            (int)$intent['refunded_cents'] + $amountCents);
        $payment['id'] = $intent['payment_id'] ?: ('fake-pay-' . $intentId);
        mp_apply_payment($payment);
    }
    audit((int)$user['tenant_id'], (int)$user['id'], 'mp_refund_requested', 'mp_payment_intent', $intentId,
        ['amount_cents' => $amountCents, 'reason' => $reason, 'gateway_ref' => $res['id']]);
    return one('SELECT * FROM mp_payment_intents WHERE id = ?', [$intentId]);
}

// Webhook MP: valida firma, deduplica por evento y aplica. Nunca confía en el
// redirect del navegador: el estado sale del pago consultado/aplicado acá.
function mp_handle_webhook(array $headers, array $query, string $rawBody): array
{
    $payload = json_decode($rawBody, true) ?: [];
    $dataId = (string)($query['data.id'] ?? $payload['data']['id'] ?? '');
    $requestId = (string)($headers['x-request-id'] ?? '');
    $signature = (string)($headers['x-signature'] ?? '');
    $valid = mp_verify_webhook_signature($signature, $requestId, $dataId, mp_webhook_tenant_id($payload, $dataId, $query));
    $eventId = (string)($payload['id'] ?? ($requestId ?: hash('sha256', $rawBody)));
    $topic = (string)($payload['type'] ?? $payload['topic'] ?? 'payment');
    $existing = one('SELECT * FROM mp_webhook_events WHERE provider_event_id = ?', [$eventId]);
    if ($existing && $existing['status'] === 'processed') {
        return ['status' => 200, 'duplicate' => true];
    }
    if (!$existing) {
        q('INSERT INTO mp_webhook_events
           (provider_event_id,topic,resource_id,request_id,signature_valid,status,payload_hash,payload_json,attempts,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$eventId, $topic, $dataId, $requestId, $valid ? 1 : 0, 'received',
             hash('sha256', $rawBody), json_encode(integration_redact($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
             0, now_str()]);
        $existing = one('SELECT * FROM mp_webhook_events WHERE id = ?', [last_id()]);
    }
    q('UPDATE mp_webhook_events SET attempts = attempts + 1 WHERE id = ?', [$existing['id']]);
    if (!$valid) {
        q("UPDATE mp_webhook_events SET status = 'rejected', last_error = 'firma inválida' WHERE id = ?",
            [$existing['id']]);
        return ['status' => 401, 'error' => 'bad_signature'];
    }
    try {
        // En real: GET /v1/payments/{data.id} con token del salón. En fake el
        // payload trae el pago simulado completo.
        $payment = $payload['payment'] ?? null;
        if (!$payment) {
            $intent = one('SELECT * FROM mp_payment_intents WHERE payment_id = ?', [$dataId]);
            $tenantForGateway = $intent ? (int)$intent['tenant_id']
                : mp_webhook_tenant_id($payload, $dataId, $query);
            if (!$intent && !$tenantForGateway) throw new DomainException('Pago desconocido.');
            // Sandbox real: consultar el pago con el token TEST- del salón.
            // Fake: payload simulado completo o intención conocida.
            $payment = mp_gateway($tenantForGateway)->fetchPayment($dataId);
        }
        $result = mp_apply_payment($payment);
        q("UPDATE mp_webhook_events SET status = 'processed', tenant_id = ?, processed_at = ?, last_error = NULL WHERE id = ?",
            [$result['intent']['tenant_id'], now_str(), $existing['id']]);
        return ['status' => 200, 'duplicate' => $result['duplicate']];
    } catch (Throwable $ex) {
        q("UPDATE mp_webhook_events SET status = 'failed', last_error = ? WHERE id = ?",
            [substr($ex->getMessage(), 0, 250), $existing['id']]);
        return ['status' => 422, 'error' => $ex->getMessage()];
    }
}

function mp_reconcile(int $tenantId): array
{
    $issues = [];
    foreach (all("SELECT * FROM mp_payment_intents WHERE tenant_id = ? AND status = 'approved'", [$tenantId]) as $i) {
        if ($i['kind'] === 'deposit' && $i['appointment_id']) {
            $a = one('SELECT deposit_paid_cents FROM appointments WHERE id = ? AND tenant_id = ?',
                [$i['appointment_id'], $tenantId]);
            $expected = (int)$i['amount_cents'] - (int)$i['refunded_cents'];
            if (!$a || (int)$a['deposit_paid_cents'] < $expected) {
                $issues[] = ['intent_id' => (int)$i['id'], 'issue' => 'seña aprobada no reflejada en turno'];
            }
        }
        if ($i['kind'] === 'final' && $i['sale_id']) {
            $paid = one("SELECT COALESCE(SUM(amount_cents),0) AS total FROM sale_payments
                         WHERE sale_id = ? AND method = 'mercadopago' AND status = 'approved'",
                [$i['sale_id']]);
            $expected = (int)$i['amount_cents'] - (int)$i['refunded_cents'];
            if ((int)$paid['total'] !== $expected) {
                $issues[] = ['intent_id' => (int)$i['id'], 'issue' => 'cobro final no concilia con caja',
                             'expected_cents' => $expected, 'found_cents' => (int)$paid['total']];
            }
        }
    }
    return ['tenant_id' => $tenantId, 'issues' => $issues, 'ok' => $issues === []];
}

// ============================ WhatsApp ============================

function wa_templates_seed(): array
{
    // Plantillas utility en español. {{1}} siempre identifica al salón porque
    // el número es central de Hostintiva.
    return [
        ['confirmacion_turno', 'Hola {{2}}, soy {{1}}. Tu turno quedó confirmado para el {{3}} con {{4}}. Si necesitás cambiarlo, respondé a este mensaje.'],
        ['recordatorio_24h', 'Hola {{2}}, soy {{1}}. Te recuerdo tu turno de mañana {{3}} con {{4}}. Si no podés venir, avisanos para liberar el hueco.'],
        ['recordatorio_2h', 'Hola {{2}}, soy {{1}}. Tu turno es hoy {{3}} con {{4}}. Te esperamos.'],
        ['cancelacion_reprogramacion', 'Hola {{2}}, soy {{1}}. Tu turno del {{3}} fue cancelado/reprogramado. {{4}}'],
        ['lista_espera', 'Hola {{2}}, soy {{1}}. Se liberó un hueco el {{3}} con {{4}}. Tenés 30 minutos para aceptarlo desde tu link.'],
        ['link_cobro', 'Hola {{2}}, soy {{1}}. Acá está tu link de cobro por {{3}}: {{4}}'],
        ['seguimiento_48h', 'Hola {{2}}, soy {{1}}. ¿Cómo quedó tu servicio? Si algo no está bien, contanos dentro de la garantía.'],
        ['mantenimiento_turno', 'Hola {{2}}, soy {{1}}. Ya se cumple el tiempo de mantenimiento de tu servicio. ¿Querés reservar tu próximo turno? Respondé a este mensaje y te ayudamos a agendarlo.'],
        ['baja_confirmacion', 'Hola {{2}}, soy {{1}}. Listo, no te mandamos más mensajes automáticos. Si querés volver, escribinos.'],
        ['promocion', 'Hola {{2}}, soy {{1}}. Tenemos una promo para vos: {{3}}. Si no querés más promos, respondé BAJA.', 'marketing'],
    ];
}
function wa_ensure_templates(): void
{
    foreach (wa_templates_seed() as $seed) {
        [$name, $body] = $seed; $category = $seed[2] ?? 'utility';
        $exists = one('SELECT id FROM wa_templates WHERE name = ? AND version = 1 AND language = ?',
            [$name, 'es_AR']);
        if (!$exists) {
            q('INSERT INTO wa_templates (name,version,language,category,body,variables_json,status,created_at,updated_at)
               VALUES (?,1,?,?,?,?,?,?,?)',
                [$name, 'es_AR', $category, $body,
                 json_encode(['salon', 'clienta', 'detalle', 'extra']),
                 integrations_mode() === 'fake' ? 'fake_approved' : 'draft', now_str(), now_str()]);
        }
    }
}
function wa_settings(int $tenantId): array
{
    $row = one('SELECT * FROM wa_settings WHERE tenant_id = ?', [$tenantId]);
    if (!$row) {
        q('INSERT INTO wa_settings (tenant_id,status,sender_label,monthly_quota,created_at,updated_at)
           VALUES (?,?,?,?,?,?)', [$tenantId, 'disconnected', 'Hostintiva', 1000, now_str(), now_str()]);
        $row = one('SELECT * FROM wa_settings WHERE tenant_id = ?', [$tenantId]);
    }
    return $row;
}
function wa_normalize_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
    if (!str_starts_with($digits, '54') && strlen($digits) >= 10) $digits = '54' . $digits;
    return '+' . $digits;
}
function wa_mask_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    return strlen($digits) > 4 ? '•••' . substr($digits, -4) : '•••';
}
function wa_contact(int $tenantId, ?int $clientId, string $phone): array
{
    $e164 = wa_normalize_phone($phone);
    $row = one('SELECT * FROM wa_contacts WHERE tenant_id = ? AND phone_e164 = ?', [$tenantId, $e164]);
    if (!$row) {
        q('INSERT INTO wa_contacts (tenant_id,client_id,phone_e164,opt_in_status,created_at,updated_at)
           VALUES (?,?,?,?,?,?)', [$tenantId, $clientId, $e164, 'unknown', now_str(), now_str()]);
        $row = one('SELECT * FROM wa_contacts WHERE id = ?', [last_id()]);
    } elseif ($clientId && empty($row['client_id'])) {
        q('UPDATE wa_contacts SET client_id = ?, updated_at = ? WHERE id = ?', [$clientId, now_str(), $row['id']]);
        $row['client_id'] = $clientId;
    }
    return $row;
}
// Categorías de consentimiento WhatsApp: cada una con su propio opt-in.
// transactional = confirmación/recordatorios/cancelación/lista de espera/cobro
// care          = seguimiento 48 h y mantenimiento
// marketing     = promociones
function wa_consent_category(?string $templateName, string $messageType = 'template'): string
{
    if ($messageType === 'text') return 'transactional';
    return match ($templateName) {
        'seguimiento_48h', 'mantenimiento_turno' => 'care',
        'promocion', 'promo', 'oferta_comercial' => 'marketing',
        default => str_starts_with((string)$templateName, 'promo') ? 'marketing' : 'transactional',
    };
}
function wa_consent_column(string $category): string
{
    return match ($category) {
        'care' => 'opt_in_care',
        'marketing' => 'opt_in_marketing',
        default => 'opt_in_transactional',
    };
}
function wa_contact_consent(array $contact, string $category): string
{
    if (($contact['opt_in_status'] ?? '') === 'opted_out') return 'opted_out';
    return (string)($contact[wa_consent_column($category)] ?? 'unknown');
}
// Opt-in granular: $categories lista las categorías aceptadas. El opt-in
// genérico histórico (wa_set_opt_in true) solo habilita transaccionales.
function wa_set_opt_ins(int $tenantId, ?int $clientId, string $phone, array $categories, string $source): array
{
    $contact = wa_contact($tenantId, $clientId, $phone);
    $categories = array_values(array_intersect($categories, ['transactional', 'care', 'marketing']));
    if (!$categories) return $contact;
    $sets = ["opt_in_status = 'opted_in'", 'opt_in_at = ?', 'opt_in_source = ?', 'opt_out_at = NULL', 'updated_at = ?'];
    $params = [now_str(), $source, now_str()];
    foreach ($categories as $cat) $sets[] = wa_consent_column($cat) . " = 'opted_in'";
    $params[] = $contact['id'];
    q('UPDATE wa_contacts SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    audit($tenantId, null, 'wa_opt_in', 'wa_contact', (int)$contact['id'],
        ['source' => $source, 'categories' => $categories]);
    return one('SELECT * FROM wa_contacts WHERE id = ?', [$contact['id']]);
}
function wa_set_opt_in(int $tenantId, ?int $clientId, string $phone, bool $optIn, string $source): array
{
    if ($optIn) return wa_set_opt_ins($tenantId, $clientId, $phone, ['transactional'], $source);
    $contact = wa_contact($tenantId, $clientId, $phone);
    q("UPDATE wa_contacts SET opt_in_status = 'opted_out', opt_in_transactional = 'opted_out',
       opt_in_care = 'opted_out', opt_in_marketing = 'opted_out',
       opt_out_at = ?, updated_at = ? WHERE id = ?",
        [now_str(), now_str(), $contact['id']]);
    q("UPDATE wa_outbox SET status = 'cancelled', last_error = 'opt-out' WHERE tenant_id = ? AND to_phone = ?
       AND status = 'queued'", [$tenantId, $contact['phone_e164']]);
    audit($tenantId, null, 'wa_opt_out', 'wa_contact', (int)$contact['id'],
        ['source' => $source]);
    return one('SELECT * FROM wa_contacts WHERE id = ?', [$contact['id']]);
}
function wa_window_open(array $contact): bool
{
    return !empty($contact['last_inbound_at'])
        && strtotime($contact['last_inbound_at']) > time() - 24 * 3600;
}
function wa_render_template(array $template, array $vars): string
{
    $body = $template['body'];
    foreach (array_values($vars) as $i => $value) {
        $body = str_replace('{{' . ($i + 1) . '}}', (string)$value, $body);
    }
    return preg_replace('/\{\{\d+\}\}/', '—', $body);
}
function wa_quota_used(int $tenantId): int
{
    $r = one("SELECT COUNT(*) AS c FROM wa_outbox WHERE tenant_id = ?
              AND status IN ('queued','sent','delivered','read')
              AND created_at >= ?", [$tenantId, date('Y-m-01 00:00:00')]);
    return (int)($r['c'] ?? 0);
}

// Encola un mensaje. Nunca envía directo: el worker fake/real procesa outbox.
function wa_enqueue(int $tenantId, ?int $clientId, string $phone, string $templateName,
                    array $vars, string $dedupe, ?int $appointmentId = null,
                    string $messageType = 'template', ?string $freeText = null,
                    ?string $scheduledAt = null): array
{
    wa_ensure_templates();
    wa_settings($tenantId);
    $existing = one('SELECT * FROM wa_outbox WHERE dedupe_key = ?', [$dedupe]);
    if ($existing) return $existing;
    $tenant = one('SELECT * FROM tenants WHERE id = ?', [$tenantId]);
    $contact = wa_contact($tenantId, $clientId, $phone);
    $template = one("SELECT * FROM wa_templates WHERE name = ? AND language = 'es_AR'
                     ORDER BY version DESC LIMIT 1", [$templateName]);
    if ($messageType === 'template' && !$template) throw new DomainException('Plantilla WhatsApp inexistente.');
    $clientName = $vars['clienta'] ?? 'clienta';
    $ordered = [
        $tenant['name'] ?? 'Hostintiva',
        $clientName,
        $vars['detalle'] ?? ($vars['fecha'] ?? ''),
        $vars['extra'] ?? ($vars['profesional'] ?? ''),
    ];
    $body = $messageType === 'text'
        ? (($tenant['name'] ?? 'Hostintiva') . ': ' . ($freeText ?? ''))
        : wa_render_template($template, $ordered);
    $status = 'queued';
    $error = null;
    $consentCategory = wa_consent_category($messageType === 'template' ? $templateName : null, $messageType);
    $consent = wa_contact_consent($contact, $consentCategory);
    if ($consent === 'opted_out') {
        $status = 'cancelled'; $error = 'opt-out';
    } elseif ($consent !== 'opted_in') {
        $status = 'failed'; $error = 'sin consentimiento WhatsApp (' . $consentCategory . ')';
    } elseif ($messageType === 'text' && !wa_window_open($contact)) {
        $status = 'failed'; $error = 'fuera de ventana 24h: requiere plantilla';
    } elseif (wa_quota_used($tenantId) >= (int)wa_settings($tenantId)['monthly_quota']) {
        $status = 'failed'; $error = 'cupo mensual WhatsApp alcanzado';
    }
    $when = $scheduledAt ?: now_str();
    q('INSERT INTO wa_outbox
       (tenant_id,client_id,appointment_id,template_name,template_version,message_type,to_phone,
        body_rendered,variables_json,status,dedupe_key,scheduled_at,next_attempt_at,last_error,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $clientId, $appointmentId,
         $messageType === 'template' ? $templateName : null,
         $template ? (int)$template['version'] : null,
         $messageType, $contact['phone_e164'], $body,
         json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $status, $dedupe,
         $when, $when, $error, now_str()]);
    $row = one('SELECT * FROM wa_outbox WHERE id = ?', [last_id()]);
    if ($status === 'failed') {
        $taskId = integration_task($tenantId, 'wa_failed', 'WhatsApp no salió: resolver manual',
            $error . '. Mensaje para ' . wa_mask_phone($contact['phone_e164']) . ': ' . $body,
            'wa-manual-' . $dedupe, $appointmentId, $clientId);
        q('UPDATE wa_outbox SET manual_task_id = ? WHERE id = ?', [$taskId, $row['id']]);
        $row['manual_task_id'] = $taskId;
    }
    return $row;
}
function wa_enqueue_for_appointment(int $appointmentId, string $template, array $vars, string $dedupe): ?array
{
    $a = one('SELECT a.*, c.name AS client_name, c.phone AS client_phone, p.name AS professional_name
              FROM appointments a JOIN clients c ON c.id = a.client_id
              JOIN professionals p ON p.id = a.professional_id WHERE a.id = ?', [$appointmentId]);
    if (!$a || empty($a['client_phone'])) return null;
    $vars += ['clienta' => $a['client_name'], 'detalle' => fmt_dt($a['starts_at']),
              'extra' => $a['professional_name']];
    try {
        return wa_enqueue((int)$a['tenant_id'], (int)$a['client_id'], $a['client_phone'],
            $template, $vars, $dedupe, $appointmentId);
    } catch (Throwable $ex) {
        error_log('WA enqueue: ' . $ex->getMessage());
        return null;
    }
}

interface WhatsAppGateway
{
    public function send(array $outbox): array;
}
final class FakeWhatsAppGateway implements WhatsAppGateway
{
    public function send(array $outbox): array
    {
        // Falla transitoria determinística para probar reintentos en tests.
        if (str_contains((string)$outbox['to_phone'], '9999')
            && (int)$outbox['attempts'] < 1) {
            throw new RuntimeException('fake: error transitorio de red');
        }
        if (str_contains((string)$outbox['body_rendered'], '[fake-falla-siempre]')) {
            throw new RuntimeException('fake: rechazo permanente simulado');
        }
        return ['id' => 'wamid.fake.' . $outbox['id'] . '.' . ((int)$outbox['attempts'] + 1),
                'status' => 'sent', 'fake' => true];
    }
}
function wa_gateway(): WhatsAppGateway { return new FakeWhatsAppGateway(); }

function wa_process_outbox(int $limit = 50): array
{
    $result = ['sent' => 0, 'retried' => 0, 'failed' => 0, 'skipped' => 0];
    $rows = all("SELECT * FROM wa_outbox WHERE status = 'queued' AND next_attempt_at <= ?
                 ORDER BY next_attempt_at, id LIMIT " . max(1, $limit), [now_str()]);
    foreach ($rows as $row) {
        $contact = one('SELECT * FROM wa_contacts WHERE tenant_id = ? AND phone_e164 = ?',
            [$row['tenant_id'], $row['to_phone']]);
        if ($contact && wa_contact_consent($contact,
                wa_consent_category($row['template_name'], $row['message_type'])) !== 'opted_in') {
            q("UPDATE wa_outbox SET status = 'cancelled', last_error = 'opt-out' WHERE id = ?", [$row['id']]);
            $result['skipped']++;
            continue;
        }
        try {
            $res = wa_gateway()->send($row);
            q("UPDATE wa_outbox SET status = 'sent', provider_message_id = ?, attempts = attempts + 1,
               sent_at = ?, last_error = NULL WHERE id = ? AND status = 'queued'",
                [$res['id'], now_str(), $row['id']]);
            $result['sent']++;
        } catch (Throwable $ex) {
            $attempts = (int)$row['attempts'] + 1;
            if ($attempts >= (int)$row['max_attempts']) {
                q("UPDATE wa_outbox SET status = 'failed', attempts = ?, failed_at = ?, last_error = ? WHERE id = ?",
                    [$attempts, now_str(), substr($ex->getMessage(), 0, 250), $row['id']]);
                $taskId = integration_task((int)$row['tenant_id'], 'wa_failed',
                    'WhatsApp no salió: resolver manual',
                    $ex->getMessage() . '. Mensaje para ' . wa_mask_phone($row['to_phone'])
                    . ': ' . $row['body_rendered'],
                    'wa-manual-' . $row['dedupe_key'],
                    $row['appointment_id'] ? (int)$row['appointment_id'] : null,
                    $row['client_id'] ? (int)$row['client_id'] : null);
                q('UPDATE wa_outbox SET manual_task_id = ? WHERE id = ?', [$taskId, $row['id']]);
                $result['failed']++;
            } else {
                $backoff = [60, 300, 1800][$attempts - 1] ?? 1800;
                q("UPDATE wa_outbox SET attempts = ?, next_attempt_at = ?, last_error = ? WHERE id = ?",
                    [$attempts, date('Y-m-d H:i:s', time() + $backoff),
                     substr($ex->getMessage(), 0, 250), $row['id']]);
                $result['retried']++;
            }
        }
    }
    return $result;
}

function wa_verify_signature(?string $header, string $rawBody): bool
{
    $secret = (string)(config()['wa_app_secret'] ?? '');
    if ($secret === '' && integrations_mode() === 'fake') $secret = 'fake-wa-app-secret-staging';
    if (!$header || $secret === '') return false;
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    return hash_equals($expected, $header);
}
function wa_sign_payload(string $rawBody): string
{
    $secret = (string)(config()['wa_app_secret'] ?? '');
    if ($secret === '' && integrations_mode() === 'fake') $secret = 'fake-wa-app-secret-staging';
    return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
}

// Webhook Cloud API: estados sent/delivered/read/failed e inbound STOP/BAJA.
// Forma entry[].changes[].value.{statuses,messages} según doc de Meta.
function wa_handle_webhook(array $headers, string $rawBody): array
{
    $payload = json_decode($rawBody, true) ?: [];
    $valid = wa_verify_signature($headers['x-hub-signature-256'] ?? null, $rawBody);
    $eventId = (string)($payload['entry'][0]['id'] ?? '') . ':'
        . hash('sha256', $rawBody);
    $existing = one('SELECT * FROM wa_webhook_events WHERE provider_event_id = ?', [$eventId]);
    if ($existing && $existing['status'] === 'processed') return ['status' => 200, 'duplicate' => true];
    if (!$existing) {
        q('INSERT INTO wa_webhook_events (provider_event_id,event_type,signature_valid,status,payload_hash,payload_json,created_at)
           VALUES (?,?,?,?,?,?,?)',
            [$eventId, 'messages', $valid ? 1 : 0, 'received', hash('sha256', $rawBody),
             json_encode(integration_redact($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), now_str()]);
        $existing = one('SELECT * FROM wa_webhook_events WHERE id = ?', [last_id()]);
    }
    if (!$valid) {
        q("UPDATE wa_webhook_events SET status = 'rejected' WHERE id = ?", [$existing['id']]);
        return ['status' => 401, 'error' => 'bad_signature'];
    }
    $tenantId = null;
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            $value = $change['value'] ?? [];
            foreach ($value['statuses'] ?? [] as $st) {
                $out = one('SELECT * FROM wa_outbox WHERE provider_message_id = ?', [$st['id'] ?? '']);
                if (!$out) continue;
                $tenantId = (int)$out['tenant_id'];
                $status = (string)($st['status'] ?? '');
                if (in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
                    $col = $status . '_at';
                    if ($status === 'sent') $col = 'sent_at';
                    q("UPDATE wa_outbox SET status = ?, $col = COALESCE($col, ?) WHERE id = ?",
                        [$status, now_str(), $out['id']]);
                    if ($status === 'failed') {
                        integration_task($tenantId, 'wa_failed', 'WhatsApp falló: resolver manual',
                            'Meta reportó failed para ' . wa_mask_phone($out['to_phone']) . '.',
                            'wa-manual-' . $out['dedupe_key'],
                            $out['appointment_id'] ? (int)$out['appointment_id'] : null,
                            $out['client_id'] ? (int)$out['client_id'] : null);
                    }
                }
            }
            foreach ($value['messages'] ?? [] as $msg) {
                $phone = wa_normalize_phone((string)($msg['from'] ?? ''));
                $body = (string)($msg['text']['body'] ?? '');
                $providerId = (string)($msg['id'] ?? hash('sha256', $rawBody . $phone));
                if (one('SELECT id FROM wa_inbound_messages WHERE provider_message_id = ?', [$providerId])) continue;
                $contacts = all('SELECT * FROM wa_contacts WHERE phone_e164 = ?', [$phone]);
                foreach ($contacts as $contact) {
                    $tenantId = (int)$contact['tenant_id'];
                    q('UPDATE wa_contacts SET last_inbound_at = ?, updated_at = ? WHERE id = ?',
                        [now_str(), now_str(), $contact['id']]);
                    if (preg_match('/^\s*(stop|baja|no quiero|no me escriban)\b/i', $body)) {
                        wa_set_opt_in($tenantId, $contact['client_id'] ? (int)$contact['client_id'] : null,
                            $phone, false, 'whatsapp_inbound');
                    }
                }
                q('INSERT INTO wa_inbound_messages
                   (tenant_id,client_id,phone_e164,provider_message_id,message_type,body,received_at,created_at)
                   VALUES (?,?,?,?,?,?,?,?)',
                    [$tenantId, $contacts[0]['client_id'] ?? null, $phone, $providerId,
                     $msg['type'] ?? 'text', $body, now_str(), now_str()]);
            }
        }
    }
    q("UPDATE wa_webhook_events SET status = 'processed', tenant_id = ?, processed_at = ? WHERE id = ?",
        [$tenantId, now_str(), $existing['id']]);
    return ['status' => 200, 'duplicate' => false];
}

function integrations_seed_fake(): void
{
    wa_ensure_templates();
    foreach (all('SELECT id FROM tenants') as $t) {
        mp_connection((int)$t['id']);
        wa_settings((int)$t['id']);
    }
    // Consentimiento de ejemplo solo para clientas seed de staging.
    if (is_staging() || config()['app_env'] === 'test') {
        foreach (all('SELECT * FROM clients WHERE phone IS NOT NULL AND anonymized_at IS NULL') as $c) {
            $contact = wa_contact((int)$c['tenant_id'], (int)$c['id'], $c['phone']);
            if ($contact['opt_in_status'] === 'unknown') {
                wa_set_opt_ins((int)$c['tenant_id'], (int)$c['id'], $c['phone'],
                    ['transactional', 'care', 'marketing'], 'seed_staging');
            }
        }
    }
}
