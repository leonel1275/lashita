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
require $root . '/src/care.php';
require $root . '/src/panel_api.php';
require $root . '/src/pages/auth.php';
require $root . '/src/pages/panel.php';
require $root . '/src/pages/admin.php';
require $root . '/src/pages/public.php';
require $root . '/src/pages/money.php';
require $root . '/src/pages/care.php';

session_start_app();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    // API interna Panel Gestor (firmada HMAC, sin sesión).
    if (str_starts_with($path, '/api/panel/')) { panel_api_route($method, $path); exit; }
    // Público
    if ($path === '/salud') {
        header('Content-Type: application/json');
        db()->query('SELECT 1');
        echo json_encode(['ok' => true, 'env' => config()['app_env'], 'version' => config()['app_version']]);
        exit;
    }
    if (preg_match('#^/r/([a-z0-9-]+)$#', $path, $m)) { page_public_booking($m[1]); exit; }
    if (preg_match('#^/r/([a-z0-9-]+)/reservar$#', $path, $m) && $method === 'POST') { action_public_book($m[1]); exit; }
    if (preg_match('#^/r/([a-z0-9-]+)/espera$#', $path, $m) && $method === 'POST') { action_public_waitlist($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})$#', $path, $m)) { page_public_appointment($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})/cancelar$#', $path, $m) && $method === 'POST') { action_public_cancel($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})/consentimiento$#', $path, $m) && $method === 'POST') { action_public_consent($m[1]); exit; }
    if (preg_match('#^/t/([a-f0-9]{48})/consentimiento/revocar$#', $path, $m) && $method === 'POST') { action_public_consent_revoke($m[1]); exit; }
    if (preg_match('#^/espera/([a-f0-9]{48})$#', $path, $m)) { page_public_waitlist_token($m[1]); exit; }
    if (preg_match('#^/espera/([a-f0-9]{48})/cancelar$#', $path, $m) && $method === 'POST') { action_public_waitlist_cancel($m[1]); exit; }
    if (preg_match('#^/oferta/([a-f0-9]{48})$#', $path, $m)) { page_public_offer_token($m[1]); exit; }
    if (preg_match('#^/oferta/([a-f0-9]{48})/aceptar$#', $path, $m) && $method === 'POST') { action_public_offer_accept($m[1]); exit; }
    if (preg_match('#^/oferta/([a-f0-9]{48})/rechazar$#', $path, $m) && $method === 'POST') { action_public_offer_reject($m[1]); exit; }
    if ($path === '/login') { page_login(); exit; }
    if ($path === '/login/staging') { action_staging_login(); exit; }
    if ($path === '/logout' && $method === 'POST') {
        csrf_check();
        logout_user();
        redirect('/login');
    }

    // Panel: todo exige sesión. El servidor decide por rol + tenant + propiedad.
    $user = require_login();
    // Salón archivado: la dueña entra en solo lectura y puede exportar.
    if (($user['tenant_status'] ?? 'active') === 'archived' && $method === 'POST') {
        http_response_code(403);
        layout('Salón archivado', '<div class="card"><h1>Salón archivado</h1>'
            . '<p>Estás en solo lectura. Podés ver y exportar tus datos; '
            . 'para volver a operar, pedí la reactivación a Hostintiva.</p>'
            . '<p><a class="btn" href="/exportar-clientas">Exportar clientas</a> '
            . '<a class="btn ghost" href="/">Volver</a></p></div>', $user);
        exit;
    }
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
    if ($path === '/lista-espera' && $method === 'GET') { page_waitlist($user); exit; }
    if ($path === '/lista-espera' && $method === 'POST') { action_waitlist_create_panel($user); exit; }
    if ($path === '/lista-espera/ofrecer' && $method === 'POST') { action_waitlist_offer_panel($user); exit; }
    if (preg_match('#^/lista-espera/(\d+)/cancelar$#', $path, $m) && $method === 'POST') { action_waitlist_cancel_panel($user, (int)$m[1]); exit; }
    if (preg_match('#^/lista-espera/oferta/(\d+)/vencer$#', $path, $m) && $method === 'POST') { action_waitlist_offer_expire_staging($user, (int)$m[1]); exit; }
    if ($path === '/stock' && $method === 'GET') { page_stock($user); exit; }
    if ($path === '/stock' && $method === 'POST') { action_stock_create($user); exit; }
    if (preg_match('#^/stock/(\d+)/ajustar$#', $path, $m) && $method === 'POST') { action_stock_adjust($user, (int)$m[1]); exit; }
    if ($path === '/consentimientos' && $method === 'GET') { page_consent_templates($user); exit; }
    if ($path === '/consentimientos' && $method === 'POST') { action_consent_template_create($user); exit; }
    if (preg_match('#^/clienta/(\d+)/ficha$#', $path, $m) && $method === 'POST') { action_client_profile($user, (int)$m[1]); exit; }
    if (preg_match('#^/clienta/(\d+)/visita$#', $path, $m) && $method === 'POST') { action_client_visit($user, (int)$m[1]); exit; }
    if (preg_match('#^/clienta/(\d+)/consentimiento/revocar$#', $path, $m) && $method === 'POST') { action_client_consent_revoke($user, (int)$m[1]); exit; }
    if (preg_match('#^/clienta/(\d+)/consentimiento$#', $path, $m) && $method === 'POST') { action_client_consent($user, (int)$m[1]); exit; }
    if (preg_match('#^/clienta/(\d+)/foto/(\d+)$#', $path, $m)) { action_client_photo_view($user, (int)$m[1], (int)$m[2]); exit; }
    if (preg_match('#^/clienta/(\d+)/foto$#', $path, $m) && $method === 'POST') { action_client_photo_upload($user, (int)$m[1]); exit; }
    if (preg_match('#^/clienta/(\d+)/anonimizar$#', $path, $m) && $method === 'POST') { action_client_anonymize($user, (int)$m[1]); exit; }
    if (preg_match('#^/turno/(\d+)/no-show$#', $path, $m) && $method === 'POST') { action_appointment_no_show($user, (int)$m[1]); exit; }
    if (preg_match('#^/seguimiento/(\d+)/listo$#', $path, $m) && $method === 'POST') { action_followup_done($user, (int)$m[1]); exit; }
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
