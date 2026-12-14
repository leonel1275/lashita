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
            $user = one('SELECT * FROM users WHERE email = ?', [$email]);
            $ok = $user && (int)$user['active'] === 1 && password_verify($pass, $user['password_hash']);
            login_record($email, (bool)$ok);
            if ($ok) {
                login_user($user);
                audit((int)$user['tenant_id'], (int)$user['id'], 'login');
                redirect((int)$user['must_change_password'] === 1 ? '/cambiar-clave' : '/');
            }
            $error = 'Correo o clave incorrectos.';
        }
    }
    $body = page_title('Hostintiva Belleza', 'Ingresá con tu correo. Tu rol lo define tu cuenta, no se elige acá.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $body .= '<form class="card" method="post" action="/login">' . csrf_field()
        . '<label>Correo<input type="email" name="email" required autocomplete="username"></label>'
        . '<label>Clave<input type="password" name="password" required autocomplete="current-password"></label>'
        . '<p><button class="btn block" type="submit">Ingresar</button></p></form>';
    layout('Ingresar', $body);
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
