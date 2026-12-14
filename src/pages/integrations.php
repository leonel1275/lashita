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

// Detalles viejos guardados en DB pueden citar el par TEST- que MP ya no
// emite: se muestra la indicación vigente, sin tocar el dato guardado.
function int_detail(string $detail): string
{
    return (string)preg_replace('/Cargá credenciales TEST-[^.]*\./',
        'Cargá las claves con el selector en Prueba.', $detail);
}

function int_pill(string $status): string
{
    $cls = match ($status) {
        'connected', 'active', 'ok' => 'ok',
        'error', 'failed' => 'err',
        'pending' => 'warn',
        default => 'off',
    };
    $label = match ($status) {
        'active' => 'Activo',
        'ok' => 'Al día',
        'pending' => 'Sin cargar',
        default => integration_status_label($status),
    };
    return '<span class="int-pill ' . $cls . '">' . e($label) . '</span>';
}

function int_card_head(string $title, string $desc, string $status): string
{
    return '<div class="int-head"><div><h2>' . e($title) . '</h2>'
        . '<p class="int-desc">' . e($desc) . '</p></div>' . int_pill($status) . '</div>';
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
    $mpPublic = mp_connection_public($mp);
    $mcpRow = mp_mcp_connection($tenantId);
    $tenant = one('SELECT name, status, plan FROM tenants WHERE id = ?', [$tenantId]) ?: [];
    $rec = mp_reconcile($tenantId);
    $webhookUrl = integrations_base_url() . '/webhooks/mercadopago?salon=' . urlencode((string)$user['tenant_slug']);
    $modeLabel = ($mp['connection_mode'] ?? 'manual') === 'oauth' ? 'OAuth Hostintiva' : 'Credenciales propias del salón';
    $envLabel = ($mp['environment'] ?? 'test') === 'production' ? 'Producción' : 'Prueba';
    $mcpStatus = $mcpRow['status'] === 'disconnected' && empty($mcpRow['access_token_enc'])
        ? 'pending' : $mcpRow['status'];
    $panelStatus = ($tenant['status'] ?? 'active') === 'active' ? 'active' : 'error';
    $regStatus = $rec['ok'] ? 'ok' : 'error';
    $connected = (int)($mp['status'] === 'connected') + (int)($mcpRow['status'] === 'connected')
        + (int)($wa['status'] === 'connected') + (int)($panelStatus === 'active')
        + (int)($regStatus === 'ok');

    $body = page_title('Integraciones', ($user['tenant_name'] ?? 'Tu salón')
        . ' · Todo lo que conecta tu salón, en un solo lugar y en orden.');

    // Resumen semáforo
    $body .= '<section class="int-resumen" aria-label="Resumen de estado">'
        . '<div class="int-resumen-top"><div><div class="int-resumen-n">' . $connected . ' de 5 conectado</div>'
        . '<p>Lo que falta está marcado en amarillo o rojo. Tocá una tarjeta para resolverlo.</p></div>'
        . '<span class="int-pill warn">Ambiente ' . e($envLabel) . ($fake ? ' · simulado' : '') . '</span></div>'
        . '<div class="int-semaforo">'
        . '<div><span>Cobros Mercado Pago</span>' . int_pill($mp['status']) . '</div>'
        . '<div><span>Servidor MCP</span>' . int_pill($mcpStatus) . '</div>'
        . '<div><span>WhatsApp</span>' . int_pill($wa['status']) . '</div>'
        . '<div><span>Panel Gestor</span>' . int_pill($panelStatus) . '</div>'
        . '<div><span>Registros</span>' . int_pill($regStatus) . '</div>'
        . '</div></section>'
        . '<nav class="int-tabs" aria-label="Secciones">'
        . '<button type="button" class="activo" data-tab="todo">Todo</button>'
        . '<button type="button" data-tab="cobros">Cobros Mercado Pago</button>'
        . '<button type="button" data-tab="mcp">Servidor MCP</button>'
        . '<button type="button" data-tab="whatsapp">WhatsApp</button>'
        . '<button type="button" data-tab="panel">Panel Gestor</button>'
        . '<button type="button" data-tab="registros">Registros</button></nav>'
        . '<div class="int-grid">';

    // ---- Cobros Mercado Pago ----
    $body .= '<section class="card int-card ancha" data-sec="cobros" id="cobros">'
        . int_card_head('Cobros Mercado Pago',
            'Señas y cobros entran a la cuenta del salón. Hostintiva solo cobra la mensualidad.', $mp['status'])
        . '<div class="int-meta"><span>Ambiente <b>' . e($envLabel) . '</b></span>'
        . '<span>Modo <b>' . e($modeLabel) . '</b></span>'
        . '<span>Public Key <b>' . e($mpPublic['public_key_masked']) . '</b></span>'
        . '<span>Access Token <b>' . e($mpPublic['access_token_masked']) . '</b></span>'
        . '<span>Secreto webhook <b>' . e($mpPublic['webhook_secret_masked']) . '</b></span>'
        . '<span>Última verificación <b>' . e($mp['last_checked_at'] ? fmt_dt($mp['last_checked_at']) : 'todavía no se probó') . '</b></span></div>'
        . ($mp['last_check_detail'] ? '<p class="muted">' . e(int_detail((string)$mp['last_check_detail'])) . '</p>' : '');
    if ($mp['status'] !== 'connected') {
        $body .= '<div class="int-aviso"><b>Qué falta:</b> cargar las claves '
            . ($envLabel === 'Prueba' ? 'de prueba (selector en Prueba en Mercado Pago Developers)' : 'de producción')
            . ' y probar la conexión. Nunca las mandes por WhatsApp, chat o mail: se cargan solo acá.</div>';
    }
    $body .= '<p><button class="btn block" type="button" data-abre="cobros-detalle">Cargar claves y probar</button></p>'
        . '<details class="int-detalle" id="cobros-detalle"><summary>Credenciales y conexión</summary>'
        . '<div class="int-grupo"><h3>1 · Credenciales del salón</h3>'
        . '<p class="muted">Se guardan cifradas y nunca se vuelven a mostrar completas. Campo vacío conserva el valor guardado.</p>'
        . (is_staging() ? '<div class="int-aviso">En staging cargá solo credenciales de <strong>prueba</strong>: '
            . 'con el selector en Prueba las claves hoy empiezan con APP_USR-. Probar conexión verifica el titular '
            . 'en Mercado Pago sin cobrar: si es cuenta real, se rechaza.</div>' : '')
        . '<form method="post" action="/integraciones/mercadopago/credenciales" autocomplete="off">' . csrf_field()
        . '<label>Ambiente<select name="environment">'
        . '<option value="test"' . (($mp['environment'] ?? 'test') === 'test' ? ' selected' : '') . '>Prueba — pagos ficticios</option>'
        . '<option value="production"' . (($mp['environment'] ?? '') === 'production' ? ' selected' : '') . '>Producción — plata real</option>'
        . '</select></label>'
        . '<div class="int-fila">'
        . '<label>Public Key<input type="password" name="public_key" autocomplete="off" placeholder="'
        . e($mpPublic['public_key_masked'] === 'sin cargar' ? 'APP_USR-…' : 'Guardada ' . $mpPublic['public_key_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Access Token<input type="password" name="access_token" autocomplete="off" placeholder="'
        . e($mpPublic['access_token_masked'] === 'sin cargar' ? 'APP_USR-…' : 'Guardado ' . $mpPublic['access_token_masked'] . ' — vacío conserva') . '"></label>'
        . '</div>'
        . '<label>Secreto de webhook<input type="password" name="webhook_secret" autocomplete="off" placeholder="'
        . e($mpPublic['webhook_secret_masked'] === 'sin cargar' ? 'Secreto de la firma del webhook' : 'Guardado ' . $mpPublic['webhook_secret_masked'] . ' — vacío conserva') . '"></label>'
        . (empty($user['staging_quick_login'])
            ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>'
            : '<p class="muted">Acceso rápido de staging: en producción guardar o rotar pide tu clave de dueña.</p>')
        . '<div class="int-fila">'
        . '<button class="btn block" type="submit" name="intent" value="save">Guardar credenciales</button>'
        . '<button class="btn secondary block" type="submit" name="intent" value="rotate">Rotar credenciales</button>'
        . '</div></form></div>'
        . '<div class="int-grupo"><h3>2 · Webhook</h3>'
        . '<label>URL para pegar en Mercado Pago'
        . '<input id="mp-webhook-url" readonly value="' . e($webhookUrl) . '"></label>'
        . '<p><button class="btn secondary block" type="button" onclick="var i=document.getElementById(\'mp-webhook-url\');i.select();if(navigator.clipboard){navigator.clipboard.writeText(i.value);this.textContent=\'URL copiada\';}">Copiar URL de webhook</button></p>'
        . '<p class="muted">Evento: pagos. Mercado Pago te muestra ahí el secreto de firma.</p></div>'
        . '<div class="int-grupo"><h3>3 · Probar</h3>'
        . '<p class="muted">Verifica el titular en Mercado Pago sin cobrar.'
        . ($fake ? ' En staging es simulada y no cobra.' : '') . '</p>'
        . '<form method="post" action="/integraciones/mercadopago/probar">' . csrf_field()
        . '<button class="btn block" type="submit">Probar conexión' . ($fake ? ' (simulada)' : '') . '</button></form>'
        . '<details class="int-detalle"><summary>Guía paso a paso para sacar las credenciales</summary><ol>'
        . '<li>Entrá a <strong>Mercado Pago Developers</strong> con la cuenta del salón y creá o abrí tu aplicación.</li>'
        . '<li>Con el selector en <strong>Prueba</strong> copiá Public Key y Access Token de prueba para staging '
        . '(en aplicaciones nuevas empiezan con APP_USR-, igual que producción; lo que manda es el selector). '
        . 'Las de <strong>producción</strong> se cargan solo en el sistema real, nunca en staging.</li>'
        . '<li>En la aplicación, configurá <strong>Webhooks</strong> con la URL de arriba y el evento de pagos; '
        . 'Mercado Pago te muestra el <strong>secreto de firma</strong>: ese es el secreto de webhook.</li>'
        . '<li>Pegá los tres valores acá, guardá y tocá <strong>Probar conexión</strong>.</li>'
        . '<li>Si alguna credencial se filtra, rotala en Mercado Pago y cargá la nueva acá. '
        . 'No la mandes por WhatsApp ni chat a nadie, ni a Hostintiva.</li></ol>'
        . '<p class="muted">Prueba = pagos ficticios para verificar. Producción = plata real del salón. '
        . 'El ambiente elegido tiene que coincidir con las credenciales pegadas.</p></details></div>'
        . '<div class="int-grupo"><h3>Otras formas de conectar</h3>'
        . '<p class="muted">OAuth Hostintiva: autorizar la cuenta sin copiar tokens. '
        . 'Preparado; falta crear la aplicación marketplace de Hostintiva, por eso en staging queda deshabilitado.</p>';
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
    $body .= '</div></details></section>';

    // ---- Servidor MCP ----
    $body .= mp_mcp_section($user, $mcpRow, $mcpStatus);

    // ---- WhatsApp ----
    $templates = all("SELECT * FROM wa_templates WHERE language = 'es_AR' ORDER BY name, version");
    $tasks = all("SELECT * FROM integration_tasks WHERE tenant_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 50",
        [$tenantId]);
    $body .= '<section class="card int-card" data-sec="whatsapp" id="whatsapp">'
        . int_card_head('WhatsApp',
            'Confirmaciones y recordatorios con el nombre de tu salón, solo a clientas que aceptaron.', $wa['status'])
        . '<div class="int-meta"><span>Número <b>central Hostintiva</b></span>'
        . '<span>Cupo del mes <b>' . (int)wa_quota_used($tenantId) . ' / ' . (int)$wa['monthly_quota'] . '</b></span>'
        . '<span>Plantillas <b>' . count($templates) . '</b></span>'
        . '<span>Tareas manuales <b>' . count($tasks) . '</b></span></div>';
    if ($wa['status'] !== 'connected') {
        $body .= '<div class="int-aviso"><b>Qué falta:</b> número dedicado, app de Meta y plantillas aprobadas. '
            . 'Hoy la cola es simulada; no sale ningún mensaje real.</div>';
    }
    $body .= '<p><button class="btn block" type="button" disabled>Conectar WhatsApp</button></p>'
        . '<details class="int-detalle"><summary>Plantillas, cola y bajas</summary>'
        . '<div class="int-grupo"><h3>Cola de mensajes</h3>';
    if (is_staging()) {
        $body .= '<form method="post" action="/integraciones/whatsapp/procesar">' . csrf_field()
            . '<button class="btn secondary block" type="submit">Procesar cola simulada</button></form>';
    }
    $body .= '<p class="muted">Si una clienta responde BAJA o STOP, se corta solo. '
        . 'Solo se escribe a clientas que aceptaron recibir mensajes.</p></div>';
    if ($templates) {
        $body .= '<div class="int-grupo"><h3>Plantillas (' . count($templates) . ')</h3><ul class="int-lista">';
        foreach ($templates as $t) {
            $body .= '<li><strong>' . e($t['name']) . '</strong> <span class="muted">v' . (int)$t['version']
                . ' · ' . e($t['status']) . '</span><br><span class="muted">' . e($t['body']) . '</span></li>';
        }
        $body .= '</ul></div>';
    }
    $body .= '<div class="int-grupo"><h3>Tareas manuales</h3>'
        . '<p class="muted">Cuando un mensaje falla, queda acá para resolverlo a mano sin perder el turno.</p>';
    if ($tasks) {
        $body .= '<ul class="int-lista">';
        foreach ($tasks as $t) {
            $body .= '<li><strong>' . e($t['title']) . '</strong><br><span class="muted">'
                . e($t['body']) . '</span></li>';
        }
        $body .= '</ul>';
    } else {
        $body .= '<p class="muted">Sin tareas pendientes.</p>';
    }
    $body .= '</div></details></section>';

    // ---- Panel Gestor ----
    $body .= '<section class="card int-card" data-sec="panel" id="panel">'
        . int_card_head('Panel Gestor',
            'Tu servicio con Hostintiva: plan, mensualidad y estado del salón.', $panelStatus)
        . '<div class="int-meta"><span>Plan <b>' . e($tenant['plan'] ?: 'a definir') . '</b></span>'
        . '<span>Estado <b>' . e($panelStatus === 'active' ? 'Activo' : integration_status_label((string)($tenant['status'] ?? ''))) . '</b></span></div>'
        . '<details class="int-detalle"><summary>Detalle del servicio</summary>'
        . '<ul class="int-lista">'
        . '<li>Alta y estado del salón <span class="muted">· gestionado por Hostintiva</span></li>'
        . '<li>Suspensión / reactivación <span class="muted">· sin borrar datos</span></li>'
        . '<li>Soporte <span class="muted">· Hostintiva no ve fichas de clientas</span></li></ul>'
        . '<p class="muted">Esto vive en el Panel Gestor; acá se muestra el resumen para la dueña.</p>'
        . '</details></section>';

    // ---- Registros: links de pago + WhatsApp, separados de la configuración ----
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

    $body .= '<section class="card int-card ancha" data-sec="registros" id="registros">'
        . int_card_head('Registros', 'Pagos y mensajes, separados de la configuración.', $regStatus)
        . '<details class="int-detalle" open><summary>Links de pago</summary>'
        . '<form method="get" action="/integraciones#registros"><div class="int-fila">'
        . '<label>Buscar pago<input name="mp_q" value="' . e($mpQ) . '" placeholder="Seña, estado o referencia"></label>'
        . '<label>Estado<select name="mp_estado"><option value="">Todos</option>';
    foreach (['pending','approved','rejected','expired','refunded','charged_back'] as $st) {
        $body .= '<option value="' . $st . '"' . ($mpEstado === $st ? ' selected' : '') . '>'
            . e(integration_status_label($st === 'pending' ? 'pending_payment' : $st)) . '</option>';
    }
    $body .= '</select></label></div><p><button class="btn secondary block" type="submit">Filtrar</button></p></form>'
        . '<p class="muted">' . $mpTotal . ' pago(s) · página ' . $mpPage . ' de ' . $mpPages
        . ' · Conciliación: ' . ($rec['ok'] ? 'sin diferencias.' :
            e(count($rec['issues']) . ' diferencia(s) para revisar.')) . '</p>';
    if ($intents) {
        $body .= '<ul class="int-lista">';
        foreach ($intents as $i) {
            $body .= '<li><strong>' . e($i['kind'] === 'deposit' ? 'Seña' : 'Cobro final') . '</strong> · '
                . e(money((int)$i['amount_cents'])) . ' · '
                . e(integration_status_label($i['status'] === 'pending' ? 'pending_payment' : $i['status']))
                . ' <span class="muted">· vence ' . e(fmt_dt($i['expires_at'])) . '</span>';
            if (is_staging() && $i['status'] === 'pending') {
                foreach (['approved' => 'Simular aprobado', 'rejected' => 'Simular rechazado'] as $st => $label) {
                    $body .= ' <form method="post" action="/integraciones/mercadopago/simular" style="display:inline">'
                        . csrf_field()
                        . '<input type="hidden" name="intent_id" value="' . (int)$i['id'] . '">'
                        . '<input type="hidden" name="status" value="' . e($st) . '">'
                        . '<button class="btn secondary" type="submit">' . e($label) . '</button></form>';
                }
            }
            if (is_staging() && $i['status'] === 'approved' && (int)$i['refunded_cents'] < (int)$i['amount_cents']) {
                $body .= ' <form method="post" action="/integraciones/mercadopago/devolver" style="display:inline">'
                    . csrf_field()
                    . '<input type="hidden" name="intent_id" value="' . (int)$i['id'] . '">'
                    . '<button class="btn secondary" type="submit">Simular devolución</button></form>';
            }
            $body .= '</li>';
        }
        $body .= '</ul>';
    }
    if ($mpPages > 1) {
        $body .= '<p>';
        $base = array_filter(['mp_q' => $mpQ, 'mp_estado' => $mpEstado,
            'wa_q' => $_GET['wa_q'] ?? '', 'wa_estado' => $_GET['wa_estado'] ?? '']);
        if ($mpPage > 1) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['mp_pagina' => $mpPage - 1]))) . '#registros">← Pagos anteriores</a> ';
        if ($mpPage < $mpPages) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['mp_pagina' => $mpPage + 1]))) . '#registros">Pagos siguientes →</a>';
        $body .= '</p>';
    }
    $body .= '</details>'
        . '<details class="int-detalle"><summary>Registro de WhatsApp</summary>'
        . '<form method="get" action="/integraciones#registros"><div class="int-fila">'
        . '<label>Buscar mensaje<input name="wa_q" value="' . e($waQ) . '" placeholder="Plantilla, texto o teléfono"></label>'
        . '<label>Estado<select name="wa_estado"><option value="">Todos</option>';
    foreach (['queued','sent','delivered','read','failed','cancelled'] as $st) {
        $body .= '<option value="' . $st . '"' . ($waEstado === $st ? ' selected' : '') . '>'
            . e(integration_status_label($st)) . '</option>';
    }
    $body .= '</select></label></div><p><button class="btn secondary block" type="submit">Filtrar</button></p></form>'
        . '<p class="muted">' . $waTotal . ' mensaje(s) · página ' . $waPage . ' de ' . $waPages
        . ' · teléfonos enmascarados</p>';
    if ($outbox) {
        $body .= '<ul class="int-lista">';
        foreach ($outbox as $o) {
            $body .= '<li>' . e(integration_status_label($o['status'])) . ' · '
                . e(wa_mask_phone($o['to_phone'])) . ' · ' . e($o['template_name'] ?: 'texto')
                . ($o['last_error'] ? ' · ' . e($o['last_error']) : '')
                . '<br><span class="muted">' . e($o['body_rendered']) . '</span></li>';
        }
        $body .= '</ul>';
    }
    if ($waPages > 1) {
        $body .= '<p>';
        $base = array_filter(['wa_q' => $waQ, 'wa_estado' => $waEstado,
            'mp_q' => $_GET['mp_q'] ?? '', 'mp_estado' => $_GET['mp_estado'] ?? '']);
        if ($waPage > 1) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['wa_pagina' => $waPage - 1]))) . '#registros">← Mensajes anteriores</a> ';
        if ($waPage < $waPages) $body .= '<a class="btn secondary" href="/integraciones?' . e(http_build_query(array_merge($base, ['wa_pagina' => $waPage + 1]))) . '#registros">Mensajes siguientes →</a>';
        $body .= '</p>';
    }
    $body .= '</details></section></div>'
        . '<script>(function(){var tabs=document.querySelectorAll(".int-tabs button"),'
        . 'cards=document.querySelectorAll("[data-sec]");'
        . 'tabs.forEach(function(b){b.onclick=function(){'
        . 'tabs.forEach(function(x){x.classList.toggle("activo",x===b);});'
        . 'cards.forEach(function(c){c.style.display=(b.dataset.tab==="todo"||c.dataset.sec===b.dataset.tab)?"":"none";});'
        . '};});'
        . 'document.querySelectorAll("[data-abre]").forEach(function(b){b.onclick=function(){'
        . 'var d=document.getElementById(b.dataset.abre);if(d){d.open=true;'
        . 'd.scrollIntoView({behavior:"smooth",block:"start"});}};});'
        . 'if(location.hash==="#mcp"){var m=document.getElementById("mcp-detalle");if(m)m.open=true;}})();</script>';
    layout('Integraciones', $body, $user);
}

// Tarjeta Servidor MCP de Mercado Pago: solo dueña, claves cifradas,
// en pantalla solo últimos 4. User ID y N° de aplicación vienen pre-cargados
// (no son secretos) y editables; Leonel solo pega Public Key y Access Token.
function mp_mcp_section(array $user, ?array $row = null, ?string $status = null): string
{
    $row ??= mp_mcp_connection((int)$user['tenant_id']);
    $status ??= $row['status'];
    $pub = mp_mcp_public($row);
    $mpUserId = $row['mp_user_id'] ?: '166311971';
    $applicationId = $row['application_id'] ?: '5086601936936443';
    $html = '<section class="card int-card" data-sec="mcp" id="mcp">'
        . int_card_head('Servidor MCP de Mercado Pago',
            'Herramientas de Mercado Pago para configurar y testear más rápido.', $status)
        . '<div class="int-meta"><span>Public Key <b>' . e($pub['public_key_masked']) . '</b></span>'
        . '<span>Access Token <b>' . e($pub['access_token_masked']) . '</b></span>'
        . '<span>Client Secret <b>' . e($pub['client_secret_masked']) . '</b></span>'
        . '<span>User ID <b>' . e($mpUserId) . '</b></span>'
        . '<span>Aplicación <b>' . e($applicationId) . '</b></span>'
        . '<span>Última prueba <b>' . e($row['last_tested_at'] ? fmt_dt($row['last_tested_at']) : 'todavía no se probó') . '</b></span></div>'
        . ($row['last_test_detail'] ? '<p class="muted">' . e(int_detail((string)$row['last_test_detail'])) . '</p>' : '')
        . '<p><button class="btn block" type="button" data-abre="mcp-detalle">Cargar claves y probar MCP</button></p>'
        . '<details class="int-detalle" id="mcp-detalle"><summary>Credenciales del servidor MCP</summary>'
        . '<div class="int-grupo"><h3>Claves de la aplicación</h3>'
        . '<p class="muted">Cifradas, visibles solo en últimos 4. Un solo botón guarda y prueba: '
        . 'se conecta al servidor MCP oficial (mcp.mercadopago.com), lista las herramientas '
        . 'si el token es aceptado y te dice el error si no. No las mandes por chat ni WhatsApp a nadie.</p>'
        . '<form method="post" action="/integraciones/mcp/credenciales" autocomplete="off">' . csrf_field()
        . '<label>Public Key<input type="password" name="public_key" autocomplete="off" placeholder="'
        . e($pub['public_key_masked'] === 'sin cargar' ? 'Pegá la Public Key' : 'Guardada ' . $pub['public_key_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Access Token<input type="password" name="access_token" autocomplete="off" placeholder="'
        . e($pub['access_token_masked'] === 'sin cargar' ? 'Pegá el Access Token' : 'Guardado ' . $pub['access_token_masked'] . ' — vacío conserva') . '"></label>'
        . '<label>Client Secret<input type="password" name="client_secret" autocomplete="off" placeholder="'
        . e($pub['client_secret_masked'] === 'sin cargar' ? 'Pegá el Client Secret' : 'Guardado ' . $pub['client_secret_masked'] . ' — vacío conserva') . '"></label>'
        . '<div class="int-fila">'
        . '<label>User ID<input name="mp_user_id" inputmode="numeric" autocomplete="off" value="' . e($mpUserId) . '" required></label>'
        . '<label>N° de aplicación<input name="application_id" inputmode="numeric" autocomplete="off" value="' . e($applicationId) . '" required></label>'
        . '</div>'
        . (empty($user['staging_quick_login'])
            ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>'
            : '<p class="muted">Acceso rápido de staging: en producción guardar o rotar pide tu clave de dueña.</p>')
        . '<p><button class="btn block" type="submit" name="intent" value="save_test">Guardar y probar conexión MCP</button></p>'
        . '<div class="int-fila">'
        . '<button class="btn secondary block" type="submit" name="intent" value="save">Solo guardar credenciales MCP</button>'
        . '<button class="btn secondary block" type="submit" name="intent" value="rotate">Rotar credenciales MCP</button>'
        . '</div></form>';
    if ($row['status'] !== 'disconnected' || !empty($row['access_token_enc'])) {
        $html .= '<form method="post" action="/integraciones/mcp/desconectar" autocomplete="off">' . csrf_field()
            . (empty($user['staging_quick_login'])
                ? '<label>Confirmá con tu clave de dueña<input type="password" name="owner_password" autocomplete="current-password" required></label>' : '')
            . '<p><button class="btn danger block" type="submit">Desconectar MCP</button></p></form>';
    }
    $html .= '</div><div class="int-grupo"><h3>Herramientas disponibles</h3>';
    if ($pub['tools']) {
        $html .= '<p><strong>' . count($pub['tools']) . ' herramienta(s) MCP:</strong> '
            . e(implode(', ', $pub['tools'])) . '</p>';
    } else {
        $html .= '<p class="muted">Aparecen acá después de la primera prueba exitosa.</p>';
    }
    return $html . '</div></details></section>';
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
