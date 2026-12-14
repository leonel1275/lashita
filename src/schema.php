<?php
declare(strict_types=1);

// Esquema v1 (rebanada 1). DDL portable MySQL/MariaDB y SQLite (tests locales).
function schema_tables(): array
{
    $id = 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $idM = 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    return [
    'tenants' => [
        'id' => 'PK', 'slug' => 'VARCHAR(80) NOT NULL UNIQUE', 'name' => 'VARCHAR(160) NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'active'", 'created_at' => 'DATETIME NOT NULL',
    ],
    'branches' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'name' => 'VARCHAR(160) NOT NULL',
    ],
    'salon_settings' => [
        'tenant_id' => 'INT PRIMARY KEY', 'booking_window_days' => 'INT NOT NULL DEFAULT 7',
        'allow_next_week' => 'INT NOT NULL DEFAULT 0', 'deposit_percent' => 'INT NOT NULL DEFAULT 50',
        'cancel_hours' => 'INT NOT NULL DEFAULT 24', 'policy_text' => 'TEXT',
        'resources_count' => 'INT NOT NULL DEFAULT 2', 'resource_name' => "VARCHAR(60) NOT NULL DEFAULT 'camillas'",
        'public_specialty_note' => 'TEXT',
    ],
    'opening_hours' => [
        'tenant_id' => 'INT NOT NULL', 'weekday' => 'INT NOT NULL',
        'opens' => 'VARCHAR(5)', 'closes' => 'VARCHAR(5)', 'closed' => 'INT NOT NULL DEFAULT 0',
        '_pk' => 'PRIMARY KEY (tenant_id, weekday)',
    ],
    'professionals' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'name' => 'VARCHAR(120) NOT NULL', 'specialty_public' => 'VARCHAR(160)',
        'active' => 'INT NOT NULL DEFAULT 1', 'sort' => 'INT NOT NULL DEFAULT 0',
    ],
    'users' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'professional_id' => 'INT', 'name' => 'VARCHAR(120) NOT NULL',
        'email' => 'VARCHAR(190) NOT NULL UNIQUE', 'password_hash' => 'VARCHAR(255) NOT NULL',
        'role' => 'VARCHAR(20) NOT NULL', 'active' => 'INT NOT NULL DEFAULT 1',
        'must_change_password' => 'INT NOT NULL DEFAULT 0', 'created_at' => 'DATETIME NOT NULL',
    ],
    'sessions' => [
        'id' => 'VARCHAR(64) PRIMARY KEY', 'user_id' => 'INT NOT NULL', 'tenant_id' => 'INT NOT NULL',
        'csrf' => 'VARCHAR(64) NOT NULL', 'ip' => 'VARCHAR(60)', 'user_agent' => 'VARCHAR(250)',
        'created_at' => 'DATETIME NOT NULL', 'expires_at' => 'DATETIME NOT NULL',
    ],
    'login_attempts' => [
        'id' => 'PK', 'email' => 'VARCHAR(190) NOT NULL', 'ip' => 'VARCHAR(60)',
        'success' => 'INT NOT NULL DEFAULT 0', 'created_at' => 'DATETIME NOT NULL',
    ],
    'professional_hours' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'weekday' => 'INT NOT NULL', 'starts' => 'VARCHAR(5) NOT NULL', 'ends' => 'VARCHAR(5) NOT NULL',
        'break_start' => 'VARCHAR(5)', 'break_end' => 'VARCHAR(5)',
        '_unique' => 'UNIQUE (professional_id, weekday)',
    ],
    'blocks' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT',
        'starts_at' => 'DATETIME NOT NULL', 'ends_at' => 'DATETIME NOT NULL', 'reason' => 'VARCHAR(200)',
    ],
    'categories' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'name' => 'VARCHAR(120) NOT NULL',
        'tagline' => 'VARCHAR(200)', 'image_path' => 'VARCHAR(255)',
        'sort' => 'INT NOT NULL DEFAULT 0', 'active' => 'INT NOT NULL DEFAULT 1',
    ],
    'services' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'category_id' => 'INT NOT NULL',
        'name' => 'VARCHAR(160) NOT NULL', 'description' => 'TEXT',
        'price_cents' => 'INT NOT NULL DEFAULT 0', 'price_from' => 'INT NOT NULL DEFAULT 0',
        'deposit_percent' => 'INT', 'duration_min' => 'INT NOT NULL DEFAULT 60',
        'prep_min' => 'INT NOT NULL DEFAULT 0', 'image_path' => 'VARCHAR(255)',
        'sort' => 'INT NOT NULL DEFAULT 0', 'active' => 'INT NOT NULL DEFAULT 1',
    ],
    'service_professionals' => [
        'tenant_id' => 'INT NOT NULL', 'service_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'duration_override' => 'INT',
        '_pk' => 'PRIMARY KEY (service_id, professional_id)',
    ],
    'clients' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'name' => 'VARCHAR(160) NOT NULL',
        'phone' => 'VARCHAR(40)', 'email' => 'VARCHAR(190)',
        'notes_internal' => 'TEXT', 'allergy' => 'VARCHAR(255)',
        'no_show_count' => 'INT NOT NULL DEFAULT 0', 'debt_cents' => 'INT NOT NULL DEFAULT 0',
        'created_at' => 'DATETIME NOT NULL',
    ],
    'appointments' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'client_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'starts_at' => 'DATETIME NOT NULL', 'service_ends_at' => 'DATETIME NOT NULL',
        'block_ends_at' => 'DATETIME NOT NULL',
        'status' => "VARCHAR(30) NOT NULL DEFAULT 'pending_deposit'",
        'source' => "VARCHAR(20) NOT NULL DEFAULT 'internal'",
        'total_cents' => 'INT NOT NULL DEFAULT 0', 'deposit_cents' => 'INT NOT NULL DEFAULT 0',
        'policy_accepted_at' => 'DATETIME', 'policy_text_snapshot' => 'TEXT',
        'public_token_hash' => 'VARCHAR(64)', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL', 'cancelled_at' => 'DATETIME', 'cancel_reason' => 'VARCHAR(200)',
    ],
    'appointment_services' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'appointment_id' => 'INT NOT NULL',
        'service_id' => 'INT', 'name_snapshot' => 'VARCHAR(160) NOT NULL',
        'price_cents' => 'INT NOT NULL DEFAULT 0', 'duration_min' => 'INT NOT NULL DEFAULT 0',
        'prep_min' => 'INT NOT NULL DEFAULT 0',
    ],
    'waitlist' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'name' => 'VARCHAR(160) NOT NULL',
        'phone' => 'VARCHAR(40) NOT NULL', 'service_id' => 'INT', 'professional_id' => 'INT',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'waiting'", 'created_at' => 'DATETIME NOT NULL',
    ],
    'audit_log' => [
        'id' => 'PK', 'tenant_id' => 'INT', 'user_id' => 'INT',
        'action' => 'VARCHAR(80) NOT NULL', 'entity' => 'VARCHAR(80)', 'entity_id' => 'INT',
        'detail' => 'TEXT', 'ip' => 'VARCHAR(60)', 'created_at' => 'DATETIME NOT NULL',
    ],
    ];
}

function schema_ddl(bool $mysql): array
{
    $out = [];
    foreach (schema_tables() as $table => $cols) {
        $defs = [];
        foreach ($cols as $col => $type) {
            if ($col === '_pk' || $col === '_unique') { $defs[] = $type; continue; }
            if ($type === 'PK') {
                $defs[] = $col . ' ' . ($mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');
                continue;
            }
            if ($mysql) $type = str_replace(' INT ', ' BIGINT ', ' ' . $type . ' ');
            if ($mysql) $type = trim(str_replace([' INT PRIMARY', ' INT NOT', ' INT,', ' INT)'], [' BIGINT PRIMARY', ' BIGINT NOT', ' BIGINT,', ' BIGINT)'], $type));
            $defs[] = $col . ' ' . $type;
        }
        $sql = 'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . implode(', ', $defs) . ')';
        if ($mysql) $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $out[] = $sql;
    }
    // Índices de consulta frecuente.
    $idx = [
        ['appointments', 'idx_appt_tenant_start', 'tenant_id, starts_at'],
        ['appointments', 'idx_appt_prof_start', 'professional_id, starts_at'],
        ['clients', 'idx_clients_tenant_phone', 'tenant_id, phone'],
        ['sessions', 'idx_sessions_user', 'user_id'],
        ['audit_log', 'idx_audit_tenant', 'tenant_id, created_at'],
    ];
    foreach ($idx as [$t, $n, $c]) {
        $out[] = $mysql ? "CREATE INDEX $n ON $t ($c)" : "CREATE INDEX IF NOT EXISTS $n ON $t ($c)";
    }
    return $out;
}

function migrate(): void
{
    $mysql = is_mysql();
    foreach (schema_ddl($mysql) as $sql) {
        try { db()->exec($sql); }
        catch (PDOException $ex) {
            if ($mysql && str_contains($ex->getMessage(), 'Duplicate key name')) continue;
            throw $ex;
        }
    }
}
