<?php
declare(strict_types=1);
// Fricción de escala: Hoy/Agenda 30 empleadas, Equipo lote/export, Mi pago
// historial/arrastre, Integraciones paginadas, crédito sin teléfono,
// disponibilidad sin N+1, ficha empleada acotada, WhatsApp granular.
// Uso: php tests/escala.php [puerto]
$port = (int)($argv[1] ?? 18141);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/lashita-escala-' . getmypid();
@mkdir($tmp . '/backups', 0777, true); @mkdir($tmp . '/photos', 0777, true);
$dbFile = $tmp . '/escala.sqlite';
$env = ['LASHITA_ENV' => 'staging', 'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_BACKUP_DIR' => $tmp . '/backups', 'LASHITA_PHOTO_DIR' => $tmp . '/photos',
    'LASHITA_PANEL_HMAC_SECRET' => 'escala-panel', 'LASHITA_INTEGRATIONS_MODE' => 'fake',
    'LASHITA_MP_WEBHOOK_SECRET' => 'escala-mp', 'LASHITA_WA_APP_SECRET' => 'escala-wa',
    'LASHITA_BACKUP_PASSPHRASE' => 'escala-backup', 'LASHITA_BASE_URL' => "http://127.0.0.1:$port"];
foreach ($env as $k => $v) putenv("$k=$v");
require $root . '/src/bootstrap.php';
foreach (['schema','layout','auth','booking','money','care','panel_api','backup','integrations','mp_gateway'] as $f) {
    require $root . "/src/$f.php";
}
$seedEnv = implode(' ', array_map(fn($k, $v) => $k . '=' . escapeshellarg($v), array_keys($env), $env));
shell_exec('cd ' . escapeshellarg($root) . ' && ' . $seedEnv
    . ' LASHITA_SEED_PASSWORD=' . escapeshellarg('escala-seed-pass') . ' php bin/seed.php > /dev/null');
integrations_seed_fake();

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    echo ($ok ? '  OK  ' : 'FAIL  ') . $name . ($extra ? " — $extra" : '') . "\n";
    $ok ? $pass++ : $fail++;
}
$tenant = one("SELECT * FROM tenants WHERE slug='estudio-ejemplo'");
$tid = (int)$tenant['id'];
$owner = one("SELECT * FROM users WHERE tenant_id=? AND role='owner' ORDER BY id LIMIT 1", [$tid]);
q('UPDATE salon_settings SET resources_count=30, booking_window_days=7 WHERE tenant_id=?', [$tid]);
for ($d = 0; $d < 7; $d++) {
    q('INSERT OR REPLACE INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,0)',
        [$tid, $d, '08:00', '20:00']);
}
$svc = (int)one('SELECT id FROM services WHERE tenant_id=? ORDER BY id LIMIT 1', [$tid])['id'];
// 30 empleadas con horarios y servicio.
$proIds = [];
for ($i = 1; $i <= 30; $i++) {
    q('INSERT INTO professionals (tenant_id,name,active,sort) VALUES (?,?,1,?)', [$tid, 'Escala Pro ' . $i, 100 + $i]);
    $pid = last_id(); $proIds[] = $pid;
    q('INSERT OR IGNORE INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)', [$tid, $svc, $pid]);
    for ($d = 0; $d < 7; $d++) {
        q('INSERT OR REPLACE INTO professional_hours (tenant_id,professional_id,weekday,starts,ends) VALUES (?,?,?,? ,?)',
            [$tid, $pid, $d, '08:00', '20:00']);
    }
    $type = ['percent', 'fixed', 'mixed', 'rent'][$i % 4];
    q("INSERT INTO agreements (tenant_id,professional_id,type,service_percent_bp,product_percent_bp,
         fixed_cents,rent_cents,period,pay_day,valid_from,created_at)
       VALUES (?,?,?,4000,1000,10000000,5000000,'monthly',5,date('now','-70 days'),?)",
        [$tid, $pid, $type, now_str()]);
}
// 90 turnos mañana (3 por profesional) + clientas.
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$apptIds = [];
foreach ($proIds as $i => $pid) {
    q('INSERT INTO clients (tenant_id,name,phone,created_at) VALUES (?,?,?,?)',
        [$tid, 'Escala Clienta ' . ($i + 1), '+54 9 11 6000-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT), now_str()]);
    $cid = last_id();
    for ($k = 0; $k < 3; $k++) {
        $start = $tomorrow . ' ' . sprintf('%02d:00:00', 9 + $k * 3);
        $end = date('Y-m-d H:i:s', strtotime($start) + 3600);
        q("INSERT INTO appointments (tenant_id,client_id,professional_id,starts_at,service_ends_at,block_ends_at,
             status,source,total_cents,deposit_cents,created_at)
           VALUES (?,?,?,?,?,?,'confirmed','internal',1000000,500000,?)",
            [$tid, $cid, $pid, $start, $end, $end, now_str()]);
        $aid = last_id(); $apptIds[] = $aid;
        q('INSERT INTO appointment_services (tenant_id,appointment_id,service_id,name_snapshot,price_cents,duration_min,prep_min)
           VALUES (?,?,?,?,1000000,60,0)', [$tid, $aid, $svc, 'Servicio escala']);
    }
}
// Servidor HTTP local.
$cmd = 'cd ' . escapeshellarg($root) . ' && ' . implode(' ', array_map(
    fn($k, $v) => $k . '=' . escapeshellarg($v), array_keys($env), $env))
    . ' php -S 127.0.0.1:' . $port . ' -t public public/index.php >' . escapeshellarg($tmp . '/server.log')
    . ' 2>&1 & echo $!';
$serverPid = (int)trim(shell_exec($cmd));
register_shutdown_function(fn() => $serverPid && shell_exec('kill ' . $serverPid . ' 2>/dev/null'));
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents("$base/salud");
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}
final class Http {
    public array $cookies = [];
    public function __construct(private string $base) {}
    public function req(string $method, string $path, array $data = []): array {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20]);
        if ($this->cookies) curl_setopt($ch, CURLOPT_COOKIE,
            implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies)));
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
        $headers = substr((string)$raw, 0, $hsize); $body = substr((string)$raw, $hsize);
        if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;]*)/mi', $headers, $m, PREG_SET_ORDER))
            foreach ($m as $c) $this->cookies[trim($c[1])] = trim($c[2]);
        $loc = preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? trim($m[1]) : '';
        return ['code' => $code, 'body' => $body, 'loc' => $loc];
    }
    public function csrf(string $path): string {
        $r = $this->req('GET', $path);
        return preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m) ? $m[1] : '';
    }
    public function post(string $path, array $data, string $csrfFrom = '/'): array {
        $data['_csrf'] = $this->csrf($csrfFrom);
        return $this->req('POST', $path, $data);
    }
}
function login(string $role): Http {
    global $base; $h = new Http($base);
    $r = $h->req('GET', '/login');
    preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $h->req('POST', '/login/staging', ['_csrf' => $m[1] ?? '', 'role' => $role]);
    return $h;
}
$ownerH = login('owner'); $recepH = login('reception');

// 1) Agenda filtros/agrupado/paginación
$r = $ownerH->req('GET', '/agenda?fecha=' . $tomorrow);
check('agenda agrupa por profesional y pagina 30', $r['code'] === 200
    && str_contains($r['body'], '90 turno(s)') && str_contains($r['body'], 'página 1 de 3')
    && str_contains($r['body'], 'Escala Pro 1'));
$r = $ownerH->req('GET', '/agenda?fecha=' . $tomorrow . '&profesional=' . $proIds[0]);
check('agenda filtro profesional', str_contains($r['body'], '3 turno(s)')
    && !str_contains($r['body'], 'Escala Clienta 2'));
$r = $ownerH->req('GET', '/agenda?fecha=' . $tomorrow . '&q=' . urlencode('Clienta 5'));
check('agenda buscador', str_contains($r['body'], 'Escala Clienta 5'));
$r = $ownerH->req('GET', '/agenda?fecha=' . $tomorrow . '&estado=cancelled');
check('agenda filtro estado sin resultados', str_contains($r['body'], 'Sin turnos con esos filtros'));
$r = $ownerH->req('GET', '/?estado=confirmed');
check('hoy con filtros responde', $r['code'] === 200 && str_contains($r['body'], 'Filtrar'));

// 2) Reasignación en lote: destino libre vs ocupada
// Pro 31 libre (sin turnos) como destino; pro1 tiene 3 turnos.
q('INSERT INTO professionals (tenant_id,name,active,sort) VALUES (?,?,1,999)', [$tid, 'Escala Reemplazo']);
$reemplazo = last_id();
q('INSERT OR IGNORE INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)', [$tid, $svc, $reemplazo]);
for ($d = 0; $d < 7; $d++) {
    q('INSERT OR REPLACE INTO professional_hours (tenant_id,professional_id,weekday,starts,ends) VALUES (?,?,?,? ,?)',
        [$tid, $reemplazo, $d, '08:00', '20:00']);
}
$r = $recepH->post('/agenda/reasignar', ['desde_profesional' => $proIds[0],
    'hacia_profesional' => $reemplazo, 'fecha' => $tomorrow], '/agenda?fecha=' . $tomorrow);
check('reasignación vista previa sin mutar', str_contains($r['body'], 'vista previa')
    && str_contains($r['body'], 'Se puede reasignar')
    && (int)one('SELECT COUNT(*) AS c FROM appointments WHERE professional_id=? AND date(starts_at)=?',
        [$reemplazo, $tomorrow])['c'] === 0);
preg_match_all('/name="turnos\[\]" value="(\d+)"/', $r['body'], $m);
$r = $recepH->post('/agenda/reasignar', ['step' => 'confirm', 'desde_profesional' => $proIds[0],
    'hacia_profesional' => $reemplazo, 'fecha' => $tomorrow, 'turnos' => $m[1]], '/agenda?fecha=' . $tomorrow);
check('reasignación confirma 3 sin solapar', (int)one(
    'SELECT COUNT(*) AS c FROM appointments WHERE professional_id=? AND date(starts_at)=?',
    [$reemplazo, $tomorrow])['c'] === 3);
$r = $recepH->post('/agenda/reasignar', ['desde_profesional' => $proIds[1],
    'hacia_profesional' => $reemplazo, 'fecha' => $tomorrow], '/agenda?fecha=' . $tomorrow);
check('reasignación detecta conflicto de horario', str_contains($r['body'], 'Conflicto'));

// 3) Equipo filtros/lote/export
$r = $ownerH->req('GET', '/equipo?forma=fixed');
check('equipo filtro forma de pago', $r['code'] === 200 && str_contains($r['body'], 'Sueldo fijo'));
$r = $ownerH->req('GET', '/equipo?q=' . urlencode('Pro 7'));
check('equipo buscador', str_contains($r['body'], 'Escala Pro 7'));
$batchData = ['type' => 'advance', 'method' => 'cash', 'paid_date' => date('Y-m-d'),
    'selected' => [$proIds[2], $proIds[3]],
    'amount' => [$proIds[2] => '1000', $proIds[3] => '2000']];
$r = $ownerH->post('/equipo/lote', $batchData, '/equipo');
check('equipo lote vista previa total', str_contains($r['body'], 'vista previa')
    && str_contains($r['body'], money(300000)));
preg_match('/name="batch" value="([^"]+)"/', $r['body'], $bm);
$r = $ownerH->post('/equipo/lote', $batchData + ['step' => 'confirm', 'batch' => $bm[1] ?? ''], '/equipo');
check('equipo lote registra 2 adelantos', (int)one(
    "SELECT COUNT(*) AS c FROM team_payments WHERE tenant_id=? AND type='advance' AND reason LIKE 'Lote equipo %'",
    [$tid])['c'] === 2);
$r = $ownerH->req('GET', '/equipo/exportar');
check('equipo export CSV dueña registrado', $r['code'] === 200
    && str_contains($r['body'], 'empleada,activa,forma_pago')
    && (int)one("SELECT COUNT(*) AS c FROM audit_log WHERE tenant_id=? AND action='team_exported'", [$tid])['c'] >= 1);
$r = $recepH->req('GET', '/equipo/exportar');
check('equipo export recepción 403', $r['code'] === 403);
$r = $recepH->post('/equipo/lote', $batchData, '/agenda');
check('equipo lote recepción 403', $r['code'] === 403);

// 4) Mi pago historial/arrastre (empleada seed Valentina con pago anterior)
$valen = one("SELECT p.* FROM professionals p WHERE p.tenant_id=? AND p.name='Valentina'", [$tid]);
$empUser = one("SELECT * FROM users WHERE tenant_id=? AND professional_id=? AND role='employee'", [$tid, $valen['id']]);
if (!$empUser) {
    q("INSERT INTO users (tenant_id,professional_id,name,email,password_hash,role,active,created_at)
       VALUES (?,?,?,?,?,'employee',1,?)",
        [$tid, $valen['id'], 'Valentina', 'valen-escala@estudio-ejemplo.test',
         password_hash('escala-clave-123', PASSWORD_DEFAULT), now_str()]);
} else {
    q('UPDATE users SET password_hash=? WHERE id=?',
        [password_hash('escala-clave-123', PASSWORD_DEFAULT), $empUser['id']]);
    $empUser = one('SELECT * FROM users WHERE id=?', [$empUser['id']]);
}
add_ledger($tid, (int)$valen['id'], date('Y-m-d', strtotime('-40 days')), 'bonus', 500000,
    null, null, null, 'Bono mes anterior escala', 'escala-bono-anterior', (int)$owner['id']);
$empH = new Http($base);
$r = $empH->req('GET', '/login');
preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
$empH->req('POST', '/login', ['_csrf' => $m[1] ?? '',
    'email' => $empUser['email'] ?? 'valen-escala@estudio-ejemplo.test', 'password' => 'escala-clave-123']);
$r = $empH->req('GET', '/mi-pago');
check('mi pago arrastre e historial', $r['code'] === 200
    && str_contains($r['body'], 'Arrastre de períodos anteriores')
    && str_contains($r['body'], 'Historial por período'));

// 5) Integraciones paginadas
for ($i = 0; $i < 25; $i++) {
    wa_enqueue($tid, null, '+54 9 11 7000-' . str_pad((string)$i, 4, '0', STR_PAD_LEFT),
        'confirmacion_turno', ['clienta' => 'Escala ' . $i], 'escala-wa-' . $i);
}
$r = $ownerH->req('GET', '/integraciones');
check('integraciones WhatsApp paginado no trunca a 10', $r['code'] === 200
    && str_contains($r['body'], 'mensaje(s) · página 1 de'));
$r = $ownerH->req('GET', '/integraciones?wa_q=' . urlencode('Escala 3'));
check('integraciones buscador WhatsApp', str_contains($r['body'], 'Escala 3'));
$r = $ownerH->req('GET', '/integraciones?mp_estado=approved');
check('integraciones filtro pagos', $r['code'] === 200 && str_contains($r['body'], 'pago(s)'));

// 6) Crédito no se aplica por teléfono en reserva pública
$clientCredit = find_or_create_client($tid, 'Clienta Crédito Escala', '+54 9 11 6111-2222');
grant_client_credit($tid, (int)$clientCredit['id'], 900000, 'Crédito escala', null, null,
    'escala-credito-1', (int)$owner['id']);
$slots = available_slots($tid, [$svc], $proIds[5], 7);
$pub = new Http($base);
$r = $pub->post('/r/estudio-ejemplo/reservar', [
    'name' => 'Impostora', 'phone' => '+54 9 11 6111-2222', 'policy' => '1',
    'servicios' => [$svc], 'use_credit' => '1',
    'slot' => $slots[0]['starts_at'] . '|' . $slots[0]['professional_id'],
], '/login');
$appt = one('SELECT * FROM appointments WHERE tenant_id=? AND client_id=? ORDER BY id DESC LIMIT 1',
    [$tid, $clientCredit['id']]);
check('crédito no se aplica por solo teléfono', $appt && (int)$appt['deposit_paid_cents'] === 0
    && client_credit_summary($tid, (int)$clientCredit['id'])['balance_cents'] === 900000);
$r = $pub->req('GET', '/r/estudio-ejemplo?servicios[]=' . $svc);
check('reserva pública sin crédito pre-marcado y consentimientos granulares',
    !str_contains($r['body'], 'name="use_credit"')
    && str_contains($r['body'], 'name="whatsapp_cuidado"')
    && str_contains($r['body'], 'name="whatsapp_promos"'));

// 7) Disponibilidad sin N+1: tiempo con 30 profesionales
$t0 = microtime(true);
$slots = available_slots($tid, [$svc], null, 7);
$elapsed = microtime(true) - $t0;
check('disponibilidad salón grande rápida', $slots && $elapsed < 0.8,
    count($slots) . ' slots en ' . round($elapsed, 3) . 's');

// 8) Ficha empleada: histórico eterno no, próximo sí
$oldClient = find_or_create_client($tid, 'Clienta Antigua', '+54 9 11 6222-3333');
$oldStart = date('Y-m-d H:i:s', strtotime('-200 days'));
q("INSERT INTO appointments (tenant_id,client_id,professional_id,starts_at,service_ends_at,block_ends_at,
     status,source,total_cents,deposit_cents,created_at)
   VALUES (?,?,?,?,?,?,'completed','internal',100,50,?)",
    [$tid, $oldClient['id'], $valen['id'], $oldStart, $oldStart, $oldStart, now_str()]);
$empArr = one('SELECT * FROM users WHERE tenant_id=? AND professional_id=? AND role=\'employee\' ORDER BY id LIMIT 1',
    [$tid, $valen['id']]);
$throws = false;
try { care_client_for_user($empArr, (int)$oldClient['id']); } catch (DomainException) { $throws = true; }
check('empleada sin ficha por turno histórico', $throws);
$newClient = find_or_create_client($tid, 'Clienta Próxima', '+54 9 11 6333-4444');
$newStart = date('Y-m-d H:i:s', strtotime('+3 days'));
q("INSERT INTO appointments (tenant_id,client_id,professional_id,starts_at,service_ends_at,block_ends_at,
     status,source,total_cents,deposit_cents,created_at)
   VALUES (?,?,?,?,?,?,'confirmed','internal',100,50,?)",
    [$tid, $newClient['id'], $valen['id'], $newStart, $newStart, $newStart, now_str()]);
check('empleada con ficha por turno próximo',
    care_client_for_user($empArr, (int)$newClient['id'])['id'] == $newClient['id']);

// 9) WhatsApp granular
$waClient = find_or_create_client($tid, 'Clienta WA Escala', '+54 9 11 6444-5555');
wa_set_opt_ins($tid, (int)$waClient['id'], $waClient['phone'], ['transactional'], 'escala_test');
$okMsg = wa_enqueue($tid, (int)$waClient['id'], $waClient['phone'], 'confirmacion_turno',
    ['clienta' => 'WA'], 'escala-wa-transaccional');
$careMsg = wa_enqueue($tid, (int)$waClient['id'], $waClient['phone'], 'mantenimiento_turno',
    ['clienta' => 'WA'], 'escala-wa-mantenimiento-sin-optin');
$promoMsg = wa_enqueue($tid, (int)$waClient['id'], $waClient['phone'], 'promocion',
    ['clienta' => 'WA'], 'escala-wa-promo-sin-optin');
check('WhatsApp transaccional con su opt-in', $okMsg['status'] === 'queued');
check('mantenimiento exige opt-in de cuidado', $careMsg['status'] === 'failed'
    && str_contains((string)$careMsg['last_error'], 'care'));
check('promoción exige opt-in marketing', $promoMsg['status'] === 'failed'
    && str_contains((string)$promoMsg['last_error'], 'marketing'));
wa_set_opt_ins($tid, (int)$waClient['id'], $waClient['phone'], ['care'], 'escala_test');
$careMsg2 = wa_enqueue($tid, (int)$waClient['id'], $waClient['phone'], 'mantenimiento_turno',
    ['clienta' => 'WA'], 'escala-wa-mantenimiento-con-optin');
check('mantenimiento con opt-in de cuidado encola', $careMsg2['status'] === 'queued');
wa_set_opt_in($tid, (int)$waClient['id'], $waClient['phone'], false, 'escala_test_baja');
check('baja corta todas las categorías', wa_contact_consent(
    wa_contact($tid, (int)$waClient['id'], $waClient['phone']), 'care') === 'opted_out');

echo "\nResultado escala: $pass OK, $fail FAIL\n";
exit($fail ? 1 : 0);
