<?php
declare(strict_types=1);

// Pantalla de integraciones: SOLO dueña. En staging todo es fake y el botón
// de conectar queda deshabilitado con explicación. Nunca se muestran tokens.

function integration_status_label(string $status): string
{
    return match ($status) {
        'disconnected' => 'Sin conectar',
        'pending' => 'Conexión pendiente',
        'connected' => 'Conectado',
        'error' => 'Con error',
        'queued' => 'En cola',
        'sent' => 'Enviado (simulado)',
        'delivered' => 'Entregado (simulado)',
        'read' => 'Leído (simulado)',
        'failed' => 'Falló',
        'cancelled' => 'Cancelado',
        'approved' => 'Aprobado',
        'pending_payment' => 'Esperando pago',
        'rejected' => 'Rechazado',
        'expired' => 'Vencido',
        'refunded' => 'Devuelto',
        'charged_back' => 'Contracargo',
        default => $status,
    };
}

function page_integrations(array $user): void
{
    require_role($user, ['owner']);
    integrations_seed_fake();
    $tenantId = (int)$user['tenant_id'];
    $mp = mp_connection($tenantId);
    $wa = wa_settings($tenantId);
    $fake = integrations_mode() === 'fake';
    $oauth = mp_oauth_url($tenantId, 'state');
    $body = page_title('Integraciones', 'MercadoPago y WhatsApp preparados, sin cuentas reales en staging.');

    $mpPublic = mp_connection_public($mp);
    $webhookUrl = integrations_base_url() . '/webhooks/mercadopago?salon=' . urlencode((string)$user['tenant_slug']);
    $modeLabel = ($mp['connection_mode'] ?? 'manual') === 'oauth' ? 'OAuth Hostintiva' : 'Credenciales propias del salón';
    $envLabel = ($mp['environment'] ?? 'test') === 'production' ? 'Producción' : 'Prueba';
    $body .= '<section class="card"><h2>MercadoPago del salón</h2>'
        . '<p>Estado: <strong>' . e(integration_status_label($mp['status'])) . '</strong>'
        . ' · ' . e($modeLabel) . ' · ambiente ' . e($envLabel)
        . ($fake ? ' · staging simulado, no cobra.' : '') . '</p>'
        . '<p class="muted">La plata de señas y cobros entra a la cuenta MercadoPago del salón; '
        . 'Hostintiva solo cobra la mensualidad del sistema. Nunca compartas estas credenciales '
        . 'por WhatsApp, chat o mail: se cargan solo acá.</p>'
        . '<table>'
        . '<tr><td>Public Key</td><td>' . e($mpPublic['public_key_masked']) . '</td></tr>'
        . '<tr><td>Access Token</td><td>' . e($mpPublic['access_token_masked']) . '</td></tr>'
        . '<tr><td>Secreto de webhook</td><td>' . e($mpPublic['webhook_secret_masked']) . '</td></tr>'
        . '<tr><td>Última verificación</td><td>' . e($mp['last_checked_at'] ? fmt_dt($mp['last_checked_at']) : 'todavía no se probó')
        . ($mp['last_check_detail'] ? '<div class="muted">' . e($mp['last_check_detail']) . '</div>' : '') . '</td></tr>'
        . '</table>'
        . '<h3>Credenciales propias del salón</h3>'
        . '<p class="muted">Dejá un campo vacío para conservar el valor guardado. '
        . 'Access Token y secreto se guardan cifrados y nunca se vuelven a mostrar completos.</p>'
        . (is_staging() ? '<div class="flash error">En staging cargá solo credenciales de <strong>prueba</strong>. '
            . 'Con el selector en Prueba las claves hoy empiezan con APP_USR- (ya no hace falta buscar TEST-). Probar conexión verifica el titular en MercadoPago sin cobrar: si es cuenta real, se rechaza.</div>' : '')
        . '<form method="post" action="/integraciones/mercadopago/credenciales" autocomplete="off">' . csrf_field()
        . '<label>Ambiente<select name="environment">'
        . '<option value="test"' . (($mp['environment'] ?? 'test') === 'test' ? ' selected' : '') . '>Prueba</option>'
        . '<option value="production"' . (($mp['environment'] ?? '') === 'production' ? ' selected' : '') . '>Producción</option>'
        . '</select></label>'
        . '<label>Public Key<input type="password" name="public_key" autocomplete="off" placeholder="'
        . e($mpPublic['public_key_masked'] === 'sin cargar' ? 'APP_USR-…' : 'Guardada ' . $mpPublic['public_key_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Access Token<input type="password" name="access_token" autocomplete="off" placeholder="'
        . e($mpPublic['access_token_masked'] === 'sin cargar' ? 'APP_USR-…' : 'Guardado ' . $mpPublic['access_token_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Secreto de webhook<input type="password" name="webhook_secret" autocomplete="off" placeholder="'
        . e($mpPublic['webhook_secret_masked'] === 'sin cargar' ? 'Secreto de la firma del webhook' : 'Guardado ' . $mpPublic['webhook_secret_masked'] . ' — vacío conserva') . '"></label>'
        . (empty($user['staging_quick_login'])
            ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>'
            : '<p class="muted">Acceso rápido de staging: en producción guardar o rotar pide tu clave de dueña.</p>')
        . '<p><button class="btn block" type="submit" name="intent" value="save">Guardar credenciales</button></p>'
        . '<p><button class="btn secondary block" type="submit" name="intent" value="rotate">Rotar credenciales</button></p>'
        . '</form>'
        . '<label>URL de webhook para copiar en MercadoPago'
        . '<input id="mp-webhook-url" readonly value="' . e($webhookUrl) . '"></label>'
        . '<p><button class="btn secondary block" type="button" onclick="var i=document.getElementById(\'mp-webhook-url\');i.select();if(navigator.clipboard){navigator.clipboard.writeText(i.value);this.textContent=\'URL copiada\';}">Copiar URL de webhook</button></p>'
        . '<form method="post" action="/integraciones/mercadopago/probar">' . csrf_field()
        . '<p><button class="btn block" type="submit">Probar conexión' . ($fake ? ' (simulada)' : '') . '</button></p></form>'
        . '<details><summary>Guía paso a paso para sacar las credenciales</summary><ol>'
        . '<li>Entrá a <strong>MercadoPago Developers</strong> con la cuenta del salón y creá o abrí tu aplicación.</li>'
        . '<li>Con el selector en <strong>Prueba</strong> copiá Public Key y Access Token de prueba para staging (en aplicaciones nuevas empiezan con APP_USR-, igual que producción; lo que manda es el selector). '
        . 'Las de <strong>producción</strong> se cargan solo en el sistema real, nunca en staging.</li>'
        . '<li>En la aplicación, configurá <strong>Webhooks</strong> con la URL de arriba y el evento de pagos; '
        . 'MercadoPago te muestra el <strong>secreto de firma</strong>: ese es el secreto de webhook.</li>'
        . '<li>Pegá los tres valores acá, guardá y tocá <strong>Probar conexión</strong>.</li>'
        . '<li>Si alguna credencial se filtra, rotala en MercadoPago y cargá la nueva acá. '
        . 'No la mandes por WhatsApp ni chat a nadie, ni a Hostintiva.</li></ol>'
        . '<p class="muted">Prueba = pagos ficticios para verificar. Producción = plata real del salón. '
        . 'El ambiente elegido tiene que coincidir con las credenciales pegadas.</p></details>'
        . '<h3>OAuth Hostintiva (preparado)</h3>'
        . '<p class="muted">Alternativa futura: la dueña autoriza su cuenta sin copiar tokens. '
        . 'Falta crear la aplicación marketplace de Hostintiva; por eso en staging queda deshabilitado.</p>';
    if ($oauth && !$fake) {
        $body .= '<p><a class="btn block" href="' . e($oauth) . '">Conectar con OAuth Hostintiva</a></p>';
    } else {
        $body .= '<p><button class="btn block" type="button" disabled>Conectar con OAuth Hostintiva</button></p>';
    }
    if ($mp['status'] !== 'disconnected' || !empty($mp['access_token_enc'])) {
        $body .= '<form method="post" action="/integraciones/mercadopago/revocar" autocomplete="off">' . csrf_field()
            . (empty($user['staging_quick_login'])
                ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>' : '')
            . '<button class="btn danger block" type="submit">Desconectar / revocar credenciales</button></form>';
    }
    // Escala: registro paginado con buscador/filtro, sin truncar a 10.
    $mpQ = trim((string)($_GET['mp_q'] ?? ''));
    $mpEstado = in_array($_GET['mp_estado'] ?? '', ['pending','approved','rejected','expired','refunded','charged_back'], true)
        ? $_GET['mp_estado'] : '';
    $mpWhere = ['tenant_id = ?']; $mpParams = [$tenantId];
    if ($mpEstado) { $mpWhere[] = 'status = ?'; $mpParams[] = $mpEstado; }
    if ($mpQ !== '') {
        $mpWhere[] = '(kind LIKE ? OR status LIKE ? OR payment_id LIKE ? OR external_reference LIKE ?)';
        $like = '%' . $mpQ . '%';
        array_push($mpParams, $like, $like, $like, $like);
    }
    $mpTotal = (int)one('SELECT COUNT(*) AS c FROM mp_payment_intents WHERE ' . implode(' AND ', $mpWhere), $mpParams)['c'];
    $mpPages = max(1, (int)ceil($mpTotal / 20));
    $mpPage = min(max(1, (int)($_GET['mp_pagina'] ?? 1)), $mpPages);
    $intents = all('SELECT * FROM mp_payment_intents WHERE ' . implode(' AND ', $mpWhere)
        . ' ORDER BY id DESC LIMIT 20 OFFSET ' . (($mpPage - 1) * 20), $mpParams);
    $body .= '<h3>Links de pago</h3>'
        . '<form class="row" method="get" action="/integraciones">'
        . '<label>Buscar pago<input name="mp_q" value="' . e($mpQ) . '" placeholder="Seña, estado o referencia"></label>'
        . '<label>Estado<select name="mp_estado"><option value="">Todos</option>';
    foreach (['pending','approved','rejected','expired','refunded','charged_back'] as $st) {
        $body .= '<option value="' . $st . '"' . ($mpEstado === $st ? ' selected' : '') . '>'
            . e(integration_status_label($st === 'pending' ? 'pending_payment' : $st)) . '</option>';
    }
    $body .= '</select></label><button class="btn" type="submit">Filtrar</button></form>'
        . '<p class="muted">' . $mpTotal . ' pago(s) · página ' . $mpPage . ' de ' . $mpPages . '</p>';
    if ($intents) {
        foreach ($intents as $i) {
            $body .= '<p>' . e($i['kind'] === 'deposit' ? 'Seña' : 'Cobro final') . ' · '
                . e(money((int)$i['amount_cents'])) . ' · '
                . e(integration_status_label($i['status'] === 'pending' ? 'pending_payment' : $i['status']))
                . ' · vence ' . e(fmt_dt($i['expires_at'])) . '</p>';
            if (is_staging() && $i['status'] === 'pending') {
                foreach (['approved' => 'Simular aprobado', 'rejected' => 'Simular rechazado'] as $st => $label) {
                    $body .= '<form method="post" action="/integraciones/mercadopago/simular" style="display:inline">'
                        . csrf_field()
                        . '<input type="hidden" name="intent_id" value="' . (int)$i['id'] . '">'
                        . '<input type="hidden" name="status" value="' . e($st) . '">'
                        . '<button class="btn secondary" type="submit">' . e($label) . '</button></form> ';
                }
            }
            if (is_staging() && $i['status'] === 'approved' && (int)$i['refunded_cents'] < (int)$i['amount_cents']) {
                $body .= '<form method="post" action="/integraciones/mercadopago/devolver" style="display:inline">'
                    . csrf_field()
                    . '<input type="hidden" name="intent_id" value="' . (int)$i['id'] . '">'
                    . '<button class="btn secondary" type="submit">Simular devolución</button></form>';
            }
        }
    }
    if ($mpPages > 1) {
        $body .= '<p>';
        $base = array_filter(['mp_q' => $mpQ, 'mp_estado' => $mpEstado,
            'wa_q' => $_GET['wa_q'] ?? '', 'wa_estado' => $_GET['wa_estado'] ?? '']);
        if ($mpPage > 1) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['mp_pagina' => $mpPage - 1]))) . '">← Pagos anteriores</a> ';
        if ($mpPage < $mpPages) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['mp_pagina' => $mpPage + 1]))) . '">Pagos siguientes →</a>';
        $body .= '</p>';
    }
    $rec = mp_reconcile($tenantId);
    $body .= '<p class="muted">Conciliación: ' . ($rec['ok'] ? 'sin diferencias.' :
        e(count($rec['issues']) . ' diferencia(s) para revisar.')) . '</p></section>';

    $body .= mp_mcp_section($user);

    $body .= '<section class="card"><h2>WhatsApp</h2>'
        . '<p>Estado: <strong>' . e(integration_status_label($wa['status'])) . '</strong>'
        . ' · número central de Hostintiva pendiente de conectar.</p>'
        . '<p class="muted">Cada mensaje se presenta con el nombre del salón. Solo se escribe '
        . 'a clientas que aceptaron recibir mensajes; si responden BAJA o STOP, se corta solo. '
        . 'Cupo del mes: ' . (int)wa_quota_used($tenantId) . ' / ' . (int)$wa['monthly_quota'] . '.</p>'
        . '<p><button class="btn block" type="button" disabled>Conectar WhatsApp</button></p>'
        . '<p class="muted">Deshabilitado en staging: falta el número central, la app de Meta '
        . 'y las plantillas aprobadas. Acá se ve la cola simulada; no sale ningún mensaje real.</p>';
    if (is_staging()) {
        $body .= '<form method="post" action="/integraciones/whatsapp/procesar">' . csrf_field()
            . '<button class="btn secondary block" type="submit">Procesar cola simulada</button></form>';
    }
    $templates = all("SELECT * FROM wa_templates WHERE language = 'es_AR' ORDER BY name, version");
    if ($templates) {
        $body .= '<h3>Plantillas</h3>';
        foreach ($templates as $t) {
            $body .= '<p><strong>' . e($t['name']) . '</strong> v' . (int)$t['version']
                . ' · ' . e($t['status']) . '<br><span class="muted">' . e($t['body']) . '</span></p>';
        }
    }
    $waQ = trim((string)($_GET['wa_q'] ?? ''));
    $waEstado = in_array($_GET['wa_estado'] ?? '', ['queued','sent','delivered','read','failed','cancelled'], true)
        ? $_GET['wa_estado'] : '';
    $waWhere = ['tenant_id = ?']; $waParams = [$tenantId];
    if ($waEstado) { $waWhere[] = 'status = ?'; $waParams[] = $waEstado; }
    if ($waQ !== '') {
        $waWhere[] = '(template_name LIKE ? OR body_rendered LIKE ? OR to_phone LIKE ? OR last_error LIKE ?)';
        $like = '%' . $waQ . '%';
        array_push($waParams, $like, $like, $like, $like);
    }
    $waTotal = (int)one('SELECT COUNT(*) AS c FROM wa_outbox WHERE ' . implode(' AND ', $waWhere), $waParams)['c'];
    $waPages = max(1, (int)ceil($waTotal / 20));
    $waPage = min(max(1, (int)($_GET['wa_pagina'] ?? 1)), $waPages);
    $outbox = all('SELECT * FROM wa_outbox WHERE ' . implode(' AND ', $waWhere)
        . ' ORDER BY id DESC LIMIT 20 OFFSET ' . (($waPage - 1) * 20), $waParams);
    $body .= '<h3>Registro de WhatsApp</h3>'
        . '<form class="row" method="get" action="/integraciones">'
        . '<label>Buscar mensaje<input name="wa_q" value="' . e($waQ) . '" placeholder="Plantilla, texto o teléfono"></label>'
        . '<label>Estado<select name="wa_estado"><option value="">Todos</option>';
    foreach (['queued','sent','delivered','read','failed','cancelled'] as $st) {
        $body .= '<option value="' . $st . '"' . ($waEstado === $st ? ' selected' : '') . '>'
            . e(integration_status_label($st)) . '</option>';
    }
    $body .= '</select></label><button class="btn" type="submit">Filtrar</button></form>'
        . '<p class="muted">' . $waTotal . ' mensaje(s) · página ' . $waPage . ' de ' . $waPages . '</p>';
    if ($outbox) {
        foreach ($outbox as $o) {
            $body .= '<p>' . e(integration_status_label($o['status'])) . ' · '
                . e(wa_mask_phone($o['to_phone'])) . ' · ' . e($o['template_name'] ?: 'texto')
                . ($o['last_error'] ? ' · ' . e($o['last_error']) : '')
                . '<br><span class="muted">' . e($o['body_rendered']) . '</span></p>';
        }
    }
    if ($waPages > 1) {
        $body .= '<p>';
        $base = array_filter(['wa_q' => $waQ, 'wa_estado' => $waEstado,
            'mp_q' => $_GET['mp_q'] ?? '', 'mp_estado' => $_GET['mp_estado'] ?? '']);
        if ($waPage > 1) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['wa_pagina' => $waPage - 1]))) . '">← Mensajes anteriores</a> ';
        if ($waPage < $waPages) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['wa_pagina' => $waPage + 1]))) . '">Mensajes siguientes →</a>';
        $body .= '</p>';
    }
    $tasks = all("SELECT * FROM integration_tasks WHERE tenant_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 50",
        [$tenantId]);
    if ($tasks) {
        $body .= '<h3>Tareas manuales</h3>';
        foreach ($tasks as $t) {
            $body .= '<p><strong>' . e($t['title']) . '</strong><br><span class="muted">'
                . e($t['body']) . '</span></p>';
        }
    }
    $body .= '</section>';
    layout('Integraciones', $body, $user);
}

// Sección Servidor MCP de Mercado Pago: solo dueña, claves cifradas,
// en pantalla solo últimos 4. User ID y N° de aplicación vienen pre-cargados
// (no son secretos) y editables; Leonel solo pega Public Key y Access Token.
function mp_mcp_section(array $user): string
{
    $row = mp_mcp_connection((int)$user['tenant_id']);
    $pub = mp_mcp_public($row);
    $mpUserId = $row['mp_user_id'] ?: '166311971';
    $applicationId = $row['application_id'] ?: '5086601936936443';
    $html = '<section class="card" id="mcp"><h2>Servidor MCP de Mercado Pago</h2>'
        . '<p>Estado: <strong>' . e(integration_status_label($row['status'])) . '</strong>'
        . ' · servidor oficial <span class="muted">mcp.mercadopago.com</span></p>'
        . '<p class="muted">Pegá la Public Key y el Access Token de la aplicación y tocá '
        . '<strong>Guardar y probar conexión MCP</strong>: guarda las claves cifradas y en el mismo paso '
        . 'se conecta al servidor MCP oficial, '
        . 'lista las herramientas disponibles y te dice si el token fue aceptado. '
        . 'Las claves se guardan cifradas y nunca se vuelven a mostrar completas; '
        . 'no las mandes por chat ni WhatsApp a nadie.</p>'
        . '<table>'
        . '<tr><td>Public Key</td><td>' . e($pub['public_key_masked']) . '</td></tr>'
        . '<tr><td>Access Token</td><td>' . e($pub['access_token_masked']) . '</td></tr>'
        . '<tr><td>Client Secret</td><td>' . e($pub['client_secret_masked']) . '</td></tr>'
        . '<tr><td>User ID</td><td>' . e($mpUserId) . '</td></tr>'
        . '<tr><td>N° de aplicación</td><td>' . e($applicationId) . '</td></tr>'
        . '<tr><td>Última prueba</td><td>' . e($row['last_tested_at'] ? fmt_dt($row['last_tested_at']) : 'todavía no se probó')
        . ($row['last_test_detail'] ? '<div class="muted">' . e($row['last_test_detail']) . '</div>' : '') . '</td></tr>'
        . '</table>';
    if ($pub['tools']) {
        $html .= '<p><strong>' . count($pub['tools']) . ' herramienta(s) MCP:</strong> '
            . e(implode(', ', $pub['tools'])) . '</p>';
    }
    $html .= '<form method="post" action="/integraciones/mcp/credenciales" autocomplete="off">' . csrf_field()
        . '<label>Public Key<input type="password" name="public_key" autocomplete="off" placeholder="'
        . e($pub['public_key_masked'] === 'sin cargar' ? 'Pegá la Public Key' : 'Guardada ' . $pub['public_key_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Access Token<input type="password" name="access_token" autocomplete="off" placeholder="'
        . e($pub['access_token_masked'] === 'sin cargar' ? 'Pegá el Access Token' : 'Guardado ' . $pub['access_token_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Client Secret<input type="password" name="client_secret" autocomplete="off" placeholder="'
        . e($pub['client_secret_masked'] === 'sin cargar' ? 'Pegá el Client Secret' : 'Guardado ' . $pub['client_secret_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>User ID<input name="mp_user_id" inputmode="numeric" autocomplete="off" value="' . e($mpUserId) . '" required></label>'
        . '<label>N° de aplicación<input name="application_id" inputmode="numeric" autocomplete="off" value="' . e($applicationId) . '" required></label>'
        . (empty($user['staging_quick_login'])
            ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>'
            : '<p class="muted">Acceso rápido de staging: en producción guardar o rotar pide tu clave de dueña.</p>')
        . '<p><button class="btn block" type="submit" name="intent" value="save_test">Guardar y probar conexión MCP</button></p>'
        . '<p><button class="btn secondary block" type="submit" name="intent" value="save">Solo guardar credenciales MCP</button></p>'
        . '<p><button class="btn secondary block" type="submit" name="intent" value="rotate">Rotar credenciales MCP</button></p>'
        . '</form>';
    if ($row['status'] !== 'disconnected' || !empty($row['access_token_enc'])) {
        $html .= '<form method="post" action="/integraciones/mcp/desconectar" autocomplete="off">' . csrf_field()
            . (empty($user['staging_quick_login'])
                ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>' : '')
            . '<button class="btn danger block" type="submit">Desconectar MCP</button></form>';
    }
    return $html . '</section>';
}
function action_mp_mcp_credentials(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        mp_confirm_owner($user);
        mp_mcp_save((int)$user['tenant_id'], (int)$user['id'],
            (string)($_POST['public_key'] ?? ''),
            (string)($_POST['access_token'] ?? ''),
            (string)($_POST['mp_user_id'] ?? ''),
            (string)($_POST['application_id'] ?? ''),
            ($_POST['intent'] ?? '') === 'rotate',
            (string)($_POST['client_secret'] ?? ''));
        if (($_POST['intent'] ?? '') === 'save_test') {
            $r = mp_mcp_test((int)$user['tenant_id'], (int)$user['id']);
            flash($r['detail'], $r['ok'] ? 'ok' : 'error');
        } else {
            flash('Credenciales MCP guardadas cifradas. Ahora tocá Guardar y probar conexión MCP.');
        }
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/integraciones#mcp');
}
function action_mp_mcp_test(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    $r = mp_mcp_test((int)$user['tenant_id'], (int)$user['id']);
    flash($r['detail'], $r['ok'] ? 'ok' : 'error');
    redirect('/integraciones#mcp');
}
function action_mp_mcp_disconnect(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        mp_confirm_owner($user);
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/integraciones#mcp');
    }
    mp_mcp_disconnect((int)$user['tenant_id'], (int)$user['id']);
    flash('Servidor MCP desconectado. Las claves guardadas se borraron.');
    redirect('/integraciones#mcp');
}

function mp_confirm_owner(array $user): void
{
    if (!empty($user['staging_quick_login'])) return;
    $pass = (string)($_POST['owner_password'] ?? '');
    if ($pass === '' || !password_verify($pass, (string)$user['password_hash'])) {
        throw new DomainException('Confirmá con tu clave de dueña para guardar o revocar credenciales.');
    }
}
function action_mp_credentials(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        mp_confirm_owner($user);
        mp_save_manual_credentials((int)$user['tenant_id'], (int)$user['id'],
            (string)($_POST['environment'] ?? 'test'),
            (string)($_POST['public_key'] ?? ''),
            (string)($_POST['access_token'] ?? ''),
            (string)($_POST['webhook_secret'] ?? ''),
            ($_POST['intent'] ?? '') === 'rotate');
        flash('Credenciales guardadas cifradas. Ahora probá la conexión.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/integraciones');
}
function action_mp_test(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    $r = mp_test_connection((int)$user['tenant_id'], (int)$user['id']);
    flash($r['detail'], $r['ok'] ? 'ok' : 'error');
    redirect('/integraciones');
}
function action_mp_revoke(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        mp_confirm_owner($user);
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/integraciones');
    }
    mp_revoke_connection((int)$user['tenant_id'], (int)$user['id']);
    flash('MercadoPago desconectado. Los datos del salón quedan intactos.');
    redirect('/integraciones');
}

function action_mp_simulate(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    if (!is_staging() && config()['app_env'] !== 'test') forbid();
    $intent = one('SELECT * FROM mp_payment_intents WHERE id = ? AND tenant_id = ?',
        [(int)($_POST['intent_id'] ?? 0), $user['tenant_id']]);
    if (!$intent) forbid();
    $status = in_array($_POST['status'] ?? '', ['approved', 'rejected', 'expired'], true)
        ? $_POST['status'] : 'approved';
    $payment = mp_payment_payload_from_intent($intent, $status);
    $payment['id'] = 'fake-pay-' . $intent['id'];
    $raw = json_encode(['id' => 'fake-event-' . $intent['id'] . '-' . $status,
                        'type' => 'payment', 'data' => ['id' => $payment['id']],
                        'payment' => $payment]);
    $requestId = 'fake-req-' . bin2hex(random_bytes(6));
    $headers = ['x-request-id' => $requestId,
                'x-signature' => mp_sign_webhook($payment['id'], $requestId, time(), (int)$user['tenant_id'])];
    $res = mp_handle_webhook($headers, ['data.id' => $payment['id']], $raw);
    flash($res['status'] === 200 ? 'Webhook fake procesado (' . $status . ').'
        : 'Webhook fake rechazado: ' . ($res['error'] ?? 'error'));
    redirect('/integraciones');
}

function action_mp_refund(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    if (!is_staging() && config()['app_env'] !== 'test') forbid();
    $intent = one('SELECT * FROM mp_payment_intents WHERE id = ? AND tenant_id = ?',
        [(int)($_POST['intent_id'] ?? 0), $user['tenant_id']]);
    if (!$intent) forbid();
    $remaining = (int)$intent['amount_cents'] - (int)$intent['refunded_cents'];
    mp_request_refund($user, (int)$intent['id'], $remaining, 'Devolución simulada en staging');
    flash('Devolución simulada aplicada.');
    redirect('/integraciones');
}

function action_wa_process(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    if (!is_staging() && config()['app_env'] !== 'test') forbid();
    $r = wa_process_outbox(50);
    flash('Cola simulada: ' . $r['sent'] . ' enviados, ' . $r['retried']
        . ' reintentos, ' . $r['failed'] . ' fallidos.');
    redirect('/integraciones');
}

// Página pública del link fake: deja claro que no cobra.
function page_fake_payment(string $token): void
{
    $intent = one('SELECT i.*, t.name AS tenant_name FROM mp_payment_intents i
                   JOIN tenants t ON t.id = i.tenant_id WHERE i.public_token_hash = ?',
        [hash('sha256', $token)]);
    if (!$intent) { http_response_code(404); layout('Pago', page_title('Link inválido'), null, true); return; }
    $body = page_title('Pago simulado — staging',
            'Este link es de prueba: no cobra y no pide datos de tarjeta.')
        . '<div class="card"><p><strong>' . e($intent['tenant_name']) . '</strong></p>'
        . '<p>' . e($intent['kind'] === 'deposit' ? 'Seña' : 'Cobro final') . ': '
        . e(money((int)$intent['amount_cents'])) . ' ARS</p>'
        . '<p>Estado: ' . e(integration_status_label($intent['status'] === 'pending'
            ? 'pending_payment' : $intent['status'])) . '</p>'
        . '<p class="muted">Cuando el salón conecte MercadoPago, este paso abre el checkout '
        . 'oficial de MercadoPago y la confirmación llega por webhook firmado.</p></div>';
    layout('Pago simulado', $body, null, true);
}

function page_payment_return(): void
{
    $body = page_title('Gracias', 'Estamos confirmando tu pago.')
        . '<div class="card"><p>La confirmación definitiva llega por la notificación de '
        . 'MercadoPago; esta pantalla sola no confirma el turno.</p></div>';
    layout('Pago', $body, null, true);
}
