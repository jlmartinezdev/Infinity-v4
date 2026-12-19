# API Staff — Chat interno

**App:** ISP Staff (`com.isp.staff`)  
**Base:** `https://infinityisppro.net`  
**Auth:** `Authorization: Bearer <token>` del login staff (`POST /api/v1/login`)  
**Permiso:** `chat-interno.ver`  
**Fecha:** 2026-12-12

El chat del personal ya existe en el panel (`/chat`) y en la API. La app consume los mismos hilos: un directo entre dos personas es único, y un grupo se ve en el panel y en el teléfono.

## Cuándo mostrar el módulo

Mostrarlo si el usuario del login cumple alguna de estas:

- `user.permisos` incluye `chat-interno.ver`
- `user.es_administrador` es `true` (el administrador entra aunque el checkbox no esté marcado)

Si no, ocultar el ícono. Un cliente de la app de abonados recibe 403: el grupo `api.staff` no lo deja pasar.

Todas las llamadas llevan:

```http
Authorization: Bearer <token>
Accept: application/json
```

## Qué tiene que hacer la app

1. **Lista.** Directos y grupos juntos, el más reciente arriba. Cada fila muestra nombre (`titulo`), hora, vista previa y un badge rojo con `no_leidos`. Si pasa de 99, mostrar `99+`.
2. **Badge del módulo.** Suma de `no_leidos`, o el campo `pendientes.no_leidos`.
3. **Al abrir un hilo**, bajar siempre al último mensaje. Si hay imágenes, volver a bajar cuando terminen de cargar. Abrir el hilo marca toda la conversación como leída y el badge de esa fila vuelve a cero.
4. **Chat abierto y llega otro mensaje.** Pedir los nuevos con `?despues_de={ultimo_id}` para que el servidor también los marque leídos. Si no se pide, el badge queda.
5. **Acción pedida.** Si `requiere_accion` es verdadero y el usuario está en `asignados` con `atendido_at` vacío, mostrar aviso con “Abrir chat” y “Marcar atendido”.
6. **Push.** Al tocar la notificación, abrir esa `conversacion_id`.
7. **Socket caído.** Al reconectar, volver a pedir `GET /conversaciones`.

## Respuesta

Éxito:

```json
{ "success": true, "message": "OK", "data": {} }
```

Error de negocio (400, 403 o 404):

```json
{ "success": false, "message": "No participas de esta conversación." }
```

Validación de Laravel: 422 con `errors`.

## Rutas

Prefijo: `/api/v1/staff/chat`  
Middleware: staff + permiso `chat-interno.ver`.

| Uso | Método | Path |
|-----|--------|------|
| Lista | `GET` | `/api/v1/staff/chat/conversaciones` |
| Personal para nuevo chat | `GET` | `/api/v1/staff/chat/usuarios` |
| No leídos y acciones mías | `GET` | `/api/v1/staff/chat/pendientes` |
| Abrir o crear directo | `POST` | `/api/v1/staff/chat/directos` |
| Crear grupo | `POST` | `/api/v1/staff/chat/grupos` |
| Hilo | `GET` | `/api/v1/staff/chat/conversaciones/{id}/mensajes` |
| Enviar | `POST` | `/api/v1/staff/chat/conversaciones/{id}/mensajes` |
| Marcar acción atendida | `POST` | `/api/v1/staff/chat/mensajes/{id}/atender` |
| Borrar (solo propios) | `DELETE` | `/api/v1/staff/chat/mensajes/{id}` |
| Reenviar a otro chat | `POST` | `/api/v1/staff/chat/mensajes/{id}/reenviar` |
| Bajar adjunto | `GET` | `/api/v1/staff/chat/adjuntos/{id}` |

## Conversación

`GET /conversaciones` → `data.conversaciones[]`.

```json
{
  "id": 3,
  "tipo": "directo",
  "titulo": "Ana López",
  "no_leidos": 2,
  "acciones_pendientes": 0,
  "participantes": [
    {
      "usuario_id": 8,
      "name": "Ana López",
      "cargo": "Administración",
      "ultimo_leido_mensaje_id": 140
    }
  ],
  "ultimo": {
    "id": 152,
    "cuerpo": "Quedó revisado",
    "adjunto_nombre": null,
    "usuario_id": 8,
    "creado_at": "2026-12-12T08:24:00-03:00"
  }
}
```

- `tipo`: `directo` o `grupo`.
- En un directo, `titulo` es el nombre de la otra persona. En un grupo, es el nombre del grupo.
- `ultimo.cuerpo` puede ser `null` si el último mensaje es solo un archivo. En ese caso la vista previa usa `ultimo.adjunto_nombre`.
- `ultimo` es `null` si el chat todavía no tiene mensajes.
- `acciones_pendientes` son pedidos de acción asignados a mí y todavía no atendidos en ese chat.

## Mensaje

```json
{
  "id": 152,
  "conversacion_id": 3,
  "usuario_id": 8,
  "autor": "Ana López",
  "cuerpo": "Quedó revisado",
  "creado_at": "2026-12-12T08:24:00-03:00",
  "titulo": "Mensaje directo",
  "requiere_accion": false,
  "asignados": [],
  "adjunto": null
}
```

Con archivo:

```json
"adjunto": {
  "id": 19,
  "nombre": "foto.jpg",
  "mime": "image/jpeg",
  "tamano": 240112,
  "es_imagen": true,
  "url": "https://infinityisppro.net/chat/adjuntos/19",
  "api_url": "https://infinityisppro.net/api/v1/staff/chat/adjuntos/19"
}
```

La app descarga con `adjunto.api_url` y el mismo Bearer. `url` es la ruta del panel (sesión web): no usarla. `es_imagen` es verdadero para jpeg, png, gif y webp; esas se muestran en el hilo. El resto se descarga con el nombre original.

`asignados[]`: `{ "usuario_id": 8, "atendido_at": null }`. `atendido_at` en ISO-8601 cuando ya se atendió.

## Hilo y leído

```http
GET /api/v1/staff/chat/conversaciones/3/mensajes
GET /api/v1/staff/chat/conversaciones/3/mensajes?despues_de=140
```

`data`: `{ "conversacion": { ... }, "mensajes": [ ... ] }`.

- Sin `despues_de`: los últimos 80, del más viejo al más nuevo.
- Con `despues_de`: solo los de `id` mayor, en orden.
- Las dos formas marcan leído hasta el último mensaje de la conversación, no solo hasta el último de la página. `no_leidos` de esa fila pasa a 0.
- Un mensaje propio no suma no leído.

## Enviar

`multipart/form-data`. Tiene que ir texto o archivo.

| Campo | Regla |
|-------|--------|
| `cuerpo` | Texto, hasta 4000 caracteres. Opcional si hay archivo. |
| `archivo` | Hasta 15 MB. Opcional si hay texto. |
| `requiere_accion` | `1` para pedir una acción. Si no va, es un mensaje normal. |
| `asignados[]` | Ids de staff. Solo aplica en grupos. |

En un directo, `requiere_accion=1` se asigna a la otra persona. En un grupo, `asignados[]` elige a quiénes; si va vacío, se asigna a todos los demás.

```http
POST /api/v1/staff/chat/conversaciones/3/mensajes
Content-Type: multipart/form-data

cuerpo=Revisá este enlace
requiere_accion=1
```

Respuesta 201: `data.mensaje` con el mensaje creado. También dispara el evento y el push a los demás participantes.

## Directo y grupo

```http
POST /api/v1/staff/chat/directos
Content-Type: application/json

{ "usuario_id": 12 }
```

El par es único. Si ya existía: 200 y `data.creada = false`. Si se crea ahora: 201 y `data.creada = true`. `data.conversacion` es el mismo objeto de la lista. No se puede abrir un directo con uno mismo.

```http
POST /api/v1/staff/chat/grupos
Content-Type: application/json

{ "titulo": "Nodo 4", "usuario_ids": [12, 15] }
```

201. El creador entra solo; no hace falta mandar el propio id. `titulo` hasta 120 caracteres y al menos un integrante. `GET /usuarios` devuelve el staff activo (sin el usuario logueado y sin el rol “cliente app”): `usuario_id`, `name`, `cargo`.

## Atender, borrar, reenviar

```http
POST /api/v1/staff/chat/mensajes/152/atender
```

Solo quien está asignado. Un administrador puede cerrar las acciones pendientes de ese mensaje. `data.mensaje` vuelve con `atendido_at`. Cuando todas las asignaciones tienen fecha, el evento trae `resuelta: true`.

```http
DELETE /api/v1/staff/chat/mensajes/152
```

Solo el autor. `data`: `{ "mensaje_id": 152, "conversacion_id": 3 }`.

```http
POST /api/v1/staff/chat/mensajes/152/reenviar
Content-Type: application/json

{ "conversacion_id": 8 }
```

Hay que participar de los dos chats. 201 con `data.mensaje` en el destino. El destino no puede ser el mismo chat.

## Pendientes

```http
GET /api/v1/staff/chat/pendientes
```

```json
{
  "no_leidos": 4,
  "acciones": [
    {
      "mensaje_id": 152,
      "conversacion_id": 3,
      "titulo": "Ana López",
      "autor": "Ana López",
      "cuerpo": "Revisá este enlace",
      "adjunto_nombre": null
    }
  ]
}
```

`acciones` son las mías sin atender, las últimas 20. Sirve para el badge del ícono y para la bandeja de “te pidieron una acción” al abrir la app.

## Tiempo real

Laravel Reverb, protocolo Pusher. La key, el host y el puerto públicos son los mismos que usa el panel. El secret no va en la app. `GET /api/v1/staff/config` hoy no los incluye: hay que pedirlos aparte o sumarlos a ese config.

Autorización del canal (no usar `/broadcasting/auth` del panel: esa pide sesión web):

```http
POST /api/broadcasting/auth
Authorization: Bearer <token>
Content-Type: application/x-www-form-urlencoded

socket_id=...&channel_name=private-chat.usuario.5
```

Suscripciones:

| Canal | Cuándo |
|-------|--------|
| `private-chat.usuario.{usuario_id}` | Al entrar, solo el id propio |
| `private-chat.conversacion.{id}` | Mientras el hilo está abierto, y solo si participo |

Eventos (el punto adelante es el nombre `broadcastAs`):

| Evento | Payload |
|--------|---------|
| `.mensaje.creado` | `{ "mensaje": { ...mensaje } }` |
| `.mensaje.eliminado` | `{ "mensaje_id": 152, "conversacion_id": 3 }` |
| `.accion.atendida` | `{ "mensaje_id": 152, "conversacion_id": 3, "usuario_id": 5, "resuelta": true }` |
| `.lectura.actualizada` | `{ "conversacion_id": 3, "usuario_id": 8, "ultimo_leido_mensaje_id": 152 }` |

`.lectura.actualizada` sale solo por el canal de la conversación. Los otros tres salen por el canal de la conversación y por el canal de cada participante. Con el canal de usuario alcanza para el badge y el aviso aunque el hilo no esté abierto.

Al recibir `.mensaje.creado` de otra persona:

- Si ese chat está abierto, agregar el mensaje, bajar al final y pedir `?despues_de=` para marcarlo leído.
- Si no está abierto, sumar 1 a `no_leidos` de esa fila y al badge del módulo.
- Si `requiere_accion` es verdadero y yo estoy en `asignados` sin `atendido_at`, mostrar el aviso de acción.

## Push FCM

El token se manda en el login (`push_token`) o después:

```http
POST /api/v1/staff/save-push-token
Content-Type: application/json

{ "push_token": "<fcm>", "device_type": "android" }
```

El servidor avisa a los otros participantes (nunca al autor). `data`:

| Key | Valor |
|-----|--------|
| `type` | `chat_interno` |
| `tipo` | `chat_interno` |
| `conversacion_id` | id en texto |
| `mensaje_id` | id en texto |
| `requiere_accion` | `"1"` o `"0"` |

El título es el nombre de quien escribe. Si a esa persona le pidieron una acción, el título es `Acción requerida`. El cuerpo es el texto recortado a 140 caracteres, o `Archivo: {nombre}`.

Al tocar la notificación, abrir el hilo de `conversacion_id`. Este `tipo` no está en el mapa viejo de `docs/API_STAFF_FCM_DEEPLINK.md`: hay que agregarlo. No usar `id` suelto; el destino es `conversacion_id`.
