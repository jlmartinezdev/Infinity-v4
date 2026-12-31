# Sugerencias de WhatsApp con Claude

Motor `claude`: Laravel llama directo a la API de Anthropic (SDK oficial de PHP) y deja la sugerencia en el panel. **Nunca envía**: una persona aprueba cada mensaje. Está apagado hasta que se cambie el `.env`.

## Activar

1. En el servidor, instalar la dependencia nueva:

   ```bash
   composer install --no-dev --optimize-autoloader
   ```

2. Crear la clave en Claude Console, dentro de la organización que tiene el crédito, y ponerla en el `.env` del servidor. No pegarla en chats ni en el repositorio.

   ```env
   ANTHROPIC_API_KEY=
   WA_AGENT_CLAUDE_SANDBOX=true
   ```

3. Aplicar la configuración y reiniciar los workers (cargan el código y el `.env` al arrancar):

   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```

4. Probar en `/whatsapp/test-agente`. Con `WA_AGENT_CLAUDE_SANDBOX=true` solo ese chat de prueba usa Claude; los clientes siguen con el motor actual.
5. Cuando convenza, pasar los chats reales y repetir el paso 3:

   ```env
   WA_AGENT_BACKEND=claude
   ```

**Volver atrás:** poner `WA_AGENT_BACKEND=langgraph` y repetir el paso 3.

## Variables

| Variable | Defecto | Uso |
|---|---|---|
| `ANTHROPIC_API_KEY` | vacío | Clave de la API |
| `WA_AGENT_CLAUDE_SANDBOX` | `false` | El chat de prueba usa Claude |
| `WA_AGENT_CLAUDE_MODEL` | `claude-sonnet-5-6` | Modelo |
| `WA_AGENT_CLAUDE_EFFORT` | `low` | Más alto: piensa más, tarda más y cuesta más |
| `WA_AGENT_CLAUDE_TIMEOUT` | `16` | Segundos por intento |
| `WA_AGENT_CLAUDE_LIMITE` | `35` | Segundos en total (máximo 40; el job se corta a los 55) |
| `WA_AGENT_CLAUDE_USD_1M_IN` / `_OUT` / `_CACHE` | `2` / `10` / `0.10` | Precios para el costo del KPI |

## Cómo trabaja

- Un solo pedido clasifica y redacta. Las reglas están en `resources/wa/claude_sistema.txt`.
- Puede usar dos herramientas de solo lectura: medir la conexión y buscar otra cuenta.
- Los datos de transferencia salen siempre del texto oficial. Todo pasa por `ValidadorHechos`.
- Se envían a Anthropic el mensaje, el historial de hoy, la foto si hay, y estado, saldo, mora, plan y mediciones. No se agregan cédula ni teléfono, aunque pueden aparecer si el cliente los escribió.
- Si un filtro de seguridad del modelo rechaza un pedido, la API lo reintenta con otro modelo de Claude (`fallbacks: default`).

## Avisos de falla

Si la IA deja de responder, el chat muestra una franja roja. Vale también para LangGraph cuando Gemini no contesta.

- Sin crédito, clave inválida o sin clave: avisa en la primera falla.
- Cortes, límite de uso o sobrecarga: avisa a la tercera falla seguida.
- Se borra sola con la primera respuesta buena.

Claude no deja textos genéricos cuando falla: ese mensaje queda sin sugerencia.

La lectura previa de fotos (`WhatsAppImagenClasificadorService`) sigue usando Gemini. Sin Gemini, Claude ve la foto igual y reconoce los comprobantes.

## Guías sacadas de los chats

Claude estudia las respuestas que escribió el equipo y propone guías ("cuándo aplica" y "qué hacer"). Se revisan en **WhatsApp → Guías**. Solo las aprobadas se usan en las sugerencias, desde el mensaje siguiente.

Primera vez, en el servidor:

```bash
php artisan migrate --path=database/migrations/2026_12_31_150000_create_wa_guias_table.php
php artisan queue:restart
php artisan whatsapp:estudiar-chats --estimar   # cantidad y costo, sin gastar
php artisan whatsapp:estudiar-chats             # pregunta antes de empezar
```

- Lee los últimos 180 días (`--dias`) y deja de estudiar al llegar a USD 6 (`--tope-usd`). La unión final se cobra aparte del tope.
- Si falla la unión final, `--retomar` sigue sin volver a pagar lo ya estudiado.
- **Todos los lunes** desde las 05:30 estudia los últimos 7 días, con tope de USD 1, si `WA_AGENT_BACKEND=claude`. Mira sobre todo qué le corrigió el equipo a Claude. No repite guías descartadas.
- Antes de enviar los chats se quitan teléfonos, cédulas, cuentas, correos, enlaces, claves y nombres (`AnonimizadorChat`). Es un filtro automático: un nombre o una clave escritos de forma rara pueden pasar.
- Las guías no llevan montos: los precios y saldos salen del sistema.
