<?php

namespace App\Services\WhatsApp;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Http\Controllers\Api\V1\WaAgentToolsController;
use App\Models\WhatsappMensaje;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Redacta la sugerencia de WhatsApp con Claude. Devuelve el mismo contrato que
 * n8n y LangGraph; nunca envía mensajes. Si la API falla, informa el error y no
 * inventa un texto de relleno.
 */
class ClaudeSugerenciaService
{
    public const INTENTS = [
        'saludo', 'cuenta', 'pago', 'transferencia', 'comprobante', 'venta', 'cobertura',
        'falla', 'zona', 'wifi', 'tv', 'app', 'condiciones', 'baja', 'cierre', 'otro',
    ];

    private const MAX_VUELTAS = 4;

    private const BETA_FALLBACK = 'server-side-fallback-2026-07-01';

    /**
     * @param  array<string, mixed>  $body  payload común de WhatsAppAgentService
     * @param  array<string, mixed>  $hechos
     * @param  array{data: string, mime: string}|null  $imagen
     * @return array<string, mixed>
     */
    public function sugerir(WhatsappMensaje $mensaje, array $body, array $hechos, bool $sandbox = false, ?array $imagen = null): array
    {
        $inicio = microtime(true);
        $out = [
            'reply' => null,
            'escalate' => false,
            'cliente_id' => null,
            'motivo_escalado' => null,
            'n8n_latency_ms' => 0,
            'total_latency_ms' => 0,
            'llm_latency_ms' => 0,
            'error' => null,
            'modo' => 'claude',
            'intent' => null,
            'tools_used' => [],
            'tokens_in' => 0,
            'tokens_out' => 0,
            'costo_usd' => 0.0,
            'modelo' => (string) config('whatsapp.agent.claude.model'),
            'hechos' => $hechos,
        ];

        if (! filled(config('whatsapp.agent.claude.api_key'))) {
            $out['error'] = 'claude_sin_clave';

            return $out;
        }

        try {
            $this->conversar($mensaje, $body, $sandbox, $imagen, $inicio, $out);
        } catch (\Throwable $e) {
            $out['reply'] = null;
            $out['error'] = 'claude_'.self::motivoDeError($e);
            Log::warning('[WA agent] Claude falló', [
                'mensaje_id' => $mensaje->id,
                'motivo' => $out['error'],
                'tipo' => $e instanceof APIStatusException ? $e->getType() : $e::class,
            ]);
        }

        // Mínimo 1 ms: el KPI usa la latencia para saber que hubo una llamada.
        $out['n8n_latency_ms'] = max(1, (int) round((microtime(true) - $inicio) * 1000));
        $out['total_latency_ms'] = $out['n8n_latency_ms'];

        return $out;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{data: string, mime: string}|null  $imagen
     * @param  array<string, mixed>  $out
     */
    private function conversar(WhatsappMensaje $mensaje, array $body, bool $sandbox, ?array $imagen, float $inicio, array &$out): void
    {
        $contenido = [];
        if ($imagen !== null) {
            $contenido[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'mediaType' => $imagen['mime'], 'data' => $imagen['data']],
            ];
        }
        $contenido[] = ['type' => 'text', 'text' => $this->contexto($body, $out['hechos'])];
        $messages = [['role' => 'user', 'content' => $contenido]];
        $limite = max(10, (int) config('whatsapp.agent.claude.limite_segundos', 35));
        $porIntento = max(5.0, (float) config('whatsapp.agent.claude.timeout_segundos', 20));
        $cliente = $this->cliente();

        for ($vuelta = 1; $vuelta <= self::MAX_VUELTAS; $vuelta++) {
            // El job se corta a los 55 s: ninguna llamada puede pasar del tiempo que queda.
            $restante = $limite - (microtime(true) - $inicio);
            if ($restante < 4) {
                $out['error'] = 'claude_sin_respuesta';

                return;
            }

            $t0 = microtime(true);
            $respuesta = $cliente->beta->messages->create(
                maxTokens: 8000,
                messages: $messages,
                model: $out['modelo'],
                fallbacks: 'default',
                outputConfig: [
                    'effort' => (string) config('whatsapp.agent.claude.effort', 'low'),
                    'format' => ['type' => 'json_schema', 'schema' => self::esquema()],
                ],
                system: [[
                    'type' => 'text',
                    'text' => $this->sistema($body),
                    'cacheControl' => ['type' => 'ephemeral'],
                ]],
                tools: self::herramientas(),
                betas: [self::BETA_FALLBACK],
                requestOptions: [
                    'timeout' => min($porIntento, $restante),
                    'maxRetries' => $restante >= $porIntento * 1.5 ? 1 : 0,
                    'maxRetryDelay' => 2.0,
                ],
            );
            $out['llm_latency_ms'] += (int) round((microtime(true) - $t0) * 1000);
            $this->sumarUso($respuesta, $out);

            if ($respuesta->stopReason === 'tool_use') {
                $messages[] = ['role' => 'assistant', 'content' => $respuesta->content];
                $messages[] = ['role' => 'user', 'content' => $this->correrHerramientas($respuesta, $mensaje, $sandbox, $out)];

                continue;
            }

            if ($respuesta->stopReason !== 'end_turn') {
                $out['error'] = 'claude_'.($respuesta->stopReason ?: 'sin_respuesta');

                return;
            }

            $this->aplicarRespuesta($respuesta, $out);

            return;
        }

        $out['error'] = 'claude_sin_respuesta';
    }

    /**
     * @param  array<string, mixed>  $out
     */
    private function aplicarRespuesta(BetaMessage $respuesta, array &$out): void
    {
        $datos = null;
        foreach (array_reverse($respuesta->content) as $bloque) {
            if ($bloque->type === 'text') {
                $datos = json_decode($bloque->text, true);
                break;
            }
        }
        if (! is_array($datos)) {
            $out['error'] = 'claude_json_invalido';

            return;
        }

        $intent = in_array($datos['intent'] ?? null, self::INTENTS, true) ? $datos['intent'] : 'otro';
        $reply = trim((string) ($datos['reply'] ?? ''));
        $motivo = trim((string) ($datos['motivo_escalado'] ?? ''));

        // Los datos bancarios salen siempre del texto oficial, no del modelo.
        if ($intent === 'transferencia') {
            $oficial = trim((string) (WhatsAppAgentService::textosCanned()['transferencia'] ?? ''));
            $reply = $oficial !== '' ? $oficial : $reply;
        }

        $out['intent'] = $intent;
        $out['modo'] = 'claude_'.$intent;
        $out['escalate'] = ($datos['escalate'] ?? false) === true;
        $out['motivo_escalado'] = $out['escalate'] && $motivo !== '' ? mb_substr($motivo, 0, 200) : null;
        $out['reply'] = $reply !== '' ? mb_substr($reply, 0, 4096) : null;
        // Al derivar sin texto, procesar() pone el mensaje de derivación.
        if ($reply === '' && ! $out['escalate']) {
            $out['error'] = 'claude_sin_reply';
        }
    }

    /**
     * @param  array<string, mixed>  $out
     * @return list<array<string, mixed>>
     */
    private function correrHerramientas(BetaMessage $respuesta, WhatsappMensaje $mensaje, bool $sandbox, array &$out): array
    {
        $resultados = [];
        foreach ($respuesta->content as $bloque) {
            if ($bloque->type !== 'tool_use') {
                continue;
            }
            $t0 = microtime(true);
            $input = json_decode(json_encode($bloque->input) ?: '[]', true);
            $error = false;
            try {
                $salida = $this->ejecutar($bloque->name, is_array($input) ? $input : [], $mensaje, $sandbox, $out);
            } catch (\Throwable $e) {
                Log::notice('[WA agent] Herramienta falló', ['tool' => $bloque->name, 'error' => $e->getMessage()]);
                $salida = ['error' => 'No se pudo consultar. No afirme nada sobre este dato.'];
                $error = true;
            }
            $out['tools_used'][] = [
                'tool' => $bloque->name,
                'ok' => ! $error,
                'latency_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
            $resultados[] = [
                'type' => 'tool_result',
                'toolUseID' => $bloque->id,
                'content' => json_encode($salida, JSON_UNESCAPED_UNICODE) ?: '{}',
                'isError' => $error,
            ];
        }

        return $resultados;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    protected function ejecutar(string $nombre, array $input, WhatsappMensaje $mensaje, bool $sandbox, array &$out): array
    {
        $telefono = (string) (data_get($mensaje->payload, 'telefono_cuenta') ?: $mensaje->telefono);
        $identificador = mb_substr(trim((string) ($input['identificador'] ?? '')), 0, 60);

        if ($nombre === 'diagnosticar_conexion') {
            $datos = $this->herramienta('diagnosticar', [
                'telefono' => $telefono,
                'texto' => $identificador,
                'sandbox' => $sandbox,
            ]);
            $out['cliente_id'] = isset($datos['cliente_id']) ? (int) $datos['cliente_id'] : $out['cliente_id'];
            $out['hechos'] = WhatsAppAgentService::unificarHechos($out['hechos'], ['diagnostico' => $datos]);
            unset($datos['cliente_id']);

            return $datos;
        }

        if ($nombre === 'buscar_cuenta') {
            if ($identificador === '') {
                return ['encontrada' => false];
            }
            // Sin teléfono: si la cédula no existe, no devolver la cuenta de quien escribe.
            $datos = $this->herramienta('buscarCuenta', ['telefono' => '', 'texto' => $identificador]);
            $cuenta = is_array($datos['cuenta'] ?? null) ? $datos['cuenta'] : null;
            if ($cuenta === null) {
                return ['encontrada' => false];
            }
            $out['cliente_id'] = isset($cuenta['cliente_id']) ? (int) $cuenta['cliente_id'] : $out['cliente_id'];

            return ['encontrada' => true] + array_intersect_key($cuenta, array_flip([
                'trato', 'vocativo', 'estado', 'saldo', 'dias_mora', 'plan_nombre', 'plan_precio', 'es_antena', 'ticket_abierto',
            ]));
        }

        throw new \InvalidArgumentException('herramienta_desconocida');
    }

    /**
     * Mismas herramientas que usa LangGraph, sin pasar por HTTP.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    protected function herramienta(string $metodo, array $datos): array
    {
        $respuesta = app()->call(
            [app(WaAgentToolsController::class), $metodo],
            ['request' => Request::create('/', 'POST', $datos)],
        );
        $json = $respuesta instanceof JsonResponse ? $respuesta->getData(true) : [];

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    protected function cliente(): Client
    {
        return new Client(apiKey: (string) config('whatsapp.agent.claude.api_key'));
    }

    public static function motivoDeError(\Throwable $e): string
    {
        // El saldo agotado puede llegar como 402 o como 400 con este texto.
        if ($e instanceof PaymentRequiredException
            || ($e instanceof APIStatusException && str_contains(mb_strtolower($e->getMessage()), 'credit balance'))) {
            return 'sin_credito';
        }

        return match (true) {
            $e instanceof AuthenticationException, $e instanceof PermissionDeniedException => 'clave_invalida',
            $e instanceof RateLimitException => 'limite',
            $e instanceof OverloadedException => 'sobrecarga',
            $e instanceof APIConnectionException => 'sin_conexion',
            $e instanceof APIStatusException => 'error_api',
            default => 'excepcion',
        };
    }

    /**
     * Parte fija del pedido: va primero y se guarda en caché de la API.
     *
     * @param  array<string, mixed>  $body
     */
    private function sistema(array $body): string
    {
        $partes = [trim((string) File::get(resource_path('wa/claude_sistema.txt')))];
        foreach ([
            'ESTILO INTERPLUS' => $body['estilo_interplus'] ?? '',
            'GUÍAS DEL EQUIPO (cómo resuelve Interplus cada situación)' => app(WaGuiaService::class)->textoAprobadas(),
            'PLANES (instrucciones internas; no las copie al cliente)' => $body['planes_prompt'] ?? '',
            'PLANES (formato para el cliente)' => $body['planes_texto'] ?? '',
            'BENEFICIOS (texto oficial)' => $body['texto_beneficios'] ?? '',
            'CONDICIONES DEL SERVICIO (texto oficial)' => $body['texto_condiciones'] ?? '',
        ] as $titulo => $texto) {
            $texto = trim((string) $texto);
            if ($texto !== '') {
                $partes[] = $titulo."\n".$texto;
            }
        }

        return implode("\n\n", $partes);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $hechos
     */
    private function contexto(array $body, array $hechos): string
    {
        // Sin cédula ni teléfono: no hacen falta para redactar.
        $datos = array_filter([
            'fecha_hora' => now()->format('d/m/Y H:i'),
            'horario_laboral' => $body['horario_laboral'] ?? null,
            'vocativo' => $body['vocativo'] ?? null,
            'estado_servicio' => $body['estado_servicio'] ?? 'sin cliente identificado',
            'saldo_pendiente_gs' => $body['saldo_pendiente'] ?? null,
            'dias_mora' => $body['dias_mora'] ?? null,
            'plan_actual' => $body['plan_nombre'] ?? null,
            'plan_precio_gs' => $body['plan_precio'] ?? null,
            'es_antena' => $body['es_antena'] ?? null,
            'ticket_abierto' => $body['ticket_abierto'] ?? null,
            'cobertura_aprobada' => $body['cobertura_aprobada'] ?? null,
            'tipo_imagen' => $body['tipo_imagen'] ?? null,
            'texto_en_imagen' => $body['ocr_texto'] ?? null,
            'mediciones' => $hechos,
            'casos_parecidos' => $body['conocimiento'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        $bloques = [
            'memoria_interna' => $body['memoria_instrucciones'] ?? '',
            'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}',
            'historial' => ($body['historial_texto'] ?? '') ?: 'Sin mensajes previos hoy.',
            'guia_asesor' => $body['instruccion_guia_asesor'] ?? '',
            'mensaje_cliente' => $body['mensaje'] ?? '',
        ];
        $texto = '';
        foreach ($bloques as $nombre => $valor) {
            $valor = trim((string) $valor);
            if ($valor !== '') {
                // El cliente no puede cerrar un bloque ni abrir otro.
                $valor = str_replace(['<', '>'], ['‹', '›'], $valor);
                $texto .= "<{$nombre}>\n{$valor}\n</{$nombre}>\n\n";
            }
        }

        return trim($texto);
    }

    /**
     * @param  array<string, mixed>  $out
     */
    private function sumarUso(BetaMessage $respuesta, array &$out): void
    {
        $uso = $respuesta->usage;
        $nuevos = (int) ($uso->inputTokens ?? 0);
        $leidos = (int) ($uso->cacheReadInputTokens ?? 0);
        $guardados = (int) ($uso->cacheCreationInputTokens ?? 0);
        $salida = (int) ($uso->outputTokens ?? 0);
        $in = (float) config('whatsapp.agent.claude.usd_por_1m_in', 2.0);
        $sale = (float) config('whatsapp.agent.claude.usd_por_1m_out', 10.0);
        $cache = (float) config('whatsapp.agent.claude.usd_por_1m_cache', 0.10);

        $out['tokens_in'] += $nuevos + $leidos + $guardados;
        $out['tokens_out'] += $salida;
        $out['costo_usd'] += ($nuevos * $in + $guardados * $in * 1.25 + $leidos * $cache + $salida * $sale) / 1_000_000;
    }

    /**
     * @return array<string, mixed>
     */
    private static function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'intent' => ['type' => 'string', 'enum' => self::INTENTS],
                'reply' => ['type' => 'string'],
                'escalate' => ['type' => 'boolean'],
                'motivo_escalado' => ['type' => 'string'],
            ],
            'required' => ['intent', 'reply', 'escalate', 'motivo_escalado'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function herramientas(): array
    {
        return [
            [
                'name' => 'diagnosticar_conexion',
                'description' => 'Mide ahora la conexión del cliente que escribe y revisa mora y cortes de zona. Solo lectura. Con identificador mide la cuenta de ese titular.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'identificador' => ['type' => 'string', 'description' => 'Cédula o teléfono del titular, solo si el cliente lo escribió. Si no, texto vacío.'],
                    ],
                    'required' => ['identificador'],
                    'additionalProperties' => false,
                ],
                'strict' => true,
            ],
            [
                'name' => 'buscar_cuenta',
                'description' => 'Busca estado, saldo y plan de la cuenta de una cédula o teléfono que el cliente escribió. Solo lectura.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'identificador' => ['type' => 'string', 'description' => 'Cédula o teléfono tal como lo escribió el cliente.'],
                    ],
                    'required' => ['identificador'],
                    'additionalProperties' => false,
                ],
                'strict' => true,
            ],
        ];
    }
}
