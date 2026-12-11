# Estado del Proyecto — Facturador Electrónico ARCA Multi-Empresa (`inmo`)

**Última actualización:** 2026-12-10  
**Repositorio:** `mariof1980/inmo` (privado, fuera de `Electrolineas`)  
**Rama de producción:** `main` (alineada con Hostinger `https://inmo.ergopraxis.com.ar`)  
**Rama de trabajo activo:** `dev`

> **Seguridad:** Este archivo no contiene ni debe contener contraseñas, tokens, claves `.key`, `.env` ni credenciales de MySQL/FTP/SMTP.

---

## 1. Decisiones de Arquitectura Tomadas

- **Stack:** PHP 8.3 puro + MariaDB/MySQL en hosting compartido Hostinger (sin dependencias pesadas de Composer ni binarios externos).
- **Integración fiscal:** Web Services oficiales de **ARCA (ex-AFIP)** (`WSAA` + `WSFEv1` + `ws_sr_padron_a5`) mediante Punto de Venta Web Services (RECE) propio por empresa — convive en paralelo con la facturación manual de *Comprobantes en Línea* (sin web scraping y sin guardar Clave Fiscal).
- **Modelo Multi-Empresa (Multi-Tenant):**
  - Aislamiento estricto por `company_id` en todas las tablas (`companies`, `users`, `arca_tokens`, `clients`, `client_aliases`, `billing_batches`, `billing_items`, `invoices`, `audit_logs`).
  - Aislamiento en disco: `storage/certs/company_{id}/` y `storage/pdfs/company_{id}/YYYY/MM/`.
  - Cada usuario común (`company_admin`, `operador`) pertenece a **una sola empresa**. Solo `superadmin` puede cambiar de empresa activa desde el selector de la barra lateral.
  - Permisos:
    - `superadmin`: Panel Global (`/admin/empresas`, `/admin/usuarios`, `/admin/auditoria`) + acceso operativo y de ajustes en cualquier empresa.
    - `company_admin`: Ajustes ARCA/SMTP (`/ajustes`), gestión de usuarios de su propia empresa (`/usuarios`) y operación completa de su empresa.
    - `operador`: operación diaria (`/`, `/clientes`, `/facturar`, `/comprobantes`, `/mi-clave`), sin acceso a certificados/SMTP ni gestión de usuarios.
- **Facturación desde Excel (`.xlsx` / `.csv`):**
  - Detección automática de encabezados estándar + plantillas descargables (`/plantillas/clientes`, `/plantillas/facturacion`).
  - Limpieza automática de múltiples correos por celda, reparación de columnas invertidas contacto/correo, validación CUIT módulo 11 y tabla de alias por empresa (`client_aliases`).
  - Vista previa obligatoria editable antes de emitir; agrupación elegible por lote (**1 factura agrupada por empresa** o **1 por fila**) e interpretación de importes elegible para RI (**Final IVA incluido** o **Neto + IVA**).
  - Condición fiscal configurable por empresa: soporta **Responsable Inscripto (Factura A/B)** y **Monotributista (Factura C)**.
- **PDF + QR + SMTP:**
  - PDF 1.4 vectorial A4 con Código QR ISO/IEC 18004 reglamentario ARCA (RG 4892), descarga individual o masiva en `.zip`, y envío autenticado SMTP (STARTTLS/SSL) con adjunto PDF y registro de estado por factura.
- **Seguridad (AppSec):**
  - `.htaccess` bloquea `/.env`, `/src/`, `/views/`, `/storage/`, `/database/` (`403`) + cabeceras `CSP` (sin JS inline), `X-Frame-Options: DENY`, `HSTS`, `nosniff`.
  - En Hostinger interno, `.env` usa `DB_HOST=localhost` y `APP_KEY` de 64 hex para cifrar secretos SMTP/ARCA con AES-256-GCM.

---

## 2. Qué Está Hecho y Verificado en Vivo

- [x] Esquema multi-tenant desplegado en MariaDB de Hostinger (`companies`, `users`, `arca_tokens`, `clients`, `client_aliases`, `billing_batches`, `billing_items`, `invoices`, `audit_logs`).
- [x] Empresa inicial `Oteo` creada y usuario `klow2017@gmail.com` promovido a `superadmin`.
- [x] App completa desplegada en `https://inmo.ergopraxis.com.ar` (carpeta `/public_html/inmo`).
- [x] Verificación en vivo de cabeceras de seguridad, bloqueo `403` de rutas sensibles y protección Anti-CSRF.
- [x] Verificación E2E en **Modo Simulación**: importación multi-hoja `.xlsx`, emisión Factura A (RI) y Factura C (Monotributo), generación PDF + QR vectorial, descarga `.zip`, y plantillas `.xlsx` descargables.
- [x] Pruebas **Anti-IDOR y RBAC** en vivo entre 2 empresas (`Oteo` y empresa de prueba `DYA Test`, luego limpiada): bloqueo verificado de PDFs, lotes, clientes, cambio de empresa y rutas admin entre tenants y roles.
- [x] Repositorio GitHub `mariof1980/inmo` inicializado con `main` (producción) y `dev` (desarrollo) + `docs/CONTEXTO.md`.
- [x] Fix en `dev` (`views/layout.php`): cache-busting automático (`?v=filemtime`) para `app.css`/`app.js` (evita caché de 7 días de Hostinger CDN) + botón `Ir` de respaldo junto al selector de empresa activa en la barra lateral (pendiente de subir a producción al mergear `dev` → `main`).
- [x] Fix en `dev` (`src/Services/ArcaClient.php`, `src/Controllers/ClientsController.php`): Padrón A5 (`personaServiceA5`) cambiado a `SOAP_1_1` (requerido por su WSDL), lectura de `errorConstancia` y manejo seguro de `SoapFault` vacíos para evitar alertas vacías en `/clientes` (pendiente de subir a Hostinger).
- [x] Mejora UX en `dev` (`views/settings/index.php`, `src/Controllers/SettingsController.php`): bloque **Estado y Pruebas Rápidas** (`Probar conexión ARCA` / `SMTP` + badges de estado) movido arriba de `/ajustes`, badges verdes `Cargado`/`Cargada`, botón `Guardar configuración ARCA` directo en la sección 1, y soporte MIME `application/x-pem-file` / `application/pkcs8` en uploads de certificados (pendiente de subir a Hostinger).
- [x] **Conexión real ARCA Homologación verificada en vivo** con empresa `ErgoPraxis`: firma TRA con OpenSSL, Ticket de Acceso `WSAA` cacheado en `arca_tokens`, `WSFEv1` `FEDummy` (`AppServer: OK · DbServer: OK`) y `FECompUltimoAutorizado` (`Factura C PV 0002: N° 0`).

---

## 3. Pendientes / Próximos Pasos (TODO)

### Inmediatos (Puesta en marcha real)
- [ ] **Seguridad operativa:** Cambiar contraseña inicial de `klow2017@gmail.com` desde `/mi-clave` y rotar contraseñas de MySQL y FTP en Hostinger hPanel (actualizar `DB_PASS` en `/.env` si se cambia la de MySQL).
- [ ] **Prueba real en ARCA Homologación:**
  - [x] Par `.key` + `.csr` generado con OpenSSL y certificado `.crt` emitido por ARCA WSASS (`Computadores Test`, vigente hasta 2028-12-10, coincidencia de par verificada) guardado localmente en `storage/certs/` (ignorado por Git).
  - [x] Empresa de prueba `ErgoPraxis` creada y configurada con certificado de Homologación en `/ajustes`.
  - [x] Autorización `wsfe` en WSASS y **Probar conexión ARCA** verificados en vivo (`AppServer: OK · DbServer: OK · Último Factura C PV 0002: N° 0`).
  - [ ] Probar **Padrón A5** (`ws_sr_padron_a5`) en `/clientes` y emitir una **Factura C** real de prueba en Homologación (obtener CAE real + PDF con QR).
- [ ] **Configurar y probar SMTP:** Cargar servidor SMTP (Hostinger o Gmail/Workspace) en `/ajustes` y validar con **Enviar correo de prueba SMTP**.
- [ ] **Cargar empresas y planillas reales:**
  - Probar subida de la planilla real de **Oteo** (`CONTACTOS` + `DIA` / hoja mensual) en Modo Simulación/Homologación.
  - Dar de alta **DYA** (y sus usuarios) desde `/admin/empresas` y `/admin/usuarios`.
- [ ] **Paso a Producción ARCA:** Tramitar certificado de Producción en *Administración de Certificados Digitales*, delegar `wsfe`/`ws_sr_padron_a5`, dar de alta Punto de Venta RECE/Web Services y cambiar entorno a **Producción ARCA**.

### Mejoras futuras sobre `dev`
- [ ] Emisión de **Notas de Crédito (A/B/C)** desde `/comprobantes` vinculadas a una factura emitida (`CbtesAsoc`).
- [ ] Mapeador visual de columnas Excel guardable por empresa (cuando se sumen empresas con formatos muy distintos).
- [ ] Cola por Cron Job en Hostinger para envío automático de lotes muy grandes de correos sin riesgo de timeout HTTP.
- [ ] Exportación a Excel/CSV de libro IVA Ventas desde `/comprobantes`.

---

## 4. Cómo Retomar en Otra PC (Casa / Trabajo)

```bash
# Primera vez en la otra PC:
git clone -b dev https://github.com/mariof1980/inmo.git

# Si ya estaba clonado:
git checkout dev
git pull origin dev
```

Al abrir el proyecto en Antigravity, indicá: *"Leé `ESTADO.md` y `docs/CONTEXTO.md` y sigamos desde los pendientes en `dev`."*  
*(Antes de pasar cambios de `dev` a producción en Hostinger: mergear `dev` → `main`, subir a Hostinger preservando `.env` y verificar en vivo).*
