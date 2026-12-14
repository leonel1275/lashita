-- P2 simulación mes: crédito visible, comprobante de transferencia, desglose mixto.
CREATE TABLE IF NOT EXISTS client_credits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT NOT NULL, client_id BIGINT NOT NULL,
  appointment_id BIGINT NULL, sale_id BIGINT NULL,
  type VARCHAR(30) NOT NULL, amount_cents BIGINT NOT NULL,
  remaining_cents BIGINT NOT NULL DEFAULT 0, origin VARCHAR(255) NOT NULL,
  expires_at DATETIME NULL, idempotency_key VARCHAR(160) NOT NULL UNIQUE,
  created_by BIGINT NULL, created_at DATETIME NOT NULL,
  INDEX idx_client_credits_client (tenant_id, client_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE sales ADD COLUMN credit_applied_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE sale_payments ADD COLUMN proof_status VARCHAR(30) NOT NULL DEFAULT 'not_required';
ALTER TABLE sale_payments ADD COLUMN proof_storage_name VARCHAR(120) NULL;
ALTER TABLE sale_payments ADD COLUMN proof_mime VARCHAR(80) NULL;
ALTER TABLE sale_payments ADD COLUMN proof_original_name VARCHAR(255) NULL;
ALTER TABLE sale_payments ADD COLUMN proof_size BIGINT NULL;
ALTER TABLE sale_payments ADD COLUMN proof_reason VARCHAR(255) NULL;
ALTER TABLE sale_payments ADD COLUMN proof_authorized_by BIGINT NULL;
ALTER TABLE sale_payments ADD COLUMN proof_verified_by BIGINT NULL;
ALTER TABLE sale_payments ADD COLUMN proof_verified_at DATETIME NULL;
ALTER TABLE ledger_entries ADD COLUMN service_base_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ledger_entries ADD COLUMN product_base_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ledger_entries ADD COLUMN service_commission_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ledger_entries ADD COLUMN product_commission_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ledger_entries ADD COLUMN service_percent_bp BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ledger_entries ADD COLUMN product_percent_bp BIGINT NOT NULL DEFAULT 0;
INSERT INTO client_credits (tenant_id,client_id,type,amount_cents,remaining_cents,origin,idempotency_key,created_at)
SELECT tenant_id,id,'grant',credit_cents,credit_cents,
       'Crédito anterior registrado en ficha (origen no detallado)',
       CONCAT('legacy-credit-client-',id), NOW()
FROM clients WHERE credit_cents > 0
ON DUPLICATE KEY UPDATE id = id;
