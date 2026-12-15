# Guía de despliegue

Pensada para un VPS Ubuntu 24.04 con **Nginx + PHP-FPM + MariaDB**. Los archivos de ejemplo están en [`deploy/`](../deploy). Cambia `barberia.example.com` y las rutas por las tuyas.

> **Versión de PHP:** el proyecto declara PHP `^8.3`, pero se ha probado solo en **PHP 8.6** (así corre su CI). Usa la misma versión mayor que tengas probada; si instalas 8.3 o 8.4, corre `composer test` en el servidor antes de abrir al público.

## 0. Antes de empezar (checklist)

- [ ] Un dominio apuntando al servidor (la **PWA y las cookies seguras exigen HTTPS**).
- [ ] Una contraseña larga para el administrador (`ADMIN_PASSWORD`, mínimo 10 caracteres; el seeder se niega a correr en producción con la de ejemplo).
- [ ] Un servidor de correo SMTP si el personal va a usar "¿Olvidó su contraseña?" (el correo por defecto solo escribe en el log).
- [ ] (Opcional) Credenciales de Twilio o de WhatsApp Cloud para mensajes reales.

## 1. Paquetes del servidor

```bash
sudo apt update
sudo apt install -y nginx mariadb-server git unzip supervisor certbot python3-certbot-nginx \
  php-fpm php-cli php-mysql php-mbstring php-xml php-curl php-bcmath php-zip php-intl
# Composer y Node 22 (instrucciones oficiales de cada uno)
```

Zona horaria: la app usa `APP_TIMEZONE` (por defecto `America/Bogota`), independiente de la del servidor.

## 2. Base de datos

```bash
sudo mariadb -e "create database barberia character set utf8mb4 collate utf8mb4_unicode_ci;
  create user 'barberia'@'localhost' identified by 'UNA-CLAVE-LARGA';
  grant all on barberia.* to 'barberia'@'localhost';"
```

(No hace falta la base `barberia_test` en producción.)

## 3. Código

```bash
sudo mkdir -p /var/www/barberia && sudo chown $USER:www-data /var/www/barberia
git clone https://github.com/jairopabon2601-sketch/barberia.git /var/www/barberia
cd /var/www/barberia
composer install --no-dev --optimize-autoloader
npm ci && npm run build            # o compila en tu equipo y sube public/build
```

## 4. Configuración (`.env`)

```bash
cp .env.example .env && php artisan key:generate
```

Edita `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://barberia.example.com
APP_TIMEZONE=America/Bogota

DB_DATABASE=barberia
DB_USERNAME=barberia
DB_PASSWORD=UNA-CLAVE-LARGA

SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database          # la cola corre en un worker (paso 7)
CACHE_STORE=database

ADMIN_NAME="Tu nombre"
ADMIN_EMAIL=tu@correo.com
ADMIN_PASSWORD=una-clave-bien-larga

# Correo del personal (recuperar contraseña)
MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=barberia@tu-dominio.com

# Mensajes a clientes: log | twilio_sms | twilio_whatsapp | whatsapp_cloud
NOTIFICATIONS_DRIVER=log
```

Con `log` los mensajes **no salen**: solo quedan registrados en *Administración → Mensajes*. Cuando tengas el proveedor, cambia el driver y completa sus variables (ver README). Con WhatsApp (`twilio_whatsapp` o `whatsapp_cloud`) cada tipo de mensaje sale como **plantilla aprobada**: crea y aprueba las 11 plantillas antes de activar el driver. Sus nombres, el idioma y el orden de las variables están en `config/notifications.php` (`WHATSAPP_TPL_*` para Meta, `TWILIO_TPL_*` con el Content SID para Twilio). Si estás detrás de un proxy o balanceador (Cloudflare, etc.), configura los proxies de confianza para que Laravel detecte HTTPS.

## 5. Tablas, datos iniciales y cachés

```bash
php artisan migrate --force
php artisan db:seed --force        # administrador + 4 servicios + horario general (se puede repetir: no pisa la clave del admin)
php artisan optimize               # cachea config, rutas, eventos y vistas
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

**No corras `DemoSeeder` en producción** (se niega, y no debería haber datos de mentira).

Entra a `/login` con el correo y la clave del administrador y, en **Administración**, ajusta: servicios y precios reales, barberos, horario (con la pausa de almuerzo) y reglas.

## 6. Nginx y HTTPS

Copia [`deploy/nginx.conf.example`](../deploy/nginx.conf.example) a `/etc/nginx/sites-available/barberia`, ajusta el dominio y la versión de PHP-FPM, y actívalo:

```bash
sudo ln -s /etc/nginx/sites-available/barberia /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d barberia.example.com
```

Comprueba `https://barberia.example.com/up` (debe responder 200).

## 7. Procesos permanentes (obligatorios)

La app necesita **dos** cosas corriendo todo el tiempo; sin ellas fallan los mensajes, los recordatorios y los avisos de la fila.

**a) Scheduler** (recordatorios, avisos de la fila, apertura automática de huecos, vencimiento de ofertas e inscripciones, y a las 00:01 el cierre de la fila del día anterior y de las pausas que nadie reanudó). Un cron cada minuto — ver [`deploy/crontab.example`](../deploy/crontab.example):

```bash
sudo crontab -u www-data -e
# * * * * * cd /var/www/barberia && php artisan schedule:run >> /dev/null 2>&1
```

**b) Worker de cola** (envío de mensajes). Con Supervisor — ver [`deploy/supervisor-barberia-worker.conf.example`](../deploy/supervisor-barberia-worker.conf.example):

```bash
sudo cp deploy/supervisor-barberia-worker.conf.example /etc/supervisor/conf.d/barberia-worker.conf
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl start barberia-worker:*
```

Verifica con `php artisan schedule:list` y haciendo una reserva de prueba: el mensaje debe aparecer como *Enviado* en **Administración → Mensajes**.

## 8. Copias de seguridad

Lo único que importa es la base de datos. [`deploy/backup.sh.example`](../deploy/backup.sh.example) hace un volcado comprimido diario y conserva 14 días; programa en cron (por ejemplo a las 3:00) y **copia los archivos fuera del servidor**. Prueba restaurar al menos una vez:

```bash
gunzip -c barberia-2026-12-01.sql.gz | mariadb barberia
```

## 9. Actualizar a una versión nueva

[`deploy/update.sh.example`](../deploy/update.sh.example) automatiza esto (con modo mantenimiento):

```bash
cd /var/www/barberia
php artisan down
git pull --ff-only
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
sudo supervisorctl restart barberia-worker:*
php artisan up
```

El worker **debe reiniciarse** en cada despliegue (si no, sigue con el código viejo en memoria). Si cambias `public/sw.js`, sube `VERSION` en ese archivo para que los celulares renueven su caché.

## 10. Seguridad (revisión final)

- `APP_DEBUG=false` y `APP_ENV=production`.
- `.env` fuera del alcance web (el `root` de Nginx es `public/`) y con permisos `640`.
- Cambia la clave del administrador si la compartiste; crea usuarios individuales para cada barbero.
- Los barberos y el administrador pueden activar verificación en dos pasos y llaves de acceso desde *Ajustes → Seguridad*.
- Mantén el servidor y las dependencias al día (`composer audit`, `npm audit`).
- Limita el acceso por SSH (solo llave) y activa el firewall (`ufw allow 'Nginx Full'`, `ufw allow OpenSSH`).

## Problemas frecuentes

| Síntoma | Causa probable |
|---|---|
| Los mensajes quedan *Pendiente* | El worker no corre (`supervisorctl status`). |
| No llegan recordatorios ni avisos de la fila | El cron del scheduler no está activo (`php artisan schedule:list`, revisa el crontab de `www-data`). |
| Mensaje *Fallido* | Mira el motivo en **Mensajes**: credenciales del proveedor, número inválido, o (WhatsApp) falta una plantilla aprobada. |
| Error 500 tras actualizar | `php artisan optimize:clear && php artisan optimize`, y permisos de `storage/`. |
| "Enlace inválido o vencido" en enlaces firmados | Cambió `APP_KEY` o `APP_URL` (las firmas se invalidan), o el proxy no pasa el esquema HTTPS. |
| La PWA no se instala | Falta HTTPS o el certificado no es válido. |
| El administrador no puede entrar | `php artisan tinker` → `User::where('email', '...')->first()->update(['password' => '...'])`. |
