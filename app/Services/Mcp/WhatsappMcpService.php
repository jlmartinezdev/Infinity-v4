<?php

namespace App\Services\Mcp;

use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ClientePorTelefonoService;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Herramientas MCP de WhatsApp. Claude propone; Infinity envía solo con confirmar=true.
 */
class WhatsappMcpService
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly ClientePorTelefonoService $clientes,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public static function definiciones(): array
    {
        return [
            [
                'name' => 'whatsapp_pendientes',
                'description' => 'Chats de WhatsApp con mensajes del cliente sin leer. No envía nada.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30],
                    ],
                ],
            ],
            [
                'name' => 'whatsapp_hilo',
                'description' => 'Últimos mensajes de un teléfono. Las fotos y las notas de voz del chat vienen adjuntas para que las leas. Llamala antes de proponer una respuesta.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'telefono' => ['type' => 'string'],
                        'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 40],
                    ],
                    'required' => ['telefono'],
                ],
            ],
            [
                'name' => 'whatsapp_contexto',
                'description' => 'Plan, saldo, estado y zona del cliente. Sin cédula ni claves. No inventes cifras que no vengan acá.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'telefono' => ['type' => 'string'],
                    ],
                    'required' => ['telefono'],
                ],
            ],
            [
                'name' => 'whatsapp_enviar',
                'description' => 'Envía un texto de WhatsApp solo si confirmar es true y la persona lo pidió en este chat. Si confirmar no es true, devuelve el borrador y no envía.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'telefono' => ['type' => 'string'],
                        'texto' => ['type' => 'string'],
                        'confirmar' => ['type' => 'boolean'],
                    ],
                    'required' => ['telefono', 'texto', 'confirmar'],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{content: list<array{type: string, text: string}>, isError?: bool}
     */
    public function llamar(array $params): array
    {
        $nombre = (string) ($params['name'] ?? '');
        $args = $params['arguments'] ?? [];
        if (! is_array($args)) {
            $args = [];
        }

        $datos = match ($nombre) {
            'whatsapp_pendientes' => $this->pendientes((int) ($args['limite'] ?? 15)),
            'whatsapp_hilo' => $this->hilo((string) ($args['telefono'] ?? ''), (int) ($args['limite'] ?? 20)),
            'whatsapp_contexto' => $this->contexto((string) ($args['telefono'] ?? '')),
            'whatsapp_enviar' => $this->enviar(
                (string) ($args['telefono'] ?? ''),
                (string) ($args['texto'] ?? ''),
                $args['confirmar'] ?? false,
            ),
            default => ['error' => 'Herramienta desconocida.'],
        };

        $medios = [];
        if ($nombre === 'whatsapp_hilo' && isset($datos['medios']) && is_array($datos['medios'])) {
            $medios = $datos['medios'];
            unset($datos['medios']);
        }

        $error = isset($datos['error']) || (($datos['enviado'] ?? null) === false && ($datos['motivo'] ?? '') !== 'sin_confirmacion');
        $content = [[
            'type' => 'text',
            'text' => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}',
        ]];
        foreach ($medios as $medio) {
            if (! is_array($medio) || ! isset($medio['tipo'], $medio['data'], $medio['mime'])) {
                continue;
            }
            $content[] = [
                'type' => $medio['tipo'],
                'data' => $medio['data'],
                'mimeType' => $medio['mime'],
            ];
        }

        return [
            'content' => $content,
            'isError' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pendientes(int $limite): array
    {
        $limite = max(1, min(30, $limite));
        $agg = WhatsappMensaje::query()
            ->excluirSandboxN8n()
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->selectRaw("telefono, MAX(id) as ultimo_id, SUM(CASE WHEN direccion = 'entrada' AND estado != 'leido' THEN 1 ELSE 0 END) as sin_leer")
            ->groupBy('telefono')
            ->havingRaw("SUM(CASE WHEN direccion = 'entrada' AND estado != 'leido' THEN 1 ELSE 0 END) > 0")
            ->orderByDesc('ultimo_id')
            ->limit($limite)
            ->get();

        $ultimos = WhatsappMensaje::query()
            ->whereIn('id', $agg->pluck('ultimo_id')->filter()->all())
            ->get()
            ->keyBy('id');
        $contactos = WhatsappContacto::query()
            ->with('cliente:cliente_id,nombre,apellido')
            ->whereIn('telefono', $agg->pluck('telefono')->all())
            ->get()
            ->keyBy('telefono');

        $chats = [];
        foreach ($agg as $row) {
            $ultimo = $ultimos->get($row->ultimo_id);
            $contacto = $contactos->get($row->telefono);
            $chats[] = [
                'telefono' => (string) $row->telefono,
                'nombre' => $this->nombreVisible($contacto, $ultimo),
                'sin_leer' => (int) $row->sin_leer,
                'ultimo' => $ultimo?->esNotaEquipo()
                    ? 'Nota interna: '.$this->textoCorto($ultimo->cuerpo)
                    : $this->textoCorto($ultimo?->cuerpo),
                'ultimo_de' => $ultimo?->esNotaEquipo()
                    ? 'nota_interna'
                    : ($ultimo?->direccion === WhatsappMensaje::DIRECCION_ENTRADA ? 'cliente' : 'interplus'),
                'hace' => $ultimo?->created_at?->diffForHumans(),
            ];
        }

        return [
            'chats' => $chats,
            'nota' => 'Leé el hilo y proponé el texto. No llames whatsapp_enviar hasta que pidan enviarlo.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function hilo(string $telefono, int $limite): array
    {
        $tel = $this->whatsapp->normalizePhone($telefono);
        if (! $tel) {
            return ['error' => 'Teléfono inválido.'];
        }
        $limite = max(1, min(40, $limite));

        $mensajes = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->orderByDesc('id')
            ->limit($limite)
            ->get()
            ->reverse()
            ->values();

        $ultimaEntrada = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->latest('id')
            ->first();

        $legibles = $mensajes
            ->filter(fn (WhatsappMensaje $m) => in_array($m->tipo, ['image', 'audio'], true) && ! $m->esNotaEquipo())
            ->slice(-3)
            ->keyBy(fn (WhatsappMensaje $m) => (int) $m->id);
        $medios = [];
        $filas = [];
        foreach ($mensajes as $m) {
            $fila = [
                'de' => $m->esNotaEquipo()
                    ? 'nota_interna'
                    : ($m->direccion === WhatsappMensaje::DIRECCION_ENTRADA ? 'cliente' : 'interplus'),
                'texto' => $m->esNotaEquipo()
                    ? 'NOTA INTERNA, no enviar al cliente: '.($this->textoCorto($m->cuerpo, 800) ?: '')
                    : ($this->textoCorto($m->cuerpo, 800) ?: '['.$m->tipo.']'),
                'fecha' => $m->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            ];
            if ($legibles->has((int) $m->id)) {
                $medio = $this->medioParaAgente($m);
                if ($medio !== null) {
                    $fila['adjunto'] = count($medios) + 1;
                    $fila['texto'] = $medio['texto'];
                    $medios[] = [
                        'tipo' => $medio['tipo'],
                        'data' => $medio['data'],
                        'mime' => $medio['mime'],
                    ];
                } else {
                    $fila['texto'] = trim($fila['texto'].' (archivo no adjunto)');
                }
            }
            $filas[] = $fila;
        }

        $salida = [
            'telefono' => $tel,
            'ventana_24h' => $this->ventanaAbierta($ultimaEntrada),
            'mensajes' => $filas,
        ];
        if ($medios !== []) {
            $salida['nota_media'] = 'Las fotos y notas de voz marcadas con adjunto vienen a continuación, en ese orden, para que las leas.';
            $salida['medios'] = $medios;
        }

        return $salida;
    }

    /**
     * @return array<string, mixed>
     */
    public function contexto(string $telefono): array
    {
        $tel = $this->whatsapp->normalizePhone($telefono);
        if (! $tel) {
            return ['error' => 'Teléfono inválido.'];
        }

        $ficha = $this->clientes->buscar($tel);
        $ultimaEntrada = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->latest('id')
            ->first();

        return [
            'telefono' => $tel,
            'encontrado' => (bool) ($ficha['encontrado'] ?? false),
            'nombre' => $ficha['nombre'] ?? null,
            'plan' => $ficha['plan'] ?? null,
            'plan_tecnologia' => $ficha['plan_tecnologia'] ?? null,
            'estado_servicio' => $ficha['estado_servicio'] ?? null,
            'saldo_pendiente' => $ficha['saldo_pendiente'] ?? null,
            'dias_mora' => $ficha['dias_mora'] ?? null,
            'localidad' => $ficha['localidad'] ?? null,
            'tiene_ticket_abierto' => $ficha['tiene_ticket_abierto'] ?? false,
            'ventana_24h' => $this->ventanaAbierta($ultimaEntrada),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function enviar(string $telefono, string $texto, mixed $confirmar): array
    {
        $texto = trim($texto);
        if ($confirmar !== true) {
            return [
                'enviado' => false,
                'motivo' => 'sin_confirmacion',
                'borrador' => $texto,
                'nota' => 'No se envió. Mostrá el texto y esperá un sí explícito. Después llamá de nuevo con confirmar=true.',
            ];
        }
        if ($texto === '') {
            return ['enviado' => false, 'error' => 'El texto está vacío.'];
        }

        $tel = $this->whatsapp->normalizePhone($telefono);
        if (! $tel) {
            return ['enviado' => false, 'error' => 'Teléfono inválido.'];
        }
        if (! $this->whatsapp->isConfigured()) {
            return ['enviado' => false, 'error' => 'WhatsApp no está habilitado en el servidor.'];
        }

        $ultimaEntrada = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->latest('id')
            ->first();
        if (! $this->ventanaAbierta($ultimaEntrada)) {
            return [
                'enviado' => false,
                'error' => 'La ventana de 24 horas está cerrada. El texto libre no sale. Hay que usar una plantilla desde el panel.',
            ];
        }

        $mensaje = $this->whatsapp->sendText($tel, Str::limit($texto, 4000, ''), [
            'contexto_tipo' => 'mcp',
        ]);

        return [
            'enviado' => $mensaje->estado !== WhatsappMensaje::ESTADO_FALLIDO,
            'estado' => $mensaje->estado,
            'mensaje_id' => (int) $mensaje->id,
            'error' => $mensaje->estado === WhatsappMensaje::ESTADO_FALLIDO
                ? ($mensaje->error_message ?: 'No se pudo enviar.')
                : null,
        ];
    }

    private function ventanaAbierta(?WhatsappMensaje $entrada): bool
    {
        return $entrada?->created_at !== null
            && $entrada->created_at->greaterThanOrEqualTo(now()->subHours(24));
    }

    private function nombreVisible(?WhatsappContacto $contacto, ?WhatsappMensaje $ultimo): string
    {
        $cliente = $contacto?->cliente;
        $crm = trim(((string) ($cliente->nombre ?? '')).' '.((string) ($cliente->apellido ?? '')));
        if ($crm !== '') {
            return $crm;
        }
        $guardado = trim((string) ($contacto?->nombre ?? ''));
        if ($guardado !== '') {
            return $guardado;
        }

        return trim((string) ($ultimo?->contacto_nombre ?? '')) ?: 'Sin nombre';
    }

    /**
     * @return array{tipo: string, data: string, mime: string, texto: string}|null
     */
    private function medioParaAgente(WhatsappMensaje $mensaje): ?array
    {
        $mensaje = $this->whatsapp->adjuntarMediaLocal($mensaje);
        $ruta = $this->whatsapp->rutaMediaLocal($mensaje);
        if ($ruta === null) {
            return null;
        }

        $disco = Storage::disk('local');
        $peso = (int) $disco->size($ruta);
        if ($peso < 1 || $peso > 2_000_000) {
            return null;
        }

        $binario = $disco->get($ruta);
        if (! is_string($binario) || $binario === '') {
            return null;
        }

        $mime = $this->mimeLimpio($this->whatsapp->mimeMediaLocal($mensaje, $disco->path($ruta)));
        if ($mensaje->tipo === 'image') {
            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                return null;
            }
            $cuerpo = $this->textoPropio($mensaje->cuerpo, ['imagen', 'image']);

            return [
                'tipo' => 'image',
                'data' => base64_encode($binario),
                'mime' => $mime,
                'texto' => $cuerpo !== '' ? '[imagen] '.$cuerpo : '[imagen]',
            ];
        }

        if ($mensaje->tipo !== 'audio') {
            return null;
        }
        if (! str_starts_with($mime, 'audio/')) {
            $mime = 'audio/ogg';
        }
        $transcripcion = $this->transcribirAudio($mensaje, $binario, $mime);
        $cuerpo = $this->textoPropio($mensaje->cuerpo, ['audio', 'nota de voz']);
        $texto = $transcripcion !== null
            ? '[audio] '.$transcripcion
            : ($cuerpo !== '' ? '[audio] '.$cuerpo : '[audio]');

        return [
            'tipo' => 'audio',
            'data' => base64_encode($binario),
            'mime' => $mime,
            'texto' => $texto,
        ];
    }

    private function transcribirAudio(WhatsappMensaje $mensaje, string $binario, string $mime): ?string
    {
        $guardada = trim((string) data_get($mensaje->payload, '_mcp.audio_texto', ''));
        if ($guardada !== '') {
            return Str::limit($guardada, 800, '…');
        }

        $apiKey = trim((string) config('whatsapp.agent.gemini_api_key', ''));
        if ($apiKey === '') {
            return null;
        }

        $modelos = [];
        $preferido = preg_replace('#^models/#', '', (string) config('whatsapp.agent.gemini_model', 'gemini-2.5-flash'));
        foreach ([$preferido, 'gemini-3.6-flash', 'gemini-2.0-flash'] as $modelo) {
            $modelo = trim((string) $modelo);
            if ($modelo !== '' && ! in_array($modelo, $modelos, true)) {
                $modelos[] = $modelo;
            }
        }

        foreach ($modelos as $modelo) {
            try {
                $respuesta = Http::timeout(18)
                    ->connectTimeout(4)
                    ->acceptJson()
                    ->post(
                        'https://generativelanguage.googleapis.com/v1beta/models/'.$modelo.':generateContent?key='.urlencode($apiKey),
                        [
                            'contents' => [[
                                'parts' => [
                                    ['text' => 'Transcribí esta nota de voz de un cliente. Devolvé solo lo que se dice, en el idioma original. Si no se entiende, devolvé vacío.'],
                                    ['inline_data' => [
                                        'mime_type' => $mime,
                                        'data' => base64_encode($binario),
                                    ]],
                                ],
                            ]],
                            'generationConfig' => [
                                'temperature' => 0,
                                'maxOutputTokens' => 400,
                            ],
                        ]
                    );
            } catch (\Throwable $e) {
                Log::notice('[MCP WhatsApp] Transcripción excepción', [
                    'mensaje_id' => $mensaje->id,
                    'modelo' => $modelo,
                ]);

                continue;
            }

            if (! $respuesta->successful()) {
                Log::notice('[MCP WhatsApp] Transcripción HTTP', [
                    'mensaje_id' => $mensaje->id,
                    'modelo' => $modelo,
                    'status' => $respuesta->status(),
                ]);

                continue;
            }

            $texto = trim((string) data_get($respuesta->json(), 'candidates.0.content.parts.0.text', ''));
            $texto = trim($texto, " \t\n\r\0\x0B\"'");
            if ($texto === '') {
                continue;
            }
            $texto = Str::limit($texto, 800, '…');
            $payload = is_array($mensaje->payload) ? $mensaje->payload : [];
            $mcp = is_array($payload['_mcp'] ?? null) ? $payload['_mcp'] : [];
            $mcp['audio_texto'] = $texto;
            $payload['_mcp'] = $mcp;
            $mensaje->payload = $payload;
            $mensaje->save();

            return $texto;
        }

        return null;
    }

    /**
     * @param  list<string>  $genericos
     */
    private function textoPropio(?string $cuerpo, array $genericos): string
    {
        $texto = trim((string) $cuerpo);
        if ($texto === '' || in_array(mb_strtolower($texto), $genericos, true)) {
            return '';
        }

        return $this->textoCorto($texto, 400);
    }

    private function mimeLimpio(string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));

        return $mime !== '' ? $mime : 'application/octet-stream';
    }

    private function textoCorto(?string $texto, int $max = 240): string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? '' : Str::limit($texto, $max, '…');
    }
}
