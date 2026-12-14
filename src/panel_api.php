<?php
declare(strict_types=1);

// API interna Panel Gestor -> Lashita (rebanada 4).
// Firmada HMAC-SHA256: timestamp.nonce.METHOD.path.body con secreto compartido
// que vive solo en config del servidor fuera del docroot (nunca en el repo).
// Anti-replay por nonce de un uso + ventana de tiempo. Mutaciones idempotentes
// por X-Lashita-Idempotency-Key. Hostintiva ve estado y uso agregado, nunca
// clientas ni fichas sensibles.

function panel_json(int $code, array $payload): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function panel_error(int $code, string $error, string $message, array $extra = []): never
{
    panel_json($code, array_merge(['ok' => false, 'error' => $error, 'message' => $message], $extra));
}

function panel_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return trim((string)($_SERVER[$key] ?? ''));
}

/** Verifica firma, ventana y nonce. Devuelve el body crudo. */
function panel_authenticate(string $method, string $path): string
{
    $secret = (string)(config()['panel_hmac_secret'] ?? '');
    if ($secret === '') {
        panel_error(503, 'panel_not_configured', 'La integración con Panel Gestor no está configurada en este entorno.');
    }
    $ts = panel_header('X-Lashita-Timestamp');
    $nonce = panel_header('X-Lashita-Nonce');
    $sig = panel_header('X-Lashita-Signature');
    $body = (string)file_get_contents('php://input');
    if (!ctype_digit($ts) || abs(time() - (int)$ts) > 300) {
        panel_error(401, 'stale_timestamp', 'Timestamp fuera de la ventana de 5 minutos.');
    }
    if (!preg_match('/^[A-Za-z0-9._-]{16,160}$/', $nonce)) {
        panel_error(401, 'bad_nonce', 'Nonce inválido.');
    }
    $expected = hash_hmac('sha256', $ts . '.' . $nonce . '.' . $method . '.' . $path . '.' . $body, $secret);
    if (!hash_equals($expected, strtolower($sig))) {
        audit(null, null, 'panel_bad_signature', 'panel_api', null, ['path' => $path]);
        panel_error(401, 'bad_signature', 'Firma inválida.');
    }
    // Limpieza de nonces viejos y registro anti-replay (un uso por nonce).
    q('DELETE FROM panel_nonces WHERE created_at < ?', [date('Y-m-d H:i:s', time() - 900)]);
    try {
        q('INSERT INTO panel_nonces (nonce, created_at) VALUES (?,?)', [$nonce, now_str()]);
    } catch (PDOException) {
        audit(null, null, 'panel_replay', 'panel_api', null, ['path' => $path]);
        panel_error(409, 'replay', 'Este pedido ya fue procesado (nonce repetido).');
    }
    return $body;
}

function panel_body_json(string $body): array
{
    if (trim($body) === '') return [];
    $data = json_decode($body, true);
    if (!is_array($data)) panel_error(422, 'bad_json', 'El cuerpo debe ser JSON válido.');
    return $data;
}

/**
 * Ejecuta una mutación idempotente. $fn devuelve [statusCode, payload, tenantId|null, payloadSoloPrimeraVez|null].
 * La respuesta guardada nunca incluye secretos (ej. clave temporal de la dueña):
 * eso va en el cuarto elemento y solo se entrega en la primera respuesta.
 */
function panel_idempotent(string $operation, string $body, callable $fn): never
{
    $key = panel_header('X-Lashita-Idempotency-Key');
    if (!preg_match('/^[A-Za-z0-9._:-]{8,160}$/', $key)) {
        panel_error(422, 'missing_idempotency_key', 'Falta X-Lashita-Idempotency-Key válido.');
    }
    $hash = hash('sha256', $operation . "\n" . $body);
    $existing = one('SELECT * FROM panel_operations WHERE idempotency_key = ?', [$key]);
    if ($existing) {
        if ($existing['operation'] !== $operation || !hash_equals($existing['request_hash'], $hash)) {
            panel_error(409, 'idempotency_conflict', 'La clave de idempotencia ya se usó con otro pedido.');
        }
        $payload = json_decode($existing['response_json'], true) ?: [];
        $payload['idempotent_replay'] = true;
        panel_json((int)$existing['status_code'], $payload);
    }
    [$code, $payload, $tenantId, $firstOnly] = array_pad($fn(), 4, null);
    try {
        q('INSERT INTO panel_operations (idempotency_key,operation,tenant_id,request_hash,status_code,response_json,created_at)
           VALUES (?,?,?,?,?,?,?)',
            [$key, $operation, $tenantId, $hash, $code,
             json_encode($payload, JSON_UNESCAPED_UNICODE), now_str()]);
    } catch (PDOException) {
        // Carrera: otro pedido igual ganó. Devolver la respuesta guardada.
        $winner = one('SELECT * FROM panel_operations WHERE idempotency_key = ?', [$key]);
        if ($winner && hash_equals($winner['request_hash'], $hash)) {
            $p = json_decode($winner['response_json'], true) ?: [];
            $p['idempotent_replay'] = true;
            panel_json((int)$winner['status_code'], $p);
        }
        panel_error(409, 'idempotency_conflict', 'La clave de idempotencia ya se usó con otro pedido.');
    }
    if (is_array($firstOnly)) $payload = array_merge($payload, $firstOnly);
    panel_json($code, $payload);
}

function panel_tenant_payload(array $t): array
{
    return [
        'external_id' => $t['external_id'],
        'slug' => $t['slug'],
        'name' => $t['name'],
        'plan' => $t['plan'],
        'status' => $t['status'],
        'status_reason' => $t['status_reason'],
        'status_changed_at' => $t['status_changed_at'],
        'created_at' => $t['created_at'],
        'booking_url' => rtrim((string)config()['base_url'], '/') . '/r/' . $t['slug'],
    ];
}

function panel_tenant_usage(int $tenantId): array
{
    $count = fn(string $sql, array $p = []) => (int)(one($sql, $p)['c'] ?? 0);
    return [
        'users_active' => $count('SELECT COUNT(*) c FROM users WHERE tenant_id = ? AND active = 1', [$tenantId]),
        'professionals_active' => $count('SELECT COUNT(*) c FROM professionals WHERE tenant_id = ? AND active = 1', [$tenantId]),
        'clients_count' => $count('SELECT COUNT(*) c FROM clients WHERE tenant_id = ? AND anonymized_at IS NULL', [$tenantId]),
        'appointments_total' => $count('SELECT COUNT(*) c FROM appointments WHERE tenant_id = ?', [$tenantId]),
        'appointments_upcoming' => $count(
            "SELECT COUNT(*) c FROM appointments WHERE tenant_id = ? AND starts_at >= ? AND status IN ('pending_deposit','confirmed')",
            [$tenantId, now_str()]),
        'sales_count' => $count('SELECT COUNT(*) c FROM sales WHERE tenant_id = ?', [$tenantId]),
        'last_activity_at' => one('SELECT MAX(created_at) c FROM audit_log WHERE tenant_id = ?', [$tenantId])['c'] ?? null,
    ];
}

function panel_find_tenant(string $externalId): ?array
{
    return one('SELECT * FROM tenants WHERE external_id = ?', [$externalId]);
}

function panel_create_tenant(array $data): array
{
    $externalId = trim((string)($data['external_id'] ?? ''));
    $slug = mb_strtolower(trim((string)($data['slug'] ?? '')));
    $name = trim((string)($data['name'] ?? ''));
    $plan = trim((string)($data['plan'] ?? '')) ?: null;
    $ownerName = trim((string)($data['owner']['name'] ?? ''));
    $ownerEmail = mb_strtolower(trim((string)($data['owner']['email'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $externalId)) {
        return [422, ['ok' => false, 'error' => 'bad_external_id', 'message' => 'external_id inválido.'], null];
    }
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?$/', $slug)) {
        return [422, ['ok' => false, 'error' => 'bad_slug', 'message' => 'slug inválido (minúsculas, números y guiones).'], null];
    }
    if ($name === '' || $ownerName === '' || !filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
        return [422, ['ok' => false, 'error' => 'bad_payload', 'message' => 'Faltan name, owner.name u owner.email válido.'], null];
    }
    $byExternal = panel_find_tenant($externalId);
    if ($byExternal) {
        return [409, ['ok' => false, 'error' => 'tenant_exists',
            'message' => 'Ya existe un salón con ese external_id.',
            'tenant' => panel_tenant_payload($byExternal)], (int)$byExternal['id']];
    }
    $bySlug = one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
    if ($bySlug) {
        return [409, ['ok' => false, 'error' => 'slug_taken', 'message' => 'Ese slug ya está en uso.'], (int)$bySlug['id']];
    }
    if (one('SELECT id FROM users WHERE email = ?', [$ownerEmail])) {
        return [409, ['ok' => false, 'error' => 'owner_email_taken', 'message' => 'Ese correo ya tiene una cuenta.'], null];
    }

    $tempPassword = bin2hex(random_bytes(8));
    $tenantId = tx(function () use ($externalId, $slug, $name, $plan, $ownerName, $ownerEmail, $tempPassword) {
        q('INSERT INTO tenants (slug,name,status,created_at,external_id,plan,status_changed_at) VALUES (?,?,?,?,?,?,?)',
            [$slug, $name, 'active', now_str(), $externalId, $plan, now_str()]);
        $tid = last_id();
        q('INSERT INTO branches (tenant_id,name) VALUES (?,?)', [$tid, 'Sucursal principal']);
        $branchId = last_id();
        salon_settings($tid);
        q('UPDATE salon_settings SET policy_text = ? WHERE tenant_id = ?',
            ['Seña para confirmar el turno. Cancelás hasta 24 h antes y la seña queda como crédito. '
             . 'Con menos de 24 h o si no venís, la seña se pierde. Si cancela el salón, devolución completa.', $tid]);
        for ($d = 0; $d <= 6; $d++) {
            q('INSERT INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,?)',
                [$tid, $d, $d === 0 ? null : '10:00', $d === 0 ? null : '18:00', $d === 0 ? 1 : 0]);
        }
        q('INSERT INTO professionals (tenant_id,branch_id,name,specialty_public,active,sort) VALUES (?,?,?,?,1,1)',
            [$tid, $branchId, $ownerName, '']);
        $proId = last_id();
        for ($d = 1; $d <= 6; $d++) {
            q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends) VALUES (?,?,?,?,?)',
                [$tid, $proId, $d, '10:00', '18:00']);
        }
        q('INSERT INTO users (tenant_id,branch_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at)
           VALUES (?,?,?,?,?,?,?,?,1,?)',
            [$tid, $branchId, $proId, $ownerName, $ownerEmail,
             password_hash($tempPassword, PASSWORD_DEFAULT), 'owner', 1, now_str()]);
        audit($tid, null, 'panel_tenant_created', 'tenant', $tid, ['external_id' => $externalId, 'plan' => $plan]);
        return $tid;
    });
    $tenant = one('SELECT * FROM tenants WHERE id = ?', [$tenantId]);
    return [201, ['ok' => true, 'tenant' => panel_tenant_payload($tenant),
        'owner' => ['email' => $ownerEmail, 'must_change_password' => true]],
        $tenantId, ['owner_temp_password' => $tempPassword]];
}

function panel_set_tenant_status(string $externalId, string $status, array $data): array
{
    $tenant = panel_find_tenant($externalId);
    if (!$tenant) {
        return [404, ['ok' => false, 'error' => 'tenant_not_found', 'message' => 'Salón no encontrado.'], null];
    }
    $tid = (int)$tenant['id'];
    $reason = trim((string)($data['reason'] ?? '')) ?: null;
    if (isset($data['plan'])) {
        q('UPDATE tenants SET plan = ? WHERE id = ?', [trim((string)$data['plan']) ?: null, $tid]);
    }
    $already = $tenant['status'] === $status;
    if (!$already) {
        q('UPDATE tenants SET status = ?, status_reason = ?, status_changed_at = ? WHERE id = ?',
            [$status, $reason, now_str(), $tid]);
        if ($status === 'suspended') {
            q('DELETE FROM sessions WHERE tenant_id = ?', [$tid]);
        } elseif ($status === 'archived') {
            // Archivado: solo la dueña entra, en solo lectura + exportación.
            q("DELETE FROM sessions WHERE tenant_id = ? AND user_id IN (SELECT id FROM users WHERE tenant_id = ? AND role != 'owner')",
                [$tid, $tid]);
        }
        audit($tid, null, 'panel_tenant_' . $status, 'tenant', $tid,
            ['from' => $tenant['status'], 'reason' => $reason]);
    }
    $fresh = one('SELECT * FROM tenants WHERE id = ?', [$tid]);
    return [200, ['ok' => true, 'already' => $already, 'tenant' => panel_tenant_payload($fresh)], $tid];
}

function panel_api_route(string $method, string $path): void
{
    $body = panel_authenticate($method, $path);
    if ($path === '/api/panel/health' && $method === 'GET') {
        $byStatus = [];
        foreach (all('SELECT status, COUNT(*) c FROM tenants GROUP BY status') as $r) {
            $byStatus[$r['status']] = (int)$r['c'];
        }
        $lastBackup = one("SELECT status, started_at, finished_at FROM job_runs WHERE job = 'backup' ORDER BY id DESC LIMIT 1");
        $lastJobs = one("SELECT status, started_at, finished_at FROM job_runs WHERE job = 'jobs' ORDER BY id DESC LIMIT 1");
        panel_json(200, ['ok' => true, 'env' => config()['app_env'],
            'version' => config()['app_version'], 'time' => now_str(),
            'tenants_by_status' => $byStatus,
            'last_backup' => $lastBackup, 'last_jobs' => $lastJobs]);
    }
    if ($path === '/api/panel/tenants' && $method === 'POST') {
        $data = panel_body_json($body);
        panel_idempotent('tenant_create', $body, fn() => panel_create_tenant($data));
    }
    if (preg_match('#^/api/panel/tenants/([A-Za-z0-9._:-]+)$#', $path, $m) && $method === 'GET') {
        $tenant = panel_find_tenant($m[1]);
        if (!$tenant) panel_error(404, 'tenant_not_found', 'Salón no encontrado.');
        audit((int)$tenant['id'], null, 'panel_tenant_status_read', 'tenant', (int)$tenant['id']);
        panel_json(200, ['ok' => true, 'tenant' => panel_tenant_payload($tenant),
            'usage' => panel_tenant_usage((int)$tenant['id'])]);
    }
    if (preg_match('#^/api/panel/tenants/([A-Za-z0-9._:-]+)/(suspend|reactivate|archive|plan)$#', $path, $m)
        && $method === 'POST') {
        $data = panel_body_json($body);
        $action = $m[2];
        panel_idempotent('tenant_' . $action . ':' . $m[1], $body, function () use ($m, $action, $data) {
            if ($action === 'plan') {
                $tenant = panel_find_tenant($m[1]);
                if (!$tenant) return [404, ['ok' => false, 'error' => 'tenant_not_found', 'message' => 'Salón no encontrado.'], null];
                q('UPDATE tenants SET plan = ? WHERE id = ?', [trim((string)($data['plan'] ?? '')) ?: null, $tenant['id']]);
                audit((int)$tenant['id'], null, 'panel_tenant_plan', 'tenant', (int)$tenant['id'],
                    ['plan' => $data['plan'] ?? null]);
                $fresh = one('SELECT * FROM tenants WHERE id = ?', [$tenant['id']]);
                return [200, ['ok' => true, 'tenant' => panel_tenant_payload($fresh)], (int)$tenant['id']];
            }
            $status = ['suspend' => 'suspended', 'reactivate' => 'active', 'archive' => 'archived'][$action];
            return panel_set_tenant_status($m[1], $status, $data);
        });
    }
    panel_error(404, 'not_found', 'Ruta de Panel Gestor no encontrada.');
}
