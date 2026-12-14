<?php
declare(strict_types=1);

if (in_array('America/Buenos_Aires', timezone_identifiers_list(), true)) {
    date_default_timezone_set('America/Buenos_Aires');
}

function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

// Config: variables de entorno o config.php fuera del docroot (nunca en el repo).
function config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $cfg = [
        'db_dsn'  => env('LASHITA_DB_DSN', 'sqlite:' . dirname(__DIR__) . '/storage/lashita.sqlite'),
        'db_user' => env('LASHITA_DB_USER'),
        'db_pass' => env('LASHITA_DB_PASS'),
        'app_env' => env('LASHITA_ENV', env('APP_ENV', 'local')),
        'base_url'=> env('LASHITA_BASE_URL', ''),
        'app_version' => env('LASHITA_VERSION', '0.8.2-integraciones-orden'),
        'panel_hmac_secret' => env('LASHITA_PANEL_HMAC_SECRET'),
        'backup_dir' => env('LASHITA_BACKUP_DIR'),
        'backup_keep' => (int)env('LASHITA_BACKUP_KEEP', '14'),
        'backup_passphrase' => env('LASHITA_BACKUP_PASSPHRASE'),
        // Integraciones (rebanada 5): sin credenciales reales en staging.
        'integrations_mode' => env('LASHITA_INTEGRATIONS_MODE', 'fake'),
        'integration_encryption_key' => env('LASHITA_INTEGRATION_ENCRYPTION_KEY'),
        'mp_client_id' => env('LASHITA_MP_CLIENT_ID'),
        'mp_client_secret' => env('LASHITA_MP_CLIENT_SECRET'),
        'mp_webhook_secret' => env('LASHITA_MP_WEBHOOK_SECRET'),
        'mp_redirect_uri' => env('LASHITA_MP_REDIRECT_URI'),
        'wa_phone_number_id' => env('LASHITA_WA_PHONE_NUMBER_ID'),
        'wa_waba_id' => env('LASHITA_WA_WABA_ID'),
        'wa_access_token' => env('LASHITA_WA_ACCESS_TOKEN'),
        'wa_app_secret' => env('LASHITA_WA_APP_SECRET'),
        'wa_verify_token' => env('LASHITA_WA_VERIFY_TOKEN'),
        'wa_graph_version' => env('LASHITA_WA_GRAPH_VERSION', 'v23.0'),
    ];
    $file = env('LASHITA_CONFIG_FILE', dirname(__DIR__) . '/config.php');
    if (is_file($file)) {
        $extra = require $file;
        if (is_array($extra)) $cfg = array_merge($cfg, $extra);
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = config();
    $pdo = new PDO($c['db_dsn'], $c['db_user'], $c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if (str_starts_with($c['db_dsn'], 'sqlite:')) {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
    }
    return $pdo;
}

function is_mysql(): bool { return str_starts_with(config()['db_dsn'], 'mysql:'); }
function is_staging(): bool { return config()['app_env'] === 'staging'; }

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}
function all(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }
function last_id(): int { return (int)db()->lastInsertId(); }

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money(int $cents): string { return '$' . number_format($cents / 100, 0, ',', '.'); }
function now_str(): string { return date('Y-m-d H:i:s'); }
function fmt_dt(string $dt): string
{
    $days = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $t = strtotime($dt);
    return $days[(int)date('w', $t)] . ' ' . date('d/m', $t) . ' · ' . date('H:i', $t);
}


function audit(?int $tenantId, ?int $userId, string $action, string $entity = '', ?int $entityId = null, array $detail = []): void
{
    try {
        q('INSERT INTO audit_log (tenant_id,user_id,action,entity,entity_id,detail,ip,created_at) VALUES (?,?,?,?,?,?,?,?)',
            [$tenantId, $userId, $action, $entity, $entityId, json_encode($detail, JSON_UNESCAPED_UNICODE),
             $_SERVER['REMOTE_ADDR'] ?? 'cli', now_str()]);
    } catch (Throwable) { /* la auditoría nunca rompe el flujo */ }
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['_flash'][] = ['msg' => $msg, 'type' => $type];
}
function flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}
