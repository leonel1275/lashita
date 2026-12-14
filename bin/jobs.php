<?php
declare(strict_types=1);
// Tareas automáticas: señas vencidas, ofertas de espera, recordatorios simulados.
// Cron sugerido: */10 * * * * php /home/lashstg/app/bin/jobs.php
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/backup.php';
require $root . '/src/integrations.php';
require $root . '/src/mp_gateway.php';
require $root . '/src/jobs.php';
migrate();
$lock = job_lock('jobs');
if (!$lock) { fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), "jobs: ya hay una corrida en curso\n"); exit(2); }
$runId = job_record('jobs', 'running');
try {
    $result = jobs_run();
    job_record('jobs', 'ok', json_encode($result), $runId);
    echo json_encode(['ok' => true] + $result) . PHP_EOL;
} catch (Throwable $ex) {
    job_record('jobs', 'failed', $ex->getMessage(), $runId);
    audit(null, null, 'jobs_failed_alert', 'jobs', null, ['error' => $ex->getMessage()]);
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), 'jobs falló: ' . $ex->getMessage() . PHP_EOL);
    exit(1);
}
