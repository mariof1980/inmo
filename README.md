# Facturador Electrónico ARCA Multi-Empresa (PHP 8.3 + MySQL)

Aplicación web multi-tenant en PHP 8.3 + MariaDB/MySQL diseñada para hosting compartido (Hostinger) que permite gestionar múltiples empresas aisladas, importar clientes y lotes desde Excel (`.xlsx`/`.csv`), emitir facturas electrónicas oficiales en **ARCA (ex-AFIP)**, generar PDFs con **Código QR reglamentario (RG 4892)**, descargar en `.zip` y enviar automáticamente por **SMTP**.

## Características principales
- **Multi-Empresa (Multi-Tenant):** panel global de `superadmin` para crear/suspender empresas y usuarios, con aislamiento estricto por `company_id` en base de datos, certificados (`storage/certs/company_{id}`) y PDFs (`storage/pdfs/company_{id}`).
- **Roles:** `superadmin`, `company_admin` (administra ARCA/SMTP y usuarios de su empresa) y `operador`.
- **Excel multi-hoja (`.xlsx` / `.csv`):** validación de CUIT (módulo 11), limpieza de múltiples correos por celda, reparación automática de columnas invertidas, alias de empresas y plantillas `.xlsx` descargables.
- **ARCA (`WSAA` + `WSFEv1` + `Padrón A5`):** soporta Responsable Inscripto (Factura A/B) y Monotributo (Factura C), `CondicionIVAReceptorId` (RG 5616), caché de TA por empresa y **Modo Simulación** para pruebas sin certificado.
- **PDF vectorial + QR + SMTP:** sin dependencias externas; secretos de ARCA/SMTP cifrados en reposo con AES-256-GCM.

## Instalación rápida
1. Copiá `.env.example` a `.env` y completá `APP_KEY` (64 hex aleatorios) y credenciales de MySQL (`DB_HOST=localhost` en Hostinger).
2. Importá `database/schema.sql` en tu base de datos MariaDB/MySQL.
3. Creá el primer usuario `superadmin` (hash `bcrypt`) y verificá que `.htaccess` bloquee `/.env`, `/src/`, `/storage/` y `/database/`.
