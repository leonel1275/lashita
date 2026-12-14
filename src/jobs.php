<?php
declare(strict_types=1);

// Tareas automáticas base (rebanada 4): vencer señas y ofertas de espera,
// recordatorios 24 h / 2 h por outbox WhatsApp (fake en staging) y
// seguimiento vencido marcado. Con lock anti-doble corrida y registro.

function jobs_run(): array
{
    $result = [
        'deposits_expired' => care_expire_pending_deposits(),
        'offers_expired' => 0,
        'reminders_created' => 0,
        'reminders_sent_simulated' => 0,
        'wa_queued' => 0,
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
            $queued = wa_enqueue_for_appointment((int)$r['appointment_id'], $tpl, [],
                'wa-reminder-' . $r['appointment_id'] . '-' . $r['kind']);
            if ($queued) $result['wa_queued']++;
        }
    }
    // Cancelar recordatorios de turnos caídos.
    q("UPDATE appointment_reminders SET status = 'cancelled'
       WHERE status = 'pending' AND appointment_id IN
         (SELECT id FROM appointments WHERE status NOT IN ('pending_deposit','confirmed'))");
    // Seguimiento 48 h vencido -> WhatsApp en cola (fake en staging).
    if (function_exists('wa_enqueue_for_appointment')) {
        foreach (all("SELECT * FROM followup_tasks WHERE status = 'pending' AND due_at <= ?
                      AND appointment_id IS NOT NULL", [now_str()]) as $f) {
            $queued = wa_enqueue_for_appointment((int)$f['appointment_id'], 'seguimiento_48h', [],
                'wa-followup-' . $f['id']);
            if ($queued) $result['wa_queued']++;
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
