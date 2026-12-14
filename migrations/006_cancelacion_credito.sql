-- QA 20 casos peluquería: resultado económico de la seña al cancelar.
ALTER TABLE clients ADD COLUMN credit_cents BIGINT NOT NULL DEFAULT 0;
ALTER TABLE appointments ADD COLUMN deposit_outcome VARCHAR(30) NULL;
ALTER TABLE appointments ADD COLUMN deposit_outcome_cents BIGINT NOT NULL DEFAULT 0;
