# API Hotspot

Contrato para el programador de la app **Interplus Clientes**.

Hay dos productos. No se mezclan.

| Producto | Quién entra | Auth |
|----------|-------------|------|
| Venta de gigas | Cualquiera en **InterPlus Wi-Fi Zone** | Ninguna |
| Slots del abonado | El cliente de fibra, con su documento | `Authorization: Bearer <token>` |

La red del hotspot es el segundo SSID **InterPlus Wi-Fi Zone**. No es el Wi‑Fi de la casa. La app no configura la ONU ni habla con el router.

La promo de 24 horas gratis del portal cautivo no pasa por esta API.

Base: `https://infinityisppro.net/api`

---

## Consumo

El mismo objeto en la compra pagada y en cada slot. Sale de RADIUS (sesiones cerradas y la abierta). Se actualiza cerca de cada minuto. Si todavía no navegó, `bytes` es `0`.

```json
{
  "bytes": 536870912,
  "usado_texto": "512 MB",
  "cuota_gb": 2,
  "restante_bytes": 1610612736,
  "restante_texto": "1,5 GB",
  "porcentaje": 25,
  "ilimitado": false,
  "etiqueta": "512 MB / 2 GB"
}
```

| Campo | Tipo | Uso en la app |
|-------|------|----------------|
| `bytes` | int | Octetos usados. |
| `usado_texto` | string | Listo: `512 MB`, `1,5 GB`. |
| `cuota_gb` | int o null | Tope. `null` si no hay tope. |
| `restante_bytes` | int o null | Octetos que faltan. `null` si no hay tope. |
| `restante_texto` | string o null | Listo para mostrar. |
| `porcentaje` | number o null | 0 a 100. `null` si no hay tope. Sirve para la barra. |
| `ilimitado` | bool | Sin tope de gigas. |
| `etiqueta` | string | Una línea: `512 MB / 2 GB` o `1,2 GB · ilimitado`. |

---

## 1. Venta de gigas

Sin token. `Content-Type: application/json`. `Accept: application/json`.  
CORS: `Access-Control-Allow-Origin: *`. Caché: `no-store`.  
`OPTIONS` de estas rutas responde `204`.

### Flujo

1. `GET /api/hotspot/planes`
2. El cliente elige un plan.
3. `POST /api/hotspot/comprar` con `plan_id`. Guardar `token` y abrir `checkout_url` (TPago / Bancard).
4. Mientras el checkout está abierto, `GET /api/hotspot/ventas/{token}` cada 3 o 4 segundos.
5. Si `estado` es `pagado`, cerrar el checkout y mostrar `username` y `password`. Esos datos entran en el portal de **InterPlus Wi-Fi Zone**.
6. Después se puede volver a consultar el mismo `GET` para refrescar `consumo`.
7. Si `estado` es `rechazado` o `error`, dejar de consultar y ofrecer reintentar.

El pago lo confirma Bancard contra Infinity. La app no llama a ningún webhook.

### `GET /api/hotspot/planes`

Tope: 60 por minuto. Solo planes activos. Puede venir `{"planes":[]}`.

```json
{
  "planes": [
    {
      "id": 3,
      "nombre": "2 GB",
      "gigas": 2,
      "ilimitado": false,
      "precio": 10000,
      "precio_texto": "10.000 Gs.",
      "vigencia": "1 día"
    },
    {
      "id": 7,
      "nombre": "Ilimitado",
      "gigas": null,
      "ilimitado": true,
      "precio": 15000,
      "precio_texto": "15.000 Gs.",
      "vigencia": "1 día"
    }
  ]
}
```

| Campo | Tipo | Uso |
|-------|------|-----|
| `id` | int | Se manda en `comprar`. |
| `nombre` | string | Título de la tarjeta. |
| `gigas` | int o null | `null` = sin tope. Mostrar «Ilimitado». |
| `ilimitado` | bool | Igual que `gigas === null`. |
| `precio` | int | Guaraníes, sin decimales. |
| `precio_texto` | string | Ya formateado: `10.000 Gs.` |
| `vigencia` | string | `1 día`, `7 días`, `12 horas`, `Hasta agotar los gigas`, `Sin vencimiento`. |

### `POST /api/hotspot/comprar`

Tope: 12 por minuto.

```json
{
  "plan_id": 3,
  "mac": "AA:BB:CC:DD:EE:FF"
}
```

| Campo | Regla |
|-------|--------|
| `plan_id` | Obligatorio. Entero. Tiene que ser un `id` del listado. |
| `mac` | Opcional. Con `:` o `-`. Si no es una MAC, se ignora. |

`200`

```json
{
  "token": "k3mN0pQ8rT2vX7yZ1aB4cD6eF8gH0jK2lM4nP6q",
  "checkout_url": "https://comercios.bancard.com.py/links?alias=ABC",
  "monto": 10000,
  "gigas": 2,
  "nombre": "2 GB",
  "precio_texto": "10.000 Gs."
}
```

| Campo | Tipo | Uso |
|-------|------|-----|
| `token` | string | 40 caracteres. Identifica la compra. No es usuario ni clave. |
| `checkout_url` | string | Abrir tal cual. |
| `monto` | int | Guaraníes a cobrar. |
| `gigas` | int | Un plan ilimitado llega acá como `0`. En el listado el mismo plan tiene `gigas: null`. |
| `nombre` | string | Nombre del plan al comprar. |
| `precio_texto` | string | Igual que en el listado. |

No trae `username` ni `password`. Si la misma MAC repite el mismo plan dentro de 20 minutos y el pago sigue pendiente, vuelve el mismo `token` y la misma `checkout_url`.

Errores. Un solo campo `mensaje`, no el formato `errors` de Laravel.

`422` `{ "mensaje": "Ese plan no está a la venta." }`  
También si falta `plan_id`, o si TPago no está: `El pago con TPago no está disponible.`

`502` `{ "mensaje": "No se pudo abrir el pago. Intentá de nuevo en un momento." }`

### `GET /api/hotspot/ventas/{token}`

`token`: 20 a 80 caracteres, letras y números. Tope: 60 por minuto.

Pendiente `200`

```json
{
  "estado": "pendiente",
  "gigas": 2,
  "monto": 10000,
  "checkout_url": "https://comercios.bancard.com.py/links?alias=ABC"
}
```

Pagado `200`

```json
{
  "estado": "pagado",
  "gigas": 2,
  "monto": 10000,
  "checkout_url": null,
  "username": "9123456789",
  "password": "4821",
  "vence_at": "2026-12-02T10:49:00-03:00",
  "consumo": { }
}
```

`consumo` es el objeto de la sección Consumo. En un plan ilimitado, `gigas` es `0` y `consumo.ilimitado` es `true`.

| Campo | Cuándo | Significado |
|-------|--------|-------------|
| `estado` | siempre | `pendiente`, `pagado`, `rechazado`, `error` |
| `gigas` | siempre | Entero. `0` = ilimitado. |
| `monto` | siempre | Guaraníes. |
| `checkout_url` | siempre | Con valor solo si sigue `pendiente`. Si no, `null`. |
| `username` | solo `pagado` | 10 dígitos. Empieza con `9`. |
| `password` | solo `pagado` | PIN de 4 dígitos. Mostrarlo para copiar. No vuelve en otro endpoint. |
| `vence_at` | solo `pagado` | ISO 8601, o `null` si no vence por tiempo. |
| `consumo` | solo `pagado` | Tráfico de esa cuenta. |

`username`, `password` y `consumo` no vienen en `pendiente`, `rechazado` ni `error`.

`404` `{ "mensaje": "No está esa compra." }`

Dejar de consultar el pago cuando el estado deja de ser `pendiente`. `rechazado`: el pago no se acreditó. `error`: falló al abrir el cobro; se puede comprar de nuevo.

El acceso corta al llegar a `vence_at` o al agotar los gigas, lo que ocurra primero.

---

## 2. Slots del abonado

Auth: `Authorization: Bearer <token>` del cliente.  
Prefijo: `/api/v1/portal/v1/hotspot/slots`  
Permiso: `portal.cuenta.ver`.  
Respuesta envuelta: `{ "success": true, "message": "...", "data": ... }`.

Requiere el flag `hotspot_slots` en `enabled`.

`GET /api/v1/portal/v1/feature-flags`

| `state` | Qué hace la app |
|---------|-----------------|
| `enabled` | Mostrar el módulo y llamar a la API. |
| `coming_soon` | Chip «Pronto». No hacer POST, PATCH ni DELETE. |
| `hidden` | No mostrar el módulo. |

Si el panel baja el flag, la API responde `403` aunque la pantalla haya quedado abierta.

Reglas:

- Usuario del slot 1 = documento. Slot 2 y 3 = `documento-2` y `documento-3`.
- PIN de exactamente 4 dígitos.
- Cupo según el plan: Básico 1, Estándar 2, Premium 3. El nivel sale del nombre del plan. Un plan sin esas palabras cuenta como básico. Si hay varios servicios, manda el de mayor nivel. Los cancelados no cuentan.
- Un slot que el plan ya no incluye queda suspendido (`fuera_del_plan: true`). RADIUS lo rechaza. Vuelve solo si el cliente sube de plan.
- Crear, cambiar PIN o borrar sincroniza RADIUS.
- Los slots del plan se crean sin pago. Los que pasan de ese cupo, hasta 3, se agregan comprando un paquete de gigas o uno ilimitado. Un plan Premium ya tiene los 3 y no puede comprar otro.

### `GET /api/v1/portal/v1/hotspot/slots`

```json
{
  "success": true,
  "data": {
    "max": 2,
    "max_absoluto": 3,
    "plan_nivel": "estandar",
    "ocupados": 1,
    "slots_libres": [2],
    "slots": [
      {
        "id": 88,
        "slot_numero": 1,
        "fuera_del_plan": false,
        "username": "1234567",
        "password_masked": "••••",
        "servicio_id": 1020,
        "servicio_label": "#1020 · Plan 50 Mbps",
        "perfil": null,
        "last_synced": null,
        "comment": "Juan Pérez",
        "consumo": { }
      }
    ],
    "servicios": [
      { "servicio_id": 1020, "label": "#1020 · Plan 50 Mbps" }
    ],
    "compra": {
      "puede": true,
      "slots_libres": [3],
      "planes": [
        {
          "id": 3,
          "nombre": "2 GB",
          "gigas": 2,
          "ilimitado": false,
          "precio": 10000,
          "precio_texto": "10.000 Gs.",
          "vigencia": "1 día"
        }
      ]
    }
  }
}
```

`max` es el cupo del plan. `max_absoluto` es el tope del sistema (3). `plan_nivel`: `basico`, `estandar`, `premium` o `null`. `slots_libres` son solo los que el plan permite crear sin pagar. El listado no trae el PIN en claro.

`compra.puede` es `true` cuando todavía entra un slot pago. `compra.slots_libres` son esos números (por ejemplo un Básico con el slot 1 ocupado tiene `[2, 3]`). `compra.planes` es el catálogo a la venta, gigas o ilimitado. Sirve para agregar un slot y también para renovar.

Cada slot dice si fue comprado:

| Campo | Significado |
|-------|-------------|
| `comprado` | `true` si el slot se pagó. `false` si lo da el plan. |
| `gigas` | Tope del paquete comprado. `null` en un slot del plan o en uno ilimitado. |
| `ilimitado` | El paquete comprado no tiene tope de gigas. |
| `vence_at` | Vencimiento del paquete. `null` en un slot del plan. |
| `vencido` | `true` cuando ya pasó `vence_at`. RADIUS lo rechaza. |
| `consumo` | En un slot comprado la cuota es la del paquete. En uno del plan, la del perfil. |
| `puede_renovar` | `true` cuando ese slot ya gastó sus gigas. Un ilimitado queda en `false`. Cualquier cliente, también el slot que da el plan. |

### `POST /api/v1/portal/v1/hotspot/slots`

```json
{
  "servicio_id": 1020,
  "slot_numero": 2,
  "password": "4821"
}
```

| Campo | Default |
|-------|---------|
| `servicio_id` | Primer servicio del cliente |
| `slot_numero` | Primer slot libre |
| `password` | PIN aleatorio de 4 dígitos |

`201`. El slot en `data`, con `password` en claro y `consumo`. Mostrar el PIN una vez. Este alta es solo para un número de `slots_libres` (los del plan).

### `POST /api/v1/portal/v1/hotspot/slots/comprar`

Agrega un slot por encima del plan. Body:

```json
{ "plan_id": 3 }
```

`plan_id` es un `id` de `compra.planes` (o del catálogo público).

`200`

```json
{
  "success": true,
  "message": "Pago del slot abierto.",
  "data": {
    "token": "k3mN0pQ8rT2vX7yZ1aB4cD6eF8gH0jK2lM4nP6q",
    "checkout_url": "https://comercios.bancard.com.py/links?alias=ABC",
    "monto": 10000,
    "gigas": 2,
    "nombre": "2 GB",
    "precio_texto": "10.000 Gs.",
    "slot_numero": 2,
    "ilimitado": false
  }
}
```

Abrir `checkout_url`. El slot no existe hasta que el pago se acredita. Se puede consultar `GET /api/hotspot/ventas/{token}` igual que una venta suelta: al pasar a `pagado` trae el usuario (documento del cliente, o `documento-2` / `documento-3`) y el PIN. También aparece en el listado de slots, con `comprado: true`.

Un plan ilimitado llega con `gigas: 0` e `ilimitado: true`. Si la misma cuenta repite el mismo plan dentro de 20 minutos y el pago sigue pendiente, vuelve el mismo checkout.

`422` si el plan no está a la venta, si ya están los 3 slots, si no hay documento o si no hay servicio activo. `403` si el flag no está `enabled`. `502` si TPago no pudo abrir el cobro.

### `POST /api/v1/portal/v1/hotspot/slots/{id}/renovar`

Cualquier cliente puede renovar un slot cuando `puede_renovar` es `true`. El plan sale de `compra.planes`. No crea otro usuario: recarga ese slot y el contador de gigas vuelve a cero.

```json
{ "plan_id": 7 }
```

`200`. Misma forma que `comprar`: `token`, `checkout_url`, `slot_numero`, `gigas`, `ilimitado`. Al acreditarse el pago, el slot queda con el paquete nuevo y `vence_at` desde ese momento.

`422` si el slot todavía tiene gigas, si el plan no está a la venta, o si el slot es de otra cuenta. Un ilimitado no se renueva por esta vía.

### `PATCH /api/v1/portal/v1/hotspot/slots/{id}`

```json
{ "password": "9910" }
```

`200`. El slot con `password` en claro y `consumo`.

### `DELETE /api/v1/portal/v1/hotspot/slots/{id}`

`200`

```json
{ "success": true, "message": "Usuario hotspot eliminado." }
```

`403` si el flag no está `enabled`. `422` por cupo, PIN inválido o slot de otra cuenta.

### Pantalla

- Listar slots y el consumo de cada uno.
- «Agregar» solo si `slots_libres` no está vacío. Es el slot del plan, sin pago.
- «Agregar con gigas» solo si `compra.puede` es `true`. Muestra `compra.planes` y llama a `POST .../slots/comprar`.
- «Renovar» en el slot con `puede_renovar`. Usa los mismos `compra.planes` y llama a `POST .../slots/{id}/renovar`.
- Los que tienen `fuera_del_plan: true` se muestran suspendidos.
- Usuario y PIN en claro solo al crear o al cambiar el PIN.

El flag se tilda en `https://infinityisppro.net/loyalty/app-config`, select **Slots Hotspot**.

---

## Rutas

| Método | Path | Auth |
|--------|------|------|
| GET | `/api/hotspot/planes` | No |
| POST | `/api/hotspot/comprar` | No |
| GET | `/api/hotspot/ventas/{token}` | No |
| GET | `/api/v1/portal/v1/hotspot/slots` | Bearer |
| POST | `/api/v1/portal/v1/hotspot/slots` | Bearer |
| POST | `/api/v1/portal/v1/hotspot/slots/comprar` | Bearer |
| POST | `/api/v1/portal/v1/hotspot/slots/{id}/renovar` | Bearer |
| PATCH | `/api/v1/portal/v1/hotspot/slots/{id}` | Bearer |
| DELETE | `/api/v1/portal/v1/hotspot/slots/{id}` | Bearer |
| GET | `/api/v1/portal/v1/feature-flags` | Bearer |

`GET /api/hotspot/cuenta-por-mac` es del portal cautivo. No devuelve el PIN. La app no lo usa.
