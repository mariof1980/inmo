-- Esquema Multi-Empresa (Multi-Tenant) - Facturador Electrónico ARCA
-- Compatible con MariaDB 10.6+ / 12.x y MySQL 8.0+

SET NAMES utf8mb4;
SET time_zone = '-03:00';

CREATE TABLE IF NOT EXISTS companies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(80) NOT NULL,
    emisor_razon_social VARCHAR(200) NOT NULL,
    emisor_cuit VARCHAR(11) NOT NULL DEFAULT '',
    emisor_condicion_iva ENUM('RI', 'MONOTRIBUTO') NOT NULL DEFAULT 'RI',
    emisor_domicilio VARCHAR(255) NOT NULL DEFAULT '',
    emisor_ingresos_brutos VARCHAR(60) NOT NULL DEFAULT '',
    emisor_inicio_actividades DATE NULL,
    arca_pto_vta INT UNSIGNED NOT NULL DEFAULT 2,
    arca_concepto_default TINYINT UNSIGNED NOT NULL DEFAULT 2,
    arca_alicuota_iva_default DECIMAL(5,2) NOT NULL DEFAULT 21.00,
    arca_mode ENUM('simulacion', 'homologacion', 'produccion') NOT NULL DEFAULT 'simulacion',
    arca_cert_path VARCHAR(255) NULL,
    arca_key_path VARCHAR(255) NULL,
    arca_key_pass_enc TEXT NULL,
    smtp_host VARCHAR(180) NULL,
    smtp_port SMALLINT UNSIGNED NOT NULL DEFAULT 587,
    smtp_encryption ENUM('tls', 'ssl', 'none') NOT NULL DEFAULT 'tls',
    smtp_user VARCHAR(180) NULL,
    smtp_pass_enc TEXT NULL,
    smtp_from_email VARCHAR(180) NULL,
    smtp_from_name VARCHAR(150) NOT NULL DEFAULT 'Facturación',
    email_subject_tpl VARCHAR(255) NOT NULL DEFAULT 'Factura {tipo} {numero} - {emisor}',
    email_body_tpl TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_companies_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(180) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('superadmin', 'company_admin', 'operador') NOT NULL DEFAULT 'operador',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_company (company_id),
    CONSTRAINT fk_users_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS arca_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    mode ENUM('homologacion', 'produccion') NOT NULL,
    service VARCHAR(40) NOT NULL,
    token MEDIUMTEXT NOT NULL,
    sign TEXT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_arca_tokens_company_mode_service (company_id, mode, service),
    CONSTRAINT fk_arca_tokens_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    nombre VARCHAR(200) NOT NULL,
    razon_social VARCHAR(255) NOT NULL,
    cuit VARCHAR(11) NOT NULL,
    condicion_iva ENUM('IVA_RI', 'MONOTRIBUTO', 'EXENTO', 'CONSUMIDOR_FINAL', 'NO_CATEGORIZADO') NOT NULL DEFAULT 'IVA_RI',
    condicion_iva_arca_id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    domicilio_fiscal VARCHAR(255) NULL,
    nombre_contacto VARCHAR(200) NULL,
    emails TEXT NULL,
    telefono VARCHAR(120) NULL,
    padron_synced_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_clients_company_cuit (company_id, cuit),
    KEY idx_clients_company_nombre (company_id, nombre),
    CONSTRAINT fk_clients_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_aliases (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    alias_normalized VARCHAR(200) NOT NULL,
    alias_raw VARCHAR(200) NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_client_aliases_company_norm (company_id, alias_normalized),
    CONSTRAINT fk_client_aliases_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_client_aliases_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_batches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    sheet_name VARCHAR(120) NULL,
    grouping_mode ENUM('grouped', 'individual') NOT NULL DEFAULT 'grouped',
    periodo_label VARCHAR(60) NULL,
    fch_serv_desde DATE NULL,
    fch_serv_hasta DATE NULL,
    fch_vto_pago DATE NULL,
    status ENUM('preview', 'processing', 'completed', 'partial') NOT NULL DEFAULT 'preview',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_batches_company (company_id),
    CONSTRAINT fk_batches_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_batches_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NULL,
    client_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    idempotency_key VARCHAR(64) NOT NULL,
    arca_mode ENUM('simulacion', 'homologacion', 'produccion') NOT NULL,
    cbte_tipo TINYINT UNSIGNED NOT NULL,
    pto_vta INT UNSIGNED NOT NULL,
    cbte_nro BIGINT UNSIGNED NOT NULL,
    fecha_emision DATE NOT NULL,
    concepto TINYINT UNSIGNED NOT NULL DEFAULT 2,
    fch_serv_desde DATE NULL,
    fch_serv_hasta DATE NULL,
    fch_vto_pago DATE NULL,
    receptor_razon_social VARCHAR(255) NOT NULL,
    receptor_cuit VARCHAR(11) NOT NULL,
    receptor_condicion_iva VARCHAR(60) NOT NULL,
    receptor_condicion_iva_id TINYINT UNSIGNED NOT NULL,
    receptor_domicilio VARCHAR(255) NULL,
    imp_neto DECIMAL(14,2) NOT NULL,
    imp_iva DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    imp_total DECIMAL(14,2) NOT NULL,
    items_json LONGTEXT NOT NULL,
    cae VARCHAR(20) NOT NULL,
    cae_vto DATE NOT NULL,
    qr_url TEXT NOT NULL,
    arca_response_json LONGTEXT NULL,
    pdf_path VARCHAR(255) NULL,
    email_status ENUM('pending', 'sent', 'error', 'no_email') NOT NULL DEFAULT 'pending',
    email_recipients TEXT NULL,
    email_sent_at DATETIME NULL,
    email_error TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_invoices_company_idemp (company_id, idempotency_key),
    UNIQUE KEY uq_invoices_company_cbte (company_id, arca_mode, pto_vta, cbte_tipo, cbte_nro),
    KEY idx_invoices_company_fecha (company_id, fecha_emision),
    KEY idx_invoices_company_email (company_id, email_status),
    CONSTRAINT fk_invoices_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_invoices_batch FOREIGN KEY (batch_id) REFERENCES billing_batches(id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_client FOREIGN KEY (client_id) REFERENCES clients(id),
    CONSTRAINT fk_invoices_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    row_num INT UNSIGNED NOT NULL,
    fecha_item VARCHAR(30) NULL,
    empresa_raw VARCHAR(200) NOT NULL,
    client_id INT UNSIGNED NULL,
    firmantes VARCHAR(255) NULL,
    descripcion TEXT NOT NULL,
    cantidad DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    importe_unitario DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    importe_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    alicuota_iva DECIMAL(5,2) NOT NULL DEFAULT 21.00,
    selected TINYINT(1) NOT NULL DEFAULT 1,
    invoice_id INT UNSIGNED NULL,
    validation_warning VARCHAR(255) NULL,
    KEY idx_billing_items_company_batch (company_id, batch_id),
    CONSTRAINT fk_billing_items_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_billing_items_batch FOREIGN KEY (batch_id) REFERENCES billing_batches(id) ON DELETE CASCADE,
    CONSTRAINT fk_billing_items_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL,
    CONSTRAINT fk_billing_items_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    details TEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_company_created (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
