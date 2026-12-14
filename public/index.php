<?php
declare(strict_types=1);

// Servidor embebido local: servir archivos estáticos tal cual.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($file) && realpath($file) !== __FILE__) return false;
}

$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/layout.php';
require $root . '/src/auth.php';
require $root . '/src/booking.php';
require $root . '/src/money.php';
require $root . '/src/pages/auth.php';
require $root . '/src/pages/panel.php';
require $root . '/src/pages/admin.php';
require $root . '/src/pages/public.php';
require $root . '/src/pages/money.php';

session_start_app();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    // Público
    if ($path === '/salud') {
        header('Content-Type: application/json');
        db()->query('SELECT 1');
        echo json_encode(['ok' => true, 'env' => config()['app_env']]);
        exit;
    }
    if (preg_match('#^/r/([a-z0-9-]+)$#', $path, $m)) { page_public_booking($m[1]); exit; }
    if (preg_match('#^/r/([a-z0-9-]+)/reservar$#', $path, $m) && $method === 'POST') { action_public_book($m[1]); exit; }
    if (preg_match('#^/r/([a-z0-9-]+)/espera$#', $path, $m) && $method === 'POST') { action_public_waitlist($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})$#', $path, $m)) { page_public_appointment($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})/cancelar$#', $path, $m) && $method === 'POST') { action_public_cancel($m[1]); exit; }
    if ($path === '/login') { page_login(); exit; }
    if ($path === '/login/staging') { action_staging_login(); exit; }
    if ($path === '/logout' && $method === 'POST') {
        csrf_check();
        logout_user();
        redirect('/login');
    }

    // Panel: todo exige sesión. El servidor decide por rol + tenant + propiedad.
    $user = require_login();
    if ($path === '/cambiar-clave') { page_change_password($user); exit; }
    if ($path === '/') { page_home($user); exit; }
    if ($path === '/agenda') { page_agenda($user); exit; }
    if ($path === '/clientas') { page_clients($user); exit; }
    if (preg_match('#^/clienta/(\d+)$#', $path, $m)) { page_client($user, (int)$m[1]); exit; }
    if ($path === '/turno/nuevo') { page_new_appointment($user); exit; }
    if (preg_match('#^/turno/(\d+)$#', $path, $m)) { page_appointment($user, (int)$m[1]); exit; }
    if (preg_match('#^/turno/(\d+)/mover$#', $path, $m) && $method === 'POST') { action_move_appointment($user, (int)$m[1]); exit; }
    if (preg_match('#^/turno/(\d+)/cancelar$#', $path, $m) && $method === 'POST') { action_cancel_appointment($user, (int)$m[1]); exit; }
    if ($path === '/servicios') { page_services($user); exit; }
    if ($path === '/equipo') { page_team_money($user); exit; }
    if ($path === '/equipo/profesionales') { page_team($user); exit; }
    if (preg_match('#^/equipo/(\d+)$#', $path, $m)) { page_team_member($user, (int)$m[1]); exit; }
    if ($path === '/cobrar') { page_charge_list($user); exit; }
    if (preg_match('#^/cobrar/(\d+)$#', $path, $m)) { page_checkout($user, (int)$m[1]); exit; }
    if (preg_match('#^/turno/(\d+)/termine$#', $path, $m)) { page_finish($user, (int)$m[1]); exit; }
    if (preg_match('#^/venta/(\d+)$#', $path, $m)) { page_sale($user, (int)$m[1]); exit; }
    if (preg_match('#^/venta/(\d+)/pago$#', $path, $m) && $method === 'POST') { action_sale_payment($user, (int)$m[1]); exit; }
    if (preg_match('#^/venta/(\d+)/link$#', $path, $m) && $method === 'POST') { action_sale_link($user, (int)$m[1]); exit; }
    if (preg_match('#^/venta/(\d+)/link/(\d+)/simular$#', $path, $m) && $method === 'POST') { action_simulate_link($user, (int)$m[1], (int)$m[2]); exit; }
    if (preg_match('#^/venta/(\d+)/anular$#', $path, $m) && $method === 'POST') { action_void_sale($user, (int)$m[1]); exit; }
    if ($path === '/caja') { page_cash($user); exit; }
    if ($path === '/mi-pago') { page_my_pay($user); exit; }
    if ($path === '/reporte') { page_report($user); exit; }
    if (preg_match('#^/avisos/(\d+)/leido$#', $path, $m) && $method === 'POST') { action_notification_read($user, (int)$m[1]); exit; }
    if ($path === '/configuracion') { page_config($user); exit; }
    if ($path === '/mas') { page_more($user); exit; }
    if ($path === '/exportar-clientas') { action_export_clients($user); exit; }

    http_response_code(404);
    layout('No encontrado', '<div class="card"><h1>Página no encontrada</h1><p><a class="btn" href="/">Volver</a></p></div>', $user);
} catch (Throwable $ex) {
    http_response_code(500);
    error_log('Lashita: ' . $ex->getMessage());
    $detail = config()['app_env'] === 'production' ? '' : '<p class="muted">' . e($ex->getMessage()) . '</p>';
    layout('Error', '<div class="card"><h1>Algo salió mal</h1><p>Probá de nuevo en un momento.</p>' . $detail . '</div>', current_user());
}
