<?php
declare(strict_types=1);

// Backup y restauración (rebanada 4).
// Paquete fuera del docroot, permisos 0600/0700: código (sin config.php ni
// secretos), base completa, fotos privadas y uploads. Manifest con checksum
// SHA-256 por archivo y conteo+hash por tabla. Cifrado opcional AES-256-GCM
// con LASHITA_BACKUP_PASSPHRASE (la frase nunca va dentro del paquete).

function backup_root(): string
{
    $dir = config()['backup_dir'] ?: dirname(__DIR__, 2) . '/backups-lashita';
    return rtrim($dir, '/');
}

function job_record(string $job, string $status, ?string $detail = null, ?int $id = null): int
{
    if ($id) {
        q('UPDATE job_runs SET status = ?, finished_at = ?, detail = ? WHERE id = ?',
            [$status, now_str(), $detail, $id]);
        return $id;
    }
    q('INSERT INTO job_runs (job,status,started_at,detail) VALUES (?,?,?,?)',
        [$job, $status, now_str(), $detail]);
    return last_id();
}

/** Lock anti-doble corrida. Devuelve handle o null si ya hay una corrida. */
function job_lock(string $name): mixed
{
    $dir = dirname(__DIR__) . '/storage';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $fh = fopen($dir . '/job-' . $name . '.lock', 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) return null;
    return $fh;
}

function backup_tables(PDO $pdo): array
{
    if (str_starts_with((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'mysql')
        || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return array_map(fn($r) => array_values($r)[0],
            $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_ASSOC));
    }
    return array_map(fn($r) => $r['name'], $pdo->query(
        "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_ASSOC));
}

function backup_table_stats(PDO $pdo, array $tables): array
{
    $stats = [];
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    foreach ($tables as $table) {
        $safe = str_replace(['"', '`'], '', $table);
        $rows = $pdo->query('SELECT * FROM ' . ($mysql ? "`$safe`" : "\"$safe\""))
            ->fetchAll(PDO::FETCH_ASSOC);
        // Orden estable para hash comparable entre origen y destino.
        usort($rows, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $stats[$table] = [
            'count' => count($rows),
            'sha256' => hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE)),
        ];
    }
    return $stats;
}

/** Dump SQL portable (DDL + INSERT) sin depender de mysqldump. */
function backup_dump_sql(PDO $pdo, bool $mysql): string
{
    $out = "-- Lashita backup " . now_str() . "\n";
    $out .= $mysql ? "SET FOREIGN_KEY_CHECKS=0;\n" : "PRAGMA foreign_keys=OFF;\n";
    foreach (backup_tables($pdo) as $table) {
        $safe = str_replace(['"', '`'], '', $table);
        if ($mysql) {
            $row = $pdo->query("SHOW CREATE TABLE `$safe`")->fetch(PDO::FETCH_ASSOC);
            $ddl = array_values($row)[1];
            $out .= "DROP TABLE IF EXISTS `$safe`;\n$ddl;\n";
            $q = "`$safe`";
        } else {
            $ddl = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name = "
                . $pdo->quote($table))->fetchColumn();
            $out .= "DROP TABLE IF EXISTS \"$safe\";\n$ddl;\n";
            $q = "\"$safe\"";
        }
        foreach ($pdo->query("SELECT * FROM $q")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols = implode(',', array_map(fn($c) => $mysql ? "`$c`" : "\"$c\"", array_keys($row)));
            $vals = implode(',', array_map(
                fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row)));
            $out .= "INSERT INTO $q ($cols) VALUES ($vals);\n";
        }
    }
    // Índices (SQLite los guarda aparte; en MySQL van dentro del CREATE).
    if (!$mysql) {
        foreach ($pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL")
                     ->fetchAll(PDO::FETCH_COLUMN) as $idx) {
            $out .= $idx . ";\n";
        }
        $out .= "PRAGMA foreign_keys=ON;\n";
    } else {
        $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    }
    return $out;
}

function backup_encrypt(string $plain, string $passphrase): string
{
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 200000, 32, true);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('No se pudo cifrar el backup.');
    return "LASHITA-ENC-1\n" . base64_encode($salt) . "\n" . base64_encode($iv) . "\n"
        . base64_encode($tag) . "\n" . $cipher;
}

function backup_decrypt(string $blob, string $passphrase): string
{
    $parts = explode("\n", $blob, 5);
    if (count($parts) !== 5 || $parts[0] !== 'LASHITA-ENC-1') {
        throw new RuntimeException('Archivo cifrado no reconocido.');
    }
    $key = hash_pbkdf2('sha256', $passphrase, base64_decode($parts[1]), 200000, 32, true);
    $plain = openssl_decrypt($parts[4], 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        base64_decode($parts[2]), base64_decode($parts[3]));
    if ($plain === false) throw new RuntimeException('No se pudo descifrar (frase incorrecta o archivo dañado).');
    return $plain;
}

function backup_add_dir(PharData $tar, string $base, string $rel, array $skip): void
{
    $full = $base . '/' . $rel;
    if (!is_dir($full)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $path = $rel . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($full) + 1));
        foreach ($skip as $s) {
            if ($path === $s || str_starts_with($path, $s . '/')) continue 2;
        }
        $tar->addFile($file->getPathname(), $path);
    }
}

/** Crea un backup completo. Devuelve [rutaPaquete, manifest]. */
function backup_create(?string $destRoot = null, ?int $keep = null): array
{
    $root = dirname(__DIR__);
    $destRoot = $destRoot ?: backup_root();
    $keep = $keep ?? max(1, (int)config()['backup_keep']);
    if (!is_dir($destRoot)) mkdir($destRoot, 0700, true);
    chmod($destRoot, 0700);
    $stamp = date('Ymd-His');
    $pkg = $destRoot . '/lashita-' . $stamp;
    if (is_dir($pkg)) $pkg .= '-' . bin2hex(random_bytes(2));
    mkdir($pkg, 0700, true);

    $pdo = db();
    $mysql = is_mysql();
    $tables = backup_tables($pdo);
    $stats = backup_table_stats($pdo, $tables);

    // Base
    $sql = backup_dump_sql($pdo, $mysql);
    $dbGz = gzencode($sql, 6);
    if ($dbGz === false) throw new RuntimeException('No se pudo comprimir la base.');

    // Código + fotos privadas + uploads, sin secretos ni base local.
    $tarPath = $pkg . '/code.tar';
    $tar = new PharData($tarPath);
    foreach (['src', 'public', 'bin', 'migrations', 'integrations'] as $dir) {
        backup_add_dir($tar, $root, $dir, ['public/uploads']);
    }
    foreach (['README.md', '.htaccess', '.gitignore'] as $f) {
        if (is_file($root . '/' . $f)) $tar->addFile($root . '/' . $f, $f);
    }
    backup_add_dir($tar, $root, 'storage/client-photos', []);
    backup_add_dir($tar, $root, 'storage/transfer-proofs', []);
    backup_add_dir($tar, $root, 'public/uploads', []);
    unset($tar);
    $codeGz = gzencode((string)file_get_contents($tarPath), 6);
    unlink($tarPath);
    if ($codeGz === false) throw new RuntimeException('No se pudo comprimir el código.');

    $pass = (string)(config()['backup_passphrase'] ?? '');
    $files = [];
    foreach (['db.sql.gz' => $dbGz, 'code.tar.gz' => $codeGz] as $name => $content) {
        $finalName = $name;
        if ($pass !== '') {
            $content = backup_encrypt($content, $pass);
            $finalName = $name . '.enc';
        }
        file_put_contents($pkg . '/' . $finalName, $content);
        chmod($pkg . '/' . $finalName, 0600);
        $files[$finalName] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
    }

    $manifest = [
        'app' => 'lashita', 'version' => config()['app_version'],
        'env' => config()['app_env'], 'created_at' => now_str(),
        'db_driver' => $mysql ? 'mysql' : 'sqlite',
        'encrypted' => $pass !== '',
        'files' => $files,
        'tables' => $stats,
        'secrets_included' => false,
    ];
    file_put_contents($pkg . '/manifest.json',
        json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    chmod($pkg . '/manifest.json', 0600);

    // Retención: conservar los últimos $keep paquetes.
    $pkgs = glob($destRoot . '/lashita-*', GLOB_ONLYDIR) ?: [];
    sort($pkgs);
    while (count($pkgs) > $keep) {
        $old = array_shift($pkgs);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($old, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($old);
    }
    return [$pkg, $manifest];
}

function backup_read_manifest(string $pkg): array
{
    $file = rtrim($pkg, '/') . '/manifest.json';
    if (!is_file($file)) throw new RuntimeException('No hay manifest.json en el paquete.');
    $manifest = json_decode((string)file_get_contents($file), true);
    if (!is_array($manifest) || ($manifest['app'] ?? '') !== 'lashita') {
        throw new RuntimeException('Manifest inválido.');
    }
    foreach ($manifest['files'] as $name => $info) {
        $path = rtrim($pkg, '/') . '/' . $name;
        if (!is_file($path)) throw new RuntimeException("Falta $name en el paquete.");
        if (!hash_equals($info['sha256'], hash_file('sha256', $path))) {
            throw new RuntimeException("Checksum no coincide: $name está dañado o fue modificado.");
        }
    }
    return $manifest;
}

function backup_extract_file(string $pkg, array $manifest, string $baseName): string
{
    foreach (array_keys($manifest['files']) as $name) {
        if ($name === $baseName || $name === $baseName . '.enc') {
            $content = (string)file_get_contents(rtrim($pkg, '/') . '/' . $name);
            if (str_ends_with($name, '.enc')) {
                $pass = (string)(config()['backup_passphrase'] ?? '');
                if ($pass === '') throw new RuntimeException('El backup está cifrado y falta LASHITA_BACKUP_PASSPHRASE.');
                $content = backup_decrypt($content, $pass);
            }
            $plain = gzdecode($content);
            if ($plain === false) throw new RuntimeException("No se pudo descomprimir $baseName.");
            return $plain;
        }
    }
    throw new RuntimeException("El paquete no contiene $baseName.");
}

/**
 * Restaura en destino AISLADO. Nunca pisa la base ni la carpeta vivas:
 * el DSN destino debe diferir del actual y la carpeta no puede ser la app.
 */
function backup_restore(string $pkg, string $targetDsn, ?string $targetUser,
                        ?string $targetPass, string $targetDir): array
{
    $started = microtime(true);
    $manifest = backup_read_manifest($pkg);
    if ($targetDsn === config()['db_dsn']) {
        throw new RuntimeException('Destino rechazado: es la base viva. La restauración va a una base aislada.');
    }
    $appRoot = realpath(dirname(__DIR__));
    $targetReal = realpath($targetDir) ?: $targetDir;
    if ($targetReal === $appRoot || str_starts_with($targetReal . '/', $appRoot . '/')) {
        throw new RuntimeException('Destino rechazado: la carpeta es la aplicación viva.');
    }
    $sql = backup_extract_file($pkg, $manifest, 'db.sql.gz');
    $targetMysql = str_starts_with($targetDsn, 'mysql:');
    if ($targetMysql !== (($manifest['db_driver'] ?? '') === 'mysql')) {
        throw new RuntimeException('El motor destino no coincide con el del backup.');
    }
    $pdo = new PDO($targetDsn, $targetUser, $targetPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if (!$targetMysql) $pdo->exec('PRAGMA foreign_keys = OFF');
    // Importar sentencia por sentencia (el dump no trae delimitadores raros:
    // los valores van escapados con PDO::quote del origen).
    foreach (backup_split_sql($sql) as $stmt) {
        $pdo->exec($stmt);
    }
    // Código + fotos a la carpeta destino.
    if (!is_dir($targetDir)) mkdir($targetDir, 0700, true);
    $tarPlain = backup_extract_file($pkg, $manifest, 'code.tar.gz');
    $tmpTar = $targetDir . '/.restore-code.tar';
    file_put_contents($tmpTar, $tarPlain);
    $tar = new PharData($tmpTar);
    $tar->extractTo($targetDir, null, true);
    unset($tar);
    unlink($tmpTar);

    $stats = backup_table_stats($pdo, backup_tables($pdo));
    $mismatch = [];
    foreach ($manifest['tables'] as $table => $info) {
        if (!isset($stats[$table]) || $stats[$table]['count'] !== $info['count']
            || !hash_equals($info['sha256'], $stats[$table]['sha256'])) {
            $mismatch[] = $table;
        }
    }
    return [
        'manifest' => $manifest,
        'tables_restored' => count($stats),
        'rows_restored' => array_sum(array_map(fn($s) => $s['count'], $stats)),
        'mismatch' => $mismatch,
        'seconds' => round(microtime(true) - $started, 2),
    ];
}

function backup_split_sql(string $sql): array
{
    $stmts = [];
    $buf = '';
    $inStr = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $buf .= $ch;
        if ($inStr) {
            if ($ch === '\\') { $buf .= $sql[++$i] ?? ''; continue; }
            if ($ch === "'") {
                if (($sql[$i + 1] ?? '') === "'") { $buf .= $sql[++$i]; continue; }
                $inStr = false;
            }
            continue;
        }
        if ($ch === "'") $inStr = true;
        elseif ($ch === ';') {
            $stmt = trim($buf);
            if ($stmt !== '' && $stmt !== ';') $stmts[] = $stmt;
            $buf = '';
        }
    }
    if (trim($buf) !== '') $stmts[] = trim($buf);
    return array_values(array_filter($stmts,
        fn($s) => !str_starts_with($s, '--')));
}
