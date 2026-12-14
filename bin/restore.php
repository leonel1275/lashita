<?php
declare(strict_types=1);
// Restauración SOLO a destino aislado (nunca pisa la base/carpeta vivas).
// Uso: php bin/restore.php --from=/ruta/lashita-AAAAMMDD-HHMMSS \
//        --target-dsn='sqlite:/tmp/restaurado.sqlite' --target-dir=/tmp/lashita-restaurado
// MySQL: --target-dsn='mysql:host=localhost;dbname=lashstg_restore' \
//        --target-user=... (clave por env LASHITA_RESTORE_PASS)
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/backup.php';
$opts = getopt('', ['from:', 'target-dsn:', 'target-dir:', 'target-user::']);
if (empty($opts['from']) || empty($opts['target-dsn']) || empty($opts['target-dir'])) {
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), "Uso: php bin/restore.php --from=PAQUETE --target-dsn=DSN --target-dir=CARPETA\n");
    exit(2);
}
try {
    $result = backup_restore($opts['from'], $opts['target-dsn'],
        $opts['target-user'] ?? null, env('LASHITA_RESTORE_PASS'), $opts['target-dir']);
    echo json_encode(['ok' => $result['mismatch'] === [],
        'tables_restored' => $result['tables_restored'],
        'rows_restored' => $result['rows_restored'],
        'mismatch' => $result['mismatch'],
        'seconds' => $result['seconds']], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit($result['mismatch'] === [] ? 0 : 1);
} catch (Throwable $ex) {
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), 'restore falló: ' . $ex->getMessage() . PHP_EOL);
    exit(1);
}
