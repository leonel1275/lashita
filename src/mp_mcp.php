<?php
declare(strict_types=1);

// Servidor MCP oficial de Mercado Pago (https://mcp.mercadopago.com/mcp).
// Credenciales por tenant cifradas AES-256-GCM (integration_encrypt); el
// Access Token se descifra solo en memoria para la prueba de conexión y
// nunca se imprime, se loguea ni se guarda en claro. Host fijo: sin SSRF.

const MP_MCP_ENDPOINT = 'https://mcp.mercadopago.com/mcp';
const MP_MCP_PROTOCOL = '2025-03-26';

function mp_mcp_connection(int $tenantId): array
{
    $row = one('SELECT * FROM mp_mcp_connections WHERE tenant_id = ?', [$tenantId]);
    if (!$row) {
        q('INSERT INTO mp_mcp_connections (tenant_id,status,created_at,updated_at) VALUES (?,?,?,?)',
            [$tenantId, 'disconnected', now_str(), now_str()]);
        $row = one('SELECT * FROM mp_mcp_connections WHERE tenant_id = ?', [$tenantId]);
    }
    return $row;
}
function mp_mcp_public(array $row): array
{
    $row['has_public_key'] = !empty($row['public_key_enc']) ? 1 : 0;
    $row['has_access_token'] = !empty($row['access_token_enc']) ? 1 : 0;
    $row['has_client_secret'] = !empty($row['client_secret_enc']) ? 1 : 0;
    $row['public_key_masked'] = mp_mask_last4($row['public_key_last4'] ?? null);
    $row['access_token_masked'] = mp_mask_last4($row['access_token_last4'] ?? null);
    $row['client_secret_masked'] = mp_mask_last4($row['client_secret_last4'] ?? null);
    $row['tools'] = json_decode((string)($row['tools_json'] ?? ''), true) ?: [];
    unset($row['public_key_enc'], $row['access_token_enc'], $row['client_secret_enc'], $row['tools_json']);
    return $row;
}
function mp_mcp_validate_id(string $label, string $value): string
{
    $value = trim($value);
    if (!preg_match('/^\d{1,32}$/', $value)) {
        throw new DomainException($label . ' tiene que ser solo números.');
    }
    return $value;
}
// Guardar/rotar: campos de clave vacíos conservan el valor guardado.
function mp_mcp_save(int $tenantId, ?int $userId, string $publicKey, string $accessToken,
                     string $mpUserId, string $applicationId, bool $rotate = false,
                     string $clientSecret = ''): array
{
    $row = mp_mcp_connection($tenantId);
    $mpUserId = mp_mcp_validate_id('El User ID', $mpUserId);
    $applicationId = mp_mcp_validate_id('El N° de aplicación', $applicationId);
    $publicPlain = trim($publicKey) !== '' ? mp_validate_credential('La Public Key', $publicKey) : null;
    $accessPlain = trim($accessToken) !== '' ? mp_validate_credential('El Access Token', $accessToken) : null;
    $secretPlain = trim($clientSecret) !== '' ? mp_validate_credential('El Client Secret', $clientSecret) : null;
    if (!$publicPlain && empty($row['public_key_enc'])) {
        throw new DomainException('Falta la Public Key de la aplicación MCP.');
    }
    if (!$accessPlain && empty($row['access_token_enc'])) {
        throw new DomainException('Falta el Access Token de la aplicación MCP.');
    }
    $had = !empty($row['access_token_enc']) || !empty($row['public_key_enc']);
    q("UPDATE mp_mcp_connections SET status = 'pending', mp_user_id = ?, application_id = ?,
       public_key_enc = COALESCE(?, public_key_enc),
       access_token_enc = COALESCE(?, access_token_enc),
       client_secret_enc = COALESCE(?, client_secret_enc),
       public_key_last4 = COALESCE(?, public_key_last4),
       access_token_last4 = COALESCE(?, access_token_last4),
       client_secret_last4 = COALESCE(?, client_secret_last4),
       last_test_status = 'pending',
       last_test_detail = 'Credenciales guardadas; falta probar la conexión MCP.',
       tools_count = NULL, tools_json = NULL, revoked_at = NULL, updated_at = ?
       WHERE tenant_id = ?",
        [$mpUserId, $applicationId,
         $publicPlain ? integration_encrypt($publicPlain) : null,
         $accessPlain ? integration_encrypt($accessPlain) : null,
         $secretPlain ? integration_encrypt($secretPlain) : null,
         $publicPlain ? substr($publicPlain, -4) : null,
         $accessPlain ? substr($accessPlain, -4) : null,
         $secretPlain ? substr($secretPlain, -4) : null,
         now_str(), $tenantId]);
    audit($tenantId, $userId,
        ($rotate || $had) ? 'mp_mcp_credentials_rotated' : 'mp_mcp_credentials_saved',
        'mp_mcp_connection', $tenantId,
        ['mp_user_id' => $mpUserId, 'application_id' => $applicationId,
         'public_key_changed' => $publicPlain ? 1 : 0,
         'access_token_changed' => $accessPlain ? 1 : 0,
         'client_secret_changed' => $secretPlain ? 1 : 0]);
    return mp_mcp_connection($tenantId);
}
function mp_mcp_disconnect(int $tenantId, ?int $userId): array
{
    mp_mcp_connection($tenantId);
    q("UPDATE mp_mcp_connections SET status = 'disconnected', public_key_enc = NULL,
       access_token_enc = NULL, client_secret_enc = NULL,
       public_key_last4 = NULL, access_token_last4 = NULL, client_secret_last4 = NULL,
       last_tested_at = NULL, last_test_status = NULL, last_test_detail = NULL,
       tools_count = NULL, tools_json = NULL, connected_at = NULL,
       revoked_at = ?, updated_at = ? WHERE tenant_id = ?",
        [now_str(), now_str(), $tenantId]);
    audit($tenantId, $userId, 'mp_mcp_disconnected', 'mp_mcp_connection', $tenantId);
    return mp_mcp_connection($tenantId);
}

// Transporte real: POST al host fijo, sin redirects, timeout corto.
// Devuelve [status, body, session_id, error]; nunca incluye el token.
function mp_mcp_http_transport(array $payload, ?string $sessionId, string $token): array
{
    $headers = ['Content-Type: application/json',
                'Accept: application/json, text/event-stream',
                'Authorization: Bearer ' . $token,
                'MCP-Protocol-Version: ' . MP_MCP_PROTOCOL];
    if ($sessionId) $headers[] = 'Mcp-Session-Id: ' . $sessionId;
    $ch = curl_init(MP_MCP_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADER => true,
    ]);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($raw === false || $errno !== 0) {
        return ['status' => 0, 'body' => '', 'session_id' => null,
                'error' => $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network'];
    }
    $head = substr((string)$raw, 0, $headerSize);
    $session = null;
    if (preg_match('/^Mcp-Session-Id:\s*(\S+)\s*$/mi', $head, $m)) $session = $m[1];
    return ['status' => $status, 'body' => substr((string)$raw, $headerSize),
            'session_id' => $session, 'error' => null];
}
// Acepta JSON directo o SSE (líneas data: {...}); devuelve el mensaje del id.
function mp_mcp_parse_response(string $body, int $id): ?array
{
    $body = trim($body);
    if ($body === '') return null;
    $decoded = json_decode($body, true);
    if (is_array($decoded)) return $decoded;
    $found = null;
    foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
        if (!str_starts_with($line, 'data:')) continue;
        $msg = json_decode(trim(substr($line, 5)), true);
        if (!is_array($msg)) continue;
        if (($msg['id'] ?? null) === $id) return $msg;
        $found = $found ?? $msg;
    }
    return $found;
}
// Prueba real: initialize + notifications/initialized + tools/list paginado.
// $transport inyectable para tests: fn(payload, sessionId, token) => respuesta.
function mp_mcp_test(int $tenantId, ?int $userId, ?callable $transport = null): array
{
    $row = mp_mcp_connection($tenantId);
    $token = integration_decrypt($row['access_token_enc'] ?? null);
    $ok = false; $detail = ''; $tools = [];
    if (!$token) {
        $detail = 'Falta cargar el Access Token de la aplicación MCP.';
    } else {
        $transport ??= 'mp_mcp_http_transport';
        $init = $transport(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => MP_MCP_PROTOCOL,
                         'capabilities' => new stdClass(),
                         'clientInfo' => ['name' => 'Lashita Hostintiva', 'version' => '1.0']]],
            null, $token);
        $session = $init['session_id'] ?? null;
        if (($init['error'] ?? null) === 'timeout') {
            $detail = 'El servidor MCP no respondió a tiempo (timeout). Probá de nuevo en un momento.';
        } elseif (($init['status'] ?? 0) === 401 || ($init['status'] ?? 0) === 403) {
            $detail = 'Mercado Pago rechazó el Access Token (HTTP ' . (int)$init['status']
                . '): token rechazado. Revisá que sea el Access Token de esta aplicación, copiado completo.';
        } elseif (($init['status'] ?? 0) < 200 || ($init['status'] ?? 0) >= 300) {
            $detail = 'El servidor MCP respondió HTTP ' . (int)($init['status'] ?? 0) . '. Probá de nuevo en un momento.';
        } else {
            $initMsg = mp_mcp_parse_response((string)($init['body'] ?? ''), 1);
            if (!$initMsg || isset($initMsg['error'])) {
                $detail = 'El servidor MCP no aceptó el inicio de sesión (initialize).';
            } else {
                $transport(['jsonrpc' => '2.0', 'method' => 'notifications/initialized',
                            'params' => new stdClass()], $session, $token);
                $cursor = null; $id = 2; $failed = false;
                for ($page = 0; $page < 10; $page++) {
                    $params = $cursor ? ['cursor' => $cursor] : new stdClass();
                    $res = $transport(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/list',
                                       'params' => $params], $session, $token);
                    $session = $res['session_id'] ?? $session;
                    if (($res['error'] ?? null) === 'timeout') {
                        $detail = 'El servidor MCP no respondió a tiempo (timeout) al listar herramientas.';
                        $failed = true; break;
                    }
                    if (($res['status'] ?? 0) === 401 || ($res['status'] ?? 0) === 403) {
                        $detail = 'Mercado Pago rechazó el Access Token (HTTP ' . (int)$res['status'] . '): token rechazado.';
                        $failed = true; break;
                    }
                    $msg = mp_mcp_parse_response((string)($res['body'] ?? ''), $id);
                    if (!$msg || isset($msg['error']) || !isset($msg['result']['tools'])) {
                        $detail = 'El servidor MCP no devolvió la lista de herramientas.';
                        $failed = true; break;
                    }
                    foreach ($msg['result']['tools'] as $tool) {
                        if (!empty($tool['name'])) $tools[] = (string)$tool['name'];
                    }
                    $cursor = $msg['result']['nextCursor'] ?? null;
                    $id++;
                    if (!$cursor) break;
                }
                if (!$failed) {
                    $ok = true;
                    $detail = 'Conectado al servidor MCP de Mercado Pago: '
                        . count($tools) . ' herramienta(s) disponibles.';
                }
            }
        }
    }
    q("UPDATE mp_mcp_connections SET status = ?, last_tested_at = ?, last_test_status = ?,
       last_test_detail = ?, tools_count = ?, tools_json = ?,
       connected_at = CASE WHEN ? = 1 THEN ? ELSE connected_at END, updated_at = ?
       WHERE tenant_id = ?",
        [$ok ? 'connected' : 'error', now_str(), $ok ? 'ok' : 'error', $detail,
         $ok ? count($tools) : null, $ok ? json_encode($tools) : null,
         $ok ? 1 : 0, now_str(), now_str(), $tenantId]);
    audit($tenantId, $userId, 'mp_mcp_tested', 'mp_mcp_connection', $tenantId,
        ['ok' => $ok ? 1 : 0, 'tools_count' => $ok ? count($tools) : 0]);
    return ['ok' => $ok, 'detail' => $detail, 'tools' => $tools,
            'connection' => mp_mcp_connection($tenantId)];
}
