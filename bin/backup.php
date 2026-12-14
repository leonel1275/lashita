<?php
declare(strict_types=1);
// Backup diario: código + base + fotos privadas, fuera del docroot.
// Uso: php bin/backup.php [--dir=/ruta] [--keep=14]
// Cron sugerido: 15 3 * * * php /home/lashstg/app/bin/backup.php
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/backup.php';
migrate();
$opts = getopt('', ['dir::', 'keep::']);
$lock = job_lock('backup');
if (!$lock) { fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), "backup: ya hay una corrida en curso\n"); exit(2); }
$runId = job_record('backup', 'running');
try {
    [$pkg, $manifest] = backup_create($opts['dir'] ?? null,
        isset($opts['keep']) ? (int)$opts['keep'] : null);
    $detail = json_encode(['package' => basename($pkg),
        'tables' => count($manifest['tables']),
        'rows' => array_sum(array_map(fn($t) => $t['count'], $manifest['tables'])),
        'encrypted' => $manifest['encrypted']], JSON_UNESCAPED_UNICODE);
    job_record('backup', 'ok', $detail, $runId);
    audit(null, null, 'backup_created', 'backup', null, ['package' => basename($pkg)]);
    echo json_encode(['ok' => true, 'package' => $pkg,
        'tables' => count($manifest['tables']), 'encrypted' => $manifest['encrypted']],
        JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $ex) {
    job_record('backup', 'failed', $ex->getMessage(), $runId);
    // Alerta simulada: queda registrada para conectar mail/WhatsApp de Hostintiva.
    audit(null, null, 'backup_failed_alert', 'backup', null, ['error' => $ex->getMessage()]);
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), 'backup falló: ' . $ex->getMessage() . PHP_EOL);
    exit(1);
}
