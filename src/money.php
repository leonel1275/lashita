<?php
declare(strict_types=1);

// Rebanada 2: caja, equipo y pagos. Todo el dinero en centavos enteros.
// Reglas madre:
// - Venta cerrada no se edita: se anula con motivo y reversas.
// - La seña se aplica una sola vez (pago método deposit, clave idempotente).
// - Propina nunca entra en comisión. Comisión sobre lo efectivamente cobrado
//   (seña incluida, descuento aplicado), congelada por pago aprobado.
// - Devengado no descuenta caja: la caja se mueve al pagar/adelantar/gastar.
// - Confirmaciones repetidas (link/webhook futuro) no duplican nada.

function parse_money_cents(string $raw): int
{
    $raw = trim(str_replace(['$', ' '], '', $raw));
    if ($raw === '') return 0;
    if (str_contains($raw, ',') && str_contains($raw, '.')) {
        $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
    } elseif (str_contains($raw, ',')) {
        $raw = str_replace(',', '.', $raw);
    }
    if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $raw)) {
        throw new DomainException('Importe inválido: ' . $raw);
    }
    $neg = str_starts_with($raw, '-');
    $raw = ltrim($raw, '-');
    [$pesos, $cents] = array_pad(explode('.', $raw), 2, '0');
    $value = (int)$pesos * 100 + (int)str_pad($cents, 2, '0');
    return $neg ? -$value : $value;
}

function money_input_value(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

function tx(callable $fn): mixed
{
    static $depth = 0;
    if ($depth > 0) return $fn(); // transacción anidada: manda la externa
    $pdo = db();
    $mysql = is_mysql();
    if ($mysql) $pdo->beginTransaction(); else $pdo->exec('BEGIN IMMEDIATE');
    $depth++;
    try {
        $result = $fn();
        if ($mysql) $pdo->commit(); else $pdo->exec('COMMIT');
        $depth--;
        return $result;
    } catch (Throwable $ex) {
        $depth--;
        if ($mysql) { if ($pdo->inTransaction()) $pdo->rollBack(); }
        else { try { $pdo->exec('ROLLBACK'); } catch (Throwable) {} }
        throw $ex;
    }
}

function lock_row(string $sql, array $params): ?array
{
    if (is_mysql()) $sql .= ' FOR UPDATE';
    return one($sql, $params);
}

function agreement_at(int $tenantId, int $professionalId, string $date): ?array
{
    return one('SELECT * FROM agreements WHERE tenant_id = ? AND professional_id = ?
                AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
                ORDER BY valid_from DESC, id DESC LIMIT 1',
        [$tenantId, $professionalId, $date, $date]);
}

function agreements_between(int $tenantId, int $professionalId, string $from, string $to): array
{
    return all('SELECT * FROM agreements WHERE tenant_id = ? AND professional_id = ?
                AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
                ORDER BY valid_from, id',
        [$tenantId, $professionalId, $to, $from]);
}

function agreement_type_label(string $type): string
{
    return match ($type) {
        'percent' => 'Porcentaje', 'fixed' => 'Sueldo fijo',
        'mixed' => 'Mixto fijo + porcentaje', 'rent' => 'Alquiler de camilla',
        default => $type,
    };
}

function period_bounds(string $period, ?string $ref = null): array
{
    $ref = $ref ?: date('Y-m-d');
    $t = strtotime($ref);
    return match ($period) {
        'weekly' => [date('Y-m-d', strtotime('monday this week', $t)),
                     date('Y-m-d', strtotime('sunday this week', $t))],
        'biweekly' => (int)date('d', $t) <= 15
            ? [date('Y-m-01', $t), date('Y-m-15', $t)]
            : [date('Y-m-16', $t), date('Y-m-t', $t)],
        default => [date('Y-m-01', $t), date('Y-m-t', $t)],
    };
}

function next_pay_date(array $agreement, ?string $ref = null): string
{
    $ref = $ref ?: date('Y-m-d');
    [, $end] = period_bounds($agreement['period'], $ref);
    $payDay = max(1, min(28, (int)$agreement['pay_day']));
    if ($agreement['period'] === 'weekly') {
        return date('Y-m-d', strtotime($end . ' +1 day'));
    }
    $candidate = date('Y-m-', strtotime($end)) . str_pad((string)$payDay, 2, '0', STR_PAD_LEFT);
    if ($candidate <= $end) $candidate = date('Y-m-d', strtotime($candidate . ' +1 month'));
    return $candidate;
}

function scheduled_days(int $tenantId, int $professionalId, string $from, string $to): int
{
    $weekdays = array_map(fn($r) => (int)$r['weekday'],
        all('SELECT weekday FROM professional_hours WHERE tenant_id = ? AND professional_id = ?',
            [$tenantId, $professionalId]));
    if (!$weekdays) $weekdays = [1, 2, 3, 4, 5, 6];
    $count = 0;
    for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
        if (in_array((int)date('w', $d), $weekdays, true)) $count++;
    }
    return $count;
}

function absent_days(int $tenantId, int $professionalId, string $from, string $to): int
{
    $r = one("SELECT COUNT(*) AS c FROM attendance WHERE tenant_id = ? AND professional_id = ?
              AND work_date BETWEEN ? AND ? AND status IN ('absent','leave')",
        [$tenantId, $professionalId, $from, $to]);
    return (int)($r['c'] ?? 0);
}

// Fijo devengado en un rango, partido por tramos de acuerdo y prorrateado
// por días programados (alta a mitad de período paga la parte trabajada).
function fixed_accrued(int $tenantId, int $professionalId, string $from, string $to): array
{
    $total = 0; $segments = [];
    foreach (agreements_between($tenantId, $professionalId, $from, $to) as $ag) {
        if (!in_array($ag['type'], ['fixed', 'mixed'], true) || (int)$ag['fixed_cents'] <= 0) continue;
        $segFrom = max($from, $ag['valid_from']);
        $segTo = min($to, $ag['valid_to'] ?: $to);
        // Partir por cada período del acuerdo: prorratear cada tramo contra
        // su período completo, sin escalar dos veces.
        for ($cursor = $segFrom; $cursor <= $segTo;) {
            [$pFrom, $pTo] = period_bounds($ag['period'], $cursor);
            $chunkFrom = max($cursor, $pFrom);
            $chunkTo = min($segTo, $pTo);
            $denominator = max(1, scheduled_days($tenantId, $professionalId, $pFrom, $pTo));
            $worked = max(0, scheduled_days($tenantId, $professionalId, $chunkFrom, $chunkTo)
                - absent_days($tenantId, $professionalId, $chunkFrom, $chunkTo));
            $amount = (int)round((int)$ag['fixed_cents'] * $worked / $denominator);
            $total += $amount;
            $segments[] = ['agreement_id' => (int)$ag['id'], 'from' => $chunkFrom, 'to' => $chunkTo,
                           'worked_days' => $worked, 'period_days' => $denominator, 'amount_cents' => $amount,
                           'fixed_cents' => (int)$ag['fixed_cents'], 'period' => $ag['period']];
            $cursor = date('Y-m-d', strtotime($chunkTo . ' +1 day'));
        }
    }
    return ['amount_cents' => $total, 'segments' => $segments];
}

function rent_due(int $tenantId, int $professionalId, string $from, string $to): int
{
    $total = 0;
    foreach (agreements_between($tenantId, $professionalId, $from, $to) as $ag) {
        if ($ag['type'] !== 'rent' || (int)$ag['rent_cents'] <= 0) continue;
        $segFrom = max($from, $ag['valid_from']);
        $segTo = min($to, $ag['valid_to'] ?: $to);
        for ($cursor = $segFrom; $cursor <= $segTo;) {
            [$pFrom, $pTo] = period_bounds($ag['period'], $cursor);
            $chunkFrom = max($cursor, $pFrom);
            $chunkTo = min($segTo, $pTo);
            $denominator = max(1, scheduled_days($tenantId, $professionalId, $pFrom, $pTo));
            $days = scheduled_days($tenantId, $professionalId, $chunkFrom, $chunkTo);
            $total += (int)round((int)$ag['rent_cents'] * $days / $denominator);
            $cursor = date('Y-m-d', strtotime($chunkTo . ' +1 day'));
        }
    }
    return $total;
}

function period_is_closed(int $tenantId, int $professionalId, string $date): bool
{
    $r = one("SELECT COUNT(*) AS c FROM payroll_periods WHERE tenant_id = ? AND professional_id = ?
              AND status = 'closed' AND period_start <= ? AND period_end >= ?",
        [$tenantId, $professionalId, $date, $date]);
    return (int)($r['c'] ?? 0) > 0;
}

function add_ledger(int $tenantId, int $professionalId, string $date, string $type, int $amount,
                    ?int $agreementId = null, ?int $saleId = null, ?int $salePaymentId = null,
                    string $description = '', ?string $idem = null, ?int $createdBy = null,
                    array $breakdown = []): ?int
{
    if ($amount === 0) return null;
    if ($idem) {
        $exists = one('SELECT id FROM ledger_entries WHERE idempotency_key = ?', [$idem]);
        if ($exists) return (int)$exists['id'];
    }
    if (period_is_closed($tenantId, $professionalId, $date)
        && !in_array($type, ['adjustment', 'commission_reversal'], true)) {
        throw new DomainException('Período cerrado con candado: cargá un ajuste en el período siguiente.');
    }
    q('INSERT INTO ledger_entries (tenant_id,professional_id,agreement_id,entry_date,type,amount_cents,
       sale_id,sale_payment_id,description,service_base_cents,product_base_cents,
       service_commission_cents,product_commission_cents,service_percent_bp,product_percent_bp,
       idempotency_key,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $professionalId, $agreementId, $date, $type, $amount, $saleId, $salePaymentId,
         $description, (int)($breakdown['service_base_cents'] ?? 0),
         (int)($breakdown['product_base_cents'] ?? 0),
         (int)($breakdown['service_commission_cents'] ?? 0),
         (int)($breakdown['product_commission_cents'] ?? 0),
         (int)($breakdown['service_percent_bp'] ?? 0),
         (int)($breakdown['product_percent_bp'] ?? 0),
         $idem, $createdBy, now_str()]);
    return last_id();
}

// Liquidación de una profesional en un rango: devengado / pagado / saldo.
function settlement(int $tenantId, int $professionalId, string $from, string $to, bool $withDetail = true): array
{
    $agreement = agreement_at($tenantId, $professionalId, $to)
        ?: agreement_at($tenantId, $professionalId, $from);
    $ledger = all('SELECT * FROM ledger_entries WHERE tenant_id = ? AND professional_id = ?
                   AND entry_date BETWEEN ? AND ? ORDER BY entry_date, id',
        [$tenantId, $professionalId, $from, $to]);
    $commission = 0; $bonuses = 0; $deductions = 0; $adjustments = 0;
    $serviceCommission = 0; $productCommission = 0;
    foreach ($ledger as $l) {
        if (in_array($l['type'], ['commission', 'commission_reversal'], true)) {
            $serviceCommission += (int)($l['service_commission_cents'] ?? 0);
            $productCommission += (int)($l['product_commission_cents'] ?? 0);
        }
        match ($l['type']) {
            'commission', 'commission_reversal' => $commission += (int)$l['amount_cents'],
            'bonus' => $bonuses += (int)$l['amount_cents'],
            'deduction' => $deductions += (int)$l['amount_cents'],
            default => $adjustments += (int)$l['amount_cents'],
        };
    }
    $fixed = fixed_accrued($tenantId, $professionalId, $from, $to);
    $rent = rent_due($tenantId, $professionalId, $from, $to);
    $payments = all('SELECT * FROM team_payments WHERE tenant_id = ? AND professional_id = ?
                     AND paid_date BETWEEN ? AND ? ORDER BY paid_date, id',
        [$tenantId, $professionalId, $from, $to]);
    $paid = 0; $advances = 0; $rentPaid = 0;
    foreach ($payments as $p) {
        match ($p['type']) {
            'advance' => $advances += (int)$p['amount_cents'],
            'rent_payment' => $rentPaid += (int)$p['amount_cents'],
            default => $paid += (int)$p['amount_cents'],
        };
    }
    $sales = one("SELECT COALESCE(SUM(s.subtotal_cents - s.discount_cents),0) AS base,
                         COALESCE(SUM(s.collected_cents),0) AS collected, COUNT(*) AS c
                  FROM sales s WHERE s.tenant_id = ? AND s.professional_id = ?
                  AND s.status IN ('closed','partial') AND date(s.created_at) BETWEEN ? AND ?",
        [$tenantId, $professionalId, $from, $to]);
    // Detalle por venta para explicar el % sin mezclarlo con el fijo.
    $salesDetail = [];
    foreach (($withDetail ? all("SELECT s.*, c.name AS client_name FROM sales s
                   JOIN clients c ON c.id = s.client_id
                   WHERE s.tenant_id = ? AND s.professional_id = ?
                   AND s.status IN ('closed','partial') AND date(s.created_at) BETWEEN ? AND ?
                   ORDER BY s.created_at, s.id", [$tenantId, $professionalId, $from, $to]) : []) as $saleRow) {
        $due = commission_due_for_sale($saleRow);
        $salesDetail[] = [
            'sale_id' => (int)$saleRow['id'], 'client_name' => $saleRow['client_name'],
            'date' => substr($saleRow['created_at'], 0, 10),
            'collected_cents' => (int)$saleRow['collected_cents'],
            'tip_cents' => (int)$saleRow['tip_cents'],
            'service_base_cents' => (int)($due['service_base_cents'] ?? 0),
            'product_base_cents' => (int)($due['product_base_cents'] ?? 0),
            'service_percent_bp' => (int)($due['service_percent_bp'] ?? 0),
            'product_percent_bp' => (int)($due['product_percent_bp'] ?? 0),
            'service_commission_cents' => (int)($due['service_commission_cents'] ?? 0),
            'product_commission_cents' => (int)($due['product_commission_cents'] ?? 0),
            'commission_cents' => (int)$due['amount_cents'],
        ];
    }
    // Entradas anteriores al desglose: se reconstruye la proporción desde las ventas.
    if ($commission !== 0 && $serviceCommission === 0 && $productCommission === 0 && $salesDetail) {
        $serviceCommission = array_sum(array_column($salesDetail, 'service_commission_cents'));
        $productCommission = $commission - $serviceCommission;
    }
    $accrued = $commission + $fixed['amount_cents'] + $bonuses + $deductions + $adjustments;
    $paidTotal = $paid + $advances;
    return [
        'agreement' => $agreement, 'from' => $from, 'to' => $to,
        'sales_base_cents' => (int)$sales['base'], 'sales_collected_cents' => (int)$sales['collected'],
        'sales_count' => (int)$sales['c'],
        'commission_cents' => $commission,
        'service_commission_cents' => $serviceCommission,
        'product_commission_cents' => $productCommission,
        'service_base_cents' => array_sum(array_column($salesDetail, 'service_base_cents')),
        'product_base_cents' => array_sum(array_column($salesDetail, 'product_base_cents')),
        'sales_detail' => $salesDetail,
        'fixed_cents' => $fixed['amount_cents'],
        'fixed_segments' => $fixed['segments'], 'bonus_cents' => $bonuses,
        'deduction_cents' => $deductions, 'adjustment_cents' => $adjustments,
        'accrued_cents' => $accrued, 'paid_cents' => $paid, 'advance_cents' => $advances,
        'paid_total_cents' => $paidTotal, 'balance_cents' => $accrued - $paidTotal,
        'rent_due_cents' => $rent, 'rent_paid_cents' => $rentPaid,
        'rent_balance_cents' => $rent - $rentPaid,
        'next_pay_date' => $agreement ? next_pay_date($agreement, $to) : null,
        'ledger' => $ledger, 'payments' => $payments,
        'closed' => (bool)one("SELECT id FROM payroll_periods WHERE tenant_id = ? AND professional_id = ?
                                AND period_start = ? AND period_end = ? AND status = 'closed'",
            [$tenantId, $professionalId, $from, $to]),
    ];
}

function cash_session_for(int $tenantId, string $date, bool $create = false, ?int $userId = null, int $opening = 0): ?array
{
    $s = one('SELECT * FROM cash_sessions WHERE tenant_id = ? AND business_date = ?', [$tenantId, $date]);
    if ($s || !$create) return $s;
    $branch = one('SELECT id FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tenantId]);
    q('INSERT INTO cash_sessions (tenant_id,branch_id,business_date,opening_cents,status,opened_by,opened_at)
       VALUES (?,?,?,?,?,?,?)',
        [$tenantId, $branch['id'] ?? null, $date, $opening, 'open', $userId, now_str()]);
    return one('SELECT * FROM cash_sessions WHERE id = ?', [last_id()]);
}

function cash_summary(int $tenantId, string $date): array
{
    $session = cash_session_for($tenantId, $date);
    $movements = all('SELECT * FROM cash_movements WHERE tenant_id = ? AND business_date = ? ORDER BY id',
        [$tenantId, $date]);
    $byMethod = []; $byMethodOut = []; $income = 0; $expenses = 0; $teamOut = 0; $rentIn = 0;
    foreach ($movements as $m) {
        $amount = (int)$m['amount_cents'];
        if ($m['direction'] === 'in') {
            $income += $amount;
            $byMethod[$m['method']] = ($byMethod[$m['method']] ?? 0) + $amount;
            if ($m['type'] === 'rent_payment') $rentIn += $amount;
        } else {
            if ($m['type'] !== 'void_reversal') {
                $byMethodOut[$m['method']] = ($byMethodOut[$m['method']] ?? 0) + $amount;
            }
            if ($m['type'] === 'void_reversal') {
                $income -= $amount;
                $byMethod[$m['method']] = ($byMethod[$m['method']] ?? 0) - $amount;
            } elseif (in_array($m['type'], ['team_payment', 'advance'], true)) $teamOut += $amount;
            else $expenses += $amount;
        }
    }
    $proof = ['pending_verification' => 0, 'verified' => 0, 'without_proof' => 0];
    foreach (all("SELECT sp.proof_status, COALESCE(SUM(cm.amount_cents),0) AS total
                   FROM cash_movements cm JOIN sale_payments sp ON sp.id = cm.sale_payment_id
                   WHERE cm.tenant_id = ? AND cm.business_date = ? AND cm.direction = 'in'
                   AND cm.method = 'transfer' GROUP BY sp.proof_status", [$tenantId, $date]) as $r) {
        if (isset($proof[$r['proof_status']])) $proof[$r['proof_status']] = (int)$r['total'];
    }
    $opening = $session ? (int)$session['opening_cents'] : 0;
    return [
        'transfer_proof' => $proof,
        'session' => $session, 'movements' => $movements, 'by_method' => $byMethod, 'by_method_out' => $byMethodOut,
        'opening_cents' => $opening, 'income_cents' => $income,
        'expense_cents' => $expenses, 'team_out_cents' => $teamOut, 'rent_in_cents' => $rentIn,
        'net_cents' => $income - $expenses - $teamOut,
        'expected_cents' => $opening + $income - $expenses - $teamOut,
        // Arqueo físico: solo efectivo. Transferencia/MP/crédito no están en el cajón.
        'expected_cash_cents' => $opening + ($byMethod['cash'] ?? 0) - ($byMethodOut['cash'] ?? 0),
    ];
}

function add_cash_movement(int $tenantId, string $date, string $direction, string $type, string $method,
                           int $amount, string $category = '', string $reason = '',
                           ?int $salePaymentId = null, ?int $teamPaymentId = null,
                           ?string $idem = null, ?int $createdBy = null): ?int
{
    if ($amount === 0) return null;
    if ($idem) {
        $exists = one('SELECT id FROM cash_movements WHERE idempotency_key = ?', [$idem]);
        if ($exists) return (int)$exists['id'];
    }
    if ($salePaymentId) {
        $exists = one('SELECT id FROM cash_movements WHERE sale_payment_id = ?', [$salePaymentId]);
        if ($exists) return (int)$exists['id'];
    }
    if ($teamPaymentId) {
        $exists = one('SELECT id FROM cash_movements WHERE team_payment_id = ?', [$teamPaymentId]);
        if ($exists) return (int)$exists['id'];
    }
    $session = cash_session_for($tenantId, $date, true, $createdBy);
    if ($session && $session['status'] === 'closed' && $date === date('Y-m-d')) {
        // Caja cerrada hoy: el movimiento va a hoy igual pero queda auditado;
        // el cierre se rehace con diferencia. No perder plata por un candado.
        audit($tenantId, $createdBy, 'cash_movement_after_close', 'cash_session', (int)$session['id']);
    }
    q('INSERT INTO cash_movements (tenant_id,cash_session_id,business_date,direction,type,method,amount_cents,
       category,reason,sale_payment_id,team_payment_id,idempotency_key,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $session['id'] ?? null, $date, $direction, $type, $method, abs($amount),
         $category, $reason, $salePaymentId, $teamPaymentId, $idem, $createdBy, now_str()]);
    return last_id();
}

function notify(int $tenantId, ?int $userId, ?string $role, ?int $professionalId,
                string $type, string $title, string $body = '', ?int $saleId = null, ?int $apptId = null): void
{
    q('INSERT INTO notifications (tenant_id,user_id,role,professional_id,type,title,body,sale_id,appointment_id,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $userId, $role, $professionalId, $type, $title, $body, $saleId, $apptId, now_str()]);
}

function notifications_for(array $user): array
{
    return all('SELECT * FROM notifications WHERE tenant_id = ? AND read_at IS NULL
                AND (user_id = ? OR role = ? OR professional_id = ?)
                ORDER BY id DESC LIMIT 10',
        [(int)$user['tenant_id'], (int)$user['id'], $user['role'], (int)($user['professional_id'] ?? 0)]);
}

function sale_by_id(int $tenantId, int $saleId): ?array
{
    return one('SELECT s.*, c.name AS client_name, c.phone AS client_phone, p.name AS professional_name
                FROM sales s JOIN clients c ON c.id = s.client_id
                JOIN professionals p ON p.id = s.professional_id
                WHERE s.id = ? AND s.tenant_id = ?', [$saleId, $tenantId]);
}

function sale_for_appointment(int $tenantId, int $apptId): ?array
{
    return one('SELECT * FROM sales WHERE tenant_id = ? AND appointment_id = ?', [$tenantId, $apptId]);
}

// Crea (o devuelve) la venta de un turno con ítems congelados.
function create_sale_for_appointment(array $user, array $appt, array $extras, int $discount,
                                     int $tip, int $depositApplied, string $discountReason = ''): array
{
    $tenantId = (int)$user['tenant_id'];
    $freshAppt = one('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?', [(int)$appt['id'], $tenantId]);
    if (!$freshAppt) throw new DomainException('Ese turno no existe en tu salón.');
    if (!in_array($freshAppt['status'], ['pending_deposit', 'confirmed'], true)) {
        throw new DomainException('Ese turno está ' . $freshAppt['status'] . ' y no se puede cobrar.');
    }
    $appt = array_merge($appt, $freshAppt);
    $existing = sale_for_appointment($tenantId, (int)$appt['id']);
    if ($existing) {
        if ($existing['status'] === 'void') throw new DomainException('La venta de este turno fue anulada.');
        return $existing;
    }
    if ($discount > 0 && !in_array($user['role'], ['owner', 'reception'], true)) {
        throw new DomainException('El descuento lo autoriza dueña o recepción.');
    }
    $items = [];
    foreach (all('SELECT * FROM appointment_services WHERE tenant_id = ? AND appointment_id = ? ORDER BY id',
        [$tenantId, $appt['id']]) as $s) {
        $items[] = ['kind' => 'service', 'name' => $s['name_snapshot'], 'qty' => 1,
                    'unit' => (int)$s['price_cents'], 'total' => (int)$s['price_cents']];
    }
    foreach ($extras as $ex) {
        if ($ex['total'] <= 0) continue;
        $items[] = $ex;
    }
    $subtotal = array_sum(array_column($items, 'total'));
    if ($discount < 0 || $discount > $subtotal) throw new DomainException('Descuento inválido.');
    if ($tip < 0) throw new DomainException('Propina inválida.');
    $depositApplied = max(0, min($depositApplied, (int)($appt['deposit_paid_cents'] ?? 0), $subtotal - $discount + $tip));
    $totalDue = $subtotal - $discount + $tip;

    return tx(function () use ($user, $appt, $items, $subtotal, $discount, $tip, $depositApplied, $totalDue, $discountReason, $tenantId) {
        $again = sale_for_appointment($tenantId, (int)$appt['id']);
        if ($again) return $again;
        $branch = one('SELECT id FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tenantId]);
        q('INSERT INTO sales (tenant_id,branch_id,appointment_id,client_id,professional_id,status,
           subtotal_cents,discount_cents,tip_cents,deposit_applied_cents,total_due_cents,collected_cents,balance_cents,
           discount_authorized_by,discount_reason,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $branch['id'] ?? null, $appt['id'], $appt['client_id'], $appt['professional_id'], 'open',
             $subtotal, $discount, $tip, $depositApplied, $totalDue, 0, $totalDue,
             $discount > 0 ? (int)$user['id'] : null, $discountReason, (int)$user['id'], now_str()]);
        $saleId = last_id();
        foreach ($items as $it) {
            q('INSERT INTO sale_items (tenant_id,sale_id,kind,name_snapshot,qty,unit_cents,total_cents)
               VALUES (?,?,?,?,?,?,?)',
                [$tenantId, $saleId, $it['kind'], $it['name'], $it['qty'], $it['unit'], $it['total']]);
        }
        audit($tenantId, (int)$user['id'], 'sale_created', 'sale', $saleId,
            ['appointment_id' => (int)$appt['id'], 'total_due_cents' => $totalDue, 'discount_cents' => $discount]);
        return one('SELECT * FROM sales WHERE id = ?', [$saleId]);
    });
}

// Comisión acumulada que corresponde según lo cobrado hasta ahora (sin propina).
function commission_due_for_sale(array $sale): array
{
    // Acuerdo vigente al momento del servicio (turno), no al cobrar tarde:
    // una empleada dada de baja igual devenga por lo que hizo.
    $refDate = substr($sale['created_at'], 0, 10);
    if (!empty($sale['appointment_id'])) {
        $appt = one('SELECT starts_at FROM appointments WHERE id = ? AND tenant_id = ?',
            [$sale['appointment_id'], $sale['tenant_id']]);
        if ($appt) $refDate = substr($appt['starts_at'], 0, 10);
    }
    $agreement = agreement_at((int)$sale['tenant_id'], (int)$sale['professional_id'], $refDate);
    if (!$agreement || !in_array($agreement['type'], ['percent', 'mixed'], true)) {
        return ['amount_cents' => 0, 'agreement' => $agreement,
                'service_base_cents' => 0, 'product_base_cents' => 0,
                'service_commission_cents' => 0, 'product_commission_cents' => 0,
                'service_percent_bp' => 0, 'product_percent_bp' => 0];
    }
    $items = all('SELECT kind, SUM(total_cents) AS total FROM sale_items WHERE sale_id = ? GROUP BY kind',
        [$sale['id']]);
    $serviceBase = 0; $productBase = 0;
    foreach ($items as $it) {
        if ($it['kind'] === 'service') $serviceBase += (int)$it['total'];
        else $productBase += (int)$it['total'];
    }
    $subtotal = max(1, (int)$sale['subtotal_cents']);
    $discountFactor = ($subtotal - (int)$sale['discount_cents']) / $subtotal;
    $serviceBase = (int)round($serviceBase * $discountFactor);
    $productBase = (int)round($productBase * $discountFactor);
    $chargeable = $serviceBase + $productBase;
    if ($chargeable <= 0) return ['amount_cents' => 0, 'agreement' => $agreement,
        'service_base_cents' => 0, 'product_base_cents' => 0,
        'service_commission_cents' => 0, 'product_commission_cents' => 0,
        'service_percent_bp' => (int)$agreement['service_percent_bp'],
        'product_percent_bp' => (int)$agreement['product_percent_bp']];
    // Lo cobrado que cuenta para comisión: total cobrado menos propina,
    // nunca más que la base comisionable.
    $collectedBase = max(0, min($chargeable, (int)$sale['collected_cents'] - (int)$sale['tip_cents']));
    $ratio = $collectedBase / $chargeable;
    $serviceCollectedBase = (int)round($serviceBase * $ratio);
    $productCollectedBase = (int)round($productBase * $ratio);
    $serviceAmount = (int)round($serviceBase * $ratio * (int)$agreement['service_percent_bp'] / 10000);
    $productAmount = (int)round($productBase * $ratio * (int)$agreement['product_percent_bp'] / 10000);
    return ['amount_cents' => $serviceAmount + $productAmount, 'agreement' => $agreement,
            'service_base_cents' => $serviceCollectedBase,
            'product_base_cents' => $productCollectedBase,
            'service_commission_cents' => $serviceAmount,
            'product_commission_cents' => $productAmount,
            'service_percent_bp' => (int)$agreement['service_percent_bp'],
            'product_percent_bp' => (int)$agreement['product_percent_bp']];
}

function sync_sale_commission(array $sale, ?int $paymentId, ?int $userId): void
{
    $due = commission_due_for_sale($sale);
    $already = one("SELECT COALESCE(SUM(amount_cents),0) AS total,
                           COALESCE(SUM(service_commission_cents),0) AS service_total,
                           COALESCE(SUM(product_commission_cents),0) AS product_total,
                           COALESCE(SUM(service_base_cents),0) AS service_base,
                           COALESCE(SUM(product_base_cents),0) AS product_base
                    FROM ledger_entries
                    WHERE sale_id = ? AND type IN ('commission','commission_reversal')", [$sale['id']]);
    $delta = $due['amount_cents'] - (int)$already['total'];
    if ($delta === 0) return;
    $serviceDelta = (int)$due['service_commission_cents'] - (int)$already['service_total'];
    // Si la entrada vieja no tenía desglose, el delta completo se reparte por proporción actual.
    if ((int)$already['service_total'] === 0 && (int)$already['product_total'] === 0
        && (int)$already['total'] !== 0 && $due['amount_cents'] !== 0) {
        $serviceDelta = (int)round($delta * $due['service_commission_cents'] / $due['amount_cents']);
    }
    add_ledger((int)$sale['tenant_id'], (int)$sale['professional_id'], date('Y-m-d'),
        $delta > 0 ? 'commission' : 'commission_reversal', $delta,
        $due['agreement']['id'] ?? null, (int)$sale['id'], $paymentId,
        'Comisión congelada al cobrar venta #' . $sale['id'],
        'commission-sale-' . $sale['id'] . '-payment-' . ($paymentId ?: 'sync') . '-' . $due['amount_cents'],
        $userId, [
            'service_base_cents' => (int)$due['service_base_cents'] - (int)$already['service_base'],
            'product_base_cents' => (int)$due['product_base_cents'] - (int)$already['product_base'],
            'service_commission_cents' => $serviceDelta,
            'product_commission_cents' => $delta - $serviceDelta,
            'service_percent_bp' => (int)$due['service_percent_bp'],
            'product_percent_bp' => (int)$due['product_percent_bp'],
        ]);
}

function client_debt_recalc(int $tenantId, int $clientId): int
{
    $partial = one("SELECT COALESCE(SUM(balance_cents),0) AS total FROM sales
                    WHERE tenant_id = ? AND client_id = ? AND status = 'partial'", [$tenantId, $clientId]);
    $noShow = one("SELECT COALESCE(SUM(amount_cents),0) AS total FROM client_risk_events
                   WHERE tenant_id = ? AND client_id = ? AND type = 'no_show'", [$tenantId, $clientId]);
    $debt = (int)$partial['total'] + (int)$noShow['total'];
    q('UPDATE clients SET debt_cents = ? WHERE id = ? AND tenant_id = ?', [$debt, $clientId, $tenantId]);
    return $debt;
}

function refresh_sale_totals(int $saleId): array
{
    $sale = one('SELECT * FROM sales WHERE id = ?', [$saleId]);
    $paid = one("SELECT COALESCE(SUM(amount_cents),0) AS total FROM sale_payments
                 WHERE sale_id = ? AND status = 'approved'", [$saleId]);
    $collected = (int)$paid['total'];
    $balance = max(0, (int)$sale['total_due_cents'] - $collected);
    $status = $sale['status'];
    if ($status !== 'void') {
        $status = $balance === 0 ? 'closed' : ($collected > 0 ? 'partial' : 'open');
    }
    $creditApplied = one("SELECT COALESCE(SUM(amount_cents),0) AS total FROM sale_payments
                           WHERE sale_id = ? AND method = 'credit' AND status = 'approved'", [$saleId]);
    q('UPDATE sales SET collected_cents = ?, balance_cents = ?, status = ?, credit_applied_cents = ?,
       closed_at = CASE WHEN ? = \'closed\' AND closed_at IS NULL THEN ? ELSE closed_at END
       WHERE id = ?',
        [$collected, $balance, $status, (int)$creditApplied['total'], $status, now_str(), $saleId]);
    $sale = one('SELECT * FROM sales WHERE id = ?', [$saleId]);
    client_debt_recalc((int)$sale['tenant_id'], (int)$sale['client_id']);
    if ($status === 'closed' && $sale['appointment_id']) {
        q("UPDATE appointments SET status = 'completed',
           deposit_paid_cents = CASE WHEN deposit_paid_cents < ? THEN ? ELSE deposit_paid_cents END
           WHERE id = ? AND tenant_id = ?",
            [(int)$sale['deposit_applied_cents'], (int)$sale['deposit_applied_cents'],
             $sale['appointment_id'], $sale['tenant_id']]);
        if (function_exists('care_create_followups_for_sale')) {
            care_create_followups_for_sale($sale);
        }
    }
    return $sale;
}


// --- Crédito a favor de la clienta (libro, no solo saldo) ---
function grant_client_credit(int $tenantId, int $clientId, int $amount, string $origin,
                             ?int $appointmentId, ?int $saleId, string $idem,
                             ?int $createdBy = null, ?string $expiresAt = null,
                             string $type = 'grant'): array
{
    if ($amount <= 0) throw new DomainException('El crédito debe ser mayor a cero.');
    return tx(function () use ($tenantId, $clientId, $amount, $origin, $appointmentId, $saleId, $idem, $createdBy, $expiresAt, $type) {
        $existing = one('SELECT * FROM client_credits WHERE idempotency_key = ?', [$idem]);
        if ($existing) return $existing;
        $client = lock_row('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
        if (!$client) throw new DomainException('Clienta inexistente en este salón.');
        q('INSERT INTO client_credits (tenant_id,client_id,appointment_id,sale_id,type,amount_cents,
           remaining_cents,origin,expires_at,idempotency_key,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $clientId, $appointmentId, $saleId, $type, $amount, $amount,
             mb_substr($origin, 0, 255), $expiresAt, $idem, $createdBy, now_str()]);
        $id = last_id();
        q('UPDATE clients SET credit_cents = credit_cents + ? WHERE id = ? AND tenant_id = ?',
            [$amount, $clientId, $tenantId]);
        audit($tenantId, $createdBy, 'client_credit_granted', 'client', $clientId,
            ['amount_cents' => $amount, 'origin' => $origin, 'credit_id' => $id]);
        return one('SELECT * FROM client_credits WHERE id = ?', [$id]);
    });
}

function expire_client_credits(int $tenantId, int $clientId): void
{
    $expired = all("SELECT * FROM client_credits WHERE tenant_id = ? AND client_id = ?
                    AND type IN ('grant','reversal') AND remaining_cents > 0
                    AND expires_at IS NOT NULL AND expires_at < ?", [$tenantId, $clientId, now_str()]);
    foreach ($expired as $g) {
        tx(function () use ($tenantId, $clientId, $g) {
            $fresh = lock_row('SELECT * FROM client_credits WHERE id = ?', [$g['id']]);
            if (!$fresh || (int)$fresh['remaining_cents'] <= 0) return;
            $amount = (int)$fresh['remaining_cents'];
            $idem = 'credit-expire-' . $fresh['id'];
            if (one('SELECT id FROM client_credits WHERE idempotency_key = ?', [$idem])) return;
            q('UPDATE client_credits SET remaining_cents = 0 WHERE id = ?', [$fresh['id']]);
            q('INSERT INTO client_credits (tenant_id,client_id,appointment_id,type,amount_cents,
               remaining_cents,origin,expires_at,idempotency_key,created_at)
               VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$tenantId, $clientId, $fresh['appointment_id'], 'expire', -$amount, 0,
                 'Crédito vencido: ' . $fresh['origin'], $fresh['expires_at'], $idem, now_str()]);
            q('UPDATE clients SET credit_cents = CASE WHEN credit_cents >= ? THEN credit_cents - ? ELSE 0 END WHERE id = ? AND tenant_id = ?',
                [$amount, $amount, $clientId, $tenantId]);
            audit($tenantId, null, 'client_credit_expired', 'client', $clientId,
                ['amount_cents' => $amount, 'credit_id' => (int)$fresh['id']]);
        });
    }
}

function client_credit_summary(int $tenantId, int $clientId): array
{
    try { expire_client_credits($tenantId, $clientId); } catch (Throwable) {}
    $client = one('SELECT credit_cents FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
    $entries = [];
    try {
        $entries = all('SELECT * FROM client_credits WHERE tenant_id = ? AND client_id = ?
                        ORDER BY created_at DESC, id DESC LIMIT 30', [$tenantId, $clientId]);
    } catch (PDOException) { $entries = []; }
    $nextExpiry = null;
    foreach ($entries as $e) {
        if (in_array($e['type'], ['grant', 'reversal'], true) && (int)$e['remaining_cents'] > 0 && $e['expires_at']) {
            if ($nextExpiry === null || $e['expires_at'] < $nextExpiry) $nextExpiry = $e['expires_at'];
        }
    }
    return ['balance_cents' => (int)($client['credit_cents'] ?? 0),
            'entries' => $entries, 'next_expiry' => $nextExpiry];
}

// Consume crédito FIFO dentro de la transacción que llama. Idempotente por clave.
function consume_client_credit(int $tenantId, int $clientId, int $amount, string $origin,
                               ?int $appointmentId, ?int $saleId, string $idem,
                               ?int $createdBy = null): int
{
    $existing = one('SELECT * FROM client_credits WHERE idempotency_key = ?', [$idem]);
    if ($existing) return abs((int)$existing['amount_cents']);
    expire_client_credits($tenantId, $clientId);
    $client = lock_row('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
    if (!$client) throw new DomainException('Clienta inexistente en este salón.');
    $amount = min($amount, (int)$client['credit_cents']);
    if ($amount <= 0) return 0;
    $grants = all("SELECT * FROM client_credits WHERE tenant_id = ? AND client_id = ?
                   AND type IN ('grant','reversal') AND remaining_cents > 0
                   AND (expires_at IS NULL OR expires_at >= ?)
                   ORDER BY created_at, id", [$tenantId, $clientId, now_str()]);
    $left = $amount;
    foreach ($grants as $g) {
        if ($left <= 0) break;
        $take = min($left, (int)$g['remaining_cents']);
        q('UPDATE client_credits SET remaining_cents = remaining_cents - ? WHERE id = ?',
            [$take, $g['id']]);
        $left -= $take;
    }
    if ($left > 0) {
        // Saldo en ficha sin libro (dato anterior): se consume igual y queda registrado.
        $amount -= $left;
        if ($amount <= 0) return 0;
    }
    q('INSERT INTO client_credits (tenant_id,client_id,appointment_id,sale_id,type,amount_cents,
       remaining_cents,origin,idempotency_key,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $clientId, $appointmentId, $saleId, 'use', -$amount, 0,
         mb_substr($origin, 0, 255), $idem, $createdBy, now_str()]);
    q('UPDATE clients SET credit_cents = credit_cents - ? WHERE id = ? AND tenant_id = ?',
        [$amount, $clientId, $tenantId]);
    audit($tenantId, $createdBy, 'client_credit_used', 'client', $clientId,
        ['amount_cents' => $amount, 'origin' => $origin, 'sale_id' => $saleId,
         'appointment_id' => $appointmentId]);
    return $amount;
}

// Aplica crédito a la seña de un turno. Devuelve lo aplicado (0 si no había).
function apply_credit_to_appointment(array $appt, ?int $requested = null, ?int $userId = null): int
{
    return tx(function () use ($appt, $requested, $userId) {
        $fresh = lock_row('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
            [$appt['id'], $appt['tenant_id']]);
        if (!$fresh || !in_array($fresh['status'], ['pending_deposit', 'confirmed'], true)) return 0;
        $remaining = max(0, (int)$fresh['deposit_cents'] - (int)$fresh['deposit_paid_cents']);
        if ($remaining <= 0) return 0;
        $want = $requested === null ? $remaining : min($requested, $remaining);
        if ($want <= 0) return 0;
        if (one('SELECT id FROM client_credits WHERE idempotency_key = ?',
            ['credit-deposit-appt-' . $fresh['id']])) return 0; // ya aplicado: no duplicar
        $applied = consume_client_credit((int)$fresh['tenant_id'], (int)$fresh['client_id'], $want,
            'Crédito aplicado a la seña del turno #' . $fresh['id'],
            (int)$fresh['id'], null, 'credit-deposit-appt-' . $fresh['id'], $userId);
        if ($applied > 0) {
            $paid = (int)$fresh['deposit_paid_cents'] + $applied;
            $status = $paid >= (int)$fresh['deposit_cents'] ? 'confirmed' : $fresh['status'];
            q('UPDATE appointments SET deposit_paid_cents = ?, status = ? WHERE id = ? AND tenant_id = ?',
                [$paid, $status, $fresh['id'], $fresh['tenant_id']]);
        }
        return $applied;
    });
}

// --- Comprobante de transferencia (privado, fuera del docroot) ---
function transfer_proof_dir(): string
{
    return dirname(__DIR__) . '/storage/transfer-proofs';
}

function validate_transfer_proof_file(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || (int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > 5 * 1024 * 1024) {
        throw new DomainException('El comprobante debe pesar menos de 5 MB.');
    }
    $mime = mime_content_type($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'application/pdf' => 'pdf'][$mime] ?? null;
    if (!$ext) throw new DomainException('El comprobante debe ser foto JPG/PNG/WebP o PDF.');
    return ['mime' => $mime, 'ext' => $ext, 'size' => (int)$file['size'],
            'original_name' => mb_substr(basename((string)($file['name'] ?? 'comprobante')), 0, 255)];
}

function store_transfer_proof_file(array $file): array
{
    $meta = validate_transfer_proof_file($file);
    $dir = transfer_proof_dir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $name = bin2hex(random_bytes(18)) . '.' . $meta['ext'];
    $moved = is_uploaded_file($file['tmp_name'])
        ? move_uploaded_file($file['tmp_name'], $dir . '/' . $name)
        : copy($file['tmp_name'], $dir . '/' . $name);
    if (!$moved) throw new DomainException('No se pudo guardar el comprobante.');
    @chmod($dir . '/' . $name, 0600);
    $meta['storage_name'] = $name;
    return $meta;
}

function proof_status_label(?string $status): string
{
    return match ($status) {
        'pending_verification' => 'Comprobante pendiente de verificar',
        'verified' => 'Comprobante verificado',
        'without_proof' => 'Sin comprobante (autorizado)',
        default => 'No requiere comprobante',
    };
}

function verify_transfer_proof(array $user, int $paymentId): array
{
    require_role($user, ['owner', 'reception']);
    return tx(function () use ($user, $paymentId) {
        $payment = lock_row('SELECT * FROM sale_payments WHERE id = ? AND tenant_id = ?',
            [$paymentId, $user['tenant_id']]);
        if (!$payment || $payment['method'] !== 'transfer') throw new DomainException('Pago inexistente.');
        if ($payment['proof_status'] === 'verified') return $payment;
        if ($payment['proof_status'] !== 'pending_verification') {
            throw new DomainException('Este pago no tiene comprobante pendiente de verificar.');
        }
        q("UPDATE sale_payments SET proof_status = 'verified', proof_verified_by = ?,
           proof_verified_at = ? WHERE id = ?", [(int)$user['id'], now_str(), $paymentId]);
        audit((int)$user['tenant_id'], (int)$user['id'], 'transfer_proof_verified',
            'sale_payment', $paymentId, ['sale_id' => (int)$payment['sale_id']]);
        return one('SELECT * FROM sale_payments WHERE id = ?', [$paymentId]);
    });
}

// Registra un pago aprobado. Idempotente por clave: repetir no duplica.
function register_sale_payment(array $sale, string $method, int $amount, string $idem,
                               ?int $userId, string $externalRef = '', array $options = []): array
{
    if ($amount <= 0) throw new DomainException('El importe debe ser mayor a cero.');
    if (!in_array($method, ['cash', 'transfer', 'link', 'deposit', 'mercadopago', 'credit'], true)) {
        throw new DomainException('Método de pago inválido.');
    }
    // Transferencia: comprobante adjunto o "sin comprobante" con motivo y
    // autorización de dueña/recepción. Efectivo y MercadoPago no se bloquean.
    $proof = null; $proofStatus = 'not_required'; $proofReason = null; $proofAuthorizedBy = null;
    if ($method === 'transfer') {
        if (!empty($options['proof_file']) && is_array($options['proof_file'])
            && ($options['proof_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $proof = store_transfer_proof_file($options['proof_file']);
            $proofStatus = !empty($options['proof_verified']) ? 'verified' : 'pending_verification';
        } elseif (trim((string)($options['proof_without_reason'] ?? '')) !== ''
            && !empty($options['proof_authorized_by'])) {
            $authorizer = one('SELECT id, role FROM users WHERE id = ? AND tenant_id = ? AND active = 1',
                [(int)$options['proof_authorized_by'], $sale['tenant_id']]);
            if (!$authorizer || !in_array($authorizer['role'], ['owner', 'reception'], true)) {
                throw new DomainException('Sin comprobante lo autoriza dueña o recepción.');
            }
            $proofStatus = 'without_proof';
            $proofReason = mb_substr(trim((string)$options['proof_without_reason']), 0, 255);
            $proofAuthorizedBy = (int)$authorizer['id'];
        } else {
            throw new DomainException('Transferencia: adjuntá el comprobante o marcá sin comprobante con motivo.');
        }
    }
    try {
    return tx(function () use ($sale, $method, $amount, $idem, $userId, $externalRef, $proof, $proofStatus, $proofReason, $proofAuthorizedBy, $options) {
        $existing = one('SELECT * FROM sale_payments WHERE idempotency_key = ?', [$idem]);
        if ($existing) return $existing;
        $fresh = lock_row('SELECT * FROM sales WHERE id = ? AND tenant_id = ?', [$sale['id'], $sale['tenant_id']]);
        if (!$fresh || $fresh['status'] === 'void') throw new DomainException('Venta anulada o inexistente.');
        if ($method === 'credit') {
            $already = one("SELECT id FROM sale_payments WHERE sale_id = ? AND method = 'credit' AND status = 'approved'",
                [$sale['id']]);
            // Una aplicación de crédito por venta: repetir no duplica ni consume de más.
            if ($already && str_starts_with($idem, 'credit-sale-')) {
                return one('SELECT * FROM sale_payments WHERE id = ?', [$already['id']]);
            }
            $balance = max(0, (int)$fresh['total_due_cents'] - (int)$fresh['collected_cents']);
            $amount = consume_client_credit((int)$fresh['tenant_id'], (int)$fresh['client_id'],
                min($amount, $balance), 'Crédito aplicado al cobro de la venta #' . $fresh['id'],
                $fresh['appointment_id'] ? (int)$fresh['appointment_id'] : null,
                (int)$fresh['id'], 'credit-use-' . $idem, $userId);
            if ($amount <= 0) throw new DomainException('La clienta no tiene crédito disponible.');
        }
        if ($method === 'deposit') {
            $already = one("SELECT id FROM sale_payments WHERE sale_id = ? AND method = 'deposit' AND status = 'approved'",
                [$sale['id']]);
            if ($already) return one('SELECT * FROM sale_payments WHERE id = ?', [$already['id']]);
            $amount = min($amount, (int)$fresh['deposit_applied_cents']);
            if ($amount <= 0) throw new DomainException('Este turno no tiene seña para aplicar.');
        }
        q('INSERT INTO sale_payments (tenant_id,sale_id,method,amount_cents,status,idempotency_key,external_ref,
           proof_status,proof_storage_name,proof_mime,proof_original_name,proof_size,proof_reason,
           proof_authorized_by,proof_verified_by,proof_verified_at,created_by,created_at,received_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$fresh['tenant_id'], $fresh['id'], $method, $amount, 'approved', $idem, $externalRef,
             $proofStatus, $proof['storage_name'] ?? null, $proof['mime'] ?? null,
             $proof['original_name'] ?? null, $proof['size'] ?? null, $proofReason,
             $proofAuthorizedBy,
             $proofStatus === 'verified' ? $userId : null,
             $proofStatus === 'verified' ? now_str() : null,
             $userId, now_str(), now_str()]);
        $paymentId = last_id();
        add_cash_movement((int)$fresh['tenant_id'], date('Y-m-d'), 'in',
            $method === 'deposit' ? 'deposit' : 'sale', $method, $amount,
            $method === 'deposit' ? 'Seña aplicada' : ($method === 'credit' ? 'Crédito aplicado' : 'Cobro de turno'),
            'Venta #' . $fresh['id'], $paymentId, null, 'cash-payment-' . $paymentId, $userId);
        $updated = refresh_sale_totals((int)$fresh['id']);
        sync_sale_commission($updated, $paymentId, $userId);
        audit((int)$fresh['tenant_id'], $userId, 'sale_payment', 'sale', (int)$fresh['id'],
            ['method' => $method, 'amount_cents' => $amount, 'payment_id' => $paymentId,
             'proof_status' => $proofStatus, 'proof_reason' => $proofReason]);
        return one('SELECT * FROM sale_payments WHERE id = ?', [$paymentId]);
    });
    } catch (Throwable $ex) {
        if ($proof && !empty($proof['storage_name'])) {
            @unlink(transfer_proof_dir() . '/' . basename($proof['storage_name']));
        }
        throw $ex;
    }
}

function create_payment_link(array $sale, ?int $userId): array
{
    $amount = max(0, (int)$sale['total_due_cents'] - (int)$sale['collected_cents']);
    if ($amount <= 0) throw new DomainException('La venta ya está cobrada.');
    $waiting = one("SELECT * FROM payment_links WHERE sale_id = ? AND status = 'waiting' AND expires_at > ?
                    ORDER BY id DESC LIMIT 1", [$sale['id'], now_str()]);
    if ($waiting && (int)$waiting['amount_cents'] === $amount) {
        $waiting['token'] = null; // el token plano no se guarda; se genera uno nuevo abajo si hace falta
    }
    $token = bin2hex(random_bytes(24));
    $idem = 'link-sale-' . $sale['id'] . '-' . bin2hex(random_bytes(6));
    q('INSERT INTO payment_links (tenant_id,sale_id,token_hash,amount_cents,status,idempotency_key,expires_at,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,?,?)',
        [$sale['tenant_id'], $sale['id'], hash('sha256', $token), $amount, 'waiting', $idem,
         date('Y-m-d H:i:s', time() + 1800), $userId, now_str()]);
    $link = one('SELECT * FROM payment_links WHERE id = ?', [last_id()]);
    $link['token'] = $token;
    audit((int)$sale['tenant_id'], $userId, 'payment_link_created', 'sale', (int)$sale['id'],
        ['amount_cents' => $amount, 'simulated' => is_staging() ? 1 : 0]);
    return $link;
}

// Resuelve un link simulado (staging). Aprobar dos veces no duplica.
function resolve_payment_link(int $tenantId, int $linkId, string $outcome, ?int $userId): array
{
    if (!in_array($outcome, ['approved', 'rejected', 'expired'], true)) {
        throw new DomainException('Resultado inválido.');
    }
    return tx(function () use ($tenantId, $linkId, $outcome, $userId) {
        $link = lock_row('SELECT * FROM payment_links WHERE id = ? AND tenant_id = ?', [$linkId, $tenantId]);
        if (!$link) throw new DomainException('Link inexistente.');
        if ($link['status'] === 'approved') return $link; // idempotente
        if ($link['status'] !== 'waiting') return $link;
        if ($outcome === 'approved' && $link['expires_at'] < now_str()) $outcome = 'expired';
        q('UPDATE payment_links SET status = ?, resolved_at = ? WHERE id = ?',
            [$outcome, now_str(), $linkId]);
        $link = one('SELECT * FROM payment_links WHERE id = ?', [$linkId]);
        if ($outcome === 'approved') {
            $sale = one('SELECT * FROM sales WHERE id = ? AND tenant_id = ?', [$link['sale_id'], $tenantId]);
            register_sale_payment($sale, 'link', (int)$link['amount_cents'],
                'link-approved-' . $linkId, $userId, 'simulado-' . $linkId);
            $sale = sale_by_id($tenantId, (int)$link['sale_id']);
            notify($tenantId, null, 'reception', null, 'payment_approved',
                'Pago aprobado · ' . $sale['client_name'],
                money((int)$link['amount_cents']) . ' por link. Turno cerrado y en caja.',
                (int)$sale['id'], $sale['appointment_id'] ? (int)$sale['appointment_id'] : null);
            notify($tenantId, null, 'owner', null, 'payment_approved',
                'Pago aprobado · ' . $sale['client_name'],
                money((int)$link['amount_cents']) . ' por link con ' . $sale['professional_name'] . '.',
                (int)$sale['id'], $sale['appointment_id'] ? (int)$sale['appointment_id'] : null);
            $empUser = one('SELECT id FROM users WHERE tenant_id = ? AND professional_id = ? AND role = ? AND active = 1',
                [$tenantId, $sale['professional_id'], 'employee']);
            if ($empUser) {
                notify($tenantId, (int)$empUser['id'], null, (int)$sale['professional_id'], 'payment_approved',
                    'Pago aprobado', 'La clienta pagó ' . money((int)$link['amount_cents']) . '. Turno cerrado.',
                    (int)$sale['id'], $sale['appointment_id'] ? (int)$sale['appointment_id'] : null);
            }
        }
        audit($tenantId, $userId, 'payment_link_' . $outcome, 'payment_link', $linkId);
        return $link;
    });
}

function void_sale(array $user, int $saleId, string $reason): array
{
    require_role($user, ['owner']);
    if (trim($reason) === '') throw new DomainException('La anulación necesita motivo.');
    return tx(function () use ($user, $saleId, $reason) {
        $sale = lock_row('SELECT * FROM sales WHERE id = ? AND tenant_id = ?', [$saleId, $user['tenant_id']]);
        if (!$sale) throw new DomainException('Venta inexistente.');
        if ($sale['status'] === 'void') return $sale;
        foreach (all("SELECT * FROM sale_payments WHERE sale_id = ? AND status = 'approved'", [$saleId]) as $p) {
            add_cash_movement((int)$user['tenant_id'], date('Y-m-d'), 'out', 'void_reversal', $p['method'],
                (int)$p['amount_cents'], 'Anulación de venta', $reason, null, null,
                'void-reversal-payment-' . $p['id'], (int)$user['id']);
            q("UPDATE sale_payments SET status = 'void' WHERE id = ?", [$p['id']]);
            if ($p['method'] === 'credit') {
                grant_client_credit((int)$user['tenant_id'], (int)$sale['client_id'],
                    (int)$p['amount_cents'], 'Crédito devuelto por anulación de la venta #' . $saleId,
                    $sale['appointment_id'] ? (int)$sale['appointment_id'] : null, $saleId,
                    'credit-void-payment-' . $p['id'], (int)$user['id'], null, 'reversal');
            }
        }
        q("UPDATE payment_links SET status = 'expired', resolved_at = ? WHERE sale_id = ? AND status = 'waiting'",
            [now_str(), $saleId]);
        q("UPDATE sales SET status = 'void', voided_at = ?, void_reason = ?, voided_by = ?,
           collected_cents = 0, balance_cents = 0, credit_applied_cents = 0 WHERE id = ?",
            [now_str(), $reason, (int)$user['id'], $saleId]);
        $voided = one('SELECT * FROM sales WHERE id = ?', [$saleId]);
        sync_sale_commission(array_merge($voided, ['collected_cents' => 0]), null, (int)$user['id']);
        client_debt_recalc((int)$user['tenant_id'], (int)$sale['client_id']);
        if ($sale['appointment_id']) {
            q("UPDATE appointments SET status = 'confirmed' WHERE id = ? AND status = 'completed'",
                [$sale['appointment_id']]);
        }
        audit((int)$user['tenant_id'], (int)$user['id'], 'sale_voided', 'sale', $saleId, ['reason' => $reason]);
        return $voided;
    });
}

// Pago/adelanto/alquiler al equipo: mueve caja recién acá.
function register_team_payment(array $user, int $professionalId, string $type, int $amount,
                               string $method, string $date, string $reason, string $idem): array
{
    require_role($user, ['owner']);
    if (!in_array($type, ['payment', 'advance', 'rent_payment'], true)) throw new DomainException('Tipo inválido.');
    if ($amount <= 0) throw new DomainException('El importe debe ser mayor a cero.');
    $pro = one('SELECT * FROM professionals WHERE id = ? AND tenant_id = ?', [$professionalId, $user['tenant_id']]);
    if (!$pro) forbid();
    return tx(function () use ($user, $professionalId, $type, $amount, $method, $date, $reason, $idem) {
        $existing = one('SELECT * FROM team_payments WHERE idempotency_key = ?', [$idem]);
        if ($existing) return $existing;
        q('INSERT INTO team_payments (tenant_id,professional_id,type,amount_cents,method,paid_date,reason,idempotency_key,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$user['tenant_id'], $professionalId, $type, $amount, $method, $date, $reason, $idem,
             (int)$user['id'], now_str()]);
        $id = last_id();
        $isRent = $type === 'rent_payment';
        add_cash_movement((int)$user['tenant_id'], $date, $isRent ? 'in' : 'out',
            $type === 'advance' ? 'advance' : ($isRent ? 'rent_payment' : 'team_payment'),
            $method, $amount, $isRent ? 'Alquiler de camilla' : 'Equipo', $reason,
            null, $id, 'cash-team-' . $id, (int)$user['id']);
        audit((int)$user['tenant_id'], (int)$user['id'], 'team_' . $type, 'professional', $professionalId,
            ['amount_cents' => $amount, 'method' => $method]);
        return one('SELECT * FROM team_payments WHERE id = ?', [$id]);
    });
}

function save_agreement(array $user, int $professionalId, array $data): array
{
    require_role($user, ['owner']);
    $pro = one('SELECT * FROM professionals WHERE id = ? AND tenant_id = ?', [$professionalId, $user['tenant_id']]);
    if (!$pro) forbid();
    $type = $data['type'];
    if (!in_array($type, ['percent', 'fixed', 'mixed', 'rent'], true)) throw new DomainException('Forma de pago inválida.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['valid_from'])) throw new DomainException('Fecha de vigencia inválida.');
    return tx(function () use ($user, $professionalId, $data, $type) {
        // El acuerdo anterior se cierra el día antes: lo ya cobrado no se toca.
        $prevDay = date('Y-m-d', strtotime($data['valid_from'] . ' -1 day'));
        q('UPDATE agreements SET valid_to = ? WHERE tenant_id = ? AND professional_id = ?
           AND valid_from < ? AND (valid_to IS NULL OR valid_to >= ?)',
            [$prevDay, $user['tenant_id'], $professionalId, $data['valid_from'], $data['valid_from']]);
        q('INSERT INTO agreements (tenant_id,professional_id,type,service_percent_bp,product_percent_bp,
           fixed_cents,rent_cents,period,pay_day,valid_from,valid_to,supplies_by,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$user['tenant_id'], $professionalId, $type,
             max(0, min(10000, $data['service_percent_bp'])), max(0, min(10000, $data['product_percent_bp'])),
             max(0, $data['fixed_cents']), max(0, $data['rent_cents']),
             in_array($data['period'], ['weekly', 'biweekly', 'monthly'], true) ? $data['period'] : 'monthly',
             max(1, min(28, $data['pay_day'])), $data['valid_from'], null,
             in_array($data['supplies_by'], ['salon', 'employee'], true) ? $data['supplies_by'] : 'salon',
             (int)$user['id'], now_str()]);
        $id = last_id();
        audit((int)$user['tenant_id'], (int)$user['id'], 'agreement_saved', 'professional', $professionalId,
            ['type' => $type, 'valid_from' => $data['valid_from']]);
        return one('SELECT * FROM agreements WHERE id = ?', [$id]);
    });
}

function close_payroll_period(array $user, int $professionalId, string $from, string $to): array
{
    require_role($user, ['owner']);
    $existing = one('SELECT * FROM payroll_periods WHERE tenant_id = ? AND professional_id = ?
                     AND period_start = ? AND period_end = ?',
        [$user['tenant_id'], $professionalId, $from, $to]);
    if ($existing) return $existing;
    $s = settlement((int)$user['tenant_id'], $professionalId, $from, $to);
    $snapshot = [
        'accrued_cents' => $s['accrued_cents'], 'paid_total_cents' => $s['paid_total_cents'],
        'balance_cents' => $s['balance_cents'], 'commission_cents' => $s['commission_cents'],
        'fixed_cents' => $s['fixed_cents'], 'rent_balance_cents' => $s['rent_balance_cents'],
    ];
    q('INSERT INTO payroll_periods (tenant_id,professional_id,period_start,period_end,status,snapshot_json,closed_by,closed_at)
       VALUES (?,?,?,?,?,?,?,?)',
        [$user['tenant_id'], $professionalId, $from, $to, 'closed',
         json_encode($snapshot), (int)$user['id'], now_str()]);
    $periodId = last_id();
    audit((int)$user['tenant_id'], (int)$user['id'], 'payroll_closed', 'professional', $professionalId,
        ['from' => $from, 'to' => $to] + $snapshot);
    return one('SELECT * FROM payroll_periods WHERE id = ?', [$periodId]);
}
