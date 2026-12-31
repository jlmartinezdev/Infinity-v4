<?php

namespace App\Services\WhatsApp;

use App\Jobs\ProcesarWhatsappAgentJob;
use App\Models\Plan;
use App\Models\WhatsappMensaje;
use App\Services\PedidoNodoOpcionesService;
use App\Services\WhatsApp\Soporte\FraseCliente;
use App\Services\WhatsApp\Soporte\TratoCliente;
use App\Services\WhatsApp\Soporte\SoporteOrquestador;
use App\Services\WhatsApp\Soporte\SoporteTexto;
use App\Support\SoporteAdminConfig;
use App\Support\WaAgenteSalud;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Plugin N8N: reenvía texto entrante, envía reply y escala a ticket si corresponde.
 */
class WhatsAppAgentService
{
    public const CONTEXTO = 'wa_agent';

    public const CONTEXTO_TEST = WhatsappMensaje::CONTEXTO_TEST_N8N;

    public const PREFIJO_TEST = WhatsappMensaje::TELEFONO_SANDBOX_PREFIX;

    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly WhatsAppInboundTicketService $inboundTickets,
        private readonly WhatsAppImagenClasificadorService $imagenes,
        private readonly SoporteOrquestador $soporte,
        private readonly WhatsAppOutboundNotifier $salientes,
    ) {}

    public function isEnabled(): bool
    {
        if (! (bool) config('whatsapp.agent.enabled')) {
            return false;
        }

        return match ($this->backendActivo(false)) {
            // Sin clave igual se procesa: así la falla queda registrada y el panel la avisa.
            'claude' => true,
            'langgraph' => filled(config('whatsapp.agent.langgraph_url')),
            default => filled(config('whatsapp.agent.url')),
        };
    }

    /** n8n | langgraph | claude */
    public function backendActivo(bool $sandbox = false): string
    {
        $backend = strtolower(trim((string) config('whatsapp.agent.backend', 'n8n')));
        if ($sandbox && (bool) config('whatsapp.agent.claude.sandbox', false)) {
            return 'claude';
        }
        if (in_array($backend, ['langgraph', 'claude'], true)) {
            return $backend;
        }
        if ($sandbox && (bool) config('whatsapp.agent.langgraph_sandbox', true)
            && filled(config('whatsapp.agent.langgraph_url'))) {
            return 'langgraph';
        }

        return 'n8n';
    }

    public function debeProcesar(WhatsappMensaje $mensaje): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        if (! $mensaje->esEntrada()) {
            return false;
        }

        $esTexto = $mensaje->tipo === 'text' && trim((string) $mensaje->cuerpo) !== '';
        $esImagen = $mensaje->tipo === 'image';
        if (! $esTexto && ! $esImagen) {
            return false;
        }

        if ($this->yaProcesado($mensaje)) {
            return false;
        }

        if ((bool) config('whatsapp.agent.auto_send') && $this->humanoAtendiendo($mensaje)) {
            return false;
        }

        return true;
    }

    public function dispatchAfterResponse(WhatsappMensaje $mensaje): void
    {
        $espera = max(8, (int) config('whatsapp.agent.rafaga_espera', 12));
        $id = (int) $mensaje->id;
        // La cola sync ignora delay(). Se espera en este proceso, después del 200 a Meta.
        app()->terminating(function () use ($espera, $id) {
            sleep($espera);
            app()->call([new ProcesarWhatsappAgentJob($id), 'handle']);
        });
    }

    /**
     * @return array{
     *   ok: bool,
     *   reply: string|null,
     *   escalate: bool,
     *   cliente_id: int|null,
     *   motivo_escalado: string|null,
     *   n8n_latency_ms: int,
     *   error: string|null,
     *   enviado: bool,
     *   ticket_id: int|null,
     *   modo: string|null
     * }
     */
    public function procesar(WhatsappMensaje $mensaje, ?bool $enviar = null, bool $sandbox = false, bool $forzar = false): array
    {
        // Revisión siempre: el job llega con null y no sale a WhatsApp.
        // Solo un humano (panel o artisan --enviar) pasa true.
        $enviar = $sandbox ? false : $enviar === true;

        if (! $forzar && $this->yaProcesado($mensaje)) {
            return $this->resultadoVacio('duplicado');
        }

        try {
            if (app(WaAgentAnalyticsService::class)->capturarCsatSiCorresponde($mensaje)) {
                return $this->cerrarConSoporte($mensaje, [
                    'reply' => 'Gracias por su calificación. Quedamos a las órdenes.',
                    'escalate' => false,
                    'cliente_id' => $mensaje->cliente_id,
                    'motivo_escalado' => null,
                    'n8n_latency_ms' => 0,
                    'error' => null,
                    'modo' => 'csat',
                    'resumen_admin' => 'CSAT registrado',
                    'diagnostico' => null,
                ], $enviar, $sandbox);
            }
        } catch (\Throwable) {
            // seguir flujo normal
        }

        $clasificacion = $this->clasificarImagenSiCorresponde($mensaje);
        $this->aplicarVisionAlMensaje($mensaje, $clasificacion);

        // Guía del asesor en el panel: forzar LLM (n8n/LangGraph) y no cortar con canned.
        $conGuiaAsesor = $this->guiaAsesorDesdeMensaje($mensaje) !== null;

        // Comprobante: frase formal fija. No dejar que el LLM diga "tu comprobante" / "Te saluda".
        if (! $conGuiaAsesor && $this->esComprobanteDetectado($mensaje, $clasificacion)) {
            return $this->cerrarConSoporte(
                $mensaje,
                $this->soporte->paqueteComprobante($mensaje),
                $enviar,
                $sandbox
            );
        }

        $backend = $this->backendActivo($sandbox);
        if (! $conGuiaAsesor && $backend === 'n8n') {
            $soporte = $this->soporte->intentar($mensaje, $sandbox);
            if ($soporte !== null) {
                return $this->cerrarConSoporte($mensaje, $soporte, $enviar, $sandbox);
            }

            // Textos canónicos (transferencia / beneficios / condiciones): sin LLM.
            $canned = $this->soporte->intentarCanned($mensaje);
            if ($canned !== null) {
                return $this->cerrarConSoporte($mensaje, $canned, $enviar, $sandbox);
            }
        }

        $consulta = match ($backend) {
            'claude' => $this->consultarClaude($mensaje, $clasificacion, $sandbox),
            'langgraph' => $this->consultarLangGraph($mensaje, $clasificacion, $sandbox),
            default => $this->consultarN8n($mensaje, $clasificacion),
        };
        $consulta['backend'] = $backend;
        if (! $sandbox) {
            $this->registrarSalud($backend, $consulta);
        }
        // Claude ve la foto: si es un comprobante, va la frase formal fija.
        if (! $conGuiaAsesor && $mensaje->tipo === 'image' && ($consulta['modo'] ?? null) === 'claude_comprobante') {
            $consulta = array_merge($consulta, $this->soporte->paqueteComprobante($mensaje));
        }
        $reply = $consulta['reply'];
        $escalate = $consulta['escalate'];
        $error = $consulta['error'];

        // Guía del panel: si el LLM escala sin usar los montos, forzar borrador útil.
        if ($conGuiaAsesor) {
            $guiaForce = $this->guiaAsesorDesdeMensaje($mensaje);
            if ($guiaForce !== null) {
                $forzado = $this->aplicarGuiaAsesorAlReply(
                    is_string($reply) ? $reply : null,
                    $guiaForce,
                    (bool) $escalate,
                );
                if ($forzado !== null) {
                    $reply = $forzado['reply'];
                    $escalate = $forzado['escalate'];
                    $consulta['reply'] = $reply;
                    $consulta['escalate'] = $escalate;
                    if (! $escalate) {
                        $consulta['motivo_escalado'] = null;
                    }
                    $consulta['modo'] = ($consulta['modo'] ?? 'guia').'_guia_asesor';
                }
            }
        }

        if ($this->replyPareceComprobanteInformal($reply)) {
            $fijo = $this->soporte->paqueteComprobante($mensaje);
            $consulta = array_merge($consulta, $fijo);
            $reply = $fijo['reply'];
            $escalate = (bool) $fijo['escalate'];
            $error = null;
        }

        $validadorOk = true;
        $validadorMotivo = null;
        if (filled($reply)) {
            $hechos = is_array($consulta['hechos'] ?? null) ? $consulta['hechos'] : [];
            $guia = $this->guiaAsesorDesdeMensaje($mensaje);
            if ($guia !== null) {
                $montosGuia = self::montosDesdeGuiaAsesor($guia);
                if ($montosGuia !== []) {
                    $hechos['precios_autorizados_guia'] = $montosGuia;
                }
            }
            $catalogo = $this->catalogoPlanes();
            $validado = app(\App\Services\WhatsApp\Soporte\ValidadorHechos::class)->validar(
                (string) $reply,
                $hechos,
                [
                    'fibra' => $catalogo['fibra'] ?? [],
                    'antena' => $catalogo['antena'] ?? [],
                    'otros' => $catalogo['otros'] ?? [],
                    'planes_texto' => $catalogo['planes_texto'] ?? '',
                ],
                self::mensajeFallback(),
            );
            if ($validado['filtrado']) {
                $validadorOk = false;
                $validadorMotivo = (string) ($validado['modo'] ?? 'filtrado');
                $reply = $validado['reply'];
                $consulta['reply'] = $reply;
                $modoPrev = is_string($consulta['modo'] ?? null) ? (string) $consulta['modo'] : '';
                $modoVal = is_string($validado['modo'] ?? null) ? (string) $validado['modo'] : '';
                // Filtro suave (saludo/tono): no pisar el modo langgraph si la respuesta sigue útil.
                $filtroSuave = $modoVal === 'n8n_filtrado'
                    && (str_starts_with($modoPrev, 'langgraph') || str_starts_with($modoPrev, 'claude'))
                    && filled($reply)
                    && trim((string) $reply) !== self::mensajeFallback();
                if ($modoVal !== '' && ! $filtroSuave) {
                    $consulta['modo'] = $modoVal;
                }
            }
        }
        $consulta['validador_ok'] = $validadorOk;
        $consulta['validador_motivo'] = $validadorMotivo;

        if ($error !== null || ($reply === null && ! $escalate)) {
            $error = $error ?: $backend.'_sin_reply';
            if ($enviar) {
                $reply = self::mensajeFallback();
            }
        }

        if ($escalate && ($reply === null || $reply === '')) {
            $reply = (string) config('whatsapp.agent.escalate_message');
        }

        if (filled($reply)) {
            $reply = $this->conSaludoDeApertura($mensaje, $reply);
        }

        $ticketId = null;
        if (! $sandbox && $escalate && ($enviar || (bool) config('whatsapp.agent.auto_ticket', false))) {
            $ticket = $this->inboundTickets->crearOAdjuntar($mensaje, false);
            $ticketId = $ticket['ticket']?->id;
        }

        $enviado = false;
        $debeEnviar = $enviar && filled($reply) && (
            ! $escalate || (bool) config('whatsapp.agent.enviar_reply_en_escalado', true)
        );

        if ($debeEnviar) {
            $salida = $this->whatsapp->sendText($mensaje->telefono, $reply, [
                'cliente_id' => $consulta['cliente_id'] ?? $mensaje->cliente_id,
                'ticket_id' => $ticketId ?? $mensaje->ticket_id,
                'contexto_tipo' => self::CONTEXTO,
                'contexto_id' => $mensaje->id,
            ]);
            $enviado = ! $salida->esFallido();
            if ($salida->esFallido()) {
                $error = trim(($error ? $error.' | ' : '').'meta: '.($salida->error_message ?: 'envio_fallido'));
            }
        }

        $this->auditarEntrada($mensaje, $consulta, $reply, $escalate, $error, $ticketId);

        Log::info('[WA agent] Procesado', [
            'message_id' => $mensaje->wamid,
            'wa_id' => $mensaje->telefono,
            'cliente_id' => $consulta['cliente_id'] ?? $mensaje->cliente_id,
            'escalate' => $escalate,
            'n8n_latency_ms' => $consulta['n8n_latency_ms'],
            'error' => $error,
            'enviado' => $enviado,
            'ticket_id' => $ticketId,
        ]);

        return [
            'ok' => $error === null,
            'reply' => $reply,
            'escalate' => $escalate,
            'cliente_id' => $consulta['cliente_id'] ?? $mensaje->cliente_id,
            'motivo_escalado' => $consulta['motivo_escalado'],
            'n8n_latency_ms' => $consulta['n8n_latency_ms'],
            'error' => $error,
            'enviado' => $enviado,
            'ticket_id' => $ticketId,
            'modo' => $consulta['modo'] ?? null,
            'resumen_admin' => $consulta['resumen_admin'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $soporte
     * @return array<string, mixed>
     */
    private function cerrarConSoporte(WhatsappMensaje $mensaje, array $soporte, bool $enviar, bool $sandbox): array
    {
        $reply = $soporte['reply'] ?? null;
        if (filled($reply)) {
            $reply = $this->conSaludoDeApertura($mensaje, $reply);
        }
        $escalate = (bool) ($soporte['escalate'] ?? false);
        $error = $soporte['error'] ?? null;
        $clienteId = $soporte['cliente_id'] ?? $mensaje->cliente_id;
        if ($clienteId && ! $mensaje->cliente_id) {
            $mensaje->cliente_id = $clienteId;
        }

        $ticketId = null;
        $abrirTicket = (bool) ($soporte['abrir_ticket'] ?? false);
        if (! $sandbox && $escalate && ($enviar || $abrirTicket || (bool) config('whatsapp.agent.auto_ticket', false))) {
            $ticket = $this->inboundTickets->crearOAdjuntar($mensaje, false, [
                'asignado_id' => data_get($soporte, 'diagnostico.asignado_id') ?: SoporteAdminConfig::usuarioId(),
                'prioridad' => 'alta',
                'datos_diagnostico' => $soporte['diagnostico'] ?? null,
                'resumen_admin' => $soporte['resumen_admin'] ?? null,
            ]);
            $ticketId = $ticket['ticket']?->id;
            $admin = SoporteAdminConfig::usuario();
            if ($admin && filled($soporte['resumen_admin'] ?? null)) {
                $this->salientes->resumenDiagnostico($admin, (string) $soporte['resumen_admin'], $ticketId);
            }
        }

        $enviado = false;
        if ($enviar && filled($reply)) {
            $salida = $this->whatsapp->sendText($mensaje->telefono, $reply, [
                'cliente_id' => $clienteId,
                'ticket_id' => $ticketId ?? $mensaje->ticket_id,
                'contexto_tipo' => self::CONTEXTO,
                'contexto_id' => $mensaje->id,
            ]);
            $enviado = ! $salida->esFallido();
            if ($salida->esFallido()) {
                $error = trim(($error ? $error.' | ' : '').'meta: '.($salida->error_message ?: 'envio_fallido'));
            }
        }

        $this->auditarEntrada($mensaje, $soporte, $reply, $escalate, $error, $ticketId);

        return [
            'ok' => $error === null,
            'reply' => $reply,
            'escalate' => $escalate,
            'cliente_id' => $clienteId,
            'motivo_escalado' => $soporte['motivo_escalado'] ?? null,
            'n8n_latency_ms' => 0,
            'error' => $error,
            'enviado' => $enviado,
            'ticket_id' => $ticketId,
            'modo' => $soporte['modo'] ?? null,
            'resumen_admin' => $soporte['resumen_admin'] ?? null,
        ];
    }

    /**
     * @return array{
     *   reply: string|null,
     *   escalate: bool,
     *   cliente_id: int|null,
     *   motivo_escalado: string|null,
     *   n8n_latency_ms: int,
     *   error: string|null
     * }
     */
    /**
     * @param  array{tipo?: string, ocr?: string, fuente?: string|null, descripcion?: string}|null  $clasificacion
     */
    public function consultarN8n(WhatsappMensaje $mensaje, ?array $clasificacion = null): array
    {
        $url = (string) config('whatsapp.agent.url');
        $secret = (string) config('whatsapp.agent.secret');
        $timeoutSec = max(1, (int) ceil(((int) config('whatsapp.agent.timeout_ms', 25000)) / 1000));
        $started = microtime(true);

        $vacio = [
            'reply' => null,
            'escalate' => false,
            'cliente_id' => null,
            'motivo_escalado' => null,
            'n8n_latency_ms' => 0,
            'error' => null,
            'modo' => null,
        ];

        if ($url === '') {
            $vacio['error'] = 'n8n_url_vacia';

            return $vacio;
        }

        // Mismo armado que LangGraph (incluye guía del asesor si viene del panel).
        $base = $this->consultarN8nPayload($mensaje, $clasificacion);
        $vacio['hechos'] = $base['hechos'] ?? [];

        try {
            $response = Http::timeout($timeoutSec)
                ->connectTimeout(5)
                ->acceptJson()
                ->withHeaders(array_filter([
                    'X-Interplus-Secret' => $secret !== '' ? $secret : null,
                ]))
                ->post($url, $base['body']);
        } catch (\Throwable $e) {
            $vacio['n8n_latency_ms'] = (int) round((microtime(true) - $started) * 1000);
            $vacio['error'] = 'n8n_excepcion: '.$e->getMessage();

            return $vacio;
        }

        $vacio['n8n_latency_ms'] = (int) round((microtime(true) - $started) * 1000);

        if ($response->status() === 401) {
            $vacio['error'] = 'n8n_unauthorized';

            return $vacio;
        }

        if (! $response->successful()) {
            $vacio['error'] = 'n8n_http_'.$response->status();

            return $vacio;
        }

        $json = $response->json();
        if (! is_array($json)) {
            $vacio['error'] = 'n8n_json_invalido';

            return $vacio;
        }

        $reply = isset($json['reply']) ? trim((string) $json['reply']) : '';
        $vacio['reply'] = $reply !== '' ? mb_substr($reply, 0, 4096) : null;
        $vacio['escalate'] = filter_var($json['escalate'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $vacio['cliente_id'] = isset($json['cliente_id']) && is_numeric($json['cliente_id'])
            ? (int) $json['cliente_id']
            : null;
        $motivo = isset($json['motivo_escalado']) ? trim((string) $json['motivo_escalado']) : '';
        $vacio['motivo_escalado'] = $motivo !== '' ? $motivo : null;
        $modo = isset($json['modo']) ? trim((string) $json['modo']) : '';
        $vacio['modo'] = $modo !== '' ? $modo : null;

        return $vacio;
    }

    /**
     * LangGraph: mismo contrato de respuesta que n8n; Laravel no corre orquestador sticky.
     *
     * @param  array{tipo?: string, ocr?: string, fuente?: string|null, descripcion?: string}|null  $clasificacion
     * @return array<string, mixed>
     */
    public function consultarLangGraph(WhatsappMensaje $mensaje, ?array $clasificacion = null, bool $sandbox = false): array
    {
        $url = (string) config('whatsapp.agent.langgraph_url');
        $secret = (string) config('whatsapp.agent.secret');
        $timeoutSec = max(1, (int) ceil(((int) config('whatsapp.agent.langgraph_timeout_ms', 35000)) / 1000));
        $started = microtime(true);

        $vacio = [
            'reply' => null,
            'escalate' => false,
            'cliente_id' => null,
            'motivo_escalado' => null,
            'n8n_latency_ms' => 0,
            'error' => null,
            'modo' => null,
            'backend' => 'langgraph',
            'intent' => null,
            'confidence' => null,
            'tools_used' => [],
            'llm_latency_ms' => null,
            'tokens_in' => null,
            'tokens_out' => null,
            'proceso_activo' => null,
            'proceso_cancelado' => false,
            'hechos' => [],
        ];

        if ($url === '') {
            $vacio['error'] = 'langgraph_url_vacia';

            return $vacio;
        }

        // Reusar el armado de payload de n8n (campos compatibles).
        $base = $this->consultarN8nPayload($mensaje, $clasificacion);
        $vacio['hechos'] = $base['hechos'] ?? [];
        $payload = $base['body'];
        $payload['sandbox'] = $sandbox;
        $payload['backend'] = 'langgraph';
        $toolsBase = trim((string) env('WA_AGENT_TOOLS_BASE_URL', ''));
        if ($toolsBase === '') {
            $toolsBase = 'http://127.0.0.1/api/v1/wa-agent/tools';
        }
        $payload['tools_base_url'] = rtrim($toolsBase, '/');

        try {
            $response = Http::timeout($timeoutSec)
                ->connectTimeout(5)
                ->acceptJson()
                ->withHeaders(array_filter([
                    'X-Interplus-Secret' => $secret !== '' ? $secret : null,
                ]))
                ->post($url, $payload);
        } catch (\Throwable $e) {
            $vacio['n8n_latency_ms'] = (int) round((microtime(true) - $started) * 1000);
            $vacio['total_latency_ms'] = $vacio['n8n_latency_ms'];
            $vacio['error'] = 'langgraph_excepcion: '.$e->getMessage();

            return $vacio;
        }

        $latency = (int) round((microtime(true) - $started) * 1000);
        $vacio['n8n_latency_ms'] = $latency;
        $vacio['total_latency_ms'] = $latency;

        if ($response->status() === 401) {
            $vacio['error'] = 'langgraph_unauthorized';

            return $vacio;
        }

        if (! $response->successful()) {
            $vacio['error'] = 'langgraph_http_'.$response->status();

            return $vacio;
        }

        $json = $response->json();
        if (! is_array($json)) {
            $vacio['error'] = 'langgraph_json_invalido';

            return $vacio;
        }

        $reply = isset($json['reply']) ? trim((string) $json['reply']) : '';
        $vacio['reply'] = $reply !== '' ? mb_substr($reply, 0, 4096) : null;
        $vacio['escalate'] = filter_var($json['escalate'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $vacio['cliente_id'] = isset($json['cliente_id']) && is_numeric($json['cliente_id'])
            ? (int) $json['cliente_id']
            : null;
        $motivo = isset($json['motivo_escalado']) ? trim((string) $json['motivo_escalado']) : '';
        $vacio['motivo_escalado'] = $motivo !== '' ? $motivo : null;
        $modo = isset($json['modo']) ? trim((string) $json['modo']) : '';
        $vacio['modo'] = $modo !== '' ? $modo : 'langgraph';
        $intent = isset($json['intent']) ? trim((string) $json['intent']) : '';
        $vacio['intent'] = $intent !== '' ? $intent : null;
        $vacio['confidence'] = isset($json['confidence']) && is_numeric($json['confidence'])
            ? (float) $json['confidence']
            : null;
        $vacio['tools_used'] = is_array($json['tools_used'] ?? null) ? $json['tools_used'] : [];
        $vacio['llm_latency_ms'] = isset($json['llm_latency_ms']) ? (int) $json['llm_latency_ms'] : null;
        $vacio['tokens_in'] = isset($json['tokens_in']) ? (int) $json['tokens_in'] : null;
        $vacio['tokens_out'] = isset($json['tokens_out']) ? (int) $json['tokens_out'] : null;
        $vacio['proceso_activo'] = isset($json['proceso_activo']) ? (string) $json['proceso_activo'] : null;
        $vacio['proceso_cancelado'] = filter_var($json['proceso_cancelado'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (isset($json['total_latency_ms']) && is_numeric($json['total_latency_ms'])) {
            $vacio['total_latency_ms'] = (int) $json['total_latency_ms'];
        }
        if (is_array($json['hechos'] ?? null)) {
            $vacio['hechos'] = self::unificarHechos($vacio['hechos'], $json['hechos']);
        }

        return $vacio;
    }

    /**
     * @param  array{tipo?: string, ocr?: string, fuente?: string|null, descripcion?: string}|null  $clasificacion
     * @return array<string, mixed>
     */
    public function consultarClaude(WhatsappMensaje $mensaje, ?array $clasificacion = null, bool $sandbox = false): array
    {
        $base = $this->consultarN8nPayload($mensaje, $clasificacion);

        return app(ClaudeSugerenciaService::class)->sugerir(
            $mensaje,
            $base['body'],
            $base['hechos'],
            $sandbox,
            $this->imagenes->imagenParaModelo($mensaje),
        );
    }

    /**
     * Los motores devuelven los hechos anidados (diagnostico, zona) y ValidadorHechos
     * los lee en el primer nivel. Une lo que midió Laravel con lo que midió la herramienta.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $delMotor
     * @return array<string, mixed>
     */
    public static function unificarHechos(array $base, array $delMotor): array
    {
        $out = $delMotor + $base;
        $medicion = data_get($delMotor, 'diagnostico.medicion');
        $medicion = is_array($medicion) ? $medicion : [];

        // Una medición nueva reemplaza a la anterior; si no pudo medir, queda la que había.
        if (($medicion['pudo_medir'] ?? false) === true) {
            foreach (['pudo_medir', 'causas', 'sesion_online', 'ping_cpe_ok', 'ping_general_ok', 'optica_ok', 'lan_conectado', 'equipos_nombres'] as $k) {
                if (array_key_exists($k, $medicion)) {
                    $out[$k] = $medicion[$k];
                }
            }
        }
        $out['incidente_zona_abierto'] = (bool) ($base['incidente_zona_abierto'] ?? false)
            || (bool) data_get($delMotor, 'diagnostico.incidente_zona_abierto', false)
            || (bool) data_get($delMotor, 'zona.incidente_zona_abierto', false)
            || (bool) data_get($delMotor, 'zona.telefono_con_aviso', false);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $consulta
     */
    private function registrarSalud(string $backend, array $consulta): void
    {
        $error = (string) ($consulta['error'] ?? '');
        $huboModelo = (int) ($consulta['tokens_in'] ?? 0) > 0;

        if ($backend === 'claude') {
            $huboModelo
                ? WaAgenteSalud::registrarExito()
                : WaAgenteSalud::registrarFalla($backend, str_replace('claude_', '', $error) ?: 'sin_respuesta');

            return;
        }
        if ($error !== '' || ($consulta['modo'] ?? null) === 'langgraph_fallback') {
            WaAgenteSalud::registrarFalla($backend, 'sin_respuesta');

            return;
        }
        // En LangGraph un texto fijo no prueba que Gemini funcione.
        if ($huboModelo || $backend === 'n8n') {
            WaAgenteSalud::registrarExito();
        }
    }

    /**
     * Payload compartido n8n / LangGraph (sin HTTP).
     *
     * @param  array{tipo?: string, ocr?: string, fuente?: string|null, descripcion?: string}|null  $clasificacion
     * @return array{body: array<string, mixed>, hechos: array<string, mixed>}
     */
    private function consultarN8nPayload(WhatsappMensaje $mensaje, ?array $clasificacion = null): array
    {
        $timestamp = data_get($mensaje->payload, 'timestamp');
        $timestamp = is_numeric($timestamp) ? (int) $timestamp : (int) ($mensaje->created_at?->timestamp ?? time());

        $hilo = $this->hiloParaTelefono(
            (string) $mensaje->telefono,
            $mensaje->id ? (int) $mensaje->id : null,
        );
        $catalogo = $this->catalogoPlanes();
        $clasificacion ??= $this->clasificarImagenSiCorresponde($mensaje);
        $tipoImagen = (string) ($clasificacion['tipo'] ?? '');
        $cuerpo = self::captionUtil((string) $mensaje->cuerpo);
        if ($cuerpo === '' && $mensaje->tipo === 'image') {
            $cuerpo = match ($tipoImagen) {
                WhatsAppImagenClasificadorService::TIPO_MAPA => 'Te envié una captura de mapa',
                WhatsAppImagenClasificadorService::TIPO_COMPROBANTE => 'Te envié un comprobante de transferencia',
                WhatsAppImagenClasificadorService::TIPO_WIFI_FALLA => 'No me anda el internet. Estoy en WiFi sin conexión a Internet.',
                WhatsAppImagenClasificadorService::TIPO_ONU => 'No me anda el internet. Le mando foto del equipo.',
                default => 'Te envié una foto',
            };
        }
        $rafaga = $this->rafagaClienteReciente(
            (string) $mensaje->telefono,
            $mensaje->id ? (int) $mensaje->id : null,
            120,
        );
        $cuerpoAnalisis = $rafaga['unido'] !== '' ? $rafaga['unido'] : $cuerpo;
        $pareceComprobante = self::detectarComprobante(
            (string) $mensaje->tipo,
            (string) $mensaje->cuerpo,
            $hilo['historial'],
            $tipoImagen,
        );
        $pareceMapa = self::detectarUbicacion(
            (string) $mensaje->tipo,
            (string) $mensaje->cuerpo,
            $hilo['historial'],
            $tipoImagen,
        );
        $horarioLaboral = self::horarioLaboral();
        $pareceDatosTransferencia = self::textoPareceDatosTransferencia($cuerpoAnalisis);
        $parecePagoTexto = ! $pareceComprobante && ! $pareceMapa && ! $pareceDatosTransferencia && self::textoParecePago($cuerpoAnalisis);
        $pareceBaja = self::textoPareceBajaServicio($cuerpoAnalisis);
        $primeraVez = $this->esPrimeraConversacion((string) $mensaje->telefono, $mensaje->id ? (int) $mensaje->id : null);
        $pareceCedula = self::textoPareceCedula($cuerpo);
        $pareceBeneficios = self::textoPareceBeneficiosPlanes($cuerpoAnalisis);
        $pareceCondiciones = self::textoPareceCondicionesServicio($cuerpoAnalisis);
        $canned = self::textosCanned();
        $pareceInstalacion = ! $pareceBaja && (
            self::textoPareceInstalacion($cuerpoAnalisis)
            || ($primeraVez && self::textoPareceWifi($cuerpoAnalisis))
        );
        $nombreCorto = '';
        try {
            $cli = $this->whatsapp->findClienteByPhone($mensaje->telefono);
            if ($cli) {
                $nombreCorto = self::nombreCortoSaludo((string) ($cli->nombre ?? ''));
            }
        } catch (\Throwable) {
            // lookup opcional
        }

        $ctxN8n = $this->soporte->contextoParaN8n($mensaje);
        $hechos = is_array($ctxN8n['hechos'] ?? null) ? $ctxN8n['hechos'] : [];
        $guiaCampos = $this->camposGuiaAsesorParaN8n($mensaje);
        $montosGuia = is_array($guiaCampos['guia_asesor_montos'] ?? null) ? $guiaCampos['guia_asesor_montos'] : [];
        if ($montosGuia !== []) {
            $hechos['precios_autorizados_guia'] = array_values(array_map('intval', $montosGuia));
            $ctxN8n['hechos'] = $hechos;
        }
        $estilo = '';
        try {
            // Con guía del panel no empujar el corpus de “instalación bonificada” del estilo.
            if (($guiaCampos['instruccion_guia_asesor'] ?? null) === null) {
                $estilo = trim(app(\App\Services\WhatsApp\Soporte\EstiloInterplus::class)->texto());
            }
        } catch (\Throwable) {
            $estilo = '';
        }
        $memoriaInstrucciones = '';
        try {
            $memoriaInstrucciones = trim(app(\App\Services\WhatsApp\Soporte\WaMemoriaService::class)
                ->textoParaAgente($cuerpoAnalisis !== '' ? $cuerpoAnalisis : $cuerpo));
        } catch (\Throwable) {
            $memoriaInstrucciones = '';
        }

        $body = [
            'wa_id' => $mensaje->telefono,
            'nombre_perfil' => null,
            // Ráfaga del cliente (“hola” + “quiero internet”) como mensaje principal para clasificar/redactar.
            'mensaje' => $cuerpoAnalisis !== '' ? $cuerpoAnalisis : $cuerpo,
            'mensaje_hilo_reciente' => $cuerpoAnalisis,
            'estilo_interplus' => $estilo !== '' ? $estilo : null,
            'memoria_instrucciones' => $memoriaInstrucciones !== '' ? $memoriaInstrucciones : null,
            'message_id' => (string) ($mensaje->wamid ?: 'local-'.$mensaje->id),
            'mensaje_db_id' => $mensaje->id ? (int) $mensaje->id : null,
            'timestamp' => $timestamp,
            'tipo' => (string) ($mensaje->tipo ?: 'text'),
            'historial' => $hilo['historial'],
            'historial_texto' => $hilo['historial_texto'],
            'planes_fibra' => $catalogo['fibra'],
            'planes_antena' => $catalogo['antena'],
            'planes_texto' => $catalogo['planes_texto'],
            'planes_prompt' => $catalogo['planes_prompt'] ?? '',
            'texto_beneficios' => $canned['beneficios'],
            'texto_transferencia' => $canned['transferencia'],
            'texto_condiciones' => $canned['condiciones'],
            'horario_laboral' => $horarioLaboral,
            'parece_comprobante' => $pareceComprobante,
            'parece_pago_texto' => $parecePagoTexto,
            'parece_datos_transferencia' => $pareceDatosTransferencia,
            'parece_beneficios' => $pareceBeneficios,
            'parece_condiciones' => $pareceCondiciones,
            'parece_mapa' => $pareceMapa,
            'parece_cedula' => $pareceCedula,
            'cobertura_aprobada' => $this->telefonoTieneCoberturaAprobada(
                (string) $mensaje->telefono,
                $mensaje->id ? (int) $mensaje->id : null,
                $cuerpoAnalisis,
                is_array($mensaje->payload) ? $mensaje->payload : [],
            ),
            'parece_baja' => $pareceBaja,
            'parece_instalacion' => $pareceInstalacion,
            'primera_vez' => $primeraVez && $hilo['historial'] === [],
            'apertura_del_dia' => $mensaje->id ? $this->esAperturaDelDia($mensaje) : ($primeraVez && $hilo['historial'] === []),
            'nombre_corto' => $nombreCorto !== '' ? $nombreCorto : null,
            'tipo_imagen' => $tipoImagen !== '' ? $tipoImagen : null,
            'ocr_texto' => (string) ($clasificacion['ocr'] ?? ''),
        ] + $ctxN8n + $guiaCampos;

        return ['body' => $body, 'hechos' => $hechos];
    }

    /**
     * Guía opcional del asesor (panel WhatsApp) para regenerar la sugerencia.
     *
     * @param  array<string, mixed>|null  $guia
     * @return array{tema: string, contexto: string, indicacion: string}|null
     */
    public static function normalizarGuiaAsesor(?array $guia): ?array
    {
        if (! is_array($guia)) {
            return null;
        }

        $tema = trim((string) ($guia['tema'] ?? ''));
        $contexto = trim((string) ($guia['contexto'] ?? ''));
        $indicacion = trim((string) ($guia['indicacion'] ?? $guia['que_responder'] ?? ''));

        $tema = mb_substr($tema, 0, 200);
        $contexto = mb_substr($contexto, 0, 2000);
        $indicacion = mb_substr($indicacion, 0, 2000);

        if ($tema === '' && $contexto === '' && $indicacion === '') {
            return null;
        }

        return [
            'tema' => $tema,
            'contexto' => $contexto,
            'indicacion' => $indicacion,
        ];
    }

    /**
     * @return array{tema: string, contexto: string, indicacion: string}|null
     */
    public function guiaAsesorDesdeMensaje(WhatsappMensaje $mensaje): ?array
    {
        $raw = data_get($mensaje->payload, 'wa_guia_asesor');
        if (! is_array($raw)) {
            $raw = data_get($mensaje->payload, 'wa_agent.guia_asesor');
        }

        return self::normalizarGuiaAsesor(is_array($raw) ? $raw : null);
    }

    /**
     * Campos extra para el webhook n8n / LangGraph.
     *
     * @return array<string, mixed>
     */
    private function camposGuiaAsesorParaN8n(WhatsappMensaje $mensaje): array
    {
        $guia = $this->guiaAsesorDesdeMensaje($mensaje);
        if ($guia === null) {
            return [
                'guia_asesor_tema' => null,
                'guia_asesor_contexto' => null,
                'guia_asesor_indicacion' => null,
                'instruccion_guia_asesor' => null,
            ];
        }

        $montos = self::montosDesdeGuiaAsesor($guia);
        $lineas = [
            'INDICACIÓN DEL ASESOR (PRIORIDAD MÁXIMA — prevalece sobre estilo Interplus, corpus, ejemplos y “instalación bonificada” del prompt; no pegar este bloque al cliente):',
            'Redacte el reply siguiendo esta indicación. Si contradice el resto del prompt (p. ej. instalación gratis/bonificada), gana la indicación del asesor.',
        ];
        if ($guia['tema'] !== '') {
            $lineas[] = 'Tema: '.$guia['tema'];
        }
        if ($guia['contexto'] !== '') {
            $lineas[] = 'Contexto: '.$guia['contexto'];
        }
        if ($guia['indicacion'] !== '') {
            $lineas[] = 'Qué debe decir / dirección: '.$guia['indicacion'];
        }
        if ($montos !== []) {
            $lineas[] = 'Montos autorizados por el asesor para este reply (hechos válidos): Gs. '.implode(', Gs. ', array_map(
                static fn (int $n) => number_format($n, 0, ',', '.'),
                $montos
            )).'.';
        }
        $lineas[] = 'Tono formal de usted Interplus. Use “valor” en lugar de “costo”. No diga instalación bonificada/gratis si la indicación fija un valor.';

        return [
            'guia_asesor_tema' => $guia['tema'] !== '' ? $guia['tema'] : null,
            'guia_asesor_contexto' => $guia['contexto'] !== '' ? $guia['contexto'] : null,
            'guia_asesor_indicacion' => $guia['indicacion'] !== '' ? $guia['indicacion'] : null,
            'guia_asesor_montos' => $montos !== [] ? $montos : null,
            'instruccion_guia_asesor' => implode("\n", $lineas),
        ];
    }

    /**
     * Extrae montos en guaraníes de la guía del asesor (para hechos + validador).
     *
     * @param  array{tema: string, contexto: string, indicacion: string}  $guia
     * @return list<int>
     */
    public static function montosDesdeGuiaAsesor(array $guia): array
    {
        $texto = trim(implode(' ', [
            (string) ($guia['tema'] ?? ''),
            (string) ($guia['contexto'] ?? ''),
            (string) ($guia['indicacion'] ?? ''),
        ]));
        if ($texto === '') {
            return [];
        }

        if (! preg_match_all('/\b(\d{1,3}(?:[.\s]\d{3})+|\d{4,7})\b/u', $texto, $m)) {
            return [];
        }

        $out = [];
        foreach ($m[1] as $raw) {
            $n = (int) preg_replace('/\D+/', '', (string) $raw);
            // Montos de instalación / cargos típicos; evita años o alturas sueltas (p. ej. 6).
            if ($n < 10000 || $n > 50000000) {
                continue;
            }
            $out[$n] = $n;
        }

        return array_values($out);
    }

    /**
     * Si el reply ignora la guía (handoff / sin montos), arma un borrador usable.
     *
     * @param  array{tema: string, contexto: string, indicacion: string}  $guia
     * @return array{reply: string, escalate: bool}|null
     */
    public function aplicarGuiaAsesorAlReply(?string $reply, array $guia, bool $escalate): ?array
    {
        $reply = trim((string) $reply);
        $montos = self::montosDesdeGuiaAsesor($guia);
        $digits = preg_replace('/\D+/', '', $reply) ?: '';
        $usaMontos = false;
        foreach ($montos as $m) {
            if ($m > 0 && str_contains($digits, (string) $m)) {
                $usaMontos = true;
                break;
            }
        }
        $pareceHandoff = (bool) preg_match(
            '/asesor se comunic|en breve un asesor|un asesor (le |se )?(comunica|contin[uú]a|atiende)|tomamos nota.{0,40}asesor/iu',
            $reply
        );
        $ok = $reply !== '' && (($montos !== [] && $usaMontos) || ($montos === [] && ! $pareceHandoff && ! $escalate));
        if ($ok) {
            if ($escalate && $usaMontos) {
                return ['reply' => \App\Services\WhatsApp\Soporte\FraseCliente::valorEnVezDeCosto($reply), 'escalate' => false];
            }

            return null;
        }

        $indicacion = trim((string) ($guia['indicacion'] ?? ''));
        if ($indicacion === '') {
            $indicacion = trim(implode('. ', array_filter([
                trim((string) ($guia['tema'] ?? '')),
                trim((string) ($guia['contexto'] ?? '')),
            ])));
        }
        if ($indicacion === '') {
            return null;
        }
        $indicacion = \App\Services\WhatsApp\Soporte\FraseCliente::valorEnVezDeCosto($indicacion);
        if (! preg_match('/[.!?…]$/u', $indicacion)) {
            $indicacion .= '.';
        }
        $draft = 'Le confirmamos: '.mb_strtoupper(mb_substr($indicacion, 0, 1)).mb_substr($indicacion, 1)
            .' Si desea, coordinamos la visita.';

        return ['reply' => $draft, 'escalate' => false];
    }

    /**
     * Planes activos agrupados. planes_texto = seguro para el cliente; planes_prompt = solo LLM.
     *
     * @return array{fibra: list<array<string, mixed>>, antena: list<array<string, mixed>>, otros: list<array<string, mixed>>, planes_texto: string, planes_prompt: string}
     */
    public function catalogoPlanes(): array
    {
        $vacio = [
            'fibra' => [],
            'antena' => [],
            'otros' => [],
            'planes_texto' => '',
            'planes_prompt' => '',
        ];

        try {
            $cached = Cache::remember('wa_agent.catalogo_planes_v5', 300, fn () => $this->catalogoPlanesFresh());

            return is_array($cached) ? array_merge($vacio, $cached) : $vacio;
        } catch (\Throwable) {
            return $vacio;
        }
    }

    /**
     * Planes “a medida” (p. ej. Dedicado): no se cotizan por WhatsApp.
     */
    public static function planEsAMedida(string $nombre, ?string $velocidad = null): bool
    {
        $t = mb_strtolower(trim($nombre.' '.($velocidad ?? '')));

        return $t !== '' && (bool) preg_match('/\bdedicad|a\s*medida|custom\b/u', $t);
    }

    /**
     * @return array{fibra: list<array<string, mixed>>, antena: list<array<string, mixed>>, otros: list<array<string, mixed>>, planes_texto: string, planes_prompt: string}
     */
    public function catalogoPlanesFresh(): array
    {
        $planes = Plan::query()
            ->with('tipoTecnologia')
            ->where('estado', 'activo')
            ->orderBy('precio')
            ->orderBy('nombre')
            ->get();

        $beneficiosPorPlan = [];
        try {
            $beneficiosPorPlan = \App\Models\PlanUpsell::query()
                ->where('activo', true)
                ->whereIn('plan_id', $planes->pluck('plan_id'))
                ->orderBy('orden')
                ->get(['plan_id', 'beneficios'])
                ->groupBy('plan_id')
                ->map(fn ($rows) => trim((string) ($rows->first()->beneficios ?? '')))
                ->filter(fn ($b) => $b !== '')
                ->all();
        } catch (\Throwable) {
            $beneficiosPorPlan = [];
        }

        $fibra = [];
        $antena = [];
        $otros = [];
        foreach ($planes as $plan) {
            if (self::planEsAMedida((string) ($plan->nombre ?? ''), (string) ($plan->velocidad ?? ''))) {
                continue;
            }
            $item = self::serializarPlanWa($plan, $beneficiosPorPlan[(int) $plan->plan_id] ?? null);
            match ($item['grupo']) {
                'fibra' => $fibra[] = $item,
                'antena' => $antena[] = $item,
                default => $otros[] = $item,
            };
        }

        return [
            'fibra' => $fibra,
            'antena' => $antena,
            'otros' => $otros,
            'planes_texto' => self::planesParaCliente($fibra, $antena, $otros),
            'planes_prompt' => self::planesParaPrompt($fibra, $antena, $otros),
        ];
    }

    /**
     * @return array{plan_id: int, nombre: string, velocidad: string, precio: int, precio_texto: string, tecnologia: string|null, grupo: string, prioridad: int|null, beneficios: string|null}
     */
    public static function serializarPlanWa(Plan $plan, ?string $beneficios = null): array
    {
        $tech = trim((string) ($plan->tipoTecnologia?->descripcion ?? ''));
        $nombre = (string) ($plan->nombre ?? '');
        $grupo = 'otros';
        if (PedidoNodoOpcionesService::descripcionEsGpon($tech) || PedidoNodoOpcionesService::descripcionEsGpon($nombre)) {
            $grupo = 'fibra';
        } elseif (PedidoNodoOpcionesService::descripcionEsWireless($tech) || PedidoNodoOpcionesService::descripcionEsWireless($nombre)) {
            $grupo = 'antena';
        }

        $guaranies = $plan->precioEnGuaraniesONull();
        $precio = $guaranies !== null ? (int) round($guaranies) : 0;

        return [
            'plan_id' => (int) $plan->plan_id,
            'nombre' => $nombre,
            'velocidad' => (string) ($plan->velocidad ?? ''),
            'precio' => $precio,
            'moneda' => $plan->enDolares() ? 'USD' : 'PYG',
            'precio_texto' => $plan->enDolares()
                ? $plan->precioTexto().($guaranies !== null ? ' (Gs. '.number_format($precio, 0, ',', '.').')' : '')
                : 'Gs. '.number_format($precio, 0, ',', '.'),
            'tecnologia' => $tech !== '' ? $tech : null,
            'grupo' => $grupo,
            'prioridad' => isset($plan->prioridad) ? (int) $plan->prioridad : null,
            'beneficios' => $beneficios !== null && trim($beneficios) !== '' ? trim($beneficios) : null,
        ];
    }

    /**
     * Lista segura para el cliente (sin instrucciones ni prioridades internas).
     *
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, beneficios?: string|null}>  $fibra
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, beneficios?: string|null}>  $antena
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, beneficios?: string|null}>  $otros
     * @param  'fibra'|'antena'|'ambos'  $filtro
     */
    public static function planesParaCliente(array $fibra, array $antena, array $otros = [], string $filtro = 'ambos'): string
    {
        $filtro = in_array($filtro, ['fibra', 'antena', 'ambos'], true) ? $filtro : 'ambos';
        $lineasPlan = static function (array $items): array {
            $out = [];
            foreach ($items as $item) {
                $nombre = trim((string) ($item['nombre'] ?? ''));
                if ($nombre === '') {
                    continue;
                }
                $vel = trim((string) ($item['velocidad'] ?? ''));
                $precio = trim((string) ($item['precio_texto'] ?? ''));
                $extra = $vel !== '' && ! str_contains(mb_strtolower($nombre), mb_strtolower($vel))
                    ? ' '.$vel
                    : '';
                $ben = trim((string) ($item['beneficios'] ?? ''));
                $benTxt = $ben !== '' ? ' — '.mb_substr($ben, 0, 80) : '';
                $out[] = '• '.$nombre.$extra.($precio !== '' ? ' — '.$precio : '').$benTxt;
            }

            return $out;
        };

        $bloques = ['Estos son los planes mensuales:'];
        if ($filtro === 'fibra' || $filtro === 'ambos') {
            $filas = $lineasPlan($fibra);
            if ($filas !== []) {
                $bloques[] = 'Fibra:';
                array_push($bloques, ...$filas);
            }
        }
        if ($filtro === 'antena' || $filtro === 'ambos') {
            $filas = $lineasPlan($antena);
            if ($filas !== []) {
                $bloques[] = 'Antena:';
                array_push($bloques, ...$filas);
            }
        }
        if ($filtro === 'ambos') {
            $filas = $lineasPlan($otros);
            if ($filas !== []) {
                $bloques[] = 'Otros:';
                array_push($bloques, ...$filas);
            }
        }

        return count($bloques) > 1 ? implode("\n", $bloques) : 'Por el momento no tenemos el catálogo de planes disponible. Un asesor le cotiza por aquí.';
    }

    /**
     * Instrucciones + lista solo para el LLM (nunca al cliente).
     *
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, prioridad?: int|null, beneficios?: string|null}>  $fibra
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, prioridad?: int|null, beneficios?: string|null}>  $antena
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string, prioridad?: int|null, beneficios?: string|null}>  $otros
     */
    public static function planesParaPrompt(array $fibra, array $antena, array $otros = []): string
    {
        $bloques = [
            'Planes vigentes (mensual, megas ilimitados, sin permanencia, equipos en comodato). Cotice SOLO estos; no invente precios. No mencione “IVA incluido”. No cotice planes Dedicado ni a medida.',
            'Embudo consultivo Premium: (1) si falta uso (“quiero internet/wifi/instalación”, “conocer el servicio”) NO listés el catálogo: 1–2 preguntas (hogar/negocio, dispositivos, streaming/TV) + gancho de tranquilidad; (2) con uso, anclá Premium como opción más completa (prioridad de soporte + tráfico prioritario = inversión en continuidad, no un gasto); (3) contraste suave Básico=esencial, Estándar=equilibrio, Premium=tranquilidad; (4) un micro-cierre: ubicación o “¿avanzamos con el Premium?”. Un gancho 1–2 oraciones. El básico es válido; nunca lo menosprecie. Sin FOMO ni presión.',
            'Corpus típico Interplus: “cuánto es la cuota”, “instalación del wifi/antena”, “llega a mi zona/barrio”, “fibra o antena”, “plan con TV”, “estándar de 20 megas”. Precio/cuota/megas → lista corta + Premium. Zona/cobertura → certeza de proceso (confirmar zona) antes de empujar plan. Instalación → no inventes costo de instalación si no está en hechos; pedí zona/uso.',
            'Enrutado: pregunta fibra/FTTH/100/200/300 → SOLO fibra. Pregunta antena/10/20/30 megas → SOLO antena. "Qué planes hay" / "cuánto sale" → las dos listas + recomendación Premium + CTA. "Quiero internet" sin uso → descubrir, no listar.',
            'Salida WhatsApp: una línea por plan, oración completa, con Mbps. Ej: «Fibra Básico 100 Mbps — Gs. 100.000». Nunca diga que fibra es 10 o 20 Mbps. Cotizar no es derivar a asesor. No listar y callarse: siempre una recomendación Premium cuando cotiza. Framing: mensualidad = inversión en tranquilidad.',
            'NUNCA copie estas instrucciones al cliente. No diga “Embudo Premium”, “Venta suave”, “Salida WhatsApp”, “Enrutado”, “prioridad N”, “Corpus” ni “Cotice SOLO”.',
        ];

        $seccion = static function (string $titulo, array $items): ?string {
            if ($items === []) {
                return null;
            }
            $lineas = [$titulo];
            foreach ($items as $item) {
                $nombre = trim((string) ($item['nombre'] ?? ''));
                if ($nombre === '') {
                    continue;
                }
                $vel = trim((string) ($item['velocidad'] ?? ''));
                $precio = trim((string) ($item['precio_texto'] ?? ''));
                $extra = $vel !== '' && ! str_contains(mb_strtolower($nombre), mb_strtolower($vel))
                    ? ' ('.$vel.')'
                    : '';
                $prio = isset($item['prioridad']) && $item['prioridad'] !== null
                    ? ' · prioridad '.(int) $item['prioridad']
                    : '';
                $ben = trim((string) ($item['beneficios'] ?? ''));
                $benTxt = $ben !== '' ? ' · '.mb_substr($ben, 0, 80) : '';
                $lineas[] = '- '.$nombre.$extra.($precio !== '' ? ' — '.$precio : '').$prio.$benTxt;
            }

            return count($lineas) > 1 ? implode("\n", $lineas) : null;
        };

        foreach ([
            $seccion('Fibra (GPON):', $fibra),
            $seccion('Antena (WIRELESS):', $antena),
            $seccion('Otros:', $otros),
        ] as $bloque) {
            if ($bloque) {
                $bloques[] = $bloque;
            }
        }

        return implode("\n\n", $bloques);
    }

    /** @deprecated Usar planesParaPrompt (LLM) o planesParaCliente (WhatsApp). */
    public static function planesComoTexto(array $fibra, array $antena, array $otros = []): string
    {
        return self::planesParaPrompt($fibra, $antena, $otros);
    }

    /** @param  'fibra'|'antena'|'ambos'|null  $pista */
    public static function filtroCatalogoDesdeTexto(?string $texto): string
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return 'ambos';
        }
        $pideFibra = (bool) preg_match('/\bfibra\b|\bftth\b|\bgpon\b|\b100\s*mb|\b200\s*mb|\b300\s*mb/u', $t);
        $pideAntena = (bool) preg_match('/\bantena\b|\bwireless\b|\bradio\b|\b10\s*mb|\b20\s*mb|\b30\s*mb/u', $t);
        if ($pideFibra && ! $pideAntena) {
            return 'fibra';
        }
        if ($pideAntena && ! $pideFibra) {
            return 'antena';
        }

        return 'ambos';
    }

    /**
     * Últimos mensajes del hilo (sin el actual) para el agente N8N.
     *
     * @return array{wa_id: string, historial: list<array<string, mixed>>, historial_texto: string}
     */
    public function hiloParaTelefono(?string $telefono, ?int $excludeId = null, ?int $limite = null): array
    {
        $waId = $this->whatsapp->normalizePhone($telefono)
            ?? (preg_replace('/\D+/', '', (string) $telefono) ?: '');

        $vacio = [
            'wa_id' => $waId,
            'historial' => [],
            'historial_texto' => '',
        ];

        if ($waId === '') {
            return $vacio;
        }

        $limite = $limite ?? (int) config('whatsapp.agent.historial_limite', 12);
        $limite = max(0, min(40, $limite));
        if ($limite === 0) {
            return $vacio;
        }

        try {
            $query = WhatsappMensaje::query()->where('telefono', $waId);
            if ($excludeId) {
                $query->where('id', '!=', $excludeId);
            }

            if ((bool) config('whatsapp.agent.historial_solo_hoy', true)) {
                $query->where('created_at', '>=', now()->startOfDay());
            } else {
                $dias = max(0, (int) config('whatsapp.agent.historial_dias', 1));
                if ($dias > 0) {
                    $query->where('created_at', '>=', now()->subDays($dias));
                }
            }

            $mensajes = $query
                ->orderByDesc('id')
                ->limit($limite)
                ->get()
                ->reverse()
                ->values();
        } catch (\Throwable) {
            return $vacio;
        }

        $respondidos = $mensajes
            ->filter(fn (WhatsappMensaje $m) => $m->esSalida() && $m->contexto_id
                && in_array($m->contexto_tipo, [self::CONTEXTO, self::CONTEXTO_TEST], true))
            ->pluck('contexto_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $historial = [];
        foreach ($mensajes as $m) {
            $item = self::serializarItemHistorial($m);
            if ($item !== null) {
                $historial[] = $item;
            }
            // Borrador sin usar: sirve para no repetir la propuesta, pero el cliente no lo leyó.
            // Usado o respondido: ya está el mensaje real. Descartado: no aporta.
            if (! $m->esSalida() && ! in_array((int) $m->id, $respondidos, true)) {
                $agente = data_get($m->payload, 'wa_agent');
                $borrador = is_array($agente) && empty($agente['usada']) && empty($agente['descartada'])
                    ? trim((string) ($agente['reply'] ?? ''))
                    : '';
                if ($borrador !== '') {
                    $historial[] = [
                        'rol' => 'borrador',
                        'texto' => $borrador,
                        'tipo' => 'text',
                        'at' => $m->created_at?->toIso8601String(),
                        'origen' => 'wa_agent_borrador',
                    ];
                }
            }
        }

        return [
            'wa_id' => $waId,
            'historial' => $historial,
            'historial_texto' => self::historialComoTexto($historial),
        ];
    }

    /**
     * @return array{rol: string, texto: string, tipo: string, at: string|null, origen: string|null}|null
     */
    public static function serializarItemHistorial(WhatsappMensaje $mensaje): ?array
    {
        if (data_get($mensaje->payload, 'oculto_hilo') || $mensaje->esNotaEquipo()) {
            return null;
        }

        $texto = self::textoHistorial($mensaje);
        if ($texto === '') {
            return null;
        }

        return [
            'rol' => $mensaje->esSalida() ? 'asesor' : 'cliente',
            'texto' => $texto,
            'tipo' => (string) ($mensaje->tipo ?: 'text'),
            'at' => $mensaje->created_at?->toIso8601String(),
            'origen' => $mensaje->contexto_tipo ? (string) $mensaje->contexto_tipo : null,
        ];
    }

    /**
     * @param  list<array{rol?: string, texto?: string, at?: string|null}>  $historial
     */
    public static function historialComoTexto(array $historial): string
    {
        $lineas = [];
        foreach ($historial as $item) {
            $texto = trim((string) ($item['texto'] ?? ''));
            if ($texto === '') {
                continue;
            }
            $rol = match ($item['rol'] ?? '') {
                'asesor' => 'Asesor',
                'borrador' => 'Borrador IA (no enviado)',
                default => 'Cliente',
            };
            $at = isset($item['at']) ? trim((string) $item['at']) : '';
            $hora = '';
            if ($at !== '') {
                try {
                    $hora = \Carbon\Carbon::parse($at)->format('d/m H:i').' ';
                } catch (\Throwable) {
                    $hora = '';
                }
            }
            $lineas[] = $hora.$rol.': '.$texto;
        }

        $out = implode("\n", $lineas);

        return mb_strlen($out) > 4000 ? mb_substr($out, -4000) : $out;
    }

    /**
     * Últimos mensajes del cliente (ráfaga) para clasificar y enviar a n8n juntos.
     *
     * @return array{textos: list<string>, unido: string}
     */
    public function rafagaClienteReciente(string $telefono, ?int $excludeId = null, int $segundos = 120): array
    {
        $tel = $this->whatsapp->normalizePhone($telefono)
            ?? (preg_replace('/\D+/', '', $telefono) ?: '');
        if ($tel === '') {
            return ['textos' => [], 'unido' => ''];
        }
        $q = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->where('created_at', '>=', now()->subSeconds(max(30, $segundos)))
            ->orderBy('id');
        if ($excludeId) {
            $q->where('id', '<=', $excludeId);
        }
        $textos = [];
        foreach ($q->get(['id', 'cuerpo', 'tipo']) as $m) {
            $t = self::captionUtil((string) $m->cuerpo);
            if ($t === '' && $m->tipo === 'image') {
                $t = 'Te envié una foto';
            }
            if ($t !== '') {
                $textos[] = $t;
            }
        }

        return [
            'textos' => $textos,
            'unido' => SoporteTexto::unirHilo($textos),
        ];
    }

    /**
     * Hay un mensaje más nuevo de la misma ráfaga: este job no responde.
     */
    public function hayMensajePosteriorEnRafaga(WhatsappMensaje $mensaje): bool
    {
        $espera = max(8, (int) config('whatsapp.agent.rafaga_espera', 12));

        return WhatsappMensaje::query()
            ->where('telefono', $mensaje->telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->where('id', '>', $mensaje->id)
            ->where('created_at', '<=', $mensaje->created_at->copy()->addSeconds($espera + 8))
            ->exists();
    }

    /** Borrador/salida que ya incluye el saludo horario de apertura. */
    public static function textoTieneSaludoApertura(?string $texto): bool
    {
        $t = trim((string) $texto);
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/^\s*(?:¡?\s*)?(?:muy\s+)?buen(?:os|as)\s+(?:d[ií]as|tardes|noches)\b/iu',
            $t
        );
    }

    /**
     * Primer contacto del día: saluda mientras no haya salida enviada hoy
     * ni un borrador previo que YA lleve el saludo de apertura.
     * Un borrador seco (sin saludo) no bloquea: la ráfaga “hola” + “quiero internet”
     * y Regenerar deben poder anteponer el saludo.
     */
    public function esAperturaDelDia(WhatsappMensaje $mensaje): bool
    {
        if (! $mensaje->created_at || ! $mensaje->id) {
            return false;
        }

        $tz = (string) config('app.timezone', 'America/Argentina/Buenos_Aires');
        $inicio = $mensaje->created_at->copy()->timezone($tz)->startOfDay();

        $yaSalio = WhatsappMensaje::query()
            ->where('telefono', $mensaje->telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_SALIDA)
            ->where('created_at', '>=', $inicio)
            ->whereIn('contexto_tipo', [self::CONTEXTO, self::CONTEXTO_TEST, 'manual_panel', 'app_whatsapp'])
            ->exists();
        if ($yaSalio) {
            return false;
        }

        $entradasHoy = WhatsappMensaje::query()
            ->where('telefono', $mensaje->telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->where('created_at', '>=', $inicio)
            ->when($mensaje->id, fn ($q) => $q->where('id', '!=', $mensaje->id))
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'payload']);

        foreach ($entradasHoy as $prev) {
            $borrador = trim((string) data_get($prev->payload, 'wa_agent.reply', ''));
            if ($borrador !== '' && self::textoTieneSaludoApertura($borrador)) {
                return false;
            }
        }

        // El propio mensaje (p.ej. regenerar) ya tiene saludo en el borrador actual → no duplicar.
        $actual = trim((string) data_get($mensaje->payload, 'wa_agent.reply', ''));
        if ($actual !== '' && self::textoTieneSaludoApertura($actual)) {
            return false;
        }

        return true;
    }

    public static function saludoSegunHora(?\DateTimeInterface $ahora = null): string
    {
        $tz = 'America/Argentina/Buenos_Aires';
        try {
            $tz = (string) config('app.timezone', $tz);
        } catch (\Throwable) {
        }
        $ahora = $ahora
            ? \Carbon\Carbon::parse($ahora)->timezone($tz)
            : now($tz);
        $hora = (int) $ahora->format('G');
        if ($hora < 6 || $hora >= 19) {
            return 'Muy buenas noches.';
        }
        if ($hora < 12) {
            return 'Muy buenos días.';
        }

        return 'Muy buenas tardes.';
    }

    /** Apertura del día: “Muy buenos días, Sr. Apellido.” Si no hay trato, solo el saludo. */
    public static function saludoDeApertura(?\DateTimeInterface $ahora = null, ?string $nombre = null, ?string $apellido = null): string
    {
        $base = self::saludoSegunHora($ahora);
        $vocativo = TratoCliente::vocativo($nombre, $apellido);
        if ($vocativo === null || ! str_starts_with($vocativo, 'Sr')) {
            return $base;
        }

        return rtrim($base, '.').', '.$vocativo.'.';
    }

    /**
     * El .env de producción puede seguir en voseo: al cliente siempre sale de usted.
     */
    public static function mensajeFallback(): string
    {
        $texto = trim((string) config('whatsapp.agent.fallback_message'));
        if ($texto === '') {
            $texto = 'Recibimos su mensaje. Un asesor le responde en breve por este mismo WhatsApp.';
        }

        return preg_replace('/\bte responde(mos)?\b/iu', 'le responde$1', $texto) ?? $texto;
    }

    public static function textoPideTigoMoney(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));

        return $t !== '' && (bool) preg_match('/tigo\s*money|pagar por tigo|pasar.{0,30}tigo/u', $t);
    }

    public static function textoUenoNoDisponible(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));

        return $t !== '' && (bool) preg_match(
            '/ueno.{0,48}(no (est[aá]|anda|funciona)|ca[ií]d|sin servicio)|otro banco|otra cuenta|tienen otro/u',
            $t
        );
    }

    public static function frasePagoTigo(): string
    {
        return "Puede pagar por Tigo Money al +595 983 742897.\nCuando realice el pago, envíenos la captura del comprobante por aquí para registrarlo.";
    }

    public function conSaludoDeApertura(WhatsappMensaje $mensaje, ?string $reply): ?string
    {
        $reply = FraseCliente::recortarSaludoMarca(trim((string) $reply));
        // Si el modelo ya puso el saludo horario, no duplicar.
        if (self::textoTieneSaludoApertura($reply)) {
            return $reply === '' ? null : $reply;
        }
        if (! $this->esAperturaDelDia($mensaje)) {
            return $reply === '' ? null : $reply;
        }

        $nombre = null;
        $apellido = null;
        try {
            $cuenta = $this->soporte->cuentaDe($mensaje);
            if (is_array($cuenta)) {
                $crudo = $cuenta['nombre_pila'] ?? $cuenta['nombre'] ?? null;
                $nombre = is_string($crudo) ? $crudo : null;
                $apellido = is_string($cuenta['apellido'] ?? null) ? $cuenta['apellido'] : null;
            }
        } catch (\Throwable) {
            $nombre = null;
        }

        // Hora actual del panel (no la del mensaje de la mañana): “Buenas tardes” si se responde a la tarde.
        $saludo = self::saludoDeApertura(now(), $nombre, $apellido);

        return $reply === '' ? $saludo : $saludo."\n\n".$reply;
    }

    /**
     * Ubicación ya enviada en las últimas semanas: no volver a pedir el mapa.
     */
    public function yaEnvioUbicacion(string $telefono): bool
    {
        $tel = $this->whatsapp->normalizePhone($telefono)
            ?? (preg_replace('/\D+/', '', $telefono) ?: '');
        if ($tel === '') {
            return false;
        }

        $filas = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->where('created_at', '>=', now()->subDays(21))
            ->orderByDesc('id')
            ->limit(80)
            ->get(['tipo', 'cuerpo', 'payload']);

        foreach ($filas as $m) {
            if ((string) $m->tipo === 'location') {
                return true;
            }
            $vision = data_get($m->payload, 'wa_vision.tipo');
            if (self::detectarUbicacion((string) $m->tipo, (string) $m->cuerpo, [], is_string($vision) ? $vision : null)) {
                return true;
            }
        }

        return false;
    }

    public static function textoHistorial(WhatsappMensaje $mensaje): string
    {
        $cuerpo = trim((string) ($mensaje->cuerpo ?? ''));
        if ($cuerpo !== '') {
            return mb_substr($cuerpo, 0, 280);
        }

        $tipo = (string) ($mensaje->tipo ?: '');

        return match ($tipo) {
            'image' => '[captura]',
            'audio' => '[audio]',
            'video' => '[video]',
            'document' => '[documento]',
            'sticker' => '[sticker]',
            'location' => '[ubicacion]',
            'reaction' => ($emoji = trim((string) data_get($mensaje->payload, 'reaction.emoji', ''))) !== ''
                ? $emoji
                : '[reaccion quitada]',
            'template' => $mensaje->template_name
                ? '[plantilla '.$mensaje->template_name.']'
                : '[plantilla]',
            '', 'text' => '',
            default => '['.$tipo.']',
        };
    }

    /**
     * Lunes a viernes, horario_desde–horario_hasta (APP_TIMEZONE).
     */
    public static function horarioLaboral(?\DateTimeInterface $ahora = null): bool
    {
        $tz = (string) config('app.timezone', 'America/Argentina/Buenos_Aires');
        $ahora = $ahora
            ? \Carbon\Carbon::parse($ahora)->timezone($tz)
            : now($tz);

        if ($ahora->isWeekend()) {
            return false;
        }

        $desde = self::normalizarHoraConfig((string) config('whatsapp.agent.horario_desde', '09:00'), '09:00');
        $hasta = self::normalizarHoraConfig((string) config('whatsapp.agent.horario_hasta', '18:00'), '18:00');
        $hm = $ahora->format('H:i');

        return $hm >= $desde && $hm <= $hasta;
    }

    /**
     * Foto de comprobante: imagen ahora, o imagen hoy + texto de pago.
     *
     * @param  list<array{tipo?: string, texto?: string}>  $historial
     */
    public static function detectarComprobante(string $tipoActual, ?string $cuerpoActual, array $historial = [], ?string $tipoImagen = null): bool
    {
        if ($tipoImagen === WhatsAppImagenClasificadorService::TIPO_MAPA) {
            return false;
        }
        if ($tipoImagen === WhatsAppImagenClasificadorService::TIPO_COMPROBANTE) {
            return true;
        }

        $caption = self::captionUtil((string) $cuerpoActual);
        $textoPago = self::textoParecePago($caption);
        $esImagenActual = $tipoActual === 'image';
        $hayImagen = $esImagenActual;

        foreach ($historial as $item) {
            $tipo = (string) ($item['tipo'] ?? '');
            $texto = (string) ($item['texto'] ?? '');
            if ($tipo === 'image' || str_contains($texto, '[captura') || str_contains($texto, '[imagen')) {
                $hayImagen = true;
            }
            if (self::textoParecePago(self::captionUtil($texto))) {
                $textoPago = true;
            }
        }

        if ($esImagenActual) {
            return $textoPago;
        }

        return $hayImagen && $textoPago;
    }

    /**
     * @param  list<array{tipo?: string, texto?: string}>  $historial
     */
    public static function detectarUbicacion(string $tipoActual, ?string $cuerpoActual, array $historial = [], ?string $tipoImagen = null): bool
    {
        if ($tipoImagen === WhatsAppImagenClasificadorService::TIPO_MAPA) {
            return true;
        }
        if ($tipoImagen === WhatsAppImagenClasificadorService::TIPO_COMPROBANTE) {
            return false;
        }

        $cuerpo = self::captionUtil((string) $cuerpoActual);
        if (self::textoPareceLinkMapa($cuerpo) || self::textoPareceUbicacion($cuerpo)) {
            return true;
        }

        $hayImagen = $tipoActual === 'image';
        $textos = [$cuerpo];
        foreach ($historial as $item) {
            $tipo = (string) ($item['tipo'] ?? '');
            $texto = (string) ($item['texto'] ?? '');
            $textos[] = $texto;
            if ($tipo === 'image' || str_contains($texto, '[captura') || str_contains(mb_strtolower($texto), 'captura de mapa')) {
                $hayImagen = true;
            }
            if (self::textoPareceLinkMapa($texto)) {
                return true;
            }
        }

        return $hayImagen && self::textoPareceUbicacion(implode("\n", $textos));
    }

    public static function textoPareceLinkMapa(?string $texto): bool
    {
        $t = trim((string) $texto);
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/share\.google|maps\.app\.goo\.gl|maps\.google|google\.[a-z.]+\/maps|goo\.gl\/maps|waze\.com/i',
            $t
        );
    }

    /** Cédula paraguaya: solo dígitos, 5 a 8 (no teléfono). */
    public static function textoPareceCedula(?string $texto): bool
    {
        $t = trim((string) $texto);

        return (bool) preg_match('/^\d{5,8}$/', $t);
    }

    public static function textoPareceUbicacion(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }
        if (self::textoPareceLinkMapa($t)) {
            return true;
        }
        if (preg_match('/-?\d{1,2}\.\d+\s*,\s*-?\d{1,3}\.\d+/', $t)) {
            return true;
        }

        return (bool) preg_match(
            '/\b(camino|calle|avda\.?|avenida|ruta|km\s*\d|barrio|compa[nñ][ií]a|ubicaci[oó]n|maps|gps|esquina|malvinas|enviar ubic|coordenad|tres de mayo)/u',
            $t
        );
    }

    public static function captionUtil(?string $cuerpo): string
    {
        $t = trim((string) $cuerpo);
        if ($t === '') {
            return '';
        }
        if (in_array(mb_strtolower($t), ['imagen', 'image', '[captura]', '[imagen]', 'te envié una captura', 'te envie una captura', 'te envié una foto', 'te envie una foto'], true)) {
            return '';
        }

        return mb_substr($t, 0, 280);
    }

    /**
     * @return array{tipo: string, ocr: string, fuente: string|null, descripcion: string}
     */
    private function clasificarImagenSiCorresponde(WhatsappMensaje $mensaje): array
    {
        if ($mensaje->tipo !== 'image') {
            return [
                'tipo' => WhatsAppImagenClasificadorService::TIPO_DESCONOCIDO,
                'ocr' => '',
                'fuente' => null,
                'descripcion' => '',
            ];
        }

        return $this->imagenes->clasificar($mensaje);
    }

    /**
     * @param  array{tipo?: string, ocr?: string, fuente?: string|null, descripcion?: string}  $clasificacion
     */
    private function aplicarVisionAlMensaje(WhatsappMensaje $mensaje, array $clasificacion): void
    {
        $tipo = (string) ($clasificacion['tipo'] ?? '');
        $ocr = trim((string) ($clasificacion['ocr'] ?? ''));
        $payload = is_array($mensaje->payload) ? $mensaje->payload : [];
        $payload['wa_vision'] = [
            'tipo' => $tipo,
            'ocr' => mb_substr($ocr, 0, 600),
            'descripcion' => (string) ($clasificacion['descripcion'] ?? ''),
            'fuente' => $clasificacion['fuente'] ?? null,
        ];
        $mensaje->payload = $payload;

        $caption = self::captionUtil((string) $mensaje->cuerpo);
        $sintoma = WhatsAppImagenClasificadorService::sintomaParaSoporte($tipo, $ocr);
        if ($caption === '' && $sintoma) {
            $mensaje->cuerpo = $sintoma;
        }

        if ($mensaje->exists) {
            $mensaje->save();
        }
    }

    /**
     * @return array{path: string, mime: string, size: int, voice: bool}|null
     */
    private function guardarImagenTest(\Illuminate\Http\UploadedFile $imagen): ?array
    {
        try {
            $binario = file_get_contents($imagen->getRealPath());
        } catch (\Throwable) {
            return null;
        }
        if (! is_string($binario) || strlen($binario) < 32) {
            return null;
        }

        $mime = WhatsAppService::mimeDesdeBinario($binario, (string) $imagen->getMimeType());
        $ext = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };
        $path = 'whatsapp/test/'.date('Y/m/d').'/'.uniqid('img_', true).'.'.$ext;
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, $binario);

        return [
            'path' => $path,
            'mime' => $mime,
            'size' => strlen($binario),
            'voice' => false,
        ];
    }

    public static function textoParecePago(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }
        // Pregunta de fecha/ciclo de pago: no es comprobante ni “ya pagué”.
        if (preg_match('/d[ií]a (de )?(mi |el )?pago|cuando (me )?toca pagar|fecha de pago|vencimiento|hasta qu[eé] d[ií]a/u', $t)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(pago|pague|pagué|pagamos|comprobante|transfer\w*|deposit\w*|recibo|ueno|tigo\s*money|boleta|abone|aboné|extracto|giros?)\b/u',
            $t
        );
    }

    public static function textoPareceDatosTransferencia(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }
        if (preg_match('/ya (pag|deposit|abon)|pagu[eé]|te mand[eé].*comprobante|ac[aá] (est[aá] )?el comprobante/u', $t)) {
            return false;
        }
        if (self::textoParecePlazoPago($t)) {
            return false;
        }

        // "cuenta disponible" = cobertura/cupo de instalación, no datos bancarios.
        if (preg_match('/cuenta disponible|hay (cuenta|cupo)|tienen (lugar|cupo)|hay lugar|cupo (para |de )?instal/u', $t)) {
            return false;
        }

        return (bool) preg_match(
            '/datos (de |para )?transf|a q(?:u[eé])? cuenta|n[uú]mero(?:s)? de cuenta|nro\.?\s*de cuenta|\balias\b|pagar por transferencia|c[oó]mo (hago |te )?(la )?transf|d[oó]nde (te )?(pago|deposit|abon)|cuenta (para |de )?(pago|transf|tran[s]?f|abon|pagar)|pas(ame|á|a|ar)? (una |la )?cuenta|tran[s]?ferir|c[oó]mo (puedo )?pagar|dep[oó]sit\w*|para abonar|a que nro/u',
            $t
        );
    }

    /** Pregunta el plazo, no los datos de la cuenta. */
    public static function textoParecePlazoPago(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));

        return $t !== '' && (bool) preg_match(
            '/si no (abon|pag)|no abonamos|no pude pagar|qu[eé] pasa si no|hasta cu[aá]ndo puedo pagar|se (corta|suspende) si no/u',
            $t
        );
    }

    public static function textoPareceBeneficiosPlanes(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/\bbeneficios?\b|est[aá]ndar y premi|aparte de la velocidad|tr[aá]fico prioritario|por qu[eé] (sale |cuesta )?m[aá]s|diferencia entre.*plan|qu[eé] incluye el (est[aá]ndar|premium)|planes m[aá]s elevados/u',
            $t
        );
    }

    public static function textoPareceCondicionesServicio(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/\bcondiciones?( del servicio)?\b|comodato|sin (contrato de )?permanencia|fecha de pago|del 1 al 5|cu[aá]ndo (se )?paga(n)? el (servicio|plan)|retiro de (los )?equipos/u',
            $t
        );
    }

    /**
     * @return array{beneficios: string, transferencia: string, condiciones: string}
     */
    public static function textosCanned(): array
    {
        try {
            return app(\App\Services\WhatsApp\Soporte\WaMemoriaService::class)->cannedEfectivo();
        } catch (\Throwable) {
            $c = config('whatsapp.agent.canned', []);

            return [
                'beneficios' => trim((string) ($c['beneficios'] ?? '')),
                'transferencia' => trim((string) ($c['transferencia'] ?? '')),
                'condiciones' => trim((string) ($c['condiciones'] ?? '')),
            ];
        }
    }

    public static function textoPareceCambioPlan(?string $texto): bool
    {
        if (self::textoPareceBajaServicio($texto)) {
            return false;
        }

        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/cambi(ar|o)(\s+de)?\s+(el\s+|mi\s+)?plan|cambiarme\s+de\s+plan|pasar\s+a(l)?\s+(un\s+)?plan|bajar\s+a(l)?\s+(un\s+)?plan|subir\s+(de\s+|el\s+|a\s+)?(el\s+)?plan|plan\s+de\s+\d|un\s+plan\s+de\s+\d/u',
            $t
        );
    }

    /** Pregunta de cobertura de zona (el cliente), no la confirmación interna del técnico. */
    public static function textoPareceConsultaCobertura(?string $texto): bool
    {
        if (preg_match('/ubicaci[oó]n\s+aprobada|cobertura\s+aprobada|\bya hay cobertura\b/u', mb_strtolower(trim((string) $texto)))) {
            return false;
        }

        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/\bcobertura\b|cuenta disponible|hay (cuenta|cupo)|tienen (lugar|cupo)|hay lugar|cupo (para |de )?instal|llega(n)?\s+(la\s+|el\s+)?(fibra|internet|antena)|tienen\s+(servicio|fibra|internet)\s+en/u',
            $t
        );
    }

    /**
     * @param  list<array{nombre?: string, velocidad?: string, precio_texto?: string}>  $planes
     * @return array{nombre?: string, velocidad?: string, precio_texto?: string}|null
     */
    public static function planPedido(string $texto, array $planes): ?array
    {
        $t = mb_strtolower($texto);
        $precio = null;
        if (preg_match('/(\d{1,3})\s*mil\b/u', $t, $m)) {
            $precio = ((int) $m[1]) * 1000;
        } elseif (preg_match('/(\d{1,3}(?:\.\d{3})+)/u', $texto, $m)) {
            $precio = (int) str_replace('.', '', $m[1]);
        } elseif (preg_match('/\b(\d{5,7})\b/u', $t, $m)) {
            $precio = (int) $m[1];
        }

        $mbps = null;
        if (preg_match('/\b(\d{2,4})\s*(megas?|mbps?|mb)\b/u', $t, $m)) {
            $mbps = (int) $m[1];
        }

        $porVelocidad = null;
        foreach ($planes as $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $nombre = mb_strtolower(trim((string) ($plan['nombre'] ?? '')));
            $vel = mb_strtolower(trim((string) ($plan['velocidad'] ?? '')));
            $precioPlan = (int) preg_replace('/\D+/', '', (string) ($plan['precio_texto'] ?? ''));
            if ($nombre !== '' && str_contains($t, $nombre)) {
                return $plan;
            }
            if ($precio !== null && $precioPlan > 0 && abs($precioPlan - $precio) <= 500) {
                return $plan;
            }
            if ($mbps !== null && (preg_match('/\b'.$mbps.'\b/u', $vel) || preg_match('/\b'.$mbps.'\b/u', $nombre))) {
                $porVelocidad = $plan;
            }
        }

        return $porVelocidad;
    }

    public static function fraseBaja(): string
    {
        return 'La baja del servicio la confirma un asesor. ¿Me indica el motivo? El último mes utilizado se abona antes de cerrar.';
    }

    /**
     * @param  array{nombre?: string, velocidad?: string, precio_texto?: string}|null  $plan
     */
    public static function fraseCambioPlan(?array $plan): string
    {
        $cierre = 'Un asesor confirma el cambio; desde este chat no lo aplicamos.';
        if ($plan === null) {
            return 'Para cambiar de plan indíqueme la velocidad o el precio que busca. '.$cierre;
        }

        $nombre = trim((string) ($plan['nombre'] ?? 'ese plan'));
        $vel = trim((string) ($plan['velocidad'] ?? ''));
        $precio = trim((string) ($plan['precio_texto'] ?? ''));
        $detalle = $nombre;
        if ($vel !== '' && ! str_contains(mb_strtolower($nombre), mb_strtolower($vel))) {
            $detalle .= ' ('.$vel.')';
        }
        if ($precio !== '') {
            $detalle .= ' sale '.$precio;
        }

        return 'El plan '.$detalle.'. '.$cierre;
    }

    public static function fraseInstalacion(bool $yaUbicacion): string
    {
        if ($yaUbicacion) {
            return 'Ya tenemos la ubicación que nos envió. Un asesor coordina la instalación.';
        }

        return 'Para coordinar la instalación envíenos su ubicación (el mapa de WhatsApp). Un asesor le confirma el día.';
    }

    public static function fraseCobertura(bool $yaUbicacion): string
    {
        if ($yaUbicacion) {
            return 'Ya tenemos la ubicación que nos envió. Un asesor confirma si hay cobertura en esa zona.';
        }

        return 'Para ver si hay cobertura envíenos su ubicación (el mapa de WhatsApp). Un asesor se lo confirma.';
    }

    /** Cancelar el servicio. No confundir con "bajar wifi" (instalar). */
    public static function textoPareceBajaServicio(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/dar(me|se|nos|te)?\s+de\s+baja|darme\s+de\s+baja|cancelar\s+(el\s+)?(servicio|contrato|plan|internet)|quiero\s+dar(me)?\s+de\s+baja|descontrat/u',
            $t
        );
    }

    /** Pedido de instalación. En PY "mandar a bajar" / "bajar wifi" = instalar. */
    public static function textoPareceInstalacion(?string $texto): bool
    {
        if (self::textoPareceBajaServicio($texto)) {
            return false;
        }

        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/mandar\s+(a\s+)?(bajar|instalar|poner)|bajar\s+(wifi|wi-?fi|internet|fibra|antena)|instal(ar|en|an)|poner\s+(wifi|internet|fibra|antena)|quiero\s+(wifi|internet|el plan)|kiero\s+(wifi|internet)|necesito\s+(wifi|internet)|queremos\s+(el\s+)?(wifi|internet)|me interesa (el |la )?(wifi|internet)|obtener (mi |el )?wifi|para cuando (el )?wifi|pedido de wifi|colocar el wifi|contratar|nuevo\s+servicio|pasen\s+(a\s+)?instalar|me\s+instal|cablear|tirar\s+(el\s+)?cable|queriendo (el )?servicio|interesado .{0,12}(wifi|internet)|informaci[oó]n sobre .{0,12}wifi/u',
            $t
        );
    }

    /** Menciona wifi/internet sin ser un reclamo de corte. */
    public static function textoPareceWifi(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }
        if (preg_match('/cort|ca[ií]d|lento|no anda|se me/u', $t)) {
            return false;
        }

        return (bool) preg_match('/\b(wifi|wi-?fi)\b/u', $t);
    }

    /** Un técnico / el panel ya confirmó cobertura en esta zona. */
    public static function textoPareceCoberturaAprobada(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/ubicaci[oó]n\s+aprobada|cobertura\s+aprobada|\bya hay cobertura\b|^hay cobertura\b/u',
            $t
        );
    }

    /**
     * @param  list<array{texto?: string}>  $historial
     */
    public static function hiloTieneCoberturaAprobada(array $historial, ?string $cuerpoActual = null): bool
    {
        if (self::textoPareceCoberturaAprobada($cuerpoActual)) {
            return true;
        }
        foreach ($historial as $item) {
            if (self::textoPareceCoberturaAprobada($item['texto'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payloadActual
     */
    public function telefonoTieneCoberturaAprobada(
        string $telefono,
        ?int $excludeId = null,
        ?string $cuerpoActual = null,
        array $payloadActual = [],
    ): bool {
        if (data_get($payloadActual, 'cobertura_aprobada') || self::textoPareceCoberturaAprobada($cuerpoActual)) {
            return true;
        }

        $waId = $this->whatsapp->normalizePhone($telefono)
            ?? (preg_replace('/\D+/', '', $telefono) ?: '');
        if ($waId === '') {
            return false;
        }

        try {
            $query = WhatsappMensaje::query()->where('telefono', $waId);
            if ($excludeId) {
                $query->where('id', '!=', $excludeId);
            }
            foreach ($query->orderByDesc('id')->limit(40)->get(['cuerpo', 'payload']) as $m) {
                if (data_get($m->payload, 'cobertura_aprobada') || self::textoPareceCoberturaAprobada($m->cuerpo)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    public static function nombreCortoSaludo(?string $nombre): string
    {
        $n = trim((string) $nombre);
        if ($n === '') {
            return '';
        }

        return explode(' ', preg_replace('/\s+/', ' ', $n) ?: $n)[0];
    }

    /**
     * Nadie de Infinity respondió aún a este número.
     */
    public function esPrimeraConversacion(?string $telefono, ?int $excludeId = null): bool
    {
        $waId = $this->whatsapp->normalizePhone($telefono)
            ?? (preg_replace('/\D+/', '', (string) $telefono) ?: '');
        if ($waId === '') {
            return true;
        }

        try {
            $query = WhatsappMensaje::query()
                ->where('telefono', $waId)
                ->where('direccion', WhatsappMensaje::DIRECCION_SALIDA)
                ->where(function ($q) {
                    $q->whereNull('contexto_tipo')
                        ->orWhere('contexto_tipo', '!=', self::CONTEXTO_TEST);
                });
            if ($excludeId) {
                $query->where('id', '!=', $excludeId);
            }

            return ! $query->exists();
        } catch (\Throwable) {
            return true;
        }
    }

    private static function normalizarHoraConfig(string $valor, string $fallback): string
    {
        $valor = trim($valor);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $valor, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $fallback;
    }

    public function yaProcesado(WhatsappMensaje $mensaje): bool
    {
        if (data_get($mensaje->payload, 'wa_agent.reply') || data_get($mensaje->payload, 'wa_agent.usada')) {
            return true;
        }

        return WhatsappMensaje::query()
            ->where('contexto_tipo', self::CONTEXTO)
            ->where('contexto_id', $mensaje->id)
            ->exists();
    }

    /**
     * @return array{mensaje_id:int,reply:string,escalate:bool,motivo_escalado:?string,error:?string}|null
     */
    public function sugerenciaPendientePara(string $telefono): ?array
    {
        $entrada = WhatsappMensaje::query()
            ->where('telefono', $telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->orderByDesc('id')
            ->first();

        if (! $entrada) {
            return null;
        }

        $agent = data_get($entrada->payload, 'wa_agent');
        if (! is_array($agent) || ! empty($agent['usada']) || ! empty($agent['descartada'])) {
            return null;
        }

        $reply = trim((string) ($agent['reply'] ?? ''));
        if ($reply === '') {
            return null;
        }

        return [
            'mensaje_id' => (int) $entrada->id,
            'reply' => $reply,
            'escalate' => (bool) ($agent['escalate'] ?? false),
            'motivo_escalado' => isset($agent['motivo_escalado']) ? (string) $agent['motivo_escalado'] : null,
            'error' => isset($agent['error']) ? (string) $agent['error'] : null,
        ];
    }

    /**
     * Vuelve a correr el agente sobre el último inbound (borrador panel, sin auto-send).
     *
     * @param  array{tema?: string, contexto?: string, indicacion?: string, que_responder?: string}|null  $guia
     * @return array{ok: bool, sugerencia: ?array{mensaje_id:int,reply:string,escalate:bool,motivo_escalado:?string,error:?string}, error: ?string, modo: ?string}
     */
    public function regenerarSugerencia(string $telefono, ?array $guia = null): array
    {
        $tel = preg_replace('/\D+/', '', $telefono) ?: '';
        if ($tel === '') {
            return ['ok' => false, 'sugerencia' => null, 'error' => 'telefono_vacio', 'modo' => null];
        }

        $entrada = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->orderByDesc('id')
            ->first();

        if (! $entrada) {
            return ['ok' => false, 'sugerencia' => null, 'error' => 'sin_entrada', 'modo' => null];
        }

        $payload = is_array($entrada->payload) ? $entrada->payload : [];
        unset($payload['wa_agent']);
        $guiaNorm = self::normalizarGuiaAsesor($guia);
        if ($guiaNorm !== null) {
            $payload['wa_guia_asesor'] = $guiaNorm;
        } else {
            unset($payload['wa_guia_asesor']);
        }
        $entrada->payload = $payload;
        $entrada->save();

        $sandbox = self::esTelefonoTest($tel);
        try {
            $resultado = $this->procesar($entrada, false, $sandbox, true);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'sugerencia' => null,
                'error' => 'excepcion: '.$e->getMessage(),
                'modo' => null,
            ];
        }

        $sugerencia = $this->sugerenciaPendientePara($tel);
        $reply = trim((string) ($resultado['reply'] ?? ''));
        if ($sugerencia === null && $reply !== '') {
            $sugerencia = [
                'mensaje_id' => (int) $entrada->id,
                'reply' => $reply,
                'escalate' => (bool) ($resultado['escalate'] ?? false),
                'motivo_escalado' => isset($resultado['motivo_escalado']) ? (string) $resultado['motivo_escalado'] : null,
                'error' => isset($resultado['error']) ? (string) $resultado['error'] : null,
            ];
        }

        return [
            'ok' => $sugerencia !== null && trim((string) ($sugerencia['reply'] ?? '')) !== '',
            'sugerencia' => $sugerencia,
            'error' => $sugerencia ? null : (string) ($resultado['error'] ?? 'sin_reply'),
            'modo' => isset($resultado['modo']) ? (string) $resultado['modo'] : null,
        ];
    }

    public function marcarSugerencia(string $telefono, string $estado, ?string $textoEnviado = null): void
    {
        if (! in_array($estado, ['usada', 'descartada'], true)) {
            return;
        }

        $entrada = WhatsappMensaje::query()
            ->where('telefono', $telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->orderByDesc('id')
            ->first();

        if (! $entrada || ! is_array(data_get($entrada->payload, 'wa_agent'))) {
            return;
        }

        $payload = is_array($entrada->payload) ? $entrada->payload : [];
        $agent = is_array($payload['wa_agent'] ?? null) ? $payload['wa_agent'] : [];
        $sugerenciaIa = trim((string) ($agent['reply'] ?? ''));
        $payload['wa_agent'][$estado] = true;

        $diff = null;
        if ($estado === 'usada' && $textoEnviado !== null) {
            $humano = trim($textoEnviado);
            if ($humano !== '' && $sugerenciaIa !== '' && $humano !== $sugerenciaIa) {
                $diff = [
                    'ia' => mb_substr($sugerenciaIa, 0, 2000),
                    'humano' => mb_substr($humano, 0, 2000),
                ];
                $payload['wa_agent']['diff_humano'] = $diff;
            }
        }

        $entrada->payload = $payload;
        $entrada->save();

        $tipo = $estado === 'usada'
            ? \App\Models\WaAgentEvento::TIPO_SUGERENCIA_USADA
            : \App\Models\WaAgentEvento::TIPO_SUGERENCIA_DESCARTADA;
        app(WaAgentAnalyticsService::class)->registrarEvento(
            $tipo,
            $telefono,
            (string) ($agent['modo'] ?? 'n8n'),
            [
                'mensaje_id' => (int) $entrada->id,
                'reescrita' => $diff !== null,
                'diff' => $diff,
            ],
            (int) $entrada->id,
            $entrada->cliente_id ? (int) $entrada->cliente_id : null,
        );

        // Feedback a casos: si la sugerencia anexó un caso_id, sumar éxito/descarte.
        $casoId = data_get($agent, 'caso_id');
        if (is_numeric($casoId)) {
            app(\App\Services\WhatsApp\Soporte\CasoSelector::class)
                ->registrarUso((int) $casoId, $estado === 'usada');
        }
    }

    public function humanoAtendiendo(WhatsappMensaje $mensaje): bool
    {
        $horas = max(0, (int) config('whatsapp.agent.humano_silencio_horas', 2));
        if ($horas === 0) {
            return false;
        }

        return WhatsappMensaje::query()
            ->where('telefono', $mensaje->telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_SALIDA)
            ->whereIn('contexto_tipo', ['manual_panel', 'app_whatsapp'])
            ->where('created_at', '>=', now()->subHours($horas))
            ->exists();
    }

    /**
     * @return array{
     *   ok: bool,
     *   reply: null,
     *   escalate: bool,
     *   cliente_id: null,
     *   motivo_escalado: string,
     *   n8n_latency_ms: int,
     *   error: string,
     *   enviado: bool,
     *   ticket_id: null
     * }
     */
    private function resultadoVacio(string $error): array
    {
        return [
            'ok' => false,
            'reply' => null,
            'escalate' => false,
            'cliente_id' => null,
            'motivo_escalado' => null,
            'n8n_latency_ms' => 0,
            'error' => $error,
            'enviado' => false,
            'ticket_id' => null,
            'modo' => null,
        ];
    }

    /**
     * @param  array{tipo?: string, ocr?: string}|null  $clasificacion
     */
    private function esComprobanteDetectado(WhatsappMensaje $mensaje, ?array $clasificacion = null): bool
    {
        $tipo = (string) ($clasificacion['tipo'] ?? data_get($mensaje->payload, 'wa_vision.tipo', ''));
        $ocr = (string) ($clasificacion['ocr'] ?? data_get($mensaje->payload, 'wa_vision.ocr', ''));
        if ($tipo === WhatsAppImagenClasificadorService::TIPO_COMPROBANTE) {
            return true;
        }
        if (WhatsAppImagenClasificadorService::clasificarDesdeTexto($ocr) === WhatsAppImagenClasificadorService::TIPO_COMPROBANTE) {
            return true;
        }

        return self::detectarComprobante(
            (string) ($mensaje->tipo ?: 'text'),
            (string) $mensaje->cuerpo,
            [],
            $tipo !== '' ? $tipo : null,
        );
    }

    private function replyPareceComprobanteInformal(?string $reply): bool
    {
        $t = mb_strtolower(trim((string) $reply));
        if ($t === '') {
            return false;
        }

        return (bool) preg_match(
            '/recibimos tu comprobante|te saluda interplus.*comprobante|asesor lo registra de lunes a viernes/u',
            $t
        );
    }

    /**
     * @param  array<string, mixed>  $consulta
     */
    private function auditarEntrada(
        WhatsappMensaje $mensaje,
        array $consulta,
        ?string $reply,
        bool $escalate,
        ?string $error,
        ?int $ticketId,
    ): void {
        $payload = is_array($mensaje->payload) ? $mensaje->payload : [];
        $guiaAsesor = self::normalizarGuiaAsesor(
            is_array($payload['wa_guia_asesor'] ?? null) ? $payload['wa_guia_asesor'] : null
        );
        $payload['wa_agent'] = [
            'reply' => $reply,
            'escalate' => $escalate,
            'cliente_id' => $consulta['cliente_id'] ?? $mensaje->cliente_id,
            'motivo_escalado' => $consulta['motivo_escalado'] ?? null,
            'n8n_latency_ms' => $consulta['n8n_latency_ms'] ?? 0,
            'total_latency_ms' => $consulta['total_latency_ms'] ?? ($consulta['n8n_latency_ms'] ?? 0),
            'llm_latency_ms' => $consulta['llm_latency_ms'] ?? null,
            'error' => $error,
            'ticket_id' => $ticketId,
            'usada' => false,
            'descartada' => false,
            'modo' => $consulta['modo'] ?? null,
            'backend' => $consulta['backend'] ?? null,
            'intent' => $consulta['intent'] ?? null,
            'confidence' => $consulta['confidence'] ?? null,
            'tools_used' => is_array($consulta['tools_used'] ?? null) ? $consulta['tools_used'] : [],
            'tokens_in' => $consulta['tokens_in'] ?? null,
            'tokens_out' => $consulta['tokens_out'] ?? null,
            'proceso_activo' => $consulta['proceso_activo'] ?? null,
            'proceso_cancelado' => (bool) ($consulta['proceso_cancelado'] ?? false),
            'validador_ok' => array_key_exists('validador_ok', $consulta) ? (bool) $consulta['validador_ok'] : null,
            'validador_motivo' => $consulta['validador_motivo'] ?? null,
            'resumen_admin' => $consulta['resumen_admin'] ?? null,
            'caso_id' => isset($consulta['caso_id']) ? (int) $consulta['caso_id'] : null,
            'hechos' => is_array($consulta['hechos'] ?? null) ? $consulta['hechos'] : null,
            'guia_asesor' => $guiaAsesor,
        ];
        // La guía del panel ya quedó auditada en wa_agent; no reutilizar en jobs posteriores.
        unset($payload['wa_guia_asesor']);
        $mensaje->payload = $payload;
        $mensaje->save();

        try {
            app(WaAgentAnalyticsService::class)->desdeAuditoriaAgente(
                $mensaje,
                $consulta,
                $reply,
                $escalate,
                $error,
                $ticketId,
            );
            if ((string) ($consulta['modo'] ?? '') === 'soporte_resuelto'
                && ! self::esTelefonoTest((string) $mensaje->telefono)
                && (bool) config('whatsapp.agent.auto_send', false)) {
                app(WaAgentAnalyticsService::class)->enviarPreguntaCsat((string) $mensaje->telefono);
            }
        } catch (\Throwable) {
            // KPI no debe romper el agente
        }
    }

    public static function esTelefonoTest(?string $telefono): bool
    {
        $d = preg_replace('/\D+/', '', (string) $telefono) ?: '';

        return str_starts_with($d, self::PREFIJO_TEST);
    }

    /** Número inventado del playground: siempre 595000 + 6 dígitos. */
    public static function telefonoSandbox(?string $telefono): string
    {
        $d = preg_replace('/\D+/', '', (string) $telefono) ?: '';
        if (str_starts_with($d, self::PREFIJO_TEST) && strlen($d) >= 12) {
            return substr($d, 0, 16);
        }
        $cola = $d === '' ? '000001' : substr($d, -6);

        return self::PREFIJO_TEST.str_pad($cola, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Simula un mensaje de cliente hacia n8n sin enviar a Meta ni crear tickets.
     *
     * @return array{
     *   ok: bool,
     *   telefono: string,
     *   error: string|null,
     *   agent: array<string, mixed>,
     *   flags: array<string, mixed>
     * }
     */
    /**
     * @param  \Illuminate\Http\UploadedFile|null  $imagen
     * @return array{
     *   ok: bool,
     *   telefono: string,
     *   error: string|null,
     *   agent: array<string, mixed>,
     *   flags: array<string, mixed>
     * }
     */
    public function simularMensajeCliente(string $telefono, string $cuerpo, $imagen = null): array
    {
        $tel = self::telefonoSandbox($telefono);
        $cuerpo = trim($cuerpo);
        $crudo = preg_replace('/\D+/', '', $telefono) ?: '';
        $cuentaTel = ($crudo !== '' && ! str_starts_with($crudo, self::PREFIJO_TEST))
            ? $crudo
            : null;
        if ($cuentaTel === null) {
            $enCuerpo = SoporteTexto::telefonoEnTexto($cuerpo);
            if ($enCuerpo) {
                $cuentaTel = $enCuerpo;
            }
        }
        if ($cuentaTel === null) {
            $previo = WhatsappMensaje::query()
                ->where('telefono', $tel)
                ->where('contexto_tipo', self::CONTEXTO_TEST)
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(fn (WhatsappMensaje $m) => data_get($m->payload, 'telefono_cuenta'))
                ->first(fn ($v) => is_string($v) && $v !== '');
            $cuentaTel = is_string($previo) ? $previo : null;
        }
        $vacioAgent = $this->resultadoVacio('mensaje_vacio');

        $local = null;
        if ($imagen instanceof \Illuminate\Http\UploadedFile && $imagen->isValid()) {
            $local = $this->guardarImagenTest($imagen);
        }

        if ($cuerpo === '' && $local === null) {
            return [
                'ok' => false,
                'telefono' => $tel,
                'error' => 'mensaje_vacio',
                'agent' => $vacioAgent,
                'flags' => [],
            ];
        }

        $esImagen = $local !== null;
        $mensaje = new WhatsappMensaje([
            'direccion' => WhatsappMensaje::DIRECCION_ENTRADA,
            'telefono' => $tel,
            'contacto_nombre' => 'Test n8n',
            'tipo' => $esImagen ? 'image' : 'text',
            'cuerpo' => mb_substr($cuerpo !== '' ? $cuerpo : ($esImagen ? '[imagen]' : ''), 0, 4096),
            'wamid' => 'test-n8n-in-'.uniqid('', true),
            'estado' => WhatsappMensaje::ESTADO_RECIBIDO,
            'contexto_tipo' => self::CONTEXTO_TEST,
            'payload' => array_filter([
                'timestamp' => time(),
                'origen' => 'test_n8n',
                'telefono_cuenta' => $cuentaTel,
                '_local' => $local,
                'image' => $esImagen ? ['id' => 'test-local'] : null,
            ], fn ($v) => $v !== null),
        ]);
        $mensaje->save();

        $hilo = $this->hiloParaTelefono($tel, (int) $mensaje->id);
        $flags = [
            'primera_vez' => $this->esPrimeraConversacion($tel, (int) $mensaje->id),
            'parece_cedula' => self::textoPareceCedula($cuerpo),
            'parece_mapa' => self::detectarUbicacion($esImagen ? 'image' : 'text', $cuerpo, $hilo['historial']),
            'parece_comprobante' => self::detectarComprobante($esImagen ? 'image' : 'text', $cuerpo, $hilo['historial']),
            'parece_instalacion' => self::textoPareceInstalacion($cuerpo) || (
                $this->esPrimeraConversacion($tel, (int) $mensaje->id) && self::textoPareceWifi($cuerpo)
            ),
            'parece_baja' => self::textoPareceBajaServicio($cuerpo),
            'parece_pago_texto' => self::textoParecePago($cuerpo) && ! self::textoPareceDatosTransferencia($cuerpo),
            'parece_datos_transferencia' => self::textoPareceDatosTransferencia($cuerpo),
            'parece_beneficios' => self::textoPareceBeneficiosPlanes($cuerpo),
            'parece_condiciones' => self::textoPareceCondicionesServicio($cuerpo),
            'cobertura_aprobada' => $this->telefonoTieneCoberturaAprobada($tel, (int) $mensaje->id, $cuerpo),
            'tiene_imagen' => $esImagen,
        ];

        $resultado = $this->procesar($mensaje, false, true);
        $mensaje->refresh();

        if (filled($resultado['reply'])) {
            WhatsappMensaje::query()->create([
                'direccion' => WhatsappMensaje::DIRECCION_SALIDA,
                'telefono' => $tel,
                'contacto_nombre' => 'Test n8n',
                'tipo' => 'text',
                'cuerpo' => $resultado['reply'],
                'wamid' => 'test-n8n-out-'.uniqid('', true),
                'estado' => WhatsappMensaje::ESTADO_ENVIADO,
                'contexto_tipo' => self::CONTEXTO_TEST,
                'contexto_id' => $mensaje->id,
                'payload' => [
                    'origen' => 'test_n8n',
                    'no_meta' => true,
                    'modo' => $resultado['modo'] ?? null,
                    'escalate' => $resultado['escalate'] ?? false,
                ],
            ]);
        }

        return [
            'ok' => (bool) $resultado['ok'],
            'telefono' => $tel,
            'error' => $resultado['error'] ?? null,
            'agent' => $resultado,
            'flags' => $flags,
        ];
    }

    /**
     * Staff confirma cobertura: el agente sigue con planes (sin mensaje de cliente).
     *
     * @return array{
     *   ok: bool,
     *   telefono: string,
     *   error: string|null,
     *   agent: array<string, mixed>,
     *   flags: array<string, mixed>
     * }
     */
    public function simularUbicacionAprobada(string $telefono): array
    {
        $tel = self::telefonoSandbox($telefono);
        $mensaje = new WhatsappMensaje([
            'direccion' => WhatsappMensaje::DIRECCION_ENTRADA,
            'telefono' => $tel,
            'contacto_nombre' => 'Test n8n',
            'tipo' => 'text',
            'cuerpo' => 'cobertura aprobada',
            'wamid' => 'test-n8n-in-'.uniqid('', true),
            'estado' => WhatsappMensaje::ESTADO_RECIBIDO,
            'contexto_tipo' => self::CONTEXTO_TEST,
            'payload' => [
                'timestamp' => time(),
                'origen' => 'test_n8n',
                'cobertura_aprobada' => true,
                'oculto_hilo' => true,
            ],
        ]);
        $mensaje->save();

        $flags = [
            'primera_vez' => $this->esPrimeraConversacion($tel, (int) $mensaje->id),
            'cobertura_aprobada' => true,
        ];
        $resultado = $this->procesar($mensaje, false, true);

        if (filled($resultado['reply'])) {
            WhatsappMensaje::query()->create([
                'direccion' => WhatsappMensaje::DIRECCION_SALIDA,
                'telefono' => $tel,
                'contacto_nombre' => 'Test n8n',
                'tipo' => 'text',
                'cuerpo' => $resultado['reply'],
                'wamid' => 'test-n8n-out-'.uniqid('', true),
                'estado' => WhatsappMensaje::ESTADO_ENVIADO,
                'contexto_tipo' => self::CONTEXTO_TEST,
                'contexto_id' => $mensaje->id,
                'payload' => [
                    'origen' => 'test_n8n',
                    'no_meta' => true,
                    'cobertura_aprobada' => true,
                    'modo' => $resultado['modo'] ?? null,
                    'escalate' => $resultado['escalate'] ?? false,
                ],
            ]);
        }

        return [
            'ok' => (bool) $resultado['ok'],
            'telefono' => $tel,
            'error' => $resultado['error'] ?? null,
            'agent' => $resultado,
            'flags' => $flags,
        ];
    }

    public function borrarHiloTest(string $telefono): int
    {
        $tel = self::telefonoSandbox($telefono);
        if (! self::esTelefonoTest($tel)) {
            return 0;
        }

        return WhatsappMensaje::query()->where('telefono', $tel)->delete();
    }

    /**
     * @return list<array{telefono: string, ultimo_at: string|null}>
     */
    public function telefonosTestRecientes(int $limite = 12): array
    {
        $filas = WhatsappMensaje::query()
            ->where('telefono', 'like', self::PREFIJO_TEST.'%')
            ->selectRaw('telefono, MAX(created_at) as ultimo_at, MAX(id) as ultimo_id')
            ->groupBy('telefono')
            ->orderByDesc('ultimo_id')
            ->limit(max(1, min(30, $limite)))
            ->get();

        $out = [];
        foreach ($filas as $fila) {
            $out[] = [
                'telefono' => (string) $fila->telefono,
                'ultimo_at' => $fila->ultimo_at ? (string) $fila->ultimo_at : null,
            ];
        }

        return $out;
    }
}
