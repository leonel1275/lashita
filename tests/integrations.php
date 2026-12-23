<?php
declare(strict_types=1);

// Tests rebanada 5: MercadoPago + WhatsApp fake. Sin cuentas reales, sin
// cobros, sin mensajes. Uso: php tests/integrations.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? 8795);
$base = "http://127.0.0.1:$port";
$dbFile = sys_get_temp_dir() . '/lashita-integrations-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
$encKey = base64_encode(str_repeat('k', 32));
$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'test',
    'LASHITA_SEED_PASSWORD' => 'clave-de-test-123',
    'LASHITA_INTEGRATION_ENCRYPTION_KEY' => $encKey,
    'PATH' => getenv('PATH'),
];
foreach ($env as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }

$run = function (string $cmd) use ($env, $root) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) { fwrite(STDERR, "$cmd falló:\n$out\n$err\n"); exit(1); }
    return $out;
};
$run(PHP_BINARY . ' bin/migrate.php');
$run(PHP_BINARY . ' bin/seed.php');
$run(PHP_BINARY . ' bin/seed_slice5.php');

$server = proc_open(PHP_BINARY . " -S 127.0.0.1:$port -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', '/tmp/lashita-integrations-server.log', 'a'],
     2 => ['file', '/tmp/lashita-integrations-server.log', 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($server, $dbFile) {
    proc_terminate($server); @unlink($dbFile);
});
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents($base . '/salud');
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}

require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/jobs.php';
require $root . '/src/backup.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}
function http(string $method, string $url, ?array $data, string $jar, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch);
    return [$code, (string)$body, $loc];
}
function http_raw(string $url, string $raw, array $headers): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $raw, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return [$code, (string)$body];
}
function csrf(string $html): string
{
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m);
    return $m[1] ?? '';
}
function login(string $base, string $email, string $jar): bool
{
    [, $html] = http('GET', $base . '/login', null, $jar);
    [$code, , $loc] = http('POST', $base . '/login',
        ['_csrf' => csrf($html), 'email' => $email, 'password' => 'clave-de-test-123'], $jar);
    return $code === 302 && str_ends_with($loc, '/');
}
$jar = fn($n) => sys_get_temp_dir() . "/lashita-int-jar-$n-" . getmypid() . '.txt';
foreach (['duena', 'recepcion', 'julieta', 'otra'] as $n) @unlink($jar($n));

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$other = one("SELECT * FROM tenants WHERE slug != 'estudio-ejemplo' ORDER BY id LIMIT 1");
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");
$pros = [];
foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = $p;
$setId = (int)one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid])['id'];
$maria = one("SELECT * FROM clients WHERE tenant_id = ? AND phone LIKE '%5555 0001'", [$tid]);

echo "== Seed fake y cifrado ==\n";
check('plantillas WhatsApp sembradas (11, incluye resena_foto)', (int)one('SELECT COUNT(*) c FROM wa_templates')['c'] === 11);
check('conexión MP desconectada por defecto', mp_connection($tid)['status'] === 'disconnected');
check('WhatsApp sin conectar por defecto', wa_settings($tid)['status'] === 'disconnected');
$enc = integration_encrypt('token-de-prueba');
check('token cifrado no se guarda en claro', !str_contains($enc, 'token-de-prueba')
    && integration_decrypt($enc) === 'token-de-prueba');
mp_store_tokens($tid, 'fake-account', 'access-fake', 'refresh-fake', null, 'offline_access');
$row = mp_connection($tid);
check('tokens OAuth guardados cifrados', $row['status'] === 'connected'
    && !str_contains((string)$row['access_token_enc'], 'access-fake'));
mp_revoke_connection($tid, (int)$owner['id']);
$row = mp_connection($tid);
check('revocar borra tokens y desconecta', $row['status'] === 'disconnected'
    && empty($row['access_token_enc']) && empty($row['refresh_token_enc']));

echo "== MercadoPago seña: firma, aprobado, duplicado ==\n";
// Valentina cobra porcentaje: sirve para probar comisión con MP.
$slots = available_slots($tid, [$setId], (int)$pros['Valentina']['id'], 7);
[$apptId] = create_appointment($tid, (int)$maria['id'], (int)$pros['Valentina']['id'],
    [$setId], $slots[0]['starts_at'], 'panel', (int)$owner['id'], true);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
$intent = mp_create_intent($tid, 'deposit', $apptId, null, (int)$appt['deposit_cents'], (int)$owner['id']);
check('intent seña con external_reference tenant/turno',
    str_starts_with($intent['external_reference'], "lashita:t$tid:deposit:a$apptId:"));
check('preferencia fake con notification_url y back_urls',
    str_contains((string)$intent['metadata_json'], '/webhooks/mercadopago')
    && str_contains((string)$intent['metadata_json'], 'back_urls'));
$again = mp_create_intent($tid, 'deposit', $apptId, null, (int)$appt['deposit_cents'], (int)$owner['id']);
check('crear intent repetido es idempotente', (int)$again['id'] === (int)$intent['id']);

$payment = mp_payment_payload_from_intent($intent, 'approved');
$payment['id'] = 'fake-pay-deposit-1';
$raw = json_encode(['id' => 'evt-1', 'type' => 'payment',
                    'data' => ['id' => $payment['id']], 'payment' => $payment]);
$bad = mp_handle_webhook(['x-request-id' => 'req-bad', 'x-signature' => 'ts=' . time() . ',v1=00'],
    ['data.id' => $payment['id']], $raw);
check('webhook con firma inválida rechazado 401', $bad['status'] === 401);
check('firma inválida no confirma turno',
    one('SELECT status FROM appointments WHERE id = ?', [$apptId])['status'] === 'pending_deposit');

$reqId = 'req-1';
$headers = ['x-request-id' => $reqId,
            'x-signature' => mp_sign_webhook($payment['id'], $reqId, time())];
$res = mp_handle_webhook($headers, ['data.id' => $payment['id']], $raw);
check('webhook firmado aprobado procesa', $res['status'] === 200);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
check('seña aprobada confirma turno', $appt['status'] === 'confirmed'
    && (int)$appt['deposit_paid_cents'] === (int)$intent['amount_cents']);
$dup = mp_handle_webhook($headers, ['data.id' => $payment['id']], $raw);
check('webhook duplicado no duplica', $dup['status'] === 200 && ($dup['duplicate'] ?? false));
check('confirmación WhatsApp encolada una vez',
    (int)one("SELECT COUNT(*) c FROM wa_outbox WHERE dedupe_key = ?", ['wa-confirm-appt-' . $apptId])['c'] === 1);

echo "== Monto adulterado y tenant equivocado ==\n";
$slots2 = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
$slot2 = null;
foreach ($slots2 as $s) if ($s['starts_at'] !== $appt['starts_at']) { $slot2 = $s['starts_at']; break; }
[$appt2] = create_appointment($tid, (int)$maria['id'], (int)$pros['Julieta']['id'],
    [$setId], $slot2, 'panel', (int)$owner['id'], true);
$a2 = one('SELECT * FROM appointments WHERE id = ?', [$appt2]);
$intent2 = mp_create_intent($tid, 'deposit', $appt2, null, (int)$a2['deposit_cents'], (int)$owner['id']);
$tampered = mp_payment_payload_from_intent($intent2, 'approved', 100);
$tampered['id'] = 'fake-pay-tampered';
$rawT = json_encode(['id' => 'evt-tampered', 'type' => 'payment',
                     'data' => ['id' => $tampered['id']], 'payment' => $tampered]);
$resT = mp_handle_webhook(['x-request-id' => 'req-t',
    'x-signature' => mp_sign_webhook($tampered['id'], 'req-t', time())],
    ['data.id' => $tampered['id']], $rawT);
check('monto adulterado rechazado', $resT['status'] === 422
    && one('SELECT status FROM appointments WHERE id = ?', [$appt2])['status'] === 'pending_deposit');
check('monto adulterado deja tarea manual',
    (int)one("SELECT COUNT(*) c FROM integration_tasks WHERE type = 'mp_amount_mismatch'")['c'] >= 1);
$wrongTenant = mp_payment_payload_from_intent($intent2, 'approved', null, null, (int)$other['id']);
$wrongTenant['id'] = 'fake-pay-wrong-tenant';
$rawW = json_encode(['id' => 'evt-wrong', 'type' => 'payment',
                     'data' => ['id' => $wrongTenant['id']], 'payment' => $wrongTenant]);
$resW = mp_handle_webhook(['x-request-id' => 'req-w',
    'x-signature' => mp_sign_webhook($wrongTenant['id'], 'req-w', time())],
    ['data.id' => $wrongTenant['id']], $rawW);
check('tenant equivocado rechazado', $resW['status'] === 422
    && one('SELECT status FROM appointments WHERE id = ?', [$appt2])['status'] === 'pending_deposit');
$rejected = mp_payment_payload_from_intent($intent2, 'rejected');
$rejected['id'] = 'fake-pay-rejected';
$rawR = json_encode(['id' => 'evt-rejected', 'type' => 'payment',
                     'data' => ['id' => $rejected['id']], 'payment' => $rejected]);
mp_handle_webhook(['x-request-id' => 'req-r',
    'x-signature' => mp_sign_webhook($rejected['id'], 'req-r', time())],
    ['data.id' => $rejected['id']], $rawR);
check('rechazado no confirma turno',
    one('SELECT status FROM appointments WHERE id = ?', [$appt2])['status'] === 'pending_deposit');

echo "== Cobro final, caja/comisión y devolución ==\n";
$apptRow = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
$sale = create_sale_for_appointment($owner, $apptRow, [], 0, 0,
    (int)$apptRow['deposit_paid_cents'], '');
register_sale_payment($sale, 'deposit', (int)$apptRow['deposit_paid_cents'],
    'deposit-sale-' . $sale['id'], (int)$owner['id']);
$sale = sale_by_id($tid, (int)$sale['id']);
$balance = (int)$sale['total_due_cents'] - (int)$sale['collected_cents'];
$finalIntent = mp_create_intent($tid, 'final', $apptId, (int)$sale['id'], $balance, (int)$owner['id']);
$finalPay = mp_payment_payload_from_intent($finalIntent, 'approved');
$finalPay['id'] = 'fake-pay-final-1';
$rawF = json_encode(['id' => 'evt-final', 'type' => 'payment',
                     'data' => ['id' => $finalPay['id']], 'payment' => $finalPay]);
$headF = ['x-request-id' => 'req-f',
          'x-signature' => mp_sign_webhook($finalPay['id'], 'req-f', time())];
mp_handle_webhook($headF, ['data.id' => $finalPay['id']], $rawF);
mp_handle_webhook($headF, ['data.id' => $finalPay['id']], $rawF);
$sale = sale_by_id($tid, (int)$sale['id']);
check('cobro final aprobado cierra venta una vez', (int)$sale['balance_cents'] === 0
    && (int)one("SELECT COUNT(*) c FROM sale_payments WHERE sale_id = ? AND method = 'mercadopago'",
        [$sale['id']])['c'] === 1);
check('caja MP una sola vez',
    (int)one("SELECT COUNT(*) c FROM cash_movements WHERE method = 'mercadopago' AND direction = 'in'")['c'] === 1);
$commissionBefore = (int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM ledger_entries
                              WHERE sale_id = ? AND type IN ('commission','commission_reversal')", [$sale['id']])['s'];
check('comisión devengada con cobro MP', $commissionBefore > 0, "dio $commissionBefore");
check('conciliación sin diferencias', mp_reconcile($tid)['ok']);
mp_request_refund($owner, (int)$finalIntent['id'], $balance, 'Devolución de prueba');
$sale = sale_by_id($tid, (int)$sale['id']);
$commissionAfter = (int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM ledger_entries
                             WHERE sale_id = ? AND type IN ('commission','commission_reversal')", [$sale['id']])['s'];
check('devolución revierte saldo y comisión', (int)$sale['balance_cents'] === $balance
    && $commissionAfter < $commissionBefore);
check('devolución registrada', (int)one('SELECT COUNT(*) c FROM mp_refunds WHERE intent_id = ?',
    [$finalIntent['id']])['c'] >= 1);
mp_request_refund($owner, (int)$intent['id'], (int)$intent['amount_cents'], 'Devolución seña');
check('devolución de seña baja deposit_paid',
    (int)one('SELECT deposit_paid_cents FROM appointments WHERE id = ?', [$apptId])['deposit_paid_cents'] === 0);

echo "== WhatsApp: consentimiento, ventana, cupo, outbox ==\n";
$noConsent = wa_enqueue($tid, null, '+54 9 11 5555 7777', 'confirmacion_turno',
    ['clienta' => 'Sin Consentimiento', 'detalle' => 'mañana', 'extra' => 'Julieta'],
    'wa-test-no-consent');
check('sin opt-in no encola envío', $noConsent['status'] === 'failed'
    && !empty($noConsent['manual_task_id']));
wa_set_opt_in($tid, (int)$maria['id'], $maria['phone'], true, 'test');
$queued = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'recordatorio_24h',
    ['clienta' => $maria['name'], 'detalle' => 'mañana 10:00', 'extra' => 'Julieta'],
    'wa-test-reminder');
check('plantilla identifica al salón', $queued['status'] === 'queued'
    && str_contains($queued['body_rendered'], $tenant['name']));
$dupWa = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'recordatorio_24h',
    ['clienta' => $maria['name']], 'wa-test-reminder');
check('outbox dedupe no duplica', (int)$dupWa['id'] === (int)$queued['id']);
$textOut = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'confirmacion_turno',
    ['clienta' => $maria['name']], 'wa-test-text-out', null, 'text', 'Hola libre');
check('texto libre fuera de ventana 24h bloqueado', $textOut['status'] === 'failed'
    && str_contains((string)$textOut['last_error'], 'ventana'));
q('UPDATE wa_contacts SET last_inbound_at = ? WHERE tenant_id = ? AND client_id = ?',
    [now_str(), $tid, $maria['id']]);
$textIn = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'confirmacion_turno',
    ['clienta' => $maria['name']], 'wa-test-text-in', null, 'text', 'Hola libre');
check('texto libre dentro de ventana encola', $textIn['status'] === 'queued');

$out = wa_process_outbox(50);
check('outbox fake envía simulado', $out['sent'] >= 1
    && one('SELECT status FROM wa_outbox WHERE id = ?', [$queued['id']])['status'] === 'sent');
// Estados delivered/read por webhook firmado.
$sentRow = one('SELECT * FROM wa_outbox WHERE id = ?', [$queued['id']]);
foreach (['delivered', 'read'] as $st) {
    $payload = json_encode(['entry' => [['id' => 'waba-fake', 'changes' => [['value' => [
        'statuses' => [['id' => $sentRow['provider_message_id'], 'status' => $st]],
    ]]]]]]);
    $res = wa_handle_webhook(['x-hub-signature-256' => wa_sign_payload($payload)], $payload);
    check("webhook WA estado $st", $res['status'] === 200
        && one('SELECT status FROM wa_outbox WHERE id = ?', [$queued['id']])['status'] === $st);
}
$badWa = wa_handle_webhook(['x-hub-signature-256' => 'sha256=00'], '{"entry":[]}');
check('webhook WA firma inválida 401', $badWa['status'] === 401);

// Reintento con backoff: teléfono 9999 falla la primera vez.
wa_set_opt_ins($tid, null, '+54 9 11 9999 0001', ['transactional','care'], 'test');
$retry = wa_enqueue($tid, null, '+54 9 11 9999 0001', 'seguimiento_48h',
    ['clienta' => 'Reintento'], 'wa-test-retry');
wa_process_outbox(50);
$retryRow = one('SELECT * FROM wa_outbox WHERE id = ?', [$retry['id']]);
check('fallo transitorio reintenta con backoff', $retryRow['status'] === 'queued'
    && (int)$retryRow['attempts'] === 1 && $retryRow['next_attempt_at'] > now_str());
q('UPDATE wa_outbox SET next_attempt_at = ? WHERE id = ?', [now_str(), $retry['id']]);
wa_process_outbox(50);
check('reintento luego envía', one('SELECT status FROM wa_outbox WHERE id = ?', [$retry['id']])['status'] === 'sent');

// Cupo mensual.
q('UPDATE wa_settings SET monthly_quota = ? WHERE tenant_id = ?', [wa_quota_used($tid), $tid]);
$overQuota = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'seguimiento_48h',
    ['clienta' => $maria['name']], 'wa-test-quota');
check('cupo alcanzado bloquea y deja tarea', $overQuota['status'] === 'failed'
    && str_contains((string)$overQuota['last_error'], 'cupo') && !empty($overQuota['manual_task_id']));
q('UPDATE wa_settings SET monthly_quota = 1000 WHERE tenant_id = ?', [$tid]);

// Opt-out por inbound BAJA.
$inbound = json_encode(['entry' => [['id' => 'waba-fake', 'changes' => [['value' => [
    'messages' => [['id' => 'wamid.in.1', 'from' => preg_replace('/\D+/', '', wa_normalize_phone($maria['phone'])),
                    'type' => 'text', 'text' => ['body' => 'BAJA']]],
]]]]]]);
wa_handle_webhook(['x-hub-signature-256' => wa_sign_payload($inbound)], $inbound);
$contact = one('SELECT * FROM wa_contacts WHERE tenant_id = ? AND client_id = ?', [$tid, $maria['id']]);
check('inbound BAJA marca opt-out', $contact['opt_in_status'] === 'opted_out');
$afterOut = wa_enqueue($tid, (int)$maria['id'], $maria['phone'], 'recordatorio_2h',
    ['clienta' => $maria['name']], 'wa-test-after-optout');
check('opt-out bloquea nuevos mensajes', $afterOut['status'] === 'cancelled');

echo "== Permisos y webhooks por HTTP ==\n";
check('dueña ingresa', login($base, 'duena@estudio-ejemplo.test', $jar('duena')));
check('recepción ingresa', login($base, 'recepcion@estudio-ejemplo.test', $jar('recepcion')));
check('empleada ingresa', login($base, 'julieta@estudio-ejemplo.test', $jar('julieta')));
[$code, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
check('dueña ve MercadoPago admin y OAuth preparado', $code === 200
    && str_contains($html, 'Cobros Mercado Pago') && str_contains($html, '1 · Credenciales del salón')
    && str_contains($html, 'Conectar con OAuth Hostintiva') && str_contains($html, 'Sin conectar')
    && str_contains($html, 'URL para pegar en Mercado Pago') && str_contains($html, 'Guía paso a paso'));
check('orden aprobado: semáforo, pestañas y tarjetas', $code === 200
    && str_contains($html, 'de 5 conectado') && str_contains($html, 'data-tab="registros"')
    && str_contains($html, 'data-sec="cobros"') && str_contains($html, 'data-sec="mcp"')
    && str_contains($html, 'data-sec="whatsapp"') && str_contains($html, 'data-sec="panel"')
    && str_contains($html, 'data-sec="registros"') && !str_contains($html, 'buscar TEST-'));
check('fuera de staging sí pide clave de dueña',
    str_contains($html, 'name="owner_password"')
    && !str_contains($html, 'Staging: sin confirmación de clave'));
check('pantalla no filtra tokens ni teléfono completo',
    !str_contains($html, 'access-fake') && !str_contains($html, '5555 0001'));
[$code] = http('GET', $base . '/integraciones', null, $jar('recepcion'));
check('recepción no ve integraciones (403)', $code === 403);
[$code] = http('GET', $base . '/integraciones', null, $jar('julieta'));
check('empleada no ve integraciones (403)', $code === 403);
[$code, $html] = http('GET', $base . '/r/estudio-ejemplo?servicios[]=' . $setId, null, $jar('duena'));
check('reserva pública ofrece opt-in WhatsApp', $code === 200 && str_contains($html, 'name="whatsapp"'));
[$code] = http_raw($base . '/webhooks/mercadopago?data.id=x', '{"id":"evt-http-bad","data":{"id":"x"}}',
    ['x-request-id: req-http', 'x-signature: ts=' . time() . ',v1=00']);
check('webhook MP HTTP sin firma válida 401', $code === 401);
[$code, $body] = http('GET', $base . '/webhooks/whatsapp?hub_mode=subscribe'
    . '&hub_verify_token=fake-wa-verify-staging&hub_challenge=12345', null, $jar('duena'));
check('verificación WA devuelve challenge', $code === 200 && $body === '12345');

echo "== Credenciales MercadoPago admin ==\n";
$fakePublic = 'APP_USR-publica-de-prueba-1111';
$fakeAccess = 'APP_USR-access-de-prueba-2222';
$fakeWebhook = 'secreto-webhook-de-prueba-3333';
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/credenciales', [
    '_csrf' => csrf($html), 'environment' => 'test', 'public_key' => $fakePublic,
    'access_token' => $fakeAccess, 'webhook_secret' => $fakeWebhook,
    'owner_password' => 'clave-equivocada', 'intent' => 'save'], $jar('duena'));
check('clave de dueña equivocada no guarda credenciales',
    empty(mp_connection($tid)['access_token_enc']));
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
[$code] = http('POST', $base . '/integraciones/mercadopago/credenciales', [
    '_csrf' => csrf($html), 'environment' => 'test', 'public_key' => $fakePublic,
    'access_token' => $fakeAccess, 'webhook_secret' => $fakeWebhook,
    'owner_password' => 'clave-de-test-123', 'intent' => 'save'], $jar('duena'));
$row = mp_connection($tid);
check('credenciales guardadas cifradas, nunca en claro', $code === 302
    && $row['status'] === 'pending' && $row['connection_mode'] === 'manual'
    && !str_contains((string)$row['access_token_enc'], $fakeAccess)
    && !str_contains((string)$row['webhook_secret_enc'], $fakeWebhook)
    && integration_decrypt($row['access_token_enc']) === $fakeAccess
    && integration_decrypt($row['webhook_secret_enc']) === $fakeWebhook);
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
check('pantalla enmascara últimos 4 y no muestra secretos',
    str_contains($html, '••••2222') && str_contains($html, '••••3333')
    && !str_contains($html, $fakeAccess) && !str_contains($html, $fakeWebhook)
    && !str_contains($html, $fakePublic));
$auditText = implode(' ', array_column(all(
    "SELECT detail FROM audit_log WHERE tenant_id = ? AND action LIKE 'mp_credentials%'", [$tid]), 'detail'));
check('auditoría de credenciales sin valores secretos',
    $auditText !== '' && !str_contains($auditText, $fakeAccess)
    && !str_contains($auditText, $fakeWebhook) && !str_contains($auditText, $fakePublic));
foreach (['recepcion', 'julieta'] as $roleJar) {
    [, $roleHtml] = http('GET', $base . '/login', null, $jar($roleJar));
    [$code] = http('POST', $base . '/integraciones/mercadopago/credenciales', [
        '_csrf' => csrf($roleHtml), 'environment' => 'test', 'public_key' => $fakePublic,
        'access_token' => $fakeAccess, 'webhook_secret' => $fakeWebhook,
        'owner_password' => 'clave-de-test-123'], $jar($roleJar));
    check("$roleJar no guarda credenciales MP (403)", $code === 403, "dio $code");
}
check('dueña otro salón ingresa', login($base, 'duena@salon-otro.test', $jar('otra')));
[, $otherHtml] = http('GET', $base . '/integraciones', null, $jar('otra'));
check('otro salón no ve credenciales ajenas ni enmascaradas',
    !str_contains($otherHtml, '••••2222') && !str_contains($otherHtml, '••••3333')
    && empty(mp_connection((int)$other['id'])['access_token_enc']));
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/probar', ['_csrf' => csrf($html)], $jar('duena'));
$row = mp_connection($tid);
check('prueba fake conecta sin llamar a MercadoPago', $row['status'] === 'connected'
    && !empty($row['last_checked_at']) && str_contains((string)$row['last_check_detail'], 'simulada'));
$sig = mp_sign_webhook('pay-x', 'req-x', time(), $tid);
check('webhook firma con secreto del salón', mp_verify_webhook_signature($sig, 'req-x', 'pay-x', $tid)
    && !mp_verify_webhook_signature($sig, 'req-x', 'pay-x'));
$rotatedAccess = 'APP_USR-access-rotado-4444';
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/credenciales', [
    '_csrf' => csrf($html), 'environment' => 'test', 'public_key' => '',
    'access_token' => $rotatedAccess, 'webhook_secret' => '',
    'owner_password' => 'clave-de-test-123', 'intent' => 'rotate'], $jar('duena'));
$row = mp_connection($tid);
check('rotación parcial conserva public key y webhook',
    integration_decrypt($row['access_token_enc']) === $rotatedAccess
    && $row['public_key'] === $fakePublic
    && integration_decrypt($row['webhook_secret_enc']) === $fakeWebhook
    && $row['access_token_last4'] === '4444');
$backupDir = sys_get_temp_dir() . '/lashita-mp-backup-' . getmypid();
[$pkg, $manifest] = backup_create($backupDir, 14);
$dbDump = backup_extract_file($pkg, $manifest, 'db.sql.gz');
check('backup sin secretos en claro ni clave de cifrado',
    !str_contains($dbDump, $rotatedAccess) && !str_contains($dbDump, $fakeWebhook)
    && !str_contains($dbDump, $encKey) && ($manifest['secrets_included'] ?? true) === false);
[, $html] = http('GET', $base . '/mas', null, $jar('duena'));
check('Más muestra Caja y gastos e Insumos y stock', str_contains($html, 'Caja y gastos')
    && str_contains($html, 'Insumos y stock'));
[, $html] = http('GET', $base . '/stock', null, $jar('duena'));
check('pantalla Insumos y stock visible', str_contains($html, 'Insumos y stock'));
[, $html] = http('GET', $base . '/caja', null, $jar('duena'));
check('pantalla Caja y gastos con registrar gasto', str_contains($html, 'Caja y gastos')
    && str_contains($html, 'Registrar gasto'));
[$code] = http('GET', $base . '/stock', null, $jar('julieta'));
check('empleada no ve insumos (403)', $code === 403);
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/revocar', [
    '_csrf' => csrf($html), 'owner_password' => 'clave-de-test-123'], $jar('duena'));
$row = mp_connection($tid);
check('revocar borra credenciales y desconecta', $row['status'] === 'disconnected'
    && empty($row['access_token_enc']) && empty($row['webhook_secret_enc'])
    && empty($row['public_key']) && empty($row['access_token_last4']));

[$code] = http('GET', $base . '/salud', null, $jar('duena'));
check('salud OK', $code === 200);

echo "\n$pass OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
