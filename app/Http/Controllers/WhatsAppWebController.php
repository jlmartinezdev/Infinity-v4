<?php

namespace App\Http\Controllers;

use App\Helpers\MapsUrlHelper;
use App\Helpers\TelefonoParaguayHelper;
use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\EstadoPedido;
use App\Models\EstadoPedidoDetalle;
use App\Models\FacturaInterna;
use App\Models\Pedido;
use App\Models\Plan;
use App\Models\Servicio;
use App\Models\ServicioConexionEvento;
use App\Models\Ticket;
use App\Models\TicketAsunto;
use App\Models\User;
use App\Models\WhatsappAsunto;
use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\FacturacionService;
use App\Services\WhatsApp\WhatsAppAgentService;
use App\Services\WhatsApp\WhatsAppService;
use App\Notifications\WhatsappEncargoNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WhatsAppWebController extends Controller
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
    ) {}

    public function index(): View
    {
        $ultimos = WhatsappMensaje::query()
            ->excluirSandboxN8n()
            ->latest('id')
            ->limit(8)
            ->get();

        $desdeFallidos = now()->subDays(7);
        $fallidosQuery = WhatsappMensaje::query()
            ->excluirSandboxN8n()
            ->where('direccion', WhatsappMensaje::DIRECCION_SALIDA)
            ->where('estado', WhatsappMensaje::ESTADO_FALLIDO)
            ->where('created_at', '>=', $desdeFallidos);

        $conteos = [
            'hoy' => WhatsappMensaje::query()->excluirSandboxN8n()->whereDate('created_at', today())->count(),
            'salida' => WhatsappMensaje::query()->excluirSandboxN8n()->where('direccion', 'salida')->whereDate('created_at', today())->count(),
            'entrada' => WhatsappMensaje::query()->excluirSandboxN8n()->where('direccion', 'entrada')->whereDate('created_at', today())->count(),
            'fallidos' => (clone $fallidosQuery)->count(),
        ];

        $mensajesFallidos = (clone $fallidosQuery)
            ->with('cliente:cliente_id,nombre,apellido')
            ->latest('id')
            ->limit(40)
            ->get();

        $fallidosPorCodigo = (clone $fallidosQuery)
            ->selectRaw("COALESCE(NULLIF(error_code, ''), 'sin_codigo') as codigo, COUNT(*) as total")
            ->groupBy('codigo')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        return view('whatsapp.index', [
            'configured' => $this->whatsapp->isConfigured(),
            'enabled' => (bool) config('whatsapp.enabled'),
            'phoneNumberId' => (string) config('whatsapp.phone_number_id'),
            'businessAccountId' => (string) config('whatsapp.business_account_id'),
            'apiVersion' => (string) config('whatsapp.api_version'),
            'events' => config('whatsapp.events', []),
            'templatesConfig' => config('whatsapp.templates', []),
            'plantillasMeta' => $this->whatsapp->listTemplates(),
            'ultimos' => $ultimos,
            'mensajesFallidos' => $mensajesFallidos,
            'fallidosPorCodigo' => $fallidosPorCodigo,
            'conteos' => $conteos,
            'puedeEditar' => auth()->user()?->tienePermiso('whatsapp.editar') ?? false,
            'staff' => User::query()->staff()->activos()->orderBy('name')->get(['usuario_id', 'name', 'telefono']),
            'adminSoporteId' => \App\Support\SoporteAdminConfig::usuarioId(),
        ]);
    }

    public function guardarSoporteAdmin(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'usuario_id' => ['nullable', 'integer'],
        ]);
        $id = isset($validated['usuario_id']) ? (int) $validated['usuario_id'] : 0;
        if ($id > 0 && ! User::query()->staff()->activos()->where('usuario_id', $id)->exists()) {
            return back()->with('error', 'Ese usuario no está activo.');
        }
        \App\Support\SoporteAdminConfig::guardar($id > 0 ? $id : null);

        return back()->with('success', 'Listo. Ese staff recibe el resumen técnico cuando el soporte no se resuelve.');
    }

    public function impresoraBat(int $reserva): \Symfony\Component\HttpFoundation\Response
    {
        $item = \App\Models\WaImpresoraReserva::query()->findOrFail($reserva);
        $nombre = 'impresora-'.$item->id.'.bat';

        return response($item->bat(), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }

    public function sinLeerJson(Request $request): \Illuminate\Http\JsonResponse
    {
        $desde = max(0, (int) $request->query('desde', 0));
        $hoy = WhatsappMensaje::query()
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->where('created_at', '>=', now()->startOfDay());
        $ultimo = (int) (clone $hoy)->max('id');
        $nuevos = [];
        $avisos = 0;

        if ($desde > 0 && $ultimo > $desde) {
            $pendientes = (clone $hoy)->where('id', '>', $desde);
            $avisos = (int) (clone $pendientes)->count();
            $mensaje = (clone $pendientes)
                ->orderByDesc('id')
                ->first(['id', 'telefono', 'cuerpo', 'tipo', 'cliente_id']);
            if ($mensaje) {
                $nuevos[] = [
                    'id' => (int) $mensaje->id,
                    'telefono' => (string) $mensaje->telefono,
                    'nombre' => $this->tituloAvisoWhatsapp($mensaje),
                    'cuerpo' => $this->avisoCuerpo($mensaje),
                ];
            }
        }

        return response()->json([
            'chats' => WhatsappMensaje::chatsSinLeer(),
            'ultimo_id' => $ultimo,
            'avisos' => $avisos,
            'nuevos' => $nuevos,
            'transferencias' => $this->transferenciasPendientes($request),
        ]);
    }

    /**
     * @return list<array{id: string, mensaje: string, url: ?string}>
     */
    private function transferenciasPendientes(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! Schema::hasTable('notifications')) {
            return [];
        }

        return $user->unreadNotifications()
            ->where('type', WhatsappEncargoNotification::class)
            ->latest()
            ->limit(8)
            ->get()
            ->map(function ($aviso) {
                $data = is_array($aviso->data) ? $aviso->data : [];

                return [
                    'id' => (string) $aviso->id,
                    'mensaje' => (string) ($data['mensaje'] ?? 'Te pasaron un chat de WhatsApp.'),
                    'url' => isset($data['url']) ? (string) $data['url'] : null,
                ];
            })
            ->all();
    }

    /**
     * Título del toast: nombre del cliente, o el número si no está en la base.
     */
    private function tituloAvisoWhatsapp(WhatsappMensaje $mensaje): string
    {
        $cliente = $mensaje->cliente_id
            ? Cliente::query()->where('cliente_id', $mensaje->cliente_id)->first(['cliente_id', 'nombre', 'apellido'])
            : null;

        if (! $cliente) {
            $cliente = WhatsappContacto::query()
                ->with('cliente:cliente_id,nombre,apellido')
                ->where('telefono', $mensaje->telefono)
                ->first()
                ?->cliente;
        }

        if ($cliente) {
            $nombre = trim(trim((string) $cliente->nombre).' '.trim((string) $cliente->apellido));
            if ($nombre !== '') {
                return $nombre;
            }
        }

        return $this->telefonoVisible((string) $mensaje->telefono);
    }

    private function telefonoVisible(string $telefono): string
    {
        $digits = preg_replace('/\D+/', '', $telefono) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $national = '';
        if (str_starts_with($digits, '595') && strlen($digits) >= 12) {
            $national = substr($digits, 3, 9);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '09')) {
            $national = substr($digits, 1);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '9')) {
            $national = $digits;
        }

        if (strlen($national) === 9 && str_starts_with($national, '9')) {
            return '595 '.substr($national, 0, 3).' '.substr($national, 3);
        }

        $visible = trim($telefono);

        return $visible !== '' ? $visible : 'WhatsApp';
    }

    private function avisoCuerpo(WhatsappMensaje $mensaje): string
    {
        $texto = trim((string) $mensaje->cuerpo);
        if ($texto === '') {
            return match ($mensaje->tipo) {
                'image' => 'Envió una imagen',
                'audio' => 'Envió un audio',
                'video' => 'Envió un video',
                'document' => 'Envió un archivo',
                'location' => 'Envió una ubicación',
                default => 'Nuevo mensaje',
            };
        }

        return mb_strlen($texto) > 140 ? mb_substr($texto, 0, 137).'…' : $texto;
    }

    public function mensajes(Request $request): View
    {
        $tel = $this->normalizeTel($request->get('tel'));

        $user = auth()->user();
        $puedeCrearPedido = $user?->tienePermiso('pedidos.crear') ?? false;

        $pedidoFormConfig = null;
        if ($puedeCrearPedido) {
            $estadoPedido = EstadoPedido::orderBy('descripcion')->first();
            if (! $estadoPedido) {
                $estadoPedido = EstadoPedido::create(['descripcion' => 'Pendiente']);
            }
            $planes = Plan::where('estado', 'activo')->orderBy('nombre')->get();
            $pedidoFormConfig = [
                'pedidoId' => 'Nuevo',
                'planes' => $planes->map(fn (Plan $p) => [
                    'plan_id' => $p->plan_id,
                    'nombre' => $p->nombre,
                    'precio' => $p->enDolares() ? $p->precioEnGuaraniesONull() : (float) $p->precio,
                    'precio_texto' => $p->precioTexto(),
                    'moneda' => $p->enDolares() ? 'USD' : 'PYG',
                    'tecnologia_id' => $p->tecnologia_id ?? null,
                ])->values()->all(),
                'estadoId' => (int) ($estadoPedido->estado_id ?? 1),
                'buscarClienteUrl' => route('pedidos.buscar-cliente'),
                'verificarTelefonoUrl' => route('pedidos.verificar-telefono'),
                'cedulaTemporalUrl' => route('pedidos.cedula-temporal'),
                'consultarPadronUrl' => route('pedidos.consultar-padron'),
                'submitUrl' => route('pedidos.store'),
                'cancelUrl' => route('pedidos.index'),
                'csrfToken' => csrf_token(),
            ];
        }

        return view('whatsapp.mensajes', [
            'telInicial' => $tel,
            'buscarInicial' => trim((string) $request->get('buscar', '')),
            'configured' => $this->whatsapp->isConfigured(),
            'puedeEditar' => $user?->tienePermiso('whatsapp.editar') ?? false,
            'puedeCrearTicket' => $user?->tienePermiso('tickets.crear') ?? false,
            'puedeCrearPedido' => $puedeCrearPedido,
            'puedeCrearCobro' => $user?->tienePermiso('cobros.crear') ?? false,
            'pedidoFormConfig' => $pedidoFormConfig,
            'urls' => [
                'conversaciones' => route('whatsapp.conversaciones'),
                'hilo' => route('whatsapp.hilo'),
                'marcarLeidos' => route('whatsapp.marcar-leidos'),
                'asignarAsunto' => route('whatsapp.asignar-asunto'),
                'guardarContacto' => route('whatsapp.guardar-contacto'),
                'eliminarMensajeTpl' => url('/whatsapp/mensajes/__ID__'),
                'eliminarConversacion' => route('whatsapp.conversacion.destroy'),
                'buscarClienteContacto' => route('whatsapp.buscar-cliente'),
                'asuntos' => route('whatsapp.asuntos.json'),
                'enviar' => route('whatsapp.enviar.store'),
                'enviarAdjunto' => route('whatsapp.enviar-adjunto'),
                'guardarNota' => route('whatsapp.nota'),
                'descartarSugerenciaIa' => route('whatsapp.sugerencia-ia.descartar'),
                'regenerarSugerenciaIa' => route('whatsapp.sugerencia-ia.regenerar'),
                'reintentarTpl' => url('/whatsapp/mensajes/__ID__/reintentar'),
                'enviarPlantilla' => route('whatsapp.enviar'),
                'mediaTpl' => url('/whatsapp/mensajes/__ID__/media'),
                'rapidoMeta' => route('whatsapp.rapido.meta'),
                'rapidoTicket' => route('whatsapp.rapido.ticket'),
                'rapidoPedido' => route('whatsapp.rapido.pedido'),
                'rapidoCobroMeta' => route('whatsapp.rapido.cobro-meta'),
                'rapidoCobro' => route('whatsapp.rapido.cobro'),
                'buscarCliente' => route('clientes.buscar'),
                'buscarClienteCedula' => route('pedidos.buscar-cliente'),
                'cedulaTemporal' => route('pedidos.cedula-temporal'),
                'consultarPadron' => route('pedidos.consultar-padron'),
                'ticketEditTpl' => url('/tickets/__ID__/edit'),
                'pedidoEditTpl' => url('/pedidos/__ID__/edit'),
                'clienteDetalleTpl' => url('/clientes/__ID__/detalle'),
                'ficha' => route('whatsapp.ficha'),
                'encargo' => route('whatsapp.encargo.show'),
                'encargos' => route('whatsapp.encargos'),
                'encargoStaff' => route('whatsapp.encargo.staff'),
                'encargoTomar' => route('whatsapp.encargo.tomar'),
                'encargoSoltar' => route('whatsapp.encargo.soltar'),
                'encargoTransferir' => route('whatsapp.encargo.transferir'),
                'cobroShowTpl' => url('/cobros/__ID__'),
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    public function testN8n(Request $request, WhatsAppAgentService $agent): View
    {
        $tel = WhatsAppAgentService::telefonoSandbox($request->get('tel'));

        return view('whatsapp.test-n8n', [
            'telInicial' => $tel,
            'backend' => $agent->backendActivo(true),
            'urls' => [
                'hilo' => route('whatsapp.test-n8n.hilo'),
                'mensaje' => route('whatsapp.test-n8n.mensaje'),
                'ubicacionAprobada' => route('whatsapp.test-n8n.ubicacion-aprobada'),
                'borrar' => route('whatsapp.test-n8n.hilo.destroy'),
            ],
        ]);
    }

    public function testN8nHilo(Request $request, WhatsAppAgentService $agent): JsonResponse
    {
        $tel = WhatsAppAgentService::telefonoSandbox($request->get('tel'));
        $mensajes = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->orderBy('id')
            ->limit(300)
            ->get()
            ->filter(fn (WhatsappMensaje $m) => ! data_get($m->payload, 'oculto_hilo'))
            ->map(fn (WhatsappMensaje $m) => $this->serializeMensaje($m));

        return response()->json([
            'telefono' => $tel,
            'mensajes' => $mensajes->values(),
            'recientes' => $agent->telefonosTestRecientes(),
        ]);
    }

    public function testN8nMensaje(Request $request, WhatsAppAgentService $agent): JsonResponse
    {
        $validated = $request->validate([
            'telefono' => ['nullable', 'string', 'max:32'],
            'mensaje' => ['nullable', 'string', 'max:2000'],
            'imagen' => ['nullable', 'file', 'max:8192', 'mimes:jpg,jpeg,png,webp,gif'],
        ]);

        if (! filled($validated['mensaje'] ?? null) && ! $request->hasFile('imagen')) {
            return response()->json([
                'ok' => false,
                'error' => 'mensaje_vacio',
                'telefono' => WhatsAppAgentService::telefonoSandbox($validated['telefono'] ?? ''),
                'agent' => [],
                'flags' => [],
                'mensajes' => [],
                'recientes' => $agent->telefonosTestRecientes(),
            ], 422);
        }

        @set_time_limit(90);
        $sim = $agent->simularMensajeCliente(
            (string) ($validated['telefono'] ?? ''),
            (string) ($validated['mensaje'] ?? ''),
            $request->file('imagen'),
        );
        $tel = $sim['telefono'];
        $mensajes = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->orderBy('id')
            ->limit(300)
            ->get()
            ->filter(fn (WhatsappMensaje $m) => ! data_get($m->payload, 'oculto_hilo'))
            ->map(fn (WhatsappMensaje $m) => $this->serializeMensaje($m));

        return response()->json([
            'ok' => $sim['ok'],
            'telefono' => $tel,
            'error' => $sim['error'],
            'agent' => $sim['agent'],
            'flags' => $sim['flags'],
            'mensajes' => $mensajes->values(),
            'recientes' => $agent->telefonosTestRecientes(),
        ], $sim['error'] === 'mensaje_vacio' ? 422 : 200);
    }

    public function testN8nUbicacionAprobada(Request $request, WhatsAppAgentService $agent): JsonResponse
    {
        $validated = $request->validate([
            'telefono' => ['nullable', 'string', 'max:32'],
        ]);

        @set_time_limit(60);
        $sim = $agent->simularUbicacionAprobada((string) ($validated['telefono'] ?? ''));
        $tel = $sim['telefono'];
        $mensajes = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->orderBy('id')
            ->limit(300)
            ->get()
            ->filter(fn (WhatsappMensaje $m) => ! data_get($m->payload, 'oculto_hilo'))
            ->map(fn (WhatsappMensaje $m) => $this->serializeMensaje($m));

        return response()->json([
            'ok' => $sim['ok'],
            'telefono' => $tel,
            'error' => $sim['error'],
            'agent' => $sim['agent'],
            'flags' => $sim['flags'],
            'mensajes' => $mensajes->values(),
            'recientes' => $agent->telefonosTestRecientes(),
        ]);
    }

    public function testN8nBorrarHilo(Request $request, WhatsAppAgentService $agent): JsonResponse
    {
        $tel = WhatsAppAgentService::telefonoSandbox($request->input('telefono') ?: $request->query('telefono'));
        $borrados = $agent->borrarHiloTest($tel);

        return response()->json([
            'ok' => true,
            'telefono' => $tel,
            'borrados' => $borrados,
            'recientes' => $agent->telefonosTestRecientes(),
        ]);
    }

    /**
     * Datos para modales rápidos (ticket / pedido) sin salir del chat.
     */
    public function rapidoMeta(Request $request): JsonResponse
    {
        $user = $request->user();
        $puedeTicket = $user?->tienePermiso('tickets.crear') ?? false;
        $puedePedido = $user?->tienePermiso('pedidos.crear') ?? false;

        $clienteId = $request->filled('cliente_id') ? (int) $request->cliente_id : null;
        $telefono = $this->normalizeTel($request->get('telefono'));

        $cliente = null;
        if ($clienteId) {
            $cliente = Cliente::query()->where('cliente_id', $clienteId)->first();
        }
        if (! $cliente && $telefono) {
            $cliente = $this->whatsapp->findClienteByPhone($telefono);
        }

        $payload = [
            'puede_ticket' => $puedeTicket,
            'puede_pedido' => $puedePedido,
            'cliente' => $cliente ? [
                'cliente_id' => $cliente->cliente_id,
                'cedula' => $cliente->cedula,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellido,
                'telefono' => $cliente->telefono,
            ] : null,
            'telefono' => $telefono,
            'ticket_asuntos' => [],
            'planes' => [],
            'tecnicos' => [],
            'hoy' => now()->toDateString(),
        ];

        if ($puedeTicket) {
            $payload['ticket_asuntos'] = TicketAsunto::query()
                ->orderBy('nombre')
                ->get(['id', 'nombre'])
                ->map(fn (TicketAsunto $a) => ['id' => $a->id, 'nombre' => $a->nombre])
                ->values();

            $payload['tecnicos'] = User::staff()->activos()->orderBy('name')
                ->get(['usuario_id', 'name'])
                ->map(fn (User $u) => ['id' => $u->usuario_id, 'nombre' => $u->name])
                ->values();
        }

        if ($puedePedido) {
            $payload['planes'] = Plan::query()
                ->where('estado', 'activo')
                ->orderBy('nombre')
                ->get(['plan_id', 'nombre'])
                ->map(fn (Plan $p) => ['id' => $p->plan_id, 'nombre' => $p->nombre])
                ->values();
        }

        return response()->json($payload);
    }

    public function storeTicketRapido(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,cliente_id'],
            'ticket_asunto_id' => ['required', 'integer', 'exists:ticket_asuntos,id'],
            'descripcion' => ['nullable', 'string'],
            'prioridad' => ['nullable', 'string', 'in:baja,media,alta'],
            'asignado_id' => ['nullable', 'integer', Rule::exists('users', 'usuario_id')->whereNull('cliente_id')],
            'telefono' => ['nullable', 'string', 'max:30'],
        ]);

        $validated['usuario_id'] = $request->user()->usuario_id;
        $validated['estado'] = 'pendiente';
        $validated['prioridad'] = $validated['prioridad'] ?? 'media';
        $validated['reportado_desde'] = 'whatsapp';
        $validated['descripcion'] = isset($validated['descripcion']) && $validated['descripcion'] !== null
            ? trim((string) $validated['descripcion'])
            : null;

        $tel = $this->normalizeTel($validated['telefono'] ?? null);
        if ($tel && filled($validated['descripcion'])) {
            // noop — telefono solo contexto
        }
        if ($tel && ! filled($validated['descripcion'])) {
            $validated['descripcion'] = 'Creado desde WhatsApp ('.$tel.')';
        } elseif ($tel && filled($validated['descripcion']) && ! str_contains((string) $validated['descripcion'], $tel)) {
            $validated['descripcion'] = trim($validated['descripcion']."\n\n[WhatsApp: ".$tel.']');
        }

        unset($validated['telefono']);

        $duplicado = Ticket::query()
            ->where('usuario_id', $validated['usuario_id'])
            ->where('ticket_asunto_id', $validated['ticket_asunto_id'])
            ->where('cliente_id', $validated['cliente_id'] ?? null)
            ->where('estado', $validated['estado'])
            ->where('prioridad', $validated['prioridad'])
            ->where('descripcion', $validated['descripcion'])
            ->where('created_at', '>=', now()->subMinutes(3))
            ->latest('id')
            ->first();

        if ($duplicado) {
            return response()->json([
                'success' => false,
                'message' => 'Ya existe un ticket muy reciente con los mismos datos (ID #'.$duplicado->id.').',
                'ticket_id' => $duplicado->id,
                'url' => route('tickets.edit', $duplicado),
            ], 422);
        }

        $ticket = Ticket::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Ticket #'.$ticket->id.' creado.',
            'ticket_id' => $ticket->id,
            'url' => route('tickets.edit', $ticket),
        ]);
    }

    public function storePedidoRapido(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'cedula' => ['required', 'string', 'max:20'],
                'nombre' => ['required', 'string', 'max:100'],
                'apellido' => ['nullable', 'string', 'max:100'],
                'telefono' => ['nullable', 'string', 'max:30'],
                'fecha_pedido' => ['required', 'date'],
                'ubicacion' => ['nullable', 'string'],
                'maps_gps' => ['nullable', 'string'],
                'lat' => ['nullable', 'numeric', 'between:-90,90'],
                'lon' => ['nullable', 'numeric', 'between:-180,180'],
                'plan_id' => ['nullable', 'integer', 'exists:planes,plan_id'],
                'prioridad_instalacion' => ['nullable', 'integer', 'in:1,2,3'],
                'observaciones' => ['nullable', 'string'],
                'descripcion' => ['nullable', 'string'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Datos inválidos.',
                'errors' => $e->errors(),
            ], 422);
        }

        if (empty($validated['ubicacion']) && empty($validated['maps_gps'])
            && ($validated['lat'] ?? null) === null) {
            return response()->json([
                'success' => false,
                'message' => 'Indicá ubicación, link de Maps o coordenadas GPS.',
                'errors' => ['maps_gps' => ['Indicá ubicación o GPS.']],
            ], 422);
        }

        $telefonoNorm = TelefonoParaguayHelper::normalize($validated['telefono'] ?? null);
        if ($telefonoNorm !== null && $telefonoNorm !== '') {
            $clienteMismaCedula = Cliente::buscarPorCedula($validated['cedula']);
            $excluirClienteId = $clienteMismaCedula?->cliente_id;
            if (TelefonoParaguayHelper::telefonoUsadoPorOtroClienteConPedido($telefonoNorm, $excluirClienteId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este teléfono ya está en otro pedido (cliente distinto).',
                    'errors' => ['telefono' => ['Teléfono en uso.']],
                ], 422);
            }
        }

        $cliente = Cliente::resolverParaPedido($validated);

        $lat = $validated['lat'] ?? null;
        $lon = $validated['lon'] ?? null;
        if (($lat === null || $lon === null) && ! empty($validated['maps_gps'])) {
            $extracted = MapsUrlHelper::extractLatLonFromMapsUrl($validated['maps_gps']);
            $lat = $lat ?? $extracted['lat'];
            $lon = $lon ?? $extracted['lon'];
        }

        if (empty($validated['maps_gps']) && $lat !== null && $lon !== null) {
            $validated['maps_gps'] = 'https://www.google.com/maps?q='.rawurlencode($lat.','.$lon);
        }

        $ubicacion = $validated['ubicacion'] ?? $validated['maps_gps'] ?? '';
        $pedido = Pedido::create([
            'cliente_id' => $cliente->cliente_id,
            'fecha_pedido' => $validated['fecha_pedido'],
            'ubicacion' => $ubicacion,
            'maps_gps' => $validated['maps_gps'] ?? null,
            'lat' => $lat,
            'lon' => $lon,
            'plan_id' => $validated['plan_id'] ?? null,
            'prioridad_instalacion' => $validated['prioridad_instalacion'] ?? 2,
            'observaciones' => $validated['observaciones'] ?? null,
            'descripcion' => $validated['descripcion'] ?? ('Creado desde WhatsApp'),
        ]);

        $primerEstado = EstadoPedido::orderBy('estado_id')->first();
        if (! $primerEstado) {
            return response()->json([
                'success' => false,
                'message' => 'No hay estados de pedido configurados.',
            ], 422);
        }

        EstadoPedidoDetalle::create([
            'pedido_id' => $pedido->pedido_id,
            'estado_id' => $primerEstado->estado_id,
            'usuario_id' => Auth::id(),
            'fecha' => now(),
            'estado' => 'P',
        ]);

        try {
            $telAtrib = $telefonoNorm ?: TelefonoParaguayHelper::normalize($cliente->telefono ?? null);
            if ($telAtrib) {
                $analytics = app(\App\Services\WhatsApp\WaAgentAnalyticsService::class);
                $planId = isset($validated['plan_id']) ? (int) $validated['plan_id'] : null;
                $analytics->atribuirVentaPedido(
                    $telAtrib,
                    (int) $pedido->pedido_id,
                    (int) $cliente->cliente_id,
                    $planId,
                    $analytics->montoPlan($planId),
                );
            }
        } catch (\Throwable) {
            //
        }

        return response()->json([
            'success' => true,
            'message' => 'Pedido #'.$pedido->pedido_id.' creado.',
            'pedido_id' => $pedido->pedido_id,
            'cliente_id' => $cliente->cliente_id,
            'url' => route('pedidos.edit', $pedido),
        ]);
    }

    /**
     * Facturas pendientes + formas de pago para cobrar desde WhatsApp.
     */
    public function cobroMeta(Request $request): JsonResponse
    {
        $clienteId = $request->filled('cliente_id') ? (int) $request->cliente_id : null;
        $telefono = $this->normalizeTel($request->get('telefono'));

        $cliente = null;
        if ($clienteId) {
            $cliente = Cliente::query()->where('cliente_id', $clienteId)->first();
        }
        if (! $cliente && $telefono) {
            $cliente = $this->whatsapp->findClienteByPhone($telefono);
        }

        if (! $cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Vinculá o buscá un cliente para registrar el pago.',
                'cliente' => null,
                'facturas' => [],
                'formas_pago' => Cobro::formasPago(),
                'hoy' => now()->toDateString(),
            ], 422);
        }

        $saldoExpr = FacturaInterna::sqlSaldoPendienteExpr();
        $facturasQuery = FacturaInterna::query()
            ->where('cliente_id', $cliente->cliente_id)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw($saldoExpr.' > 0.009');
        FacturaInterna::aplicarDeudaVisibleParaCliente($facturasQuery);
        $facturas = $facturasQuery
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->get()
            ->map(fn (FacturaInterna $f) => [
                'id' => $f->id,
                'total' => (float) $f->total,
                'saldo_pendiente' => (float) $f->saldo_pendiente,
                'fecha_emision' => optional($f->fecha_emision)?->toDateString(),
                'fecha_vencimiento' => optional($f->fecha_vencimiento)?->toDateString(),
                'periodo_desde' => optional($f->periodo_desde)?->toDateString(),
                'periodo_hasta' => optional($f->periodo_hasta)?->toDateString(),
                'estado' => $f->estado,
            ])
            ->values();

        $totalPendiente = round($facturas->sum('saldo_pendiente'), 2);

        return response()->json([
            'success' => true,
            'cliente' => [
                'cliente_id' => $cliente->cliente_id,
                'cedula' => $cliente->cedula,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellido,
                'telefono' => $cliente->telefono,
                'url' => route('clientes.detalle', $cliente->cliente_id),
            ],
            'facturas' => $facturas,
            'total_pendiente' => $totalPendiente,
            'formas_pago' => Cobro::formasPago(),
            'hoy' => now()->toDateString(),
        ]);
    }

    public function storeCobroRapido(Request $request, FacturacionService $facturacion): JsonResponse
    {
        $ids = $request->input('factura_interna_ids', []);
        $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];

        $validated = $request->validate([
            'cliente_id' => ['required', 'integer', 'exists:clientes,cliente_id'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'fecha_pago' => ['required', 'date'],
            'forma_pago' => ['required', 'string', 'in:efectivo,transferencia,tarjeta,cheque,otro'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'concepto' => ['nullable', 'string', 'max:500'],
            'observaciones' => ['nullable', 'string'],
        ]);

        $usuarioId = $request->user()?->usuario_id;
        $monto = (float) $validated['monto'];

        if ($ids === []) {
            return response()->json([
                'success' => false,
                'message' => 'Seleccioná al menos una factura pendiente.',
            ], 422);
        }

        $facturas = FacturaInterna::whereIn('id', $ids)
            ->where('cliente_id', $validated['cliente_id'])
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0)
            ->values();

        if ($facturas->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Ninguna factura seleccionada tiene saldo pendiente.',
            ], 422);
        }

        if ($facturas->count() === 1) {
            $factura = $facturas->first();
            $saldoAntes = (float) $factura->saldo_pendiente;
            $cobro = $facturacion->registrarCobro([
                'cliente_id' => $validated['cliente_id'],
                'factura_interna_id' => $factura->id,
                'monto' => $monto,
                'fecha_pago' => $validated['fecha_pago'],
                'forma_pago' => $validated['forma_pago'],
                'referencia' => $validated['referencia'] ?? null,
                'concepto' => $validated['concepto'] ?? ('Cobro desde WhatsApp'),
                'observaciones' => $validated['observaciones'] ?? null,
            ], $usuarioId);

            if ($monto > $saldoAntes) {
                $facturacion->sumarSaldoAFavorCliente(
                    (int) $validated['cliente_id'],
                    $monto - $saldoAntes,
                    $factura->id
                );
            }
        } else {
            $items = $facturacion->distribuirMontoEntreFacturasFifo($facturas, $monto);
            if ($items === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo distribuir el monto entre las facturas.',
                ], 422);
            }

            $cobro = $facturacion->registrarCobro([
                'cliente_id' => $validated['cliente_id'],
                'monto' => $monto,
                'fecha_pago' => $validated['fecha_pago'],
                'forma_pago' => $validated['forma_pago'],
                'referencia' => $validated['referencia'] ?? null,
                'concepto' => $validated['concepto'] ?? ('Cobro desde WhatsApp'),
                'observaciones' => $validated['observaciones'] ?? null,
                'factura_interna_items' => $items,
            ], $usuarioId);
        }

        $cobro->load(['cliente', 'facturaInternas']);

        return response()->json([
            'success' => true,
            'message' => 'Cobro registrado. Recibo: '.$cobro->numero_recibo,
            'cobro_id' => $cobro->id,
            'numero_recibo' => $cobro->numero_recibo,
            'url' => route('cobros.show', $cobro),
            'cliente_url' => route('clientes.detalle', $validated['cliente_id']),
        ], 201);
    }

    public function conversacionesJson(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->get('buscar', ''));
        $asuntoId = $request->filled('asunto_id') ? (int) $request->get('asunto_id') : null;
        $limit = max(50, min(500, (int) $request->get('limit', 250)));
        $offset = max(0, (int) $request->get('offset', 0));

        $page = $this->buildConversaciones($buscar, $asuntoId, $limit, $offset);

        return response()->json([
            'conversaciones' => $page['items']->values(),
            'total' => $page['total'],
            'has_more' => $page['has_more'],
            'limit' => $limit,
            'offset' => $offset,
            'ahora' => now()->toIso8601String(),
        ]);
    }

    public function asuntosJson(): JsonResponse
    {
        $asuntos = WhatsappAsunto::query()
            ->activos()
            ->get(['id', 'nombre', 'color', 'orden'])
            ->map(fn (WhatsappAsunto $a) => [
                'id' => $a->id,
                'nombre' => $a->nombre,
                'color' => $a->color,
            ]);

        return response()->json(['asuntos' => $asuntos]);
    }

    public function asignarAsunto(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->input('telefono'));
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono requerido'], 422);
        }

        $asuntoId = $request->input('whatsapp_asunto_id');
        if ($asuntoId === '' || $asuntoId === null) {
            $asuntoId = null;
        } else {
            $asuntoId = (int) $asuntoId;
            if (! WhatsappAsunto::query()->whereKey($asuntoId)->where('activo', true)->exists()) {
                return response()->json(['ok' => false, 'error' => 'Asunto inválido'], 422);
            }
        }

        $cliente = $this->whatsapp->findClienteByPhone($tel);
        $contacto = WhatsappContacto::query()->firstOrNew(['telefono' => $tel]);
        $contacto->whatsapp_asunto_id = $asuntoId;
        if ($cliente) {
            $contacto->cliente_id = $cliente->cliente_id;
        }
        $contacto->ultimo_visto_at = $contacto->ultimo_visto_at ?: now();
        $contacto->save();
        $contacto->load('asunto:id,nombre,color');

        return response()->json([
            'ok' => true,
            'asunto' => $contacto->asunto
                ? [
                    'id' => $contacto->asunto->id,
                    'nombre' => $contacto->asunto->nombre,
                    'color' => $contacto->asunto->color,
                ]
                : null,
        ]);
    }

    /**
     * Buscar clientes para vincular desde el chat (no requiere clientes.ver).
     */
    public function buscarClientes(Request $request): JsonResponse
    {
        $q = trim((string) $request->get('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $clientes = Cliente::query()
            ->whereIn('estado', ['activo', 'inactivo', 'suspendido', 'solo_pedido'])
            ->buscarTexto($q)
            ->orderBy('nombre')
            ->limit(15)
            ->get(['cliente_id', 'nombre', 'apellido', 'cedula']);

        return response()->json($clientes);
    }

    /**
     * Guardar nombre del contacto WA y vincular (o desvincular) a un cliente ISP.
     */
    public function guardarContacto(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'telefono' => ['required', 'string', 'max:40'],
            'nombre' => ['nullable', 'string', 'max:200'],
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,cliente_id'],
            'quitar_cliente' => ['sometimes', 'boolean'],
        ]);

        $tel = $this->normalizeTel($validated['telefono']);
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono inválido'], 422);
        }

        try {
            $result = $this->whatsapp->guardarContactoManual(
                $tel,
                $validated['nombre'] ?? null,
                isset($validated['cliente_id']) ? (int) $validated['cliente_id'] : null,
                $request->boolean('quitar_cliente'),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'telefono' => $tel,
            'nombre' => $result['nombre'],
            'cliente_id' => $result['cliente_id'],
            'cliente_nombre' => $result['cliente_nombre'],
        ]);
    }

    /**
     * Quita un mensaje de Infinity (no lo borra en el WhatsApp del cliente).
     */
    public function eliminarMensaje(WhatsappMensaje $mensaje): JsonResponse
    {
        $id = (int) $mensaje->id;
        $this->whatsapp->borrarMensajeLocal($mensaje);

        return response()->json(['ok' => true, 'id' => $id]);
    }

    /**
     * Quita todo el hilo de Infinity (no lo borra en el WhatsApp del cliente).
     */
    public function eliminarConversacion(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->input('telefono') ?: $request->query('telefono'));
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono requerido'], 422);
        }

        $borrados = $this->whatsapp->borrarChatLocal($tel);

        return response()->json([
            'ok' => true,
            'telefono' => $tel,
            'borrados' => $borrados,
        ]);
    }

    public function hiloJson(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->get('tel'));
        if (! $tel) {
            return response()->json(['error' => 'Teléfono requerido'], 422);
        }

        $afterId = (int) $request->get('after_id', 0);
        $updatedAfterRaw = trim((string) $request->get('updated_after', ''));
        $updatedAfter = null;
        if ($updatedAfterRaw !== '') {
            try {
                $updatedAfter = \Carbon\Carbon::parse($updatedAfterRaw);
            } catch (\Throwable) {
                $updatedAfter = null;
            }
        }

        $incremental = $afterId > 0 || $updatedAfter !== null;

        $query = WhatsappMensaje::query()->where('telefono', $tel);

        if ($incremental) {
            $query->where(function ($q) use ($afterId, $updatedAfter) {
                if ($afterId > 0) {
                    $q->where('id', '>', $afterId);
                }
                if ($updatedAfter) {
                    $method = $afterId > 0 ? 'orWhere' : 'where';
                    $q->{$method}(function ($inner) use ($updatedAfter, $afterId) {
                        $inner->where('updated_at', '>', $updatedAfter);
                        if ($afterId > 0) {
                            // Evitar duplicar los recién creados (ya vienen por after_id).
                            $inner->where('id', '<=', $afterId);
                        }
                    });
                }
            });
        }

        $consulta = $query->with('usuario:usuario_id,name');
        $filas = $incremental
            ? $consulta->orderBy('id')->limit(300)->get()
            : $consulta->orderByDesc('id')->limit(300)->get()->sortBy('id')->values();
        $filas = $this->incorporarEdiciones($filas);
        $hilo = $filas->map(fn (WhatsappMensaje $m) => $this->serializeMensaje($m));

        $contacto = WhatsappContacto::query()
            ->with(['cliente:cliente_id,nombre,apellido', 'asunto:id,nombre,color', 'encargado:usuario_id,name'])
            ->where('telefono', $tel)
            ->first();

        $ultimaEntrada = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', 'entrada')
            ->latest('id')
            ->first();

        $fueraVentana = ! $ultimaEntrada
            || ($ultimaEntrada->created_at && $ultimaEntrada->created_at->lt(now()->subHours(24)));

        $fallidos = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', 'salida')
            ->where('estado', 'fallido')
            ->count();

        $sinLeer = WhatsappMensaje::query()
            ->where('telefono', $tel)
            ->where('direccion', 'entrada')
            ->where('estado', '!=', WhatsappMensaje::ESTADO_LEIDO)
            ->count();

        $total = WhatsappMensaje::query()->where('telefono', $tel)->count();

        $maxId = (int) (WhatsappMensaje::query()->where('telefono', $tel)->max('id') ?: 0);
        $serverNow = now()->toIso8601String();
        $clasif = $this->clasificarTelefonos([$tel])->get($tel, [
            'tipo' => null,
            'label' => null,
            'color' => null,
        ]);

        return response()->json([
            'telefono' => $tel,
            'nombre' => ($contacto?->cliente
                ? trim(($contacto->cliente->nombre ?? '').' '.($contacto->cliente->apellido ?? ''))
                : '') ?: (trim((string) ($contacto?->nombre ?? '')) ?: null),
            'cliente_id' => $contacto?->cliente_id,
            'cliente_nombre' => $contacto?->cliente
                ? trim(($contacto->cliente->nombre ?? '').' '.($contacto->cliente->apellido ?? ''))
                : null,
            'asunto' => $contacto?->asunto
                ? [
                    'id' => $contacto->asunto->id,
                    'nombre' => $contacto->asunto->nombre,
                    'color' => $contacto->asunto->color,
                ]
                : null,
            'clasificacion' => $clasif['tipo'],
            'clasificacion_label' => $clasif['label'],
            'clasificacion_color' => $clasif['color'],
            'pedido' => $this->pedidoAsociadoAlNumero($tel, $contacto?->cliente_id ? (int) $contacto->cliente_id : null),
            'ticket' => $this->ticketAbiertoDelNumero($tel, $contacto?->cliente_id ? (int) $contacto->cliente_id : null),
            'encargado' => app(\App\Services\WhatsApp\WhatsappEncargoService::class)
                ->payload($contacto, (int) $request->user()->usuario_id),
            'fuera_ventana' => $fueraVentana,
            'sugerencia_ia' => app(\App\Services\WhatsApp\WhatsAppAgentService::class)
                ->sugerenciaPendientePara($tel),
            'aviso_ia' => config('whatsapp.agent.enabled') ? \App\Support\WaAgenteSalud::aviso() : null,
            'total' => $total,
            'fallidos' => $fallidos,
            'sin_leer' => $sinLeer,
            'mensajes' => $hilo->values(),
            'ultimo_id' => max($afterId, $maxId),
            'server_now' => $serverNow,
            'incremental' => $incremental,
        ]);
    }

    public function fichaCliente(Request $request): JsonResponse
    {
        $clienteId = (int) $request->get('cliente_id');
        if ($clienteId <= 0) {
            return response()->json([
                'ok' => false,
                'vinculado' => false,
                'mensaje' => 'Este chat no está vinculado a un cliente.',
            ]);
        }

        $cliente = Cliente::query()->find($clienteId);
        if (! $cliente) {
            return response()->json([
                'ok' => false,
                'vinculado' => false,
                'mensaje' => 'No encontramos ese cliente.',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'vinculado' => true,
            'ficha' => $this->armarFichaCliente($cliente),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function armarFichaCliente(Cliente $cliente): array
    {
        $servicios = Servicio::query()
            ->where('cliente_id', $cliente->cliente_id)
            ->where('estado', '!=', Servicio::ESTADO_CANCELADO)
            ->with([
                'plan:plan_id,nombre,velocidad,tecnologia_id',
                'plan.tipoTecnologia:tecnologia_id,descripcion',
                'pool:pool_id,descripcion,olt_id',
                'pool.olt:olt_id,codigo',
                'cajaNapPuertoActivo.cajaNap:caja_nap_id,codigo,salida_pon_id',
                'cajaNapPuertoActivo.cajaNap.salidaPon:salida_pon_id,olt_id,codigo,puerto_olt',
                'cajaNapPuertoActivo.cajaNap.salidaPon.olt:olt_id,codigo',
            ])
            ->orderByRaw("CASE estado WHEN 'A' THEN 0 WHEN 'S' THEN 1 WHEN 'C' THEN 2 WHEN 'P' THEN 3 ELSE 4 END")
            ->orderByDesc('servicio_id')
            ->get();

        $servicio = $servicios->first();
        $estados = Servicio::estadosDisponibles();
        $estadoCodigo = $servicio?->estado;
        $estadoLabel = $estadoCodigo ? ($estados[$estadoCodigo] ?? $estadoCodigo) : 'Sin servicio';
        $estadoTono = match ($estadoCodigo) {
            Servicio::ESTADO_ACTIVO => 'ok',
            Servicio::ESTADO_SUSPENDIDO, Servicio::ESTADO_PENDIENTE => 'warn',
            Servicio::ESTADO_CORTADO => 'bad',
            default => 'muted',
        };

        $tech = $this->tecnologiaCorta($servicio);
        $nap = $servicio?->cajaNapPuertoActivo;
        $salida = $nap?->cajaNap?->salidaPon;
        $olt = $salida?->olt ?: $servicio?->pool?->olt;
        $puertoNum = $salida?->puerto_olt;
        if ($olt?->codigo && $puertoNum !== null) {
            $nodoPuerto = $olt->codigo.' / P'.str_pad((string) $puertoNum, 2, '0', STR_PAD_LEFT);
        } elseif ($nap?->cajaNap?->codigo) {
            $nodoPuerto = $nap->cajaNap->codigo.' / P'.str_pad((string) ($nap->numero_puerto ?? 0), 2, '0', STR_PAD_LEFT);
        } else {
            $nodoPuerto = null;
        }

        $planNombre = trim((string) ($servicio?->plan?->nombre ?? ''));
        $velocidad = trim((string) ($servicio?->plan?->velocidad ?? ''));
        $compactar = static fn (string $texto): string => (string) preg_replace('/\s+/', '', mb_strtolower($texto));
        if ($velocidad !== '' && $planNombre !== '' && ! str_contains($compactar($planNombre), $compactar($velocidad))) {
            $planNombre .= ' · '.$velocidad;
        }
        if ($planNombre === '') {
            $planNombre = $velocidad !== '' ? $velocidad : null;
        }

        $poolDesc = mb_strtolower((string) ($servicio?->pool?->descripcion ?? ''));
        $ipLabel = str_contains($poolDesc, 'cgnat') ? 'IP asignada (CGNAT)' : 'IP asignada';

        $optica = null;
        $opticaCuando = null;
        if ($servicio) {
            $evento = ServicioConexionEvento::query()
                ->where('servicio_id', $servicio->servicio_id)
                ->where('tipo', ServicioConexionEvento::TIPO_SENAL_OPTICA)
                ->whereNotNull('rx_power_dbm')
                ->orderByDesc('ocurrio_at')
                ->orderByDesc('servicio_conexion_evento_id')
                ->first(['rx_power_dbm', 'ocurrio_at']);
            if ($evento) {
                $optica = (float) $evento->rx_power_dbm;
                $opticaCuando = $evento->ocurrio_at;
            } elseif ($nap && $nap->potencia_cliente !== null) {
                $optica = (float) $nap->potencia_cliente;
            }
        }
        $opticaMeta = $this->etiquetaOptica($optica);

        $serial = trim((string) ($servicio?->tr069_serial ?? ''));
        $mac = trim((string) ($servicio?->mac_address ?? ''));
        $macSerial = collect([$mac !== '' ? $mac : null, $serial !== '' ? $serial : null])->filter()->implode(' · ');

        $saldoQuery = FacturaInterna::query()
            ->where('cliente_id', $cliente->cliente_id);
        FacturaInterna::aplicarDeudaVisibleParaCliente($saldoQuery);
        $saldoRow = $saldoQuery
            ->selectRaw('COALESCE(SUM('.FacturaInterna::sqlSaldoPendienteExpr().'), 0) as saldo_sql')
            ->first();
        $saldo = (float) ($saldoRow->saldo_sql ?? 0);
        $alDia = $saldo <= 0.009;

        $cobro = Cobro::query()
            ->where('cliente_id', $cliente->cliente_id)
            ->orderByDesc('fecha_pago')
            ->orderByDesc('id')
            ->first(['id', 'fecha_pago', 'forma_pago', 'monto']);
        $forma = $cobro ? (Cobro::formasPago()[$cobro->forma_pago] ?? $cobro->forma_pago) : null;
        $cuandoCobro = $cobro?->fecha_pago;
        $ultimoPago = null;
        if ($cuandoCobro) {
            $hora = $cuandoCobro->format('H:i:s');
            $ultimoPago = $cuandoCobro->format('d/m/Y')
                .($hora !== '00:00:00' ? ' · '.$cuandoCobro->format('H:i') : '')
                .($forma ? ' ('.$forma.')' : '');
        }

        $tickets = Ticket::query()
            ->with(['usuario:usuario_id,name', 'ticketAsunto:id,nombre'])
            ->where('cliente_id', $cliente->cliente_id)
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get()
            ->map(function (Ticket $ticket) {
                $bruto = trim((string) ($ticket->nota_tecnico ?: $ticket->detalle_tecnico ?: $ticket->descripcion ?: $ticket->observaciones ?: ''));
                $texto = trim((string) preg_replace('/\s+/u', ' ', strip_tags($bruto)));
                if ($texto === '') {
                    $texto = trim((string) ($ticket->ticketAsunto?->nombre ?? ''));
                }
                if (mb_strlen($texto) > 180) {
                    $texto = mb_substr($texto, 0, 177).'…';
                }
                $cuando = $ticket->updated_at;

                return [
                    'id' => $ticket->id,
                    'autor' => trim((string) ($ticket->usuario?->name ?? '')) ?: 'Sistema',
                    'hora' => $cuando ? ($cuando->isToday() ? $cuando->format('H:i') : $cuando->format('d/m H:i')) : '',
                    'texto' => $texto !== '' ? $texto : 'Ticket sin detalle',
                    'estado' => Ticket::estados()[$ticket->estado] ?? $ticket->estado,
                ];
            })
            ->values();

        return [
            'cliente_id' => $cliente->cliente_id,
            'nombre' => trim(($cliente->nombre ?? '').' '.($cliente->apellido ?? '')),
            'cedula' => $cliente->cedula,
            'codigo' => '#'.$cliente->cliente_id.($tech ? ' · '.$tech : ''),
            'estado' => $estadoLabel,
            'estado_tono' => $estadoTono,
            'nodo_puerto' => $nodoPuerto,
            'plan' => $planNombre,
            'ip_label' => $ipLabel,
            'ip' => $servicio?->ip,
            'mac_serial' => $macSerial !== '' ? $macSerial : null,
            'optica' => $opticaMeta ? [
                'valor' => number_format($optica, 2, '.', '').' dBm',
                'etiqueta' => $opticaMeta['label'],
                'tono' => $opticaMeta['tono'],
                'cuando' => $opticaCuando?->format('d/m/Y H:i'),
            ] : null,
            'cuenta' => $alDia ? 'Al día' : 'Con saldo',
            'cuenta_tono' => $alDia ? 'ok' : 'warn',
            'saldo' => number_format($saldo, 0, ',', '.').' Gs.',
            'saldo_tono' => $alDia ? 'ok' : 'bad',
            'ultimo_pago' => $ultimoPago,
            'otros_servicios' => max(0, $servicios->count() - 1),
            'bitacora' => $tickets,
            'detalle_url' => '/clientes/'.$cliente->cliente_id.'/detalle',
        ];
    }

    private function tecnologiaCorta(?Servicio $servicio): ?string
    {
        if (! $servicio) {
            return null;
        }
        $desc = mb_strtolower(trim((string) ($servicio->plan?->tipoTecnologia?->descripcion ?? '')));
        if ($desc !== '' && (str_contains($desc, 'ftth') || str_contains($desc, 'fibra') || str_contains($desc, 'gpon'))) {
            return 'FTTH';
        }
        if ($desc !== '' && (str_contains($desc, 'radio') || str_contains($desc, 'wireless') || str_contains($desc, 'inal'))) {
            return 'Radio';
        }
        if ($servicio->cajaNapPuertoActivo) {
            return 'FTTH';
        }
        if ($desc === '') {
            return null;
        }

        return mb_strtoupper(mb_substr(trim((string) $servicio->plan?->tipoTecnologia?->descripcion), 0, 16));
    }

    /**
     * @return array{label: string, tono: string}|null
     */
    private function etiquetaOptica(?float $rx): ?array
    {
        if ($rx === null) {
            return null;
        }
        if ($rx >= -25) {
            return ['label' => 'Óptimo', 'tono' => 'ok'];
        }
        if ($rx >= -28) {
            return ['label' => 'Aceptable', 'tono' => 'warn'];
        }

        return ['label' => 'Baja', 'tono' => 'bad'];
    }

    public function marcarLeidos(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->input('telefono') ?: $request->input('tel'));
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono requerido'], 422);
        }

        $result = $this->whatsapp->marcarConversacionLeida($tel);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function descartarSugerenciaIa(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->input('telefono') ?: $request->input('tel'));
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono requerido'], 422);
        }

        app(\App\Services\WhatsApp\WhatsAppAgentService::class)->marcarSugerencia($tel, 'descartada');

        return response()->json(['ok' => true]);
    }

    public function regenerarSugerenciaIa(Request $request): JsonResponse
    {
        $tel = $this->normalizeTel($request->input('telefono') ?: $request->input('tel'));
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono requerido'], 422);
        }

        $guia = \App\Services\WhatsApp\WhatsAppAgentService::normalizarGuiaAsesor([
            'tema' => $request->input('tema'),
            'contexto' => $request->input('contexto'),
            'indicacion' => $request->input('indicacion') ?: $request->input('que_responder'),
        ]);

        $out = app(\App\Services\WhatsApp\WhatsAppAgentService::class)->regenerarSugerencia($tel, $guia);

        return response()->json([
            'ok' => (bool) ($out['ok'] ?? false),
            'sugerencia_ia' => $out['sugerencia'] ?? null,
            'error' => \App\Support\WaAgenteSalud::explicar($out['error'] ?? null),
            'modo' => $out['modo'] ?? null,
        ], ($out['ok'] ?? false) ? 200 : 422);
    }


    public function media(WhatsappMensaje $mensaje)
    {
        $path = $this->whatsapp->rutaMediaLocal($mensaje);
        if (! $path) {
            $mensaje = $this->whatsapp->adjuntarMediaLocal($mensaje);
            $path = $this->whatsapp->rutaMediaLocal($mensaje);
        }
        if (! $path) {
            return response('Media no disponible', 404, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }

        $absolute = \Illuminate\Support\Facades\Storage::disk('local')->path($path);
        if (! is_file($absolute) || ! is_readable($absolute)) {
            return response('Archivo multimedia no encontrado en disco.', 404, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }

        $mime = $this->whatsapp->mimeMediaLocal($mensaje, $absolute);
        if ($mensaje->tipo === 'image' && ! str_starts_with($mime, 'image/')) {
            return response('Media no disponible', 404, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }
        $ext = pathinfo($absolute, PATHINFO_EXTENSION) ?: match (true) {
            str_contains($mime, 'jpeg') || str_contains($mime, 'jpg') => 'jpg',
            str_contains($mime, 'png') => 'png',
            str_contains($mime, 'webp') => 'webp',
            str_contains($mime, 'gif') => 'gif',
            str_contains($mime, 'pdf') => 'pdf',
            str_contains($mime, 'mp4') => 'mp4',
            str_contains($mime, 'ogg') => 'ogg',
            default => 'bin',
        };
        $filename = 'wa-'.$mensaje->id.'.'.$ext;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        return response()->file($absolute, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function contactos(Request $request): View
    {
        $q = WhatsappContacto::query()
            ->with('cliente:cliente_id,nombre,apellido,cedula')
            ->orderByDesc('ultimo_visto_at');

        if ($buscar = trim((string) $request->get('buscar', ''))) {
            $q->where(function ($inner) use ($buscar) {
                $inner->where('telefono', 'like', '%'.$buscar.'%')
                    ->orWhere('nombre', 'like', '%'.$buscar.'%');
                if (ctype_digit($buscar)) {
                    $inner->orWhere('cliente_id', (int) $buscar);
                }
            });
        }

        return view('whatsapp.contactos', [
            'contactos' => $q->paginate(30)->withQueryString(),
        ]);
    }

    public function enviarForm(Request $request): View
    {
        $plantillas = $this->whatsapp->listTemplates();
        $aprobadas = array_values(array_filter(
            $plantillas,
            static fn (array $t) => strtoupper($t['status'] ?? '') === 'APPROVED'
        ));
        $pendientes = array_values(array_filter(
            $plantillas,
            static fn (array $t) => strtoupper($t['status'] ?? '') !== 'APPROVED'
        ));

        return view('whatsapp.enviar', [
            'plantillasMeta' => $plantillas,
            'plantillasAprobadas' => $aprobadas,
            'plantillasPendientes' => $pendientes,
            'defaultLang' => (string) config('whatsapp.default_template_language', 'es'),
            'configured' => $this->whatsapp->isConfigured(),
            'telefonoPrefill' => $telefonoPrefill = (string) $request->get('telefono', ''),
            'plantillaPrefill' => $plantillaPrefill = (string) $request->get('plantilla', ''),
            'paramsPrefill' => $this->paramsPrefillPlantilla($telefonoPrefill, $plantillaPrefill, (string) $request->get('params', '')),
            'nombreSugerido' => $telefonoPrefill !== '' ? $this->whatsapp->nombreVisibleParaPlantilla($telefonoPrefill) : '',
        ]);
    }

    public function enviar(Request $request)
    {
        $wantsJson = $request->expectsJson() || $request->ajax();

        if (! $this->whatsapp->isConfigured()) {
            return $wantsJson
                ? response()->json(['ok' => false, 'error' => 'WhatsApp no está configurado.'], 422)
                : back()->withInput()->with('error', 'WhatsApp no está configurado.');
        }

        $validated = $request->validate([
            'telefono' => ['required', 'string', 'max:40'],
            'modo' => ['required', 'in:texto,plantilla'],
            'texto' => ['nullable', 'string', 'max:4000'],
            'plantilla' => ['nullable', 'string', 'max:120'],
            'lang' => ['nullable', 'string', 'max:10'],
            'params' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $mensaje = $this->dispatchEnvio($validated);
        } catch (\InvalidArgumentException $e) {
            return $wantsJson
                ? response()->json(['ok' => false, 'error' => $e->getMessage()], 422)
                : back()->withInput()->with('error', $e->getMessage());
        }

        if ($mensaje->estado === WhatsappMensaje::ESTADO_FALLIDO) {
            $msg = 'Falló el envío: '.($mensaje->error_message ?: 'error Meta');

            return $wantsJson
                ? response()->json([
                    'ok' => false,
                    'error' => $msg,
                    'mensaje' => $this->serializeMensaje($mensaje),
                ], 422)
                : redirect()->route('whatsapp.mensajes', ['tel' => $mensaje->telefono])->with('error', $msg);
        }

        if (($validated['modo'] ?? '') === 'texto') {
            app(\App\Services\WhatsApp\WhatsAppAgentService::class)
                ->marcarSugerencia(
                    $mensaje->telefono,
                    'usada',
                    (string) ($validated['texto'] ?? $mensaje->cuerpo ?? ''),
                );
        }

        return $wantsJson
            ? response()->json(['ok' => true, 'mensaje' => $this->serializeMensaje($mensaje)])
            : redirect()
                ->route('whatsapp.mensajes', ['tel' => $mensaje->telefono])
                ->with('success', 'Mensaje #'.$mensaje->id.' enviado (estado: '.$mensaje->estado.').');
    }

    /**
     * Enviar imagen / PDF / video / audio (multipart) dentro de ventana 24 h.
     */
    public function enviarAdjunto(Request $request)
    {
        if (! $this->whatsapp->isConfigured()) {
            return response()->json(['ok' => false, 'error' => 'WhatsApp no está configurado.'], 422);
        }

        $validated = $request->validate([
            'telefono' => ['required', 'string', 'max:40'],
            'caption' => ['nullable', 'string', 'max:1024'],
            'archivo' => [
                'required',
                'file',
                'max:20480', // 20 MB
                'mimes:jpg,jpeg,png,pdf,mp4,3gp,aac,mp3,amr,ogg,opus,doc,docx,xls,xlsx,txt',
            ],
        ]);

        $mensaje = $this->whatsapp->sendUploadedMedia(
            $validated['telefono'],
            $request->file('archivo'),
            $validated['caption'] ?? null,
            $this->metaManual()
        );

        if ($mensaje->estado === WhatsappMensaje::ESTADO_FALLIDO) {
            return response()->json([
                'ok' => false,
                'error' => 'Falló el envío: '.($mensaje->error_message ?: 'error Meta'),
                'mensaje' => $this->serializeMensaje($mensaje),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'mensaje' => $this->serializeMensaje($mensaje),
        ]);
    }

    /**
     * Nota interna para el equipo. Queda en el hilo y no se envía a WhatsApp.
     */
    public function guardarNota(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'telefono' => ['required', 'string', 'max:40'],
            'texto' => ['required', 'string', 'max:1000'],
        ]);

        $tel = $this->normalizeTel($validated['telefono']);
        $texto = trim($validated['texto']);
        if (! $tel) {
            return response()->json(['ok' => false, 'error' => 'Teléfono inválido.'], 422);
        }
        if ($texto === '') {
            return response()->json(['ok' => false, 'error' => 'Escribí la nota.'], 422);
        }

        $previo = WhatsappMensaje::query()->where('telefono', $tel)->latest('id')->first();
        $clienteId = $previo?->cliente_id;
        if (! $clienteId) {
            $cliente = $this->whatsapp->findClienteByPhone($tel);
            $clienteId = $cliente?->cliente_id;
        }

        $mensaje = WhatsappMensaje::query()->create([
            'direccion' => WhatsappMensaje::DIRECCION_SALIDA,
            'telefono' => $tel,
            'tipo' => WhatsappMensaje::TIPO_NOTA,
            'cuerpo' => $texto,
            'estado' => WhatsappMensaje::ESTADO_NOTA,
            'cliente_id' => $clienteId ?: null,
            'usuario_id' => auth()->id() ? (int) auth()->id() : null,
            'contexto_tipo' => WhatsappMensaje::CONTEXTO_NOTA_EQUIPO,
            'payload' => ['nota_equipo' => true],
        ]);
        $mensaje->load('usuario:usuario_id,name');

        return response()->json([
            'ok' => true,
            'mensaje' => $this->serializeMensaje($mensaje),
        ]);
    }

    public function reintentar(Request $request, WhatsappMensaje $mensaje)
    {
        $wantsJson = $request->expectsJson() || $request->ajax();

        try {
            $nuevo = $this->whatsapp->reintentar($mensaje);
        } catch (\InvalidArgumentException $e) {
            return $wantsJson
                ? response()->json(['ok' => false, 'error' => $e->getMessage()], 422)
                : redirect()->route('whatsapp.mensajes', ['tel' => $mensaje->telefono])->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            $msg = 'No se pudo reintentar: '.$e->getMessage();

            return $wantsJson
                ? response()->json(['ok' => false, 'error' => $msg], 500)
                : redirect()->route('whatsapp.mensajes', ['tel' => $mensaje->telefono])->with('error', $msg);
        }

        if ($nuevo->estado === WhatsappMensaje::ESTADO_FALLIDO) {
            $msg = 'Reintento #'.$nuevo->id.' falló: '.($nuevo->error_message ?: 'error Meta');

            return $wantsJson
                ? response()->json(['ok' => false, 'error' => $msg, 'mensaje' => $this->serializeMensaje($nuevo)], 422)
                : redirect()->route('whatsapp.mensajes', ['tel' => $nuevo->telefono])->with('error', $msg);
        }

        return $wantsJson
            ? response()->json(['ok' => true, 'mensaje' => $this->serializeMensaje($nuevo)])
            : redirect()
                ->route('whatsapp.mensajes', ['tel' => $nuevo->telefono])
                ->with('success', 'Reenviado (#'.$mensaje->id.' → #'.$nuevo->id.'), estado: '.$nuevo->estado.'.');
    }

    /**
     * @param  array{telefono:string,modo:string,texto?:string|null,plantilla?:string|null,lang?:string|null,params?:string|null}  $validated
     */
    private function dispatchEnvio(array $validated): WhatsappMensaje
    {
        if ($validated['modo'] === 'texto') {
            if (! filled($validated['texto'] ?? null)) {
                throw new \InvalidArgumentException('Escribí el mensaje de texto.');
            }

            return $this->whatsapp->sendText(
                $validated['telefono'],
                (string) $validated['texto'],
                $this->metaManual()
            );
        }

        if (! filled($validated['plantilla'] ?? null)) {
            throw new \InvalidArgumentException('Indicá el nombre de la plantilla.');
        }

        $tplName = (string) $validated['plantilla'];
        $tplLangPreferido = $validated['lang'] ?: (string) config('whatsapp.default_template_language', 'es');
        $tplLang = $this->whatsapp->resolverIdiomaPlantilla($tplName, $tplLangPreferido) ?: $tplLangPreferido;
        $aprobada = collect($this->whatsapp->listApprovedTemplates())->first(function (array $t) use ($tplName, $tplLang) {
            return ($t['name'] ?? '') === $tplName
                && (
                    empty($t['language'])
                    || strtolower((string) $t['language']) === strtolower($tplLang)
                    || str_starts_with(strtolower((string) $t['language']), strtolower($tplLang))
                    || str_starts_with(strtolower($tplLang), strtolower((string) $t['language']))
                );
        });

        if (! $aprobada) {
            throw new \InvalidArgumentException(
                "La plantilla «{$tplName}» ({$tplLang}) no está APPROVED en Meta. Mientras esté PENDING no se puede enviar fuera de ventana 24h."
            );
        }

        $paramsRaw = trim((string) ($validated['params'] ?? ''));
        $params = $paramsRaw === ''
            ? []
            : array_map(
                static fn (string $p) => ['type' => 'text', 'text' => trim($p)],
                preg_split('/\r\n|\r|\n/', $paramsRaw) ?: []
            );
        $params = array_values(array_filter($params, static fn ($p) => ($p['text'] ?? '') !== ''));

        return $this->whatsapp->sendTemplate(
            $validated['telefono'],
            $tplName,
            (string) ($aprobada['language'] ?? $tplLang),
            $params,
            $this->metaManual()
        );
    }

    private function paramsPrefillPlantilla(string $telefono, string $plantilla, string $params): string
    {
        if (trim($params) !== '' || $plantilla !== \App\Services\WhatsApp\PlantillaPedidoPendiente::nombre() || $telefono === '') {
            return $params;
        }

        return $this->whatsapp->nombreVisibleParaPlantilla($telefono);
    }

    private function metaManual(): array
    {
        $id = auth()->id();

        return array_filter([
            'contexto_tipo' => 'manual_panel',
            'usuario_id' => $id ? (int) $id : null,
        ], static fn ($v) => $v !== null && $v !== '');
    }

    private function normalizeTel(mixed $tel): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $tel) ?: null;
        if (! $digits) {
            return null;
        }

        return $this->whatsapp->normalizePhone($digits) ?? $digits;
    }

    /**
     * @return array{items: Collection<int, array<string, mixed>>, total: int, has_more: bool}
     */
    private function buildConversaciones(string $buscar = '', ?int $asuntoId = null, int $limit = 100, int $offset = 0): array
    {
        $conversacionesQuery = WhatsappMensaje::query()
            ->excluirSandboxN8n()
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->selectRaw("telefono, MAX(id) as ultimo_id, COUNT(*) as total, SUM(CASE WHEN direccion = 'salida' AND estado = 'fallido' THEN 1 ELSE 0 END) as fallidos, SUM(CASE WHEN direccion = 'entrada' AND estado != 'leido' THEN 1 ELSE 0 END) as sin_leer")
            ->groupBy('telefono');

        if ($buscar !== '') {
            $conversacionesQuery->where(function ($inner) use ($buscar) {
                $inner->where('telefono', 'like', '%'.$buscar.'%')
                    ->orWhere('cuerpo', 'like', '%'.$buscar.'%')
                    ->orWhere('contacto_nombre', 'like', '%'.$buscar.'%');
                if (ctype_digit($buscar)) {
                    $inner->orWhere('cliente_id', (int) $buscar);
                }
            });
        }

        if ($asuntoId !== null) {
            if ($asuntoId === 0) {
                // Sin asunto
                $telsSin = WhatsappContacto::query()
                    ->whereNull('whatsapp_asunto_id')
                    ->pluck('telefono')
                    ->all();
                $telsConMensajeSinContacto = WhatsappMensaje::query()
                    ->whereNotIn('telefono', WhatsappContacto::query()->select('telefono'))
                    ->distinct()
                    ->pluck('telefono')
                    ->all();
                $conversacionesQuery->whereIn('telefono', array_values(array_unique(array_merge($telsSin, $telsConMensajeSinContacto))));
            } else {
                $tels = WhatsappContacto::query()
                    ->where('whatsapp_asunto_id', $asuntoId)
                    ->pluck('telefono')
                    ->all();
                $conversacionesQuery->whereIn('telefono', $tels === [] ? ['__none__'] : $tels);
            }
        }

        // limit+1 para saber si hay más, sin COUNT caro sobre GROUP BY
        $agg = (clone $conversacionesQuery)
            ->orderByDesc('ultimo_id')
            ->offset($offset)
            ->limit($limit + 1)
            ->get();

        $hasMore = $agg->count() > $limit;
        if ($hasMore) {
            $agg = $agg->take($limit)->values();
        }

        $ultimosIds = $agg->pluck('ultimo_id')->all();
        $ultimosMsgs = $ultimosIds === []
            ? collect()
            : WhatsappMensaje::query()->whereIn('id', $ultimosIds)->get()->keyBy('id');

        $telefonos = $agg->pluck('telefono')->all();
        $contactos = $telefonos === []
            ? collect()
            : WhatsappContacto::query()
                ->with(['cliente:cliente_id,nombre,apellido', 'asunto:id,nombre,color', 'encargado:usuario_id,name'])
                ->whereIn('telefono', $telefonos)
                ->get()
                ->keyBy('telefono');

        // cliente_id desde contacto o último mensaje (sin N+1 findClienteByPhone)
        $clienteIdPorTel = [];
        foreach ($agg as $row) {
            $cid = $contactos->get($row->telefono)?->cliente_id
                ?: $ultimosMsgs->get($row->ultimo_id)?->cliente_id;
            if ($cid) {
                $clienteIdPorTel[$row->telefono] = (int) $cid;
            }
        }

        $clasificaciones = $this->clasificarTelefonosRapido($telefonos, $clienteIdPorTel);

        $items = $agg->map(function ($row) use ($ultimosMsgs, $contactos, $clasificaciones) {
            $ultimo = $ultimosMsgs->get($row->ultimo_id);
            $contacto = $contactos->get($row->telefono);
            $nombreCrm = $contacto?->cliente
                ? trim(($contacto->cliente->nombre ?? '').' '.($contacto->cliente->apellido ?? ''))
                : '';
            $nombreGuardado = trim((string) ($contacto?->nombre ?? ''));
            $nombre = $nombreCrm !== '' ? $nombreCrm : ($nombreGuardado !== '' ? $nombreGuardado : null);
            $clasif = $clasificaciones->get($row->telefono, [
                'tipo' => null,
                'label' => null,
                'color' => null,
            ]);

            return [
                'telefono' => $row->telefono,
                'total' => (int) $row->total,
                'fallidos' => (int) ($row->fallidos ?? 0),
                'sin_leer' => (int) ($row->sin_leer ?? 0),
                'nombre' => $nombre,
                'cliente_id' => $contacto?->cliente_id ?: $ultimo?->cliente_id,
                'cliente_nombre' => $contacto?->cliente
                    ? trim(($contacto->cliente->nombre ?? '').' '.($contacto->cliente->apellido ?? ''))
                    : null,
                'asunto' => $contacto?->asunto
                    ? [
                        'id' => $contacto->asunto->id,
                        'nombre' => $contacto->asunto->nombre,
                        'color' => $contacto->asunto->color,
                    ]
                    : null,
                'clasificacion' => $clasif['tipo'],
                'clasificacion_label' => $clasif['label'],
                'clasificacion_color' => $clasif['color'],
                'encargado' => app(\App\Services\WhatsApp\WhatsappEncargoService::class)
                    ->payload($contacto, (int) auth()->id()),
                'ultimo_id' => $ultimo?->id,
                'ultimo_cuerpo' => $ultimo
                    ? ($ultimo->esNotaEquipo()
                        ? 'Nota: '.$this->whatsapp->cuerpoVisibleMensaje($ultimo)
                        : $this->whatsapp->cuerpoVisibleMensaje($ultimo))
                    : null,
                'ultimo_direccion' => $ultimo?->direccion,
                'ultimo_estado' => $ultimo?->estado,
                'ultimo_at' => $ultimo?->created_at?->toIso8601String(),
                'ultimo_at_label' => $ultimo?->created_at?->format('d/m H:i'),
            ];
        });

        $loaded = $offset + $items->count();

        return [
            'items' => $items,
            'total' => $hasMore ? $loaded + 1 : $loaded, // mínimo conocido
            'has_more' => $hasMore,
        ];
    }

    /**
     * Pedido de instalación todavía abierto del cliente de este número.
     *
     * @return array{id:int,label:string,descripcion:string,url:string}|null
     */
    private function pedidoAsociadoAlNumero(?string $tel, ?int $clienteId): ?array
    {
        $user = auth()->user();
        if (! $user || ! $user->tienePermiso('pedidos.editar')) {
            return null;
        }

        if (! $clienteId && $tel) {
            $cliente = $this->whatsapp->findClienteByPhone($tel);
            $clienteId = $cliente ? (int) $cliente->cliente_id : null;
        }
        if (! $clienteId) {
            return null;
        }

        $pedidos = Pedido::query()
            ->where('cliente_id', $clienteId)
            ->where('estado_instalado', false)
            ->orderByDesc('pedido_id')
            ->get(['pedido_id', 'espera_ampliacion_red']);
        $pedido = $pedidos->first();
        if (! $pedido) {
            return null;
        }

        $detalle = 'Ver solo el pedido #'.$pedido->pedido_id.' en la lista.';
        if ($pedido->espera_ampliacion_red) {
            $detalle .= ' En espera de red.';
        }
        if ($pedidos->count() > 1) {
            $detalle .= ' Hay '.$pedidos->count().' pendientes; este es el más reciente.';
        }

        return [
            'id' => (int) $pedido->pedido_id,
            'label' => 'Pedido asociado',
            'descripcion' => $detalle,
            'url' => route('pedidos.index', ['pedido' => $pedido->pedido_id, 'vista' => 'lista']),
        ];
    }

    /**
     * Ticket todavía abierto del cliente de este número, para retomar el chat con plantilla.
     *
     * @return array{id:int,asunto:string,label:string}|null
     */
    private function ticketAbiertoDelNumero(?string $tel, ?int $clienteId): ?array
    {
        if (! $clienteId && $tel) {
            $cliente = $this->whatsapp->findClienteByPhone($tel);
            $clienteId = $cliente ? (int) $cliente->cliente_id : null;
        }

        $query = Ticket::query()
            ->with('ticketAsunto:id,nombre')
            ->whereNotIn('estado', Ticket::estadosStaffCerrados());

        if ($clienteId) {
            $query->where('cliente_id', $clienteId);
        } elseif ($tel) {
            $ticketId = WhatsappMensaje::query()
                ->where('telefono', $tel)
                ->whereNotNull('ticket_id')
                ->latest('id')
                ->value('ticket_id');
            if (! $ticketId) {
                return null;
            }
            $query->whereKey($ticketId);
        } else {
            return null;
        }

        $ticket = $query->orderByDesc('id')->first(['id', 'ticket_asunto_id', 'estado']);
        if (! $ticket) {
            return null;
        }

        $asunto = trim((string) ($ticket->ticketAsunto?->nombre ?? ''));
        $asunto = trim((string) preg_replace('/\s+/u', ' ', $asunto));
        if ($asunto === '') {
            $asunto = 'soporte';
        }

        return [
            'id' => (int) $ticket->id,
            'asunto' => mb_substr($asunto, 0, 80),
            'label' => 'Ticket #'.$ticket->id,
        ];
    }

    /**
     * Clasificación rápida para lista (sin findClienteByPhone N+1).
     *
     * @param  list<string>  $telefonos
     * @param  array<string, int>  $clienteIdPorTel
     * @return Collection<string, array{tipo:?string,label:?string,color:?string}>
     */
    private function clasificarTelefonosRapido(array $telefonos, array $clienteIdPorTel): Collection
    {
        $out = collect();
        foreach ($telefonos as $tel) {
            $out[$tel] = ['tipo' => null, 'label' => null, 'color' => null];
        }
        if ($telefonos === []) {
            return $out;
        }

        $staffSet = $this->telefonosStaffNormalizados();
        $clienteIds = array_values(array_unique(array_filter($clienteIdPorTel)));
        $conPedidoPendiente = $clienteIds === []
            ? []
            : Pedido::query()
                ->whereIn('cliente_id', $clienteIds)
                ->where('estado_instalado', false)
                ->pluck('cliente_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();
        $pedidoSet = array_fill_keys($conPedidoPendiente, true);

        foreach ($telefonos as $tel) {
            $norm = $this->normalizeTel($tel) ?: $tel;
            if (isset($staffSet[$norm]) || isset($staffSet[$tel])) {
                $out[$tel] = ['tipo' => 'staff', 'label' => 'Staff', 'color' => '#3b82f6'];
                continue;
            }
            $clienteId = $clienteIdPorTel[$tel] ?? null;
            if ($clienteId && isset($pedidoSet[$clienteId])) {
                $out[$tel] = ['tipo' => 'pedido', 'label' => 'Pedido pendiente', 'color' => '#f59e0b'];
                continue;
            }
            if ($clienteId) {
                $out[$tel] = ['tipo' => 'cliente', 'label' => 'Cliente', 'color' => '#10b981'];
            }
        }

        return $out;
    }

    /**
     * Clasifica teléfonos: staff > pedido (pendiente) > cliente.
     * Usado en hilo (pocos números); lista usa clasificarTelefonosRapido.
     *
     * @param  list<string|null>  $telefonos
     * @return Collection<string, array{tipo:?string,label:?string,color:?string}>
     */
    private function clasificarTelefonos(array $telefonos): Collection
    {
        $telefonosRaw = array_values(array_unique(array_filter($telefonos)));
        $clienteIdPorTel = [];
        foreach ($telefonosRaw as $tel) {
            $cliente = $this->whatsapp->findClienteByPhone($tel);
            if ($cliente) {
                $clienteIdPorTel[$tel] = (int) $cliente->cliente_id;
            }
        }
        $contactos = $telefonosRaw === []
            ? collect()
            : WhatsappContacto::query()
                ->whereIn('telefono', $telefonosRaw)
                ->whereNotNull('cliente_id')
                ->pluck('cliente_id', 'telefono');
        foreach ($contactos as $tel => $clienteId) {
            $clienteIdPorTel[$tel] = (int) $clienteId;
        }

        return $this->clasificarTelefonosRapido($telefonosRaw, $clienteIdPorTel);
    }

    /**
     * @return array<string, true> telefono normalizado => true
     */
    private function telefonosStaffNormalizados(): array
    {
        $set = [];

        $users = User::query()
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->get(['usuario_id', 'telefono']);

        foreach ($users as $user) {
            $n = $this->normalizeTel($user->telefono);
            if ($n) {
                $set[$n] = true;
            }
        }

        $map = (string) config('whatsapp.staff_phones', '');
        if ($map !== '') {
            foreach (explode(',', $map) as $pair) {
                $parts = array_map('trim', explode(':', $pair, 2));
                $phone = count($parts) === 2 ? $parts[1] : $parts[0];
                $n = $this->normalizeTel($phone);
                if ($n) {
                    $set[$n] = true;
                }
            }
        }

        return $set;
    }

    /**
     * Aplica el texto editado sobre el mensaje original y oculta las filas type=edit.
     *
     * @param  Collection<int, WhatsappMensaje>  $filas
     * @return Collection<int, WhatsappMensaje>
     */
    private function incorporarEdiciones(Collection $filas): Collection
    {
        $ediciones = $filas->filter(fn (WhatsappMensaje $m) => $m->tipo === 'edit')->sortBy('id');
        if ($ediciones->isEmpty()) {
            return $filas->values();
        }

        $actualizados = [];
        foreach ($ediciones as $edit) {
            $payload = is_array($edit->payload) ? $edit->payload : [];
            $original = $this->whatsapp->aplicarEdicion($payload);
            if (! $original) {
                continue;
            }
            $actualizados[$original->id] = $original;
        }

        $visibles = $filas
            ->reject(fn (WhatsappMensaje $m) => $m->tipo === 'edit')
            ->map(fn (WhatsappMensaje $m) => $actualizados[$m->id] ?? $m);

        foreach ($actualizados as $id => $mensaje) {
            if (! $visibles->contains(fn (WhatsappMensaje $m) => (int) $m->id === (int) $id)) {
                $visibles->push($mensaje);
            }
        }

        return $visibles->sortBy('id')->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMensaje(WhatsappMensaje $m): array
    {
        $fallo = $m->esFallido() ? $m->detalleFallo() : null;
        $esMedia = in_array($m->tipo, ['audio', 'image', 'video', 'document', 'sticker'], true);
        $mediaReady = filled(data_get($m->payload, '_local.path'))
            && \Illuminate\Support\Facades\Storage::disk('local')->exists((string) data_get($m->payload, '_local.path'));
        $tieneMediaId = $esMedia && filled(data_get($m->payload, $m->tipo.'.id'));
        $ubicacion = $this->datosUbicacion($m);

        return [
            'id' => $m->id,
            'direccion' => $m->direccion,
            'telefono' => $m->telefono,
            'contacto_nombre' => $m->contacto_nombre,
            'tipo' => $m->tipo,
            'cuerpo' => $this->whatsapp->cuerpoVisibleMensaje($m),
            'template_name' => $m->template_name,
            'template_language' => $m->template_language,
            'estado' => $m->estado,
            'error_code' => $m->error_code,
            'error_message' => $m->error_message,
            'contexto_tipo' => $m->contexto_tipo,
            'wamid' => $m->wamid,
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
            'hora' => $m->created_at?->format('H:i'),
            'autor' => $m->esSalida()
                ? (trim((string) ($m->usuario?->name ?? '')) ?: null)
                : null,
            'dia' => $m->created_at?->format('Y-m-d'),
            'dia_label' => $m->created_at?->translatedFormat('d M Y'),
            'fallo' => $fallo,
            // Relativa al host actual (el chat carga el binario por axios/blob con sesión).
            'media_url' => ($mediaReady || $tieneMediaId)
                ? route('whatsapp.media', $m, absolute: false).'?v='.(data_get($m->payload, '_local.size') ?: $m->updated_at?->timestamp ?: $m->id)
                : null,
            'media_mime' => data_get($m->payload, '_local.mime'),
            'media_voice' => (bool) data_get($m->payload, '_local.voice', data_get($m->payload, 'audio.voice', false)),
            'media_ready' => $mediaReady,
            'maps_url' => $ubicacion['url'] ?? null,
            'maps_lat' => $ubicacion['lat'] ?? null,
            'maps_lng' => $ubicacion['lng'] ?? null,
            'maps_nombre' => $ubicacion['nombre'] ?? null,
            'maps_direccion' => $ubicacion['direccion'] ?? null,
        ];
    }

    /**
     * @return array{lat:?float,lng:?float,nombre:?string,direccion:?string,url:?string}
     */
    private function datosUbicacion(WhatsappMensaje $m): array
    {
        $empty = ['lat' => null, 'lng' => null, 'nombre' => null, 'direccion' => null, 'url' => null];

        $lat = data_get($m->payload, 'location.latitude');
        $lng = data_get($m->payload, 'location.longitude');
        $nombre = trim((string) data_get($m->payload, 'location.name', '')) ?: null;
        $direccion = trim((string) data_get($m->payload, 'location.address', '')) ?: null;
        $urlMeta = trim((string) data_get($m->payload, 'location.url', '')) ?: null;

        // Mensajes viejos: cuerpo "lat,lng" o "lat, lng"
        if (($lat === null || $lng === null) && is_string($m->cuerpo) && preg_match(
            '/(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/',
            $m->cuerpo,
            $match
        )) {
            $lat = $match[1];
            $lng = $match[2];
        }

        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return $empty;
        }

        $latF = (float) $lat;
        $lngF = (float) $lng;
        if ($latF < -90 || $latF > 90 || $lngF < -180 || $lngF > 180) {
            return $empty;
        }

        $url = $urlMeta;
        if (! $url || ! str_starts_with($url, 'http')) {
            $url = 'https://www.google.com/maps?q='.rawurlencode($latF.','.$lngF);
        }

        return [
            'lat' => $latF,
            'lng' => $lngF,
            'nombre' => $nombre,
            'direccion' => $direccion,
            'url' => $url,
        ];
    }
}
