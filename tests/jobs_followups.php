<?php
declare(strict_types=1);

// Tests jobs: seguimiento 48 h vs aviso de mantenimiento (next_appointment)
// vs garantía (interna) sobre SQLite temporal. Sin mensajes reales: outbox
// fake. Uso: php tests/jobs_followups.php

$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-jobs-followups-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'test',
    'LASHITA_SEED_PASSWORD' => 'clave-de-test-123',
    'LASHITA_INTEGRATION_ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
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
register_shutdown_function(fn() => @unlink($dbFile));

require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/jobs.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$proId = (int)one('SELECT id FROM professionals WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tid])['id'];

// Corrida de calentamiento: procesa lo vencido del seed para que los conteos
// de las corridas de prueba sean solo de estas fixtures.
jobs_run();

$seq = 0;
function fixture_client(int $tid, bool $optIn): array
{
    global $seq;
    $seq++;
    $phone = '+54 9 11 7000 10' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
    q('INSERT INTO clients (tenant_id,name,phone,created_at) VALUES (?,?,?,?)',
        [$tid, 'Clienta Jobs ' . $seq, $phone, now_str()]);
    $client = one('SELECT * FROM clients WHERE id = ?', [last_id()]);
    if ($optIn) wa_set_opt_ins($tid, (int)$client['id'], $phone, ['transactional','care','marketing'], 'test_jobs');
    else wa_set_opt_in($tid, (int)$client['id'], $phone, false, 'test_jobs');
    return $client;
}
function fixture_appointment(int $tid, int $clientId, int $proId, int $offsetDays, string $status): int
{
    $start = date('Y-m-d H:i:s', time() + $offsetDays * 86400);
    $end = date('Y-m-d H:i:s', time() + $offsetDays * 86400 + 3600);
    q('INSERT INTO appointments
       (tenant_id,client_id,professional_id,starts_at,service_ends_at,block_ends_at,status,source,created_at)
       VALUES (?,?,?,?,?,?,?,?,?)',
        [$tid, $clientId, $proId, $start, $end, $end, $status, 'internal', now_str()]);
    return (int)last_id();
}
function fixture_task(int $tid, int $clientId, int $apptId, int $proId, string $type): int
{
    q('INSERT INTO followup_tasks
       (tenant_id,client_id,appointment_id,professional_id,type,due_at,status,channel,note,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$tid, $clientId, $apptId, $proId, $type,
         date('Y-m-d H:i:s', time() - 3600), 'pending', 'simulated_whatsapp',
         'Tarea de prueba ' . $type, now_str()]);
    return (int)last_id();
}
function outbox_for_task(int $taskId): array
{
    return all('SELECT * FROM wa_outbox WHERE dedupe_key = ?', ['wa-followup-' . $taskId]);
}

// A: mantenimiento vencido, sin turno futuro -> mantenimiento_turno.
$clientA = fixture_client($tid, true);
$originA = fixture_appointment($tid, (int)$clientA['id'], $proId, -21, 'completed');
$taskA = fixture_task($tid, (int)$clientA['id'], $originA, $proId, 'next_appointment');

// B: mantenimiento vencido pero ya reservó (pending_deposit futuro) -> suprimido.
$clientB = fixture_client($tid, true);
$originB = fixture_appointment($tid, (int)$clientB['id'], $proId, -21, 'completed');
$futureB = fixture_appointment($tid, (int)$clientB['id'], $proId, 7, 'pending_deposit');
$taskB = fixture_task($tid, (int)$clientB['id'], $originB, $proId, 'next_appointment');

// C: garantía vencida -> tarea interna, sin WhatsApp.
$clientC = fixture_client($tid, true);
$originC = fixture_appointment($tid, (int)$clientC['id'], $proId, -7, 'completed');
$taskC = fixture_task($tid, (int)$clientC['id'], $originC, $proId, 'guarantee');

// D: seguimiento 48 h vencido -> seguimiento_48h (como antes).
$clientD = fixture_client($tid, true);
$originD = fixture_appointment($tid, (int)$clientD['id'], $proId, -2, 'completed');
$taskD = fixture_task($tid, (int)$clientD['id'], $originD, $proId, 'followup_48h');

// E: opt-out con mantenimiento vencido -> no recibe.
$clientE = fixture_client($tid, false);
$originE = fixture_appointment($tid, (int)$clientE['id'], $proId, -21, 'completed');
$taskE = fixture_task($tid, (int)$clientE['id'], $originE, $proId, 'next_appointment');

// F: turno futuro cancelado no suprime el aviso de mantenimiento.
$clientF = fixture_client($tid, true);
$originF = fixture_appointment($tid, (int)$clientF['id'], $proId, -21, 'completed');
fixture_appointment($tid, (int)$clientF['id'], $proId, 7, 'cancelled');
$taskF = fixture_task($tid, (int)$clientF['id'], $originF, $proId, 'next_appointment');

echo "== Plantilla de mantenimiento ==\n";
$tpl = one("SELECT * FROM wa_templates WHERE name = 'mantenimiento_turno' AND language = 'es_AR'");
check('existe plantilla mantenimiento_turno', $tpl !== null);
check('identifica al salón con {{1}} y no inventa link',
    $tpl && str_contains($tpl['body'], '{{1}}') && !str_contains($tpl['body'], 'http'));

echo "== Primera corrida ==\n";
$r1 = jobs_run();
$rowsA = outbox_for_task($taskA);
check('mantenimiento encola mantenimiento_turno una vez',
    count($rowsA) === 1 && $rowsA[0]['template_name'] === 'mantenimiento_turno',
    json_encode(array_column($rowsA, 'template_name')));
check('texto de mantenimiento, no el de seguimiento 48 h',
    $rowsA && str_contains($rowsA[0]['body_rendered'], 'mantenimiento')
    && !str_contains($rowsA[0]['body_rendered'], 'Cómo quedó')
    && str_contains($rowsA[0]['body_rendered'], $tenant['name']));
check('sin turno futuro no se suprime (turno cancelado no cuenta)',
    count(outbox_for_task($taskF)) === 1
    && outbox_for_task($taskF)[0]['template_name'] === 'mantenimiento_turno');
check('ya reservó: no se encola aviso de mantenimiento', outbox_for_task($taskB) === []);
$taskBRow = one('SELECT * FROM followup_tasks WHERE id = ?', [$taskB]);
check('ya reservó: tarea cancelada con nota auditable',
    $taskBRow['status'] === 'cancelled' && !empty($taskBRow['resolved_at'])
    && str_contains((string)$taskBRow['note'], 'suprimido')
    && str_contains((string)$taskBRow['note'], '#' . $futureB));
check('ya reservó: auditoría registrada',
    (int)one("SELECT COUNT(*) c FROM audit_log WHERE action = 'followup_maintenance_suppressed'
              AND entity = 'followup_task' AND entity_id = ?", [$taskB])['c'] === 1);
check('maintenance_suppressed cuenta 1', ($r1['maintenance_suppressed'] ?? -1) === 1,
    json_encode($r1));
check('garantía no encola WhatsApp y sigue pendiente',
    outbox_for_task($taskC) === []
    && one('SELECT status FROM followup_tasks WHERE id = ?', [$taskC])['status'] === 'pending');
$rowsD = outbox_for_task($taskD);
check('followup_48h sigue encolando seguimiento_48h',
    count($rowsD) === 1 && $rowsD[0]['template_name'] === 'seguimiento_48h');
$rowsE = outbox_for_task($taskE);
check('opt-out no recibe (sin queued/sent)',
    array_filter($rowsE, fn($r) => in_array($r['status'], ['queued', 'sent'], true)) === []
    && ($rowsE === [] || $rowsE[0]['last_error'] === 'opt-out'));
check('wa_queued cuenta solo encolados nuevos reales (A + D + F = 3)',
    $r1['wa_queued'] === 3, 'dio ' . $r1['wa_queued']);

echo "== Segunda corrida (idempotencia) ==\n";
$r2 = jobs_run();
check('mantenimiento no se re-encola', count(outbox_for_task($taskA)) === 1);
check('seguimiento no se re-encola', count(outbox_for_task($taskD)) === 1);
check('wa_queued segunda corrida = 0 (no infla con dedupe)',
    $r2['wa_queued'] === 0, 'dio ' . $r2['wa_queued']);
check('suprimida no se vuelve a contar', ($r2['maintenance_suppressed'] ?? -1) === 0);
check('garantía sigue sin WhatsApp tras segunda corrida', outbox_for_task($taskC) === []);

echo "\n$pass OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
