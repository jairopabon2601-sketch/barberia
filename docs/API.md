# API REST v1

Base: `https://tu-dominio/api/v1`. Todas las respuestas son JSON; las fechas van en ISO 8601 con la zona del negocio (`2026-12-02T10:00:00-05:00`). Los montos son pesos colombianos enteros.

La API usa **los mismos servicios** que la web: las mismas reglas de disponibilidad, límites y bloqueos.

## Errores

| Código | Cuándo | Cuerpo |
|---|---|---|
| 401 | Falta el token (rutas del personal) | `{"message": "Unauthenticated."}` |
| 403 | Sin permiso, enlace firmado inválido o vencido, usuario desactivado | `{"message": "..."}` |
| 409 | La hora ya no está disponible (alguien reservó antes) | `{"message": "Esa hora ya no está disponible. Por favor elige otra."}` |
| 422 | Validación o regla de negocio (límite de citas, fuera de plazo...) | `{"message": "..."}` o `{"message": "...", "errors": {"campo": ["..."]}}` |
| 429 | Demasiadas peticiones | — |

## Pública (sin cuenta)

Límites: 60 peticiones/min en consultas, 10/min al reservar o inscribirse, 30/min al gestionar una cita.

| Método y ruta | Descripción |
|---|---|
| `GET /services` | Servicios activos (`id`, `name`, `duration_minutes`, `price`). |
| `GET /rules` | Reglas que necesita la app (`anticipacion_maxima`, `anticipacion_minima`, `limite_cambio_cliente`, `intervalo_horarios`). |
| `GET /availability/dates?service_ids[]=1&service_ids[]=2` | Días reservables con `has_slots` (si no hay horas, se ofrece la lista de espera). |
| `GET /availability/slots?date=2026-12-02&service_ids[]=1` | Horas libres de ese día (ISO 8601). |
| `POST /bookings` | Reserva. Cuerpo: `name`, `phone` (celular colombiano de 10 dígitos), `service_ids[]`, `starts_at`. Responde `201` con `data` y `links`. |
| `POST /waitlist` | Lista de espera de un día sin horas. Cuerpo: `name`, `phone`, `service_ids[]`, `date` (`Y-m-d`), `slot` (`manana`, `tarde`, `cualquiera`). |

```bash
curl -X POST https://tu-dominio/api/v1/bookings \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"name":"Ana Pérez","phone":"300 123 4567","service_ids":[1,2],"starts_at":"2026-12-02T10:00:00-05:00"}'
```

### Gestionar una cita con enlaces firmados

La respuesta de reservar incluye `links`, un enlace **firmado** por acción (`show`, `slots`, `reschedule`, `cancel`, `confirm`, `rebook`, y `web` con la página para el cliente). No requieren token: la firma identifica la cita y vence (un día después de la cita, o al terminar la ventana de reserva). Si se altera cualquier parte del enlace, responde `403`.

| Enlace | Método | Descripción |
|---|---|---|
| `links.show` | GET | La cita, `can_change`, `can_rebook` y los enlaces. |
| `links.slots` | GET | Horas libres para cambiarla (cuenta como libre la hora de la propia cita). **Agrega `&date=YYYY-MM-DD`** al enlace: es el único parámetro que no rompe la firma. |
| `links.reschedule` | POST | Cuerpo `{"starts_at": "..."}`. Respeta `limite_cambio_cliente` (salvo turnos pospuestos por el barbero). |
| `links.cancel` | POST | Cancela (dentro del plazo). |
| `links.confirm` | POST | Confirma la nueva hora de un turno `pospuesto`. |
| `links.rebook` | POST | Cuerpo `{"starts_at": "..."}`. Reprograma un turno que **canceló el barbero**: crea una cita nueva (`201`). |

## Autenticación del personal

`POST /auth/login` con `{"email","password","device_name"}` devuelve `{"token", "user"}`. Envía `Authorization: Bearer <token>`. Máximo 5 intentos fallidos por minuto (por correo + IP). Los tokens vencen a los 30 días (`SANCTUM_EXPIRATION_MINUTES`); `POST /auth/logout` revoca el actual; `GET /auth/me` devuelve el usuario. Un usuario desactivado pierde el acceso al instante, aunque su token siga vigente.

```bash
TOKEN=$(curl -s -X POST https://tu-dominio/api/v1/auth/login -H 'Accept: application/json' \
  -d 'email=carlos@barberia.test' -d 'password=...' -d 'device_name=iPhone' | jq -r .token)
curl -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' https://tu-dominio/api/v1/panel
```

## Personal (admin y barbero)

Un barbero solo opera **su** agenda; el administrador puede indicar `barber_id` para operar la de otro (en `GET /panel`, `/gaps`, `/contingencies/*`).

| Método y ruta | Descripción |
|---|---|
| `GET /panel` | Todo el panel: `next` (qué proponer), `queue`, `agenda`, `gaps`, `stats`, `contingency`. Pensado para consultarse cada pocos segundos. |
| `GET /barbers` | Barberos activos (para anotar en la fila). |
| `GET /calendar?month=2026-12&date=2026-12-14` | Calendario: reservas por día del mes (`total`, `pending`, `done`, `canceled`, `open`) y, con `date`, el detalle de ese día (`with_canceled=1` incluye canceladas). El administrador puede pasar `barber_id` (sin él ve todos); un barbero solo ve la suya. |
| `POST /appointments/{id}/attend` | Atender (registra la llegada). |
| `POST /appointments/{id}/finish` | Finalizar. Cuerpo opcional `{"amount": 18000}`; si falta, cobra la suma de los servicios. |
| `POST /appointments/{id}/no-show` | "No llegó" (solo pasada la tolerancia). |
| `GET /appointments/{id}/slots?date=YYYY-MM-DD` | Horas libres a las que se puede **mover** una reserva (mismo barbero; sin la anticipación del cliente, solo horas futuras). |
| `POST /appointments/{id}/move` | Mueve la reserva a otra hora con el mismo barbero. Cuerpo `{"starts_at": "...", "notify": true}`. `409` si esa hora no está disponible. |
| `POST /appointments/{id}/cancel` | Liberar cupo. Cuerpo `{"reason": "...", "notify": true}`. |
| `POST /queue` | Anotar en la fila. `name`, `phone` (opcional), `service_ids[]`, `barber_id` (vacío = el primero libre). |
| `POST /gaps` | Abrir un hueco a la web: `starts_at`, `ends_at` (deben ser un hueco libre acotado por citas; ver `panel.gaps`). |
| `DELETE /gaps/{id}` | Cerrar un hueco (si nadie lo reservó). |
| `GET /contingencies/active` | Contingencia activa del barbero. |
| `POST /contingencies/pause` | `{"reason"}`. |
| `POST /contingencies/resume` | Reanuda y corre los turnos; devuelve `moved` y `canceled`. |
| `POST /contingencies/postpone` | `{"minutes": 30, "reason"}`; los afectados quedan `pospuesto` y reciben su enlace. |
| `POST /contingencies/cancel-day` | `{"date": "2026-12-02", "reason"}`; con `"preview": true` solo cuenta cuántos turnos se cancelarían. |

`panel.next.kind` indica qué hacer: `serving` (finalizar), `cita` (atender; `overdue` = preguntar "¿Llegó?"), `fila` (atender al primero de la fila que cabe), `paused` (contingencia activa) o `none` (nadie por ahora; `message` explica).

## Administración (solo rol `admin`)

| Método y ruta | Descripción |
|---|---|
| `GET/POST /admin/services`, `PUT /admin/services/{id}`, `POST /admin/services/{id}/toggle` | Servicios. |
| `GET/POST /admin/barbers`, `PUT /admin/barbers/{id}`, `POST /admin/barbers/{id}/toggle` | Barberos (con su usuario de acceso). |
| `GET/PUT /admin/schedule` | Horario general: `{"week": {"1": [{"start":"09:00","end":"13:00"}, ...], ...}}` (1 = lunes ... 7 = domingo; un día sin rangos queda cerrado). |
| `GET/PUT /admin/barbers/{id}/schedule`, `DELETE ...` | Horario propio de un barbero; `DELETE` vuelve a heredar el general. |
| `GET/PUT /admin/settings` | Reglas (enteros; `apertura_automatica_huecos` y `recordatorio_antes` admiten `null`). |

## Qué no incluye todavía

Confirmar un cupo de la lista de espera por API (se confirma con el enlace web que llega en el mensaje).
