<?php
declare(strict_types=1);

// Tareas automáticas base (rebanada 4): vencer señas y ofertas de espera,
// recordatorios 24 h / 2 h por outbox WhatsApp (fake en staging),
// seguimiento 48 h y aviso de mantenimiento vencidos (garantía queda como
// tarea interna). Con lock anti-doble corrida y registro.

function jobs_run(): array
{
    $result = [
        'deposits_expired' => care_expire_pending_deposits(),
        'offers_expired' => 0,
        'reminders_created' => 0,
        'reminders_sent_simulated' => 0,
        'wa_queued' => 0,
        'maintenance_suppressed' => 0,
        'wa_sent' => 0,
        'wa_retried' => 0,
        'wa_failed' => 0,
        'mp_intents_expired' => 0,
    ];
    $result['offers_expired'] = care_expire_waitlist_offers();

    // Crear recordatorios para turnos futuros de salones activos.
    $upcoming = all(
        "SELECT a.id, a.tenant_id, a.starts_at FROM appointments a
         JOIN tenants t ON t.id = a.tenant_id AND t.status = 'active'
         WHERE a.starts_at > ? AND a.status IN ('pending_deposit','confirmed')",
        [now_str()]);
    foreach ($upcoming as $a) {
        foreach (['24h' => 24 * 3600, '2h' => 2 * 3600] as $kind => $secs) {
            $due = date('Y-m-d H:i:s', strtotime($a['starts_at']) - $secs);
            try {
                q('INSERT INTO appointment_reminders (tenant_id,appointment_id,kind,due_at,status,created_at)
                   VALUES (?,?,?,?,?,?)',
                    [$a['tenant_id'], $a['id'], $kind, $due, 'pending', now_str()]);
                $result['reminders_created']++;
            } catch (PDOException) { /* ya existía */ }
        }
    }
    // Enviar (simulado) los vencidos de turnos que siguen vigentes.
    $due = all(
        "SELECT r.id, r.appointment_id, r.kind FROM appointment_reminders r
         JOIN appointments a ON a.id = r.appointment_id
         JOIN tenants t ON t.id = r.tenant_id AND t.status = 'active'
         WHERE r.status = 'pending' AND r.due_at <= ? AND a.starts_at > ?
           AND a.status IN ('pending_deposit','confirmed')",
        [now_str(), now_str()]);
    foreach ($due as $r) {
        q("UPDATE appointment_reminders SET status = 'sent_simulated', sent_at = ?
           WHERE id = ? AND status = 'pending'", [now_str(), $r['id']]);
        $result['reminders_sent_simulated']++;
        if (function_exists('wa_enqueue_for_appointment')) {
            $tpl = $r['kind'] === '2h' ? 'recordatorio_2h' : 'recordatorio_24h';
            $dedupe = 'wa-reminder-' . $r['appointment_id'] . '-' . $r['kind'];
            // wa_enqueue devuelve la fila existente si el dedupe ya estaba:
            // contar solo encolados nuevos reales en estado queued.
            $existed = (bool)one('SELECT id FROM wa_outbox WHERE dedupe_key = ?', [$dedupe]);
            $queued = wa_enqueue_for_appointment((int)$r['appointment_id'], $tpl, [], $dedupe);
            if (!$existed && $queued && ($queued['status'] ?? '') === 'queued') $result['wa_queued']++;
        }
    }
    // Cancelar recordatorios de turnos caídos.
    q("UPDATE appointment_reminders SET status = 'cancelled'
       WHERE status = 'pending' AND appointment_id IN
         (SELECT id FROM appointments WHERE status NOT IN ('pending_deposit','confirmed'))");
    // Tareas de seguimiento vencidas -> WhatsApp en cola (fake en staging),
    // con la plantilla que corresponde a cada tipo. 'guarantee' (y cualquier
    // tipo desconocido) queda como tarea interna: no encola WhatsApp.
    if (function_exists('wa_enqueue_for_appointment')) {
        $templateByType = [
            'followup_48h' => 'seguimiento_48h',
            'next_appointment' => 'mantenimiento_turno',
        ];
        foreach (all("SELECT * FROM followup_tasks WHERE status = 'pending' AND due_at <= ?
                      AND appointment_id IS NOT NULL", [now_str()]) as $f) {
            $tpl = $templateByType[$f['type']] ?? null;
            if ($tpl === null) continue;
            if ($f['type'] === 'next_appointment') {
                // Si ya reservó su próximo turno, el aviso de mantenimiento
                // sobra: cancelar la tarea con nota y auditoría, sin encolar.
                $future = one("SELECT id FROM appointments
                               WHERE tenant_id = ? AND client_id = ? AND id != ?
                                 AND status IN ('pending_deposit','confirmed')
                                 AND starts_at > ? ORDER BY starts_at LIMIT 1",
                    [$f['tenant_id'], $f['client_id'], $f['appointment_id'], now_str()]);
                if ($future) {
                    $suffix = ' [Aviso de mantenimiento suprimido: ya tiene turno futuro #'
                        . (int)$future['id'] . '.]';
                    $note = mb_substr((string)($f['note'] ?? ''), 0, 255 - mb_strlen($suffix)) . $suffix;
                    $st = q("UPDATE followup_tasks
                             SET status = 'cancelled', resolved_at = ?, resolved_by = NULL, note = ?
                             WHERE id = ? AND status = 'pending'",
                        [now_str(), $note, $f['id']]);
                    if ($st->rowCount() > 0) {
                        $result['maintenance_suppressed']++;
                        audit((int)$f['tenant_id'], null, 'followup_maintenance_suppressed',
                            'followup_task', (int)$f['id'],
                            ['future_appointment_id' => (int)$future['id'],
                             'origin_appointment_id' => (int)$f['appointment_id']]);
                    }
                    continue;
                }
            }
            $dedupe = 'wa-followup-' . $f['id'];
            $existed = (bool)one('SELECT id FROM wa_outbox WHERE dedupe_key = ?', [$dedupe]);
            $queued = wa_enqueue_for_appointment((int)$f['appointment_id'], $tpl, [], $dedupe);
            if (!$existed && $queued && ($queued['status'] ?? '') === 'queued') $result['wa_queued']++;
            if ($queued) {
                q("UPDATE followup_tasks SET status = 'done', resolved_at = ?
                   WHERE id = ? AND status = 'pending'", [now_str(), $f['id']]);
            }
        }
    }
    // Vencer intenciones MP pendientes y procesar outbox WhatsApp.
    try {
        $st = q("UPDATE mp_payment_intents SET status = 'expired', updated_at = ?
                 WHERE status = 'pending' AND expires_at <= ?", [now_str(), now_str()]);
        $result['mp_intents_expired'] = $st->rowCount();
    } catch (Throwable) { /* tabla aún no migrada */ }
    if (function_exists('wa_process_outbox')) {
        $out = wa_process_outbox(100);
        $result['wa_sent'] = $out['sent'];
        $result['wa_retried'] = $out['retried'];
        $result['wa_failed'] = $out['failed'];
    }
    return $result;
}
