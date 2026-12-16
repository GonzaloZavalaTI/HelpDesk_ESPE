# HelpDesk ESPE

Sistema web de Mesa de Ayuda TI y Gestión de Tickets con control automático de Acuerdos de Nivel de Servicio (SLA), identificación de activos tecnológicos mediante códigos QR leídos con dispositivo externo y tablero analítico en tiempo real sobre MongoDB Atlas.

## Equipo
- **Integrante 1:** David Ismael Pérez Díaz
- **Integrante 2:** Gonzalo Alexander Zavala Coque

## Stack Tecnológico
- **Servidor local:** XAMPP (Apache + PHP 8.x) en Windows con extensiones `mongodb` (`ext-mongodb 2.4.1`) y `gd`.
- **Base de datos:** MongoDB Atlas (base de datos `helpdesk_espe` con 3 colecciones: `usuarios`, `activos` y `tickets`).
- **Dependencias PHP (Composer):**
  - `mongodb/mongodb` (`^2.0`)
  - `dompdf/dompdf` (`^3.0`)
  - `chillerlan/php-qrcode` (`^5.0`)
  - `vlucas/phpdotenv` (`^5.6`)
- **Frontend:** HTML5, CSS3, Bootstrap 5, JavaScript (Fetch API), Chart.js y `html5-qrcode`.
- **Intercambio de datos:** API REST en PHP con formato JSON (`application/json`).

## Módulos Funcionales
1. **Autenticación y roles:** Inicio de sesión seguro con `password_hash` / `password_verify` y control de acceso para dos roles (`admin_tecnico` y `usuario_final`).
2. **Gestión de activos TI y generación de QR:** CRUD completo de inventario tecnológico y generación dinámica de etiquetas PNG en modo código plano (escáner HID) y modo URL (cámara móvil).
3. **Lectura de QR con dispositivo externo (dual):**
   - **Modalidad 1 (Escáner HID USB/Bluetooth):** Lectura rápida en `dashboard.html` y `portal.html` que consulta `GET /api/activos.php?codigo=...` y precarga automáticamente el formulario de ticket junto con el historial de fallas del equipo.
   - **Modalidad 2 (Smartphone/Tablet en la misma red Wi-Fi):** Vista móvil `public/mobile-qr.html` compatible con cámara nativa (vía `?modo=url`) y cámara embebida (`html5-qrcode`), permitiendo reportar incidencias en sitio o cambiar tickets abiertos a `En Proceso`.
4. **Tickets, comentarios anidados y SLA:** Seguimiento de estados (`Abierto`, `En Proceso`, `Resuelto`, `Cerrado`), comentarios anidados en el mismo documento del ticket mediante `$push`, cálculo automático de SLA por prioridad (**Crítica:** 2 h, **Alta:** 4 h, **Media:** 12 h, **Baja:** 24 h) y semáforo visual (verde, amarillo y rojo).
5. **Dashboard analítico y Acta de Cierre PDF:** Cinco indicadores KPI y tres gráficos dinámicos en Chart.js alimentados por *Aggregation Pipelines* reales de MongoDB (`tickets_por_estado`, `carga_por_tecnico` y `sla_semanal`), además de descarga de Acta de Cierre en formato PDF A4 con Dompdf (QR del equipo en Base64, estado SLA, historial de comentarios anidados y bloque de firmas).

## Estructura del Proyecto
```text
HelpDesk_ESPE/
├── api/
│   ├── auth/
│   │   ├── login.php
│   │   ├── logout.php
│   │   └── me.php
│   ├── activos.php
│   ├── dashboard.php
│   ├── qr.php
│   └── tickets.php
├── config/
│   ├── database.php
│   └── response.php
├── database/
│   ├── exports/
│   │   ├── activos.json
│   │   ├── tickets.json
│   │   └── usuarios.json
│   ├── export.php
│   └── seed.php
├── postman/
│   └── helpdesk_espe.postman_collection.json
├── public/
│   ├── assets/
│   │   ├── css/
│   │   │   └── styles.css
│   │   └── js/
│   │       ├── api.js
│   │       ├── dashboard.js
│   │       ├── mobile-qr.js
│   │       └── portal.js
│   ├── dashboard.html
│   ├── index.html
│   ├── mobile-qr.html
│   └── portal.html
├── reportes/
│   └── acta_cierre_pdf.php
├── .env.example
├── .gitignore
├── composer.json
└── README.md
```

## Instalación y Configuración Local
1. Clonar el repositorio en `C:\xampp\htdocs\HelpDesk_ESPE`.
2. Verificar en `C:\xampp\php\php.ini` que estén habilitadas las extensiones:
   ```ini
   extension=mongodb
   extension=gd
   ```
3. Instalar las dependencias de Composer desde la raíz del proyecto:
   ```bash
   composer install
   ```
4. Copiar `.env.example` a `.env` y configurar la cadena de conexión de MongoDB Atlas:
   ```env
   MONGO_URI="mongodb+srv://usuario:password@cluster0.xxxxx.mongodb.net/?retryWrites=true&w=majority"
   MONGO_DB="helpdesk_espe"
   ```
5. Ejecutar el script semilla idempotente (crea índices únicos, 5 usuarios, 10 activos TI y 15 tickets con comentarios anidados):
   ```bash
   php database/seed.php
   ```
6. Iniciar **Apache** en XAMPP y abrir en el navegador:
   ```text
   http://localhost/HelpDesk_ESPE/public/index.html
   ```

## Credenciales de Prueba
| Rol | Correo | Contraseña |
| :--- | :--- | :--- |
| Administrador / Técnico | `admin@espe.edu.ec` | `Admin123*` |
| Técnico 1 | `tecnico1@espe.edu.ec` | `Tecnico123*` |
| Técnico 2 | `tecnico2@espe.edu.ec` | `Tecnico123*` |
| Usuario Final (Docente) | `docente@espe.edu.ec` | `Usuario123*` |
| Usuario Final (Estudiante) | `estudiante@espe.edu.ec` | `Usuario123*` |

## Endpoints Principales de la API
| Recurso | Métodos | Descripción |
| :--- | :--- | :--- |
| `/api/auth/login.php` | `POST` | Inicia sesión y devuelve los datos del usuario autenticado |
| `/api/auth/me.php` | `GET` | Verifica la sesión activa y el rol actual |
| `/api/auth/logout.php` | `POST` | Cierra la sesión activa |
| `/api/activos.php` | `GET`, `POST`, `PUT`, `DELETE` | CRUD de activos y consulta por QR (`?codigo=`) con historial de tickets |
| `/api/tickets.php` | `GET`, `POST`, `PATCH` | Listado, creación con cálculo SLA, cambios de estado y comentarios anidados |
| `/api/dashboard.php` | `GET` | KPIs generales y 3 *Aggregation Pipelines* de MongoDB |
| `/api/qr.php` | `GET` | Genera imagen PNG del QR (`?codigo=...` y opcional `&modo=url&host=...`) |
| `/reportes/acta_cierre_pdf.php` | `GET` | Genera el Acta de Cierre en PDF (`?codigo_ticket=...`) |

## Pruebas con Postman y Exportación JSON
- **Colección Postman:** Importar `postman/helpdesk_espe.postman_collection.json` en Postman Desktop (variable `base_url` configurada en `http://localhost/HelpDesk_ESPE`). Incluye 5 subcarpetas y 17 pruebas automatizadas que validan códigos HTTP `200`, `201`, `400`, `401`, `403`, `404`, `image/png` y `application/pdf`.
- **Respaldo de colecciones semilla:** Los archivos `usuarios.json`, `activos.json` y `tickets.json` en `database/exports/` pueden regenerarse en cualquier momento ejecutando:
  ```bash
  php database/export.php
  ```

## Uso de Lectura QR en Red Local (Dispositivo Móvil)
1. Obtener la dirección IPv4 del equipo servidor en Windows mediante `ipconfig`.
2. En `dashboard.html` -> **Activos TI y QR**, abrir el modal **QR** de cualquier equipo, ingresar la IPv4 local y seleccionar **QR Móvil (URL)**.
3. Escanear el código con la cámara nativa de un smartphone conectado a la misma red Wi-Fi (permitiendo Apache en el Firewall de Windows para redes privadas).