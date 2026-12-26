<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\FacturaInterna;
use App\Models\Servicio;
use App\Models\User;
use App\Services\FacturacionService;
use App\Support\CobrosMesVentana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CobroController extends Controller
{
    public function __construct(
        protected FacturacionService $facturacionService
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $esAdmin = $user && $user->rol && strtolower($user->rol->descripcion) === 'administrador';

        $query = Cobro::with(['cliente', 'facturaInternas', 'usuario'])
            ->orderBy('id', 'desc');
        $this->applyCobrosListFilters($request, $query, $user, $esAdmin);

        $totalFiltrado = $request->filled('mes_ciclo') && preg_match('/^\d{4}-\d{2}$/', (string) $request->mes_ciclo)
            ? CobrosMesVentana::sumCobradoAtribuido(clone $query, \Carbon\Carbon::parse($request->mes_ciclo.'-01'))
            : (float) (clone $query)->sum('monto');

        $cobros = $query->paginate(20)->withQueryString();
        $clientes = Cliente::orderBy('nombre')->get(['cliente_id', 'nombre', 'apellido']);

        $usuariosConCobros = $esAdmin
            ? User::whereIn('usuario_id', Cobro::select('usuario_id')->distinct()->pluck('usuario_id'))
                ->orderBy('name')
                ->get(['usuario_id', 'name'])
            : collect();

        $hoy = now()->toDateString();

        $mesReferenciaCobros = now()->startOfMonth();
        $cobrosMesVentanaQuery = ['mes_ciclo' => $mesReferenciaCobros->format('Y-m')];

        $statsQuery = Cobro::query();
        $this->applyCobrosListFilters($request, $statsQuery, $user, $esAdmin);
        $cobrosHoy = (float) (clone $statsQuery)->whereDate('fecha_pago', $hoy)->sum('monto');

        // Mismo criterio que el enlace del cartel, el total verde y el dashboard.
        $mesQuery = Cobro::query();
        $this->applyCobrosDimensionFilters($request, $mesQuery, $user, $esAdmin);
        CobrosMesVentana::aplicarFiltroCobradoDelMes($mesQuery, $mesReferenciaCobros);
        $cobrosMes = CobrosMesVentana::sumCobradoAtribuido($mesQuery, $mesReferenciaCobros);

        $pendienteMes = CobrosMesVentana::totalesPendientePorVencimiento($mesReferenciaCobros);
        $pendienteTotal = CobrosMesVentana::totalesPendientePorVencimiento();
        $totalPendienteMes = $pendienteMes['vencidas'];
        $totalPendienteMesPorVencer = $pendienteMes['por_vencer'];
        $totalPendiente = $pendienteTotal['vencidas'];
        $totalPendientePorVencer = $pendienteTotal['por_vencer'];

        $formasPago = Cobro::formasPago();

        return view('cobros.index', compact(
            'cobros',
            'clientes',
            'totalFiltrado',
            'cobrosHoy',
            'cobrosMes',
            'cobrosMesVentanaQuery',
            'totalPendienteMes',
            'totalPendienteMesPorVencer',
            'totalPendiente',
            'totalPendientePorVencer',
            'esAdmin',
            'usuariosConCobros',
            'formasPago'
        ));
    }

    /**
     * Lista de servicios para cobros: la vista abre al instante; los datos se consultan por AJAX.
     */
    public function servicios()
    {
        return view('cobros.servicios', [
            'urlDatos' => route('cobros.servicios.datos'),
            'urlCobrosIndex' => route('cobros.index'),
            'urlEditServicioBase' => url('servicios').'/__servicio_id__/edit',
            'urlCrearCobroBase' => route('cobros.create').'?cliente_id=__cliente_id__',
            'canCrearCobro' => auth()->user()?->tienePermiso('cobros.crear') ?? false,
        ]);
    }

    /**
     * Clientes/servicios y saldos pendientes para la búsqueda de cobros.
     */
    public function serviciosDatos()
    {
        // La consulta es pesada: persistir last_activity ya y no dejar la sesión
        // abierta durante todo el armado del listado (otras pestañas / notificaciones).
        if (session()->isStarted()) {
            session()->save();
        }

        $saldoExpr = FacturaInterna::sqlSaldoPendienteExpr();
        $pendientesPorCliente = DB::query()
            ->fromSub(function ($q) use ($saldoExpr) {
                $q->from('factura_internas')
                    ->where('estado', '!=', 'anulada')
                    ->whereRaw(FacturaInterna::sqlDeudaVisibleParaCliente())
                    ->select('cliente_id')
                    ->selectRaw($saldoExpr.' as saldo');
            }, 'fi_saldo')
            ->where('saldo', '>', 0)
            ->select('cliente_id')
            ->selectRaw('COUNT(*) as cantidad')
            ->selectRaw('ROUND(SUM(saldo), 2) as monto')
            ->groupBy('cliente_id')
            ->get()
            ->keyBy('cliente_id');

        $servicios = Servicio::query()
            ->with([
                'cliente:cliente_id,cedula,nombre,apellido,direccion',
                'plan:plan_id,nombre,precio',
            ])
            ->whereHas('cliente')
            ->orderByDesc('servicio_id')
            ->get(['servicio_id', 'cliente_id', 'plan_id', 'alias'])
            ->map(function (Servicio $s) use ($pendientesPorCliente) {
                $pend = $pendientesPorCliente->get($s->cliente_id);

                return [
                    'servicio_id' => $s->servicio_id,
                    'cliente' => $s->cliente ? [
                        'cliente_id' => $s->cliente->cliente_id,
                        'cedula' => $s->cliente->cedula,
                        'nombre' => $s->cliente->nombre,
                        'apellido' => $s->cliente->apellido,
                        'direccion' => $s->cliente->direccion,
                    ] : null,
                    'plan' => $s->plan ? [
                        'nombre' => $s->plan->nombre,
                        'precio' => $s->precioVisibleGuaranies(),
                    ] : null,
                    'alias' => $s->aliasNormalizado(),
                    'facturas_pendientes' => [
                        'cantidad' => (int) ($pend->cantidad ?? 0),
                        'monto' => (float) ($pend->monto ?? 0),
                    ],
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'servicios' => $servicios,
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
    }

    public function create(Request $request)
    {
        $clienteId = $request->get('cliente_id');
        $facturaInternaId = $request->integer('factura_interna_id') ?: null;

        if (! $clienteId && $facturaInternaId) {
            $clienteId = FacturaInterna::where('id', $facturaInternaId)->value('cliente_id');
        }

        $cliente = $clienteId ? Cliente::find($clienteId) : null;
        $idsPreseleccionados = old('factura_interna_ids');
        if (! is_array($idsPreseleccionados)) {
            $idsPreseleccionados = $facturaInternaId ? [$facturaInternaId] : [];
        }
        $idsPreseleccionados = array_values(array_filter(array_map('intval', $idsPreseleccionados)));

        $facturasPendientes = $cliente
            ? $this->facturasPendientesDeCliente($cliente)
            : collect();
        $sugerido = $cliente && $facturasPendientes->isEmpty()
            ? $this->montoSugeridoSinFactura($cliente)
            : ['plan' => 0.0, 'tv' => 0.0, 'total' => 0.0];
        $conceptoSugerido = $cliente && $facturasPendientes->isEmpty()
            ? $this->conceptoSugeridoSinFactura($cliente)
            : '';

        return view('cobros.create', [
            'cliente' => $cliente,
            'facturaInternaId' => $facturaInternaId,
            'facturaInternaIdsPreseleccionados' => $idsPreseleccionados,
            'facturasPendientes' => $facturasPendientes,
            'montoPlan' => $sugerido['total'],
            'montoTv' => $sugerido['tv'],
            'conceptoSugerido' => $conceptoSugerido,
            'formasPago' => Cobro::formasPago(),
        ]);
    }

    public function facturasPendientes(Cliente $cliente)
    {
        $facturas = $this->facturasPendientesDeCliente($cliente);

        return response()->json([
            'success' => true,
            'facturas' => $facturas,
            'monto_sugerido' => round((float) $facturas->sum('saldo_pendiente'), 2),
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{id: int, periodo_desde: ?string, periodo_hasta: ?string, saldo_pendiente: float, alias: string, concepto: string}>
     */
    private function facturasPendientesDeCliente(Cliente $cliente)
    {
        $saldoExpr = FacturaInterna::sqlSaldoPendienteExpr();

        $query = FacturaInterna::query()
            ->where('cliente_id', $cliente->cliente_id)
            ->where('estado', '!=', 'anulada')
            ->whereRaw($saldoExpr.' > 0');
        FacturaInterna::aplicarDeudaVisibleParaCliente($query);

        return $query
            ->with('detalles.servicio')
            ->select('factura_internas.*')
            ->selectRaw($saldoExpr.' as saldo_pendiente_sql')
            ->orderBy('periodo_desde')
            ->orderBy('id')
            ->get()
            ->map(function (FacturaInterna $f) {
                return [
                    'id' => $f->id,
                    'periodo_desde' => $f->periodo_desde?->format('d/m/Y'),
                    'periodo_hasta' => $f->periodo_hasta?->format('d/m/Y'),
                    'saldo_pendiente' => round((float) ($f->saldo_pendiente_sql ?? $f->saldo_pendiente), 2),
                    'alias' => $f->aliasesServicioTexto(),
                    'concepto' => \Illuminate\Support\Str::limit($f->conceptoConAlias(), 500, ''),
                ];
            })
            ->values();
    }

    /**
     * Monto sugerido cuando el cliente todavía no tiene factura del período.
     * Suma el plan y, si la app de TV está activa, su precio.
     *
     * @return array{plan: float, tv: float, total: float}
     */
    private function montoSugeridoSinFactura(Cliente $cliente): array
    {
        $plan = 0.0;
        $tv = 0.0;

        $servicios = $cliente->servicios()
            ->where('estado', Servicio::ESTADO_ACTIVO)
            ->with('plan:plan_id,precio')
            ->get();

        foreach ($servicios as $servicio) {
            try {
                $plan += $servicio->precioMensualFacturable()['guaranies'];
            } catch (\InvalidArgumentException) {
                $plan += (float) ($servicio->plan->precio ?? 0);
            }
            $precioApp = (float) ($servicio->precio_app ?? 0);
            if ((bool) ($servicio->app_tv ?? false) && $precioApp > 0) {
                $tv += $precioApp;
            }
        }

        return [
            'plan' => round($plan, 2),
            'tv' => round($tv, 2),
            'total' => round($plan + $tv, 2),
        ];
    }

    /**
     * Concepto del recibo cuando todavía no hay factura: nombre del plan y, si corresponde, Servicio especial.
     */
    private function conceptoSugeridoSinFactura(Cliente $cliente): string
    {
        $partes = [];
        $servicios = $cliente->servicios()
            ->where('estado', Servicio::ESTADO_ACTIVO)
            ->with('plan:plan_id,nombre')
            ->get();

        foreach ($servicios as $servicio) {
            $nombre = trim((string) ($servicio->plan->nombre ?? ''));
            if ($nombre !== '' && ! in_array($nombre, $partes, true)) {
                $partes[] = $nombre;
            }
            $precioApp = (float) ($servicio->precio_app ?? 0);
            if ((bool) ($servicio->app_tv ?? false) && $precioApp > 0 && ! in_array('Servicio especial', $partes, true)) {
                $partes[] = 'Servicio especial';
            }
        }

        return implode(' / ', $partes);
    }

    public function store(Request $request)
    {
        $ids = $request->input('factura_interna_ids', []);
        $ids = is_array($ids) ? array_filter(array_map('intval', $ids)) : [];
        $ids = array_values(array_unique($ids));

        if (count($ids) > 1) {
            return $this->storeMulticobroDesdeCreate($request, $ids);
        }

        $facturaInternaId = $ids[0] ?? $request->input('factura_interna_id');
        $request->merge(['factura_interna_id' => $facturaInternaId ?: null]);

        $validated = $request->validate([
            'cliente_id' => ['required', 'integer', 'exists:clientes,cliente_id'],
            'factura_interna_id' => ['nullable', 'integer', 'exists:factura_internas,id'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'fecha_pago' => ['required', 'date'],
            'forma_pago' => ['required', 'string', 'in:efectivo,transferencia,tarjeta,cheque,otro'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'concepto' => ['nullable', 'string', 'max:500'],
            'observaciones' => ['nullable', 'string'],
        ]);

        $cliente = Cliente::findOrFail($validated['cliente_id']);
        $monto = (float) $validated['monto'];
        $saldoAntes = null;
        $facturaOrigenId = null;

        if (! empty($validated['factura_interna_id'])) {
            $factura = FacturaInterna::find($validated['factura_interna_id']);
            if ($factura) {
                $saldoAntes = $factura->saldo_pendiente;
                $facturaOrigenId = $factura->id;
            }
        }

        $cobro = $this->facturacionService->registrarCobro($validated, $request->user()?->usuario_id);

        $registroSaldoAFavor = false;
        if ($saldoAntes !== null && $facturaOrigenId !== null) {
            if ($monto > $saldoAntes) {
                $exceso = $monto - $saldoAntes;
                $this->facturacionService->sumarSaldoAFavorCliente(
                    $cliente->cliente_id,
                    $exceso,
                    $facturaOrigenId
                );
                $registroSaldoAFavor = true;
            }
        } else {
            $this->facturacionService->sumarSaldoAFavorCliente(
                $cliente->cliente_id,
                $monto
            );
            $registroSaldoAFavor = true;
        }

        $mensaje = 'Cobro registrado correctamente. Recibo: '.$cobro->numero_recibo;
        if ($registroSaldoAFavor) {
            $mensaje .= ' El monto se registró como saldo a favor del servicio.';
        }

        return $this->redirectTrasCobro($cobro, $mensaje);
    }

    /**
     * Multicobro desde el formulario create: un solo cobro que aplica a varias facturas.
     */
    private function storeMulticobroDesdeCreate(Request $request, array $ids): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'cliente_id' => ['required', 'integer', 'exists:clientes,cliente_id'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'fecha_pago' => ['required', 'date'],
            'forma_pago' => ['required', 'string', 'in:efectivo,transferencia,tarjeta,cheque,otro'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'concepto' => ['nullable', 'string', 'max:500'],
            'observaciones' => ['nullable', 'string'],
        ]);

        $facturas = FacturaInterna::with('cliente')
            ->whereIn('id', $ids)
            ->where('cliente_id', $validated['cliente_id'])
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0)
            ->values();

        if ($facturas->isEmpty()) {
            return redirect()->back()->withInput()->with('error', 'Ninguna de las facturas seleccionadas tiene saldo pendiente.');
        }

        $montoTotal = (float) $validated['monto'];
        $usuarioId = $request->user()?->usuario_id;

        // FIFO: cobrir primero la factura más antigua (no prorratear parciales)
        $items = $this->facturacionService->distribuirMontoEntreFacturasFifo($facturas, $montoTotal);

        if (empty($items)) {
            return redirect()->back()->withInput()->with('error', 'No se pudo distribuir el monto entre las facturas.');
        }

        $cobro = $this->facturacionService->registrarCobro([
            'cliente_id' => $validated['cliente_id'],
            'monto' => $montoTotal,
            'fecha_pago' => $validated['fecha_pago'],
            'forma_pago' => $validated['forma_pago'],
            'referencia' => $validated['referencia'] ?? null,
            'concepto' => $validated['concepto'] ?? null,
            'observaciones' => $validated['observaciones'] ?? null,
            'factura_interna_items' => $items,
        ], $usuarioId);

        $mensaje = 'Cobro registrado. Recibo: '.$cobro->numero_recibo;

        return $this->redirectTrasCobro($cobro, $mensaje);
    }

    /**
     * Formulario multicobro: facturas internas seleccionadas; el monto se aplica FIFO (factura más antigua primero).
     */
    public function multicobro(Request $request)
    {
        $ids = $request->input('factura_interna_ids', []);
        $ids = is_array($ids) ? array_filter(array_map('intval', $ids)) : array_values(array_unique($ids));

        if (empty($ids)) {
            return redirect()->route('factura-internas.pendientes')
                ->with('error', 'Seleccione al menos una factura interna para multicobro.');
        }

        $facturas = FacturaInterna::with('cliente')
            ->whereIn('id', $ids)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0)
            ->values();

        if ($facturas->isEmpty()) {
            return redirect()->route('factura-internas.pendientes')
                ->with('error', 'Ninguna de las facturas seleccionadas tiene saldo pendiente.');
        }

        $totalSaldo = $facturas->sum(fn (FacturaInterna $f) => $f->saldo_pendiente);
        $facturasPorCliente = $facturas->groupBy('cliente_id');
        $cantidadCobros = $facturasPorCliente->count();

        return view('cobros.multicobro', [
            'facturas' => $facturas,
            'totalSaldo' => $totalSaldo,
            'cantidadCobros' => $cantidadCobros,
            'formasPago' => Cobro::formasPago(),
        ]);
    }

    /**
     * Registrar multicobro: si hay clientes diferentes, crea un cobro por cliente.
     * Si todas las facturas son del mismo cliente, un solo cobro con varias facturas.
     */
    public function storeMulticobro(Request $request)
    {
        $ids = $request->input('factura_interna_ids', []);
        $ids = is_array($ids) ? array_filter(array_map('intval', $ids)) : [];

        if (empty($ids)) {
            return redirect()->route('factura-internas.pendientes')
                ->with('error', 'Seleccione al menos una factura interna.');
        }

        $facturas = FacturaInterna::with('cliente')
            ->whereIn('id', $ids)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0)
            ->values();

        if ($facturas->isEmpty()) {
            return redirect()->route('factura-internas.pendientes')
                ->with('error', 'Ninguna factura con saldo pendiente.');
        }

        $validated = $request->validate([
            'monto_total' => ['required', 'numeric', 'min:0.01'],
            'fecha_pago' => ['required', 'date'],
            'forma_pago' => ['required', 'string', 'in:efectivo,transferencia,tarjeta,cheque,otro'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'observaciones' => ['nullable', 'string'],
        ]);

        $montoTotal = (float) $validated['monto_total'];
        $totalSaldo = $facturas->sum(fn (FacturaInterna $f) => $f->saldo_pendiente);

        if ($totalSaldo <= 0) {
            return redirect()->route('factura-internas.pendientes')->with('error', 'Saldo total inválido.');
        }

        $usuarioId = $request->user()?->usuario_id;

        // FIFO global: primero facturas más antiguas; luego agrupar por cliente para el recibo
        $itemsFifo = $this->facturacionService->distribuirMontoEntreFacturasFifo($facturas, $montoTotal);
        $itemsPorCliente = [];
        foreach ($itemsFifo as $item) {
            $factura = $facturas->firstWhere('id', $item['id']);
            if (! $factura) {
                continue;
            }
            $itemsPorCliente[$factura->cliente_id][] = $item;
        }

        $cobrosCreados = [];
        $avisosMikrotik = [];

        foreach ($itemsPorCliente as $clienteId => $items) {
            if (empty($items)) {
                continue;
            }

            $cobro = $this->facturacionService->registrarCobro([
                'cliente_id' => $clienteId,
                'monto' => array_sum(array_column($items, 'monto')),
                'fecha_pago' => $validated['fecha_pago'],
                'forma_pago' => $validated['forma_pago'],
                'referencia' => $validated['referencia'] ?? null,
                'observaciones' => $validated['observaciones'] ?? null,
                'factura_interna_items' => $items,
            ], $usuarioId);
            $cobrosCreados[] = $cobro;
            $avisosMikrotik = array_merge($avisosMikrotik, $this->facturacionService->avisosUltimoCobro);
        }

        if (empty($cobrosCreados)) {
            return redirect()->route('factura-internas.pendientes')->with('error', 'No se pudo distribuir el monto.');
        }

        $primero = $cobrosCreados[0];
        $mensaje = count($cobrosCreados) === 1
            ? 'Cobro registrado. Recibo: '.$primero->numero_recibo
            : count($cobrosCreados).' cobros registrados (recibos: '.collect($cobrosCreados)->pluck('numero_recibo')->join(', ').').';

        if (count($cobrosCreados) > 1) {
            $redirect = redirect()->route('cobros.multicobro-result')
                ->with('success', $mensaje)
                ->with('cobros_multicobro_ids', collect($cobrosCreados)->pluck('id')->all());
            $warning = implode(' ', array_unique(array_filter($avisosMikrotik)));
            if ($warning !== '') {
                $redirect->with('warning', $warning);
            }

            return $redirect;
        }

        return $this->redirectTrasCobro($primero, $mensaje);
    }

    /**
     * Redirige al recibo y muestra aviso si MikroTik no respondió al reactivar el servicio.
     */
    protected function redirectTrasCobro(Cobro $cobro, string $mensajeExito): \Illuminate\Http\RedirectResponse
    {
        $redirect = redirect()->route('cobros.show', $cobro)->with('success', $mensajeExito);
        $avisos = $this->avisosMikrotikUltimoCobro();
        if ($avisos !== '') {
            $redirect->with('warning', $avisos);
        }

        return $redirect;
    }

    protected function avisosMikrotikUltimoCobro(): string
    {
        $avisos = $this->facturacionService->avisosUltimoCobro ?? [];

        return implode(' ', array_unique(array_filter($avisos)));
    }

    /**
     * Eliminar cobro.
     */
    public function destroy(Cobro $cobro)
    {
        $montoSaldoFavor = $this->facturacionService->eliminarCobro($cobro);

        $mensaje = 'Cobro eliminado correctamente.';
        if ($montoSaldoFavor > 0.009) {
            $mensaje .= ' Se descontaron '.number_format($montoSaldoFavor, 0, ',', '.').' PYG del saldo a favor del cliente.';
        }

        return redirect()->route('cobros.index')->with('success', $mensaje);
    }

    /**
     * Descargar PDF resumen de cobros (con los mismos filtros del listado).
     */
    public function pdfResumen(Request $request)
    {
        $user = $request->user();
        $esAdmin = $user && $user->rol && strtolower($user->rol->descripcion) === 'administrador';

        $query = Cobro::with(['cliente', 'facturaInternas', 'usuario'])
            ->orderBy('id', 'desc');
        $this->applyCobrosListFilters($request, $query, $user, $esAdmin);

        $total = $request->filled('mes_ciclo') && preg_match('/^\d{4}-\d{2}$/', (string) $request->mes_ciclo)
            ? CobrosMesVentana::sumCobradoAtribuido(clone $query, \Carbon\Carbon::parse($request->mes_ciclo.'-01'))
            : (float) (clone $query)->sum('monto');
        $totalRegistrosFiltrados = (clone $query)->count();
        $cobros = $query->limit(500)->get();
        $ajustes = \App\Models\AjustesGenerales::obtener();

        $pdf = Pdf::loadView('cobros.pdf-resumen', [
            'cobros' => $cobros,
            'total' => $total,
            'totalRegistrosFiltrados' => $totalRegistrosFiltrados,
            'ajustes' => $ajustes,
            'desde' => $request->desde,
            'hasta' => $request->hasta,
        ])->setPaper('a4', 'portrait');

        $nombre = 'resumen-cobros-'.now()->format('Y-m-d-His').'.pdf';

        return $pdf->download($nombre);
    }

    /**
     * Exportar cobros filtrados a Excel (CSV UTF-8 con separador ; compatible con Excel).
     */
    public function exportarExcel(Request $request): StreamedResponse
    {
        $user = $request->user();
        $esAdmin = $user && $user->rol && strtolower($user->rol->descripcion) === 'administrador';

        $query = Cobro::with(['cliente', 'facturaInternas', 'usuario'])
            ->orderBy('id', 'desc');
        $this->applyCobrosListFilters($request, $query, $user, $esAdmin);

        $cobros = $query->get();

        $filename = 'cobros-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($cobros) {
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($output, [
                'Recibo',
                'Fecha pago',
                'Cliente',
                'Facturas internas',
                'Forma de pago',
                'Monto',
                'Cobrado por',
            ], ';');

            foreach ($cobros as $c) {
                $facturas = $c->facturaInternas->isNotEmpty()
                    ? $c->facturaInternas->pluck('id')->map(fn ($id) => '#'.$id)->implode(', ')
                    : '';

                fputcsv($output, [
                    $c->numero_recibo,
                    optional($c->fecha_pago)->format('d/m/Y H:i') ?? '',
                    trim(($c->cliente->nombre ?? '').' '.($c->cliente->apellido ?? '')),
                    $facturas,
                    \App\Models\Cobro::formasPago()[$c->forma_pago] ?? $c->forma_pago,
                    number_format((float) $c->monto, 0, ',', ''),
                    $c->usuario->name ?? '',
                ], ';');
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Filtros de listado que no son rangos de periodo (usuario, cliente, forma de pago, recibo).
     */
    protected function applyCobrosDimensionFilters(Request $request, Builder $query, $user, bool $esAdmin): void
    {
        if (! $esAdmin) {
            $query->where('usuario_id', $user->usuario_id);
        }
        if ($esAdmin && $request->filled('usuario_id')) {
            $query->where('usuario_id', $request->usuario_id);
        }
        if ($request->filled('cliente_id')) {
            $query->where('cliente_id', $request->cliente_id);
        }
        if ($request->filled('numero_recibo')) {
            $query->where('numero_recibo', 'like', '%'.$request->numero_recibo.'%');
        }
        if ($request->filled('forma_pago')) {
            $formas = array_keys(Cobro::formasPago());
            if (in_array($request->forma_pago, $formas, true)) {
                $query->where('forma_pago', $request->forma_pago);
            }
        }
        $montoDesde = $this->montoFiltro($request->input('monto_desde'));
        $montoHasta = $this->montoFiltro($request->input('monto_hasta'));
        if ($montoDesde !== null) {
            $query->where('monto', '>=', $montoDesde);
        }
        if ($montoHasta !== null) {
            $query->where('monto', '<=', $montoHasta);
        }
    }

    /**
     * Acepta 150000, 150.000 y 150000,50. Devuelve null si el texto no es un monto.
     */
    protected function montoFiltro(mixed $raw): ?float
    {
        if ($raw === null) {
            return null;
        }
        $texto = preg_replace('/\s+/', '', trim((string) $raw)) ?? '';
        if ($texto === '') {
            return null;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $texto)) {
            $texto = str_replace('.', '', $texto);
            $texto = str_replace(',', '.', $texto);
        } elseif (preg_match('/^\d+(,\d{1,2})$/', $texto)) {
            $texto = str_replace(',', '.', $texto);
        } elseif (! preg_match('/^\d+(\.\d{1,2})?$/', $texto)) {
            return null;
        }

        return round((float) $texto, 2);
    }

    /**
     * Mismos filtros que el listado de cobros y el PDF resumen.
     */
    protected function applyCobrosListFilters(Request $request, Builder $query, $user, bool $esAdmin): void
    {
        $this->applyCobrosDimensionFilters($request, $query, $user, $esAdmin);
        if ($request->filled('mes_ciclo') && preg_match('/^\d{4}-\d{2}$/', (string) $request->mes_ciclo)) {
            CobrosMesVentana::aplicarFiltroCobradoDelMes($query, \Carbon\Carbon::parse($request->mes_ciclo.'-01'));

            return;
        }
        if ($request->filled('desde')) {
            $query->whereDate('fecha_pago', '>=', $request->desde);
        }
        if ($request->filled('hasta')) {
            $query->whereDate('fecha_pago', '<=', $request->hasta);
        }
        if ($request->filled('factura_desde') && $request->filled('factura_hasta')) {
            $fd = $request->factura_desde;
            $fh = $request->factura_hasta;
            $query->whereHas('facturaInternas', function ($q) use ($fd, $fh) {
                $q->whereDate('factura_internas.created_at', '>=', $fd)
                    ->whereDate('factura_internas.created_at', '<=', $fh);
            });
        }
    }

    /**
     * Vista de múltiples recibos tras multicobro.
     */
    public function multicobroResult(Request $request)
    {
        $ids = $request->session()->get('cobros_multicobro_ids', []);
        $ids = is_array($ids) ? array_filter(array_map('intval', $ids)) : [];

        if (empty($ids)) {
            return redirect()->route('cobros.index')->with('info', 'No hay recibos de multicobro para mostrar.');
        }

        $cobros = Cobro::with(['cliente.servicios', 'facturaInternas.detalles.servicio', 'usuario'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        if ($cobros->isEmpty()) {
            $request->session()->forget('cobros_multicobro_ids');

            return redirect()->route('cobros.index')->with('info', 'No se encontraron los cobros.');
        }

        $ajustes = \App\Models\AjustesGenerales::obtener();
        $whatsappImagen = $this->puedeEnviarImagenWhatsApp();

        return view('cobros.multicobro-result', compact('cobros', 'ajustes', 'whatsappImagen'));
    }

    /**
     * Recibo de pago (vista para imprimir).
     */
    public function show(Cobro $cobro)
    {
        $cobro->load(['cliente.servicios', 'facturaInternas.detalles.servicio', 'usuario']);
        $ajustes = \App\Models\AjustesGenerales::obtener();
        $whatsappImagen = $this->puedeEnviarImagenWhatsApp();

        return view('cobros.show', compact('cobro', 'ajustes', 'whatsappImagen'));
    }

    /**
     * Enviar recibo de pago al WhatsApp (número del cliente u otro ingresado).
     */
    public function enviarWhatsApp(Request $request, Cobro $cobro, \App\Services\WhatsApp\WhatsAppOutboundNotifier $notifier)
    {
        $destino = $this->resolverDestinoWhatsApp($request, $cobro);
        if ($destino['error']) {
            return $this->respuestaEnvioWhatsApp($request, $cobro, [
                'ok' => false,
                'message' => $destino['error'],
            ]);
        }

        $result = $notifier->reciboPago($cobro, forzar: true, telefonoOverride: $destino['override']);
        if ($result['ok'] && $destino['guardado']) {
            $result['message'] .= $destino['guardado'];
        }

        return $this->respuestaEnvioWhatsApp($request, $cobro, $result);
    }

    /**
     * Envía la imagen del comprobante (generada en el navegador) por WhatsApp.
     */
    public function enviarWhatsAppImagen(Request $request, Cobro $cobro, \App\Services\WhatsApp\WhatsAppOutboundNotifier $notifier)
    {
        if (! config('whatsapp.enabled') && $this->puedeEnviarImagenWhatsApp()) {
            config(['whatsapp.enabled' => true]);
        }

        $request->validate([
            'imagen' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:5120'],
        ]);

        $destino = $this->resolverDestinoWhatsApp($request, $cobro);
        if ($destino['error']) {
            return $this->respuestaEnvioWhatsApp($request, $cobro, [
                'ok' => false,
                'message' => $destino['error'],
            ]);
        }

        $result = $notifier->reciboPagoImagen($cobro, $request->file('imagen'), $destino['override']);
        if ($result['ok'] && $destino['guardado']) {
            $result['message'] .= $destino['guardado'];
        }

        return $this->respuestaEnvioWhatsApp($request, $cobro, $result);
    }

    private function puedeEnviarImagenWhatsApp(): bool
    {
        if (config('whatsapp.enabled')) {
            return true;
        }

        return filled(config('whatsapp.token')) && filled(config('whatsapp.phone_number_id'));
    }

    /**
     * @return array{override: ?string, error: ?string, guardado: ?string}
     */
    private function resolverDestinoWhatsApp(Request $request, Cobro $cobro): array
    {
        $validated = $request->validate([
            'destino' => ['required', 'in:registrado,otro'],
            'telefono' => ['nullable', 'string', 'max:40'],
            'guardar_telefono' => ['nullable', 'in:0,1'],
        ]);

        $override = null;
        if ($validated['destino'] === 'otro') {
            $override = trim((string) ($validated['telefono'] ?? ''));
            if ($override === '') {
                return [
                    'override' => null,
                    'error' => 'Ingresá el número de WhatsApp de destino.',
                    'guardado' => null,
                ];
            }
        } elseif (! filled($cobro->cliente?->telefono)) {
            return [
                'override' => null,
                'error' => 'El cliente no tiene teléfono registrado. Elegí «Otro número».',
                'guardado' => null,
            ];
        }

        $guardado = null;
        if ($validated['destino'] === 'otro'
            && ($validated['guardar_telefono'] ?? '0') === '1'
            && $cobro->cliente
        ) {
            $telefonoGuardar = \App\Helpers\TelefonoParaguayHelper::normalize($override) ?? $override;
            $cobro->cliente->forceFill(['telefono' => $telefonoGuardar])->save();
            $guardado = ' Teléfono del cliente actualizado.';
        }

        return [
            'override' => $override,
            'error' => null,
            'guardado' => $guardado,
        ];
    }

    /**
     * @param  array{ok: bool, message: string}  $result
     */
    private function respuestaEnvioWhatsApp(Request $request, Cobro $cobro, array $result)
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'ok' => (bool) $result['ok'],
                'message' => (string) $result['message'],
            ], $result['ok'] ? 200 : 422);
        }

        return redirect()
            ->route('cobros.show', $cobro)
            ->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Descargar recibo en PDF (mismo contenido que la vista de impresión).
     */
    public function reciboPdf(Cobro $cobro)
    {
        $user = request()->user();
        $esAdmin = $user && $user->rol && strtolower($user->rol->descripcion) === 'administrador';
        if (! $esAdmin && (int) $cobro->usuario_id !== (int) $user->usuario_id) {
            abort(403, 'No podés descargar este recibo.');
        }

        return $this->streamReciboPdf($cobro);
    }

    /**
     * Descarga pública del recibo (sin autenticación). Protegida con token HMAC.
     * Usada por el botón "Descargar Recibo" de la plantilla WhatsApp.
     *
     * $cobro puede venir como "3857" o "{{1}}3857" (plantilla Meta con {{1}} literal mal cargado).
     */
    public function reciboPdfPublico(string $cobro, string $token)
    {
        $id = (int) preg_replace('/^\{\{1\}\}/', '', rawurldecode($cobro));
        if ($id < 1) {
            abort(404);
        }

        $cobroModel = Cobro::query()->findOrFail($id);

        if (! $cobroModel->tokenPublicoValido($token)) {
            abort(403, 'Enlace de recibo inválido o expirado.');
        }

        return $this->streamReciboPdf($cobroModel);
    }

    /**
     * @return \Illuminate\Http\Response
     */
    private function streamReciboPdf(Cobro $cobro)
    {
        $cobro->load(['cliente.servicios', 'facturaInternas.detalles.servicio', 'usuario']);
        $ajustes = \App\Models\AjustesGenerales::obtener();

        $modo = request()->query('recibo_modo', 'con_grafico');
        if (! in_array($modo, ['con_grafico', 'sin_grafico', 'sin_grafico_linea'], true)) {
            $modo = 'con_grafico';
        }
        $reciboLineaSimple = $modo === 'sin_grafico_linea';
        $reciboSinGrafico = in_array($modo, ['sin_grafico', 'sin_grafico_linea'], true);

        $logoBase64 = null;
        if (! $reciboSinGrafico && $ajustes && $ajustes->logo && Storage::disk('public')->exists($ajustes->logo)) {
            $mime = Storage::disk('public')->mimeType($ajustes->logo) ?? 'image/png';
            $logoBase64 = 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($ajustes->logo));
        }

        // Impresión en navegador usa localStorage (reciboPapelMm); el PDF usa ancho fijo en servidor.
        $anchoMm = 80;
        // Tamaño ticket (puntos: mm × 72 / 25,4); alto amplio para rollo térmico.
        $mmToPt = static fn (float $mm): float => $mm * 72 / 25.4;
        $anchoPt = $mmToPt((float) $anchoMm);
        $altoPt = $mmToPt(600);

        $pdf = Pdf::loadView('cobros.recibo-pdf', [
            'cobro' => $cobro,
            'ajustes' => $ajustes,
            'logoBase64' => $logoBase64,
            'reciboSinGrafico' => $reciboSinGrafico,
            'reciboLineaSimple' => $reciboLineaSimple,
            'esMulticobro' => false,
        ])->setPaper([0, 0, $anchoPt, $altoPt], 'portrait');

        $slug = preg_replace('/[^a-zA-Z0-9\-_.]+/', '_', $cobro->numero_recibo);
        $nombre = 'recibo-'.$slug.'.pdf';

        return $pdf->download($nombre);
    }
}
