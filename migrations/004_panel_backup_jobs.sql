-- Rebanada 4: Panel Gestor + backup + jobs. Referencia; la migración real
-- la aplica src/schema.php::migrate() (portable MySQL/MariaDB y SQLite).
ALTER TABLE tenants ADD COLUMN external_id VARCHAR(120) NULL;
ALTER TABLE tenants ADD COLUMN plan VARCHAR(60) NULL;
ALTER TABLE tenants ADD COLUMN status_reason VARCHAR(255) NULL;
ALTER TABLE tenants ADD COLUMN status_changed_at DATETIME NULL;
CREATE UNIQUE INDEX idx_tenants_external ON tenants (external_id);

CREATE TABLE IF NOT EXISTS panel_operations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  idempotency_key VARCHAR(160) NOT NULL UNIQUE,
  operation VARCHAR(80) NOT NULL,
  tenant_id BIGINT NULL,
  request_hash VARCHAR(64) NOT NULL,
  status_code INT NOT NULL,
  response_json TEXT NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS panel_nonces (
  nonce VARCHAR(160) PRIMARY KEY,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS job_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job VARCHAR(60) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'running',
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  detail TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS appointment_reminders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT NOT NULL,
  appointment_id BIGINT NOT NULL,
  kind VARCHAR(20) NOT NULL,
  due_at DATETIME NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'pending',
  channel VARCHAR(30) NOT NULL DEFAULT 'simulated_whatsapp',
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  UNIQUE (appointment_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
