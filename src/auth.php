<?php
declare(strict_types=1);

// Sesiones propias en DB: revocables al instante (baja de empleada, cambio de clave).
// La cookie lleva un token aleatorio; en DB solo vive su hash.

function session_start_app(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_name('lashita_flash');
    session_start();
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) return $user;
    $user = null;
    $token = $_COOKIE['lashita_session'] ?? '';
    if ($token === '') return null;
    $row = one(
        'SELECT s.id AS session_id, s.csrf, s.expires_at, u.*, t.name AS tenant_name, t.slug AS tenant_slug, t.status AS tenant_status
         FROM sessions s JOIN users u ON u.id = s.user_id JOIN tenants t ON t.id = u.tenant_id
         WHERE s.id = ?', [hash('sha256', $token)]);
    if (!$row) return null;
    $tenantOk = $row['tenant_status'] === 'active'
        || ($row['tenant_status'] === 'archived' && $row['role'] === 'owner');
    if ($row['expires_at'] < now_str() || (int)$row['active'] !== 1 || !$tenantOk) {
        q('DELETE FROM sessions WHERE id = ?', [$row['session_id']]);
        return null;
    }
    session_start_app();
    $row['staging_quick_login'] = is_staging()
        && (int)($_SESSION['staging_quick_user_id'] ?? 0) === (int)$row['id'] ? 1 : 0;
    $user = $row;
    return $user;
}

function login_user(array $user, bool $stagingQuickLogin = false): void
{
    $token = bin2hex(random_bytes(32));
    $csrf = bin2hex(random_bytes(16));
    q('INSERT INTO sessions (id,user_id,tenant_id,csrf,ip,user_agent,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?)',
        [hash('sha256', $token), $user['id'], $user['tenant_id'], $csrf,
         $_SERVER['REMOTE_ADDR'] ?? '', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
         now_str(), date('Y-m-d H:i:s', time() + 60 * 60 * 24 * 7)]);
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie('lashita_session', $token, [
        'expires' => time() + 60 * 60 * 24 * 7, 'path' => '/',
        'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    $_COOKIE['lashita_session'] = $token;
    session_start_app();
    if ($stagingQuickLogin && is_staging()) {
        $_SESSION['staging_quick_user_id'] = (int)$user['id'];
    } else {
        unset($_SESSION['staging_quick_user_id']);
    }
}

function logout_user(): void
{
    $token = $_COOKIE['lashita_session'] ?? '';
    if ($token !== '') q('DELETE FROM sessions WHERE id = ?', [hash('sha256', $token)]);
    setcookie('lashita_session', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    session_start_app();
    unset($_SESSION['staging_quick_user_id']);
}

function revoke_user_sessions(int $userId): void
{
    q('DELETE FROM sessions WHERE user_id = ?', [$userId]);
}

function csrf_token(): string
{
    $u = current_user();
    if ($u) return $u['csrf'];
    // Formularios públicos: token de sesión PHP.
    session_start_app();
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['_csrf'] ?? '';
    if (!hash_equals(csrf_token(), (string)$sent)) {
        http_response_code(403);
        exit('Token de seguridad inválido. Volvé atrás y reintentá.');
    }
}

function require_login(): array
{
    $u = current_user();
    if (!$u) redirect('/login');
    if ((int)$u['must_change_password'] === 1 && empty($u['staging_quick_login']) && ($_SERVER['REQUEST_URI'] ?? '') !== '/cambiar-clave'
        && !str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/cambiar-clave')) {
        redirect('/cambiar-clave');
    }
    return $u;
}

function forbid(string $msg = 'No tenés permiso para ver esto.'): never
{
    http_response_code(403);
    $u = current_user();
    if ($u) audit((int)$u['tenant_id'], (int)$u['id'], 'access_denied', 'route', null, ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
    layout('Sin permiso', '<div class="card"><h1>Sin permiso</h1><p>' . e($msg) . '</p><p><a class="btn" href="/">Volver</a></p></div>', $u);
    exit;
}

function require_role(array $user, array $roles): void
{
    if (!in_array($user['role'], $roles, true)) forbid();
}

// Rate limit simple de login por email+IP.
function login_throttled(string $email): bool
{
    $since = date('Y-m-d H:i:s', time() - 900);
    $r = one('SELECT COUNT(*) AS c FROM login_attempts WHERE email = ? AND ip = ? AND success = 0 AND created_at >= ?',
        [$email, $_SERVER['REMOTE_ADDR'] ?? '', $since]);
    return (int)($r['c'] ?? 0) >= 10;
}
function login_record(string $email, bool $success): void
{
    q('INSERT INTO login_attempts (email,ip,success,created_at) VALUES (?,?,?,?)',
        [$email, $_SERVER['REMOTE_ADDR'] ?? '', $success ? 1 : 0, now_str()]);
}
