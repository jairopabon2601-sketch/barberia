# Barbería — gestión de turnos

Aplicación web (y PWA instalable) para una barbería que atiende **con reserva y sin ella**. Un cliente reserva sin crear cuenta; el barbero maneja su agenda, su fila y las contingencias desde el celular; el administrador configura todo.

> **Regla central:** nunca hay dos citas seguidas. Entre dos citas del mismo barbero siempre queda un hueco libre (20 min por defecto) para quien llega sin reservar.

## Qué hace

| Rol | Puede |
|---|---|
| **Cliente** (sin cuenta) | Elegir servicios, ver días y horas válidas, reservar con nombre y celular, recibir confirmación y recordatorio, cambiar o cancelar con un enlace firmado (hasta 2 h antes), anotarse en la lista de espera de un día lleno. |
| **Barbero** | Ver su agenda y su fila en vivo, un **calendario** con las reservas de los próximos días (desde ahí puede mover o liberar una reserva), botón **Siguiente**, atender / finalizar con valor cobrado, "no llegó", anotar a quien llega sin reserva, liberar cupos, abrir huecos a la web, pausar / posponer / cancelar el día. |
| **Administrador** | Todo lo del barbero (también atiende) y además: servicios, barberos, horarios (general y por barbero, con almuerzo), reglas, y el registro de mensajes enviados. |

## Stack

Laravel 13 · PHP · Livewire 4 + Flux + Alpine (kit oficial, Fortify) · MariaDB/MySQL · Tailwind CSS 4 · Pest · Sanctum (API) · zona horaria `America/Bogota` · interfaz en español · pesos colombianos sin decimales.

## Inicio rápido (desarrollo)

Requisitos: PHP 8.3+ (el mínimo declarado; **probado solo en 8.6**) con `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml` (y `gd` solo si regeneras los íconos); Composer 2; Node 22+; MariaDB 10.6+ o MySQL 8.

```bash
# 1. Bases de datos (una para la app y otra para las pruebas)
mariadb -e "create database barberia character set utf8mb4 collate utf8mb4_unicode_ci;
            create database barberia_test character set utf8mb4 collate utf8mb4_unicode_ci;
            create user 'barberia'@'localhost' identified by 'barberia';
            create user 'barberia'@'127.0.0.1' identified by 'barberia';
            grant all on barberia.* to 'barberia'@'localhost', 'barberia'@'127.0.0.1';
            grant all on barberia_test.* to 'barberia'@'localhost', 'barberia'@'127.0.0.1';"

# 2. Instalar
git clone https://github.com/jairopabon2601-sketch/barberia.git && cd barberia
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate

# 3. Tablas y datos
php artisan migrate --seed                      # administrador, 4 servicios y horario general
php artisan db:seed --class=DemoSeeder          # (opcional) barberos, clientes, citas y fila de ejemplo

# 4. Arrancar
php artisan serve                               # http://localhost:8000
```

En `.env` local conviene `QUEUE_CONNECTION=sync` (los mensajes salen al instante, sin worker). Para trabajar con recarga de estilos: `npm run dev` en otra terminal.

**Accesos de demostración** (los crea el seeder; cámbialos o no uses la demo en producción):

| Quién | Correo | Clave |
|---|---|---|
| Administrador | `ADMIN_EMAIL` de `.env` (por defecto `admin@barberia.test`) | `ADMIN_PASSWORD` (por defecto `cambiar-esta-clave`) |
| Barberos | `carlos@barberia.test`, `miguel@barberia.test` | `demo-1234` |

El cliente entra por la portada `/` (sin cuenta); el personal por `/login`.

## Pruebas

```bash
composer test        # estilo (Pint) + análisis estático (PHPStan nivel 7) + todas las pruebas
php artisan test     # solo las pruebas (Pest)
```

Las pruebas corren contra **MariaDB** (`barberia_test`), no SQLite, porque la protección contra reservas simultáneas usa bloqueo de filas (`FOR UPDATE`). Hay pruebas de casos borde de la disponibilidad (cita al abrir y al cerrar, hueco exacto, almuerzo, huecos abiertos) y de concurrencia.

## Arquitectura

**Toda la lógica de negocio vive en `app/Services`.** Los componentes Livewire y los controladores de la API solo validan, llaman a un servicio y muestran el resultado; por eso la web y la API se comportan igual.

| Servicio | Responsabilidad |
|---|---|
| `Availability/AvailabilityService` | **Regla de disponibilidad** (ver abajo), horas y días reservables, asignación del barbero con menos carga. |
| `AppointmentBooker` | Crea la reserva en una transacción con bloqueo; límite de citas por teléfono. |
| `AppointmentManager` | Cambiar / cancelar (cliente y barbero), confirmar turno pospuesto, reprogramar. |
| `AttendanceService` | Botón **Siguiente**, atender, finalizar, "no llegó". |
| `QueueService` + `Queue/QueueScheduler` | Fila de clientes sin reserva: puesto y hora estimada, avisos. |
| `GapService` | Huecos libres entre citas: abrirlos a la web, cerrarlos, apertura automática. |
| `ContingencyService` | Pausar (y reanudar corriendo turnos), posponer, cancelar el día. |
| `WaitlistService` | Lista de espera, ofertas de cupo a las primeras N personas, confirmación con bloqueo. |
| `BookingNotifier`, `ReminderService`, `Notifications/*` | Mensajes al cliente, recordatorios, canales (log, Twilio, WhatsApp Cloud). |
| `SettingsService`, `ScheduleService`, `ServiceCatalog`, `BarberManager` | Configuración. |
| `PanelService`, `BarberAccess` | Datos del panel y quién puede ver qué agenda. |

### Regla de disponibilidad

Una hora **H** es válida para una cita de duración **D** con un barbero si, con *C* = tiempo de limpieza y *G* = hueco libre mínimo:

1. `[H, H + D + C]` cabe dentro de **un** rango del horario (no cruza el almuerzo ni el cierre).
2. No se cruza con otra cita (que ocupa inicio…fin + C) ni con una contingencia.
3. Quedan al menos *G* minutos libres con la cita anterior y la siguiente, **excepto** si el bloque queda por completo dentro de un **hueco abierto** para reserva.
4. Respeta la anticipación mínima y máxima.

La reserva se protege con una transacción (`READ COMMITTED`) que bloquea a los barberos y sus citas del día antes de volver a validar: dos reservas simultáneas de la misma hora se serializan y la segunda recibe "ya no está disponible".

### Estados de una cita

`agendado` → `en_atencion` → `completado`; también `en_fila` (clientes sin reserva), `no_llego`, `pospuesto` (el cliente debe confirmar la nueva hora) y `cancelado` (con `canceled_by` y `cancel_reason`).

## Reglas configurables

Se editan en **Administración → Reglas** (o por la API). Valores por defecto:

| Regla | Defecto | Qué controla |
|---|---|---|
| `hueco_libre_minimo` | 20 min | Libre entre dos citas del mismo barbero |
| `tiempo_limpieza` | 5 min | Después de cada servicio |
| `intervalo_horarios` | 10 min | Cada cuánto se ofrecen horas |
| `tolerancia_llegada` | 10 min | Antes de preguntar "¿Llegó?" |
| `anticipacion_maxima` / `anticipacion_minima` | 14 días / 60 min | Ventana de reserva |
| `citas_activas_por_telefono` | 1 | Citas futuras por teléfono |
| `limite_cambio_cliente` | 120 min | Hasta cuándo el cliente cambia o cancela |
| `avisos_por_cupo` | 3 | Personas avisadas por cupo liberado |
| `apertura_automatica_huecos` | desactivada | Abre huecos a la web X min antes |
| `recordatorio_antes` | 120 min | Recordatorio previo (vacío = no enviar) |

## Mensajes a clientes (WhatsApp / SMS)

Se elige con `NOTIFICATIONS_DRIVER` en `.env`:

| Driver | Qué es | Variables |
|---|---|---|
| `log` (defecto) | Desarrollo: escribe en el log y en la tabla de mensajes | — |
| `twilio_sms` / `twilio_whatsapp` | Twilio | `TWILIO_SID`, `TWILIO_TOKEN`, `TWILIO_SMS_FROM` / `TWILIO_WHATSAPP_FROM` |
| `whatsapp_cloud` | WhatsApp Business Cloud API (Meta) | `WHATSAPP_CLOUD_TOKEN`, `WHATSAPP_CLOUD_PHONE_ID` |

Los envíos van por **cola** (3 reintentos) y cada uno queda en **Administración → Mensajes** con su estado y un botón "Reintentar". Los celulares de 10 dígitos se convierten a formato internacional con `NOTIFICATIONS_COUNTRY_CODE` (57).

> **WhatsApp:** los mensajes que inicia el negocio fuera de las 24 h posteriores a la última respuesta del cliente exigen **plantillas aprobadas** por el proveedor. Los drivers de WhatsApp mandan la plantilla de cada tipo de mensaje (11 en total: `cita_confirmada`, `cita_cambiada`, `cita_recordatorio`, `cita_corrida`, `cita_pospuesta`, `cita_cancelada_contingencia`, `cita_cancelada`, `fila_anotado`, `fila_turno_cerca`, `espera_oferta`, `espera_tomado`). Los nombres, el idioma y el orden de las variables se configuran en `config/notifications.php` (`WHATSAPP_TPL_*` para Meta, `TWILIO_TPL_*` para el Content SID de Twilio). SMS sigue mandando texto libre.

## Tareas programadas y cola

En producción hacen falta **dos procesos**: el *scheduler* (cron cada minuto) y un *worker* de cola. Ver la [guía de despliegue](docs/DEPLOY.md).

| Tarea | Frecuencia | Qué hace |
|---|---|---|
| `citas:recordatorios` | cada minuto | Recordatorio previo a cada cita |
| `fila:avisar-turno-cercano` | cada minuto | Avisa 10 min antes a quien dejó número en la fila |
| `huecos:apertura-automatica` | cada minuto | Abre huecos a la web (si la regla está activa) |
| `espera:vencer-ofertas` | cada 5 min | Vence ofertas de cupo cuya hora pasó |
| `waitlist:expire` | 00:05 | Vence las inscripciones de días ya terminados |

## API REST

`/api/v1`, con Sanctum, sobre los mismos servicios: parte **pública** (reserva, disponibilidad, enlaces firmados, lista de espera), parte del **personal** (panel, fila, contingencias) y **administración**. Documentación y ejemplos en [docs/API.md](docs/API.md).

## PWA

Manifest dinámico (`/manifest.webmanifest`), íconos, service worker (`public/sw.js`) y página sin conexión. Instalable desde Chrome/Edge/Android (botón "Instalar app") y desde Safari con *Compartir → Añadir a pantalla de inicio*. **Requiere HTTPS en producción.** El service worker nunca guarda páginas (llevan datos de clientes); solo los archivos estáticos versionados. Para regenerar los íconos: `php scripts/generate-icons.php`.

## Despliegue

Guía paso a paso (VPS con Nginx, MariaDB, Supervisor, HTTPS, copias de seguridad, actualizaciones): [docs/DEPLOY.md](docs/DEPLOY.md). Archivos de ejemplo en [`deploy/`](deploy/).

## Fuera de alcance (versión actual)

Pagos en línea, reseñas, fidelización, reportes avanzados, verificación del teléfono por código, y calendario de festivos por fecha (los días de la semana sin rangos quedan cerrados; para un cierre puntual usa *Cancelar el día*).

## Notas de diseño

Estilo oscuro con acento verde lima (tomado de una referencia visual), mobile-first. Los seis bocetos originales (reserva, panel, contingencia, configuración, confirmación y fila) **no estaban disponibles** durante el desarrollo: las pantallas siguen su estructura descrita en el brief, no los bocetos. Si los agregas en `bocetos/`, se pueden ajustar.
