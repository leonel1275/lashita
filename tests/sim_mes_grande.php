<?php
declare(strict_types=1);

// ============================================================================
// SIMULACIÓN MES GRANDE — Lashita
// Harness reproducible, 100% local: SQLite aislado en /tmp, tenant rotulado
// "SIMULACIÓN mes grande", MercadoPago y WhatsApp FAKE (nada real sale).
//
// Uso:  php tests/sim_mes_grande.php [salida.json]
//       SIM_GRANDE_SEED=123 php tests/sim_mes_grande.php
//       SIM_GRANDE_KEEP=1  php tests/sim_mes_grande.php   (conserva la DB tmp)
// Salida: JSON por stdout (progreso por STDERR). Exit != 0 si falla una
// conciliación P0 o hubo errores inesperados; 2 si el harness explota.
//
// Escala objetivo: 30 empleadas (10 percent / 8 fixed / 7 mixed / 5 rent),
// 1500 clientas, 30 días de mes + cola futura, ~3600 turnos, ~2800 ventas,
// 80 SKUs (40 uso / 40 venta).
//
// Fechas (decisión declarada): el mes simulado es PASADO (hoy-35 .. hoy-6)
// para que seguimiento 48h y mantenimiento (next_appointment) queden
// vencidos de verdad y jobs_run() los procese; la cola futura (hoy+2..+8)
// ejercita recordatorios, cancelación >24h, reprogramación y lista de
// espera (que exigen starts_at > now). OJO: caja, ledger y ventas usan la
// fecha REAL de hoy en el código (register_sale_payment/sync_sale_commission
// hardcodean date('Y-m-d')), así que la conciliación de caja es por tenant
// total, no por día del mes simulado. Los gastos sí se fechan en el mes
// (add_cash_movement acepta fecha). "Viajes en el tiempo" del harness,
// declarados en el JSON: backdate de created_at (señas vencidas), de
// expires_at (intenciones MP y ofertas) y de due_at de algunos recordatorios.
//
// Rendimiento: clientas/empleadas/horarios/contactos WA por bulk SQL en una
// transacción; turnos, señas, ventas, pagos, stock y liquidaciones por las
// funciones reales. SQLite con journal en memoria (es una DB descartable).
// ============================================================================

$root = dirname(__DIR__);
$outFile = $argv[1] ?? '';
$seed = (int)(getenv('SIM_GRANDE_SEED') ?: 20261214);
$keepDb = getenv('SIM_GRANDE_KEEP') === '1';
$tmpDir = sys_get_temp_dir() . '/lashita-sim-grande-' . getmypid();
@mkdir($tmpDir, 0777, true);
$dbFile = $tmpDir . '/sim.sqlite';
@unlink($dbFile);

foreach ([
    'LASHITA_ENV' => 'test',
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_INTEGRATIONS_MODE' => 'fake',
    'LASHITA_BASE_URL' => 'http://127.0.0.1/sim-grande',
    'LASHITA_MP_WEBHOOK_SECRET' => 'sim-grande-mp',
    'LASHITA_WA_APP_SECRET' => 'sim-grande-wa',
    'LASHITA_INTEGRATION_ENCRYPTION_KEY' => base64_encode(str_repeat('s', 32)),
    'LASHITA_BACKUP_DIR' => $tmpDir . '/backups',
] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }

require $root . '/src/bootstrap.php';
foreach (['schema', 'layout', 'auth', 'booking', 'money', 'care', 'integrations', 'jobs'] as $f) {
    require $root . "/src/$f.php";
}

// ---------- utilidades del harness ----------
$tStart = microtime(true);
$phases = [];
$phaseT = microtime(true);
function phase(string $name): void
{
    global $phases, $phaseT;
    $now = microtime(true);
    $phases[$name] = round($now - $phaseT, 3);
    $phaseT = $now;
    fwrite(STDERR, "[sim-grande] fase $name: {$phases[$name]}s\n");
}
// RNG determinista propio (xorshift32): misma semilla => mismos sorteos.
$rngState = $seed !== 0 ? $seed : 1;
function rnd(): int
{
    global $rngState;
    $x = $rngState & 0xFFFFFFFF;
    $x ^= ($x << 13) & 0xFFFFFFFF;
    $x ^= $x >> 17;
    $x ^= ($x << 5) & 0xFFFFFFFF;
    $rngState = $x & 0xFFFFFFFF;
    return $rngState;
}
function rndInt(int $min, int $max): int { return $min + (rnd() % ($max - $min + 1)); }
function chance(float $p): bool { return (rnd() % 100000) < (int)($p * 100000); }
function pick(array $arr): mixed { return $arr[rnd() % count($arr)]; }

$cnt = [];
function inc(string $k, int $n = 1): void { global $cnt; $cnt[$k] = ($cnt[$k] ?? 0) + $n; }
$errors = [];
$errorCount = 0;
function noteError(string $ctx, Throwable $e): void
{
    global $errors, $errorCount;
    $errorCount++;
    if (count($errors) < 50) $errors[] = ['contexto' => $ctx, 'error' => $e->getMessage()];
    fwrite(STDERR, "[sim-grande] ERROR $ctx: {$e->getMessage()}\n");
}
// Bulk insert con prepared statement reutilizado (solo datos de setup).
function bulk(string $table, array $cols, array $rows): void
{
    if (!$rows) return;
    $sql = "INSERT INTO $table (" . implode(',', $cols) . ') VALUES ('
        . implode(',', array_fill(0, count($cols), '?')) . ')';
    $st = db()->prepare($sql);
    foreach ($rows as $r) $st->execute($r);
}
function q1(string $sql, array $p = []): int
{
    $r = one($sql, $p);
    return (int)($r['v'] ?? 0);
}
function byStatus(string $table, int $tid, string $col = 'status'): array
{
    $out = [];
    foreach (all("SELECT $col AS k, COUNT(*) AS c FROM $table WHERE tenant_id = ? GROUP BY $col ORDER BY $col", [$tid]) as $r) {
        $out[(string)$r['k']] = (int)$r['c'];
    }
    return $out;
}

$checks = [];
function check(string $id, string $sev, bool $ok, mixed $esperado, mixed $obtenido, string $detalle = ''): void
{
    global $checks;
    $checks[] = ['id' => $id, 'severidad' => $sev, 'ok' => $ok,
        'esperado' => $esperado, 'obtenido' => $obtenido, 'detalle' => $detalle];
    if (!$ok) fwrite(STDERR, "[sim-grande] CHECK $sev $id FALLA esperado=" . json_encode($esperado)
        . ' obtenido=' . json_encode($obtenido) . " $detalle\n");
}

$proofFiles = [];       // comprobantes creados en storage real: se borran al final
$findings = [];         // hallazgos/bugs detectados (con evidencia numérica)
$exitCode = 0;
$result = null;

try {
    migrate();
    try {
        db()->exec('PRAGMA journal_mode = MEMORY');
        db()->exec('PRAGMA synchronous = OFF');
        db()->exec('PRAGMA temp_store = MEMORY');
        db()->exec('PRAGMA cache_size = -64000');
    } catch (Throwable) { /* pragmas de rendimiento, no críticos */ }
    wa_ensure_templates();
    phase('migrate');

    // ================= SETUP: tenant, salón, equipo, clientas, stock ========
    $today = date('Y-m-d');
    $simStart = date('Y-m-d', strtotime($today . ' -35 days'));
    $simEnd = date('Y-m-d', strtotime($today . ' -6 days'));   // 30 días inclusive
    $feriado = date('Y-m-d', strtotime($simStart . ' +14 days'));

    q('INSERT INTO tenants (slug,name,status,created_at) VALUES (?,?,?,?)',
        ['simulacion-mes-grande', 'SIMULACIÓN mes grande — salón ficticio, sin clientas reales', 'active', now_str()]);
    $tid = last_id();
    q('INSERT INTO branches (tenant_id,name) VALUES (?,?)', [$tid, 'Sucursal SIMULACIÓN']);
    $branchId = last_id();
    salon_settings($tid);
    q('UPDATE salon_settings SET booking_window_days=30, deposit_percent=30, cancel_hours=24,
       resources_count=30, resource_name=?, no_show_threshold=1, no_show_deposit_percent=100,
       followup_hours=48, guarantee_days=7, policy_text=? WHERE tenant_id=?',
        ['camillas', 'Política SIMULACIÓN: seña 30%, cancelación 24 h.', $tid]);
    mp_connection($tid);
    wa_settings($tid);
    // Cupo WA alto para el mes (el cupo se prueba aparte, al final).
    q('UPDATE wa_settings SET status=?, monthly_quota=100000 WHERE tenant_id=?', ['connected', $tid]);

    $hash = password_hash('sim-grande-clave', PASSWORD_DEFAULT); // un solo bcrypt, reutilizado
    $rows = [];
    for ($d = 0; $d < 7; $d++) $rows[] = [$tid, $d, '08:00', '21:00', 0]; // abre los 7 días
    bulk('opening_hours', ['tenant_id', 'weekday', 'opens', 'closes', 'closed'], $rows);
    // Feriado: bloqueo de todo el salón ese día.
    q('INSERT INTO blocks (tenant_id,professional_id,starts_at,ends_at,reason) VALUES (?,NULL,?,?,?)',
        [$tid, $feriado . ' 00:00:00', $feriado . ' 23:59:59', 'Feriado SIMULACIÓN']);

    // 30 empleadas: 10 percent, 8 fixed, 7 mixed, 5 rent (tipos de money.php).
    $types = array_merge(array_fill(0, 10, 'percent'), array_fill(0, 8, 'fixed'),
        array_fill(0, 7, 'mixed'), array_fill(0, 5, 'rent'));
    $proRows = []; $userRows = [];
    // Dueña + recepción (sin profesional asociada la recepción; la dueña es la pro 1).
    for ($i = 0; $i < 30; $i++) {
        $proRows[] = [$tid, $branchId, 'SIM Empleada ' . ($i + 1) . ' (' . $types[$i] . ')',
            'Especialidad SIM', 1, $i + 1];
    }
    tx(function () use ($proRows) {
        bulk('professionals', ['tenant_id', 'branch_id', 'name', 'specialty_public', 'active', 'sort'], $proRows);
    });
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? ORDER BY sort', [$tid]);
    $proIds = array_map(fn($p) => (int)$p['id'], $pros);
    // Alta tardía: pros 29 y 30 (índices 28,29) entran el día 10 del mes.
    // Baja: pro índice 7 trabaja hasta el día 22.
    $altaTardia = [$proIds[28] => date('Y-m-d', strtotime($simStart . ' +9 days')),
                   $proIds[29] => date('Y-m-d', strtotime($simStart . ' +9 days'))];
    $bajaPro = $proIds[7];
    $bajaHasta = date('Y-m-d', strtotime($simStart . ' +21 days'));
    // Licencias: 3 empleadas, 3 días cada una (bloqueo + asistencia leave).
    $licencias = [];
    foreach ([2, 12, 20] as $idx) {
        $from = date('Y-m-d', strtotime($simStart . ' +' . (5 + $idx % 10) . ' days'));
        $licencias[$proIds[$idx]] = [$from, date('Y-m-d', strtotime($from . ' +2 days'))];
        q('INSERT INTO blocks (tenant_id,professional_id,starts_at,ends_at,reason) VALUES (?,?,?,?,?)',
            [$tid, $proIds[$idx], $from . ' 00:00:00',
             date('Y-m-d', strtotime($from . ' +2 days')) . ' 23:59:59', 'Licencia SIMULACIÓN']);
    }

    $userRows[] = [$tid, $branchId, $proIds[0], 'SIM Dueña', 'duena@sim-grande.test', $hash, 'owner', 1, 0, now_str()];
    $userRows[] = [$tid, $branchId, null, 'SIM Recepción', 'recepcion@sim-grande.test', $hash, 'reception', 1, 0, now_str()];
    foreach ($pros as $i => $p) {
        $userRows[] = [$tid, $branchId, (int)$p['id'], 'SIM Empleada ' . ($i + 1),
            'emp' . ($i + 1) . '@sim-grande.test', $hash, 'employee', 1, 0, now_str()];
    }
    $hourRows = []; $attRows = [];
    foreach ($pros as $p) {
        for ($d = 0; $d < 7; $d++) {
            $hourRows[] = [$tid, (int)$p['id'], $d, '08:00', '21:00', '13:00', '14:00'];
        }
    }
    // Asistencia del mes: present / absent (2%) / leave (licencia). Afecta fijo.
    for ($day = 0; $day < 30; $day++) {
        $date = date('Y-m-d', strtotime($simStart . " +$day days"));
        foreach ($pros as $p) {
            $pid = (int)$p['id'];
            $st = 'present';
            if (isset($licencias[$pid]) && $date >= $licencias[$pid][0] && $date <= $licencias[$pid][1]) $st = 'leave';
            elseif ($date === $feriado) $st = 'leave';
            elseif (chance(0.02)) $st = 'absent';
            $attRows[] = [$tid, $pid, $date, $st, 'SIM', null, now_str()];
        }
    }
    tx(function () use ($userRows, $hourRows, $attRows) {
        bulk('users', ['tenant_id', 'branch_id', 'professional_id', 'name', 'email', 'password_hash',
            'role', 'active', 'must_change_password', 'created_at'], $userRows);
        bulk('professional_hours', ['tenant_id', 'professional_id', 'weekday', 'starts', 'ends',
            'break_start', 'break_end'], $hourRows);
        bulk('attendance', ['tenant_id', 'professional_id', 'work_date', 'status', 'note',
            'created_by', 'created_at'], $attRows);
    });
    $owner = one("SELECT * FROM users WHERE tenant_id=? AND role='owner'", [$tid]);
    $recep = one("SELECT * FROM users WHERE tenant_id=? AND role='reception'", [$tid]);

    // Acuerdos por la función real save_agreement().
    $periods = ['monthly', 'biweekly', 'weekly'];
    foreach ($pros as $i => $p) {
        $type = $types[$i];
        $validFrom = $altaTardia[(int)$p['id']] ?? date('Y-m-d', strtotime($simStart . ' -5 days'));
        $period = $periods[$i % 3];
        $perFactor = $period === 'weekly' ? 0.25 : ($period === 'biweekly' ? 0.5 : 1.0);
        save_agreement($owner, (int)$p['id'], [
            'type' => $type,
            'service_percent_bp' => $type === 'percent' ? 3000 + ($i % 5) * 300
                : ($type === 'mixed' ? 1500 + ($i % 4) * 250 : 0),
            'product_percent_bp' => $type === 'percent' ? 1000 : ($type === 'mixed' ? 800 : 0),
            'fixed_cents' => (int)(($type === 'fixed' ? 90000000 + ($i % 6) * 10000000
                : ($type === 'mixed' ? 50000000 + ($i % 5) * 7500000 : 0)) * $perFactor),
            'rent_cents' => (int)(($type === 'rent' ? 25000000 + ($i % 5) * 5000000 : 0) * $perFactor),
            'period' => $period, 'pay_day' => 1 + ($i % 10),
            'valid_from' => $validFrom, 'supplies_by' => $type === 'rent' ? 'employee' : 'salon',
        ]);
    }
    q('UPDATE agreements SET valid_to = ? WHERE tenant_id = ? AND professional_id = ?',
        [$bajaHasta, $tid, $bajaPro]); // baja: no hay función de cierre de acuerdo

    // Servicios SIM (precios ficticios), ciclos de mantenimiento variados.
    q('INSERT INTO categories (tenant_id,name,sort,active) VALUES (?,?,1,1)', [$tid, 'Servicios SIM']);
    $catId = last_id();
    $svcDef = [ // nombre, duración, prep, precio cents, ciclo mantenimiento días
        ['Corte SIM', 45, 5, 2200000, 28], ['Color SIM', 90, 10, 5800000, 21],
        ['Balayage SIM', 90, 10, 8500000, 28], ['Nutrición SIM', 45, 5, 1900000, 14],
        ['Alisado SIM', 75, 10, 7200000, 28], ['Manicura SIM', 60, 5, 1600000, 14],
        ['Pestañas SIM', 75, 10, 4500000, 21], ['Cejas SIM', 45, 5, 1200000, 0],
    ];
    $svcIds = [];
    foreach ($svcDef as $i => $s) {
        q('INSERT INTO services (tenant_id,category_id,name,description,duration_min,prep_min,
           price_cents,maintenance_cycle_days,active,sort) VALUES (?,?,?,?,?,?,?,?,1,?)',
            [$tid, $catId, $s[0], 'Servicio simulado', $s[1], $s[2], $s[3], $s[4], $i + 1]);
        $svcIds[] = last_id();
    }
    $spRows = [];
    foreach ($svcIds as $sid) foreach ($proIds as $pid) $spRows[] = [$tid, $sid, $pid];
    tx(fn() => bulk('service_professionals', ['tenant_id', 'service_id', 'professional_id'], $spRows));
    $shortSvc = [$svcIds[0], $svcIds[3], $svcIds[7]]; // 45 min: multi-servicio entra en el hueco

    // 1500 clientas bulk + contactos WA bulk (90% opt-in, 5% opt-out, 5% unknown)
    // + perfiles con maintenance_days para 300.
    $clientRows = []; $waRows = []; $profileRows = [];
    for ($i = 1; $i <= 1500; $i++) {
        $phone = '+54 9 11 6' . str_pad((string)(100000 + $i), 7, '0', STR_PAD_LEFT);
        $clientRows[] = [$tid, 'SIM Clienta ' . $i, $phone, null, now_str()];
    }
    tx(fn() => bulk('clients', ['tenant_id', 'name', 'phone', 'email', 'created_at'], $clientRows));
    $clients = all('SELECT id, phone FROM clients WHERE tenant_id = ? ORDER BY id', [$tid]);
    $clientIds = array_map(fn($c) => (int)$c['id'], $clients);
    foreach ($clients as $i => $c) {
        $mod = $i % 20;
        $status = $mod === 18 ? 'opted_out' : ($mod === 19 ? 'unknown' : 'opted_in');
        // Consentimiento granular simulado: quien aceptó, aceptó las 3 categorías.
        $waRows[] = [$tid, (int)$c['id'], wa_normalize_phone($c['phone']), $status,
            $status, $status, $status,
            $status === 'opted_in' ? now_str() : null, 'sim_grande',
            $status === 'opted_out' ? now_str() : null, now_str(), now_str()];
        if ($i % 5 === 0) {
            $profileRows[] = [$tid, (int)$c['id'], pick([14, 21, 28]), now_str()];
        }
    }
    tx(function () use ($waRows, $profileRows, $owner) {
        bulk('wa_contacts', ['tenant_id', 'client_id', 'phone_e164', 'opt_in_status',
            'opt_in_transactional', 'opt_in_care', 'opt_in_marketing', 'opt_in_at',
            'opt_in_source', 'opt_out_at', 'created_at', 'updated_at'], $waRows);
        $rows = array_map(fn($r) => [$r[0], $r[1], $r[2], $owner['id'], $r[3]], $profileRows);
        bulk('client_profiles', ['tenant_id', 'client_id', 'maintenance_days', 'updated_by', 'updated_at'], $rows);
    });

    // Crédito inicial a favor para 500 clientas (función real).
    for ($i = 0; $i < 500; $i++) {
        grant_client_credit($tid, $clientIds[$i * 3], rndInt(200000, 1500000),
            'Crédito SIM inicial', null, null, 'sim-grande-credit-grant-' . $i, (int)$recep['id']);
        inc('creditos_otorgados');
    }
    // Crédito que va a vencer (se prueba expire_client_credits al final).
    for ($i = 0; $i < 20; $i++) {
        grant_client_credit($tid, $clientIds[1400 + $i], 300000, 'Crédito SIM por vencer',
            null, null, 'sim-grande-credit-expire-' . $i, (int)$recep['id'],
            date('Y-m-d H:i:s', time() - 3600));
    }

    // Stock: 80 SKUs por la función real (40 uso / 40 venta).
    $useSkus = []; $saleSkus = []; $skuPrice = [];
    for ($i = 1; $i <= 40; $i++) {
        $useSkus[] = (int)care_stock_create($owner, "Insumo uso SIM $i", 'use', 'unidad', 600, 20)['id'];
        $item = care_stock_create($owner, "Producto venta SIM $i", 'sale', 'unidad', 250, 10);
        $saleSkus[] = (int)$item['id'];
        $skuPrice[(int)$item['id']] = 800000 + ($i % 10) * 150000;
    }
    // Apertura de caja de hoy (los cobros reales caen hoy: ver cabecera).
    cash_session_for($tid, $today, true, (int)$owner['id'], 5000000);
    phase('setup');

    // ================= helpers de turno / seña / venta ======================
    $seq = 0;
    $pendingApptIds = [];      // señas sin pagar (para vencer en jobs)
    $partialSales = [];        // ventas con deuda
    $voidCandidates = [];
    $mpFinalSales = [];        // [sale_id, intent]
    $noShowDebtExpected = [];  // client_id => cents (deuda registrada en no-show)
    $creditFirst = ['casos' => 0, 'diferencia_cents' => 0];
    $proofTmp = $tmpDir . '/comprobante.png';
    file_put_contents($proofTmp, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));

    // Reprogramación: no hay función de dominio; se replica la lógica exacta
    // de action_move_appointment (pages/panel.php): slot_is_free(ignore id)
    // + UPDATE + audit. Devuelve true si movió.
    $moveAppt = function (array $appt, string $newStart) use ($tid, $recep): bool {
        $serviceIds = array_map(fn($r) => (int)$r['service_id'], all(
            'SELECT service_id FROM appointment_services WHERE appointment_id=? AND service_id IS NOT NULL',
            [$appt['id']]));
        $calc = total_block_minutes($tid, services_by_ids($tid, $serviceIds), (int)$appt['professional_id']);
        $blockEnd = date('Y-m-d H:i:s', strtotime($newStart) + $calc['block_min'] * 60);
        $serviceEnd = date('Y-m-d H:i:s', strtotime($newStart) + $calc['service_min'] * 60);
        if (!slot_is_free($tid, (int)$appt['professional_id'], $newStart, $blockEnd, (int)$appt['id'])) {
            return false;
        }
        q('UPDATE appointments SET starts_at=?, service_ends_at=?, block_ends_at=? WHERE id=? AND tenant_id=?',
            [$newStart, $serviceEnd, $blockEnd, $appt['id'], $tid]);
        audit($tid, (int)$recep['id'], 'appointment_moved', 'appointment', (int)$appt['id'],
            ['to' => $newStart, 'sim' => 'mes_grande']);
        return true;
    };

    // Seña: MP fake aprobado / rechazado con reintento / pendiente / crédito.
    $payDeposit = function (array $appt, bool $forceApprove = false)
        use ($tid, &$creditFirst): array {
        $aid = (int)$appt['id'];
        $deposit = (int)$appt['deposit_cents'];
        if ($deposit <= 0) return $appt;
        // Crédito primero + resto por MP (ejercita apply_credit_to_appointment).
        if (!$forceApprove && chance(0.12)) {
            $bal = q1('SELECT credit_cents AS v FROM clients WHERE id=?', [$appt['client_id']]);
            if ($bal > 0) {
                $want = min($bal, (int)($deposit * 0.6));
                $applied = apply_credit_to_appointment($appt, $want, null);
                if ($applied > 0) {
                    inc('senas_con_credito_previo');
                    $rest = $deposit - $applied;
                    if ($rest > 0) {
                        $intent = mp_create_intent($tid, 'deposit', $aid, null, $rest);
                        mp_apply_payment(mp_payment_payload_from_intent($intent, 'approved'));
                        inc('senas_mp_aprobadas');
                    }
                    $fresh = one('SELECT * FROM appointments WHERE id=?', [$aid]);
                    // Esperado: crédito + resto MP = seña completa.
                    if ((int)$fresh['deposit_paid_cents'] !== $deposit) {
                        $creditFirst['casos']++;
                        $creditFirst['diferencia_cents'] += $deposit - (int)$fresh['deposit_paid_cents'];
                    }
                    return $fresh;
                }
            }
        }
        $intent = mp_create_intent($tid, 'deposit', $aid, null, $deposit);
        $roll = $forceApprove ? 0 : rndInt(1, 100);
        if ($roll <= 88) {
            mp_apply_payment(mp_payment_payload_from_intent($intent, 'approved'));
            inc('senas_mp_aprobadas');
            if (chance(0.05)) { // webhook duplicado: no debe duplicar nada
                mp_apply_payment(mp_payment_payload_from_intent($intent, 'approved'));
                inc('senas_mp_duplicadas_idempotentes');
            }
        } elseif ($roll <= 95) {
            mp_apply_payment(mp_payment_payload_from_intent($intent, 'rejected'));
            inc('senas_mp_rechazadas');
            if (chance(0.70)) { // reintenta con otra intención y paga
                $retry = mp_create_intent($tid, 'deposit', $aid, null, $deposit);
                mp_apply_payment(mp_payment_payload_from_intent($retry, 'approved'));
                inc('senas_mp_reintento_aprobado');
            }
        } else {
            inc('senas_mp_pendientes');
        }
        return one('SELECT * FROM appointments WHERE id=?', [$aid]);
    };

    $transferOpts = function () use ($recep, $proofTmp): array {
        if (chance(0.25)) { // comprobante adjunto real (archivo tmp, se borra al final)
            return ['proof_file' => ['error' => UPLOAD_ERR_OK, 'size' => filesize($proofTmp),
                'tmp_name' => $proofTmp, 'name' => 'comprobante-sim.png'],
                'proof_verified' => chance(0.6)];
        }
        return ['proof_without_reason' => 'Transferencia SIM verificada en app',
            'proof_authorized_by' => (int)$recep['id']];
    };

    // Venta completa de un turno por funciones reales.
    $doSale = function (array $appt) use ($tid, $owner, $recep, $saleSkus, $useSkus, $skuPrice,
        $transferOpts, &$partialSales, &$voidCandidates, &$mpFinalSales): void {
        $extras = []; $productSku = null; $productQty = 0;
        if (chance(0.38)) {
            $productSku = pick($saleSkus);
            $productQty = chance(0.2) ? 2 : 1;
            $unit = $skuPrice[$productSku];
            $extras[] = ['kind' => 'product',
                'name' => 'Producto venta SIM ' . (array_search($productSku, $saleSkus, true) + 1),
                'qty' => $productQty, 'unit' => $unit, 'total' => $unit * $productQty];
        }
        $discount = chance(0.12) ? rndInt(100000, 400000) : 0;
        $tip = chance(0.35) ? rndInt(50000, 300000) : 0;
        $sale = create_sale_for_appointment(chance(0.2) ? $owner : $recep, $appt, $extras,
            $discount, $tip, (int)$appt['deposit_paid_cents'], $discount ? 'Promo SIM' : '');
        inc('ventas_creadas');
        if ($discount) inc('ventas_con_descuento');
        if ($tip) inc('ventas_con_propina');
        if ($productSku) {
            inc('ventas_con_producto');
            care_stock_adjust($recep, $productSku, -$productQty, 'sale',
                'Venta SIM #' . $sale['id']);
            inc('stock_mov_venta');
        }
        if (chance(0.40)) { // consumo de insumo
            care_stock_adjust($recep, pick($useSkus), -rndInt(1, 3), 'use',
                'Consumo SIM turno #' . $appt['id']);
            inc('stock_mov_uso');
        }
        $saleId = (int)$sale['id'];
        if ((int)$sale['deposit_applied_cents'] > 0) {
            register_sale_payment($sale, 'deposit', (int)$sale['deposit_applied_cents'],
                'sim-grande-dep-' . $saleId, (int)$recep['id']);
            inc('pagos_sena_aplicada');
        }
        $sale = one('SELECT * FROM sales WHERE id=?', [$saleId]);
        $due = (int)$sale['total_due_cents'] - (int)$sale['collected_cents'];
        if ($due <= 0) { inc('ventas_cubiertas_por_sena'); return; }

        $roll = rndInt(1, 100);
        $methodUsed = '';
        if ($roll <= 8) {           // deuda parcial
            register_sale_payment($sale, 'cash', max(1, (int)($due * 0.5)),
                'sim-grande-part-' . $saleId, (int)$recep['id']);
            $partialSales[] = $saleId;
            inc('ventas_deuda_parcial'); $methodUsed = 'deuda';
        } elseif ($roll <= 18) {    // link "Terminé"
            $link = create_payment_link($sale, (int)$recep['id']);
            resolve_payment_link($tid, (int)$link['id'], 'approved', (int)$recep['id']);
            if (chance(0.3)) resolve_payment_link($tid, (int)$link['id'], 'approved', (int)$recep['id']);
            inc('pagos_link'); $methodUsed = 'link';
        } elseif ($roll <= 26) {    // MercadoPago final fake
            $intent = mp_create_intent($tid, 'final', null, $saleId, $due);
            mp_apply_payment(mp_payment_payload_from_intent($intent, 'approved'));
            if (chance(0.3)) mp_apply_payment(mp_payment_payload_from_intent($intent, 'approved'));
            $mpFinalSales[] = [$saleId, $intent];
            inc('pagos_mp_final'); $methodUsed = 'mercadopago';
        } elseif ($roll <= 34) {    // crédito a favor + resto efectivo
            $bal = q1('SELECT credit_cents AS v FROM clients WHERE id=?', [$sale['client_id']]);
            if ($bal > 0) {
                $amount = min($bal, (int)($due * 0.6));
                try {
                    register_sale_payment($sale, 'credit', $amount,
                        'credit-sale-' . $saleId, (int)$recep['id']);
                    inc('pagos_credito'); $methodUsed = 'credit';
                } catch (DomainException $e) {
                    // Saldo en ficha incluye crédito vencido aún no expirado:
                    // consume_client_credit no lo puede usar. Cae a efectivo.
                    inc('credito_no_aplicable_vencido');
                    $methodUsed = 'cash';
                }
                $sale = one('SELECT * FROM sales WHERE id=?', [$saleId]);
                $due = (int)$sale['total_due_cents'] - (int)$sale['collected_cents'];
                if ($due > 0) {
                    register_sale_payment($sale, 'cash', $due,
                        'sim-grande-cash-' . $saleId, (int)$recep['id']);
                }
            } else {
                register_sale_payment($sale, 'cash', $due,
                    'sim-grande-cash-' . $saleId, (int)$recep['id']);
                $methodUsed = 'cash';
            }
        } elseif ($roll <= 54) {    // dividido efectivo + transferencia
            $half = (int)($due / 2);
            register_sale_payment($sale, 'cash', $half,
                'sim-grande-cash-' . $saleId, (int)$recep['id']);
            $sale = one('SELECT * FROM sales WHERE id=?', [$saleId]);
            $rest = (int)$sale['total_due_cents'] - (int)$sale['collected_cents'];
            $pay = register_sale_payment($sale, 'transfer', $rest,
                'sim-grande-tr-' . $saleId, (int)$recep['id'], '', $transferOpts());
            if (($pay['proof_status'] ?? '') === 'pending_verification' && chance(0.7)) {
                verify_transfer_proof($recep, (int)$pay['id']);
                inc('comprobantes_verificados');
            }
            inc('pagos_divididos'); $methodUsed = 'dividido';
        } elseif ($roll <= 74) {    // efectivo
            register_sale_payment($sale, 'cash', $due,
                'sim-grande-cash-' . $saleId, (int)$recep['id']);
            inc('pagos_efectivo'); $methodUsed = 'cash';
        } else {                    // transferencia
            $pay = register_sale_payment($sale, 'transfer', $due,
                'sim-grande-tr-' . $saleId, (int)$recep['id'], '', $transferOpts());
            if (($pay['proof_status'] ?? '') === 'pending_verification' && chance(0.7)) {
                verify_transfer_proof($recep, (int)$pay['id']);
                inc('comprobantes_verificados');
            }
            inc('pagos_transferencia'); $methodUsed = 'transfer';
        }
        // Candidatas a anulación posterior: cerradas, sin producto ni crédito.
        $fresh = one('SELECT status FROM sales WHERE id=?', [$saleId]);
        if ($fresh['status'] === 'closed' && !$productSku
            && in_array($methodUsed, ['cash', 'transfer', 'dividido'], true)) {
            $voidCandidates[] = $saleId;
        }
    };

    // ================= MES SIMULADO (30 días pasados) ========================
    $slotsBase = ['08:30', '10:30', '14:30', '16:30'];
    $svcWeights = [0, 0, 1, 2, 3, 3, 4, 5, 6, 7, 0, 3, 5, 6];
    for ($day = 0; $day < 30; $day++) {
        $date = date('Y-m-d', strtotime($simStart . " +$day days"));
        if ($date === $feriado) {
            // Intentos en feriado: el bloqueo debe rechazarlos.
            for ($k = 0; $k < 5; $k++) {
                try {
                    create_appointment($tid, pick($clientIds), pick($proIds), [$svcIds[0]],
                        $date . ' 10:30:00', 'online', null, true);
                    inc('feriado_aceptados_INESPERADO');
                } catch (DomainException) { inc('feriado_rechazados'); }
            }
            continue;
        }
        $absentToday = array_map(fn($r) => (int)$r['professional_id'], all(
            "SELECT professional_id FROM attendance WHERE tenant_id=? AND work_date=? AND status='absent'",
            [$tid, $date]));
        foreach ($pros as $p) {
            $pid = (int)$p['id'];
            if (isset($altaTardia[$pid]) && $date < $altaTardia[$pid]) continue;
            if ($pid === $bajaPro && $date > $bajaHasta) continue;
            if (isset($licencias[$pid]) && $date >= $licencias[$pid][0] && $date <= $licencias[$pid][1]) continue;
            if (in_array($pid, $absentToday, true)) { inc('pro_dias_ausente'); continue; }
            $slots = $slotsBase;
            if (chance(0.36)) $slots[] = '18:30';
            foreach ($slots as $slot) {
                $seq++;
                $clientId = $clientIds[rnd() % 1500];
                if (chance(0.08)) { // multi-servicio corto
                    $a = pick($shortSvc);
                    do { $b = pick($shortSvc); } while ($b === $a);
                    $serviceIds = [$a, $b];
                    inc('turnos_multi_servicio');
                } else {
                    $serviceIds = [$svcIds[$svcWeights[rnd() % count($svcWeights)]]];
                }
                if ($slot === '18:30') {
                    // Puede estar ocupado por un turno reprogramado a esa hora.
                    $calcPre = total_block_minutes($tid, services_by_ids($tid, $serviceIds), $pid);
                    $endPre = date('Y-m-d H:i:s', strtotime("$date $slot:00") + $calcPre['block_min'] * 60);
                    if (!slot_is_free($tid, $pid, "$date $slot:00", $endPre)) {
                        inc('hueco_extra_ocupado_por_reprogramacion');
                        continue;
                    }
                }
                try {
                    [$aid] = create_appointment($tid, $clientId, $pid, $serviceIds,
                        "$date $slot:00", chance(0.6) ? 'online' : 'manual',
                        (int)$recep['id'], true);
                } catch (Throwable $e) {
                    noteError("create_appointment mes seq=$seq", $e);
                    continue;
                }
                inc('turnos_mes_creados');
                $appt = one('SELECT * FROM appointments WHERE id=?', [$aid]);

                // Reprogramación dentro del mes (a las 18:30 si está libre).
                if ($slot !== '18:30' && chance(0.04)) {
                    if ($moveAppt($appt, "$date 18:30:00")) {
                        inc('reprogramaciones_mes');
                        if (chance(0.5)) {
                            wa_enqueue_for_appointment($aid, 'cancelacion_reprogramacion',
                                ['extra' => 'Nuevo horario ' . $date . ' 18:30'],
                                'sim-grande-move-' . $aid);
                        }
                        $appt = one('SELECT * FROM appointments WHERE id=?', [$aid]);
                    } else {
                        inc('reprogramaciones_mes_rechazadas');
                    }
                }

                $fate = rndInt(1, 100);
                try {
                    if ($fate <= 79) {                    // venta
                        $appt = $payDeposit($appt);
                        $doSale($appt);
                    } elseif ($fate <= 84) {              // cancelación
                        $appt = $payDeposit($appt, true);
                        $by = chance(0.5) ? 'client' : 'salon';
                        $res = cancel_appointment_with_policy($tid, $aid,
                            (int)$owner['id'], 'Cancelación SIM mes', $by);
                        inc('cancelaciones_mes_' . $by);
                        inc('cancelacion_outcome_' . $res['outcome']);
                        if (chance(0.5)) {
                            wa_enqueue_for_appointment($aid, 'cancelacion_reprogramacion',
                                ['extra' => 'Turno cancelado'], 'sim-grande-cancel-' . $aid);
                        }
                    } elseif ($fate <= 88) {              // no-show
                        $appt = $payDeposit($appt, chance(0.8));
                        $debt = chance(0.5) ? rndInt(500000, 2000000) : 0;
                        care_mark_no_show($recep, $aid, 'No vino SIM', $debt);
                        if ($debt > 0) {
                            $noShowDebtExpected[$clientId] =
                                ($noShowDebtExpected[$clientId] ?? 0) + $debt;
                        }
                        inc('no_shows_mes');
                    } elseif ($fate <= 93) {              // sin seña: pendiente/vencida
                        $intent = mp_create_intent($tid, 'deposit', $aid, null,
                            (int)$appt['deposit_cents']);
                        if (chance(0.4)) {
                            mp_apply_payment(mp_payment_payload_from_intent($intent, 'rejected'));
                        }
                        $pendingApptIds[] = $aid;
                        inc('turnos_sin_sena_mes');
                    } else {                              // confirmado sin venta
                        $payDeposit($appt, true);
                        inc('confirmados_sin_venta_mes');
                    }
                } catch (Throwable $e) {
                    noteError("destino turno mes aid=$aid fate=$fate", $e);
                }
            }
        }
        // Gastos del día (fechados en el mes) + compras de stock.
        for ($g = 0; $g < 3; $g++) {
            add_cash_movement($tid, $date, 'out', 'expense', chance(0.5) ? 'cash' : 'transfer',
                rndInt(200000, 1500000), pick(['Insumos SIM', 'Servicios SIM', 'Limpieza SIM', 'Marketing SIM']),
                'Gasto SIM ' . $date, null, null, 'sim-grande-exp-' . $day . '-' . $g, (int)$owner['id']);
            inc('gastos_mes');
        }
        if ($day % 3 === 0) { // compra: no hay tipo 'purchase', va como adjustment
            $sku = chance(0.5) ? pick($useSkus) : pick($saleSkus);
            $qty = rndInt(30, 80);
            care_stock_adjust($owner, $sku, $qty, 'adjustment', 'Compra SIM reposición');
            add_cash_movement($tid, $date, 'out', 'expense', 'transfer', $qty * 120000,
                'Compra stock SIM', 'Reposición SIM ' . $date, null, null,
                'sim-grande-buy-' . $day, (int)$owner['id']);
            inc('compras_stock');
        }
        if ($day % 5 === 4) { // ajuste de inventario / conteo
            $sku = pick(array_merge($useSkus, $saleSkus));
            try {
                care_stock_adjust($owner, $sku, chance(0.5) ? -rndInt(1, 4) : rndInt(1, 4),
                    'count', 'Conteo SIM inventario');
                inc('ajustes_stock');
            } catch (DomainException) { inc('ajustes_stock_rechazados'); }
        }
        if ($day % 10 === 9) fwrite(STDERR, "[sim-grande] día " . ($day + 1) . "/30 turnos={$cnt['turnos_mes_creados']}\n");
    }
    phase('mes_turnos_ventas');

    // ---- post-mes: deuda que se salda, anulaciones, devoluciones MP -------
    $settledDebt = 0;
    foreach ($partialSales as $i => $saleId) {
        if ($i % 2 !== 0) continue; // la mitad salda, la otra queda debiendo
        $sale = one('SELECT * FROM sales WHERE id=?', [$saleId]);
        $due = (int)$sale['total_due_cents'] - (int)$sale['collected_cents'];
        if ($due <= 0) continue;
        try {
            $debtMethod = chance(0.5) ? 'cash' : 'transfer';
            register_sale_payment($sale, $debtMethod, $due,
                'sim-grande-debt-pay-' . $saleId, (int)$recep['id'], '',
                $debtMethod === 'transfer' ? $transferOpts() : []);
            $settledDebt++;
        } catch (Throwable $e) { noteError("saldar deuda sale=$saleId", $e); }
    }
    $cnt['deudas_saldadas'] = $settledDebt;
    foreach (array_slice($voidCandidates, 0, 15) as $saleId) {
        try { void_sale($owner, $saleId, 'Anulación SIM error de carga'); inc('ventas_anuladas'); }
        catch (Throwable $e) { noteError("void sale=$saleId", $e); }
    }
    foreach (array_slice($mpFinalSales, 0, 12) as [$saleId, $intent]) {
        try {
            $amount = chance(0.5) ? (int)$intent['amount_cents']
                : (int)((int)$intent['amount_cents'] * 0.4);
            mp_request_refund($owner, (int)$intent['id'], $amount, 'Devolución SIM');
            inc('devoluciones_mp_final');
        } catch (DomainException $e) {
            if (str_contains($e->getMessage(), 'Importe o moneda')) {
                inc('devoluciones_mp_parciales_rechazadas');
            } else noteError("refund mp sale=$saleId", $e);
        } catch (Throwable $e) { noteError("refund mp sale=$saleId", $e); }
    }
    foreach (array_slice($mpFinalSales, 12, 3) as [$saleId, $intent]) {
        try {
            $payload = mp_payment_payload_from_intent($intent, 'charged_back');
            mp_apply_payment($payload);
            inc('contracargos_mp');
        } catch (Throwable $e) { noteError("chargeback sale=$saleId", $e); }
    }
    for ($i = 0; $i < 20; $i++) { // vencimiento de créditos (dispara expire)
        client_credit_summary($tid, $clientIds[1400 + $i]);
    }
    inc('creditos_vencidos_procesados', 20);
    phase('post_mes');

    // ================= COLA FUTURA + LISTA DE ESPERA =========================
    $futureAppts = []; // [aid, pro_id, service_id, starts_at, status]
    for ($d = 2; $d <= 8; $d++) {
        $date = date('Y-m-d', strtotime($today . " +$d days"));
        foreach ($pros as $p) {
            if (!chance(0.62)) continue;
            $pid = (int)$p['id'];
            if ($pid === $bajaPro) continue;
            $slot = chance(0.5) ? '09:30' : '15:30';
            $serviceId = $svcIds[rndInt(0, 6)]; // sin Cejas (reservado a espera genérica)
            try {
                [$aid] = create_appointment($tid, $clientIds[rnd() % 1500], $pid,
                    [$serviceId], "$date $slot:00", 'online', null, true);
            } catch (Throwable $e) { noteError('create_appointment cola', $e); continue; }
            inc('turnos_cola_futura');
            $appt = one('SELECT * FROM appointments WHERE id=?', [$aid]);
            $pending = chance(0.15);
            if (!$pending) $appt = $payDeposit($appt, true);
            else $pendingApptIds[] = $aid;
            $futureAppts[] = ['id' => $aid, 'pro' => $pid, 'svc' => $serviceId,
                'starts' => "$date $slot:00", 'pending' => $pending,
                'client' => (int)$appt['client_id']];
        }
    }
    // Lista de espera genérica (Cejas, sin profesional preferida).
    $genericWait = [];
    for ($i = 0; $i < 90; $i++) {
        $c = $clients[rnd() % 1500];
        try {
            $entry = care_waitlist_create($tid, 'SIM Espera ' . $i, $c['phone'], [$svcIds[7]],
                null, ['earliest_date' => date('Y-m-d', strtotime($today . ' +1 day')),
                       'latest_date' => date('Y-m-d', strtotime($today . ' +10 days'))],
                'public', null);
            $genericWait[] = $entry;
            inc('lista_espera_creadas');
        } catch (Throwable $e) { noteError('waitlist generic', $e); }
    }
    // Ofertas reales: entrada que matchea un turno futuro -> cancelar -> oferta.
    $offers = [];
    $confirmedFuture = array_values(array_filter($futureAppts, fn($a) => !$a['pending']));
    foreach (array_slice($confirmedFuture, 0, 45) as $fa) {
        $c = $clients[rnd() % 1500];
        try {
            care_waitlist_create($tid, 'SIM Espera match', $c['phone'], [$fa['svc']], $fa['pro'],
                ['earliest_date' => substr($fa['starts'], 0, 10),
                 'latest_date' => substr($fa['starts'], 0, 10),
                 'time_from' => '08:00', 'time_to' => '21:00'], 'public', null);
            inc('lista_espera_creadas');
            $before = one('SELECT * FROM appointments WHERE id=?', [$fa['id']]);
            $res = cancel_appointment_with_policy($tid, $fa['id'], (int)$owner['id'],
                'Cancelación SIM cola', chance(0.5) ? 'client' : 'salon');
            inc('cancelaciones_cola');
            inc('cancelacion_outcome_' . $res['outcome']);
            $offer = care_release_appointment_slot($before);
            if ($offer) { $offers[] = $offer; inc('ofertas_espera_creadas'); }
            else inc('ofertas_espera_sin_match');
        } catch (Throwable $e) { noteError('waitlist offer flow', $e); }
    }
    foreach (array_slice($offers, 0, 15) as $offer) { // aceptan
        try {
            $acc = care_accept_waitlist_offer($offer['token']);
            inc('ofertas_aceptadas');
            $appt = one('SELECT * FROM appointments WHERE id=?', [$acc['appointment_id']]);
            $payDeposit($appt, true);
        } catch (Throwable $e) { noteError('waitlist accept', $e); }
    }
    foreach (array_slice($offers, 15, 10) as $offer) { // rechazan
        try { care_reject_waitlist_offer($offer['token']); inc('ofertas_rechazadas'); }
        catch (Throwable $e) { noteError('waitlist reject', $e); }
    }
    foreach (array_slice($offers, 25, 10) as $offer) { // dejan vencer (backdate)
        q("UPDATE waitlist_offers SET expires_at = ? WHERE id = ? AND status='offered'",
            [date('Y-m-d H:i:s', time() - 60), $offer['id']]);
        inc('ofertas_vencidas_forzadas');
    }
    care_expire_waitlist_offers($tid);
    foreach (array_slice($genericWait, 0, 10) as $entry) { // se bajan de la lista
        try { care_cancel_waitlist_by_token($entry['token']); inc('lista_espera_bajas'); }
        catch (Throwable $e) { noteError('waitlist cancel', $e); }
    }
    // Reprogramaciones futuras + intento sobre horario ocupado.
    $restFuture = array_slice($confirmedFuture, 45);
    foreach (array_slice($restFuture, 0, 25) as $fa) {
        $appt = one('SELECT * FROM appointments WHERE id=?', [$fa['id']]);
        if (!$appt || $appt['status'] !== 'confirmed') continue;
        $newStart = date('Y-m-d', strtotime($fa['starts'] . ' +1 day')) . ' 18:30:00';
        if ($moveAppt($appt, $newStart)) {
            inc('reprogramaciones_cola');
            wa_enqueue_for_appointment($fa['id'], 'cancelacion_reprogramacion',
                ['extra' => 'Nuevo horario ' . $newStart], 'sim-grande-move-future-' . $fa['id']);
        } else inc('reprogramaciones_cola_rechazadas');
    }
    $occupiedAttempts = 0;
    foreach (array_slice($restFuture, 25, 40) as $fa) {
        if ($occupiedAttempts >= 10) break;
        // Otro turno confirmado de la misma profesional: mover encima debe fallar.
        $other = one("SELECT starts_at FROM appointments WHERE tenant_id=? AND professional_id=?
                      AND id<>? AND status='confirmed' AND starts_at>? ORDER BY starts_at LIMIT 1",
            [$tid, $fa['pro'], $fa['id'], now_str()]);
        if (!$other) continue;
        $appt = one('SELECT * FROM appointments WHERE id=?', [$fa['id']]);
        if (!$appt || $appt['status'] !== 'confirmed') continue;
        $occupiedAttempts++;
        if ($moveAppt($appt, $other['starts_at'])) inc('reprogramacion_ocupada_ACEPTADA_INESPERADO');
        else inc('reprogramaciones_ocupadas_rechazadas');
    }
    // Cancelaciones futuras sin lista de espera (>24 h: devolución/crédito).
    foreach (array_slice($restFuture, 65, 20) as $fa) {
        try {
            $res = cancel_appointment_with_policy($tid, $fa['id'], (int)$owner['id'],
                'Cancelación SIM >24h', chance(0.6) ? 'client' : 'salon');
            inc('cancelaciones_cola');
            inc('cancelacion_outcome_' . $res['outcome']);
        } catch (Throwable $e) { noteError('cancel cola', $e); }
    }
    // Crédito aplicado a seña futura; 5 se cancelan y el crédito vuelve.
    $creditFuture = array_values(array_filter($futureAppts, fn($a) => $a['pending']));
    $creditCancelled = 0;
    foreach (array_slice($creditFuture, 0, 20) as $fa) {
        $appt = one('SELECT * FROM appointments WHERE id=?', [$fa['id']]);
        if (!$appt || $appt['status'] !== 'pending_deposit') continue;
        // Asegurar crédito a esa clienta y aplicarlo.
        grant_client_credit($tid, (int)$appt['client_id'], (int)$appt['deposit_cents'],
            'Crédito SIM seña futura', null, null,
            'sim-grande-credit-future-' . $fa['id'], (int)$recep['id']);
        $applied = apply_credit_to_appointment($appt, null, (int)$recep['id']);
        if ($applied > 0) inc('senas_futuras_con_credito');
        if ($creditCancelled < 5 && $applied > 0) {
            $res = cancel_appointment_with_policy($tid, $fa['id'], (int)$owner['id'],
                'Cancelación SIM seña crédito', 'salon');
            inc('cancelacion_outcome_' . $res['outcome']);
            $creditCancelled++;
        }
    }
    // Opt-out a mitad de camino: cancela lo encolado de esas clientas.
    for ($i = 0; $i < 30; $i++) {
        $c = $clients[($i * 47) % 1500];
        wa_set_opt_in($tid, (int)$c['id'], $c['phone'], false, 'sim_grande_baja');
        inc('wa_opt_outs');
    }
    phase('cola_futura_espera');

    // ================= JOBS + WHATSAPP =======================================
    // Viajes en el tiempo declarados: señas pendientes "creadas hace 3 h" e
    // intenciones MP pendientes vencidas, para que jobs las expire.
    if ($pendingApptIds) {
        $in = implode(',', array_map('intval', $pendingApptIds));
        q("UPDATE appointments SET created_at = ? WHERE id IN ($in) AND status='pending_deposit'",
            [date('Y-m-d H:i:s', time() - 3 * 3600)]);
    }
    q("UPDATE mp_payment_intents SET expires_at = ? WHERE tenant_id=? AND status='pending'
       AND id % 2 = 0", [date('Y-m-d H:i:s', time() - 60), $tid]);
    $jobs1 = jobs_run();
    // Recordatorios: backdate de due_at de la mitad para simular que llegó la
    // hora (los turnos siguen futuros, condición de jobs_run).
    q("UPDATE appointment_reminders SET due_at = ? WHERE tenant_id=? AND status='pending'
       AND ((kind='24h' AND appointment_id % 2 = 0) OR (kind='2h' AND appointment_id % 2 = 1))
       AND appointment_id IN (SELECT id FROM appointments
           WHERE tenant_id=? AND starts_at > ? AND status IN ('pending_deposit','confirmed'))",
        [date('Y-m-d H:i:s', time() - 60), $tid, $tid, now_str()]);
    $jobs2 = jobs_run();
    // Procesar todo el outbox fake (jobs solo procesa 100 por corrida).
    $waProcessed = ['sent' => 0, 'retried' => 0, 'failed' => 0, 'skipped' => 0];
    for ($i = 0; $i < 20; $i++) {
        $out = wa_process_outbox(2000);
        foreach ($waProcessed as $k => $_) $waProcessed[$k] += $out[$k];
        if ($out['sent'] + $out['retried'] + $out['failed'] + $out['skipped'] === 0) break;
    }
    // Sonda cupo: cupo = usado => el próximo mensaje debe fallar por cupo.
    $quotaUsedBefore = wa_quota_used($tid);
    q('UPDATE wa_settings SET monthly_quota = ? WHERE tenant_id = ?', [$quotaUsedBefore, $tid]);
    $probeClient = $clients[7]; // opt-in (7 % 20)
    $quotaProbe = wa_enqueue($tid, (int)$probeClient['id'], $probeClient['phone'],
        'confirmacion_turno', ['clienta' => 'SIM Sonda'], 'sim-grande-quota-probe');
    q('UPDATE wa_settings SET monthly_quota = 100000 WHERE tenant_id = ?', [$tid]);
    // Sonda opt-out: encolar a una clienta dada de baja => cancelled.
    $optOutClient = $clients[18]; // opted_out de origen
    $optOutProbe = wa_enqueue($tid, (int)$optOutClient['id'], $optOutClient['phone'],
        'confirmacion_turno', ['clienta' => 'SIM Sonda'], 'sim-grande-optout-probe');
    // Duplicado WA: mismo dedupe devuelve la fila existente.
    $dupProbe = wa_enqueue($tid, (int)$probeClient['id'], $probeClient['phone'],
        'confirmacion_turno', ['clienta' => 'SIM Sonda'], 'sim-grande-quota-probe');
    phase('jobs_whatsapp');

    // ================= LIQUIDACIONES (30) + PAGOS EQUIPO =====================
    // Bonos/descuentos/ajustes de ledger para una parte del equipo.
    foreach ($pros as $i => $p) {
        if ($i % 3 === 0) {
            add_ledger($tid, (int)$p['id'], $today, 'bonus', 15000000, null, null, null,
                'Bono SIM mes grande', 'sim-grande-bonus-' . $p['id'], (int)$owner['id']);
            inc('ledger_bonos');
        }
        if ($i % 4 === 0) {
            add_ledger($tid, (int)$p['id'], $today, 'deduction', -5000000, null, null, null,
                'Descuento SIM', 'sim-grande-deduction-' . $p['id'], (int)$owner['id']);
            inc('ledger_descuentos');
        }
        if ($i % 5 === 0) {
            add_ledger($tid, (int)$p['id'], $today, 'adjustment', 2000000, null, null, null,
                'Ajuste SIM', 'sim-grande-adjustment-' . $p['id'], (int)$owner['id']);
            inc('ledger_ajustes');
        }
        // Adelanto a mitad de mes (fecha real hoy: la caja es de hoy).
        if ($types[$i] !== 'rent' && $i % 2 === 0) {
            register_team_payment($owner, (int)$p['id'], 'advance', 20000000, 'transfer',
                $today, 'Adelanto SIM', 'sim-grande-advance-' . $p['id']);
            inc('pagos_equipo_adelantos');
        }
    }
    $settleFrom = $simStart;
    $settleTo = $today;
    $settlementsBefore = [];
    foreach ($pros as $p) {
        $settlementsBefore[(int)$p['id']] = settlement($tid, (int)$p['id'], $settleFrom, $settleTo);
    }
    foreach ($pros as $i => $p) {
        $pid = (int)$p['id'];
        $s = $settlementsBefore[$pid];
        try {
            if ($types[$i] === 'rent') {
                $dueRent = (int)$s['rent_balance_cents'];
                if ($dueRent > 0) {
                    $pay = $i % 2 === 0 ? $dueRent : (int)($dueRent * 0.7);
                    register_team_payment($owner, $pid, 'rent_payment', $pay, 'transfer',
                        $today, 'Alquiler camilla SIM', 'sim-grande-rent-' . $pid);
                    inc('pagos_equipo_alquiler');
                }
            } elseif ((int)$s['balance_cents'] > 0) {
                $pay = $i % 4 === 0 ? (int)((int)$s['balance_cents'] * 0.8)
                    : (int)$s['balance_cents'];
                if ($pay > 0) {
                    register_team_payment($owner, $pid, 'payment', $pay,
                        chance(0.5) ? 'transfer' : 'cash', $today,
                        'Liquidación SIM mes grande', 'sim-grande-pay-' . $pid);
                    inc('pagos_equipo_liquidacion');
                }
            }
        } catch (Throwable $e) { noteError("pago equipo pro=$pid", $e); }
    }
    $settlements = [];
    foreach ($pros as $p) {
        $settlements[(int)$p['id']] = settlement($tid, (int)$p['id'], $settleFrom, $settleTo);
    }
    foreach ($pros as $p) { // cierre de período con snapshot
        try { close_payroll_period($owner, (int)$p['id'], $settleFrom, $settleTo); inc('periodos_cerrados'); }
        catch (Throwable $e) { noteError('close payroll pro=' . $p['id'], $e); }
    }
    phase('liquidaciones');

    // ================= CONCILIACIÓN INDEPENDIENTE (SQL) ======================
    $A = "'pending_deposit','confirmed','completed'";
    // Solapamientos por profesional (pares).
    $overlapPro = q1("SELECT COUNT(*) AS v FROM appointments a JOIN appointments b
        ON a.tenant_id=b.tenant_id AND a.professional_id=b.professional_id AND a.id<b.id
        AND a.status IN ($A) AND b.status IN ($A)
        AND a.starts_at<b.block_ends_at AND b.starts_at<a.block_ends_at WHERE a.tenant_id=?", [$tid]);
    check('solapamiento_profesional', 'P0', $overlapPro === 0, 0, $overlapPro);
    // Concurrencia máxima de camillas (sweep line sobre turnos activos).
    $events = [];
    foreach (all("SELECT starts_at, block_ends_at FROM appointments
                  WHERE tenant_id=? AND status IN ($A)", [$tid]) as $r) {
        $events[] = [$r['starts_at'], 1];
        $events[] = [$r['block_ends_at'], -1];
    }
    usort($events, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]); // salidas antes que entradas
    $cur = 0; $maxConc = 0;
    foreach ($events as [, $delta]) { $cur += $delta; $maxConc = max($maxConc, $cur); }
    $resources = (int)salon_settings($tid)['resources_count'];
    check('capacidad_camillas', 'P0', $maxConc <= $resources, "<= $resources", $maxConc);
    // Ofertas vigentes que pisan un turno activo de la misma profesional.
    $offerOverlap = q1("SELECT COUNT(*) AS v FROM waitlist_offers o JOIN appointments a
        ON a.tenant_id=o.tenant_id AND a.professional_id=o.professional_id
        AND a.status IN ($A) AND a.starts_at<o.block_ends_at AND o.starts_at<a.block_ends_at
        WHERE o.tenant_id=? AND o.status='offered'", [$tid]);
    check('ofertas_sin_solapar_turnos', 'P0', $offerOverlap === 0, 0, $offerOverlap);

    // Caja: modelo según código. Entra: sale_payments aprobados (cada uno con
    // su cash_movement), alquiler de camilla y seña perdida. La seña MP NO
    // entra hasta aplicarse a la venta o perderse. Sale: gastos, equipo,
    // reversas de anulación y devoluciones MP finales.
    $cashIn = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM cash_movements WHERE tenant_id=? AND direction='in'", [$tid]);
    $cashOut = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM cash_movements WHERE tenant_id=? AND direction='out'", [$tid]);
    $cashByType = [];
    foreach (all('SELECT direction, type, COUNT(*) c, COALESCE(SUM(amount_cents),0) s
                  FROM cash_movements WHERE tenant_id=? GROUP BY direction,type ORDER BY direction,type', [$tid]) as $r) {
        $cashByType[$r['direction'] . '/' . $r['type']] = ['n' => (int)$r['c'], 'cents' => (int)$r['s']];
    }
    $approvedPayments = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM sale_payments WHERE tenant_id=? AND status='approved'", [$tid]);
    $rentIn = $cashByType['in/rent_payment']['cents'] ?? 0;
    $forfeitedIn = $cashByType['in/deposit_forfeited']['cents'] ?? 0;
    $voidPayments = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM sale_payments WHERE tenant_id=? AND status='void'", [$tid]);
    $mpRefundOutEarly = $cashByType['out/mp_refund']['cents'] ?? 0;
    // Entrada original de cada pago queda en caja; anulación/devolucion salen
    // por out. Por eso: in = aprobados + anulados + devuelto MP final
    // (el pago devuelto ya no está 'approved') + alquiler + señas perdidas.
    check('caja_entradas', 'P0',
        $cashIn === $approvedPayments + $voidPayments + $mpRefundOutEarly + $rentIn + $forfeitedIn,
        $approvedPayments + $voidPayments + $mpRefundOutEarly + $rentIn + $forfeitedIn, $cashIn,
        'in = aprobados + anulados + devoluciones MP finales + alquiler + señas perdidas');
    $expenses = $cashByType['out/expense']['cents'] ?? 0;
    $teamOut = ($cashByType['out/team_payment']['cents'] ?? 0) + ($cashByType['out/advance']['cents'] ?? 0);
    $voidRev = $cashByType['out/void_reversal']['cents'] ?? 0;
    $mpRefundOut = $cashByType['out/mp_refund']['cents'] ?? 0;
    check('caja_salidas', 'P0', $cashOut === $expenses + $teamOut + $voidRev + $mpRefundOut,
        $expenses + $teamOut + $voidRev + $mpRefundOut, $cashOut,
        'out = gastos + equipo + reversas anulación + devoluciones MP');
    // Cada pago aprobado tiene exactamente un movimiento de caja y viceversa.
    $payNoCash = q1("SELECT COUNT(*) AS v FROM sale_payments sp WHERE sp.tenant_id=? AND sp.status='approved'
        AND NOT EXISTS (SELECT 1 FROM cash_movements cm WHERE cm.sale_payment_id=sp.id)", [$tid]);
    $cashOrphan = q1("SELECT COUNT(*) AS v FROM cash_movements cm WHERE cm.tenant_id=?
        AND cm.sale_payment_id IS NOT NULL AND NOT EXISTS
        (SELECT 1 FROM sale_payments sp WHERE sp.id=cm.sale_payment_id
         AND sp.status IN ('approved','void','refunded') AND cm.amount_cents>=sp.amount_cents)", [$tid]);
    check('caja_por_pago', 'P0', $payNoCash === 0 && $cashOrphan === 0, '0/0', "$payNoCash/$cashOrphan");
    $teamNoCash = q1("SELECT COUNT(*) AS v FROM team_payments tp WHERE tp.tenant_id=?
        AND NOT EXISTS (SELECT 1 FROM cash_movements cm WHERE cm.team_payment_id=tp.id
                        AND cm.amount_cents=tp.amount_cents)", [$tid]);
    check('caja_por_pago_equipo', 'P0', $teamNoCash === 0, 0, $teamNoCash);
    // cash_summary de hoy vs SQL de hoy.
    $summary = cash_summary($tid, $today);
    $todayIn = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM cash_movements WHERE tenant_id=? AND business_date=? AND direction='in'", [$tid, $today]);
    $todayVoid = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM cash_movements WHERE tenant_id=? AND business_date=? AND direction='out' AND type='void_reversal'", [$tid, $today]);
    check('caja_resumen_hoy', 'P0',
        $summary['income_cents'] === $todayIn - $todayVoid
        && $summary['expected_cents'] === $summary['opening_cents'] + $summary['net_cents'],
        $todayIn - $todayVoid, $summary['income_cents']);

    // Ventas: totales, cobrado vs pagos, estados.
    $saleMismatch = q1("SELECT COUNT(*) AS v FROM sales s WHERE s.tenant_id=? AND (
        s.total_due_cents <> s.subtotal_cents - s.discount_cents + s.tip_cents
        OR (s.status<>'void' AND s.balance_cents <> MAX(0, s.total_due_cents - s.collected_cents))
        OR (s.status<>'void' AND s.collected_cents <> COALESCE(
            (SELECT SUM(amount_cents) FROM sale_payments sp WHERE sp.sale_id=s.id AND sp.status='approved'),0))
        OR (s.status='closed' AND s.balance_cents<>0)
        OR (s.status='partial' AND (s.balance_cents<=0 OR s.collected_cents<=0)))", [$tid]);
    check('ventas_totales', 'P0', $saleMismatch === 0, 0, $saleMismatch);
    $itemsMismatch = q1("SELECT COUNT(*) AS v FROM sales s WHERE s.tenant_id=?
        AND s.subtotal_cents <> COALESCE((SELECT SUM(total_cents) FROM sale_items si WHERE si.sale_id=s.id),0)", [$tid]);
    check('ventas_items_subtotal', 'P0', $itemsMismatch === 0, 0, $itemsMismatch);
    // Seña aplicada una sola vez y por el importe declarado.
    $dupDeposit = q1("SELECT COUNT(*) AS v FROM (SELECT sale_id FROM sale_payments
        WHERE tenant_id=? AND method='deposit' AND status='approved' GROUP BY sale_id HAVING COUNT(*)>1)", [$tid]);
    $depositSum = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM sale_payments WHERE tenant_id=? AND method='deposit' AND status='approved'", [$tid]);
    $depositApplied = q1("SELECT COALESCE(SUM(deposit_applied_cents),0) AS v FROM sales WHERE tenant_id=? AND status<>'void'", [$tid]);
    check('sena_unica_y_aplicada', 'P0', $dupDeposit === 0 && $depositSum === $depositApplied,
        $depositApplied, $depositSum, "duplicadas=$dupDeposit");
    $dupCreditSale = q1("SELECT COUNT(*) AS v FROM (SELECT sale_id FROM sale_payments
        WHERE tenant_id=? AND method='credit' AND status='approved' GROUP BY sale_id HAVING COUNT(*)>1)", [$tid]);
    check('credito_unico_por_venta', 'P0', $dupCreditSale === 0, 0, $dupCreditSale);
    // Crédito: saldo en ficha = libro = remanente de otorgamientos.
    $creditMismatch = q1("SELECT COUNT(*) AS v FROM clients c WHERE c.tenant_id=? AND (
        c.credit_cents <> COALESCE((SELECT SUM(amount_cents) FROM client_credits cc WHERE cc.client_id=c.id),0)
        OR c.credit_cents <> COALESCE((SELECT SUM(remaining_cents) FROM client_credits cc
            WHERE cc.client_id=c.id AND cc.type IN ('grant','reversal')),0)
        OR c.credit_cents < 0)", [$tid]);
    check('credito_libro_vs_ficha', 'P0', $creditMismatch === 0, 0, $creditMismatch);
    // Deuda: ficha vs saldos parciales + deuda no-show registrada (P1: ver hallazgos).
    $debtRows = all("SELECT c.id, c.debt_cents,
        COALESCE((SELECT SUM(balance_cents) FROM sales s WHERE s.client_id=c.id AND s.status='partial'),0) AS partial_debt
        FROM clients c WHERE c.tenant_id=? AND (c.debt_cents>0 OR EXISTS
            (SELECT 1 FROM sales s WHERE s.client_id=c.id AND s.status='partial'))", [$tid]);
    $debtMismatchClients = 0; $debtLost = 0;
    foreach ($debtRows as $r) {
        $expected = (int)$r['partial_debt'] + ($noShowDebtExpected[(int)$r['id']] ?? 0);
        if ((int)$r['debt_cents'] !== $expected) {
            $debtMismatchClients++;
            $debtLost += $expected - (int)$r['debt_cents'];
        }
    }
    check('deuda_ficha_vs_parciales_mas_noshow', 'P1', $debtMismatchClients === 0, 0,
        $debtMismatchClients, "diferencia_cents=$debtLost");

    // Stock: qty = suma de movimientos; productos vendidos vs movimientos sale.
    $stockMismatch = q1("SELECT COUNT(*) AS v FROM stock_items si WHERE si.tenant_id=? AND (
        si.qty <> COALESCE((SELECT SUM(delta_qty) FROM stock_movements sm WHERE sm.stock_item_id=si.id),0)
        OR si.qty < 0)", [$tid]);
    check('stock_qty_vs_movimientos', 'P0', $stockMismatch === 0, 0, $stockMismatch);
    $productQtySold = q1("SELECT COALESCE(SUM(si.qty),0) AS v FROM sale_items si
        JOIN sales s ON s.id=si.sale_id WHERE si.tenant_id=? AND si.kind='product' AND s.status<>'void'", [$tid]);
    $stockSaleQty = -q1("SELECT COALESCE(SUM(delta_qty),0) AS v FROM stock_movements WHERE tenant_id=? AND type='sale'", [$tid]);
    check('stock_productos_vendidos', 'P0', $productQtySold === $stockSaleQty, $productQtySold, $stockSaleQty);

    // WhatsApp: duplicados, opt-out, cupo, estados.
    $dupWa = q1("SELECT COUNT(*) AS v FROM (SELECT dedupe_key FROM wa_outbox WHERE tenant_id=? GROUP BY dedupe_key HAVING COUNT(*)>1)", [$tid]);
    check('wa_sin_duplicados', 'P0', $dupWa === 0, 0, $dupWa);
    $waSentOptOut = q1("SELECT COUNT(*) AS v FROM wa_outbox o JOIN wa_contacts c
        ON c.tenant_id=o.tenant_id AND c.phone_e164=o.to_phone
        WHERE o.tenant_id=? AND o.status IN ('sent','delivered','read')
        AND c.opt_out_at IS NOT NULL AND o.sent_at IS NOT NULL AND c.opt_out_at < o.sent_at", [$tid]);
    check('wa_no_enviado_a_optout', 'P0', $waSentOptOut === 0, 0, $waSentOptOut);
    check('wa_sonda_cupo', 'P1', ($quotaProbe['status'] ?? '') === 'failed'
        && str_contains((string)($quotaProbe['last_error'] ?? ''), 'cupo'),
        'failed/cupo', ($quotaProbe['status'] ?? '') . '/' . ($quotaProbe['last_error'] ?? ''));
    check('wa_sonda_optout', 'P1', ($optOutProbe['status'] ?? '') === 'cancelled',
        'cancelled', $optOutProbe['status'] ?? '');
    check('wa_sonda_duplicado_idempotente', 'P1',
        (int)($dupProbe['id'] ?? 0) === (int)($quotaProbe['id'] ?? -1),
        (int)($quotaProbe['id'] ?? 0), (int)($dupProbe['id'] ?? 0));

    // MP: devoluciones no superan importe; pago aprobado único por intención.
    $mpOverRefund = q1('SELECT COUNT(*) AS v FROM mp_payment_intents WHERE tenant_id=? AND refunded_cents>amount_cents', [$tid]);
    check('mp_devoluciones_acotadas', 'P0', $mpOverRefund === 0, 0, $mpOverRefund);
    $mpRefundCashExpected = q1("SELECT COALESCE(SUM(r.amount_cents),0) AS v FROM mp_refunds r
        JOIN mp_payment_intents i ON i.id=r.intent_id WHERE r.tenant_id=? AND i.kind='final'", [$tid]);
    check('mp_devolucion_final_en_caja', 'P0', $mpRefundOut === $mpRefundCashExpected,
        $mpRefundCashExpected, $mpRefundOut);

    // Followups / recordatorios tras jobs.
    $dueFollow48 = q1("SELECT COUNT(*) AS v FROM followup_tasks WHERE tenant_id=? AND type='followup_48h' AND due_at<=?", [$tid, now_str()]);
    $waFollow48 = q1("SELECT COUNT(*) AS v FROM wa_outbox WHERE tenant_id=? AND template_name='seguimiento_48h'", [$tid]);
    $dueNext = q1("SELECT COUNT(*) AS v FROM followup_tasks WHERE tenant_id=? AND type='next_appointment' AND due_at<=? AND status='pending'", [$tid, now_str()]);
    $waNext = q1("SELECT COUNT(*) AS v FROM wa_outbox WHERE tenant_id=? AND template_name='mantenimiento_turno'", [$tid]);
    $suppressedNext = q1("SELECT COUNT(*) AS v FROM followup_tasks WHERE tenant_id=? AND type='next_appointment' AND status='cancelled'", [$tid]);
    check('followup_48h_encolados', 'P1', $waFollow48 > 0 && $waFollow48 <= $dueFollow48,
        "1..$dueFollow48", $waFollow48, 'opt-out/sin consentimiento quedan failed/cancelled, igual cuentan en outbox');
    check('mantenimiento_encolados_o_suprimidos', 'P1', $waNext + $suppressedNext > 0,
        '>0', $waNext + $suppressedNext, "wa=$waNext suprimidos=$suppressedNext vencidos_pendientes=$dueNext");
    $futureActiveNoReminder = q1("SELECT COUNT(*) AS v FROM appointments a WHERE a.tenant_id=?
        AND a.starts_at>? AND a.status IN ('pending_deposit','confirmed')
        AND (SELECT COUNT(*) FROM appointment_reminders r WHERE r.appointment_id=a.id) <> 2",
        [$tid, now_str()]);
    check('recordatorios_turnos_futuros', 'P1', $futureActiveNoReminder === 0, 0, $futureActiveNoReminder);

    // Liquidaciones recalculadas de forma independiente:
    // comisión desde sale_items+descuento+cobrado+acuerdo; fijo/alquiler desde
    // acuerdos+horarios+asistencia; devengado = ledger + fijo; saldo vs pagos.
    $agreementsByPro = [];
    foreach (all('SELECT * FROM agreements WHERE tenant_id=? ORDER BY professional_id, valid_from', [$tid]) as $ag) {
        $agreementsByPro[(int)$ag['professional_id']][] = $ag;
    }
    $weekdaysByPro = [];
    foreach (all('SELECT professional_id, weekday FROM professional_hours WHERE tenant_id=?', [$tid]) as $r) {
        $weekdaysByPro[(int)$r['professional_id']][] = (int)$r['weekday'];
    }
    $schedDays = function (int $pid, string $from, string $to) use ($weekdaysByPro): int {
        $wd = $weekdaysByPro[$pid] ?? [1, 2, 3, 4, 5, 6];
        $n = 0;
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
            if (in_array((int)date('w', $t), $wd, true)) $n++;
        }
        return $n;
    };
    $periodBounds = function (string $period, string $ref): array {
        $t = strtotime($ref);
        return match ($period) {
            'weekly' => [date('Y-m-d', strtotime('monday this week', $t)),
                         date('Y-m-d', strtotime('sunday this week', $t))],
            'biweekly' => (int)date('d', $t) <= 15
                ? [date('Y-m-01', $t), date('Y-m-15', $t)]
                : [date('Y-m-16', $t), date('Y-m-t', $t)],
            default => [date('Y-m-01', $t), date('Y-m-t', $t)],
        };
    };
    $fixedRentRecalc = function (int $pid, string $kind) use ($agreementsByPro, $schedDays,
        $periodBounds, $settleFrom, $settleTo, $tid): int {
        $total = 0;
        foreach ($agreementsByPro[$pid] ?? [] as $ag) {
            $isFixed = $kind === 'fixed' && in_array($ag['type'], ['fixed', 'mixed'], true) && (int)$ag['fixed_cents'] > 0;
            $isRent = $kind === 'rent' && $ag['type'] === 'rent' && (int)$ag['rent_cents'] > 0;
            if (!$isFixed && !$isRent) continue;
            $segFrom = max($settleFrom, $ag['valid_from']);
            $segTo = min($settleTo, $ag['valid_to'] ?: $settleTo);
            if ($segFrom > $segTo) continue;
            // Prorrateo por período: cada tramo contra su período completo.
            for ($cursor = $segFrom; $cursor <= $segTo;) {
                [$pFrom, $pTo] = $periodBounds($ag['period'], $cursor);
                $chunkFrom = max($cursor, $pFrom);
                $chunkTo = min($segTo, $pTo);
                $den = max(1, $schedDays($pid, $pFrom, $pTo));
                $days = $schedDays($pid, $chunkFrom, $chunkTo);
                if ($isFixed) {
                    $days = max(0, $days - q1("SELECT COUNT(*) AS v FROM attendance
                        WHERE tenant_id=? AND professional_id=? AND work_date BETWEEN ? AND ?
                        AND status IN ('absent','leave')", [$tid, $pid, $chunkFrom, $chunkTo]));
                }
                $base = $isFixed ? (int)$ag['fixed_cents'] : (int)$ag['rent_cents'];
                $total += (int)round($base * $days / $den);
                $cursor = date('Y-m-d', strtotime($chunkTo . ' +1 day'));
            }
        }
        return $total;
    };
    // Comisión independiente por venta (misma regla: sobre cobrado sin propina,
    // descuento prorrateado, redondeo servicio/producto por separado).
    $commissionRecalc = array_fill_keys($proIds, 0);
    foreach (all("SELECT s.professional_id, s.subtotal_cents, s.discount_cents, s.tip_cents,
            s.collected_cents, s.created_at, a.starts_at AS appt_starts_at,
            COALESCE(SUM(CASE WHEN si.kind='service' THEN si.total_cents ELSE 0 END),0) AS svc_base,
            COALESCE(SUM(CASE WHEN si.kind<>'service' THEN si.total_cents ELSE 0 END),0) AS prod_base
        FROM sales s LEFT JOIN sale_items si ON si.sale_id=s.id
        LEFT JOIN appointments a ON a.id=s.appointment_id
        WHERE s.tenant_id=? GROUP BY s.id", [$tid]) as $sale) {
        $pid = (int)$sale['professional_id'];
        $refDate = substr($sale['appt_starts_at'] ?: $sale['created_at'], 0, 10);
        $ag = null;
        foreach ($agreementsByPro[$pid] ?? [] as $cand) {
            if ($cand['valid_from'] <= $refDate && (!$cand['valid_to'] || $cand['valid_to'] >= $refDate)) $ag = $cand;
        }
        if (!$ag) continue;
        if (!$ag || !in_array($ag['type'], ['percent', 'mixed'], true)) continue;
        $subtotal = max(1, (int)$sale['subtotal_cents']);
        $factor = ($subtotal - (int)$sale['discount_cents']) / $subtotal;
        $svcBase = (int)round((int)$sale['svc_base'] * $factor);
        $prodBase = (int)round((int)$sale['prod_base'] * $factor);
        $chargeable = $svcBase + $prodBase;
        if ($chargeable <= 0) continue;
        $collectedBase = max(0, min($chargeable, (int)$sale['collected_cents'] - (int)$sale['tip_cents']));
        $ratio = $collectedBase / $chargeable;
        $commissionRecalc[$pid] += (int)round($svcBase * $ratio * (int)$ag['service_percent_bp'] / 10000)
            + (int)round($prodBase * $ratio * (int)$ag['product_percent_bp'] / 10000);
    }
    $settleDetail = [];
    $settleMismatch = 0;
    foreach ($pros as $i => $p) {
        $pid = (int)$p['id'];
        $s = $settlements[$pid];
        $ledgerByType = [];
        foreach (all('SELECT type, COALESCE(SUM(amount_cents),0) s FROM ledger_entries
                      WHERE tenant_id=? AND professional_id=? AND entry_date BETWEEN ? AND ? GROUP BY type',
            [$tid, $pid, $settleFrom, $settleTo]) as $r) {
            $ledgerByType[$r['type']] = (int)$r['s'];
        }
        $ledgerCommission = ($ledgerByType['commission'] ?? 0) + ($ledgerByType['commission_reversal'] ?? 0);
        $fixedRecalc = $fixedRentRecalc($pid, 'fixed');
        $rentRecalc = $fixedRentRecalc($pid, 'rent');
        $accruedRecalc = array_sum($ledgerByType) + $fixedRecalc;
        $paidRecalc = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM team_payments
            WHERE tenant_id=? AND professional_id=? AND type IN ('payment','advance') AND paid_date BETWEEN ? AND ?",
            [$tid, $pid, $settleFrom, $settleTo]);
        $rentPaidRecalc = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM team_payments
            WHERE tenant_id=? AND professional_id=? AND type='rent_payment' AND paid_date BETWEEN ? AND ?",
            [$tid, $pid, $settleFrom, $settleTo]);
        $ok = $ledgerCommission === $commissionRecalc[$pid]
            && (int)$s['commission_cents'] === $ledgerCommission
            && (int)$s['fixed_cents'] === $fixedRecalc
            && (int)$s['rent_due_cents'] === $rentRecalc
            && (int)$s['accrued_cents'] === $accruedRecalc
            && (int)$s['paid_total_cents'] === $paidRecalc
            && (int)$s['balance_cents'] === $accruedRecalc - $paidRecalc
            && (int)$s['rent_paid_cents'] === $rentPaidRecalc;
        if (!$ok) $settleMismatch++;
        $settleDetail[] = [
            'professional_id' => $pid, 'tipo' => $types[$i],
            'ventas' => (int)$s['sales_count'],
            'comision_cents' => (int)$s['commission_cents'],
            'comision_recalculada_cents' => $commissionRecalc[$pid],
            'fijo_cents' => (int)$s['fixed_cents'], 'fijo_recalculado_cents' => $fixedRecalc,
            'devengado_cents' => (int)$s['accrued_cents'],
            'pagado_total_cents' => (int)$s['paid_total_cents'],
            'saldo_cents' => (int)$s['balance_cents'],
            'alquiler_debido_cents' => (int)$s['rent_due_cents'],
            'alquiler_pagado_cents' => (int)$s['rent_paid_cents'],
            'concilia' => $ok,
        ];
    }
    check('liquidaciones_30_recalculadas', 'P0', $settleMismatch === 0, 0, $settleMismatch,
        'comisión/fijo/alquiler/devengado/saldo vs recálculo independiente');
    // Prorrateo CORRECTO esperado: base * días trabajados / días del período.
    // fixed_accrued/rent_due multiplican además por rango/período cuando el
    // rango supera un período: doble escala (semanal en un mes => ~x26).
    $correctFixedRent = $fixedRentRecalc; // mismo prorrateo por período
    $fixedSettlementSum = 0; $fixedCorrectSum = 0; $rentSettlementSum = 0; $rentCorrectSum = 0;
    foreach ($pros as $p) {
        $pid = (int)$p['id'];
        $fixedSettlementSum += (int)$settlements[$pid]['fixed_cents'];
        $fixedCorrectSum += $correctFixedRent($pid, 'fixed');
        $rentSettlementSum += (int)$settlements[$pid]['rent_due_cents'];
        $rentCorrectSum += $correctFixedRent($pid, 'rent');
    }
    check('fijo_prorrateo_correcto', 'P0', $fixedSettlementSum === $fixedCorrectSum,
        $fixedCorrectSum, $fixedSettlementSum,
        'fixed_accrued vs prorrateo por período recalculado');
    check('alquiler_prorrateo_correcto', 'P0', $rentSettlementSum === $rentCorrectSum,
        $rentCorrectSum, $rentSettlementSum,
        'rent_due vs prorrateo por período recalculado');
    $snapshotMismatch = 0;
    foreach (all('SELECT professional_id, snapshot_json FROM payroll_periods WHERE tenant_id=?', [$tid]) as $r) {
        $snap = json_decode($r['snapshot_json'], true);
        $s = $settlements[(int)$r['professional_id']];
        if (($snap['balance_cents'] ?? null) !== (int)$s['balance_cents']
            || ($snap['accrued_cents'] ?? null) !== (int)$s['accrued_cents']) $snapshotMismatch++;
    }
    check('cierre_periodos_snapshot', 'P1', $snapshotMismatch === 0, 0, $snapshotMismatch);
    phase('conciliacion');

    // Hallazgos con evidencia (no rompen P0, pero quedan registrados).
    $noShowDepositRetained = q1("SELECT COALESCE(SUM(deposit_paid_cents),0) AS v FROM appointments
        WHERE tenant_id=? AND status='no_show'", [$tid]);
    if ($creditFirst['casos'] > 0) {
        $findings[] = ['id' => 'sena_credito_mas_mp_pisa_deposit_paid', 'severidad' => 'P1',
            'detalle' => 'mp_apply_payment (integrations.php) hace deposit_paid_cents = importe MP '
                . 'en vez de sumar: si la clienta aplicó crédito parcial y paga el resto por MP, '
                . 'la parte de crédito desaparece de deposit_paid y la venta le cobra de más.',
            'casos' => $creditFirst['casos'], 'diferencia_cents' => $creditFirst['diferencia_cents']];
    }
    if ($debtMismatchClients > 0) {
        $findings[] = ['id' => 'deuda_noshow_pisada_por_venta', 'severidad' => 'P1',
            'detalle' => 'refresh_sale_totals/void_sale recalculan clients.debt_cents solo desde '
                . 'ventas parciales: la deuda registrada en care_mark_no_show se pierde en el '
                . 'próximo cobro de esa clienta.',
            'clientas' => $debtMismatchClients, 'diferencia_cents' => $debtLost];
    }
    $noShowForfeitedCash = q1("SELECT COALESCE(SUM(amount_cents),0) AS v FROM cash_movements
        WHERE tenant_id=? AND type='deposit_forfeited' AND idempotency_key LIKE 'deposit-forfeited-appt-%'", [$tid]);
    if ($noShowDepositRetained > $noShowForfeitedCash) {
        $findings[] = ['id' => 'sena_noshow_no_entra_a_caja', 'severidad' => 'P1',
            'detalle' => 'Seña de no-show retenida sin movimiento de caja deposit_forfeited.',
            'retenido_cents' => $noShowDepositRetained, 'en_caja_cents' => $noShowForfeitedCash];
    }
    $followPendingDue = q1("SELECT COUNT(*) AS v FROM followup_tasks WHERE tenant_id=?
        AND status='pending' AND due_at<=? AND type IN ('followup_48h','next_appointment')",
        [$tid, now_str()]);
    if ($followPendingDue > 0) {
        $findings[] = ['id' => 'followup_no_se_marca_tras_encolar_wa', 'severidad' => 'P2',
            'detalle' => 'jobs_run encola el WhatsApp de seguimiento/mantenimiento pero la tarea '
                . 'queda pending vencida (el dedupe evita reenvío; la lista interna nunca se limpia sola).',
            'tareas_pending_vencidas' => $followPendingDue];
    }
    if (($cnt['devoluciones_mp_parciales_rechazadas'] ?? 0) > 0) {
        $findings[] = ['id' => 'devolucion_mp_parcial_imposible', 'severidad' => 'P1',
            'detalle' => 'mp_request_refund parcial arma el payload con importe '
                . 'refundado+parcial y mp_apply_payment lo rechaza por no coincidir con el '
                . 'importe de la intención: solo se puede devolver el total.',
            'casos' => $cnt['devoluciones_mp_parciales_rechazadas']];
    }
    if ($fixedSettlementSum !== $fixedCorrectSum || $rentSettlementSum !== $rentCorrectSum) {
        $findings[] = ['id' => 'fijo_alquiler_doble_prorrateo', 'severidad' => 'P0',
            'detalle' => 'fixed_accrued/rent_due (money.php): amount = base * trabajados/'
                . 'días_período * (rango/período) cuando el rango supera un período. '
                . 'trabajados/días_período ya cuenta los períodos: el segundo factor '
                . 'duplica la escala (acuerdo semanal liquidado a 36 días => ~x26 la base '
                . 'semanal en vez de ~x5).',
            'fijo_liquidado_cents' => $fixedSettlementSum, 'fijo_correcto_cents' => $fixedCorrectSum,
            'alquiler_liquidado_cents' => $rentSettlementSum, 'alquiler_correcto_cents' => $rentCorrectSum];
    }
    if (($cnt['credito_no_aplicable_vencido'] ?? 0) > 0) {
        $findings[] = ['id' => 'saldo_credito_incluye_vencido', 'severidad' => 'P2',
            'detalle' => 'clients.credit_cents incluye crédito vencido hasta que '
                . 'client_credit_summary dispara expire_client_credits; al cobrar, '
                . 'consume_client_credit lo saltea y el pago con crédito falla.',
            'casos' => $cnt['credito_no_aplicable_vencido']];
    }
    $openCompleted = q1("SELECT COUNT(*) AS v FROM sales s JOIN appointments a
        ON a.id=s.appointment_id WHERE s.tenant_id=? AND s.status='open' AND a.status='completed'", [$tid]);
    if ($openCompleted > 0) {
        $findings[] = ['id' => 'venta_reabierta_turno_completed', 'severidad' => 'P2',
            'detalle' => 'Devolución MP total de una venta sin seña: la venta vuelve a '
                . 'open con collected 0 pero el turno queda completed (refresh_sale_totals '
                . 'solo pasa a completed al cerrar, nunca revierte).',
            'casos' => $openCompleted];
    }
    $findings[] = ['id' => 'mover_turno_sin_funcion_dominio', 'severidad' => 'P2',
        'detalle' => 'La reprogramación vive solo en action_move_appointment (pages/panel.php, '
            . 'HTTP+redirect) y no encola WhatsApp de aviso; el harness replicó su lógica.'];

    // ================= SALIDA ================================================
    $volume = [
        'empleadas' => q1('SELECT COUNT(*) AS v FROM professionals WHERE tenant_id=?', [$tid]),
        'acuerdos_por_tipo' => byStatus('agreements', $tid, 'type'),
        'clientas' => q1('SELECT COUNT(*) AS v FROM clients WHERE tenant_id=?', [$tid]),
        'turnos_total' => q1('SELECT COUNT(*) AS v FROM appointments WHERE tenant_id=?', [$tid]),
        'turnos_por_estado' => byStatus('appointments', $tid),
        'ventas_total' => q1('SELECT COUNT(*) AS v FROM sales WHERE tenant_id=?', [$tid]),
        'ventas_por_estado' => byStatus('sales', $tid),
        'pagos_venta_por_metodo' => [],
        'comprobantes_por_estado' => byStatus('sale_payments', $tid, 'proof_status'),
        'skus' => q1('SELECT COUNT(*) AS v FROM stock_items WHERE tenant_id=?', [$tid]),
        'skus_por_tipo' => byStatus('stock_items', $tid, 'kind'),
        'movimientos_stock' => q1('SELECT COUNT(*) AS v FROM stock_movements WHERE tenant_id=?', [$tid]),
        'movimientos_stock_por_tipo' => byStatus('stock_movements', $tid, 'type'),
        'wa_outbox_total' => q1('SELECT COUNT(*) AS v FROM wa_outbox WHERE tenant_id=?', [$tid]),
        'wa_por_estado' => byStatus('wa_outbox', $tid),
        'wa_por_plantilla' => byStatus('wa_outbox', $tid, 'template_name'),
        'wa_contactos_por_optin' => byStatus('wa_contacts', $tid, 'opt_in_status'),
        'mp_intenciones_por_estado' => byStatus('mp_payment_intents', $tid),
        'mp_intenciones_por_tipo' => byStatus('mp_payment_intents', $tid, 'kind'),
        'followups_por_tipo_estado' => [],
        'recordatorios_por_estado' => byStatus('appointment_reminders', $tid),
        'lista_espera_por_estado' => byStatus('waitlist', $tid),
        'ofertas_por_estado' => byStatus('waitlist_offers', $tid),
        'creditos_por_tipo' => byStatus('client_credits', $tid, 'type'),
        'ledger_por_tipo' => byStatus('ledger_entries', $tid, 'type'),
        'pagos_equipo_por_tipo' => byStatus('team_payments', $tid, 'type'),
        'caja_movimientos' => q1('SELECT COUNT(*) AS v FROM cash_movements WHERE tenant_id=?', [$tid]),
        'audit_log' => q1('SELECT COUNT(*) AS v FROM audit_log WHERE tenant_id=?', [$tid]),
        'notificaciones' => q1('SELECT COUNT(*) AS v FROM notifications WHERE tenant_id=?', [$tid]),
        'tareas_integracion' => q1('SELECT COUNT(*) AS v FROM integration_tasks WHERE tenant_id=?', [$tid]),
        'ventas_open_detalle' => all("SELECT s.id, s.appointment_id, s.total_due_cents,
            s.collected_cents, s.deposit_applied_cents, a.status AS appt_status
            FROM sales s LEFT JOIN appointments a ON a.id=s.appointment_id
            WHERE s.tenant_id=? AND s.status='open' LIMIT 10", [$tid]),
        'turnos_pending_detalle' => all("SELECT id, starts_at, deposit_cents, deposit_paid_cents, created_at
            FROM appointments WHERE tenant_id=? AND status='pending_deposit' LIMIT 10", [$tid]),
    ];
    foreach (all("SELECT method, status, COUNT(*) c, COALESCE(SUM(amount_cents),0) s
                  FROM sale_payments WHERE tenant_id=? GROUP BY method,status ORDER BY method", [$tid]) as $r) {
        $volume['pagos_venta_por_metodo'][$r['method'] . '/' . $r['status']] =
            ['n' => (int)$r['c'], 'cents' => (int)$r['s']];
    }
    foreach (all('SELECT type, status, COUNT(*) c FROM followup_tasks WHERE tenant_id=?
                  GROUP BY type,status ORDER BY type,status', [$tid]) as $r) {
        $volume['followups_por_tipo_estado'][$r['type'] . '/' . $r['status']] = (int)$r['c'];
    }

    $p0Fails = array_values(array_filter($checks, fn($c) => $c['severidad'] === 'P0' && !$c['ok']));
    $p1Fails = array_values(array_filter($checks, fn($c) => $c['severidad'] === 'P1' && !$c['ok']));
    $dbBytes = is_file($dbFile) ? filesize($dbFile) : 0;
    $result = [
        'harness' => 'sim_mes_grande',
        'semilla' => $seed,
        'tenant' => ['id' => $tid, 'slug' => 'simulacion-mes-grande',
            'nombre' => 'SIMULACIÓN mes grande — salón ficticio, sin clientas reales'],
        'fechas' => ['mes_simulado' => [$simStart, $simEnd], 'feriado' => $feriado,
            'cola_futura' => [date('Y-m-d', strtotime($today . ' +2 days')),
                              date('Y-m-d', strtotime($today . ' +8 days'))],
            'hoy_real' => $today,
            'nota_caja' => 'Caja/ledger/ventas fechan hoy real (hardcode en money.php); '
                . 'gastos fechados en el mes vía add_cash_movement. Conciliación por tenant total.'],
        'objetivo' => ['empleadas' => 30, 'clientas' => 1500, 'dias_mes' => 30,
            'turnos' => '~3600', 'ventas' => '~2800', 'skus' => 80],
        'volumen' => $volume,
        'contadores' => $cnt,
        'tiempos_fase_seg' => $phases,
        'tiempo_total_seg' => round(microtime(true) - $tStart, 3),
        'db_bytes' => $dbBytes,
        'db_conservada' => $keepDb ? $dbFile : null,
        'jobs' => ['corrida_1' => $jobs1, 'corrida_2' => $jobs2,
            'wa_procesados_extra' => $waProcessed],
        'caja' => ['entradas_cents' => $cashIn, 'salidas_cents' => $cashOut,
            'neto_cents' => $cashIn - $cashOut, 'por_tipo' => $cashByType,
            'resumen_hoy' => array_diff_key($summary, ['session' => 1, 'movements' => 1])],
        'liquidaciones' => $settleDetail,
        'conciliacion' => ['checks' => $checks,
            'p0_fallidos' => count($p0Fails), 'p1_fallidos' => count($p1Fails)],
        'hallazgos' => $findings,
        'errores_inesperados' => $errorCount,
        'errores_detalle' => $errors,
        'ok' => $p0Fails === [] && $errorCount === 0,
    ];
    if ($p0Fails !== [] || $errorCount > 0) $exitCode = 1;
} catch (Throwable $e) {
    $exitCode = 2;
    $result = ['harness' => 'sim_mes_grande', 'ok' => false,
        'fatal' => $e->getMessage(), 'en' => $e->getFile() . ':' . $e->getLine(),
        'tiempos_fase_seg' => $phases, 'contadores' => $cnt,
        'errores_inesperados' => $errorCount, 'errores_detalle' => $errors];
    fwrite(STDERR, "[sim-grande] FATAL: {$e->getMessage()} en {$e->getFile()}:{$e->getLine()}\n");
}

// Limpieza: comprobantes creados en el storage real de la app + DB tmp.
try {
    if (isset($tid)) {
        foreach (all("SELECT proof_storage_name FROM sale_payments
                      WHERE tenant_id=? AND proof_storage_name IS NOT NULL", [$tid]) as $r) {
            @unlink(transfer_proof_dir() . '/' . basename($r['proof_storage_name']));
        }
    }
} catch (Throwable) { /* limpieza best-effort */ }
$json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo $json . "\n";
if ($outFile !== '') file_put_contents($outFile, $json . "\n");
if (!$keepDb) {
    @unlink($dbFile);
    @unlink($tmpDir . '/comprobante.png');
    @rmdir($tmpDir . '/backups');
    @rmdir($tmpDir);
}
exit($exitCode);
