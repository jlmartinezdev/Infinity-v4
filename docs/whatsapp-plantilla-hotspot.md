# Plantillas WhatsApp — Pack Wi-Fi

El comprador deja su WhatsApp en la página de gigas. Interplus le manda el link de pago
y, cuando TPago confirma, el usuario y el PIN al mismo número. Fuera de las 24 h hace
falta que las dos plantillas estén **APPROVED**.

## Crear en Meta

```bash
php artisan whatsapp:plantillas-hotspot
```

O a mano en WhatsApp Manager → Plantillas de mensajes → Crear. Categoría: **Utilidad**. Idioma: `es`.

### `hotspot_wifi_pago`

Cuerpo:

```
Hola. Le escribimos de Interplus.

El link para pagar su Wi-Fi ya está listo.
Plan: {{1}}
Monto: {{2}}

Cuando el pago se confirme, le enviamos el usuario y el PIN por este mismo WhatsApp.
```

Botón **Visitar sitio web**, texto `Pagar ahora`, URL dinámica:

`https://www.tpago.com.py/links?alias={{1}}`

Ejemplo del botón: `https://www.tpago.com.py/links?alias=ABC12345`

| Var | Contenido |
|-----|-----------|
| `{{1}}` | Nombre del plan |
| `{{2}}` | Monto, por ejemplo `10.000 Gs.` |
| Botón | Solo el alias de TPago |

### `hotspot_wifi_acceso_v3`

Cuerpo:

```
Confirmamos su compra de Wi-Fi en Interplus.

Plan: {{1}}
En la pantalla del Wi-Fi Zone, el primer campo es {{2}} y el segundo campo es {{3}}.

Guarde este mensaje para volver a conectarse.
```

Meta clasifica como autenticación un texto que dice «PIN» o «clave». Por eso el primer campo es el usuario y el segundo es la clave, sin esas palabras.

| Var | Contenido |
|-----|-----------|
| `{{1}}` | Nombre del plan |
| `{{2}}` | Usuario (primer campo, CI o RUC) |
| `{{3}}` | Clave (segundo campo) |

Enviar a revisión y esperar **APPROVED**. Hasta entonces el envío falla y la página ofrece abrir el pago ahí mismo.

## Configurar

```env
WHATSAPP_TEMPLATE_HOTSPOT_PAGO=hotspot_wifi_pago
WHATSAPP_TEMPLATE_HOTSPOT_PAGO_LANG=es
WHATSAPP_TEMPLATE_HOTSPOT_ACCESO=hotspot_wifi_acceso_v3
WHATSAPP_TEMPLATE_HOTSPOT_ACCESO_LANG=es
```
