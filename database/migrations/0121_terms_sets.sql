-- Terms library: global sets (one default per document kind), plus at most one set per
-- client and per organization. Documents keep their own copy (terms + terms_snapshot=1),
-- so later library edits never rewrite a document that was already issued.
CREATE TABLE IF NOT EXISTS terms_sets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    scope ENUM('global','organization','client') NOT NULL,
    organization_id INT NULL,
    client_id INT NULL,
    default_for ENUM('regular','long_term','on_demand') NULL,
    archived_at DATETIME NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_terms_sets_default (default_for),
    UNIQUE KEY uq_terms_sets_client (client_id),
    UNIQUE KEY uq_terms_sets_organization (organization_id),
    INDEX idx_terms_sets_scope (scope, archived_at),
    CONSTRAINT fk_terms_sets_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
    CONSTRAINT fk_terms_sets_organization FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE quotes
    ADD COLUMN terms_set_id INT NULL,
    ADD COLUMN terms_snapshot TINYINT(1) NOT NULL DEFAULT 0,
    ADD CONSTRAINT fk_quotes_terms_set FOREIGN KEY (terms_set_id) REFERENCES terms_sets(id) ON DELETE SET NULL;

ALTER TABLE contracts
    ADD COLUMN terms_set_id INT NULL,
    ADD COLUMN terms_snapshot TINYINT(1) NOT NULL DEFAULT 0,
    ADD CONSTRAINT fk_contracts_terms_set FOREIGN KEY (terms_set_id) REFERENCES terms_sets(id) ON DELETE SET NULL;

ALTER TABLE invoices
    ADD COLUMN terms_set_id INT NULL,
    ADD COLUMN terms_snapshot TINYINT(1) NOT NULL DEFAULT 0,
    ADD CONSTRAINT fk_invoices_terms_set FOREIGN KEY (terms_set_id) REFERENCES terms_sets(id) ON DELETE SET NULL;
