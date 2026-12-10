# Plantilla WhatsApp — Seguimiento de ticket

Aviso desde el número oficial para retomar el chat de una solicitud ya abierta
y así abrir la ventana de 24 h. Fuera de esa ventana el texto libre no llega:
hace falta esta plantilla APPROVED.

No menciona contraseñas ni datos de la cuenta.

## Crear en Meta

```bash
php artisan whatsapp:plantilla-ticket-seguimiento
```

O a mano en WhatsApp Manager → Plantillas de mensajes → Crear:

1. **Nombre:** `ticket_seguimiento_v2`
2. **Idioma:** `es`
3. **Categoría:** Utilidad
4. **Cuerpo** (3 variables):

```
Hola {{1}}.

Le escribimos de Interplus para retomar la conversación de su solicitud #{{2}} sobre {{3}}. Puede responder este mensaje y continuamos por aquí.
```

5. **Botones de respuesta rápida:** `Sí, retomemos` y `Más tarde`
6. Ejemplo: `Ana`, `1842`, `sin internet`
7. Enviar a revisión y esperar **APPROVED**.

### Variables

| Var | Contenido |
|-----|-----------|
| `{{1}}` | Nombre del cliente. Si no hay nombre usable, `cliente` |
| `{{2}}` | Número del ticket |
| `{{3}}` | Asunto. Si viene vacío, `soporte` |

## Configurar Infinity (`.env`)

```env
WHATSAPP_TEMPLATE_TICKET_SEGUIMIENTO=ticket_seguimiento_v2
# WHATSAPP_TEMPLATE_TICKET_SEGUIMIENTO_LANG=es
```

Luego: `php artisan config:clear`

Hasta que Meta la apruebe, el envío manual no la deja salir. Cuando esté APPROVED,
en un chat fuera de la ventana de 24 h con ticket abierto el aviso ofrece
**Retomar caso con plantilla**, con el nombre, el número y el asunto ya cargados.
