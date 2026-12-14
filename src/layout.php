<?php
declare(strict_types=1);

function menu_for(?array $user): array
{
    if (!$user) return [];
    return match ($user['role']) {
        'owner' => [['Hoy', '/'], ['Agenda', '/agenda'], ['Cobrar', '/cobrar'], ['Equipo', '/equipo'], ['Más', '/mas']],
        'reception' => [['Hoy', '/'], ['Agenda', '/agenda'], ['Clientas', '/clientas'], ['Cobrar', '/cobrar'], ['Nuevo turno', '/turno/nuevo']],
        'employee' => [['Mi día', '/'], ['Mi pago', '/mi-pago'], ['Agenda', '/agenda'], ['Clientas', '/clientas']],
        default => [],
    };
}

function layout(string $title, string $body, ?array $user = null, bool $public = false): void
{
    session_start_app();
    $menu = menu_for($user);
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $env = config()['app_env'];
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow">';
    echo '<title>' . e($title) . ' · Hostintiva Belleza</title>';
    echo '<link rel="stylesheet" href="/assets/app.css"></head><body>';
    if ($env !== 'production') {
        echo '<div class="envbar">Staging — datos de ejemplo, sin cobros reales</div>';
    }
    echo '<main class="wrap">';
    foreach (flashes() as $f) {
        echo '<div class="flash ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
    }
    echo $body;
    echo '</main>';
    if ($menu) {
        echo '<nav class="tabbar">';
        foreach ($menu as [$label, $href]) {
            $active = ($uri === $href) ? ' class="active"' : '';
            echo '<a href="' . e($href) . '"' . $active . '>' . e($label) . '</a>';
        }
        echo '</nav>';
    }
    echo '</body></html>';
}

function page_title(string $title, string $sub = ''): string
{
    $h = '<h1>' . e($title) . '</h1>';
    if ($sub !== '') $h .= '<p class="sub">' . e($sub) . '</p>';
    return $h;
}

function status_label(string $status): string
{
    return match ($status) {
        'pending_deposit' => 'Esperando seña',
        'confirmed' => 'Confirmado',
        'cancelled' => 'Cancelado',
        'completed' => 'Terminado',
        'no_show' => 'No vino',
        default => $status,
    };
}

function fmt_dt(string $dt): string
{
    $days = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $t = strtotime($dt);
    return $days[(int)date('w', $t)] . ' ' . date('d/m', $t) . ' · ' . date('H:i', $t);
}
