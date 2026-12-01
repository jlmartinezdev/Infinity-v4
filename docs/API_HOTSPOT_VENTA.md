# API Hotspot — venta de gigas

Contrato para el programador de la app **Interplus Clientes**.

Esto es la compra de un paquete de gigas para la red **InterPlus Wi-Fi Zone**. No usa el token del cliente. Es distinta de los slots del abonado (usuario del plan de fibra): esos siguen en `docs/API_PORTAL_CAMBIO_CLAVE_HOTSPOT.md`, sección 4.

Base: `https://infinityisppro.net/api`  
Auth: ninguna.  
Formato: `Content-Type: application/json` · `Accept: application/json`  
CORS: `Access-Control-Allow-Origin: *`  
Caché: `Cache-Control: no-store`

---

## Flujo

1. `GET /hotspot/planes`
2. El cliente elige un plan.
3. `POST /hotspot/comprar` con `plan_id`. Guardar `token` y abrir `checkout_url` (TPago / Bancard) en el navegador o webview.
4. Mientras el checkout está abierto, consultar `GET /hotspot/ventas/{token}` cada 3 o 4 segundos.
5. Si `estado` es `pagado`, cerrar el checkout y mostrar `username` y `password` una sola vez. Esos datos entran en el portal de **InterPlus Wi-Fi Zone**.
6. Si `estado` es `rechazado` o `error`, dejar de consultar y ofrecer reintentar.

El pago lo confirma Bancard contra Infinity. La app no llama a ningún webhook.

La promo de 24 horas gratis del portal cautivo no pasa por esta API.

---

## 1. Listar planes

`GET /api/hotspot/planes`  
Tope: 60 pedidos por minuto.

`200`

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

| Campo | Tipo | Uso en la app |
|-------|------|----------------|
| `id` | int | Se manda en `comprar`. |
| `nombre` | string | Título de la tarjeta. |
| `gigas` | int o null | `null` = sin tope de gigas. Mostrar «Ilimitado». |
| `ilimitado` | bool | Misma idea que `gigas === null`. |
| `precio` | int | Guaraníes, sin decimales. |
| `precio_texto` | string | Ya formateado, por ejemplo `10.000 Gs.` |
| `vigencia` | string | Texto listo: `1 día`, `7 días`, `12 horas`, `Hasta agotar los gigas`, `Sin vencimiento`. |

Solo vienen planes activos, ordenados por el panel. Un plan oculto no aparece. La lista puede venir vacía: `{"planes":[]}`.

---

## 2. Abrir el pago

`POST /api/hotspot/comprar`  
Tope: 12 pedidos por minuto.

```json
{
  "plan_id": 3,
  "mac": "AA:BB:CC:DD:EE:FF"
}
```

| Campo | Regla |
|-------|--------|
| `plan_id` | Obligatorio. Entero. Tiene que ser un `id` del listado. |
| `mac` | Opcional. `AA:BB:CC:DD:EE:FF` o con guiones. Si no es una MAC, se ignora. No es un error. |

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
| `checkout_url` | string | Abrir tal cual. No armar la URL a mano. |
| `monto` | int | Guaraníes a cobrar. |
| `gigas` | int | En esta respuesta un plan ilimitado llega como `0`. En el listado el mismo plan tiene `gigas: null` e `ilimitado: true`. Mostrar «Ilimitado» si es `0`. |
| `nombre` | string | Nombre del plan al momento de comprar. |
| `precio_texto` | string | Igual que en el listado. |

Esta respuesta no trae `username` ni `password`.

Si la misma MAC repite el mismo plan dentro de 20 minutos y el pago sigue pendiente, vuelve el mismo `token` y la misma `checkout_url`.

Errores. El cuerpo es un solo mensaje, no el formato `errors` de Laravel:

`422`

```json
{ "mensaje": "Ese plan no está a la venta." }
```

También `422` si falta `plan_id` o si TPago no está disponible (`El pago con TPago no está disponible.`).

`502`

```json
{ "mensaje": "No se pudo abrir el pago. Intentá de nuevo en un momento." }
```

---

## 3. Estado de la compra

`GET /api/hotspot/ventas/{token}`  
`token`: 20 a 80 caracteres, letras y números.  
Tope: 60 pedidos por minuto.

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
  "vence_at": "2026-12-02T10:49:00-03:00"
}
```

| Campo | Cuándo | Significado |
|-------|--------|-------------|
| `estado` | siempre | `pendiente`, `pagado`, `rechazado`, `error` |
| `gigas` | siempre | Entero. `0` = ilimitado. |
| `monto` | siempre | Guaraníes. |
| `checkout_url` | siempre | Solo viene con valor si sigue `pendiente`. Si no, `null`. |
| `username` | solo `pagado` | 10 dígitos. Empieza con `9`. Es el usuario del portal. |
| `password` | solo `pagado` | PIN de 4 dígitos. Mostrarlo para copiar. No vuelve en otro endpoint. |
| `vence_at` | solo `pagado` | ISO 8601, o `null` si el plan no vence por tiempo. |

`username` y `password` no vienen en `pendiente`, `rechazado` ni `error`.

`404`

```json
{ "mensaje": "No está esa compra." }
```

Dejar de consultar cuando el estado deja de ser `pendiente`. Un `rechazado` es un pago que no se acreditó. Un `error` es un fallo al abrir el cobro: la app puede ofrecer comprar de nuevo.

---

## Qué hace el cliente con el usuario

1. Se conecta a la red **InterPlus Wi-Fi Zone** (segundo SSID de la ONU, no el Wi‑Fi de su casa).
2. Se abre el portal cautivo.
3. Entra con `username` y `password`.
4. La cuota es `gigas` (o sin tope si es `0`). El acceso corta al llegar a `vence_at` o al agotar los gigas, lo que ocurra primero.

La app no configura la ONU ni habla con el router. Eso lo hace el panel.

---

## Qué no usar

| Ruta | Por qué |
|------|---------|
| `GET /api/hotspot/cuenta-por-mac` | La usa el portal cautivo. No devuelve el PIN. |
| `GET/POST/PATCH/DELETE /api/v1/portal/v1/hotspot/slots` | Usuarios del abonado de fibra, con Bearer. Otro contrato. |

`OPTIONS` de las tres rutas de venta responde `204` y solo sirve para CORS.
