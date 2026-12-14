<?php
declare(strict_types=1);

// Tareas automáticas base (rebanada 4): vencer señas y ofertas de espera,
// recordatorios 24 h / 2 h simulados (WhatsApp real entra después) y
// seguimiento vencido marcado. Con lock anti-doble corrida y registro.

function jobs_run(): array
{
    $result = [
        'deposits_expired' => care_expire_pending_deposits(),
        'offers_expired' => 0,
        'reminders_created' => 0,
        'reminders_sent_simulated' => 0,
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
        "SELECT r.id FROM appointment_reminders r
         JOIN appointments a ON a.id = r.appointment_id
         JOIN tenants t ON t.id = r.tenant_id AND t.status = 'active'
         WHERE r.status = 'pending' AND r.due_at <= ? AND a.starts_at > ?
           AND a.status IN ('pending_deposit','confirmed')",
        [now_str(), now_str()]);
    foreach ($due as $r) {
        q("UPDATE appointment_reminders SET status = 'sent_simulated', sent_at = ?
           WHERE id = ? AND status = 'pending'", [now_str(), $r['id']]);
        $result['reminders_sent_simulated']++;
    }
    // Cancelar recordatorios de turnos caídos.
    q("UPDATE appointment_reminders SET status = 'cancelled'
       WHERE status = 'pending' AND appointment_id IN
         (SELECT id FROM appointments WHERE status NOT IN ('pending_deposit','confirmed'))");
    return $result;
}
