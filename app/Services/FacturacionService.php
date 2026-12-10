<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\CotizacionDolar;
use App\Models\CobroResumen;
use App\Models\Factura;
use App\Models\FacturacionParametro;
use App\Models\FacturaDetalle;
use App\Models\FacturaInterna;
use App\Models\FacturaInternaDetalle;
use App\Models\FacturaInternaNotaCredito;
use App\Models\Impuesto;
use App\Models\MikrotikOperacionPendiente;
use App\Models\Plan;
use App\Models\PromesaPago;
use App\Models\Servicio;
use App\Models\Ticket;
use App\Models\TicketAsunto;
use App\Support\CobrosMesVentana;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class FacturacionService
{
    private const SALTO_REDONDEO = 5000;

    /** Desde este día (inclusive) un cambio de plan puede generar factura prorrateada. El día 1 no. */
    public const DIA_PRORRATEO_CAMBIO_PLAN = 2;

    /** @var list<string> Avisos MikroTik tras el último registrarCobro (p. ej. router apagado). */
    public array $avisosUltimoCobro = [];

    /**
     * Al finalizar la instalación se emite la factura prorrateada del mes, cualquier día.
     * La corrida mensual ya no es el día 20: sale el día 1, un mes antes, y no incluye
     * un servicio que se instala después.
     */
    public static function puedeEmitirFacturaPorInstalacion(?Carbon $ahora = null): bool
    {
        unset($ahora);

        return true;
    }

    /**
     * Servicios que ya tienen línea en una factura interna vigente del período (no anulada/cancelada).
     *
     * @param  list<int>  $servicioIds
     * @return list<int>
     */
    public function servicioIdsConFacturaEnPeriodo(array $servicioIds, Carbon $periodoDesde, Carbon $periodoHasta): array
    {
        $servicioIds = array_values(array_unique(array_filter(array_map('intval', $servicioIds))));
        if ($servicioIds === []) {
            return [];
        }

        return FacturaInternaDetalle::query()
            ->whereIn('servicio_id', $servicioIds)
            ->whereHas('facturaInterna', function ($q) use ($periodoDesde, $periodoHasta) {
                $q->whereNotIn('estado', ['anulada', 'cancelada'])
                    ->whereDate('periodo_desde', '<=', $periodoHasta->toDateString())
                    ->whereDate('periodo_hasta', '>=', $periodoDesde->toDateString());
            })
            ->pluck('servicio_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Texto del precio de la línea: guaraníes del plan, o dólares por el tipo de cambio.
     */
    public static function textoPrecioFactura(Servicio $servicio, float $precioGs): string
    {
        $gs = number_format($precioGs, 0, ',', '.').' Gs.';
        if (! $servicio->facturaEnDolares()) {
            return $gs;
        }

        $base = $servicio->precioMensualFacturable();
        $cambio = (float) ($base['tipo_cambio'] ?? 0);
        $usd = $cambio > 0 ? round($precioGs / $cambio, 2) : (float) $base['usd'];

        return sprintf(
            'USD %s x %s = %s',
            number_format($usd, 2, ',', '.'),
            number_format($cambio, 0, ',', '.'),
            $gs
        );
    }

    /**
     * @return array{precio: float, descripcion: string, tipo_cambio: ?float, periodo: string}
     */
    private function lineaMensualServicio(Servicio $servicio, Carbon $periodoDesde, Carbon $periodoHasta): array
    {
        $base = $servicio->precioMensualFacturable();
        $precio = self::calcularPrecioProrrateado($servicio, $periodoDesde, $periodoHasta, $base['guaranies']);
        $desdeServicio = $servicio->fecha_instalacion && Carbon::parse($servicio->fecha_instalacion)->between($periodoDesde, $periodoHasta)
            ? Carbon::parse($servicio->fecha_instalacion)->format('d/m/Y')
            : $periodoDesde->format('d/m/Y');
        $periodoStr = $desdeServicio.' hasta '.$periodoHasta->format('d/m/Y');
        $nombrePlan = $servicio->plan?->nombre ?? 'N/A';

        return [
            'precio' => $precio,
            'descripcion' => sprintf('%s - %s - Desde %s', $nombrePlan, self::textoPrecioFactura($servicio, $precio), $periodoStr),
            'tipo_cambio' => $base['tipo_cambio'],
            'periodo' => $periodoStr,
        ];
    }

    /**
     * Calcula el precio prorrateado cuando la instalación es en medio del mes.
     * Si fecha_instalacion está dentro del período y no es el primer día, prorratea por días restantes.
     * Redondea hacia arriba a saltos de 5000.
     */
    public static function calcularPrecioProrrateado(Servicio $servicio, Carbon $periodoDesde, Carbon $periodoHasta, float $precioPlan): float
    {
        $fechaInstalacion = $servicio->fecha_instalacion;
        if (! $fechaInstalacion) {
            return $precioPlan;
        }
        $fechaInstalacion = Carbon::parse($fechaInstalacion)->startOfDay();
        $periodoDesde = $periodoDesde->copy()->startOfDay();
        $periodoHasta = $periodoHasta->copy()->endOfDay();

        if ($fechaInstalacion->lt($periodoDesde) || $fechaInstalacion->gt($periodoHasta)) {
            return $precioPlan;
        }
        if ($fechaInstalacion->lte($periodoDesde)) {
            return $precioPlan;
        }

        $finMes = $periodoHasta->copy();
        $diasEnMes = $finMes->day;
        $diasRestantes = $fechaInstalacion->diffInDays($finMes) + 1;

        if ($diasRestantes <= 0 || $diasEnMes <= 0) {
            return $precioPlan;
        }

        $precioDia = $precioPlan / $diasEnMes;
        $montoProrrateado = $precioDia * $diasRestantes;

        return (float) (ceil($montoProrrateado / self::SALTO_REDONDEO) * self::SALTO_REDONDEO);
    }

    /**
     * Devuelve el detalle del prorrateo para mostrar en formularios (null si no aplica prorrateo).
     *
     * @return array{activo: bool, fecha_instalacion: string, dias_restantes: int, dias_en_mes: int, precio_plan: float, precio_prorrateado: float}|null
     */
    public static function obtenerDetalleProrrateo(Servicio $servicio, Carbon $periodoDesde, Carbon $periodoHasta, float $precioPlan): ?array
    {
        $fechaInstalacion = $servicio->fecha_instalacion;
        if (! $fechaInstalacion) {
            return null;
        }
        $fechaInstalacion = Carbon::parse($fechaInstalacion)->startOfDay();
        $periodoDesde = $periodoDesde->copy()->startOfDay();
        $periodoHasta = $periodoHasta->copy()->endOfDay();

        if ($fechaInstalacion->lt($periodoDesde) || $fechaInstalacion->gt($periodoHasta)) {
            return null;
        }
        if ($fechaInstalacion->lte($periodoDesde)) {
            return null;
        }

        $finMes = $periodoHasta->copy();
        $diasEnMes = $finMes->day;
        $diasRestantes = $fechaInstalacion->diffInDays($finMes) + 1;

        if ($diasRestantes <= 0 || $diasEnMes <= 0) {
            return null;
        }

        $precioProrrateado = self::calcularPrecioProrrateado($servicio, $periodoDesde->copy()->startOfDay(), $periodoHasta->copy()->endOfDay(), $precioPlan);

        return [
            'activo' => true,
            'fecha_instalacion' => Carbon::parse($servicio->fecha_instalacion)->format('d/m/Y'),
            'dias_restantes' => $diasRestantes,
            'dias_en_mes' => $diasEnMes,
            'precio_plan' => $precioPlan,
            'precio_prorrateado' => $precioProrrateado,
        ];
    }

    /**
     * Inicio real del período facturado: si el servicio se instaló dentro del mes, usa esa fecha
     * (no el día 1). Así el encabezado y las observaciones coinciden con la línea prorrateada.
     */
    public static function periodoDesdeFacturado(Servicio $servicio, Carbon $periodoDesde, Carbon $periodoHasta): Carbon
    {
        $desde = $periodoDesde->copy()->startOfDay();
        $hasta = $periodoHasta->copy()->endOfDay();
        if (! $servicio->fecha_instalacion) {
            return $desde;
        }

        $instalacion = Carbon::parse($servicio->fecha_instalacion)->startOfDay();
        if ($instalacion->gte($desde) && $instalacion->lte($hasta)) {
            return $instalacion;
        }

        return $desde;
    }

    private function sincronizarResumenPorFactura(FacturaInterna $factura): void
    {
        app(CobrosResumenService::class)->aplicarImpactoFactura($factura);
    }

    /**
     * Si el servicio queda con acuerdo de no facturar, cancela las facturas
     * pendientes de esos períodos que todavía no tienen cobro.
     *
     * @return list<int>
     */
    public function cancelarFacturasPendientesCubiertasPorAcuerdo(Servicio $servicio): array
    {
        $tipo = (string) ($servicio->acuerdo_tipo ?: Servicio::ACUERDO_TIPO_NINGUNO);
        if (! in_array($tipo, [Servicio::ACUERDO_TIPO_LIBRE, Servicio::ACUERDO_TIPO_MESES], true)) {
            return [];
        }

        $facturaIds = FacturaInternaDetalle::query()
            ->where('servicio_id', $servicio->servicio_id)
            ->pluck('factura_interna_id')
            ->unique()
            ->all();
        if ($facturaIds === []) {
            return [];
        }

        $canceladas = [];
        $facturas = FacturaInterna::query()->whereIn('id', $facturaIds)->with('detalles')->get();
        foreach ($facturas as $factura) {
            if (in_array($factura->estado, ['anulada', 'cancelada', 'pagada'], true)) {
                continue;
            }
            if (! $factura->periodo_desde || ! $factura->periodo_hasta) {
                continue;
            }
            if (! $servicio->acuerdoAplicaEnPeriodo(
                Carbon::parse($factura->periodo_desde),
                Carbon::parse($factura->periodo_hasta)
            )) {
                continue;
            }
            $otrosServicios = $factura->detalles
                ->contains(fn ($detalle) => $detalle->servicio_id && (int) $detalle->servicio_id !== (int) $servicio->servicio_id);
            if ($otrosServicios) {
                continue;
            }
            if (DB::table('cobro_factura_interna')->where('factura_interna_id', $factura->id)->exists()) {
                continue;
            }

            $nota = 'Cancelada por acuerdo de no facturación.';
            $obs = trim((string) $factura->observaciones);
            $factura->update([
                'estado' => 'cancelada',
                'observaciones' => $obs === '' ? $nota : $obs.' '.$nota,
            ]);
            $this->refrescarResumenMesDeFactura($factura->fresh());
            $canceladas[] = (int) $factura->id;
        }

        if ($canceladas !== []) {
            $this->revisarEstadoPagoServiciosTrasEliminarFacturaInterna(
                (int) $servicio->cliente_id,
                [(int) $servicio->servicio_id]
            );
        }

        return $canceladas;
    }

    /**
     * Vuelve a calcular facturado y pendiente del ciclo de esta factura.
     * Sirve al emitir una nota de crédito y al eliminar la factura.
     */
    public function refrescarResumenMesDeFactura(FacturaInterna $factura): void
    {
        if (! $factura->created_at) {
            return;
        }

        $this->sincronizarResumenPorFactura($factura);
    }

    /**
     * Genera una factura interna (mensual) para un cliente a partir de sus servicios activos.
     * Un detalle por cada servicio con el precio del plan.
     *
     * @param  string|null  $estado  Estado de la factura (por defecto: pendiente)
     * @param  string|null  $fechaVencimiento  Fecha de vencimiento Y-m-d (por defecto: día configurado del mes siguiente a la emisión)
     * @param  string|null  $fechaEmision  Fecha de emisión Y-m-d (por defecto: hoy)
     * @param  list<string>|null  $estadosServicio  Estados de servicio a incluir (por defecto solo activo)
     * @param  bool  $enviarWhatsApp  Aviso WhatsApp al cliente (desactivado en el scheduler masivo)
     * @param  list<int>|null  $soloServicioIds  Si viene informado, solo entran esos servicios del cliente
     */
    public function generarFacturaInterna(
        Cliente $cliente,
        Carbon $periodoDesde,
        Carbon $periodoHasta,
        ?int $usuarioId = null,
        ?string $estado = null,
        ?string $fechaVencimiento = null,
        ?string $fechaEmision = null,
        ?array $estadosServicio = null,
        bool $enviarWhatsApp = true,
        ?array $soloServicioIds = null,
    ): FacturaInterna {
        $estadosServicio = $estadosServicio ?? [Servicio::ESTADO_ACTIVO];
        $soloActivos = count($estadosServicio) === 1 && $estadosServicio[0] === Servicio::ESTADO_ACTIVO;
        $soloServicioIds = $soloServicioIds === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $soloServicioIds))));

        $serviciosFacturables = $cliente->servicios()
            ->whereIn('estado', $estadosServicio)
            ->when($soloServicioIds !== null, fn ($q) => $q->whereIn('servicio_id', $soloServicioIds))
            ->with('plan')
            ->get();

        $servicios = $serviciosFacturables->reject(
            fn (Servicio $servicio) => $servicio->acuerdoAplicaEnPeriodo($periodoDesde, $periodoHasta)
        )->values();

        if ($serviciosFacturables->isEmpty()) {
            throw new \InvalidArgumentException(
                $soloActivos
                    ? 'El cliente no tiene servicios activos para facturar.'
                    : 'El cliente no tiene servicios en el estado seleccionado para facturar.'
            );
        }
        if ($servicios->isEmpty()) {
            throw new \InvalidArgumentException(
                $soloActivos
                    ? 'Los servicios activos del cliente están bajo acuerdo sin facturación para este período.'
                    : 'Los servicios del cliente en el estado seleccionado están bajo acuerdo sin facturación para este período.'
            );
        }

        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $impuestoPlan = $this->resolverImpuestoPlanes();
        $estadoFinal = $estado ?? 'pendiente';
        $baseVencimiento = $fechaEmision !== null && $fechaEmision !== ''
            ? Carbon::parse($fechaEmision)->startOfDay()
            : now()->startOfDay();
        $fechaVencimientoFinal = $fechaVencimiento ?? FacturacionParametro::fechaVencimientoMesSiguiente($baseVencimiento);
        $fechaEmisionFinal = $fechaEmision !== null && $fechaEmision !== '' ? Carbon::parse($fechaEmision)->toDateString() : now()->toDateString();

        $periodoDesdeEfectivo = $periodoDesde->copy();
        $instalacionesEnPeriodo = $servicios->filter(function ($s) use ($periodoDesde, $periodoHasta) {
            if (! $s->fecha_instalacion) {
                return false;
            }
            $f = Carbon::parse($s->fecha_instalacion)->startOfDay();

            return $f->gte($periodoDesde->copy()->startOfDay()) && $f->lte($periodoHasta->copy()->endOfDay());
        });
        if ($instalacionesEnPeriodo->isNotEmpty()) {
            $fechas = $instalacionesEnPeriodo->map(fn ($s) => Carbon::parse($s->fecha_instalacion)->startOfDay());
            $periodoDesdeEfectivo = $fechas->sortBy(fn ($c) => $c->format('Y-m-d'))->first()->copy();
        }

        $factura = DB::transaction(function () use ($cliente, $servicios, $periodoDesde, $periodoHasta, $periodoDesdeEfectivo, $impuestoExento, $impuestoPlan, $usuarioId, $estadoFinal, $fechaVencimientoFinal, $fechaEmisionFinal) {
            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'tipo_factura' => FacturaInterna::TIPO_SERVICIO,
                'periodo_desde' => $periodoDesdeEfectivo->toDateString(),
                'periodo_hasta' => $periodoHasta->toDateString(),
                'fecha_emision' => $fechaEmisionFinal,
                'fecha_vencimiento' => $fechaVencimientoFinal,
                'estado' => $estadoFinal,
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => 0,
                'total_impuestos' => 0,
                'total' => 0,
                'observaciones' => sprintf('Factura interna - Período %s a %s', $periodoDesdeEfectivo->format('d/m/Y'), $periodoHasta->format('d/m/Y')),
            ]);

            $subtotal = 0;
            $totalImpuestos = 0;
            $total = 0;

            $tipoCambioFactura = null;

            foreach ($servicios as $servicio) {
                $linea = $this->lineaMensualServicio($servicio, $periodoDesde, $periodoHasta);
                $precio = $linea['precio'];
                $periodoStr = $linea['periodo'];
                $descripcion = $linea['descripcion'];
                if ($linea['tipo_cambio']) {
                    $tipoCambioFactura = $linea['tipo_cambio'];
                }

                $calc = FacturaDetalle::calcularDesdePrecioIvaIncluido(1, $precio, $impuestoPlan);

                FacturaInternaDetalle::create([
                    'factura_interna_id' => $factura->id,
                    'impuesto_id' => $impuestoPlan?->id,
                    'servicio_id' => $servicio->servicio_id,
                    'descripcion' => $descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => $precio,
                    'subtotal' => $calc['subtotal'],
                    'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                    'monto_impuesto' => $calc['monto_impuesto'],
                    'total' => $calc['total'],
                ]);

                $subtotal += $calc['subtotal'];
                $totalImpuestos += $calc['monto_impuesto'];
                $total += $calc['total'];

                // Si el servicio tiene App TV activa y precio definido, agregarlo como línea adicional.
                $precioApp = (float) ($servicio->precio_app ?? 0);
                if ((bool) ($servicio->app_tv ?? false) && $precioApp > 0) {
                    $precioAppFormateado = number_format($precioApp, 0, ',', '.');
                    $descripcionApp = sprintf('Servicio especial - %s Gs. - Período %s', $precioAppFormateado, $periodoStr);
                    $calcApp = FacturaDetalle::calcularDesdePrecioIvaIncluido(1, $precioApp, $impuestoPlan);

                    FacturaInternaDetalle::create([
                        'factura_interna_id' => $factura->id,
                        'impuesto_id' => $impuestoPlan?->id,
                        'servicio_id' => $servicio->servicio_id,
                        'descripcion' => $descripcionApp,
                        'cantidad' => 1,
                        'precio_unitario' => $precioApp,
                        'subtotal' => $calcApp['subtotal'],
                        'porcentaje_impuesto' => $calcApp['porcentaje_impuesto'],
                        'monto_impuesto' => $calcApp['monto_impuesto'],
                        'total' => $calcApp['total'],
                    ]);

                    $subtotal += $calcApp['subtotal'];
                    $totalImpuestos += $calcApp['monto_impuesto'];
                    $total += $calcApp['total'];
                }
            }

            try {
                app(\App\Services\Sorteo\SorteoService::class)->aplicarCuponesEnEmision(
                    $factura,
                    $subtotal,
                    $totalImpuestos,
                    $total,
                    $impuestoExento?->id
                );
            } catch (\Throwable $e) {
                Log::warning('[Sorteo] Cupón no aplicado en la emisión: '.$e->getMessage(), [
                    'factura_interna_id' => $factura->id,
                ]);
            }
            $this->aplicarCanjesLoyaltyEnEmision($factura, $subtotal, $totalImpuestos, $total, $impuestoExento?->id);
            $aplicadoSaldo = $this->aplicarSaldoAFavorEnFactura($factura, $servicios, $subtotal, $totalImpuestos, $total, $impuestoExento);
            $this->finalizarTotalesTrasSaldoFavor($factura, $subtotal, $totalImpuestos, $total, $aplicadoSaldo >= $total - 0.009);
            $this->guardarTipoCambioFactura($factura, $tipoCambioFactura);
            $this->imputarCobrosLibresAFactura($factura, $aplicadoSaldo);

            return $factura->fresh(['detalles', 'cliente']);
        });

        $this->sincronizarResumenPorFactura($factura);

        try {
            app(\App\Services\Sorteo\SorteoService::class)->evaluarFacturaRecienEmitida($factura, $usuarioId);
        } catch (\Throwable $e) {
            Log::info('[Sorteo] Ticket por factura omitido: '.$e->getMessage(), [
                'factura_interna_id' => $factura->id,
            ]);
        }

        $this->avisarWhatsAppFactura($factura, $enviarWhatsApp);

        return $factura;
    }

    /**
     * Genera factura(s) interna(s) a partir de servicios seleccionados.
     * Agrupa por cliente: un cliente puede tener varios servicios seleccionados y se genera una factura por cliente.
     * Solo se consideran servicios activos.
     *
     * @param  array<int>  $servicioIds
     * @param  string|null  $observacionesExtra  Texto opcional añadido al final de observaciones (ej. referencia a pedido).
     * @return array{facturas: \Illuminate\Support\Collection<int, FacturaInterna>, primera: FacturaInterna|null}
     */
    public function generarFacturaInternaDesdeServicios(array $servicioIds, Carbon $periodoDesde, Carbon $periodoHasta, ?int $usuarioId = null, ?string $observacionesExtra = null, bool $avisarCliente = true): array
    {
        if (empty($servicioIds)) {
            throw new \InvalidArgumentException('Debe seleccionar al menos un servicio.');
        }

        $serviciosActivos = Servicio::whereIn('servicio_id', $servicioIds)
            ->where('estado', Servicio::ESTADO_ACTIVO)
            ->with(['plan', 'cliente'])
            ->get();

        $servicios = $serviciosActivos->reject(
            fn (Servicio $servicio) => $servicio->acuerdoAplicaEnPeriodo($periodoDesde, $periodoHasta)
        )->values();

        if ($serviciosActivos->isEmpty()) {
            throw new \InvalidArgumentException('Ninguno de los servicios seleccionados está activo. Solo se facturan servicios activos.');
        }
        if ($servicios->isEmpty()) {
            throw new \InvalidArgumentException('Los servicios seleccionados tienen acuerdo de no facturación en el período indicado.');
        }

        $porCliente = $servicios->groupBy('cliente_id');
        $fechaVencimientoConfig = FacturacionParametro::fechaVencimientoMesSiguiente();
        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $impuestoPlan = $this->resolverImpuestoPlanes();
        $facturas = collect();

        foreach ($porCliente as $clienteId => $serviciosCliente) {
            $cliente = $serviciosCliente->first()->cliente;
            if (! $cliente) {
                continue;
            }

            $periodoDesdeEfectivo = $periodoDesde->copy();
            $instalacionesEnPeriodo = $serviciosCliente->filter(function ($s) use ($periodoDesde, $periodoHasta) {
                if (! $s->fecha_instalacion) {
                    return false;
                }
                $f = Carbon::parse($s->fecha_instalacion)->startOfDay();

                return $f->gte($periodoDesde->copy()->startOfDay()) && $f->lte($periodoHasta->copy()->endOfDay());
            });
            if ($instalacionesEnPeriodo->isNotEmpty()) {
                $fechas = $instalacionesEnPeriodo->map(fn ($s) => Carbon::parse($s->fecha_instalacion)->startOfDay());
                $periodoDesdeEfectivo = $fechas->sortBy(fn ($c) => $c->format('Y-m-d'))->first()->copy();
            }

            $factura = DB::transaction(function () use ($serviciosCliente, $cliente, $periodoDesde, $periodoHasta, $periodoDesdeEfectivo, $fechaVencimientoConfig, $impuestoExento, $impuestoPlan, $usuarioId, $observacionesExtra) {
                $fechaEmision = now()->toDateString();
                $fechaVencimiento = $fechaVencimientoConfig;

                $obsBase = sprintf(
                    'Factura interna - Período %s a %s (servicios seleccionados)',
                    $periodoDesdeEfectivo->format('d/m/Y'),
                    $periodoHasta->format('d/m/Y')
                );
                $observaciones = trim($obsBase.($observacionesExtra !== null && $observacionesExtra !== '' ? ' '.$observacionesExtra : ''));

                $factura = FacturaInterna::create([
                    'cliente_id' => $cliente->cliente_id,
                    'tipo_factura' => FacturaInterna::TIPO_SERVICIO,
                    'periodo_desde' => $periodoDesdeEfectivo->toDateString(),
                    'periodo_hasta' => $periodoHasta->toDateString(),
                    'fecha_emision' => $fechaEmision,
                    'fecha_vencimiento' => $fechaVencimiento,
                    'estado' => 'pendiente',
                    'moneda' => 'PYG',
                    'usuario_id' => $usuarioId,
                    'subtotal' => 0,
                    'total_impuestos' => 0,
                    'total' => 0,
                    'observaciones' => $observaciones,
                ]);

                $subtotal = 0;
                $totalImpuestos = 0;
                $total = 0;

                $tipoCambioFactura = null;

                foreach ($serviciosCliente as $servicio) {
                    $linea = $this->lineaMensualServicio($servicio, $periodoDesde, $periodoHasta);
                    $precio = $linea['precio'];
                    $periodoStr = $linea['periodo'];
                    $descripcion = $linea['descripcion'];
                    if ($linea['tipo_cambio']) {
                        $tipoCambioFactura = $linea['tipo_cambio'];
                    }

                    $calc = FacturaDetalle::calcularDesdePrecioIvaIncluido(1, $precio, $impuestoPlan);

                    FacturaInternaDetalle::create([
                        'factura_interna_id' => $factura->id,
                        'impuesto_id' => $impuestoPlan?->id,
                        'servicio_id' => $servicio->servicio_id,
                        'descripcion' => $descripcion,
                        'cantidad' => 1,
                        'precio_unitario' => $precio,
                        'subtotal' => $calc['subtotal'],
                        'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                        'monto_impuesto' => $calc['monto_impuesto'],
                        'total' => $calc['total'],
                    ]);

                    $subtotal += $calc['subtotal'];
                    $totalImpuestos += $calc['monto_impuesto'];
                    $total += $calc['total'];

                    // Si el servicio tiene App TV activa y precio definido, agregarlo como línea adicional.
                    $precioApp = (float) ($servicio->precio_app ?? 0);
                    if ((bool) ($servicio->app_tv ?? false) && $precioApp > 0) {
                        $precioAppFormateado = number_format($precioApp, 0, ',', '.');
                        $descripcionApp = sprintf('Servicio especial - %s Gs. - Período %s', $precioAppFormateado, $periodoStr);
                        $calcApp = FacturaDetalle::calcularDesdePrecioIvaIncluido(1, $precioApp, $impuestoPlan);

                        FacturaInternaDetalle::create([
                            'factura_interna_id' => $factura->id,
                            'impuesto_id' => $impuestoPlan?->id,
                            'servicio_id' => $servicio->servicio_id,
                            'descripcion' => $descripcionApp,
                            'cantidad' => 1,
                            'precio_unitario' => $precioApp,
                            'subtotal' => $calcApp['subtotal'],
                            'porcentaje_impuesto' => $calcApp['porcentaje_impuesto'],
                            'monto_impuesto' => $calcApp['monto_impuesto'],
                            'total' => $calcApp['total'],
                        ]);

                        $subtotal += $calcApp['subtotal'];
                        $totalImpuestos += $calcApp['monto_impuesto'];
                        $total += $calcApp['total'];
                    }
                }

                $this->aplicarCanjesLoyaltyEnEmision($factura, $subtotal, $totalImpuestos, $total, $impuestoExento?->id);
                $aplicadoSaldo = $this->aplicarSaldoAFavorEnFactura($factura, $serviciosCliente, $subtotal, $totalImpuestos, $total, $impuestoExento);
                $this->finalizarTotalesTrasSaldoFavor($factura, $subtotal, $totalImpuestos, $total, $aplicadoSaldo >= $total - 0.009);
                $this->guardarTipoCambioFactura($factura, $tipoCambioFactura);
                $this->imputarCobrosLibresAFactura($factura, $aplicadoSaldo);

                return $factura->fresh(['detalles', 'cliente']);
            });

            $this->sincronizarResumenPorFactura($factura);
            if ($avisarCliente) {
                $this->avisarWhatsAppFactura($factura);
            }
            $facturas->push($factura);
        }

        return [
            'facturas' => $facturas,
            'primera' => $facturas->first(),
        ];
    }

    /**
     * Suma de saldos pendientes de facturas internas (pendiente/emitida con saldo) por cliente_id.
     *
     * @param  list<int>  $clienteIds
     * @return array<int, float> cliente_id => saldo
     */
    public function mapSaldoPendienteInternasPorClienteIds(array $clienteIds): array
    {
        $clienteIds = array_values(array_unique(array_filter(array_map('intval', $clienteIds))));
        if ($clienteIds === []) {
            return [];
        }
        $saldoExpr = FacturaInterna::sqlSaldoPendienteExpr();
        $rowsQuery = FacturaInterna::query()
            ->whereIn('cliente_id', $clienteIds)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw($saldoExpr.' > 0.00001');
        FacturaInterna::aplicarDeudaVisibleParaCliente($rowsQuery);
        $rows = $rowsQuery
            ->selectRaw('cliente_id, SUM('.$saldoExpr.') as saldo_pend')
            ->groupBy('cliente_id')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->cliente_id] = (float) $r->saldo_pend;
        }

        return $out;
    }

    public function saldoPendienteInternasCliente(int $clienteId): float
    {
        return (float) ($this->mapSaldoPendienteInternasPorClienteIds([$clienteId])[$clienteId] ?? 0);
    }

    /**
     * Genera una factura interna desde un solo servicio con datos editables (fechas, descuento, items).
     *
     * @param  bool  $permitirServicioNoActivoParaDeuda  Si true, permite facturar con servicio suspendido/cortado (no cancelado), p. ej. fracción de deuda.
     */
    public function generarFacturaInternaDesdeUnServicio(
        Servicio $servicio,
        Carbon $periodoDesde,
        Carbon $periodoHasta,
        string $fechaEmision,
        string $fechaVencimiento,
        ?string $fechaPago,
        float $descuento,
        array $items,
        ?int $usuarioId = null,
        bool $permitirServicioNoActivoParaDeuda = false,
        ?string $observacionesFactura = null
    ): FacturaInterna {
        $servicio->load(['plan', 'cliente']);
        if (! $servicio->cliente) {
            throw new \InvalidArgumentException('El servicio no tiene cliente asociado.');
        }
        if (! $permitirServicioNoActivoParaDeuda) {
            if ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
                throw new \InvalidArgumentException('Solo se pueden facturar servicios activos.');
            }
        } elseif ($servicio->estado === Servicio::ESTADO_CANCELADO) {
            throw new \InvalidArgumentException('No se puede facturar un servicio cancelado.');
        }

        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $cliente = $servicio->cliente;
        $periodoDesdeEfectivo = self::periodoDesdeFacturado($servicio, $periodoDesde, $periodoHasta);

        $factura = DB::transaction(function () use ($servicio, $cliente, $periodoDesdeEfectivo, $periodoHasta, $fechaEmision, $fechaVencimiento, $fechaPago, $descuento, $items, $impuestoExento, $usuarioId, $observacionesFactura) {
            $subtotal = 0;
            $totalImpuestos = 0;
            $total = 0;

            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'tipo_factura' => FacturaInterna::TIPO_SERVICIO,
                'periodo_desde' => $periodoDesdeEfectivo->toDateString(),
                'periodo_hasta' => $periodoHasta->toDateString(),
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento,
                'fecha_pago' => $fechaPago,
                'estado' => 'pendiente',
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => 0,
                'total_impuestos' => 0,
                'total' => 0,
                'descuento' => $descuento,
                'observaciones' => $observacionesFactura ?? sprintf('Factura interna - Período %s a %s', $periodoDesdeEfectivo->format('d/m/Y'), $periodoHasta->format('d/m/Y')),
            ]);

            foreach ($items as $item) {
                $impuesto = Impuesto::find($item['impuesto_id'] ?? null) ?? $impuestoExento;
                $cantidad = (float) ($item['cantidad'] ?? 1);
                $precioUnitario = (float) ($item['precio_unitario'] ?? 0);
                $calc = FacturaDetalle::calcularLinea($cantidad, $precioUnitario, $impuesto);

                FacturaInternaDetalle::create([
                    'factura_interna_id' => $factura->id,
                    'impuesto_id' => $impuesto->id,
                    'servicio_id' => $servicio->servicio_id,
                    'descripcion' => $item['descripcion'] ?? 'Servicio',
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precioUnitario,
                    'subtotal' => $calc['subtotal'],
                    'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                    'monto_impuesto' => $calc['monto_impuesto'],
                    'total' => $calc['total'],
                ]);

                $subtotal += $calc['subtotal'];
                $totalImpuestos += $calc['monto_impuesto'];
                $total += $calc['total'];
            }

            $this->aplicarCanjesLoyaltyEnEmision($factura, $subtotal, $totalImpuestos, $total, $impuestoExento?->id);
            $totalFinal = max(0, $total - $descuento);

            $factura->update([
                'subtotal' => $subtotal,
                'total_impuestos' => $totalImpuestos,
                'total' => $totalFinal,
            ]);

            $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pendiente');

            return $factura->fresh(['detalles', 'cliente']);
        });

        $this->sincronizarResumenPorFactura($factura);
        $this->avisarWhatsAppFactura($factura);

        return $factura;
    }

    /**
     * Factura interna por servicio especial: sin período facturado ni fecha de vencimiento.
     *
     * @param  array<int, array{descripcion?: string, cantidad?: float, precio_unitario?: float, impuesto_id?: int|null}>  $items
     */
    public function generarFacturaInternaServicioEspecial(
        Servicio $servicio,
        string $fechaEmision,
        float $descuento,
        array $items,
        ?int $usuarioId = null,
        ?string $observacionesFactura = null
    ): FacturaInterna {
        $servicio->load(['plan', 'cliente']);
        if (! $servicio->cliente) {
            throw new \InvalidArgumentException('El servicio no tiene cliente asociado.');
        }
        if ($servicio->estado === Servicio::ESTADO_CANCELADO) {
            throw new \InvalidArgumentException('No se puede facturar un servicio cancelado.');
        }
        if (empty($items)) {
            throw new \InvalidArgumentException('Debe incluir al menos un ítem en la factura.');
        }

        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $cliente = $servicio->cliente;

        $factura = DB::transaction(function () use ($servicio, $cliente, $fechaEmision, $descuento, $items, $impuestoExento, $usuarioId, $observacionesFactura) {
            $subtotal = 0;
            $totalImpuestos = 0;
            $total = 0;

            $obsDefault = sprintf(
                'Factura interna — Servicio especial #%d (%s)',
                $servicio->servicio_id,
                $servicio->plan?->nombre ?? 'sin plan'
            );

            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'tipo_factura' => FacturaInterna::TIPO_SERVICIO_ESPECIAL,
                'periodo_desde' => null,
                'periodo_hasta' => null,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => null,
                'fecha_pago' => null,
                'estado' => 'pendiente',
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => 0,
                'total_impuestos' => 0,
                'total' => 0,
                'descuento' => $descuento,
                'observaciones' => $observacionesFactura ?? $obsDefault,
            ]);

            foreach ($items as $item) {
                $impuesto = Impuesto::find($item['impuesto_id'] ?? null) ?? $impuestoExento;
                $cantidad = (float) ($item['cantidad'] ?? 1);
                $precioUnitario = (float) ($item['precio_unitario'] ?? 0);
                $calc = FacturaDetalle::calcularLinea($cantidad, $precioUnitario, $impuesto);

                FacturaInternaDetalle::create([
                    'factura_interna_id' => $factura->id,
                    'impuesto_id' => $impuesto->id,
                    'servicio_id' => $servicio->servicio_id,
                    'descripcion' => $item['descripcion'] ?? 'Servicio especial',
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precioUnitario,
                    'subtotal' => $calc['subtotal'],
                    'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                    'monto_impuesto' => $calc['monto_impuesto'],
                    'total' => $calc['total'],
                ]);

                $subtotal += $calc['subtotal'];
                $totalImpuestos += $calc['monto_impuesto'];
                $total += $calc['total'];
            }

            $totalFinal = max(0, $total - $descuento);

            $factura->update([
                'subtotal' => $subtotal,
                'total_impuestos' => $totalImpuestos,
                'total' => $totalFinal,
            ]);

            $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pendiente');

            return $factura->fresh(['detalles', 'cliente']);
        });

        $this->sincronizarResumenPorFactura($factura);
        $this->avisarWhatsAppFactura($factura);

        return $factura;
    }

    /**
     * Consume saldo a favor del cliente sin bajar el total de la factura.
     * El monto del mes queda igual. Si alcanza a cubrirla, el llamador la marca pagada.
     * Devuelve el monto de saldo consumido.
     */
    private function aplicarSaldoAFavorEnFactura(FacturaInterna $factura, $servicios, float &$subtotal, float &$totalImpuestos, float &$total, ?Impuesto $impuestoExento): float
    {
        unset($subtotal, $totalImpuestos, $impuestoExento);
        if ($total <= 0) {
            return 0.0;
        }

        $idsEnFactura = collect($servicios)->pluck('servicio_id')->filter()->flip();

        $serviciosConSaldo = Servicio::query()
            ->where('cliente_id', $factura->cliente_id)
            ->where('saldo_a_favor', '>', 0)
            ->orderBy('servicio_id')
            ->get()
            ->sortBy(fn (Servicio $s) => isset($idsEnFactura[$s->servicio_id]) ? 0 : 1)
            ->values();

        $saldoFavorTotal = round((float) $serviciosConSaldo->sum(fn (Servicio $s) => (float) ($s->saldo_a_favor ?? 0)), 2);
        if ($saldoFavorTotal <= 0) {
            return 0.0;
        }

        $montoAplicar = min($saldoFavorTotal, $total);
        $montoAplicar = round($montoAplicar, 2);
        if ($montoAplicar <= 0) {
            return 0.0;
        }

        $restante = $montoAplicar;
        foreach ($serviciosConSaldo as $servicio) {
            if ($restante <= 0) {
                break;
            }
            $saldoServicio = (float) ($servicio->saldo_a_favor ?? 0);
            if ($saldoServicio <= 0) {
                continue;
            }
            $aDeducir = min($saldoServicio, $restante);
            $aDeducir = round($aDeducir, 2);
            Servicio::where('servicio_id', $servicio->servicio_id)->decrement('saldo_a_favor', $aDeducir);
            $restante -= $aDeducir;
        }

        return $montoAplicar;
    }

    private function aplicarCanjesLoyaltyEnEmision(
        FacturaInterna $factura,
        float &$subtotal,
        float &$totalImpuestos,
        float &$total,
        ?int $impuestoId
    ): void {
        app(\App\Services\Loyalty\CanjeService::class)->aplicarDescuentosEnFactura(
            $factura,
            $subtotal,
            $totalImpuestos,
            $total,
            $impuestoId
        );
    }

    /**
     * Persiste el monto del mes. Si el saldo a favor lo cubre, la factura queda pagada.
     */
    private function finalizarTotalesTrasSaldoFavor(FacturaInterna $factura, float $subtotal, float $totalImpuestos, float $total, bool $cubiertaPorSaldo = false): void
    {
        $pagada = $cubiertaPorSaldo || $total <= 0.009;
        $updates = [
            'subtotal' => $subtotal,
            'total_impuestos' => $totalImpuestos,
            'total' => $total,
        ];
        if ($pagada) {
            $updates['estado'] = 'pagada';
            if (! $factura->fecha_pago) {
                $updates['fecha_pago'] = now()->toDateString();
            }
        }

        $factura->update($updates);
        $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, $pagada ? 'pagado' : 'pendiente');
    }

    private function guardarTipoCambioFactura(FacturaInterna $factura, ?float $tipoCambio): void
    {
        if (! $tipoCambio || $tipoCambio <= 0) {
            return;
        }

        $nota = 'Tipo de cambio: '.CotizacionDolar::etiquetaDe($tipoCambio);
        $obs = trim((string) $factura->observaciones);
        $factura->update([
            'tipo_cambio' => $tipoCambio,
            'observaciones' => $obs === '' ? $nota : $obs.' '.$nota,
        ]);
    }

    /**
     * Aplica cobros todavía libres del cliente a la factura, sin crear un recibo nuevo.
     *
     * @return list<int> Cobros que recibieron un importe.
     */
    private function imputarCobrosLibresAFactura(FacturaInterna $factura, float $monto): array
    {
        if ($monto <= 0.009) {
            return [];
        }

        $cobros = Cobro::query()
            ->where('cliente_id', $factura->cliente_id)
            ->orderBy('fecha_pago')
            ->orderBy('id')
            ->get();

        $falta = round($monto, 2);
        $tocados = [];

        foreach ($cobros as $cobro) {
            if ($falta <= 0.009) {
                break;
            }

            $ya = round((float) DB::table('cobro_factura_interna')->where('cobro_id', $cobro->id)->sum('monto'), 2);
            if ($ya <= 0.009 && $cobro->factura_interna_id) {
                continue;
            }

            $libre = round((float) $cobro->monto - $ya, 2);
            if ($libre <= 0.009) {
                continue;
            }

            $toma = round(min($libre, $falta), 2);
            $existe = DB::table('cobro_factura_interna')
                ->where('cobro_id', $cobro->id)
                ->where('factura_interna_id', $factura->id)
                ->first();

            if ($existe) {
                DB::table('cobro_factura_interna')
                    ->where('id', $existe->id)
                    ->update([
                        'monto' => round((float) $existe->monto + $toma, 2),
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('cobro_factura_interna')->insert([
                    'cobro_id' => $cobro->id,
                    'factura_interna_id' => $factura->id,
                    'monto' => $toma,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (! $cobro->factura_interna_id) {
                $cobro->update(['factura_interna_id' => $factura->id]);
            }

            $falta = round($falta - $toma, 2);
            $tocados[] = (int) $cobro->id;
        }

        return $tocados;
    }

    /**
     * Las facturas que el saldo a favor dejó en 0 vuelven al monto del mes y quedan pagadas.
     *
     * @return array{facturas: int, monto: float}
     */
    public function corregirFacturasSaldoFavorEnCero(): array
    {
        $ids = DB::table('factura_internas as fi')
            ->join('factura_interna_detalles as d', 'd.factura_interna_id', '=', 'fi.id')
            ->where('d.descripcion', 'Saldo a favor aplicado')
            ->where('fi.total', '<=', 0.009)
            ->whereNotIn('fi.estado', ['anulada', 'cancelada'])
            ->distinct()
            ->orderBy('fi.id')
            ->pluck('fi.id');

        $corregidas = 0;
        $monto = 0.0;
        $cobroIds = [];
        $porMes = [];

        DB::transaction(function () use ($ids, &$corregidas, &$monto, &$cobroIds, &$porMes) {
            foreach ($ids as $id) {
                $factura = FacturaInterna::query()->lockForUpdate()->find($id);
                if (! $factura || (float) $factura->total > 0.009 || in_array($factura->estado, ['anulada', 'cancelada'], true)) {
                    continue;
                }

                $lineas = FacturaInternaDetalle::query()
                    ->where('factura_interna_id', $factura->id)
                    ->get();
                $saldo = $lineas->filter(fn (FacturaInternaDetalle $d) => $d->descripcion === 'Saldo a favor aplicado');
                $resto = $lineas->reject(fn (FacturaInternaDetalle $d) => $d->descripcion === 'Saldo a favor aplicado');
                $bruto = round((float) $resto->sum(fn (FacturaInternaDetalle $d) => (float) $d->total), 2);
                if ($saldo->isEmpty() || $bruto <= 0.009) {
                    continue;
                }

                FacturaInternaDetalle::query()->whereIn('id', $saldo->pluck('id'))->delete();

                $factura->update([
                    'subtotal' => round((float) $resto->sum(fn (FacturaInternaDetalle $d) => (float) $d->subtotal), 2),
                    'total_impuestos' => round((float) $resto->sum(fn (FacturaInternaDetalle $d) => (float) $d->monto_impuesto), 2),
                    'total' => $bruto,
                    'estado' => 'pagada',
                    'fecha_pago' => $factura->fecha_pago ?? ($factura->fecha_emision ?? now()->toDateString()),
                ]);

                $cobroIds = array_merge($cobroIds, $this->imputarCobrosLibresAFactura($factura, $bruto));
                $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pagado');

                $mes = CobrosMesVentana::mesCicloDeFactura(
                    Carbon::parse($factura->created_at),
                    $factura->periodo_desde ? Carbon::parse($factura->periodo_desde) : null,
                    $factura->periodo_hasta ? Carbon::parse($factura->periodo_hasta) : null,
                    $factura->tipo_factura,
                )->toDateString();
                $porMes[$mes] = round(($porMes[$mes] ?? 0) + $bruto, 2);
                $monto = round($monto + $bruto, 2);
                $corregidas++;
            }

            foreach ($porMes as $mes => $suma) {
                $resumen = CobroResumen::query()->firstOrCreate(
                    ['mes' => $mes],
                    [
                        'total_facturado' => 0,
                        'total_pendiente' => 0,
                        'total_cobrado' => 0,
                        'pago_adelantado' => 0,
                        'pago_atrasado' => 0,
                    ]
                );
                $resumen->update([
                    'total_facturado' => round((float) $resumen->total_facturado + $suma, 2),
                ]);
            }
        });

        $fechas = Cobro::query()->whereIn('id', array_unique($cobroIds))->pluck('fecha_pago');
        $mesesCobro = [];
        foreach ($fechas as $fecha) {
            foreach (CobrosMesVentana::mesesVentanaDeFechaPago(Carbon::parse($fecha)) as $mes) {
                $mesesCobro[$mes] = true;
            }
        }
        foreach (array_keys($porMes) as $mes) {
            $mesesCobro[$mes] = true;
        }

        $resumen = app(CobrosResumenService::class);
        foreach (array_keys($mesesCobro) as $mes) {
            $resumen->escribirTotalCobrado(Carbon::parse($mes));
        }

        return ['facturas' => $corregidas, 'monto' => $monto];
    }

    /**
     * Aplica saldo a favor a una factura ya emitida, sin bajar el monto del mes.
     * Si el saldo cubre lo que debe, queda pagada.
     *
     * @return array{monto_aplicado: float, saldo_pendiente: float, pagada: bool, avisos: list<string>}
     *
     * @throws \InvalidArgumentException
     */
    public function aplicarSaldoAFavorAFacturaPendiente(FacturaInterna $factura): array
    {
        if (! in_array($factura->estado, ['pendiente', 'emitida'], true)) {
            throw new \InvalidArgumentException('Solo se puede aplicar saldo a favor en facturas pendientes o emitidas.');
        }

        $factura->loadMissing(['detalles', 'cliente']);
        $saldoPendiente = round((float) $factura->saldo_pendiente, 2);
        if ($saldoPendiente <= 0.009) {
            throw new \InvalidArgumentException('La factura no tiene saldo pendiente.');
        }

        $serviciosConSaldo = Servicio::query()
            ->where('cliente_id', $factura->cliente_id)
            ->where('saldo_a_favor', '>', 0)
            ->orderBy('servicio_id')
            ->get();

        $idsEnFactura = $factura->detalles->pluck('servicio_id')->filter()->flip();
        $serviciosConSaldo = $serviciosConSaldo
            ->sortBy(fn (Servicio $s) => isset($idsEnFactura[$s->servicio_id]) ? 0 : 1)
            ->values();

        $saldoFavorTotal = round((float) $serviciosConSaldo->sum(fn (Servicio $s) => (float) ($s->saldo_a_favor ?? 0)), 2);
        if ($saldoFavorTotal <= 0.009) {
            throw new \InvalidArgumentException('El cliente no tiene saldo a favor disponible.');
        }

        $montoAplicar = round(min($saldoFavorTotal, $saldoPendiente), 2);
        if ($montoAplicar <= 0.009) {
            throw new \InvalidArgumentException('No hay monto aplicable.');
        }

        $avisos = [];

        DB::transaction(function () use ($factura, $serviciosConSaldo, $montoAplicar, $saldoPendiente) {
            $restante = $montoAplicar;
            foreach ($serviciosConSaldo as $servicio) {
                if ($restante <= 0.009) {
                    break;
                }
                $saldoServicio = (float) ($servicio->saldo_a_favor ?? 0);
                if ($saldoServicio <= 0) {
                    continue;
                }
                $aDeducir = round(min($saldoServicio, $restante), 2);
                Servicio::where('servicio_id', $servicio->servicio_id)->decrement('saldo_a_favor', $aDeducir);
                $restante = round($restante - $aDeducir, 2);
            }

            $this->imputarCobrosLibresAFactura($factura, $montoAplicar);
            PromesaPago::where('factura_interna_id', $factura->id)->delete();

            if ($montoAplicar >= $saldoPendiente - 0.009) {
                $factura->update([
                    'estado' => 'pagada',
                    'fecha_pago' => $factura->fecha_pago ?? now()->toDateString(),
                ]);
                $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pagado');
            } else {
                $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'parcial');
            }

            if ($factura->cliente) {
                $this->recalcularCalificacionPagoCliente($factura->cliente);
            }
        });

        $factura->refresh();
        $pagada = $factura->esta_pagada;

        if ($pagada && $factura->cliente) {
            try {
                $avisos = $this->revisarActivacionServicios($factura->cliente);
            } catch (Throwable $e) {
                Log::warning('[Saldo a favor] Error al reactivar servicios en MikroTik', [
                    'cliente_id' => $factura->cliente_id,
                    'factura_interna_id' => $factura->id,
                    'error' => $e->getMessage(),
                ]);
                $avisos = [
                    'El saldo se aplicó correctamente, pero no se pudo conectar al router MikroTik para reactivar el servicio. Quedó en cola de reintento.',
                ];
            }
        }

        return [
            'monto_aplicado' => $montoAplicar,
            'saldo_pendiente' => round((float) $factura->saldo_pendiente, 2),
            'pagada' => $pagada,
            'avisos' => $avisos,
        ];
    }

    /**
     * Facturas con línea «Saldo a favor aplicado» sin reparto de IVA (bug: tope en subtotal).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listarFacturasSaldoFavorMalAplicado(?int $facturaId = null, ?int $clienteId = null): Collection
    {
        $query = FacturaInterna::query()
            ->whereNotIn('estado', ['anulada', 'cancelada'])
            ->whereHas('detalles', fn ($q) => $q->where('descripcion', 'Saldo a favor aplicado'))
            ->with(['detalles', 'cliente'])
            ->orderBy('id');

        if ($facturaId) {
            $query->where('id', $facturaId);
        }
        if ($clienteId) {
            $query->where('cliente_id', $clienteId);
        }

        return $query->get()
            ->map(fn (FacturaInterna $f) => $this->analizarSaldoFavorMalAplicado($f))
            ->filter()
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function analizarSaldoFavorMalAplicado(FacturaInterna $factura): ?array
    {
        $factura->loadMissing(['detalles', 'cliente']);

        $saldoDet = $factura->detalles->first(fn (FacturaInternaDetalle $d) => $d->descripcion === 'Saldo a favor aplicado');
        if (! $saldoDet) {
            return null;
        }

        if (abs((float) $saldoDet->monto_impuesto) > 0.009) {
            return null;
        }

        $lineasPositivas = $factura->detalles->filter(
            fn (FacturaInternaDetalle $d) => $d->id !== $saldoDet->id && (float) $d->total > 0.009
        );
        if ($lineasPositivas->isEmpty()) {
            return null;
        }

        $brutoSubtotal = round((float) $lineasPositivas->sum(fn (FacturaInternaDetalle $d) => (float) $d->subtotal), 2);
        $brutoImpuesto = round((float) $lineasPositivas->sum(fn (FacturaInternaDetalle $d) => (float) $d->monto_impuesto), 2);
        $brutoTotal = round((float) $lineasPositivas->sum(fn (FacturaInternaDetalle $d) => (float) $d->total), 2);

        if ($brutoImpuesto <= 0.009 || $brutoTotal <= 0.009) {
            return null;
        }

        $aplicadoSaldo = round(abs((float) $saldoDet->total), 2);
        $totalActual = round((float) $factura->total, 2);

        if ($totalActual <= 0.009) {
            return null;
        }

        if (abs($totalActual + $aplicadoSaldo - $brutoTotal) > 0.02) {
            return null;
        }

        // Bug IVA: el saldo cubrió el subtotal y quedó pendiente solo el impuesto.
        if (abs($aplicadoSaldo - $brutoSubtotal) > 0.02 || abs($totalActual - $brutoImpuesto) > 0.02) {
            return null;
        }

        $deltaImpuesto = round($brutoImpuesto, 2);
        $deltaTotal = $totalActual;
        $montoPagado = round((float) $factura->monto_pagado, 2);
        $deducirSaldo = round(max(0, $deltaTotal - $montoPagado), 2);

        $servicioIds = $lineasPositivas->pluck('servicio_id')->filter()->unique()->values()->all();
        $saldoServicios = $servicioIds !== []
            ? round((float) Servicio::whereIn('servicio_id', $servicioIds)->sum('saldo_a_favor'), 2)
            : round((float) Servicio::where('cliente_id', $factura->cliente_id)->sum('saldo_a_favor'), 2);

        $motivoSkip = null;
        if ($deducirSaldo > 0.009 && $saldoServicios + 0.009 < $deducirSaldo) {
            $motivoSkip = 'Saldo a favor insuficiente en servicios ('.number_format($saldoServicios, 0, ',', '.').' < '.number_format($deducirSaldo, 0, ',', '.').')';
        }

        return [
            'factura_id' => (int) $factura->id,
            'cliente_id' => (int) $factura->cliente_id,
            'cliente' => trim(($factura->cliente?->nombre ?? '').' '.($factura->cliente?->apellido ?? '')),
            'estado' => $factura->estado,
            'bruto_total' => $brutoTotal,
            'aplicado_saldo' => $aplicadoSaldo,
            'total_actual' => $totalActual,
            'total_corregido' => 0.0,
            'delta_total' => $deltaTotal,
            'delta_impuesto' => $deltaImpuesto,
            'monto_pagado' => $montoPagado,
            'deducir_saldo_servicio' => $deducirSaldo,
            'saldo_servicios_disponible' => $saldoServicios,
            'motivo_skip' => $motivoSkip,
            'detalle_saldo_id' => (int) $saldoDet->id,
        ];
    }

    /**
     * Corrige una factura afectada por saldo a favor mal aplicado (sin IVA en el descuento).
     *
     * @return array{ok: bool, message: string, analisis?: array<string, mixed>}
     */
    public function corregirSaldoFavorMalAplicado(FacturaInterna $factura): array
    {
        $analisis = $this->analizarSaldoFavorMalAplicado($factura);
        if (! $analisis) {
            return ['ok' => false, 'message' => 'La factura #'.$factura->id.' no requiere corrección o ya fue corregida.'];
        }
        if ($analisis['motivo_skip']) {
            return ['ok' => false, 'message' => 'Factura #'.$factura->id.': '.$analisis['motivo_skip'], 'analisis' => $analisis];
        }

        DB::transaction(function () use ($factura, $analisis) {
            $saldoDet = FacturaInternaDetalle::query()->lockForUpdate()->find($analisis['detalle_saldo_id']);
            if (! $saldoDet) {
                throw new \RuntimeException('Detalle de saldo a favor no encontrado.');
            }

            $nuevoTotalLinea = round((float) $saldoDet->total - $analisis['delta_total'], 2);
            $nuevoImpuestoLinea = round((float) $saldoDet->monto_impuesto - $analisis['delta_impuesto'], 2);

            $saldoDet->update([
                'precio_unitario' => $nuevoTotalLinea,
                'monto_impuesto' => $nuevoImpuestoLinea,
                'total' => $nuevoTotalLinea,
            ]);

            $factura->refresh()->load('detalles');
            $subtotal = round((float) $factura->detalles->sum(fn (FacturaInternaDetalle $d) => (float) $d->subtotal), 2);
            $totalImpuestos = round((float) $factura->detalles->sum(fn (FacturaInternaDetalle $d) => (float) $d->monto_impuesto), 2);
            $total = round((float) $factura->detalles->sum(fn (FacturaInternaDetalle $d) => (float) $d->total), 2);

            $updates = [
                'subtotal' => max(0, $subtotal),
                'total_impuestos' => max(0, $totalImpuestos),
                'total' => max(0, $total),
            ];

            if ($updates['total'] <= 0.009) {
                $updates['estado'] = 'pagada';
            }

            $factura->update($updates);

            $deducir = (float) $analisis['deducir_saldo_servicio'];
            if ($deducir > 0.009) {
                $servicioIds = FacturaInternaDetalle::query()
                    ->where('factura_interna_id', $factura->id)
                    ->whereNotNull('servicio_id')
                    ->pluck('servicio_id')
                    ->unique()
                    ->values()
                    ->all();

                $servicios = $servicioIds !== []
                    ? Servicio::whereIn('servicio_id', $servicioIds)->orderBy('servicio_id')->get()
                    : Servicio::where('cliente_id', $factura->cliente_id)->orderBy('servicio_id')->get();

                $restante = $deducir;
                foreach ($servicios as $servicio) {
                    if ($restante <= 0.009) {
                        break;
                    }
                    $saldoServicio = (float) ($servicio->saldo_a_favor ?? 0);
                    if ($saldoServicio <= 0) {
                        continue;
                    }
                    $aDeducir = min($saldoServicio, $restante);
                    $aDeducir = round($aDeducir, 2);
                    Servicio::where('servicio_id', $servicio->servicio_id)->decrement('saldo_a_favor', $aDeducir);
                    $restante -= $aDeducir;
                }

                if ($restante > 0.009) {
                    throw new \RuntimeException('No se pudo descontar todo el saldo a favor requerido.');
                }
            }

            if ($factura->fresh()->saldo_pendiente <= 0.009) {
                $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pagado');
            }
        });

        $factura->refresh();
        $this->sincronizarResumenPorFactura($factura);

        return [
            'ok' => true,
            'message' => 'Factura #'.$factura->id.' corregida. Total: '.number_format((float) $factura->total, 0, ',', '.').' Gs.',
            'analisis' => $analisis,
        ];
    }

    /**
     * Distribuye un monto entre facturas en orden FIFO (más antigua primero).
     * Criterio: periodo_hasta → fecha_emision → id.
     * Cubre cada factura hasta su saldo; el resto pasa a la siguiente.
     *
     * @param  \Illuminate\Support\Collection<int, FacturaInterna>|iterable<FacturaInterna>  $facturas
     * @return list<array{id: int, monto: float}>
     */
    public function distribuirMontoEntreFacturasFifo(iterable $facturas, float $monto): array
    {
        $monto = round(max(0, $monto), 2);
        if ($monto <= 0) {
            return [];
        }

        $ordenadas = collect($facturas)
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0.009)
            ->sortBy([
                fn (FacturaInterna $f) => optional($f->periodo_hasta)->format('Y-m-d') ?? '9999-99-99',
                fn (FacturaInterna $f) => optional($f->fecha_emision)->format('Y-m-d') ?? '9999-99-99',
                fn (FacturaInterna $f) => (int) $f->id,
            ])
            ->values();

        $items = [];
        $restante = $monto;
        foreach ($ordenadas as $factura) {
            if ($restante <= 0.009) {
                break;
            }
            $saldo = round((float) $factura->saldo_pendiente, 2);
            if ($saldo <= 0) {
                continue;
            }
            $aplicar = round(min($restante, $saldo), 2);
            if ($aplicar <= 0) {
                continue;
            }
            $items[] = [
                'id' => (int) $factura->id,
                'monto' => $aplicar,
            ];
            $restante = round($restante - $aplicar, 2);
        }

        return $items;
    }

    /**
     * Registra un cobro (solo aplicable a factura interna). Si cubre facturas vencidas del cliente, puede reactivar servicios suspendidos por falta de pago.
     * Si el cobro es por una factura interna, el concepto se copia de la descripción del detalle de la factura.
     *
     * El número de recibo se asigna aquí de forma atómica (secuencia en BD); no debe enviarse en $data.
     *
     * Acepta:
     * - factura_interna_id + monto: cobro a una sola factura
     * - factura_interna_items: [{id, monto}, ...] para un cobro que aplica a varias facturas
     *
     * Regla fecha_pago: si la factura tiene fecha_pago configurada y la fecha del cobro es ANTERIOR a esa fecha,
     * se usa la fecha_pago de la factura en el cobro.
     */
    public function registrarCobro(array $data, ?int $usuarioId = null): Cobro
    {
        $this->avisosUltimoCobro = [];
        $items = $data['factura_interna_items'] ?? null;
        if (empty($items) && ! empty($data['factura_interna_id'])) {
            $items = [['id' => (int) $data['factura_interna_id'], 'monto' => (float) ($data['monto'] ?? 0)]];
        }
        $items = is_array($items) ? $items : [];

        $concepto = $data['concepto'] ?? null;
        if (empty($concepto) && ! empty($items)) {
            $ids = array_column($items, 'id');
            $conceptos = array_filter(array_map(fn ($id) => $this->conceptoCobroDesdeFactura($id), $ids));
            $concepto = \Illuminate\Support\Str::limit(implode(' | ', $conceptos), 500, '');
        }

        $fechaPagoFinal = $data['fecha_pago'];
        $primeraFactura = ! empty($items) ? FacturaInterna::find($items[0]['id']) : null;
        if ($primeraFactura && $primeraFactura->fecha_pago) {
            $fechaCobro = \Carbon\Carbon::parse($data['fecha_pago']);
            $fechaRefFactura = $primeraFactura->fecha_pago instanceof \Carbon\Carbon
                ? $primeraFactura->fecha_pago->copy()->startOfDay()
                : \Carbon\Carbon::parse($primeraFactura->fecha_pago)->startOfDay();
            if ($fechaCobro->copy()->startOfDay()->lt($fechaRefFactura)) {
                $fechaPagoFinal = \Carbon\Carbon::parse($primeraFactura->fecha_pago)->startOfDay();
            }
        }

        $montoTotal = (float) ($data['monto'] ?? 0);
        if (! empty($items)) {
            $montoTotal = array_sum(array_column($items, 'monto'));
        }

        $cobro = DB::transaction(function () use ($data, $usuarioId, $concepto, $fechaPagoFinal, $items, $montoTotal) {
            $idsFacturasPromesa = [];
            if (! empty($items)) {
                foreach ($items as $item) {
                    $fid = (int) ($item['id'] ?? $item['factura_interna_id'] ?? 0);
                    if ($fid > 0) {
                        $idsFacturasPromesa[] = $fid;
                    }
                }
                $idsFacturasPromesa = array_unique($idsFacturasPromesa);
                if ($idsFacturasPromesa !== []) {
                    PromesaPago::whereIn('factura_interna_id', $idsFacturasPromesa)->delete();
                }
            }

            $numeros = Cobro::reservarSiguientesNumerosRecibo(1);
            $numeroRecibo = $numeros[0];

            $primeraId = ! empty($items) ? (int) $items[0]['id'] : null;
            $cobro = Cobro::create([
                'cliente_id' => $data['cliente_id'],
                'factura_interna_id' => $primeraId,
                'monto' => $montoTotal,
                'fecha_pago' => $fechaPagoFinal,
                'forma_pago' => $data['forma_pago'] ?? 'efectivo',
                'numero_recibo' => $numeroRecibo,
                'referencia' => $data['referencia'] ?? null,
                'concepto' => $concepto,
                'observaciones' => $data['observaciones'] ?? null,
                'usuario_id' => $usuarioId,
            ]);

            foreach ($items as $item) {
                $fid = (int) ($item['id'] ?? $item['factura_interna_id'] ?? 0);
                $monto = (float) ($item['monto'] ?? 0);
                if ($fid > 0 && $monto > 0) {
                    $cobro->facturaInternas()->attach($fid, ['monto' => $monto]);
                }
            }

            foreach ($items as $item) {
                $fid = (int) ($item['id'] ?? $item['factura_interna_id'] ?? 0);
                if ($fid > 0) {
                    $factura = FacturaInterna::find($fid);
                    if ($factura) {
                        $factura->refresh();
                        $estadoPago = $factura->saldo_pendiente <= 0 ? 'pagado' : 'parcial';
                        $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, $estadoPago);
                        if ($factura->saldo_pendiente <= 0) {
                            $factura->update(['estado' => 'pagada']);
                        }
                    }
                }
            }

            $clienteIdCobro = (int) $data['cliente_id'];
            if (! empty($items)) {
                $cliente = Cliente::find($clienteIdCobro);
                if ($cliente) {
                    $this->recalcularCalificacionPagoCliente($cliente);
                }
            }

            return $cobro;
        });

        $cliente = Cliente::find($data['cliente_id']);
        if ($cliente) {
            try {
                $this->avisosUltimoCobro = $this->revisarActivacionServicios($cliente);
            } catch (Throwable $e) {
                Log::warning('[Cobro] Error al reactivar servicios en MikroTik', [
                    'cliente_id' => $cliente->cliente_id,
                    'error' => $e->getMessage(),
                ]);
                $this->avisosUltimoCobro = [
                    'El cobro se registró correctamente, pero no se pudo conectar al router MikroTik para reactivar el servicio. Quedó en cola de reintento.',
                ];
            }
        }

        $cobro->load(['cliente', 'facturaInternas', 'facturaInterna', 'usuario']);
        app(CobrosResumenService::class)->aplicarImpactoCobro($cobro, 1);

        try {
            app(\App\Services\Loyalty\PuntosService::class)->aplicarPuntosPorCobro(
                $cobro,
                ['created_by' => $usuarioId]
            );
        } catch (\Throwable $e) {
            Log::info('[Loyalty] Puntos por pago omitidos: '.$e->getMessage(), [
                'cliente_id' => $cobro->cliente_id,
                'cobro_id' => $cobro->id,
            ]);
        }

        try {
            app(\App\Services\Sorteo\SorteoService::class)->evaluarCobro($cobro, $usuarioId);
        } catch (\Throwable $e) {
            Log::info('[Sorteo] Ticket por cobro omitido: '.$e->getMessage(), [
                'cobro_id' => $cobro->id,
            ]);
        }

        try {
            app(\App\Services\WhatsApp\WhatsAppOutboundNotifier::class)->reciboPago($cobro);
        } catch (\Throwable $e) {
            Log::info('[WhatsApp] Recibo automático omitido: '.$e->getMessage(), [
                'cobro_id' => $cobro->id,
            ]);
        }

        return $cobro;
    }

    /**
     * Construye el concepto del cobro a partir de las descripciones del detalle de la factura interna.
     * Máximo 500 caracteres.
     */
    public function conceptoCobroDesdeFactura(?int $facturaInternaId): ?string
    {
        if (! $facturaInternaId) {
            return null;
        }
        $descripciones = FacturaInternaDetalle::where('factura_interna_id', $facturaInternaId)
            ->orderBy('id')
            ->pluck('descripcion')
            ->filter()
            ->values()
            ->all();
        if (empty($descripciones)) {
            return null;
        }
        $texto = implode(' / ', $descripciones);

        return \Illuminate\Support\Str::limit($texto, 500, '');
    }

    /**
     * Si el cliente tiene servicios suspendidos por falta de pago y ya no tiene facturas vencidas con saldo pendiente,
     * reactiva en BD y habilita PPPoE en MikroTik (igual que la acción manual «Activar servicio»).
     *
     * @return list<string> Avisos para mostrar al usuario si MikroTik no respondió.
     */
    public function revisarActivacionServicios(Cliente $cliente): array
    {
        $avisos = [];
        $facturasVencidasConSaldo = FacturaInterna::where('cliente_id', $cliente->cliente_id)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->where('fecha_vencimiento', '<', now()->toDateString())
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0);

        if ($facturasVencidasConSaldo->isEmpty()) {
            $servicios = $cliente->servicios()
                ->where('estado', Servicio::ESTADO_SUSPENDIDO)
                ->where('motivo_suspension', 'like', '%Falta de pago%')
                ->with('pool.router')
                ->get();

            if ($servicios->isEmpty()) {
                return $avisos;
            }

            $mikrotik = app(MikroTikService::class);

            foreach ($servicios as $servicio) {
                $servicio->activar();
                if ($servicio->usuario_pppoe && $servicio->pool?->router) {
                    $router = $servicio->pool->router;
                    $r = $mikrotik->setPppoeDisabledEnRouter($servicio, false);
                    if (! $r['success']) {
                        MikrotikOperacionPendiente::registrarSiFallo(
                            MikrotikOperacionPendiente::TIPO_PPPOE_DISABLED,
                            ['servicio_id' => $servicio->servicio_id, 'disabled' => false],
                            $r['error'] ?? 'Error',
                            'facturacion.registrar-cobro.reactivar'
                        );
                        $routerEtiqueta = $router->nombre ?: $router->ip;
                        $avisos[] = 'El cobro se registró y el servicio quedó activo en el sistema, pero no se pudo habilitar PPPoE en el router «'
                            .$routerEtiqueta.'»: '.($r['error'] ?? 'sin conexión').'. Quedó en cola de reintento automático.';
                    }
                }
            }
        }

        return $avisos;
    }

    /**
     * Suspende servicios de clientes con facturas internas emitidas vencidas y con saldo pendiente.
     * Se consideran vencidas las facturas cuya fecha_vencimiento ya pasó (se ejecuta el día de corte configurado).
     *
     * @param  bool  $dryRun  Si true, solo devuelve la lista sin suspender
     * @param  int|null  $nodoId  Si no es null, solo suspende servicios cuyo pool/router pertenece a ese nodo
     */
    public function suspenderPorFaltaPago(bool $dryRun = false, ?int $nodoId = null): array
    {
        $fechaLimite = now()->toDateString();

        $facturasVencidas = FacturaInterna::whereIn('estado', ['pendiente', 'emitida'])
            ->where('fecha_vencimiento', '<', $fechaLimite)
            ->with(['cliente.servicios.pool.router'])
            ->get()
            ->filter(fn (FacturaInterna $f) => $f->saldo_pendiente > 0);

        $suspendidos = [];
        foreach ($facturasVencidas as $factura) {
            if (PromesaPago::where('factura_interna_id', $factura->id)
                ->where('vencimiento_at', '>', now())
                ->exists()) {
                continue;
            }
            $cliente = $factura->cliente;
            foreach ($cliente->servicios as $servicio) {
                if ($nodoId !== null) {
                    $servicio->loadMissing('pool.router');
                    $nid = (int) ($servicio->pool?->router?->nodo_id ?? 0);
                    if ($nid !== $nodoId) {
                        continue;
                    }
                }
                if ($servicio->estaActivo()) {
                    if (! $dryRun) {
                        $servicio->suspender('Falta de pago - Factura vencida');
                    }
                    $suspendidos[] = [
                        'servicio_id' => $servicio->servicio_id,
                        'cliente_id' => $cliente->cliente_id,
                        'factura_id' => $factura->id,
                    ];
                }
            }
        }

        return $suspendidos;
    }

    /**
     * Reactiva servicios suspendidos por falta de pago al registrar una promesa de pago.
     *
     * @return Collection<int, Servicio>
     */
    public function activarServiciosTrasPromesaDePago(Cliente $cliente): Collection
    {
        $reactivados = collect();
        $servicios = $cliente->servicios()
            ->where('estado', Servicio::ESTADO_SUSPENDIDO)
            ->where('motivo_suspension', 'like', '%Falta de pago%')
            ->with('pool.router')
            ->get();
        foreach ($servicios as $servicio) {
            $servicio->activar();
            $reactivados->push($servicio);
        }

        return $reactivados;
    }

    /**
     * Promesas cuya fecha/hora ya venció: si la factura sigue con saldo, suspende servicios activos y elimina la promesa.
     *
     * @return array<int, array{servicio_id: int, cliente_id: int}>
     */
    public function procesarPromesasVencidas(bool $dryRun = false): array
    {
        $suspendidos = [];
        $promesas = PromesaPago::with(['facturaInterna.cliente.servicios'])
            ->where('vencimiento_at', '<=', now())
            ->get();

        foreach ($promesas as $promesa) {
            $factura = $promesa->facturaInterna;
            if (! $factura) {
                if (! $dryRun) {
                    $promesa->delete();
                }

                continue;
            }
            $factura->refresh();
            if ($factura->saldo_pendiente <= 0) {
                if (! $dryRun) {
                    $promesa->delete();
                }

                continue;
            }
            $cliente = $factura->cliente;
            if (! $cliente) {
                if (! $dryRun) {
                    $promesa->delete();
                }

                continue;
            }
            foreach ($cliente->servicios as $servicio) {
                if ($servicio->estaActivo()) {
                    if (! $dryRun) {
                        $servicio->suspender('Falta de pago - Promesa de pago vencida');
                    }
                    $suspendidos[] = [
                        'servicio_id' => $servicio->servicio_id,
                        'cliente_id' => $cliente->cliente_id,
                        'factura_id' => $factura->id,
                    ];
                }
            }
            if (! $dryRun) {
                $promesa->delete();
            }
        }

        return $suspendidos;
    }

    /**
     * Genera una factura interna con un solo ítem: saldo pendiente de otra factura (por pago parcial).
     */
    public function generarFacturaPorSaldoRestante(Cliente $cliente, int $facturaOrigenId, string $tipoOrigen, float $montoRestante, ?int $usuarioId = null): FacturaInterna
    {
        $diasVencimiento = FacturacionParametro::diasVencimientoFactura();
        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $periodoDesde = now()->startOfMonth()->toDateString();
        $periodoHasta = now()->endOfMonth()->toDateString();
        $fechaEmision = now()->toDateString();
        $fechaVencimiento = now()->addDays($diasVencimiento)->toDateString();

        $etiqueta = $tipoOrigen === 'electronica' ? 'Factura electrónica' : 'Factura interna';
        $descripcion = sprintf('Saldo pendiente - %s #%s', $etiqueta, $facturaOrigenId);

        return DB::transaction(function () use ($cliente, $montoRestante, $fechaEmision, $fechaVencimiento, $periodoDesde, $periodoHasta, $impuestoExento, $usuarioId, $descripcion) {
            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'periodo_desde' => $periodoDesde,
                'periodo_hasta' => $periodoHasta,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento,
                'estado' => 'emitida',
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => $montoRestante,
                'total_impuestos' => 0,
                'total' => $montoRestante,
                'observaciones' => $descripcion,
            ]);

            FacturaInternaDetalle::create([
                'factura_interna_id' => $factura->id,
                'impuesto_id' => $impuestoExento?->id,
                'servicio_id' => null,
                'descripcion' => $descripcion,
                'cantidad' => 1,
                'precio_unitario' => $montoRestante,
                'subtotal' => $montoRestante,
                'porcentaje_impuesto' => 0,
                'monto_impuesto' => 0,
                'total' => $montoRestante,
            ]);

            return $factura->fresh(['detalles', 'cliente']);
        });
    }

    /**
     * Genera una factura interna pendiente por cobro vinculado a un ticket (un detalle sin servicio).
     */
    public function generarFacturaInternaPorCobroTicket(Cliente $cliente, Ticket $ticket, float $monto, ?int $usuarioId = null): FacturaInterna
    {
        $monto = round($monto, 2);
        if ($monto < 1) {
            throw new \InvalidArgumentException('El monto debe ser mayor a cero.');
        }
        if ($ticket->factura_interna_id) {
            throw new \InvalidArgumentException('Este ticket ya tiene una factura interna registrada.');
        }

        $diasVencimiento = FacturacionParametro::diasVencimientoFactura();
        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $ticket->loadMissing('ticketAsunto');

        $esServicioEspecial = $ticket->esFacturaServicioEspecial();

        $periodoDesde = $esServicioEspecial ? null : now()->startOfMonth()->toDateString();
        $periodoHasta = $esServicioEspecial ? null : now()->endOfMonth()->toDateString();
        $fechaEmision = now()->toDateString();
        $fechaVencimiento = $esServicioEspecial ? null : now()->addDays($diasVencimiento)->toDateString();

        $asuntoNombre = $ticket->ticketAsunto?->nombre ?? 'Ticket';
        $descripcionLinea = sprintf('Cobro ticket #%d — %s', $ticket->id, $asuntoNombre);
        $observaciones = $esServicioEspecial
            ? sprintf('Factura servicio especial — ticket #%d (%s)', $ticket->id, $asuntoNombre)
            : sprintf('Factura por cobro de ticket #%d', $ticket->id);

        $factura = DB::transaction(function () use ($cliente, $ticket, $monto, $fechaEmision, $fechaVencimiento, $periodoDesde, $periodoHasta, $impuestoExento, $usuarioId, $descripcionLinea, $observaciones, $esServicioEspecial) {
            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'tipo_factura' => $esServicioEspecial
                    ? FacturaInterna::TIPO_SERVICIO_ESPECIAL
                    : FacturaInterna::TIPO_SERVICIO,
                'periodo_desde' => $periodoDesde,
                'periodo_hasta' => $periodoHasta,
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento,
                'fecha_pago' => null,
                'estado' => 'pendiente',
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => 0,
                'total_impuestos' => 0,
                'total' => 0,
                'descuento' => 0,
                'observaciones' => $observaciones,
            ]);

            $calc = FacturaDetalle::calcularDesdePrecio(1, $monto, $impuestoExento);

            FacturaInternaDetalle::create([
                'factura_interna_id' => $factura->id,
                'impuesto_id' => $impuestoExento?->id,
                'servicio_id' => null,
                'descripcion' => $descripcionLinea,
                'cantidad' => 1,
                'precio_unitario' => $monto,
                'subtotal' => $calc['subtotal'],
                'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                'monto_impuesto' => $calc['monto_impuesto'],
                'total' => $calc['total'],
            ]);

            $factura->update([
                'subtotal' => $calc['subtotal'],
                'total_impuestos' => $calc['monto_impuesto'],
                'total' => $calc['total'],
            ]);

            $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pendiente');

            $ticket->update([
                'factura_interna_id' => $factura->id,
                'monto_cobro_ticket' => $monto,
            ]);

            return $factura->fresh(['detalles', 'cliente']);
        });

        $this->sincronizarResumenPorFactura($factura);
        $this->avisarWhatsAppFactura($factura);

        return $factura;
    }

    /**
     * Suma monto al saldo a favor del primer servicio asociado a la factura o del cliente.
     */
    public function sumarSaldoAFavorCliente(int $clienteId, float $monto, ?int $facturaInternaId = null): void
    {
        $servicioId = $this->resolverServicioIdSaldoAFavor($clienteId, $facturaInternaId);
        if ($servicioId && $monto > 0) {
            Servicio::where('servicio_id', $servicioId)->increment('saldo_a_favor', $monto);
        }
    }

    /**
     * Descuenta saldo a favor al revertir un cobro que lo había generado (mínimo 0).
     */
    public function descontarSaldoAFavorCliente(int $clienteId, float $monto, ?int $facturaInternaId = null): void
    {
        $servicioId = $this->resolverServicioIdSaldoAFavor($clienteId, $facturaInternaId);
        if (! $servicioId || $monto <= 0.009) {
            return;
        }

        $servicio = Servicio::find($servicioId);
        if (! $servicio) {
            return;
        }

        $nuevo = max(0, round((float) $servicio->saldo_a_favor - $monto, 2));
        $servicio->update(['saldo_a_favor' => $nuevo]);
    }

    private function resolverServicioIdSaldoAFavor(int $clienteId, ?int $facturaInternaId = null): ?int
    {
        $servicioId = null;
        if ($facturaInternaId) {
            $servicioId = FacturaInternaDetalle::where('factura_interna_id', $facturaInternaId)
                ->whereNotNull('servicio_id')
                ->value('servicio_id');
        }
        if (! $servicioId) {
            $servicioId = Servicio::where('cliente_id', $clienteId)->value('servicio_id');
        }

        return $servicioId ? (int) $servicioId : null;
    }

    /**
     * Monto de saldo a favor que generó este cobro al registrarse (cobro adelantado o exceso sobre factura).
     */
    public function montoSaldoFavorGeneradoPorCobro(Cobro $cobro): float
    {
        $cobro->loadMissing(['facturaInternas', 'facturaInterna']);
        $monto = (float) $cobro->monto;

        if ($cobro->facturaInternas->isEmpty()) {
            if (! $cobro->factura_interna_id) {
                return round($monto, 2);
            }

            $factura = $cobro->facturaInterna;
            if (! $factura) {
                return 0.0;
            }

            return $this->calcularExcesoSaldoFavorEnFactura($factura, $monto, (int) $cobro->id);
        }

        $saldoFavor = 0.0;
        foreach ($cobro->facturaInternas as $factura) {
            $pivotMonto = (float) ($factura->pivot->monto ?? 0);
            $saldoFavor += $this->calcularExcesoSaldoFavorEnFactura($factura, $pivotMonto, (int) $cobro->id);
        }

        $sumaPivot = (float) $cobro->facturaInternas->sum(fn ($f) => (float) ($f->pivot->monto ?? 0));
        if ($monto > $sumaPivot + 0.009) {
            $saldoFavor += round($monto - $sumaPivot, 2);
        }

        return round($saldoFavor, 2);
    }

    private function calcularExcesoSaldoFavorEnFactura(FacturaInterna $factura, float $montoCobro, int $cobroId): float
    {
        if ($montoCobro <= 0.009) {
            return 0.0;
        }

        $otrosCobros = (float) DB::table('cobro_factura_interna')
            ->where('factura_interna_id', $factura->id)
            ->where('cobro_id', '!=', $cobroId)
            ->sum('monto');
        $otrosCobros = min((float) $factura->total, $otrosCobros);
        $notas = $factura->monto_notas_credito;
        $saldoAntes = max(0, round((float) $factura->total - $otrosCobros - $notas, 2));
        $aplicado = min($montoCobro, $saldoAntes);

        return max(0, round($montoCobro - $aplicado, 2));
    }

    /**
     * Al editar una factura ya cobrada y quitar líneas, el excedente pagado de esas líneas pasa a saldo a favor.
     *
     * @param  Collection<int, FacturaInternaDetalle>  $detallesEliminados
     */
    public function aplicarSaldoFavorPorDetallesEliminadosEnFacturaCobrada(
        FacturaInterna $factura,
        Collection $detallesEliminados,
        float $montoCobradoAntes,
        float $totalNuevo,
        int $clienteId,
    ): float {
        if ($detallesEliminados->isEmpty()) {
            return 0.0;
        }

        $exceso = max(0, round($montoCobradoAntes - $totalNuevo, 2));
        if ($exceso <= 0.009) {
            return 0.0;
        }

        $eliminadosFacturables = $detallesEliminados->filter(
            fn (FacturaInternaDetalle $d) => (float) $d->total > 0.009
                && $d->descripcion !== 'Saldo a favor aplicado'
        );
        $montoEliminado = round((float) $eliminadosFacturables->sum(fn (FacturaInternaDetalle $d) => (float) $d->total), 2);
        if ($montoEliminado <= 0.009) {
            return 0.0;
        }

        $montoAFavor = min($montoEliminado, $exceso);
        $aplicado = 0.0;

        foreach ($eliminadosFacturables as $detalle) {
            if ($aplicado >= $montoAFavor - 0.009) {
                break;
            }
            $parte = min((float) $detalle->total, $montoAFavor - $aplicado);
            $parte = round($parte, 2);
            if ($parte <= 0.009) {
                continue;
            }
            if ($detalle->servicio_id) {
                Servicio::where('servicio_id', $detalle->servicio_id)->increment('saldo_a_favor', $parte);
            } else {
                $this->sumarSaldoAFavorCliente($clienteId, $parte, $factura->id);
            }
            $aplicado += $parte;
        }

        return round($aplicado, 2);
    }

    /**
     * Tras eliminar una factura interna: si el cliente no tiene otra factura interna con saldo pendiente,
     * actualiza estado_pago a 'pagado' en los servicios que estaban en esa factura.
     *
     * @param  array<int>  $servicioIds  Servicio IDs que estaban en la factura eliminada.
     */
    public function revisarEstadoPagoServiciosTrasEliminarFacturaInterna(int $clienteId, array $servicioIds): void
    {
        if (empty($servicioIds)) {
            return;
        }

        $tieneOtraPendiente = FacturaInterna::where('cliente_id', $clienteId)
            ->get()
            ->contains(fn (FacturaInterna $f) => $f->saldo_pendiente > 0);

        if (! $tieneOtraPendiente) {
            Servicio::whereIn('servicio_id', $servicioIds)->update(['estado_pago' => 'pagado']);
        }
    }

    /**
     * Recalcula la calificación de pago del cliente según el porcentaje de cobros pagados a fecha.
     * Excelente: 100% a fecha; Bueno: >= 50% a fecha; Malo: < 50% a fecha.
     * Si no tiene cobros con factura, deja calificacion_pago en null.
     */
    public function recalcularCalificacionPagoCliente(Cliente $cliente): void
    {
        $cobros = Cobro::where('cliente_id', $cliente->cliente_id)
            ->whereHas('facturaInternas')
            ->with('facturaInternas')
            ->get();

        $total = $cobros->count();
        if ($total === 0) {
            $cliente->update(['calificacion_pago' => null]);

            return;
        }

        $aTiempo = $cobros->filter(function (Cobro $cobro) {
            $factura = $cobro->facturaInternas->first();
            if (! $factura || ! $factura->fecha_vencimiento) {
                return false;
            }
            $fechaPago = $cobro->fecha_pago instanceof \DateTimeInterface
                ? Carbon::parse($cobro->fecha_pago)->startOfDay()
                : Carbon::parse($cobro->fecha_pago)->startOfDay();
            $venc = $factura->fecha_vencimiento instanceof Carbon
                ? $factura->fecha_vencimiento->copy()->startOfDay()
                : Carbon::parse($factura->fecha_vencimiento)->startOfDay();

            return $fechaPago->lte($venc);
        })->count();

        $porcentaje = $total > 0 ? ($aTiempo / $total) * 100 : 0;

        $calificacion = match (true) {
            $porcentaje >= 100 => Cliente::CALIFICACION_EXCELENTE,
            $porcentaje >= 50 => Cliente::CALIFICACION_BUENO,
            default => Cliente::CALIFICACION_MALO,
        };

        $cliente->update(['calificacion_pago' => $calificacion]);
    }

    /**
     * Elimina un cobro y revierte el estado de las facturas/servicios asociados.
     */
    public function eliminarCobro(Cobro $cobro): float
    {
        $clienteId = $cobro->cliente_id;
        $cobro->load(['facturaInternas', 'facturaInterna']);
        $montoSaldoFavor = $this->montoSaldoFavorGeneradoPorCobro($cobro);
        $facturaReferenciaId = $cobro->facturaInternas->first()?->id ?? $cobro->factura_interna_id;

        $facturaIds = $cobro->facturaInternas()->pluck('factura_interna_id')->unique()->all();
        if (empty($facturaIds) && $cobro->factura_interna_id) {
            $facturaIds = [$cobro->factura_interna_id];
        }

        $fechaPagoCobro = Carbon::parse($cobro->fecha_pago);

        DB::transaction(function () use ($cobro, $facturaIds, $clienteId, $montoSaldoFavor, $facturaReferenciaId, $fechaPagoCobro) {
            app(CobrosResumenService::class)->aplicarImpactoCobro($cobro, -1);

            if ($montoSaldoFavor > 0.009) {
                $this->descontarSaldoAFavorCliente(
                    (int) $clienteId,
                    $montoSaldoFavor,
                    $facturaReferenciaId ? (int) $facturaReferenciaId : null,
                );
            }

            $cobro->delete();
            try {
                app(\App\Services\Sorteo\SorteoService::class)->anularPorCobro($cobro, null);
            } catch (\Throwable $e) {
                Log::info('[Sorteo] Anulación de ticket omitida: '.$e->getMessage(), [
                    'cobro_id' => $cobro->id,
                ]);
            }
            app(CobrosResumenService::class)->sincronizarCobradoPorFechaPago($fechaPagoCobro);

            foreach ($facturaIds as $fid) {
                $factura = FacturaInterna::find($fid);
                if ($factura) {
                    $factura->refresh();
                    $saldo = $factura->saldoContable();
                    $estadoPago = $saldo <= 0 ? 'pagado' : ($saldo >= (float) $factura->total ? 'pendiente' : 'parcial');
                    $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, $estadoPago);
                    if ($saldo > 0 && $factura->estado === 'pagada') {
                        $factura->update(['estado' => 'emitida']);
                    }
                }
            }
        });

        $cliente = Cliente::find($clienteId);
        if ($cliente) {
            $this->recalcularCalificacionPagoCliente($cliente);
        }

        return $montoSaldoFavor;
    }

    /**
     * Actualiza estado_pago de todos los servicios asociados a una factura interna (vía sus detalles).
     */
    public function actualizarEstadoPagoServiciosDeFacturaInterna(int $facturaInternaId, string $estadoPago): void
    {
        $servicioIds = FacturaInternaDetalle::where('factura_interna_id', $facturaInternaId)
            ->whereNotNull('servicio_id')
            ->pluck('servicio_id')
            ->unique()
            ->values()
            ->all();

        if (! empty($servicioIds)) {
            Servicio::whereIn('servicio_id', $servicioIds)->update(['estado_pago' => $estadoPago]);
        }
    }

    /**
     * Cobro del mes por cancelación: días usados hasta la fecha de cancelación (inclusive).
     * Si la instalación es del mismo mes, cuenta desde esa fecha; si no, desde el día 1.
     *
     * @return array{monto: float, dias_usados: int, dias_en_mes: int, periodo_desde: Carbon, periodo_hasta: Carbon}
     */
    public static function detalleProrrateoCancelacionMes(
        Carbon $fechaCancelacion,
        float $precioPlan,
        ?Carbon $fechaInstalacion = null
    ): array {
        $hasta = $fechaCancelacion->copy()->startOfDay();
        $desde = $hasta->copy()->startOfMonth();

        if ($fechaInstalacion !== null) {
            $instalacion = $fechaInstalacion->copy()->startOfDay();
            if ($instalacion->lte($hasta) && $instalacion->isSameMonth($hasta)) {
                $desde = $instalacion;
            }
        }

        $diasEnMes = $hasta->daysInMonth;
        $diasUsados = max(0, (int) $desde->diffInDays($hasta) + 1);
        if ($diasEnMes <= 0 || $diasUsados <= 0 || $precioPlan <= 0) {
            $monto = 0.0;
        } else {
            $raw = $precioPlan * $diasUsados / $diasEnMes;
            $monto = (float) (ceil($raw / self::SALTO_REDONDEO) * self::SALTO_REDONDEO);
        }

        return [
            'monto' => $monto,
            'dias_usados' => $diasUsados,
            'dias_en_mes' => $diasEnMes,
            'periodo_desde' => $desde,
            'periodo_hasta' => $hasta,
        ];
    }

    /**
     * Cobro del mes por cancelación: días usados (desde instalación si es este mes, si no desde el día 1).
     */
    public static function calcularMontoProrrateoCancelacionMes(
        Carbon $fechaCancelacion,
        float $precioPlan,
        ?Carbon $fechaInstalacion = null
    ): float {
        return self::detalleProrrateoCancelacionMes($fechaCancelacion, $precioPlan, $fechaInstalacion)['monto'];
    }

    /**
     * Factura interna pendiente por cancelación de servicio (un ítem con el prorrateo del mes).
     */
    public function generarFacturaInternaPorCancelacionServicio(
        Servicio $servicio,
        Carbon $fechaCancelacion,
        float $monto,
        ?int $usuarioId = null
    ): FacturaInterna {
        $servicio->loadMissing(['plan', 'cliente']);
        if (! $servicio->cliente) {
            throw new \InvalidArgumentException('El servicio no tiene cliente asociado.');
        }
        if ($monto < 0) {
            throw new \InvalidArgumentException('El monto no puede ser negativo.');
        }

        $diasVencimiento = FacturacionParametro::diasVencimientoFactura();
        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $impuestoPlan = $this->resolverImpuestoPlanes();
        $cliente = $servicio->cliente;
        $detalle = self::detalleProrrateoCancelacionMes(
            $fechaCancelacion,
            (float) ($servicio->plan?->precio ?? $monto),
            $servicio->fecha_instalacion ? Carbon::parse($servicio->fecha_instalacion) : null
        );
        $inicioPeriodo = $detalle['periodo_desde'];
        $nombrePlan = $servicio->plan?->nombre ?? 'N/A';
        $precioTexto = $servicio->facturaEnDolares()
            ? self::textoPrecioFactura($servicio, $monto)
            : number_format($monto, 0, ',', '.').' Gs.';
        $descripcion = sprintf(
            'Cancelación — %s — prorr. %s a %s (%d/%d días) — %s',
            $nombrePlan,
            $inicioPeriodo->format('d/m/Y'),
            $fechaCancelacion->format('d/m/Y'),
            $detalle['dias_usados'],
            $detalle['dias_en_mes'],
            $precioTexto
        );

        $factura = DB::transaction(function () use ($servicio, $cliente, $fechaCancelacion, $inicioPeriodo, $monto, $diasVencimiento, $impuestoExento, $impuestoPlan, $usuarioId, $descripcion) {
            $fechaEmision = now()->toDateString();
            $fechaVencimiento = now()->addDays($diasVencimiento)->toDateString();

            $factura = FacturaInterna::create([
                'cliente_id' => $cliente->cliente_id,
                'periodo_desde' => $inicioPeriodo->toDateString(),
                'periodo_hasta' => $fechaCancelacion->toDateString(),
                'fecha_emision' => $fechaEmision,
                'fecha_vencimiento' => $fechaVencimiento,
                'estado' => 'pendiente',
                'moneda' => 'PYG',
                'usuario_id' => $usuarioId,
                'subtotal' => 0,
                'total_impuestos' => 0,
                'total' => 0,
                'descuento' => 0,
                'observaciones' => sprintf(
                    'Factura por cancelación de servicio #%d — %s a %s',
                    $servicio->servicio_id,
                    $inicioPeriodo->format('d/m/Y'),
                    $fechaCancelacion->format('d/m/Y')
                ),
            ]);

            $calc = FacturaDetalle::calcularDesdePrecioIvaIncluido(1, $monto, $impuestoPlan);

            FacturaInternaDetalle::create([
                'factura_interna_id' => $factura->id,
                'impuesto_id' => $impuestoPlan?->id,
                'servicio_id' => $servicio->servicio_id,
                'descripcion' => $descripcion,
                'cantidad' => 1,
                'precio_unitario' => $monto,
                'subtotal' => $calc['subtotal'],
                'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                'monto_impuesto' => $calc['monto_impuesto'],
                'total' => $calc['total'],
            ]);

            $subtotal = $calc['subtotal'];
            $totalImpuestos = $calc['monto_impuesto'];
            $total = $calc['total'];
            $serviciosCol = collect([$servicio]);
            $aplicadoSaldo = $this->aplicarSaldoAFavorEnFactura($factura, $serviciosCol, $subtotal, $totalImpuestos, $total, $impuestoExento);
            $this->finalizarTotalesTrasSaldoFavor($factura, $subtotal, $totalImpuestos, $total, $aplicadoSaldo >= $total - 0.009);
            $this->imputarCobrosLibresAFactura($factura, $aplicadoSaldo);

            return $factura->fresh(['detalles', 'cliente']);
        });

        $this->sincronizarResumenPorFactura($factura);
        $this->avisarWhatsAppFactura($factura);

        return $factura;
    }

    /**
     * Prorrateo por cambio de plan en el mes: plan anterior del día 1 al día anterior al cambio;
     * plan nuevo desde el día del cambio hasta fin de mes (sin solapar el día del cambio).
     *
     * @return array{dias_plan_anterior: int, dias_plan_nuevo: int, dias_en_mes: int, monto_plan_anterior: float, monto_plan_nuevo: float}
     */
    public static function calcularMontosProrrateoCambioPlan(Carbon $fechaCambio, float $precioPlanViejo, float $precioPlanNuevo): array
    {
        $fechaCambio = $fechaCambio->copy()->startOfDay();
        $diasEnMes = $fechaCambio->daysInMonth;
        $diaCambio = $fechaCambio->day;
        $diasPlanAnterior = max(0, $diaCambio - 1);
        $diasPlanNuevo = max(0, $diasEnMes - $diasPlanAnterior);

        $rawAnterior = $diasEnMes > 0 ? ($precioPlanViejo * $diasPlanAnterior / $diasEnMes) : 0.0;
        $rawNuevo = $diasEnMes > 0 ? ($precioPlanNuevo * $diasPlanNuevo / $diasEnMes) : 0.0;

        return [
            'dias_plan_anterior' => $diasPlanAnterior,
            'dias_plan_nuevo' => $diasPlanNuevo,
            'dias_en_mes' => $diasEnMes,
            'monto_plan_anterior' => (float) (ceil($rawAnterior / self::SALTO_REDONDEO) * self::SALTO_REDONDEO),
            'monto_plan_nuevo' => (float) (ceil($rawNuevo / self::SALTO_REDONDEO) * self::SALTO_REDONDEO),
        ];
    }

    /**
     * Diferencia a cobrar cuando el mes completo ya está pago y el plan sube:
     * solo el extra del plan nuevo por los días que faltan.
     *
     * @return array{monto: float, dias_plan_nuevo: int, dias_en_mes: int}
     */
    public static function calcularMontoRestanteSubaPlan(Carbon $fechaCambio, float $precioPlanViejo, float $precioPlanNuevo): array
    {
        $pror = self::calcularMontosProrrateoCambioPlan($fechaCambio, $precioPlanViejo, $precioPlanNuevo);
        $delta = max(0, $precioPlanNuevo - $precioPlanViejo);
        $raw = $pror['dias_en_mes'] > 0 ? ($delta * $pror['dias_plan_nuevo'] / $pror['dias_en_mes']) : 0.0;

        return [
            'monto' => (float) (ceil($raw / self::SALTO_REDONDEO) * self::SALTO_REDONDEO),
            'dias_plan_nuevo' => $pror['dias_plan_nuevo'],
            'dias_en_mes' => $pror['dias_en_mes'],
        ];
    }

    /**
     * Qué factura corresponde al confirmar un cambio de plan.
     *
     * @return 'omitir_dia1'|'omitir_baja_pagada'|'crear_restante'|'editar'|'crear'
     */
    public static function accionFacturaCambioPlan(
        int $dia,
        bool $mesCompletoPagado,
        float $precioAnterior,
        float $precioNuevo,
        bool $hayFacturaImpaga,
    ): string {
        if ($dia < self::DIA_PRORRATEO_CAMBIO_PLAN) {
            return 'omitir_dia1';
        }

        $sube = $precioNuevo > $precioAnterior + 0.00001;
        $baja = $precioNuevo < $precioAnterior - 0.00001;
        if ($mesCompletoPagado && $baja) {
            return 'omitir_baja_pagada';
        }
        if ($mesCompletoPagado && $sube) {
            return 'crear_restante';
        }
        if ($hayFacturaImpaga) {
            return 'editar';
        }

        return 'crear';
    }

    /**
     * Factura interna del mes en estado pendiente y sin cobros aplicados (actualizable).
     */
    public function buscarFacturaInternaPendienteMesSinCobros(int $clienteId, Carbon $referenciaMes): ?FacturaInterna
    {
        $ini = $referenciaMes->copy()->startOfMonth()->toDateString();
        $fin = $referenciaMes->copy()->endOfMonth()->toDateString();

        $facturas = FacturaInterna::query()
            ->where('cliente_id', $clienteId)
            ->where('estado', 'pendiente')
            ->where('periodo_desde', '<=', $fin)
            ->where('periodo_hasta', '>=', $ini)
            ->orderByDesc('id')
            ->get();

        foreach ($facturas as $factura) {
            if ((float) $factura->monto_pagado < 0.00001) {
                return $factura;
            }
        }

        return null;
    }

    /**
     * Factura pendiente y sin cobros del servicio en el mes.
     * Prefiere la del mes completo (día 1 al último).
     */
    public function buscarFacturaMesServicioSinCobros(int $clienteId, int $servicioId, Carbon $referenciaMes): ?FacturaInterna
    {
        if ($clienteId <= 0 || $servicioId <= 0) {
            return null;
        }

        $ini = $referenciaMes->copy()->startOfMonth()->toDateString();
        $fin = $referenciaMes->copy()->endOfMonth()->toDateString();

        $facturas = FacturaInterna::query()
            ->where('cliente_id', $clienteId)
            ->where('estado', 'pendiente')
            ->where('periodo_desde', '<=', $fin)
            ->where('periodo_hasta', '>=', $ini)
            ->whereHas('detalles', fn ($q) => $q->where('servicio_id', $servicioId))
            ->orderByDesc('id')
            ->get();

        $candidatas = $facturas->filter(fn (FacturaInterna $factura) => (float) $factura->monto_pagado < 0.00001)->values();
        $mesCompleto = $candidatas->first(function (FacturaInterna $factura) use ($ini, $fin) {
            return $factura->periodo_desde?->toDateString() === $ini
                && $factura->periodo_hasta?->toDateString() === $fin;
        });

        return $mesCompleto ?? $candidatas->first();
    }

    /**
     * Qué hacer con la factura al cambiar de plan.
     * El día 1 no prorratea. Del 2 a fin de mes crea el prorrateo, salvo que el mes
     * completo ya esté pago y el plan baje. Si sube y el mes está pago, factura solo la diferencia.
     *
     * @return array{accion: string, factura: ?FacturaInterna, dia: int}
     */
    public function decidirFacturaCambioPlan(
        int $clienteId,
        int $servicioId,
        Carbon $fecha,
        float $precioAnterior = 0,
        float $precioNuevo = 0,
    ): array {
        $factura = $this->buscarFacturaMesServicioSinCobros($clienteId, $servicioId, $fecha);
        $pagadoCompleto = $this->mesCompletoDelServicioEstaPagado($clienteId, $servicioId, $fecha);
        $accion = self::accionFacturaCambioPlan(
            (int) $fecha->copy()->startOfDay()->day,
            $pagadoCompleto,
            $precioAnterior,
            $precioNuevo,
            $factura !== null,
        );

        return [
            'accion' => $accion,
            'factura' => $accion === 'editar' ? $factura : null,
            'dia' => self::DIA_PRORRATEO_CAMBIO_PLAN,
        ];
    }

    /**
     * Hay una factura pagada que cubre el mes entero (día 1 al último).
     * Es el pago adelantado del mes completo: no alcanza una factura prorrateada de instalación.
     */
    public function mesCompletoDelServicioEstaPagado(int $clienteId, int $servicioId, Carbon $referenciaMes): bool
    {
        if ($clienteId <= 0 || $servicioId <= 0) {
            return false;
        }

        $ini = $referenciaMes->copy()->startOfMonth()->toDateString();
        $fin = $referenciaMes->copy()->endOfMonth()->toDateString();

        return FacturaInterna::query()
            ->where('cliente_id', $clienteId)
            ->where('estado', 'pagada')
            ->whereDate('periodo_desde', '<=', $ini)
            ->whereDate('periodo_hasta', '>=', $fin)
            ->where(function ($q) {
                $q->whereNull('tipo_factura')
                    ->orWhere('tipo_factura', '!=', FacturaInterna::TIPO_SERVICIO_ESPECIAL);
            })
            ->whereHas('detalles', fn ($q) => $q->where('servicio_id', $servicioId))
            ->exists();
    }

    /**
     * El servicio ya tiene una factura pagada que cubre el mes del cambio.
     */
    public function mesDelServicioEstaPagado(int $clienteId, int $servicioId, Carbon $referenciaMes): bool
    {
        if ($clienteId <= 0 || $servicioId <= 0) {
            return false;
        }

        $ini = $referenciaMes->copy()->startOfMonth()->toDateString();
        $fin = $referenciaMes->copy()->endOfMonth()->toDateString();

        return FacturaInterna::query()
            ->where('cliente_id', $clienteId)
            ->where('estado', 'pagada')
            ->where('periodo_desde', '<=', $fin)
            ->where('periodo_hasta', '>=', $ini)
            ->whereHas('detalles', fn ($q) => $q->where('servicio_id', $servicioId))
            ->exists();
    }

    private function recalcularTotalesFacturaInternaDesdeDetalles(FacturaInterna $factura): void
    {
        $detalles = FacturaInternaDetalle::where('factura_interna_id', $factura->id)->get();
        $subtotal = 0.0;
        $totalImpuestos = 0.0;
        $sumaTotalesLineas = 0.0;
        foreach ($detalles as $d) {
            $subtotal += (float) $d->subtotal;
            $totalImpuestos += (float) $d->monto_impuesto;
            $sumaTotalesLineas += (float) $d->total;
        }
        $descuento = (float) ($factura->descuento ?? 0);
        $factura->update([
            'subtotal' => $subtotal,
            'total_impuestos' => $totalImpuestos,
            'total' => max(0, $sumaTotalesLineas - $descuento),
        ]);
    }

    /**
     * Del día 2 a fin de mes crea la factura prorrateada.
     * Si el mes completo ya está pago y el plan baja, no emite nada.
     * Si el mes completo ya está pago y el plan sube, emite solo la diferencia de los días que faltan.
     * El día 1 no prorratea: el mes en curso entra completo en la factura del 1 del mes siguiente.
     *
     * @param  bool  $generarFacturaProrrateo  Si es false, no se crea ni ajusta factura (p. ej. decisión del operador).
     * @return string Fragmento para concatenar al mensaje de éxito (puede estar vacío).
     */
    public function registrarPostCambioPlanServicio(Servicio $servicio, Plan $planAnterior, ?int $usuarioId, bool $generarFacturaProrrateo = true): string
    {
        $servicio->loadMissing(['plan', 'cliente']);
        $fechaCambio = Carbon::now()->startOfDay();

        $precioViejo = $planAnterior->precioFacturable()['guaranies'];
        $precioNuevo = ($servicio->plan ?? $planAnterior)->precioFacturable()['guaranies'];
        $mismoPrecioPlan = abs($precioViejo - $precioNuevo) < 0.00001;
        $pror = self::calcularMontosProrrateoCambioPlan($fechaCambio, $precioViejo, $precioNuevo);
        if ($mismoPrecioPlan) {
            // Si el precio no cambia, no corresponde facturar prorrateo por cambio de plan.
            $pror['monto_plan_anterior'] = 0.0;
            $pror['monto_plan_nuevo'] = 0.0;
        }

        $nombreViejo = $planAnterior->nombre ?? 'N/A';
        $nombreNuevo = $servicio->plan?->nombre ?? 'N/A';
        $inicioMes = $fechaCambio->copy()->startOfMonth();
        $finMes = $fechaCambio->copy()->endOfMonth();

        $impuestoExento = Impuesto::where('codigo', 'EXENTO')->first() ?? Impuesto::first();
        $impuestoPlan = $this->resolverImpuestoPlanes();
        $mensajeFactura = '';
        $items = [];
        $soloRestante = false;
        $resto = null;

        $puedeFacturar = $servicio->cliente_id && $servicio->estado === Servicio::ESTADO_ACTIVO && ! $mismoPrecioPlan;
        $decision = [
            'accion' => 'omitir',
            'factura' => null,
            'dia' => self::DIA_PRORRATEO_CAMBIO_PLAN,
        ];
        if ($puedeFacturar) {
            $decision = $this->decidirFacturaCambioPlan(
                (int) $servicio->cliente_id,
                (int) $servicio->servicio_id,
                $fechaCambio,
                $precioViejo,
                $precioNuevo
            );
            $soloRestante = $decision['accion'] === 'crear_restante';
            if ($soloRestante) {
                $resto = self::calcularMontoRestanteSubaPlan($fechaCambio, $precioViejo, $precioNuevo);
            }
        }

        if ($puedeFacturar && $decision['accion'] === 'crear_restante' && $resto !== null && $resto['monto'] > 0) {
            $items[] = [
                'impuesto_id' => $impuestoPlan?->id,
                'descripcion' => sprintf(
                    'Diferencia por suba de plan — %s (%s a %s) — %s Gs.',
                    $nombreNuevo,
                    $fechaCambio->format('d/m/Y'),
                    $finMes->format('d/m/Y'),
                    number_format($resto['monto'], 0, ',', '.')
                ),
                'cantidad' => 1,
                'precio_unitario' => $resto['monto'],
            ];
        } elseif ($puedeFacturar && in_array($decision['accion'], ['crear', 'editar'], true)) {
            if ($pror['monto_plan_anterior'] > 0) {
                $desdeStr = $inicioMes->format('d/m/Y');
                $hastaStr = $pror['dias_plan_anterior'] > 0
                    ? $fechaCambio->copy()->subDay()->format('d/m/Y')
                    : $inicioMes->format('d/m/Y');
                $montoStr = number_format($pror['monto_plan_anterior'], 0, ',', '.');
                $items[] = [
                    'impuesto_id' => $impuestoPlan?->id,
                    'descripcion' => sprintf(
                        'Cambio de plan — %s prorr. (%s a %s) — %s Gs.',
                        $nombreViejo,
                        $desdeStr,
                        $hastaStr,
                        $montoStr
                    ),
                    'cantidad' => 1,
                    'precio_unitario' => $pror['monto_plan_anterior'],
                ];
            }
            if ($pror['monto_plan_nuevo'] > 0) {
                $desdeNuevo = $fechaCambio->format('d/m/Y');
                $hastaNuevo = $finMes->format('d/m/Y');
                $montoStrN = number_format($pror['monto_plan_nuevo'], 0, ',', '.');
                $items[] = [
                    'impuesto_id' => $impuestoPlan?->id,
                    'descripcion' => sprintf(
                        'Cambio de plan — %s prorr. (%s a %s) — %s Gs.',
                        $nombreNuevo,
                        $desdeNuevo,
                        $hastaNuevo,
                        $montoStrN
                    ),
                    'cantidad' => 1,
                    'precio_unitario' => $pror['monto_plan_nuevo'],
                ];
            }
        }

        $itemsAntesOmitir = $items;
        if (! $generarFacturaProrrateo && ! $mismoPrecioPlan) {
            $items = [];
        }
        $facturaProrrOmitidaPorOperador = ! $generarFacturaProrrateo && ! $mismoPrecioPlan && $itemsAntesOmitir !== [];
        $omitidaPorDia1 = $decision['accion'] === 'omitir_dia1';
        $omitidaPorBajaPagada = $decision['accion'] === 'omitir_baja_pagada';

        if ($servicio->cliente_id && $servicio->estado === Servicio::ESTADO_ACTIVO && $items !== []) {
            $facturaActualizable = $decision['factura'];

            if ($decision['accion'] === 'editar' && $facturaActualizable) {
                DB::transaction(function () use ($facturaActualizable, $servicio, $items, $impuestoExento) {
                    FacturaInternaDetalle::where('factura_interna_id', $facturaActualizable->id)
                        ->where('servicio_id', $servicio->servicio_id)
                        ->delete();

                    foreach ($items as $item) {
                        $impuesto = Impuesto::find($item['impuesto_id'] ?? null) ?? $impuestoExento;
                        $cantidad = (float) ($item['cantidad'] ?? 1);
                        $precioUnitario = (float) ($item['precio_unitario'] ?? 0);
                        $calc = FacturaDetalle::calcularLinea($cantidad, $precioUnitario, $impuesto);

                        FacturaInternaDetalle::create([
                            'factura_interna_id' => $facturaActualizable->id,
                            'impuesto_id' => $impuesto->id,
                            'servicio_id' => $servicio->servicio_id,
                            'descripcion' => $item['descripcion'] ?? 'Cambio de plan',
                            'cantidad' => $cantidad,
                            'precio_unitario' => $precioUnitario,
                            'subtotal' => $calc['subtotal'],
                            'porcentaje_impuesto' => $calc['porcentaje_impuesto'],
                            'monto_impuesto' => $calc['monto_impuesto'],
                            'total' => $calc['total'],
                        ]);
                    }

                    $this->recalcularTotalesFacturaInternaDesdeDetalles($facturaActualizable->fresh());
                    $this->actualizarEstadoPagoServiciosDeFacturaInterna($facturaActualizable->id, 'pendiente');
                });

                $mensajeFactura = 'Factura interna #'.$facturaActualizable->id.' actualizada con prorrateo por cambio de plan.';
            } elseif (in_array($decision['accion'], ['crear', 'crear_restante'], true)) {
                $fechaEmision = now()->toDateString();
                $fechaVencimiento = FacturacionParametro::fechaVencimientoMesSiguiente($fechaCambio);
                $periodoFacturaDesde = $soloRestante ? $fechaCambio->copy() : $inicioMes->copy()->startOfDay();
                $nueva = $this->generarFacturaInternaDesdeUnServicio(
                    $servicio,
                    $periodoFacturaDesde,
                    $finMes->copy()->endOfDay(),
                    $fechaEmision,
                    $fechaVencimiento,
                    null,
                    0.0,
                    $items,
                    $usuarioId
                );
                $mensajeFactura = $soloRestante
                    ? 'Factura interna #'.$nueva->id.' generada por la diferencia de la suba de plan.'
                    : 'Factura interna #'.$nueva->id.' generada con prorrateo por cambio de plan.';
            }
        }

        $asunto = TicketAsunto::firstOrCreate(
            ['nombre' => 'Cambio de plan'],
            ['nombre' => 'Cambio de plan']
        );

        $totalPror = $pror['monto_plan_anterior'] + $pror['monto_plan_nuevo'];
        $lineasTicket = [
            'Cambio de plan en servicio #'.$servicio->servicio_id.' el '.$fechaCambio->format('d/m/Y').'.',
            'Plan anterior: '.$nombreViejo.' (precio lista '.number_format($precioViejo, 0, ',', '.').' Gs.).',
            'Plan nuevo: '.$nombreNuevo.' (precio lista '.number_format($precioNuevo, 0, ',', '.').' Gs.).',
            sprintf(
                'Prorrateo mes %s: plan anterior %d días → %s Gs.; plan nuevo %d días → %s Gs. (total líneas prorrateo: %s Gs.).',
                $fechaCambio->format('m/Y'),
                $pror['dias_plan_anterior'],
                number_format($pror['monto_plan_anterior'], 0, ',', '.'),
                $pror['dias_plan_nuevo'],
                number_format($pror['monto_plan_nuevo'], 0, ',', '.'),
                number_format($totalPror, 0, ',', '.')
            ),
        ];
        if ($mensajeFactura !== '') {
            $lineasTicket[] = $mensajeFactura;
        } elseif (! $servicio->cliente_id) {
            $lineasTicket[] = 'No se generó factura interna (servicio sin cliente).';
        } elseif ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
            $lineasTicket[] = 'No se generó ni ajustó factura interna (servicio no activo).';
        } elseif ($facturaProrrOmitidaPorOperador) {
            $lineasTicket[] = 'No se generó factura interna prorrateada (el operador eligió no generarla en este guardado).';
        } elseif ($omitidaPorDia1) {
            $lineasTicket[] = 'No se generó factura prorrateada: el día 1 el mes en curso se factura completo con el plan nuevo el 1 del mes siguiente.';
        } elseif ($omitidaPorBajaPagada) {
            $lineasTicket[] = 'No se generó factura prorrateada: el mes '.$fechaCambio->format('m/Y').' ya está pago por adelantado y el plan nuevo es más bajo.';
        } elseif ($items === []) {
            $lineasTicket[] = $mismoPrecioPlan
                ? 'No se generó factura interna (el nuevo plan mantiene el mismo precio).'
                : 'No se generó factura interna (importes prorrateados en 0).';
        }

        Ticket::create([
            'cliente_id' => $servicio->cliente_id,
            'ticket_asunto_id' => $asunto->id,
            'descripcion' => implode("\n", $lineasTicket),
            'estado' => 'cerrado',
            'prioridad' => 'baja',
            'usuario_id' => $usuarioId,
            'reportado_desde' => 'app',
            'fecha_cierre' => now(),
        ]);

        if ($mensajeFactura !== '') {
            return 'Ticket de historial registrado. '.$mensajeFactura;
        }

        if ($omitidaPorDia1) {
            return 'Ticket de historial registrado. No se generó factura prorrateada: el día 1 el mes en curso se factura completo con el plan nuevo el 1 del mes siguiente.';
        }

        if ($omitidaPorBajaPagada) {
            return 'Ticket de historial registrado. No se generó factura prorrateada porque el mes completo ya está pago y el plan nuevo es más bajo.';
        }

        return 'Ticket de historial registrado por cambio de plan.';
    }

    /**
     * Emite una nota de crédito sobre la factura interna, reduciendo el saldo pendiente.
     * Si el saldo queda en cero, la factura pasa a estado pagada.
     *
     * @throws \InvalidArgumentException
     */
    public function emitirNotaCredito(
        FacturaInterna $factura,
        float $monto,
        ?string $motivo = null,
        ?int $usuarioId = null
    ): FacturaInternaNotaCredito {
        if (! in_array($factura->estado, ['pendiente', 'emitida'], true)) {
            throw new \InvalidArgumentException('Solo se puede emitir nota de crédito en facturas pendientes o emitidas.');
        }

        $monto = round($monto, 2);
        if ($monto <= 0) {
            throw new \InvalidArgumentException('El monto de la nota de crédito debe ser mayor a cero.');
        }

        $saldo = round($factura->saldo_pendiente, 2);
        if ($monto > $saldo + 0.0001) {
            throw new \InvalidArgumentException(
                'El monto no puede superar el saldo pendiente ('.number_format($saldo, 0, ',', '.').' '.$factura->moneda.').'
            );
        }

        return DB::transaction(function () use ($factura, $monto, $motivo, $usuarioId) {
            $nota = FacturaInternaNotaCredito::create([
                'factura_interna_id' => $factura->id,
                'monto' => $monto,
                'motivo' => $motivo ? trim($motivo) : null,
                'usuario_id' => $usuarioId,
            ]);

            $factura->refresh();
            if ($factura->saldo_pendiente <= 0.00001) {
                $factura->update([
                    'estado' => 'pagada',
                    'fecha_pago' => $factura->fecha_pago ?? now()->toDateString(),
                ]);
                $this->actualizarEstadoPagoServiciosDeFacturaInterna($factura->id, 'pagado');
            }

            $this->refrescarResumenMesDeFactura($factura);

            return $nota;
        });
    }

    private function resolverImpuestoPlanes(): ?Impuesto
    {
        return Impuesto::where('codigo', 'IVA10')->first()
            ?? Impuesto::activos()->firstWhere('porcentaje', 10);
    }

    private function avisarWhatsAppFactura(FacturaInterna $factura, bool $enviarWhatsApp = true): void
    {
        if ($enviarWhatsApp) {
            try {
                app(\App\Services\WhatsApp\WhatsAppOutboundNotifier::class)->facturaGenerada($factura);
            } catch (Throwable $e) {
                Log::warning('[WhatsApp] Aviso factura omitido: '.$e->getMessage(), [
                    'factura_id' => $factura->id ?? null,
                ]);
            }
        }

        try {
            app(\App\Services\ClientePushNotifier::class)->facturaGenerada($factura->fresh() ?? $factura);
        } catch (Throwable $e) {
            Log::warning('[FCM] Aviso factura omitido: '.$e->getMessage(), [
                'factura_id' => $factura->id ?? null,
            ]);
        }
    }
}
