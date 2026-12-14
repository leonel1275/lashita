<?php
declare(strict_types=1);

function page_login(): void
{
    if (current_user()) redirect('/');
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $email = mb_strtolower(trim($_POST['email'] ?? ''));
        $pass = $_POST['password'] ?? '';
        if (login_throttled($email)) {
            $error = 'Demasiados intentos. Esperá unos minutos.';
        } else {
            $user = one('SELECT u.*, t.status AS tenant_status FROM users u
                         JOIN tenants t ON t.id = u.tenant_id WHERE u.email = ?', [$email]);
            $ok = $user && (int)$user['active'] === 1 && password_verify($pass, $user['password_hash']);
            login_record($email, (bool)$ok);
            if ($ok && $user['tenant_status'] === 'suspended') {
                $error = 'Este salón está suspendido por falta de pago. Tus datos están guardados: '
                    . 'al regularizar, el acceso vuelve completo. Hablá con Hostintiva.';
            } elseif ($ok && $user['tenant_status'] === 'archived' && $user['role'] !== 'owner') {
                $error = 'Este salón está archivado. Solo la dueña puede entrar en solo lectura.';
            } elseif ($ok) {
                login_user($user);
                audit((int)$user['tenant_id'], (int)$user['id'], 'login');
                redirect((int)$user['must_change_password'] === 1 ? '/cambiar-clave' : '/');
            }
            if (!$ok) $error = 'Correo o clave incorrectos.';
        }
    }
    $body = page_title('Hostintiva Belleza', 'Ingresá con tu correo. Tu rol lo define tu cuenta, no se elige acá.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $body .= '<form class="card" method="post" action="/login">' . csrf_field()
        . '<label>Correo<input type="email" name="email" required autocomplete="username"></label>'
        . '<label>Clave<input type="password" name="password" required autocomplete="current-password"></label>'
        . '<p><button class="btn block" type="submit">Ingresar</button></p></form>';
    if (is_staging()) {
        $body .= '<section class="card"><h2>Acceso de prueba staging, datos de ejemplo</h2>'
            . '<p class="muted">Entrá sin clave solo para probar roles en staging. En producción este acceso no existe.</p>';
        foreach (['owner' => 'Entrar como dueña (staging)', 'reception' => 'Entrar como recepción (staging)', 'employee' => 'Entrar como empleada (staging)'] as $role => $label) {
            $body .= '<form method="post" action="/login/staging">' . csrf_field()
                . '<input type="hidden" name="role" value="' . e($role) . '">'
                . '<p><button class="btn ghost block" type="submit">' . e($label) . '</button></p></form>';
        }
        $body .= '</section>';
    }
    layout('Ingresar', $body);
}

function action_staging_login(): void
{
    // Fuera de staging el endpoint no existe: ni botones ni POST de acceso rápido.
    if (!is_staging() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(404);
        layout('No encontrado', '<div class="card"><h1>Página no encontrada</h1><p><a class="btn" href="/login">Volver</a></p></div>');
        return;
    }
    csrf_check();
    $role = $_POST['role'] ?? '';
    if (!in_array($role, ['owner', 'reception', 'employee'], true)) {
        http_response_code(404);
        layout('No encontrado', '<div class="card"><h1>Página no encontrada</h1><p><a class="btn" href="/login">Volver</a></p></div>');
        return;
    }
    $user = one(
        "SELECT u.* FROM users u JOIN tenants t ON t.id = u.tenant_id
         WHERE t.slug = 'estudio-ejemplo' AND t.status = 'active' AND u.role = ? AND u.active = 1
           AND u.email LIKE '%@estudio-ejemplo.test'
         ORDER BY u.id LIMIT 1",
        [$role]
    );
    if (!$user) {
        http_response_code(404);
        layout('No encontrado', '<div class="card"><h1>Usuaria de prueba no disponible</h1><p><a class="btn" href="/login">Volver</a></p></div>');
        return;
    }
    login_user($user, true);
    audit((int)$user['tenant_id'], (int)$user['id'], 'staging_quick_login', 'user', (int)$user['id'], ['role' => $role]);
    redirect('/');
}

function page_change_password(array $user): void
{
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $new = $_POST['password'] ?? '';
        $again = $_POST['password2'] ?? '';
        if (strlen($new) < 10) $error = 'La clave nueva necesita al menos 10 caracteres.';
        elseif ($new !== $again) $error = 'Las claves no coinciden.';
        else {
            q('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?',
                [password_hash($new, PASSWORD_DEFAULT), $user['id']]);
            revoke_user_sessions((int)$user['id']);
            $fresh = one('SELECT * FROM users WHERE id = ?', [$user['id']]);
            login_user($fresh);
            audit((int)$user['tenant_id'], (int)$user['id'], 'password_changed');
            flash('Clave actualizada.');
            redirect('/');
        }
    }
    $body = page_title('Cambiá tu clave', 'Es tu primer ingreso o tu clave es temporal. Elegí una clave propia.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $body .= '<form class="card" method="post" action="/cambiar-clave">' . csrf_field()
        . '<label>Clave nueva<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>'
        . '<label>Repetila<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>'
        . '<p><button class="btn block" type="submit">Guardar clave</button></p></form>';
    layout('Cambiar clave', $body, $user);
}
