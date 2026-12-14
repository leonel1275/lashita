<?php
declare(strict_types=1);

// Motor de disponibilidad y reserva.
// Regla: un turno bloquea duración + preparación. Nunca dos turnos activos
// solapados para la misma profesional, y nunca más turnos simultáneos que
// camillas/sillones del salón. La creación va en transacción con bloqueo
// de la fila de la profesional (MySQL) / BEGIN IMMEDIATE (SQLite tests).

const ACTIVE_STATUSES = ['pending_deposit', 'confirmed', 'completed']; // completado también ocupó el hueco: no se revende

function salon_settings(int $tenantId): array
{
    $s = one('SELECT * FROM salon_settings WHERE tenant_id = ?', [$tenantId]);
    if (!$s) {
        q('INSERT INTO salon_settings (tenant_id) VALUES (?)', [$tenantId]);
        $s = one('SELECT * FROM salon_settings WHERE tenant_id = ?', [$tenantId]);
    }
    return $s;
}

function opening_for(int $tenantId, int $weekday): ?array
{
    return one('SELECT * FROM opening_hours WHERE tenant_id = ? AND weekday = ?', [$tenantId, $weekday]);
}

function services_by_ids(int $tenantId, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = all("SELECT * FROM services WHERE tenant_id = ? AND active = 1 AND id IN ($in)", array_merge([$tenantId], $ids));
    // Mantener el orden pedido.
    $byId = [];
    foreach ($rows as $r) $byId[(int)$r['id']] = $r;
    $out = [];
    foreach ($ids as $id) if (isset($byId[$id])) $out[] = $byId[$id];
    return $out;
}

// Profesionales activas que hacen TODOS los servicios pedidos.
function professionals_for_services(int $tenantId, array $serviceIds): array
{
    $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
    if (!$serviceIds) return [];
    $in = implode(',', array_fill(0, count($serviceIds), '?'));
    return all(
        "SELECT p.* FROM professionals p
         JOIN service_professionals sp ON sp.professional_id = p.id AND sp.tenant_id = p.tenant_id
         WHERE p.tenant_id = ? AND p.active = 1 AND sp.service_id IN ($in)
         GROUP BY p.id HAVING COUNT(DISTINCT sp.service_id) = " . count($serviceIds) . "
         ORDER BY p.sort, p.name",
        array_merge([$tenantId], $serviceIds));
}

// Duración total bloqueada (servicio + preparación) para una profesional.
function total_block_minutes(int $tenantId, array $services, int $professionalId): array
{
    $serviceMin = 0; $prepMin = 0; $total = 0; $deposit = 0;
    $settings = salon_settings($tenantId);
    foreach ($services as $s) {
        $ov = one('SELECT duration_override FROM service_professionals WHERE service_id = ? AND professional_id = ? AND tenant_id = ?',
            [$s['id'], $professionalId, $tenantId]);
        $dur = ($ov && $ov['duration_override']) ? (int)$ov['duration_override'] : (int)$s['duration_min'];
        $serviceMin += $dur;
        $prepMin += (int)$s['prep_min'];
        $total += (int)$s['price_cents'];
        $pct = $s['deposit_percent'] !== null ? (int)$s['deposit_percent'] : (int)$settings['deposit_percent'];
        $deposit += (int)round((int)$s['price_cents'] * $pct / 100);
    }
    return ['service_min' => $serviceMin, 'prep_min' => $prepMin,
            'block_min' => $serviceMin + $prepMin, 'total_cents' => $total, 'deposit_cents' => $deposit];
}

function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
{
    return $aStart < $bEnd && $bStart < $aEnd;
}

// ¿El intervalo [start, blockEnd) es válido para esa profesional?
function slot_is_free(int $tenantId, int $professionalId, string $start, string $blockEnd, ?int $ignoreApptId = null, ?int $ignoreOfferId = null): bool
{
    $date = substr($start, 0, 10);
    $weekday = (int)date('w', strtotime($date));
    $opening = opening_for($tenantId, $weekday);
    if (!$opening || (int)$opening['closed'] === 1 || !$opening['opens'] || !$opening['closes']) return false;
    if (substr($start, 11, 5) < $opening['opens'] || substr($blockEnd, 11, 5) > $opening['closes']
        || substr($blockEnd, 0, 10) !== $date) return false;

    $hours = one('SELECT * FROM professional_hours WHERE professional_id = ? AND tenant_id = ? AND weekday = ?',
        [$professionalId, $tenantId, $weekday]);
    if (!$hours) return false;
    if (substr($start, 11, 5) < $hours['starts'] || substr($blockEnd, 11, 5) > $hours['ends']) return false;
    if ($hours['break_start'] && $hours['break_end']) {
        if (overlaps(substr($start, 11, 5), substr($blockEnd, 11, 5), $hours['break_start'], $hours['break_end'])) return false;
    }
    // Bloqueos (vacaciones, feriados, salón cerrado).
    $blocks = all('SELECT * FROM blocks WHERE tenant_id = ? AND (professional_id IS NULL OR professional_id = ?)
                   AND starts_at < ? AND ends_at > ?', [$tenantId, $professionalId, $blockEnd, $start]);
    if ($blocks) return false;

    $in = "'" . implode("','", ACTIVE_STATUSES) . "'";
    // Solapamiento de la profesional.
    $sql = "SELECT COUNT(*) AS c FROM appointments WHERE tenant_id = ? AND professional_id = ?
            AND status IN ($in) AND starts_at < ? AND block_ends_at > ?";
    $params = [$tenantId, $professionalId, $blockEnd, $start];
    if ($ignoreApptId) { $sql .= ' AND id <> ?'; $params[] = $ignoreApptId; }
    if ((int)one($sql, $params)['c'] > 0) return false;

    // Una oferta vigente de lista de espera reserva ese hueco por 30 min.
    try {
        $sql = "SELECT COUNT(*) AS c FROM waitlist_offers
                WHERE tenant_id = ? AND professional_id = ? AND status = 'offered'
                  AND expires_at > ? AND starts_at < ? AND block_ends_at > ?";
        $params = [$tenantId, $professionalId, now_str(), $blockEnd, $start];
        if ($ignoreOfferId) { $sql .= ' AND id <> ?'; $params[] = $ignoreOfferId; }
        if ((int)one($sql, $params)['c'] > 0) return false;
    } catch (PDOException) { /* base anterior a migración 003 */ }

    // Capacidad física: camillas/sillones.
    $settings = salon_settings($tenantId);
    $cap = max(1, (int)$settings['resources_count']);
    $sql = "SELECT COUNT(*) AS c FROM appointments WHERE tenant_id = ?
            AND status IN ($in) AND starts_at < ? AND block_ends_at > ?";
    $params = [$tenantId, $blockEnd, $start];
    if ($ignoreApptId) { $sql .= ' AND id <> ?'; $params[] = $ignoreApptId; }
    $occupied = (int)one($sql, $params)['c'];
    try {
        $sql = "SELECT COUNT(*) AS c FROM waitlist_offers
                WHERE tenant_id = ? AND status = 'offered' AND expires_at > ?
                  AND starts_at < ? AND block_ends_at > ?";
        $params = [$tenantId, now_str(), $blockEnd, $start];
        if ($ignoreOfferId) { $sql .= ' AND id <> ?'; $params[] = $ignoreOfferId; }
        $occupied += (int)one($sql, $params)['c'];
    } catch (PDOException) { /* base anterior a migración 003 */ }
    if ($occupied >= $cap) return false;

    return true;
}

// Horarios libres dentro de la ventana visible. Devuelve lista ordenada
// [['starts_at'=>..., 'professional_id'=>..., 'professional_name'=>...], ...]
function available_slots(int $tenantId, array $serviceIds, ?int $preferredProfessionalId, int $windowDays, int $offsetDays = 0): array
{
    // Sin N+1: se precarga una vez apertura, horarios, bloqueos, turnos,
    // ofertas y overrides de toda la ventana y se calcula en memoria.
    // Antes cada slot candidato disparaba ~8 consultas (salón grande: >1 s).
    $services = services_by_ids($tenantId, $serviceIds);
    if (count($services) !== count(array_unique($serviceIds))) return [];
    $pros = professionals_for_services($tenantId, $serviceIds);
    if ($preferredProfessionalId) {
        $pros = array_values(array_filter($pros, fn($p) => (int)$p['id'] === $preferredProfessionalId));
    }
    if (!$pros) return [];
    $settings = salon_settings($tenantId);
    $cap = max(1, (int)$settings['resources_count']);
    $today = new DateTime('today');
    $rangeFrom = (clone $today)->modify("+$offsetDays days")->format('Y-m-d') . ' 00:00:00';
    $rangeTo = (clone $today)->modify('+' . ($offsetDays + $windowDays) . ' days')->format('Y-m-d') . ' 00:00:00';

    $opening = [];
    foreach (all('SELECT * FROM opening_hours WHERE tenant_id = ?', [$tenantId]) as $r) {
        $opening[(int)$r['weekday']] = $r;
    }
    $proIds = array_map(fn($p) => (int)$p['id'], $pros);
    $inPros = implode(',', array_fill(0, count($proIds), '?'));
    $hours = [];
    foreach (all("SELECT * FROM professional_hours WHERE tenant_id = ? AND professional_id IN ($inPros)",
                 array_merge([$tenantId], $proIds)) as $r) {
        $hours[(int)$r['professional_id']][(int)$r['weekday']] = $r;
    }
    $overrides = [];
    $svcIds = array_map(fn($sv) => (int)$sv['id'], $services);
    $inSvc = implode(',', array_fill(0, count($svcIds), '?'));
    foreach (all("SELECT * FROM service_professionals WHERE tenant_id = ?
                  AND professional_id IN ($inPros) AND service_id IN ($inSvc)",
                 array_merge([$tenantId], $proIds, $svcIds)) as $r) {
        $overrides[(int)$r['professional_id']][(int)$r['service_id']] = $r['duration_override'];
    }
    $blocks = all('SELECT * FROM blocks WHERE tenant_id = ? AND starts_at < ? AND ends_at > ?',
        [$tenantId, $rangeTo, $rangeFrom]);
    $in = "'" . implode("','", ACTIVE_STATUSES) . "'";
    $busy = all("SELECT professional_id, starts_at, block_ends_at FROM appointments
                 WHERE tenant_id = ? AND status IN ($in) AND starts_at < ? AND block_ends_at > ?",
        [$tenantId, $rangeTo, $rangeFrom]);
    try {
        $offers = all("SELECT professional_id, starts_at, block_ends_at FROM waitlist_offers
                       WHERE tenant_id = ? AND status = 'offered' AND expires_at > ?
                         AND starts_at < ? AND block_ends_at > ?",
            [$tenantId, now_str(), $rangeTo, $rangeFrom]);
    } catch (PDOException) { $offers = []; }
    $occupiedAll = array_merge($busy, $offers);
    $busyByPro = [];
    foreach ($occupiedAll as $b) $busyByPro[(int)$b['professional_id']][] = $b;

    $slots = [];
    for ($d = $offsetDays; $d < $offsetDays + $windowDays; $d++) {
        $date = (clone $today)->modify("+$d days");
        $dateStr = $date->format('Y-m-d');
        $weekday = (int)$date->format('w');
        $open = $opening[$weekday] ?? null;
        if (!$open || (int)$open['closed'] === 1 || !$open['opens']) continue;
        foreach ($pros as $pro) {
            $pid = (int)$pro['id'];
            $h = $hours[$pid][$weekday] ?? null;
            if (!$h) continue;
            $blockMin = 0;
            foreach ($services as $sv) {
                $ov = $overrides[$pid][(int)$sv['id']] ?? null;
                $blockMin += ($ov ? (int)$ov : (int)$sv['duration_min']) + (int)$sv['prep_min'];
            }
            $from = max($open['opens'], $h['starts']);
            $to = min($open['closes'], $h['ends']);
            $cursor = strtotime("$dateStr $from:00");
            $limit = strtotime("$dateStr $to:00") - $blockMin * 60;
            $grid = strtotime("$dateStr " . $open['opens'] . ':00');
            while ($cursor < $grid) $cursor += 900;
            while (($cursor - $grid) % 900 !== 0) $cursor += 60;
            for ($t = $cursor; $t <= $limit; $t += 900) {
                if ($d === 0 && $t <= time() + 1800) continue;
                $start = date('Y-m-d H:i:s', $t);
                $blockEnd = date('Y-m-d H:i:s', $t + $blockMin * 60);
                if ($h['break_start'] && $h['break_end']
                    && overlaps(substr($start, 11, 5), substr($blockEnd, 11, 5), $h['break_start'], $h['break_end'])) continue;
                $blocked = false;
                foreach ($blocks as $b) {
                    if (($b['professional_id'] === null || (int)$b['professional_id'] === $pid)
                        && overlaps($start, $blockEnd, $b['starts_at'], $b['ends_at'])) { $blocked = true; break; }
                }
                if ($blocked) continue;
                foreach ($busyByPro[$pid] ?? [] as $b) {
                    if (overlaps($start, $blockEnd, $b['starts_at'], $b['block_ends_at'])) { $blocked = true; break; }
                }
                if ($blocked) continue;
                $occupied = 0;
                foreach ($occupiedAll as $b) {
                    if (overlaps($start, $blockEnd, $b['starts_at'], $b['block_ends_at'])) {
                        if (++$occupied >= $cap) break;
                    }
                }
                if ($occupied >= $cap) continue;
                $slots[] = ['starts_at' => $start, 'professional_id' => $pid,
                            'professional_name' => $pro['name'], 'block_min' => $blockMin];
            }
        }
    }
    usort($slots, fn($a, $b) => [$a['starts_at'], $a['professional_name']] <=> [$b['starts_at'], $b['professional_name']]);
    return $slots;
}

// Crea el turno en transacción. Devuelve [appointmentId, publicToken] o lanza DomainException.
function create_appointment(int $tenantId, int $clientId, int $professionalId, array $serviceIds, string $start,
                            string $source, ?int $createdBy, bool $policyAccepted,
                            ?int $ignoreOfferId = null): array
{
    $services = services_by_ids($tenantId, $serviceIds);
    if (!$services || count($services) !== count(array_unique($serviceIds))) {
        throw new DomainException('Servicio no disponible.');
    }
    $pros = professionals_for_services($tenantId, $serviceIds);
    if (!in_array($professionalId, array_map(fn($p) => (int)$p['id'], $pros), true)) {
        throw new DomainException('Esa profesional no hace ese servicio.');
    }
    $calc = total_block_minutes($tenantId, $services, $professionalId);
    $serviceEnd = date('Y-m-d H:i:s', strtotime($start) + $calc['service_min'] * 60);
    $blockEnd = date('Y-m-d H:i:s', strtotime($start) + $calc['block_min'] * 60);
    $settings = salon_settings($tenantId);
    $token = bin2hex(random_bytes(24));

    $pdo = db();
    $mysql = is_mysql();
    if ($mysql) $pdo->beginTransaction(); else $pdo->exec('BEGIN IMMEDIATE');
    try {
        if ($mysql) {
            // Serializa reservas del salón: profesional + capacidad física.
            q('SELECT id FROM professionals WHERE id = ? AND tenant_id = ? FOR UPDATE', [$professionalId, $tenantId]);
            q('SELECT tenant_id FROM salon_settings WHERE tenant_id = ? FOR UPDATE', [$tenantId]);
        }
        if (!slot_is_free($tenantId, $professionalId, $start, $blockEnd, null, $ignoreOfferId)) {
            throw new DomainException('Ese horario ya no está disponible. Elegí otro.');
        }
        // Riesgo no-show/deuda: seña reforzada configurable (100% por defecto),
        // sin revelar faltas ni deuda en pantallas públicas.
        $client = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
        if (!$client || !empty($client['anonymized_at'])) {
            throw new DomainException('Clienta no disponible para reservar.');
        }
        $depositPercent = null;
        if (function_exists('care_client_requires_deposit')
            && care_client_requires_deposit($client, $settings)) {
            $depositPercent = max(0, min(100, (int)($settings['no_show_deposit_percent'] ?? 100)));
            $calc['deposit_cents'] = (int)round($calc['total_cents'] * $depositPercent / 100);
        }
        $branch = one('SELECT id FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tenantId]);
        q('INSERT INTO appointments (tenant_id,branch_id,client_id,professional_id,starts_at,service_ends_at,block_ends_at,
              status,source,total_cents,deposit_cents,policy_accepted_at,policy_text_snapshot,public_token_hash,created_by,created_at,
              deposit_required_percent,waitlist_offer_id)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $branch['id'] ?? null, $clientId, $professionalId, $start, $serviceEnd, $blockEnd,
             'pending_deposit', $source, $calc['total_cents'], $calc['deposit_cents'],
             $policyAccepted ? now_str() : null, $policyAccepted ? ($settings['policy_text'] ?? '') : null,
             hash('sha256', $token), $createdBy, now_str(), $depositPercent, $ignoreOfferId]);
        $apptId = last_id();
        foreach ($services as $s) {
            $ov = one('SELECT duration_override FROM service_professionals WHERE service_id = ? AND professional_id = ? AND tenant_id = ?',
                [$s['id'], $professionalId, $tenantId]);
            $dur = ($ov && $ov['duration_override']) ? (int)$ov['duration_override'] : (int)$s['duration_min'];
            q('INSERT INTO appointment_services (tenant_id,appointment_id,service_id,name_snapshot,price_cents,duration_min,prep_min)
               VALUES (?,?,?,?,?,?,?)',
                [$tenantId, $apptId, $s['id'], $s['name'], $s['price_cents'], $dur, $s['prep_min']]);
        }
        if ($mysql) $pdo->commit(); else $pdo->exec('COMMIT');
    } catch (Throwable $ex) {
        if ($mysql) { if ($pdo->inTransaction()) $pdo->rollBack(); }
        else { try { $pdo->exec('ROLLBACK'); } catch (Throwable) {} }
        throw $ex;
    }
    audit($tenantId, $createdBy, 'appointment_created', 'appointment', $apptId, ['source' => $source, 'starts_at' => $start]);
    return [$apptId, $token];
}

function find_or_create_client(int $tenantId, string $name, string $phone, ?string $email = null): array
{
    $phoneNorm = preg_replace('/\D+/', '', $phone);
    if ($phoneNorm !== '') {
        $found = one('SELECT * FROM clients WHERE tenant_id = ? AND REPLACE(REPLACE(REPLACE(phone,\' \',\'\'),\'-\',\'\'),\'+\',\'\') LIKE ?',
            [$tenantId, '%' . substr($phoneNorm, -8)]);
        // Confirmar coincidencia real de últimos 8 dígitos.
        if ($found && substr(preg_replace('/\D+/', '', $found['phone'] ?? ''), -8) === substr($phoneNorm, -8)) {
            return $found;
        }
    }
    q('INSERT INTO clients (tenant_id,name,phone,email,created_at) VALUES (?,?,?,?,?)',
        [$tenantId, $name, $phone, $email, now_str()]);
    return one('SELECT * FROM clients WHERE id = ?', [last_id()]);
}


// Cancela aplicando la política de seña registrada. Idempotente.
// - Salón cancela o clienta con >= cancel_hours: devolución MP fake/real
//   preparada o crédito si la seña fue manual.
// - Clienta con < cancel_hours: seña perdida, entra a caja y queda auditada.
// Nunca cancela turnos terminados/no-show.
function cancel_appointment_with_policy(int $tenantId, int $appointmentId, ?int $actorUserId,
                                        string $reason, string $cancelledBy = 'client'): array
{
    $result = tx(function () use ($tenantId, $appointmentId, $actorUserId, $reason, $cancelledBy) {
        $appt = lock_row('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
            [$appointmentId, $tenantId]);
        if (!$appt) throw new DomainException('Ese turno no existe en tu salón.');
        if ($appt['status'] === 'cancelled') {
            return ['appointment' => $appt, 'outcome' => $appt['deposit_outcome'] ?? 'none',
                    'amount_cents' => (int)($appt['deposit_outcome_cents'] ?? 0), 'already' => true];
        }
        if (!in_array($appt['status'], ['pending_deposit', 'confirmed'], true)) {
            throw new DomainException('Ese turno ya está cerrado y no se puede cancelar.');
        }
        $settings = salon_settings($tenantId);
        $paid = (int)$appt['deposit_paid_cents'];
        $hoursAhead = (strtotime($appt['starts_at']) - time()) / 3600;
        $refundDue = $paid > 0 && ($cancelledBy === 'salon' || $hoursAhead >= (int)$settings['cancel_hours']);
        $outcome = $paid <= 0 ? 'none' : ($refundDue ? 'refund_pending' : 'forfeited');
        q("UPDATE appointments SET status = 'cancelled', cancelled_at = ?, cancel_reason = ?,
           deposit_outcome = ?, deposit_outcome_cents = ? WHERE id = ? AND tenant_id = ?",
            [now_str(), mb_substr($reason, 0, 200), $outcome, $paid, $appointmentId, $tenantId]);
        // Links de seña sin pagar quedan vencidos: no se puede pagar un turno cancelado.
        try {
            q("UPDATE mp_payment_intents SET status = 'expired', updated_at = ?, resolved_at = ?
               WHERE tenant_id = ? AND appointment_id = ? AND kind = 'deposit' AND status = 'pending'",
                [now_str(), now_str(), $tenantId, $appointmentId]);
        } catch (PDOException) { /* base anterior a migración 005 */ }
        if ($outcome === 'forfeited' && function_exists('add_cash_movement')) {
            add_cash_movement($tenantId, date('Y-m-d'), 'in', 'deposit_forfeited', 'mercadopago',
                $paid, 'deposit_forfeited', 'Seña perdida por cancelación tardía · turno #' . $appointmentId,
                null, null, 'deposit-forfeited-appt-' . $appointmentId, $actorUserId);
        }
        audit($tenantId, $actorUserId, 'appointment_cancelled', 'appointment', $appointmentId,
            ['cancelled_by' => $cancelledBy, 'reason' => $reason, 'deposit_outcome' => $outcome,
             'deposit_cents' => $paid, 'hours_ahead' => round($hoursAhead, 2)]);
        return ['appointment' => one('SELECT * FROM appointments WHERE id = ?', [$appointmentId]),
                'outcome' => $outcome, 'amount_cents' => $paid, 'already' => false];
    });

    if ($result['outcome'] === 'refund_pending' && !$result['already']) {
        $appt = $result['appointment'];
        $intent = null;
        try {
            $intent = one("SELECT * FROM mp_payment_intents WHERE tenant_id = ? AND appointment_id = ?
                           AND kind = 'deposit' AND status = 'approved' ORDER BY id DESC LIMIT 1",
                [$tenantId, $appointmentId]);
        } catch (PDOException) { $intent = null; }
        if ($intent && function_exists('mp_apply_payment') && function_exists('mp_payment_payload_from_intent')) {
            $payment = mp_payment_payload_from_intent($intent, 'refunded',
                (int)$intent['refunded_cents'] + (int)$result['amount_cents']);
            $payment['id'] = $intent['payment_id'] ?: 'fake-pay-' . $intent['id'];
            mp_apply_payment($payment);
            q("UPDATE appointments SET deposit_outcome = 'refunded' WHERE id = ? AND tenant_id = ?",
                [$appointmentId, $tenantId]);
            $result['outcome'] = 'refunded';
        } else {
            // Seña manual sin MercadoPago: crédito a favor, nunca se pierde en silencio.
            tx(function () use ($tenantId, $appointmentId, $appt, $result, $actorUserId) {
                grant_client_credit($tenantId, (int)$appt['client_id'], (int)$result['amount_cents'],
                    'Seña del turno cancelado #' . $appointmentId . ' (' . $appt['starts_at'] . ')',
                    $appointmentId, null, 'credit-cancel-appt-' . $appointmentId, $actorUserId);
                q("UPDATE appointments SET deposit_paid_cents = 0, deposit_outcome = 'credit'
                   WHERE id = ? AND tenant_id = ?", [$appointmentId, $tenantId]);
                audit($tenantId, $actorUserId, 'deposit_credit', 'appointment', $appointmentId,
                    ['amount_cents' => $result['amount_cents'], 'client_id' => (int)$appt['client_id']]);
            });
            $result['outcome'] = 'credit';
        }
        $result['appointment'] = one('SELECT * FROM appointments WHERE id = ?', [$appointmentId]);
    }
    return $result;
}
