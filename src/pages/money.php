<?php
declare(strict_types=1);

// Pantallas rebanada 2: cobrar, caja, equipo/pagos, mi pago, reporte.

function method_label(string $m): string
{
    return match ($m) {
        'cash' => 'Efectivo', 'transfer' => 'Transferencia', 'link' => 'Link',
        'deposit' => 'Seña', 'credit' => 'Crédito a favor', 'mercadopago' => 'MercadoPago', default => $m,
    };
}

function sale_status_label(string $s): string
{
    return match ($s) {
        'open' => 'Esperando pago', 'partial' => 'Saldo / deuda',
        'closed' => 'Pagado', 'void' => 'Anulada', default => $s,
    };
}

function notifications_html(array $user): string
{
    $rows = notifications_for($user);
    if (!$rows) return '';
    $h = '';
    foreach ($rows as $n) {
        $h .= '<div class="flash"><strong>' . e($n['title']) . '</strong> · ' . e($n['body'] ?? '')
            . ' <form method="post" action="/avisos/' . (int)$n['id'] . '/leido" style="display:inline">'
            . csrf_field() . '<button class="btn secondary" type="submit">Listo</button></form></div>';
    }
    return $h;
}

function action_notification_read(array $user, int $id): void
{
    csrf_check();
    q('UPDATE notifications SET read_at = ? WHERE id = ? AND tenant_id = ?
       AND (user_id = ? OR role = ? OR professional_id = ?)',
        [now_str(), $id, $user['tenant_id'], $user['id'], $user['role'], (int)($user['professional_id'] ?? 0)]);
    redirect($_SERVER['HTTP_REFERER'] ?? '/');
}


function transfer_proof_fields_html(): string
{
    return '<div class="card"><h2>Si paga por transferencia</h2>'
        . '<label>Comprobante (foto o PDF, máx. 5 MB)<input type="file" name="transfer_proof" '
        . 'accept="image/jpeg,image/png,image/webp,application/pdf"></label>'
        . '<label class="check"><input type="checkbox" name="transfer_proof_verified" value="1"> '
        . 'Ya lo verifiqué en el banco</label>'
        . '<label>O sin comprobante: motivo<input name="transfer_without_proof_reason" '
        . 'placeholder="Ej. mostró la app, comprobante no descargable"></label>'
        . '<p class="muted">Sin comprobante queda autorizado por quien registra (dueña/recepción) '
        . 'y marcado en caja. Con comprobante sin verificar queda pendiente de verificar.</p></div>';
}

function transfer_proof_options_from_post(array $user, int $transferAmount): array
{
    if ($transferAmount <= 0) return [];
    $file = $_FILES['transfer_proof'] ?? null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        validate_transfer_proof_file($file);
        return ['proof_file' => $file,
                'proof_verified' => !empty($_POST['transfer_proof_verified'])];
    }
    $reason = trim($_POST['transfer_without_proof_reason'] ?? '');
    if ($reason === '') {
        throw new DomainException('Transferencia: adjuntá el comprobante o marcá sin comprobante con motivo.');
    }
    return ['proof_without_reason' => $reason, 'proof_authorized_by' => (int)$user['id']];
}

function credit_summary_html(array $summary, bool $publicView = false): string
{
    $balance = (int)$summary['balance_cents'];
    $h = '<div class="card"><h2>Crédito a favor</h2>'
        . '<p>Saldo: <strong class="price">' . money($balance) . '</strong>'
        . ($summary['next_expiry']
            ? ' · próximo vencimiento ' . e(fmt_dt($summary['next_expiry']))
            : ' · sin vencimiento') . '</p>';
    if ($balance <= 0) $h .= '<p class="muted">No hay crédito disponible.</p>';
    foreach ($summary['entries'] as $e) {
        $label = match ($e['type']) {
            'grant' => 'Crédito cargado', 'use' => 'Crédito usado',
            'expire' => 'Crédito vencido', 'reversal' => 'Crédito devuelto',
            default => $e['type'],
        };
        $h .= '<p>' . e(fmt_dt($e['created_at'])) . ' · <strong>' . e($label) . '</strong> '
            . ((int)$e['amount_cents'] >= 0 ? '+' : '−') . money(abs((int)$e['amount_cents']))
            . '<br><span class="muted">Origen: ' . e($e['origin'])
            . ($e['expires_at'] ? ' · vence ' . e(fmt_dt($e['expires_at'])) : ' · sin vencimiento')
            . (in_array($e['type'], ['grant', 'reversal'], true)
                ? ' · quedan ' . money((int)$e['remaining_cents']) : '')
            . '</span></p>';
    }
    if ($publicView && $balance > 0) {
        $h .= '<p class="muted">Es solo tuyo: se puede usar para la seña o al cobrar en el salón.</p>';
    }
    return $h . '</div>';
}

function checkout_extras_from_post(): array
{
    $extras = [];
    $name = trim($_POST['extra_name'] ?? '');
    $amount = parse_money_cents($_POST['extra_amount'] ?? '');
    if ($name !== '' && $amount > 0) {
        $extras[] = ['kind' => 'product', 'name' => $name, 'qty' => 1, 'unit' => $amount, 'total' => $amount];
    }
    return $extras;
}

function page_checkout(array $user, int $apptId): void
{
    require_role($user, ['owner', 'reception']);
    $rows = appt_query($user, 'a.id = ?', [$apptId]);
    if (!$rows) forbid('Ese turno no existe en tu salón.');
    $a = $rows[0];
    $existing = sale_for_appointment((int)$user['tenant_id'], $apptId);
    if ($existing) redirect('/venta/' . $existing['id']);
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        try {
            $proofOptions = transfer_proof_options_from_post($user,
                parse_money_cents($_POST['pay_transfer'] ?? ''));
            $sale = create_sale_for_appointment($user, $a, checkout_extras_from_post(),
                parse_money_cents($_POST['discount'] ?? ''),
                parse_money_cents($_POST['tip'] ?? ''),
                parse_money_cents($_POST['deposit_paid'] ?? ''),
                trim($_POST['discount_reason'] ?? ''));
            if ((int)$sale['deposit_applied_cents'] > 0) {
                register_sale_payment($sale, 'deposit', (int)$sale['deposit_applied_cents'],
                    'deposit-sale-' . $sale['id'], (int)$user['id']);
                $sale = sale_by_id((int)$user['tenant_id'], (int)$sale['id']);
            }
            if (!empty($_POST['use_credit'])) {
                $credit = client_credit_summary((int)$user['tenant_id'], (int)$a['client_id']);
                $creditAmount = min($credit['balance_cents'], (int)$sale['balance_cents'],
                    parse_money_cents($_POST['pay_credit'] ?? '') ?: PHP_INT_MAX);
                if ($creditAmount > 0) {
                    register_sale_payment($sale, 'credit', $creditAmount,
                        'credit-sale-' . $sale['id'], (int)$user['id']);
                    $sale = sale_by_id((int)$user['tenant_id'], (int)$sale['id']);
                }
            }
            foreach (['cash', 'transfer'] as $method) {
                $amount = parse_money_cents($_POST['pay_' . $method] ?? '');
                if ($amount > 0) {
                    register_sale_payment($sale, $method, $amount,
                        'checkout-' . $sale['id'] . '-' . $method . '-' . ($_POST['idem'] ?? bin2hex(random_bytes(6))),
                        (int)$user['id'], '', $method === 'transfer' ? $proofOptions : []);
                }
            }
            $sale = sale_by_id((int)$user['tenant_id'], (int)$sale['id']);
            if (!empty($_POST['send_link']) && (int)$sale['balance_cents'] > 0) {
                $link = create_payment_link($sale, (int)$user['id']);
                $_SESSION['_link_token_' . $sale['id']] = $link['token'];
            }
            flash($sale['status'] === 'closed' ? 'Cobrado. Turno cerrado y en caja.'
                : 'Venta registrada. Saldo pendiente: ' . money((int)$sale['balance_cents']));
            redirect('/venta/' . $sale['id']);
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        }
    }
    $body = page_title('Cobrar', $a['client_name'] . ' · ' . ($a['services_label'] ?? '') . ' · con ' . $a['professional_name']);
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $credit = client_credit_summary((int)$user['tenant_id'], (int)$a['client_id']);
    if ($credit['balance_cents'] > 0) $body .= credit_summary_html($credit);
    $body .= '<form class="card" method="post" enctype="multipart/form-data" action="/cobrar/' . $apptId . '">' . csrf_field()
        . '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(8)) . '">'
        . '<p>Total del turno: <strong class="price">' . money((int)$a['total_cents']) . '</strong>'
        . ' · Seña pactada: ' . money((int)$a['deposit_cents']) . '</p>'
        . '<label>Extra / producto<input name="extra_name" placeholder="Ej. Sérum de pestañas"></label>'
        . '<label>Importe del extra ($)<input name="extra_amount" inputmode="decimal" placeholder="0"></label>'
        . '<label>Descuento autorizado ($)<input name="discount" inputmode="decimal" placeholder="0"></label>'
        . '<label>Motivo del descuento<input name="discount_reason"></label>'
        . '<label>Propina, separada y fuera de comisión ($)<input name="tip" inputmode="decimal" placeholder="0"></label>'
        . '<label>Seña ya pagada que se descuenta ($)<input name="deposit_paid" inputmode="decimal" value="'
        . money_input_value((int)($a['deposit_paid_cents'] ?? 0)) . '"></label>'
        . ($credit['balance_cents'] > 0
            ? '<label class="check"><input type="checkbox" name="use_credit" value="1" checked> '
              . 'Usar crédito a favor (' . money($credit['balance_cents']) . ' disponible)</label>'
              . '<label>Crédito a usar ($, vacío = todo lo que alcance)<input name="pay_credit" inputmode="decimal" placeholder="'
              . money_input_value($credit['balance_cents']) . '"></label>'
            : '')
        . '<div class="row"><label>Efectivo ($)<input name="pay_cash" inputmode="decimal" placeholder="0"></label>'
        . '<label>Transferencia ($)<input name="pay_transfer" inputmode="decimal" placeholder="0"></label></div>'
        . transfer_proof_fields_html()
        . '<label class="check"><input type="checkbox" name="send_link" value="1"> Enviar link de cobro por el saldo'
        . (is_staging() ? ' (simulado en staging)' : '') . '</label>'
        . '<p class="muted">Si paga menos que el total, queda saldo/deuda registrado. La seña se descuenta una sola vez.</p>'
        . '<p><button class="btn block" type="submit">Registrar cobro</button></p></form>';
    layout('Cobrar', $body, $user);
}

function page_charge_list(array $user): void
{
    require_role($user, ['owner', 'reception']);
    $today = date('Y-m-d');
    $appts = appt_query($user, "date(a.starts_at) = ? AND a.status IN ('pending_deposit','confirmed')", [$today]);
    $links = all("SELECT pl.*, s.client_id, c.name AS client_name, p.name AS professional_name
                  FROM payment_links pl JOIN sales s ON s.id = pl.sale_id
                  JOIN clients c ON c.id = s.client_id JOIN professionals p ON p.id = s.professional_id
                  WHERE pl.tenant_id = ? AND pl.status = 'waiting' ORDER BY pl.id DESC",
        [(int)$user['tenant_id']]);
    $cash = cash_summary((int)$user['tenant_id'], $today);
    $body = page_title('Cobrar', 'Turnos de hoy, links esperando pago y caja del día.');
    $body .= notifications_html($user);
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . money($cash['income_cents']) . '</b><span>ingresos de hoy</span></div>'
        . '<div class="kpi"><b>' . count($links) . '</b><span>links esperando pago</span></div>';
    if ($user['role'] === 'owner') {
        $body .= '<div class="kpi"><b>' . money($cash['net_cents']) . '</b><span>neto de caja hoy</span></div>';
    }
    $body .= '</div><p><a class="btn secondary" href="/caja">Caja y gastos</a></p>';
    if ($links) {
        $body .= '<h2>Links esperando pago</h2>';
        foreach ($links as $l) {
            $body .= '<div class="card appt"><div><strong>' . e($l['client_name']) . '</strong> · '
                . money((int)$l['amount_cents']) . '<div class="muted">con ' . e($l['professional_name'])
                . ' · vence ' . e(substr($l['expires_at'], 11, 5)) . '</div></div>'
                . '<a class="btn secondary" href="/venta/' . (int)$l['sale_id'] . '">Ver</a></div>';
        }
    }
    $body .= '<h2>Turnos de hoy para cobrar</h2>';
    foreach ($appts as $a) {
        $body .= '<div class="card appt"><div><div class="when">' . e(fmt_dt($a['starts_at'])) . ' — '
            . e($a['client_name']) . '</div><div>' . e($a['services_label'] ?? '') . ' · con '
            . e($a['professional_name']) . '</div><div class="muted">Total ' . money((int)$a['total_cents'])
            . '</div></div><a class="btn" href="/cobrar/' . (int)$a['id'] . '">Cobrar</a></div>';
    }
    if (!$appts) $body .= '<div class="card">Sin turnos hoy.</div>';
    $debts = all("SELECT s.*, c.name AS client_name FROM sales s JOIN clients c ON c.id = s.client_id
                  WHERE s.tenant_id = ? AND s.status = 'partial' ORDER BY s.id DESC",
        [(int)$user['tenant_id']]);
    if ($debts) {
        $body .= '<h2>Saldos / deudas</h2>';
        foreach ($debts as $d) {
            $body .= '<div class="card appt"><div><strong>' . e($d['client_name']) . '</strong> debe '
                . money((int)$d['balance_cents']) . '</div>'
                . '<a class="btn secondary" href="/venta/' . (int)$d['id'] . '">Cobrar saldo</a></div>';
        }
    }
    layout('Cobrar', $body, $user);
}

function page_sale(array $user, int $saleId): void
{
    $sale = sale_by_id((int)$user['tenant_id'], $saleId);
    if (!$sale) forbid('Esa venta no existe en tu salón.');
    if ($user['role'] === 'employee'
        && (int)$sale['professional_id'] !== (int)($user['professional_id'] ?? 0)) {
        forbid('Solo ves tus cobros.');
    }
    $items = all('SELECT * FROM sale_items WHERE sale_id = ? ORDER BY id', [$saleId]);
    $payments = all('SELECT * FROM sale_payments WHERE sale_id = ? ORDER BY id', [$saleId]);
    $links = all('SELECT * FROM payment_links WHERE sale_id = ? ORDER BY id DESC', [$saleId]);
    $body = page_title('Venta #' . $saleId, $sale['client_name'] . ' · con ' . $sale['professional_name']);
    $body .= notifications_html($user);
    $body .= '<div class="card"><p>Estado: <span class="badge' . ($sale['status'] === 'closed' ? ' ok' : '') . '">'
        . e(sale_status_label($sale['status'])) . '</span></p><table>';
    foreach ($items as $it) {
        $body .= '<tr><td>' . e($it['name_snapshot']) . '</td><td>' . money((int)$it['total_cents']) . '</td></tr>';
    }
    if ((int)$sale['discount_cents'] > 0) {
        $body .= '<tr><td>Descuento autorizado</td><td>−' . money((int)$sale['discount_cents']) . '</td></tr>';
    }
    if ((int)($sale['credit_applied_cents'] ?? 0) > 0) {
        $body .= '<tr><td>Crédito a favor aplicado</td><td>' . money((int)$sale['credit_applied_cents']) . '</td></tr>';
    }
    if ((int)$sale['tip_cents'] > 0) {
        $body .= '<tr><td>Propina (fuera de comisión)</td><td>' . money((int)$sale['tip_cents']) . '</td></tr>';
    }
    $body .= '<tr><td><strong>Total</strong></td><td><strong>' . money((int)$sale['total_due_cents']) . '</strong></td></tr>'
        . '<tr><td>Cobrado</td><td>' . money((int)$sale['collected_cents']) . '</td></tr>'
        . '<tr><td>Saldo</td><td>' . money((int)$sale['balance_cents']) . '</td></tr></table>';
    if ($sale['status'] === 'closed') $body .= '<p class="muted">Comprobante de ejemplo enviado. Seguimiento y próximo turno quedan registrados abajo.</p>';
    if ($sale['status'] === 'void') $body .= '<p class="muted">Anulada: ' . e($sale['void_reason'] ?? '') . '</p>';
    $body .= '</div>';

    $body .= care_followups_html($user, (int)$sale['client_id']);
    if ($payments) {
        $body .= '<div class="card"><h2>Pagos</h2><table>';
        foreach ($payments as $p) {
            $body .= '<tr><td>' . e(method_label($p['method']))
                . ($p['method'] === 'transfer'
                    ? '<div class="muted">' . e(proof_status_label($p['proof_status'] ?? null))
                      . ($p['proof_reason'] ? ' · ' . e($p['proof_reason']) : '') . '</div>'
                    : '')
                . '</td><td>' . money((int)$p['amount_cents'])
                . '</td><td>' . e($p['status'] === 'approved' ? 'Aprobado' : $p['status']);
            if ($p['method'] === 'transfer' && !empty($p['proof_storage_name'])
                && in_array($user['role'], ['owner', 'reception'], true)) {
                $body .= '<div><a href="/venta/' . $saleId . '/pago/' . (int)$p['id'] . '/comprobante">Ver comprobante</a></div>';
            }
            if ($p['method'] === 'transfer' && ($p['proof_status'] ?? '') === 'pending_verification'
                && in_array($user['role'], ['owner', 'reception'], true)) {
                $body .= '<form method="post" action="/venta/' . $saleId . '/pago/' . (int)$p['id'] . '/verificar">'
                    . csrf_field() . '<button class="btn secondary" type="submit">Verificar en banco</button></form>';
            }
            $body .= '</td></tr>';
        }
        $body .= '</table></div>';
    }

    foreach ($links as $l) {
        $body .= '<div class="card"><p>Link de cobro: <strong>' . money((int)$l['amount_cents']) . '</strong> · '
            . e(match ($l['status']) {
                'waiting' => 'esperando pago', 'approved' => 'aprobado',
                'rejected' => 'rechazado', 'expired' => 'vencido', default => $l['status'],
            }) . ' · vence ' . e(fmt_dt($l['expires_at'])) . '</p>';
        $token = $_SESSION['_link_token_' . $saleId] ?? null;
        if ($token && $l['status'] === 'waiting') {
            $body .= '<p class="muted">Link para la clienta' . (is_staging() ? ' (simulado)' : '')
                . ': <strong>/pago/' . e(substr($token, 0, 12)) . '…</strong> · QR en pantalla al mostrarlo.</p>';
        }
        if ($l['status'] === 'waiting' && is_staging()) {
            $body .= '<p class="muted">Simulación staging:</p><div class="row">';
            foreach (['approved' => 'Simular aprobado', 'rejected' => 'Simular rechazado', 'expired' => 'Simular vencido'] as $outcome => $label) {
                $body .= '<form method="post" action="/venta/' . $saleId . '/link/' . (int)$l['id'] . '/simular">'
                    . csrf_field() . '<input type="hidden" name="outcome" value="' . $outcome . '">'
                    . '<button class="btn secondary" type="submit">' . $label . '</button></form>';
            }
            $body .= '</div>';
        }
        $body .= '</div>';
    }

    if (in_array($sale['status'], ['open', 'partial'], true)) {
        if (in_array($user['role'], ['owner', 'reception'], true)) {
            $credit = client_credit_summary((int)$user['tenant_id'], (int)$sale['client_id']);
            $body .= '<form class="card" method="post" enctype="multipart/form-data" action="/venta/' . $saleId . '/pago">' . csrf_field()
                . '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(8)) . '">'
                . '<h2>Registrar pago</h2>'
                . ($credit['balance_cents'] > 0
                    ? '<p>Crédito a favor disponible: <strong>' . money($credit['balance_cents']) . '</strong></p>'
                      . '<label class="check"><input type="checkbox" name="use_credit" value="1" checked> Usar crédito</label>'
                      . '<label>Crédito a usar ($, vacío = todo lo que alcance)<input name="pay_credit" inputmode="decimal" placeholder="'
                      . money_input_value(min($credit['balance_cents'], (int)$sale['balance_cents'])) . '"></label>'
                    : '')
                . '<div class="row">'
                . '<label>Efectivo ($)<input name="pay_cash" inputmode="decimal" placeholder="0"></label>'
                . '<label>Transferencia ($)<input name="pay_transfer" inputmode="decimal" placeholder="0"></label></div>'
                . transfer_proof_fields_html()
                . '<p><button class="btn" type="submit">Confirmar pago manual</button></p></form>';
        }
        $body .= '<form class="card" method="post" action="/venta/' . $saleId . '/link">' . csrf_field()
            . '<p><button class="btn block" type="submit">Enviar link de cobro por WhatsApp'
            . (is_staging() ? ' (simulado)' : '') . ' · ' . money((int)$sale['balance_cents']) . '</button></p></form>';
    }
    if ($user['role'] === 'owner' && $sale['status'] !== 'void') {
        $body .= '<details><summary>Anular venta</summary>'
            . '<form method="post" action="/venta/' . $saleId . '/anular">' . csrf_field()
            . '<label>Motivo obligatorio<input name="reason" required></label>'
            . '<p class="muted">La venta cerrada no se edita: se anula con reversas de caja y comisión.</p>'
            . '<p><button class="btn danger" type="submit">Anular con motivo</button></p></form></details>';
    }
    layout('Venta', $body, $user);
}

function action_sale_payment(array $user, int $saleId): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $sale = sale_by_id((int)$user['tenant_id'], $saleId);
    if (!$sale) forbid();
    try {
        $proofOptions = transfer_proof_options_from_post($user,
            parse_money_cents($_POST['pay_transfer'] ?? ''));
        if (!empty($_POST['use_credit'])) {
            $credit = client_credit_summary((int)$user['tenant_id'], (int)$sale['client_id']);
            $creditAmount = min($credit['balance_cents'], (int)$sale['balance_cents'],
                parse_money_cents($_POST['pay_credit'] ?? '') ?: PHP_INT_MAX);
            if ($creditAmount > 0) {
                register_sale_payment($sale, 'credit', $creditAmount,
                    'credit-sale-' . $saleId, (int)$user['id']);
                $sale = sale_by_id((int)$user['tenant_id'], $saleId);
            }
        }
        foreach (['cash', 'transfer'] as $method) {
            $amount = parse_money_cents($_POST['pay_' . $method] ?? '');
            if ($amount > 0) {
                register_sale_payment($sale, $method, $amount,
                    'manual-' . $saleId . '-' . $method . '-' . ($_POST['idem'] ?? bin2hex(random_bytes(6))),
                    (int)$user['id'], '', $method === 'transfer' ? $proofOptions : []);
            }
        }
        flash('Pago registrado en caja.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/venta/' . $saleId);
}

function action_verify_transfer_proof(array $user, int $saleId, int $paymentId): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    try {
        $payment = one('SELECT * FROM sale_payments WHERE id = ? AND tenant_id = ? AND sale_id = ?',
            [$paymentId, $user['tenant_id'], $saleId]);
        if (!$payment) forbid();
        verify_transfer_proof($user, $paymentId);
        flash('Comprobante de transferencia verificado.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/venta/' . $saleId);
}

function action_view_transfer_proof(array $user, int $saleId, int $paymentId): void
{
    require_role($user, ['owner', 'reception']);
    $payment = one('SELECT * FROM sale_payments WHERE id = ? AND tenant_id = ? AND sale_id = ?',
        [$paymentId, $user['tenant_id'], $saleId]);
    if (!$payment || empty($payment['proof_storage_name'])) forbid('Comprobante no encontrado.');
    $path = transfer_proof_dir() . '/' . basename($payment['proof_storage_name']);
    if (!is_file($path)) forbid('Comprobante no encontrado.');
    audit((int)$user['tenant_id'], (int)$user['id'], 'transfer_proof_viewed', 'sale_payment', $paymentId);
    header('Content-Type: ' . ($payment['proof_mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="comprobante-' . $paymentId . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

function action_sale_link(array $user, int $saleId): void
{
    csrf_check();
    $sale = sale_by_id((int)$user['tenant_id'], $saleId);
    if (!$sale) forbid();
    if ($user['role'] === 'employee'
        && (int)$sale['professional_id'] !== (int)($user['professional_id'] ?? 0)) forbid();
    try {
        if ((int)$sale['deposit_applied_cents'] > 0) {
            register_sale_payment($sale, 'deposit', (int)$sale['deposit_applied_cents'],
                'deposit-sale-' . $sale['id'], (int)$user['id']);
            $sale = sale_by_id((int)$user['tenant_id'], $saleId);
        }
        $link = create_payment_link($sale, (int)$user['id']);
        $_SESSION['_link_token_' . $saleId] = $link['token'];
        // Rebanada 5 (fake): intención MercadoPago + aviso WhatsApp en cola.
        try {
            $intent = mp_create_intent((int)$user['tenant_id'], 'final',
                $sale['appointment_id'] ? (int)$sale['appointment_id'] : null, $saleId,
                (int)$link['amount_cents'], (int)$user['id'], 30);
            if ($sale['appointment_id']) {
                wa_enqueue_for_appointment((int)$sale['appointment_id'], 'link_cobro', [
                    'detalle' => money((int)$link['amount_cents']),
                    'extra' => $intent['init_point'],
                ], 'wa-final-link-sale-' . $saleId . '-' . $link['id']);
            }
        } catch (Throwable $ex) { error_log('Integraciones link: ' . $ex->getMessage()); }
        flash('Link de cobro enviado' . (is_staging() ? ' (simulado)' : '') . ': esperando pago.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/venta/' . $saleId);
}

function action_simulate_link(array $user, int $saleId, int $linkId): void
{
    if (!is_staging()) { http_response_code(404); exit('No encontrado'); }
    csrf_check();
    $sale = sale_by_id((int)$user['tenant_id'], $saleId);
    if (!$sale) forbid();
    if ($user['role'] === 'employee'
        && (int)$sale['professional_id'] !== (int)($user['professional_id'] ?? 0)) forbid();
    try {
        $link = resolve_payment_link((int)$user['tenant_id'], $linkId, $_POST['outcome'] ?? '', (int)$user['id']);
        flash(match ($link['status']) {
            'approved' => 'Pago aprobado. Aviso enviado a caja y empleada.',
            'rejected' => 'Pago rechazado. El saldo sigue pendiente.',
            'expired' => 'Link vencido. Podés reenviar uno nuevo.',
            default => 'Link actualizado.',
        });
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/venta/' . $saleId);
}

function action_void_sale(array $user, int $saleId): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        void_sale($user, $saleId, trim($_POST['reason'] ?? ''));
        flash('Venta anulada con reversas registradas.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/venta/' . $saleId);
}

// Empleada: Terminé -> resumen -> link.
function page_finish(array $user, int $apptId): void
{
    require_role($user, ['employee']);
    $rows = appt_query($user, 'a.id = ?', [$apptId]);
    if (!$rows) forbid();
    $a = $rows[0];
    if ((int)$a['professional_id'] !== (int)($user['professional_id'] ?? 0)) forbid('Solo tus turnos.');
    $existing = sale_for_appointment((int)$user['tenant_id'], $apptId);
    if ($existing) redirect('/venta/' . $existing['id']);
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        try {
            if (parse_money_cents($_POST['discount'] ?? '') > 0) {
                audit((int)$user['tenant_id'], (int)$user['id'], 'discount_denied', 'appointment', $apptId);
                throw new DomainException('El descuento lo autoriza dueña o recepción. Pedilo en caja.');
            }
            $sale = create_sale_for_appointment($user, $a, checkout_extras_from_post(), 0,
                parse_money_cents($_POST['tip'] ?? ''),
                (int)($a['deposit_paid_cents'] ?? 0));
            if ((int)$sale['deposit_applied_cents'] > 0) {
                register_sale_payment($sale, 'deposit', (int)$sale['deposit_applied_cents'],
                    'deposit-sale-' . $sale['id'], (int)$user['id']);
                $sale = sale_by_id((int)$user['tenant_id'], (int)$sale['id']);
            }
            if (!empty($_POST['use_credit']) && (int)$sale['balance_cents'] > 0) {
                $credit = client_credit_summary((int)$user['tenant_id'], (int)$a['client_id']);
                $creditAmount = min($credit['balance_cents'], (int)$sale['balance_cents']);
                if ($creditAmount > 0) {
                    register_sale_payment($sale, 'credit', $creditAmount,
                        'credit-sale-' . $sale['id'], (int)$user['id']);
                    $sale = sale_by_id((int)$user['tenant_id'], (int)$sale['id']);
                }
            }
            if ((int)$sale['balance_cents'] > 0) {
                $link = create_payment_link($sale, (int)$user['id']);
                $_SESSION['_link_token_' . $sale['id']] = $link['token'];
                try {
                    $intent = mp_create_intent((int)$user['tenant_id'], 'final', $apptId,
                        (int)$sale['id'], (int)$link['amount_cents'], (int)$user['id'], 30);
                    wa_enqueue_for_appointment($apptId, 'link_cobro', [
                        'detalle' => money((int)$link['amount_cents']),
                        'extra' => $intent['init_point'],
                    ], 'wa-final-link-sale-' . $sale['id'] . '-' . $link['id']);
                } catch (Throwable $ex) { error_log('Integraciones Terminé: ' . $ex->getMessage()); }
            }
            flash('Link de cobro enviado a la clienta' . (is_staging() ? ' (simulado)' : '') . '.');
            redirect('/venta/' . $sale['id']);
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        }
    }
    $body = page_title('Terminé', $a['client_name'] . ' · ' . ($a['services_label'] ?? ''));
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $credit = client_credit_summary((int)$user['tenant_id'], (int)$a['client_id']);
    $body .= '<form class="card" method="post" action="/turno/' . $apptId . '/termine">' . csrf_field()
        . '<p>Servicio: <strong class="price">' . money((int)$a['total_cents']) . '</strong>'
        . ' · Seña ya pagada: ' . money((int)($a['deposit_paid_cents'] ?? 0)) . '</p>'
        . ($credit['balance_cents'] > 0
            ? '<label class="check"><input type="checkbox" name="use_credit" value="1" checked> '
              . 'Usar crédito a favor de la clienta (' . money($credit['balance_cents']) . ')</label>'
            : '')
        . '<label>Extra / producto<input name="extra_name" placeholder="Ej. Sérum"></label>'
        . '<label>Importe del extra ($)<input name="extra_amount" inputmode="decimal" placeholder="0"></label>'
        . '<label>Propina opcional, separada ($)<input name="tip" inputmode="decimal" placeholder="0"></label>'
        . '<p class="muted">No podés cambiar precio ni descuento: eso lo autoriza dueña o recepción en caja.</p>'
        . '<p><button class="btn block" type="submit">Enviar link de cobro por WhatsApp'
        . (is_staging() ? ' (simulado)' : '') . '</button></p></form>';
    layout('Terminé', $body, $user);
}

function page_cash(array $user): void
{
    require_role($user, ['owner', 'reception']);
    $date = $_GET['fecha'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'open') {
                $existing = cash_session_for((int)$user['tenant_id'], $date);
                if ($existing) throw new DomainException('La caja de ese día ya está abierta.');
                cash_session_for((int)$user['tenant_id'], $date, true, (int)$user['id'],
                    parse_money_cents($_POST['opening'] ?? ''));
                audit((int)$user['tenant_id'], (int)$user['id'], 'cash_opened', 'cash', null, ['date' => $date]);
                flash('Caja abierta.');
            } elseif ($action === 'expense') {
                require_role($user, ['owner']);
                $amount = parse_money_cents($_POST['amount'] ?? '');
                if ($amount <= 0 || trim($_POST['reason'] ?? '') === '') {
                    throw new DomainException('Gasto con importe y motivo.');
                }
                add_cash_movement((int)$user['tenant_id'], $date, 'out', 'expense',
                    in_array($_POST['method'] ?? '', ['cash', 'transfer'], true) ? $_POST['method'] : 'cash',
                    $amount, trim($_POST['category'] ?? 'Gasto'), trim($_POST['reason']),
                    null, null, 'expense-' . bin2hex(random_bytes(8)), (int)$user['id']);
                flash('Gasto registrado.');
            } elseif ($action === 'close') {
                require_role($user, ['owner']);
                $session = cash_session_for((int)$user['tenant_id'], $date);
                if (!$session) throw new DomainException('Primero abrí la caja.');
                if ($session['status'] === 'closed') throw new DomainException('La caja ya está cerrada.');
                $summary = cash_summary((int)$user['tenant_id'], $date);
                $counted = parse_money_cents($_POST['counted'] ?? '');
                $difference = $counted - $summary['expected_cash_cents'];
                if ($difference !== 0 && trim($_POST['reason'] ?? '') === '') {
                    throw new DomainException('Hay diferencia de arqueo: cargá el motivo.');
                }
                q("UPDATE cash_sessions SET status = 'closed', counted_cents = ?, expected_cents = ?,
                   difference_cents = ?, close_reason = ?, closed_by = ?, closed_at = ? WHERE id = ?",
                    [$counted, $summary['expected_cash_cents'], $difference, trim($_POST['reason'] ?? ''),
                     (int)$user['id'], now_str(), $session['id']]);
                audit((int)$user['tenant_id'], (int)$user['id'], 'cash_closed', 'cash_session', (int)$session['id'],
                    ['difference_cents' => $difference]);
                flash('Caja cerrada. Diferencia: ' . money($difference));
            }
            redirect('/caja?fecha=' . $date);
        } catch (DomainException $ex) {
            flash($ex->getMessage(), 'error');
            redirect('/caja?fecha=' . $date);
        }
    }
    $cash = cash_summary((int)$user['tenant_id'], $date);
    $body = page_title($user['role'] === 'owner' ? 'Caja y gastos' : 'Caja del día',
        $date . ($cash['session'] ? ' · ' . ($cash['session']['status'] === 'closed' ? 'cerrada' : 'abierta') : ' · sin abrir')
        . ($user['role'] === 'owner' ? ' · ingresos, gastos, equipo y arqueo' : ' · gastos y cierre solo dueña'));
    $body .= '<form class="card row" method="get" action="/caja"><input type="date" name="fecha" value="' . e($date)
        . '"><button class="btn" type="submit">Ver día</button></form>';
    if (!$cash['session']) {
        $body .= '<form class="card" method="post" action="/caja?fecha=' . e($date) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="open">'
            . '<label>Apertura / fondo de caja ($)<input name="opening" inputmode="decimal" placeholder="0"></label>'
            . '<p><button class="btn block" type="submit">Abrir caja</button></p></form>';
    }
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . money($cash['opening_cents']) . '</b><span>apertura</span></div>'
        . '<div class="kpi"><b>' . money($cash['income_cents']) . '</b><span>ingresos</span></div>';
    if ($user['role'] === 'owner') {
        $body .= '<div class="kpi"><b>' . money($cash['expense_cents'] + $cash['team_out_cents']) . '</b><span>gastos y equipo</span></div>'
            . '<div class="kpi"><b>' . money($cash['net_cents']) . '</b><span>neto del día</span></div>'
            . '<div class="kpi"><b>' . money($cash['expected_cents']) . '</b><span>debería haber</span></div>';
    }
    $body .= '</div><div class="card"><h2>Ingresos por método</h2><table>';
    foreach ($cash['by_method'] as $method => $amount) {
        $body .= '<tr><td>' . e(method_label($method)) . '</td><td>' . money($amount) . '</td></tr>';
    }
    if (!$cash['by_method']) $body .= '<tr><td class="muted">Sin ingresos todavía.</td><td></td></tr>';
    $body .= '</table>'
        . '<p>Transferencias del día: verificadas <strong>' . money($cash['transfer_proof']['verified']) . '</strong>'
        . ' · pendientes de verificar <strong>' . money($cash['transfer_proof']['pending_verification']) . '</strong>'
        . ' · sin comprobante autorizado <strong>' . money($cash['transfer_proof']['without_proof']) . '</strong></p></div>';
    $pendingProofs = all("SELECT sp.*, c.name AS client_name FROM sale_payments sp
                           JOIN sales s ON s.id = sp.sale_id JOIN clients c ON c.id = s.client_id
                           WHERE sp.tenant_id = ? AND sp.method = 'transfer'
                           AND sp.proof_status IN ('pending_verification','without_proof')
                           AND date(sp.created_at) = ? ORDER BY sp.id DESC",
        [(int)$user['tenant_id'], $date]);
    if ($pendingProofs) {
        $body .= '<h2>Transferencias a revisar</h2>';
        foreach ($pendingProofs as $pp) {
            $body .= '<div class="card appt"><div><strong>' . e($pp['client_name']) . '</strong> · '
                . money((int)$pp['amount_cents'])
                . '<div class="muted">' . e(proof_status_label($pp['proof_status']))
                . ($pp['proof_reason'] ? ' · ' . e($pp['proof_reason']) : '') . '</div></div>'
                . '<a class="btn secondary" href="/venta/' . (int)$pp['sale_id'] . '">Revisar</a></div>';
        }
    }
    if ($user['role'] === 'owner') {
        $body .= '<details><summary>Registrar gasto</summary>'
            . '<form method="post" action="/caja?fecha=' . e($date) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="expense">'
            . '<label>Categoría<input name="category" placeholder="Insumos, alquiler, servicios…"></label>'
            . '<label>Importe ($)<input name="amount" inputmode="decimal" required></label>'
            . '<label>Método<select name="method"><option value="cash">Efectivo</option>'
            . '<option value="transfer">Transferencia</option></select></label>'
            . '<label>Motivo<input name="reason" required></label>'
            . '<p><button class="btn" type="submit">Registrar gasto</button></p></form></details>';
        if ($cash['session'] && $cash['session']['status'] !== 'closed') {
            $body .= '<details><summary>Cerrar caja / arqueo</summary>'
                . '<form method="post" action="/caja?fecha=' . e($date) . '">' . csrf_field()
                . '<input type="hidden" name="action" value="close">'
                . '<p class="muted">Efectivo que debería haber en el cajón: ' . money($cash['expected_cash_cents']) . '. Transferencia y MercadoPago no se cuentan acá.</p>'
                . '<label>Efectivo contado en caja ($)<input name="counted" inputmode="decimal" required></label>'
                . '<label>Motivo si hay diferencia<input name="reason"></label>'
                . '<p><button class="btn danger" type="submit">Cerrar caja</button></p></form></details>';
        }
        if ($cash['session'] && $cash['session']['status'] === 'closed') {
            $body .= '<div class="card">Arqueo: contado ' . money((int)$cash['session']['counted_cents'])
                . ' · esperado ' . money((int)$cash['session']['expected_cents'])
                . ' · diferencia ' . money((int)$cash['session']['difference_cents'])
                . ($cash['session']['close_reason'] ? ' · ' . e($cash['session']['close_reason']) : '') . '</div>';
        }
        $body .= '<h2>Movimientos</h2><div class="card"><table>';
        foreach ($cash['movements'] as $m) {
            $body .= '<tr><td>' . e($m['category'] ?: $m['type']) . '<div class="muted">' . e($m['reason'] ?? '')
                . ' · ' . e(method_label($m['method'])) . '</div></td><td>'
                . ($m['direction'] === 'in' ? '+' : '−') . money((int)$m['amount_cents']) . '</td></tr>';
        }
        if (!$cash['movements']) $body .= '<tr><td class="muted">Sin movimientos.</td><td></td></tr>';
        $body .= '</table></div>';
    } else {
        $body .= '<p class="muted">Recepción opera la caja del día. Gastos y cierre los hace la dueña.</p>';
    }
    layout($user['role'] === 'owner' ? 'Caja y gastos' : 'Caja del día', $body, $user);
}

function settlement_html(array $s, bool $ownerView): string
{
    $ag = $s['agreement'];
    $pct = fn(int $bp): string => rtrim(rtrim(number_format($bp / 100, 2, ',', '.'), '0'), ',') . '%';
    $h = '<p class="muted">Período ' . e($s['from']) . ' a ' . e($s['to'])
        . ' · ' . (int)$s['sales_count'] . ' ventas · cobrado ' . money($s['sales_collected_cents']) . '</p><table>';
    if ($ag && in_array($ag['type'], ['fixed', 'mixed'], true)) {
        $h .= '<tr><td><strong>+ Sueldo fijo prorrateado</strong></td><td><strong>'
            . money($s['fixed_cents']) . '</strong></td></tr>';
        foreach ($s['fixed_segments'] as $seg) {
            $h .= '<tr><td class="muted">' . e($seg['from']) . ' a ' . e($seg['to']) . ': fijo '
                . money((int)($seg['fixed_cents'] ?? 0)) . ' × ' . $seg['worked_days'] . '/'
                . $seg['period_days'] . ' días programados</td><td class="muted">'
                . money($seg['amount_cents']) . '</td></tr>';
        }
    }
    if ($ag && in_array($ag['type'], ['percent', 'mixed'], true)) {
        $serviceBp = $s['sales_detail'] ? (int)$s['sales_detail'][0]['service_percent_bp']
            : (int)($ag['service_percent_bp'] ?? 0);
        $productBp = $s['sales_detail'] ? (int)$s['sales_detail'][0]['product_percent_bp']
            : (int)($ag['product_percent_bp'] ?? 0);
        $h .= '<tr><td><strong>+ Comisión por servicios</strong><div class="muted">'
            . $pct($serviceBp) . ' sobre ' . money($s['service_base_cents'])
            . ' cobrados de servicios (sin propina, con descuento ya aplicado)</div></td><td><strong>'
            . money($s['service_commission_cents']) . '</strong></td></tr>'
            . '<tr><td><strong>+ Comisión por productos</strong><div class="muted">'
            . $pct($productBp) . ' sobre ' . money($s['product_base_cents'])
            . ' cobrados de productos</div></td><td><strong>'
            . money($s['product_commission_cents']) . '</strong></td></tr>';
    }
    if ($s['bonus_cents']) $h .= '<tr><td>+ Bonos</td><td>' . money($s['bonus_cents']) . '</td></tr>';
    if ($s['deduction_cents']) {
        $h .= '<tr><td>− Descuentos</td><td>−' . money(abs($s['deduction_cents'])) . '</td></tr>';
    }
    if ($s['adjustment_cents']) {
        $h .= '<tr><td>' . ($s['adjustment_cents'] >= 0 ? '+' : '−') . ' Ajustes</td><td>'
            . money($s['adjustment_cents']) . '</td></tr>';
    }
    $h .= '<tr><td><strong>= Devengado</strong><div class="muted">Lo ganado en el período, todavía no es plata pagada</div></td>'
        . '<td><strong>' . money($s['accrued_cents']) . '</strong></td></tr>'
        . '<tr><td>− Pagado</td><td>−' . money($s['paid_cents']) . '</td></tr>'
        . '<tr><td>− Adelantos</td><td>−' . money($s['advance_cents']) . '</td></tr>'
        . '<tr><td><strong>= Saldo a pagar</strong></td><td><strong>' . money($s['balance_cents']) . '</strong></td></tr>';
    if ($ag && $ag['type'] === 'rent') {
        $h .= '<tr><td>Alquiler de camilla a cobrar</td><td>' . money($s['rent_due_cents']) . '</td></tr>'
            . '<tr><td>Alquiler pagado</td><td>' . money($s['rent_paid_cents']) . '</td></tr>'
            . '<tr><td><strong>Deuda de alquiler</strong></td><td><strong>' . money($s['rent_balance_cents']) . '</strong></td></tr>';
    }
    $h .= '</table>';
    if ($s['sales_detail']) {
        $h .= '<h3>Venta por venta</h3>';
        foreach ($s['sales_detail'] as $d) {
            $h .= '<p>' . e($d['date']) . ' · <strong>' . e($d['client_name']) . '</strong>'
                . '<br><span class="muted">Cobrado ' . money($d['collected_cents'])
                . ($d['tip_cents'] ? ' (propina ' . money($d['tip_cents']) . ' fuera de comisión)' : '')
                . ' · servicios ' . $pct($d['service_percent_bp']) . ' de '
                . money($d['service_base_cents']) . ' = ' . money($d['service_commission_cents'])
                . ' · productos ' . $pct($d['product_percent_bp']) . ' de '
                . money($d['product_base_cents']) . ' = ' . money($d['product_commission_cents'])
                . '</span><br>Comisión de esta venta: <strong>' . money($d['commission_cents']) . '</strong></p>';
        }
    }
    if ($s['next_pay_date']) $h .= '<p class="muted">Próximo pago: ' . e($s['next_pay_date']) . '</p>';
    if ($s['closed']) $h .= '<p><span class="badge warn">Período cerrado con candado</span></p>';
    return $h;
}

function page_team_money(array $user): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? ORDER BY active DESC, sort, name', [$tenantId]);
    [$from, $to] = period_bounds('monthly');
    $custom = !empty($_GET['desde']) && !empty($_GET['hasta'])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'])
        && $_GET['desde'] <= $_GET['hasta'];
    if ($custom) { $from = $_GET['desde']; $to = $_GET['hasta']; }
    $totalBalance = 0; $totalPaid = 0; $rentDue = 0; $rows = [];
    foreach ($pros as $p) {
        $ag = agreement_at($tenantId, (int)$p['id'], date('Y-m-t')) ?: agreement_at($tenantId, (int)$p['id'], date('Y-m-d'));
        [$pf, $pt] = $custom ? [$from, $to] : ($ag ? period_bounds($ag['period']) : [$from, $to]);
        $s = settlement($tenantId, (int)$p['id'], $pf, $pt, false);
        $rows[] = [$p, $ag, $s, $pf, $pt];
        $totalBalance += max(0, $s['balance_cents']);
        $totalPaid += $s['paid_total_cents'];
        $rentDue += max(0, $s['rent_balance_cents']);
    }
    $body = page_title('Equipo', 'Compromisos arriba. La caja descuenta recién al pagar o adelantar.');
    $body .= '<form class="card row" method="get" action="/equipo"><label>Desde<input type="date" name="desde" value="' . e($from) . '"></label>'
        . '<label>Hasta<input type="date" name="hasta" value="' . e($to) . '"></label><button class="btn" type="submit">Ver período</button></form>';
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . money($totalBalance) . '</b><span>devengado no pagado · tener listo</span></div>'
        . '<div class="kpi"><b>' . money($totalPaid) . '</b><span>pagado en el período</span></div>'
        . '<div class="kpi"><b>' . money($rentDue) . '</b><span>alquiler por cobrar</span></div></div>';
    $body .= '<h2>Próximos pagos</h2>';
    foreach ($rows as [$p, $ag, $s, $pf, $pt]) {
        $body .= '<div class="card appt"><div><strong>' . e($p['name']) . '</strong> · '
            . e($ag ? agreement_type_label($ag['type']) : 'sin acuerdo')
            . '<div class="muted">Saldo ' . money($s['balance_cents'])
            . ($ag && $ag['type'] === 'rent' ? ' · deuda alquiler ' . money($s['rent_balance_cents']) : '')
            . ' · próximo pago ' . e($s['next_pay_date'] ?? '—') . '</div></div>'
            . '<a class="btn secondary" href="/equipo/' . (int)$p['id'] . '?desde=' . e($pf) . '&hasta=' . e($pt) . '">Ver</a></div>';
    }
    layout('Equipo', $body, $user);
}

function page_team_member(array $user, int $professionalId): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    $pro = one('SELECT * FROM professionals WHERE id = ? AND tenant_id = ?', [$professionalId, $tenantId]);
    if (!$pro) forbid();
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'agreement') {
                save_agreement($user, $professionalId, [
                    'type' => $_POST['type'] ?? 'percent',
                    'service_percent_bp' => (int)round((float)str_replace(',', '.', $_POST['service_percent'] ?? '0') * 100),
                    'product_percent_bp' => (int)round((float)str_replace(',', '.', $_POST['product_percent'] ?? '0') * 100),
                    'fixed_cents' => parse_money_cents($_POST['fixed'] ?? ''),
                    'rent_cents' => parse_money_cents($_POST['rent'] ?? ''),
                    'period' => $_POST['period'] ?? 'monthly',
                    'pay_day' => (int)($_POST['pay_day'] ?? 1),
                    'valid_from' => $_POST['valid_from'] ?? date('Y-m-d'),
                    'supplies_by' => $_POST['supplies_by'] ?? 'salon',
                ]);
                flash('Acuerdo guardado con nueva vigencia. Lo ya cobrado no se toca.');
            } elseif (in_array($action, ['payment', 'advance', 'rent_payment'], true)) {
                register_team_payment($user, $professionalId, $action,
                    parse_money_cents($_POST['amount'] ?? ''),
                    in_array($_POST['method'] ?? '', ['cash', 'transfer'], true) ? $_POST['method'] : 'cash',
                    $_POST['paid_date'] ?? date('Y-m-d'), trim($_POST['reason'] ?? ''),
                    $_POST['idem'] ?? bin2hex(random_bytes(8)));
                flash('Registrado. La caja se movió recién ahora.');
            } elseif (in_array($action, ['bonus', 'deduction', 'adjustment'], true)) {
                $amount = parse_money_cents($_POST['amount'] ?? '');
                if ($action === 'deduction') $amount = -abs($amount);
                $date = $_POST['entry_date'] ?? date('Y-m-d');
                add_ledger($tenantId, $professionalId, $date, $action, $amount,
                    agreement_at($tenantId, $professionalId, $date)['id'] ?? null, null, null,
                    trim($_POST['reason'] ?? ''), 'ledger-' . bin2hex(random_bytes(8)), (int)$user['id']);
                flash('Movimiento registrado.');
            } elseif ($action === 'attendance') {
                $date = $_POST['work_date'] ?? date('Y-m-d');
                $status = in_array($_POST['status'] ?? '', ['present', 'absent', 'leave'], true) ? $_POST['status'] : 'present';
                $exists = one('SELECT id FROM attendance WHERE tenant_id = ? AND professional_id = ? AND work_date = ?',
                    [$tenantId, $professionalId, $date]);
                if ($exists) {
                    q('UPDATE attendance SET status = ?, note = ? WHERE id = ?',
                        [$status, trim($_POST['note'] ?? ''), $exists['id']]);
                } else {
                    q('INSERT INTO attendance (tenant_id,professional_id,work_date,status,note,created_by,created_at)
                       VALUES (?,?,?,?,?,?,?)',
                        [$tenantId, $professionalId, $date, $status, trim($_POST['note'] ?? ''), (int)$user['id'], now_str()]);
                }
                flash('Asistencia registrada.');
            } elseif ($action === 'close_period') {
                close_payroll_period($user, $professionalId, $_POST['period_start'], $_POST['period_end']);
                flash('Período cerrado con candado. Correcciones: ajuste nuevo en el siguiente.');
            }
            redirect('/equipo/' . $professionalId);
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        }
    }
    $ag = agreement_at($tenantId, $professionalId, date('Y-m-t')) ?: agreement_at($tenantId, $professionalId, date('Y-m-d'));
    [$from, $to] = $ag ? period_bounds($ag['period']) : period_bounds('monthly');
    if (!empty($_GET['desde']) && !empty($_GET['hasta'])) { $from = $_GET['desde']; $to = $_GET['hasta']; }
    $s = settlement($tenantId, $professionalId, $from, $to);
    $body = page_title($pro['name'], ($ag ? agreement_type_label($ag['type']) : 'Sin acuerdo')
        . ' · período ' . $from . ' a ' . $to);
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $body .= '<div class="card"><h2>Liquidación</h2>' . settlement_html($s, true) . '</div>';

    $body .= '<details><summary>Acuerdo / forma de pago</summary>'
        . '<form method="post" action="/equipo/' . $professionalId . '">' . csrf_field()
        . '<input type="hidden" name="action" value="agreement">'
        . '<label>Forma<select name="type">'
        . '<option value="percent">Porcentaje</option><option value="fixed">Sueldo fijo</option>'
        . '<option value="mixed">Mixto fijo + porcentaje</option><option value="rent">Alquiler de camilla</option></select></label>'
        . '<div class="row"><label>% servicios<input name="service_percent" inputmode="decimal" value="'
        . ($ag ? $ag['service_percent_bp'] / 100 : 40) . '"></label>'
        . '<label>% productos<input name="product_percent" inputmode="decimal" value="'
        . ($ag ? $ag['product_percent_bp'] / 100 : 10) . '"></label></div>'
        . '<div class="row"><label>Sueldo fijo ($)<input name="fixed" inputmode="decimal" value="'
        . money_input_value((int)($ag['fixed_cents'] ?? 0)) . '"></label>'
        . '<label>Alquiler camilla ($)<input name="rent" inputmode="decimal" value="'
        . money_input_value((int)($ag['rent_cents'] ?? 0)) . '"></label></div>'
        . '<div class="row"><label>Período<select name="period"><option value="weekly">Semanal</option>'
        . '<option value="biweekly">Quincenal</option><option value="monthly" selected>Mensual</option></select></label>'
        . '<label>Día de pago<input type="number" name="pay_day" min="1" max="28" value="' . (int)($ag['pay_day'] ?? 1) . '"></label></div>'
        . '<label>Vigencia desde<input type="date" name="valid_from" value="' . date('Y-m-d') . '"></label>'
        . '<label>Insumos los pone<select name="supplies_by"><option value="salon">El estudio</option>'
        . '<option value="employee">La empleada</option></select></label>'
        . '<p class="muted">Si cambia a mitad de período, la liquidación se parte en dos tramos.</p>'
        . '<p><button class="btn" type="submit">Guardar acuerdo</button></p></form></details>';

    foreach (['payment' => 'Registrar pago', 'advance' => 'Registrar adelanto', 'rent_payment' => 'Registrar pago de alquiler'] as $type => $label) {
        $body .= '<details><summary>' . $label . '</summary>'
            . '<form method="post" action="/equipo/' . $professionalId . '">' . csrf_field()
            . '<input type="hidden" name="action" value="' . $type . '">'
            . '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(8)) . '">'
            . '<label>Importe ($)<input name="amount" inputmode="decimal" required></label>'
            . '<label>Fecha<input type="date" name="paid_date" value="' . date('Y-m-d') . '"></label>'
            . '<label>Método<select name="method"><option value="cash">Efectivo</option>'
            . '<option value="transfer">Transferencia</option></select></label>'
            . '<label>Motivo<input name="reason"></label>'
            . '<p><button class="btn" type="submit">' . $label . '</button></p></form></details>';
    }
    foreach (['bonus' => 'Bono', 'deduction' => 'Descuento', 'adjustment' => 'Ajuste'] as $type => $label) {
        $body .= '<details><summary>' . $label . '</summary>'
            . '<form method="post" action="/equipo/' . $professionalId . '">' . csrf_field()
            . '<input type="hidden" name="action" value="' . $type . '">'
            . '<label>Importe ($)<input name="amount" inputmode="decimal" required></label>'
            . '<label>Fecha<input type="date" name="entry_date" value="' . date('Y-m-d') . '"></label>'
            . '<label>Motivo<input name="reason"></label>'
            . '<p><button class="btn" type="submit">Registrar ' . mb_strtolower($label) . '</button></p></form></details>';
    }
    $body .= '<details><summary>Asistencia / ausencia</summary>'
        . '<form method="post" action="/equipo/' . $professionalId . '">' . csrf_field()
        . '<input type="hidden" name="action" value="attendance">'
        . '<label>Fecha<input type="date" name="work_date" value="' . date('Y-m-d') . '"></label>'
        . '<label>Estado<select name="status"><option value="present">Presente</option>'
        . '<option value="absent">Ausente</option><option value="leave">Licencia</option></select></label>'
        . '<label>Nota<input name="note"></label>'
        . '<p><button class="btn" type="submit">Guardar asistencia</button></p></form></details>';
    if (!$s['closed']) {
        $body .= '<details><summary>Cerrar período con candado</summary>'
            . '<form method="post" action="/equipo/' . $professionalId . '">' . csrf_field()
            . '<input type="hidden" name="action" value="close_period">'
            . '<input type="hidden" name="period_start" value="' . e($from) . '">'
            . '<input type="hidden" name="period_end" value="' . e($to) . '">'
            . '<p class="muted">Período ' . e($from) . ' a ' . e($to) . '. Después solo ajustes nuevos.</p>'
            . '<p><button class="btn danger" type="submit">Cerrar período</button></p></form></details>';
    }
    if ($s['payments']) {
        $body .= '<div class="card"><h2>Historial de pagos</h2><table>';
        foreach ($s['payments'] as $p) {
            $body .= '<tr><td>' . e($p['paid_date']) . ' · ' . e(match ($p['type']) {
                'advance' => 'Adelanto', 'rent_payment' => 'Alquiler', default => 'Pago',
            }) . ' · ' . e(method_label($p['method'])) . '</td><td>' . money((int)$p['amount_cents']) . '</td></tr>';
        }
        $body .= '</table></div>';
    }
    layout('Equipo · ' . $pro['name'], $body, $user);
}

function page_my_pay(array $user): void
{
    require_role($user, ['employee']);
    $pid = (int)($user['professional_id'] ?? 0);
    $ag = agreement_at((int)$user['tenant_id'], $pid, date('Y-m-t')) ?: agreement_at((int)$user['tenant_id'], $pid, date('Y-m-d'));
    [$from, $to] = $ag ? period_bounds($ag['period']) : period_bounds('monthly');
    $s = settlement((int)$user['tenant_id'], $pid, $from, $to);
    $body = page_title('Mi pago', ($ag ? agreement_type_label($ag['type']) : 'Sin acuerdo cargado')
        . ' · período ' . $from . ' a ' . $to);
    $body .= notifications_html($user);
    $body .= '<div class="card">' . settlement_html($s, false) . '</div>';
    if ($s['ledger']) {
        $body .= '<div class="card"><h2>Detalle</h2><table>';
        foreach ($s['ledger'] as $l) {
            $body .= '<tr><td>' . e($l['entry_date']) . ' · ' . e($l['description'] ?? $l['type'])
                . '</td><td>' . money((int)$l['amount_cents']) . '</td></tr>';
        }
        $body .= '</table></div>';
    }
    if ($s['payments']) {
        $body .= '<div class="card"><h2>Pagos recibidos</h2><table>';
        foreach ($s['payments'] as $p) {
            $body .= '<tr><td>' . e($p['paid_date']) . ' · ' . e(method_label($p['method']))
                . '</td><td>' . money((int)$p['amount_cents']) . '</td></tr>';
        }
        $body .= '</table></div>';
    }
    layout('Mi pago', $body, $user);
}

function page_report(array $user): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    $range = in_array($_GET['rango'] ?? 'semana', ['mes','anterior','custom'], true) ? $_GET['rango'] : 'semana';
    [$from, $to] = $range === 'mes' ? period_bounds('monthly') : period_bounds('weekly');
    if ($range === 'anterior') { $from = date('Y-m-01', strtotime('first day of last month')); $to = date('Y-m-t', strtotime('last month')); }
    if ($range === 'custom' && !empty($_GET['desde']) && !empty($_GET['hasta'])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'])
        && $_GET['desde'] <= $_GET['hasta']) { $from = $_GET['desde']; $to = $_GET['hasta']; }
    $sales = one("SELECT COALESCE(SUM(subtotal_cents - discount_cents),0) AS base,
                         COALESCE(SUM(collected_cents),0) AS collected, COUNT(*) AS c
                  FROM sales WHERE tenant_id = ? AND status IN ('closed','partial')
                  AND date(created_at) BETWEEN ? AND ?", [$tenantId, $from, $to]);
    $appts = one("SELECT COUNT(*) AS total,
                         SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) AS no_shows,
                         SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed
                  FROM appointments WHERE tenant_id = ? AND date(starts_at) BETWEEN ? AND ?
                  AND status <> 'cancelled'", [$tenantId, $from, $to]);
    $rebook = one("SELECT COUNT(DISTINCT a.client_id) AS c FROM appointments a
                   WHERE a.tenant_id = ? AND a.status = 'completed' AND date(a.starts_at) BETWEEN ? AND ?
                   AND EXISTS (SELECT 1 FROM appointments b WHERE b.tenant_id = a.tenant_id
                               AND b.client_id = a.client_id AND b.starts_at > a.starts_at
                               AND b.status IN ('pending_deposit','confirmed'))",
        [$tenantId, $from, $to]);
    $completed = (int)($appts['completed'] ?? 0);
    $body = page_title('Reporte', 'Lo justo para decidir, sin panel lleno de datos.');
    $body .= '<p><a class="btn' . ($range === 'semana' ? '' : ' secondary') . '" href="/reporte?rango=semana">Semana</a> '
        . '<a class="btn' . ($range === 'mes' ? '' : ' secondary') . '" href="/reporte?rango=mes">Mes</a> '
        . '<a class="btn' . ($range === 'anterior' ? '' : ' secondary') . '" href="/reporte?rango=anterior">Mes anterior</a></p>'
        . '<form class="card row" method="get" action="/reporte"><input type="hidden" name="rango" value="custom">'
        . '<label>Desde<input type="date" name="desde" value="' . e($from) . '"></label>'
        . '<label>Hasta<input type="date" name="hasta" value="' . e($to) . '"></label><button class="btn" type="submit">Ver</button></form>';
    $ticket = (int)$sales['c'] > 0 ? intdiv((int)$sales['base'], (int)$sales['c']) : 0;
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . money((int)$sales['collected']) . '</b><span>ventas cobradas</span></div>'
        . '<div class="kpi"><b>' . (int)($appts['no_shows'] ?? 0) . '</b><span>ausencias sin aviso</span></div>'
        . '<div class="kpi"><b>' . ($completed ? round(100 * (int)$rebook['c'] / $completed) : 0) . '%</b><span>se fue con próximo turno</span></div>'
        . '<div class="kpi"><b>' . money($ticket) . '</b><span>ticket promedio</span></div></div>';
    $body .= '<h2>Margen por empleada</h2><div class="card"><table>';
    foreach (all('SELECT * FROM professionals WHERE tenant_id = ? ORDER BY active DESC, sort, name', [$tenantId]) as $p) {
        $s = settlement($tenantId, (int)$p['id'], $from, $to, false);
        $margin = $s['sales_base_cents'] - $s['accrued_cents'] + $s['rent_due_cents'];
        $body .= '<tr><td>' . e($p['name']) . '<div class="muted">ventas ' . money($s['sales_base_cents'])
            . ' · costo equipo ' . money($s['accrued_cents']) . '</div></td><td>' . money($margin) . '</td></tr>';
    }
    $body .= '</table></div>';
    layout('Reporte', $body, $user);
}
