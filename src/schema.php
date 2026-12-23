<?php
declare(strict_types=1);

// Esquema v1 (rebanadas 1 a 5). DDL portable MySQL/MariaDB y SQLite (tests locales).
function schema_tables(): array
{
    $id = 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $idM = 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    return [
    'tenants' => [
        'id' => 'PK', 'slug' => 'VARCHAR(80) NOT NULL UNIQUE', 'name' => 'VARCHAR(160) NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'active'", 'created_at' => 'DATETIME NOT NULL',
        'external_id' => 'VARCHAR(120) UNIQUE', 'plan' => 'VARCHAR(60)',
        'status_reason' => 'VARCHAR(255)', 'status_changed_at' => 'DATETIME',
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
        'no_show_threshold' => 'INT NOT NULL DEFAULT 1',
        'no_show_deposit_percent' => 'INT NOT NULL DEFAULT 100',
        'followup_hours' => 'INT NOT NULL DEFAULT 48',
        'guarantee_days' => 'INT NOT NULL DEFAULT 7',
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
        'prep_min' => 'INT NOT NULL DEFAULT 0', 'maintenance_cycle_days' => 'INT NOT NULL DEFAULT 0',
        'image_path' => 'VARCHAR(255)',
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
        'notes_internal' => 'TEXT', 'notes_visible' => 'TEXT', 'allergy' => 'VARCHAR(255)',
        'no_show_count' => 'INT NOT NULL DEFAULT 0', 'debt_cents' => 'INT NOT NULL DEFAULT 0',
        'credit_cents' => 'INT NOT NULL DEFAULT 0',
        'anonymized_at' => 'DATETIME', 'created_at' => 'DATETIME NOT NULL',
    ],
    'appointments' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'client_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'starts_at' => 'DATETIME NOT NULL', 'service_ends_at' => 'DATETIME NOT NULL',
        'block_ends_at' => 'DATETIME NOT NULL',
        'status' => "VARCHAR(30) NOT NULL DEFAULT 'pending_deposit'",
        'source' => "VARCHAR(20) NOT NULL DEFAULT 'internal'",
        'total_cents' => 'INT NOT NULL DEFAULT 0', 'deposit_cents' => 'INT NOT NULL DEFAULT 0', 'deposit_paid_cents' => 'INT NOT NULL DEFAULT 0',
        'policy_accepted_at' => 'DATETIME', 'policy_text_snapshot' => 'TEXT',
        'public_token_hash' => 'VARCHAR(64)', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL', 'cancelled_at' => 'DATETIME', 'cancel_reason' => 'VARCHAR(200)',
        'no_show_at' => 'DATETIME', 'no_show_reason' => 'VARCHAR(200)',
        'deposit_required_percent' => 'INT', 'waitlist_offer_id' => 'INT',
        'deposit_outcome' => 'VARCHAR(30)', 'deposit_outcome_cents' => 'INT NOT NULL DEFAULT 0',
    ],
    'appointment_services' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'appointment_id' => 'INT NOT NULL',
        'service_id' => 'INT', 'name_snapshot' => 'VARCHAR(160) NOT NULL',
        'price_cents' => 'INT NOT NULL DEFAULT 0', 'duration_min' => 'INT NOT NULL DEFAULT 0',
        'prep_min' => 'INT NOT NULL DEFAULT 0',
    ],
    'waitlist' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT',
        'name' => 'VARCHAR(160) NOT NULL',
        'phone' => 'VARCHAR(40) NOT NULL', 'service_id' => 'INT', 'service_ids' => 'VARCHAR(255)',
        'professional_id' => 'INT', 'preferred_weekdays' => 'VARCHAR(30)',
        'time_from' => 'VARCHAR(5)', 'time_to' => 'VARCHAR(5)',
        'earliest_date' => 'VARCHAR(10)', 'latest_date' => 'VARCHAR(10)',
        'notes' => 'VARCHAR(255)', 'source' => "VARCHAR(20) NOT NULL DEFAULT 'public'",
        'public_token_hash' => 'VARCHAR(64) UNIQUE',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'waiting'", 'created_at' => 'DATETIME NOT NULL',
        'cancelled_at' => 'DATETIME', 'accepted_appointment_id' => 'INT',
    ],
    'waitlist_offers' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'waitlist_id' => 'INT NOT NULL',
        'professional_id' => 'INT NOT NULL', 'service_ids' => 'VARCHAR(255) NOT NULL',
        'starts_at' => 'DATETIME NOT NULL', 'block_ends_at' => 'DATETIME NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'offered'",
        'public_token_hash' => 'VARCHAR(64) NOT NULL UNIQUE',
        'expires_at' => 'DATETIME NOT NULL', 'appointment_id' => 'INT',
        'source_appointment_id' => 'INT', 'created_at' => 'DATETIME NOT NULL',
        'resolved_at' => 'DATETIME', 'notified_at' => 'DATETIME',
        'notification_channel' => "VARCHAR(30) NOT NULL DEFAULT 'simulated_whatsapp'",
    ],
    'client_profiles' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL UNIQUE',
        'lash_set' => 'VARCHAR(120)', 'lash_curl' => 'VARCHAR(40)',
        'lash_length' => 'VARCHAR(60)', 'lash_thickness' => 'VARCHAR(40)',
        'lash_mapping' => 'VARCHAR(255)', 'lash_adhesive' => 'VARCHAR(160)',
        'maintenance_days' => 'INT',
        'hair_formula' => 'TEXT', 'hair_tones' => 'VARCHAR(255)',
        'hair_proportions' => 'VARCHAR(255)', 'hair_developer' => 'VARCHAR(120)',
        'hair_processing_min' => 'INT',
        'notes_visible' => 'TEXT', 'notes_internal' => 'TEXT',
        'updated_by' => 'INT', 'updated_at' => 'DATETIME NOT NULL',
    ],
    'client_visits' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'appointment_id' => 'INT UNIQUE', 'professional_id' => 'INT',
        'service_label' => 'VARCHAR(255)', 'visit_at' => 'DATETIME NOT NULL',
        'lash_set' => 'VARCHAR(120)', 'lash_curl' => 'VARCHAR(40)',
        'lash_length' => 'VARCHAR(60)', 'lash_thickness' => 'VARCHAR(40)',
        'lash_mapping' => 'VARCHAR(255)', 'lash_adhesive' => 'VARCHAR(160)',
        'hair_formula' => 'TEXT', 'hair_tones' => 'VARCHAR(255)',
        'hair_proportions' => 'VARCHAR(255)', 'hair_developer' => 'VARCHAR(120)',
        'hair_processing_min' => 'INT', 'products_used' => 'TEXT',
        'notes_visible' => 'TEXT', 'notes_internal' => 'TEXT',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'consent_templates' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'kind' => 'VARCHAR(30) NOT NULL',
        'version' => 'INT NOT NULL', 'title' => 'VARCHAR(180) NOT NULL', 'body' => 'TEXT NOT NULL',
        'active' => 'INT NOT NULL DEFAULT 1', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL',
        '_unique' => 'UNIQUE (tenant_id, kind, version)',
    ],
    'client_consents' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'appointment_id' => 'INT', 'template_id' => 'INT', 'kind' => 'VARCHAR(30) NOT NULL',
        'version' => 'INT NOT NULL', 'title_snapshot' => 'VARCHAR(180) NOT NULL',
        'body_snapshot' => 'TEXT NOT NULL', 'status' => 'VARCHAR(20) NOT NULL',
        'patch_status' => 'VARCHAR(20)', 'channel' => 'VARCHAR(30) NOT NULL',
        'ip' => 'VARCHAR(60)', 'user_agent' => 'VARCHAR(250)',
        'recorded_by' => 'INT', 'recorded_at' => 'DATETIME NOT NULL',
        'revoked_at' => 'DATETIME', 'revoke_reason' => 'VARCHAR(255)',
    ],
    'client_photos' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'visit_id' => 'INT', 'appointment_id' => 'INT', 'consent_id' => 'INT',
        'storage_name' => 'VARCHAR(120) NOT NULL UNIQUE', 'mime' => 'VARCHAR(60) NOT NULL',
        'public_allowed' => 'INT NOT NULL DEFAULT 0',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL', 'revoked_at' => 'DATETIME',
    ],
    'client_risk_events' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'appointment_id' => 'INT', 'type' => 'VARCHAR(30) NOT NULL',
        'amount_cents' => 'INT NOT NULL DEFAULT 0', 'reason' => 'VARCHAR(255)',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'followup_tasks' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'appointment_id' => 'INT', 'professional_id' => 'INT',
        'type' => 'VARCHAR(30) NOT NULL', 'due_at' => 'DATETIME NOT NULL',
        'suggested_date' => 'VARCHAR(10)', 'status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'channel' => "VARCHAR(30) NOT NULL DEFAULT 'simulated_whatsapp'",
        'note' => 'VARCHAR(255)', 'created_at' => 'DATETIME NOT NULL',
        'resolved_at' => 'DATETIME', 'resolved_by' => 'INT',
        '_unique' => 'UNIQUE (appointment_id, type)',
    ],
    'stock_items' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'name' => 'VARCHAR(160) NOT NULL',
        'kind' => "VARCHAR(20) NOT NULL DEFAULT 'use'", 'unit' => "VARCHAR(30) NOT NULL DEFAULT 'unidad'",
        'qty' => 'INT NOT NULL DEFAULT 0', 'min_qty' => 'INT NOT NULL DEFAULT 0',
        'active' => 'INT NOT NULL DEFAULT 1', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
    ],
    'stock_movements' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'stock_item_id' => 'INT NOT NULL',
        'delta_qty' => 'INT NOT NULL', 'type' => 'VARCHAR(30) NOT NULL',
        'reason' => 'VARCHAR(255) NOT NULL', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL',
    ],

    'sales' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'appointment_id' => 'INT UNIQUE', 'client_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'open'",
        'subtotal_cents' => 'INT NOT NULL DEFAULT 0', 'discount_cents' => 'INT NOT NULL DEFAULT 0',
        'tip_cents' => 'INT NOT NULL DEFAULT 0', 'deposit_applied_cents' => 'INT NOT NULL DEFAULT 0', 'credit_applied_cents' => 'INT NOT NULL DEFAULT 0',
        'total_due_cents' => 'INT NOT NULL DEFAULT 0', 'collected_cents' => 'INT NOT NULL DEFAULT 0',
        'balance_cents' => 'INT NOT NULL DEFAULT 0',
        'discount_authorized_by' => 'INT', 'discount_reason' => 'VARCHAR(200)',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL', 'closed_at' => 'DATETIME',
        'voided_at' => 'DATETIME', 'void_reason' => 'VARCHAR(200)', 'voided_by' => 'INT',
    ],
    'sale_items' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'sale_id' => 'INT NOT NULL',
        'kind' => "VARCHAR(20) NOT NULL DEFAULT 'service'", 'name_snapshot' => 'VARCHAR(160) NOT NULL',
        'qty' => 'INT NOT NULL DEFAULT 1', 'unit_cents' => 'INT NOT NULL DEFAULT 0',
        'total_cents' => 'INT NOT NULL DEFAULT 0',
    ],
    'sale_payments' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'sale_id' => 'INT NOT NULL',
        'method' => 'VARCHAR(20) NOT NULL', 'amount_cents' => 'INT NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'approved'",
        'idempotency_key' => 'VARCHAR(100) NOT NULL UNIQUE', 'external_ref' => 'VARCHAR(120)',
        'proof_status' => "VARCHAR(30) NOT NULL DEFAULT 'not_required'",
        'proof_storage_name' => 'VARCHAR(120)', 'proof_mime' => 'VARCHAR(80)',
        'proof_original_name' => 'VARCHAR(255)', 'proof_size' => 'INT',
        'proof_reason' => 'VARCHAR(255)', 'proof_authorized_by' => 'INT',
        'proof_verified_by' => 'INT', 'proof_verified_at' => 'DATETIME',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL', 'received_at' => 'DATETIME',
    ],
    'client_credits' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT NOT NULL',
        'appointment_id' => 'INT', 'sale_id' => 'INT',
        'type' => 'VARCHAR(30) NOT NULL', 'amount_cents' => 'INT NOT NULL',
        'remaining_cents' => 'INT NOT NULL DEFAULT 0', 'origin' => 'VARCHAR(255) NOT NULL',
        'expires_at' => 'DATETIME', 'idempotency_key' => 'VARCHAR(160) NOT NULL UNIQUE',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'payment_links' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'sale_id' => 'INT NOT NULL',
        'token_hash' => 'VARCHAR(64) NOT NULL UNIQUE', 'amount_cents' => 'INT NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'waiting'",
        'idempotency_key' => 'VARCHAR(100) NOT NULL UNIQUE', 'expires_at' => 'DATETIME NOT NULL',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL', 'resolved_at' => 'DATETIME',
    ],
    'cash_sessions' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'branch_id' => 'INT',
        'business_date' => 'VARCHAR(10) NOT NULL', 'opening_cents' => 'INT NOT NULL DEFAULT 0',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'open'",
        'opened_by' => 'INT', 'opened_at' => 'DATETIME NOT NULL',
        'counted_cents' => 'INT', 'expected_cents' => 'INT', 'difference_cents' => 'INT',
        'close_reason' => 'VARCHAR(200)', 'closed_by' => 'INT', 'closed_at' => 'DATETIME',
        '_unique' => 'UNIQUE (tenant_id, business_date)',
    ],
    'cash_movements' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'cash_session_id' => 'INT',
        'business_date' => 'VARCHAR(10) NOT NULL', 'direction' => 'VARCHAR(10) NOT NULL',
        'type' => 'VARCHAR(40) NOT NULL', 'method' => 'VARCHAR(20) NOT NULL',
        'amount_cents' => 'INT NOT NULL', 'category' => 'VARCHAR(80)', 'reason' => 'VARCHAR(200)',
        'sale_payment_id' => 'INT UNIQUE', 'team_payment_id' => 'INT UNIQUE',
        'idempotency_key' => 'VARCHAR(100) UNIQUE', 'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'agreements' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'type' => 'VARCHAR(20) NOT NULL', 'service_percent_bp' => 'INT NOT NULL DEFAULT 0',
        'product_percent_bp' => 'INT NOT NULL DEFAULT 0', 'fixed_cents' => 'INT NOT NULL DEFAULT 0',
        'rent_cents' => 'INT NOT NULL DEFAULT 0', 'period' => "VARCHAR(20) NOT NULL DEFAULT 'monthly'",
        'pay_day' => 'INT NOT NULL DEFAULT 1', 'valid_from' => 'VARCHAR(10) NOT NULL',
        'valid_to' => 'VARCHAR(10)', 'supplies_by' => "VARCHAR(20) NOT NULL DEFAULT 'salon'",
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'attendance' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'work_date' => 'VARCHAR(10) NOT NULL', 'status' => 'VARCHAR(20) NOT NULL',
        'note' => 'VARCHAR(200)', 'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
        '_unique' => 'UNIQUE (tenant_id, professional_id, work_date)',
    ],
    'ledger_entries' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'agreement_id' => 'INT', 'entry_date' => 'VARCHAR(10) NOT NULL',
        'type' => 'VARCHAR(40) NOT NULL', 'amount_cents' => 'INT NOT NULL',
        'sale_id' => 'INT', 'sale_payment_id' => 'INT', 'description' => 'VARCHAR(200)',
        'service_base_cents' => 'INT NOT NULL DEFAULT 0', 'product_base_cents' => 'INT NOT NULL DEFAULT 0',
        'service_commission_cents' => 'INT NOT NULL DEFAULT 0',
        'product_commission_cents' => 'INT NOT NULL DEFAULT 0',
        'service_percent_bp' => 'INT NOT NULL DEFAULT 0', 'product_percent_bp' => 'INT NOT NULL DEFAULT 0',
        'idempotency_key' => 'VARCHAR(120) UNIQUE', 'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'team_payments' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'type' => 'VARCHAR(20) NOT NULL', 'amount_cents' => 'INT NOT NULL',
        'method' => 'VARCHAR(20) NOT NULL', 'paid_date' => 'VARCHAR(10) NOT NULL',
        'reason' => 'VARCHAR(200)', 'idempotency_key' => 'VARCHAR(100) NOT NULL UNIQUE',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'payroll_periods' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'professional_id' => 'INT NOT NULL',
        'period_start' => 'VARCHAR(10) NOT NULL', 'period_end' => 'VARCHAR(10) NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'closed'", 'snapshot_json' => 'TEXT',
        'closed_by' => 'INT', 'closed_at' => 'DATETIME NOT NULL',
        '_unique' => 'UNIQUE (tenant_id, professional_id, period_start, period_end)',
    ],
    'notifications' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'user_id' => 'INT', 'role' => 'VARCHAR(20)',
        'professional_id' => 'INT', 'type' => 'VARCHAR(40) NOT NULL',
        'title' => 'VARCHAR(160) NOT NULL', 'body' => 'TEXT', 'sale_id' => 'INT', 'appointment_id' => 'INT',
        'read_at' => 'DATETIME', 'created_at' => 'DATETIME NOT NULL',
    ],
    'panel_operations' => [
        'id' => 'PK', 'idempotency_key' => 'VARCHAR(160) NOT NULL UNIQUE',
        'operation' => 'VARCHAR(80) NOT NULL', 'tenant_id' => 'INT',
        'request_hash' => 'VARCHAR(64) NOT NULL', 'status_code' => 'INT NOT NULL',
        'response_json' => 'TEXT NOT NULL', 'created_at' => 'DATETIME NOT NULL',
    ],
    'panel_nonces' => [
        'nonce' => 'VARCHAR(160) PRIMARY KEY', 'created_at' => 'DATETIME NOT NULL',
    ],
    'job_runs' => [
        'id' => 'PK', 'job' => 'VARCHAR(60) NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'running'",
        'started_at' => 'DATETIME NOT NULL', 'finished_at' => 'DATETIME',
        'detail' => 'TEXT',
    ],
    'appointment_reminders' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'appointment_id' => 'INT NOT NULL',
        'kind' => 'VARCHAR(20) NOT NULL', 'due_at' => 'DATETIME NOT NULL',
        'status' => "VARCHAR(30) NOT NULL DEFAULT 'pending'",
        'channel' => "VARCHAR(30) NOT NULL DEFAULT 'simulated_whatsapp'",
        'created_at' => 'DATETIME NOT NULL', 'sent_at' => 'DATETIME',
        '_unique' => 'UNIQUE (appointment_id, kind)',
    ],

    // Rebanada 5: MercadoPago + WhatsApp preparados (fake en staging).
    'mp_connections' => [
        'tenant_id' => 'INT PRIMARY KEY',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'disconnected'",
        'provider_account_id' => 'VARCHAR(120)', 'scopes' => 'VARCHAR(255)',
        'access_token_enc' => 'TEXT', 'refresh_token_enc' => 'TEXT',
        'connection_mode' => "VARCHAR(20) NOT NULL DEFAULT 'manual'",
        'environment' => "VARCHAR(20) NOT NULL DEFAULT 'test'",
        'public_key' => 'VARCHAR(255)', 'webhook_secret_enc' => 'TEXT',
        'access_token_last4' => 'VARCHAR(4)', 'webhook_secret_last4' => 'VARCHAR(4)',
        'last_checked_at' => 'DATETIME', 'last_check_status' => 'VARCHAR(30)',
        'last_check_detail' => 'VARCHAR(255)',
        'token_expires_at' => 'DATETIME', 'connected_at' => 'DATETIME',
        'revoked_at' => 'DATETIME', 'last_error' => 'VARCHAR(255)',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
    ],
    // Servidor MCP de Mercado Pago: credenciales por tenant cifradas.
    'mp_mcp_connections' => [
        'tenant_id' => 'INT PRIMARY KEY',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'disconnected'",
        'mp_user_id' => 'VARCHAR(32)', 'application_id' => 'VARCHAR(32)',
        'public_key_enc' => 'TEXT', 'access_token_enc' => 'TEXT', 'client_secret_enc' => 'TEXT',
        'public_key_last4' => 'VARCHAR(4)', 'access_token_last4' => 'VARCHAR(4)', 'client_secret_last4' => 'VARCHAR(4)',
        'last_tested_at' => 'DATETIME', 'last_test_status' => 'VARCHAR(30)',
        'last_test_detail' => 'VARCHAR(255)',
        'tools_count' => 'INT', 'tools_json' => 'TEXT',
        'connected_at' => 'DATETIME', 'revoked_at' => 'DATETIME',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
    ],
    'mp_payment_intents' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'appointment_id' => 'INT', 'sale_id' => 'INT',
        'kind' => 'VARCHAR(20) NOT NULL', 'external_reference' => 'VARCHAR(160) NOT NULL UNIQUE',
        'preference_id' => 'VARCHAR(120)', 'payment_id' => 'VARCHAR(120)',
        'amount_cents' => 'INT NOT NULL', 'currency' => "VARCHAR(3) NOT NULL DEFAULT 'ARS'",
        'status' => "VARCHAR(30) NOT NULL DEFAULT 'pending'",
        'init_point' => 'VARCHAR(500)', 'public_token_hash' => 'VARCHAR(64) UNIQUE',
        'idempotency_key' => 'VARCHAR(160) NOT NULL UNIQUE',
        'expires_at' => 'DATETIME NOT NULL', 'refunded_cents' => 'INT NOT NULL DEFAULT 0',
        'metadata_json' => 'TEXT', 'created_by' => 'INT',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL', 'resolved_at' => 'DATETIME',
    ],
    'mp_webhook_events' => [
        'id' => 'PK', 'provider_event_id' => 'VARCHAR(160) NOT NULL UNIQUE',
        'tenant_id' => 'INT', 'topic' => 'VARCHAR(60)', 'resource_id' => 'VARCHAR(120)',
        'request_id' => 'VARCHAR(160)', 'signature_valid' => 'INT NOT NULL DEFAULT 0',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'received'",
        'payload_hash' => 'VARCHAR(64) NOT NULL', 'payload_json' => 'TEXT',
        'attempts' => 'INT NOT NULL DEFAULT 0', 'last_error' => 'VARCHAR(255)',
        'created_at' => 'DATETIME NOT NULL', 'processed_at' => 'DATETIME',
    ],
    'mp_refunds' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'intent_id' => 'INT NOT NULL',
        'amount_cents' => 'INT NOT NULL', 'status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'reason' => 'VARCHAR(255)', 'external_ref' => 'VARCHAR(160)',
        'idempotency_key' => 'VARCHAR(160) NOT NULL UNIQUE',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL', 'resolved_at' => 'DATETIME',
    ],
    'wa_settings' => [
        'tenant_id' => 'INT PRIMARY KEY',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'disconnected'",
        'sender_label' => "VARCHAR(160) NOT NULL DEFAULT 'Hostintiva'",
        'monthly_quota' => 'INT NOT NULL DEFAULT 1000',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
    ],
    'wa_templates' => [
        'id' => 'PK', 'name' => 'VARCHAR(80) NOT NULL', 'version' => 'INT NOT NULL DEFAULT 1',
        'language' => "VARCHAR(10) NOT NULL DEFAULT 'es_AR'", 'category' => "VARCHAR(20) NOT NULL DEFAULT 'utility'",
        'body' => 'TEXT NOT NULL', 'variables_json' => 'TEXT',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'draft'",
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
        '_unique' => 'UNIQUE (name, version, language)',
    ],
    'wa_contacts' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT',
        'phone_e164' => 'VARCHAR(30) NOT NULL',
        'opt_in_status' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        'opt_in_transactional' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        'opt_in_care' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        'opt_in_marketing' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        'opt_in_at' => 'DATETIME', 'opt_in_source' => 'VARCHAR(60)',
        'opt_out_at' => 'DATETIME', 'last_inbound_at' => 'DATETIME',
        'created_at' => 'DATETIME NOT NULL', 'updated_at' => 'DATETIME NOT NULL',
        '_unique' => 'UNIQUE (tenant_id, phone_e164)',
    ],
    'wa_outbox' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'client_id' => 'INT', 'appointment_id' => 'INT',
        'template_name' => 'VARCHAR(80)', 'template_version' => 'INT',
        'message_type' => "VARCHAR(20) NOT NULL DEFAULT 'template'",
        'to_phone' => 'VARCHAR(30) NOT NULL', 'body_rendered' => 'TEXT NOT NULL',
        'variables_json' => 'TEXT', 'status' => "VARCHAR(20) NOT NULL DEFAULT 'queued'",
        'provider_message_id' => 'VARCHAR(160) UNIQUE',
        'dedupe_key' => 'VARCHAR(180) NOT NULL UNIQUE',
        'attempts' => 'INT NOT NULL DEFAULT 0', 'max_attempts' => 'INT NOT NULL DEFAULT 3',
        'scheduled_at' => 'DATETIME NOT NULL', 'next_attempt_at' => 'DATETIME NOT NULL',
        'last_error' => 'VARCHAR(255)', 'manual_task_id' => 'INT',
        'created_at' => 'DATETIME NOT NULL', 'sent_at' => 'DATETIME',
        'delivered_at' => 'DATETIME', 'read_at' => 'DATETIME', 'failed_at' => 'DATETIME',
    ],
    'wa_webhook_events' => [
        'id' => 'PK', 'provider_event_id' => 'VARCHAR(180) NOT NULL UNIQUE',
        'tenant_id' => 'INT', 'event_type' => 'VARCHAR(60)',
        'signature_valid' => 'INT NOT NULL DEFAULT 0',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'received'",
        'payload_hash' => 'VARCHAR(64) NOT NULL', 'payload_json' => 'TEXT',
        'created_at' => 'DATETIME NOT NULL', 'processed_at' => 'DATETIME',
    ],
    'wa_inbound_messages' => [
        'id' => 'PK', 'tenant_id' => 'INT', 'client_id' => 'INT',
        'phone_e164' => 'VARCHAR(30) NOT NULL', 'provider_message_id' => 'VARCHAR(160) NOT NULL UNIQUE',
        'message_type' => 'VARCHAR(30)', 'body' => 'TEXT',
        'received_at' => 'DATETIME NOT NULL', 'created_at' => 'DATETIME NOT NULL',
    ],
    'integration_tasks' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'type' => 'VARCHAR(40) NOT NULL',
        'title' => 'VARCHAR(180) NOT NULL', 'body' => 'TEXT',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'appointment_id' => 'INT', 'client_id' => 'INT', 'sale_id' => 'INT',
        'dedupe_key' => 'VARCHAR(180) NOT NULL UNIQUE',
        'created_at' => 'DATETIME NOT NULL', 'resolved_at' => 'DATETIME', 'resolved_by' => 'INT',
    ],
    'service_catalog_photos' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'service_id' => 'INT',
        'appointment_id' => 'INT UNIQUE', 'client_id' => 'INT', 'client_photo_id' => 'INT',
        'storage_name' => 'VARCHAR(120) NOT NULL UNIQUE', 'mime' => 'VARCHAR(60) NOT NULL',
        'source' => "VARCHAR(20) NOT NULL DEFAULT 'appointment'",
        'caption' => 'VARCHAR(255)',
        'client_approved_at' => 'DATETIME', 'client_rejected_at' => 'DATETIME',
        'owner_status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'moderated_by' => 'INT', 'moderated_at' => 'DATETIME', 'revoked_at' => 'DATETIME',
        'created_by' => 'INT', 'created_at' => 'DATETIME NOT NULL',
    ],
    'service_reviews' => [
        'id' => 'PK', 'tenant_id' => 'INT NOT NULL', 'service_id' => 'INT',
        'appointment_id' => 'INT NOT NULL UNIQUE', 'client_id' => 'INT NOT NULL',
        'stars' => 'INT NOT NULL', 'comment' => 'VARCHAR(500)',
        'client_first_name' => 'VARCHAR(80) NOT NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
        'moderated_by' => 'INT', 'moderated_at' => 'DATETIME',
        'created_at' => 'DATETIME NOT NULL',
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
        ['sales', 'idx_sales_tenant_created', 'tenant_id, created_at'],
        ['sale_payments', 'idx_sale_payments_sale', 'sale_id, status'],
        ['client_credits', 'idx_client_credits_client', 'tenant_id, client_id, created_at'],
        ['sale_payments', 'idx_sale_payments_proof', 'tenant_id, method, proof_status'],
        ['cash_movements', 'idx_cash_tenant_date', 'tenant_id, business_date'],
        ['agreements', 'idx_agreements_pro_from', 'professional_id, valid_from'],
        ['ledger_entries', 'idx_ledger_pro_date', 'professional_id, entry_date'],
        ['team_payments', 'idx_team_payments_pro_date', 'professional_id, paid_date'],
        ['client_profiles', 'idx_profiles_tenant_client', 'tenant_id, client_id'],
        ['client_visits', 'idx_visits_tenant_client', 'tenant_id, client_id, visit_at'],
        ['client_consents', 'idx_consents_tenant_client', 'tenant_id, client_id, kind, recorded_at'],
        ['client_photos', 'idx_photos_tenant_client', 'tenant_id, client_id'],
        ['waitlist', 'idx_waitlist_tenant_status', 'tenant_id, status, created_at'],
        ['waitlist_offers', 'idx_wait_offers_status', 'tenant_id, status, expires_at'],
        ['waitlist_offers', 'idx_wait_offers_slot', 'tenant_id, professional_id, starts_at'],
        ['followup_tasks', 'idx_followups_due', 'tenant_id, status, due_at'],
        ['stock_items', 'idx_stock_tenant', 'tenant_id, active, name'],
        ['stock_movements', 'idx_stock_movements_item', 'tenant_id, stock_item_id, created_at'],
        ['job_runs', 'idx_job_runs_job_started', 'job, started_at'],
        ['appointment_reminders', 'idx_reminders_due', 'status, due_at'],
        ['panel_operations', 'idx_panel_ops_tenant', 'tenant_id, created_at'],
        ['mp_payment_intents', 'idx_mp_intents_tenant_status', 'tenant_id, status, created_at'],
        ['mp_payment_intents', 'idx_mp_intents_payment', 'payment_id'],
        ['mp_webhook_events', 'idx_mp_webhooks_status', 'status, created_at'],
        ['wa_contacts', 'idx_wa_contacts_client', 'tenant_id, client_id'],
        ['wa_outbox', 'idx_wa_outbox_due', 'status, next_attempt_at'],
        ['wa_outbox', 'idx_wa_outbox_tenant', 'tenant_id, created_at'],
        ['wa_inbound_messages', 'idx_wa_inbound_phone', 'phone_e164, received_at'],
        ['integration_tasks', 'idx_integration_tasks_tenant', 'tenant_id, status, created_at'],
        ['appointments', 'idx_appt_tenant_status_start', 'tenant_id, status, starts_at'],
        ['appointments', 'idx_appt_prof_status_start', 'professional_id, status, starts_at'],
        ['appointments', 'idx_appt_client_start', 'tenant_id, client_id, starts_at'],
        ['wa_outbox', 'idx_wa_outbox_tenant_status', 'tenant_id, status, created_at'],
        ['mp_payment_intents', 'idx_mp_intents_tenant_kind', 'tenant_id, kind, status, created_at'],
        ['ledger_entries', 'idx_ledger_tenant_pro_date', 'tenant_id, professional_id, entry_date'],
        ['team_payments', 'idx_team_pay_tenant_pro_date', 'tenant_id, professional_id, paid_date'],
        ['clients', 'idx_clients_tenant_name', 'tenant_id, name'],
        ['service_catalog_photos', 'idx_catalog_tenant_service', 'tenant_id, service_id, owner_status'],
        ['service_reviews', 'idx_reviews_tenant_service', 'tenant_id, service_id, status'],

    ];
    foreach ($idx as [$t, $n, $c]) {
        $out[] = $mysql ? "CREATE INDEX $n ON $t ($c)" : "CREATE INDEX IF NOT EXISTS $n ON $t ($c)";
    }
    return $out;
}

function migrate(): void
{
    $mysql = is_mysql();
    // Columnas agregadas en rebanadas 2 y 3 sobre tablas existentes.
    // En instalación nueva las crea schema_ddl; acá se tolera duplicado.
    $int = $mysql ? 'BIGINT' : 'INTEGER';
    $addedColumns = [
        'tenants' => [
            'external_id' => 'VARCHAR(120)', 'plan' => 'VARCHAR(60)',
            'status_reason' => 'VARCHAR(255)', 'status_changed_at' => 'DATETIME',
        ],
        'appointments' => [
            'deposit_paid_cents' => "$int NOT NULL DEFAULT 0",
            'no_show_at' => 'DATETIME', 'no_show_reason' => 'VARCHAR(200)',
            'deposit_required_percent' => $int, 'waitlist_offer_id' => $int,
            'deposit_outcome' => 'VARCHAR(30)', 'deposit_outcome_cents' => "$int NOT NULL DEFAULT 0",
        ],
        'salon_settings' => [
            'no_show_threshold' => "$int NOT NULL DEFAULT 1",
            'no_show_deposit_percent' => "$int NOT NULL DEFAULT 100",
            'followup_hours' => "$int NOT NULL DEFAULT 48",
            'guarantee_days' => "$int NOT NULL DEFAULT 7",
        ],
        'services' => ['maintenance_cycle_days' => "$int NOT NULL DEFAULT 0"],
        'clients' => ['notes_visible' => 'TEXT', 'anonymized_at' => 'DATETIME',
            'credit_cents' => "$int NOT NULL DEFAULT 0"],
        'sales' => ['credit_applied_cents' => "$int NOT NULL DEFAULT 0"],
        'sale_payments' => [
            'proof_status' => "VARCHAR(30) NOT NULL DEFAULT 'not_required'",
            'proof_storage_name' => 'VARCHAR(120)', 'proof_mime' => 'VARCHAR(80)',
            'proof_original_name' => 'VARCHAR(255)', 'proof_size' => $int,
            'proof_reason' => 'VARCHAR(255)', 'proof_authorized_by' => $int,
            'proof_verified_by' => $int, 'proof_verified_at' => 'DATETIME',
        ],
        'ledger_entries' => [
            'service_base_cents' => "$int NOT NULL DEFAULT 0",
            'product_base_cents' => "$int NOT NULL DEFAULT 0",
            'service_commission_cents' => "$int NOT NULL DEFAULT 0",
            'product_commission_cents' => "$int NOT NULL DEFAULT 0",
            'service_percent_bp' => "$int NOT NULL DEFAULT 0",
            'product_percent_bp' => "$int NOT NULL DEFAULT 0",
        ],
        'mp_connections' => [
            'connection_mode' => "VARCHAR(20) NOT NULL DEFAULT 'manual'",
            'environment' => "VARCHAR(20) NOT NULL DEFAULT 'test'",
            'public_key' => 'VARCHAR(255)', 'webhook_secret_enc' => 'TEXT',
            'access_token_last4' => 'VARCHAR(4)', 'webhook_secret_last4' => 'VARCHAR(4)',
            'last_checked_at' => 'DATETIME', 'last_check_status' => 'VARCHAR(30)',
            'last_check_detail' => 'VARCHAR(255)',
        ],
        'mp_mcp_connections' => [
            'client_secret_enc' => 'TEXT', 'client_secret_last4' => 'VARCHAR(4)',
        ],
        'wa_contacts' => [
            'opt_in_transactional' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
            'opt_in_care' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
            'opt_in_marketing' => "VARCHAR(20) NOT NULL DEFAULT 'unknown'",
        ],
        'waitlist' => [
            'client_id' => $int, 'service_ids' => 'VARCHAR(255)',
            'preferred_weekdays' => 'VARCHAR(30)', 'time_from' => 'VARCHAR(5)',
            'time_to' => 'VARCHAR(5)', 'earliest_date' => 'VARCHAR(10)',
            'latest_date' => 'VARCHAR(10)', 'notes' => 'VARCHAR(255)',
            'source' => "VARCHAR(20) NOT NULL DEFAULT 'public'",
            'public_token_hash' => 'VARCHAR(64)', 'cancelled_at' => 'DATETIME',
            'accepted_appointment_id' => $int,
        ],
    ];
    foreach ($addedColumns as $table => $columns) {
        foreach ($columns as $column => $definition) {
            try { db()->exec("ALTER TABLE $table ADD COLUMN $column $definition"); }
            catch (PDOException) { /* tabla nueva o columna ya presente */ }
        }
    }
    foreach (schema_ddl($mysql) as $sql) {
        try { db()->exec($sql); }
        catch (PDOException $ex) {
            if ($mysql && str_contains($ex->getMessage(), 'Duplicate key name')) continue;
            throw $ex;
        }
    }
    // Créditos anteriores a la migración 007: pasan al libro con origen honesto.
    try {
        $legacy = all('SELECT id, tenant_id, credit_cents FROM clients WHERE credit_cents > 0');
        foreach ($legacy as $c) {
            $idem = 'legacy-credit-client-' . (int)$c['id'];
            if (one('SELECT id FROM client_credits WHERE idempotency_key = ?', [$idem])) continue;
            $entries = one('SELECT COALESCE(SUM(amount_cents),0) AS total FROM client_credits WHERE tenant_id = ? AND client_id = ?',
                [$c['tenant_id'], $c['id']]);
            $missing = (int)$c['credit_cents'] - (int)$entries['total'];
            if ($missing <= 0) continue;
            q('INSERT INTO client_credits (tenant_id,client_id,type,amount_cents,remaining_cents,origin,idempotency_key,created_at)
               VALUES (?,?,?,?,?,?,?,?)',
                [$c['tenant_id'], $c['id'], 'grant', $missing, $missing,
                 'Crédito anterior registrado en ficha (origen no detallado)', $idem, now_str()]);
        }
    } catch (PDOException) { /* instalación nueva: client_credits recién creada */ }
    // Consentimiento WhatsApp granular (migración 009): el opt-in genérico
    // histórico solo vale para transaccionales; seguimiento/mantenimiento y
    // promociones requieren su propio opt-in. La baja corta todo.
    try {
        db()->exec("UPDATE wa_contacts SET opt_in_transactional = 'opted_in'
                    WHERE opt_in_status = 'opted_in' AND opt_in_transactional = 'unknown'");
        db()->exec("UPDATE wa_contacts SET opt_in_transactional = 'opted_out',
                    opt_in_care = 'opted_out', opt_in_marketing = 'opted_out'
                    WHERE opt_in_status = 'opted_out'");
    } catch (PDOException) { /* instalación nueva */ }
    try { db()->exec('CREATE UNIQUE INDEX idx_tenants_external ON tenants (external_id)'); }
    catch (PDOException) { /* ya existe */ }
}

