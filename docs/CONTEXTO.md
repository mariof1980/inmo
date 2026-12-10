# Contexto del Proyecto — Facturador Electrónico ARCA Multi-Empresa (`inmo`)

> Documento de contexto técnico para continuar el desarrollo desde cualquier equipo. **No contiene ni debe contener contraseñas, tokens, claves ni credenciales.**

## 1. Objetivo
Aplicación web **multi-empresa (multi-tenant)** en **PHP 8.3 + MariaDB/MySQL** diseñada para correr en hosting compartido (Hostinger) sin dependencias pesadas de Composer ni binarios externos. Permite a distintas empresas independientes (por ejemplo **Oteo**, **DYA** y futuros clientes) operar de forma aislada:

1. Importar listados de clientes desde Excel (`.xlsx`/`.csv`) con validación de CUIT y limpieza de correos.
2. Importar planillas de conceptos/trámites a facturar con vista previa editable (importes, clientes, alias y agrupación por empresa o individual).
3. Emitir facturas electrónicas oficiales en **ARCA (ex-AFIP)** mediante `WSAA` + `WSFEv1` (RI: Factura A/B; Monotributo: Factura C) o probar en **Modo Simulación**.
4. Generar y almacenar PDFs oficiales con **Código QR reglamentario (RG 4892)**, descargar individualmente o en lote `.zip`, y enviar automáticamente por **SMTP**.

## 2. Convención de Ramas y Despliegue
- **Repositorio GitHub (privado):** `mariof1980/inmo`
- **`main`:** rama estable alineada con producción en Hostinger.
- **`dev`:** rama de trabajo activo para nuevas funcionalidades y pruebas antes de mergear a `main`.
- **Variables de entorno:** `.env` vive solo en el servidor (excluido por `.gitignore`); en Hostinger interno `DB_HOST=localhost` y `APP_KEY` es una clave aleatoria de 64 caracteres hexadecimales para cifrado AES-256-GCM en DB.

## 3. Arquitectura Multi-Tenant y Roles
- **Aislamiento estricto por `company_id`:**
  - Base de datos ([database/schema.sql](../database/schema.sql)): `companies`, `users`, `arca_tokens`, `clients`, `client_aliases`, `billing_batches`, `billing_items`, `invoices`, `audit_logs`.
  - Archivos privados en disco: `storage/certs/company_{id}/` (certificados `.crt`/`.key` de ARCA) y `storage/pdfs/company_{id}/YYYY/MM/`.
  - Todas las consultas y descargas validan `company_id` desde la sesión autenticada en servidor (anti-IDOR).
- **Roles:**
  - `superadmin`: acceso global a `/admin/empresas`, `/admin/usuarios`, `/admin/auditoria` y selector de empresa activa en la barra lateral.
  - `company_admin`: limitado a su única empresa (`users.company_id`); accede a `/ajustes` (ARCA/SMTP) y `/usuarios` (gestión de operadores/admins de su empresa).
  - `operador`: limitado a su única empresa; opera `/`, `/clientes`, `/facturar`, `/comprobantes` y `/mi-clave`.

## 4. Componentes Principales (`src/`)
- **Core (`src/Core/`):** `Database.php` (PDO parametrizado), `Security.php` (CSRF, escape XSS, AES-256-GCM, validador CUIT módulo 11, parser multi-email, validación de uploads), `Auth.php` (bcrypt cost 12, lockout tras 5 intentos, RBAC y contexto de tenant), `Logger.php` (redacción de secretos + `audit_logs`).
- **Servicios (`src/Services/`):**
  - `SpreadsheetReader.php`: lector nativo `.xlsx` multi-hoja + `.csv` (XXE-safe `LIBXML_NONET`, límite ZIP-bomb).
  - `ClientImporter.php`: importa hojas `CONTACTOS`/clientes, limpia múltiples correos por celda y corrige columnas invertidas contacto/correo.
  - `BillingImporter.php`: importa hojas `DIA`/mensuales, resuelve clientes por CUIT o alias (`client_aliases`) y deja el lote en estado `preview`.
  - `ArcaClient.php`: cliente SOAP nativo `WSAA` (caché TA en `arca_tokens`), `WSFEv1` (incluye `CondicionIVAReceptorId` RG 5616), `ws_sr_padron_a5` y `Modo Simulación`.
  - `QrCodeEncoder.php` + `PdfInvoiceGenerator.php`: genera PDF 1.4 vectorial A4 con QR ISO/IEC 18004 (RG 4892).
  - `SmtpMailer.php`: cliente SMTP autenticado (STARTTLS/SSL) con adjunto PDF y sanitización anti-CRLF.
  - `TemplateGenerator.php`: genera plantillas `.xlsx` descargables en `/plantillas/clientes` y `/plantillas/facturacion`.

## 5. Reglas de Seguridad Activas (AppSec)
- `.htaccess` bloquea acceso directo (`403`) a `/.env`, `/src/`, `/views/`, `/storage/`, `/database/` y fuerza HTTPS + cabeceras (`CSP` sin JS inline, `X-Frame-Options: DENY`, `HSTS`, `X-Content-Type-Options: nosniff`).
- Todo JS interactivo vive en `assets/app.js` (0 scripts inline).
- Idempotencia fiscal por `idempotency_key` + índice único `(company_id, arca_mode, pto_vta, cbte_tipo, cbte_nro)` + vínculo `billing_items.invoice_id`.

## 6. Estado Actual y Próximos Pasos
- **Completado y verificado en vivo:** despliegue multi-empresa, pruebas E2E en Modo Simulación (Factura A RI y Factura C Monotributo), descarga PDF+QR y ZIP, plantillas `.xlsx`, pruebas anti-IDOR entre empresas y pruebas RBAC por rol.
- **Pendiente de configuración / evolución en `dev`:**
  1. Cargar certificados reales `.crt`/`.key` en **ARCA Homologación** (Punto de Venta RECE) y validar `Probar conexión ARCA` y `Padrón A5` antes de pasar a Producción.
  2. Configurar y validar **SMTP** en `/ajustes` para cada empresa.
  3. Dar de alta nuevas empresas (ej. `DYA`) y sus usuarios desde `/admin/empresas` y `/admin/usuarios`.
  4. **Mejoras candidatas futuras:** emisión de Notas de Crédito desde `/comprobantes`, mapeador visual de columnas Excel guardable por empresa, y cola por cron en Hostinger para lotes grandes de envío de correos.
