<?php

namespace App\Services;

use App\Models\Cobro;
use App\Models\CobroResumen;
use App\Models\FacturaInterna;
use App\Models\Servicio;
use App\Support\CobrosMesVentana;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CobrosResumenService
{
    /**
     * Ajusta pendiente, adelantado y atrasado al registrar o eliminar un cobro.
     * El total cobrado del ciclo se vuelve a sumar desde los recibos.
     * No recalcula total_facturado.
     */
    public function aplicarImpactoCobro(Cobro $cobro, int $signo = 1): void
    {
        $desglose = CobrosMesVentana::desgloseCobroParaResumen($cobro);
        $multiplicador = $signo >= 0 ? 1 : -1;

        foreach ($desglose as $mesClave => $montos) {
            $this->ajustarMesPorCobro($mesClave, $montos, $multiplicador);
        }

        if ($multiplicador > 0 && $cobro->fecha_pago) {
            $this->sincronizarCobradoPorFechaPago(Carbon::parse($cobro->fecha_pago));
        }

        $this->recalcularPendienteDeFacturasDelCobro($cobro);
    }

    /**
     * El pendiente del ciclo es el saldo vivo de sus facturas.
     * Un cobro lo deja así, también cuando la factura se creó el día 1 y el pago cae después.
     */
    private function recalcularPendienteDeFacturasDelCobro(Cobro $cobro): void
    {
        $cobro->loadMissing(['facturaInternas', 'facturaInterna']);
        $meses = [];

        foreach ($cobro->facturaInternas as $factura) {
            if ($factura->created_at) {
                $meses = array_merge(
                    $meses,
                    CobrosMesVentana::mesesReferenciaAfectadosPorFactura(Carbon::parse($factura->created_at), $factura)
                );
            }
        }

        if ($cobro->facturaInterna?->created_at) {
            $meses = array_merge(
                $meses,
                CobrosMesVentana::mesesReferenciaAfectadosPorFactura(Carbon::parse($cobro->facturaInterna->created_at), $cobro->facturaInterna)
            );
        }

        $this->recalcularFacturacionMeses(array_values(array_unique($meses)));
    }

    /**
     * Deja total_cobrado igual a la suma de recibos del ciclo para cada mes que incluye esta fecha de pago.
     */
    public function sincronizarCobradoPorFechaPago(Carbon $fechaPago): void
    {
        foreach (CobrosMesVentana::mesesVentanaDeFechaPago($fechaPago) as $mes) {
            $this->escribirTotalCobrado(Carbon::parse($mes));
        }
    }

    public function escribirTotalCobrado(Carbon $mesReferencia): void
    {
        $mes = $mesReferencia->copy()->startOfMonth();
        $mesClave = $mes->toDateString();
        $adelantado = CobrosMesVentana::sumAdelantadoCiclo($mes);
        $total = CobrosMesVentana::sumCobradoDelMes($mes);

        $resumen = CobroResumen::query()->firstOrCreate(
            ['mes' => $mesClave],
            [
                'total_facturado' => 0,
                'total_pendiente' => 0,
                'total_cobrado' => 0,
                'pago_adelantado' => 0,
                'pago_atrasado' => 0,
            ]
        );
        $resumen->update([
            'total_cobrado' => $total,
            'pago_adelantado' => $adelantado,
        ]);
    }

    /**
     * Recalcula facturado y pendiente del ciclo (no toca total_cobrado ni adelantado/atrasado).
     */
    public function aplicarImpactoFactura(FacturaInterna $factura): void
    {
        $this->recalcularFacturacionMeses(
            CobrosMesVentana::mesesReferenciaAfectadosPorFactura(Carbon::parse($factura->created_at), $factura)
        );
    }

    public function clienteCuentaEnTotalPendiente(int $clienteId): bool
    {
        $estado = DB::table('clientes')->where('cliente_id', $clienteId)->value('estado');
        if (! is_string($estado) || $estado === 'inactivo') {
            return false;
        }

        return DB::table('servicios')
            ->where('cliente_id', $clienteId)
            ->where('estado', '!=', Servicio::ESTADO_CANCELADO)
            ->exists();
    }

    /**
     * Al cancelar o dar de baja, si el cliente deja de contar, resta su saldo del total pendiente.
     * No borra facturas ni toca lo facturado ni lo cobrado.
     */
    public function sacarPendienteSiDejoDeContar(int $clienteId, bool $contabaAntes): void
    {
        if (! $contabaAntes || $this->clienteCuentaEnTotalPendiente($clienteId)) {
            return;
        }

        $saldo = FacturaInterna::sqlSaldoPendienteExpr();
        $facturas = DB::table('factura_internas')
            ->where('cliente_id', $clienteId)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw($saldo.' > 0.00001')
            ->get([
                'created_at',
                'periodo_desde',
                'periodo_hasta',
                'tipo_factura',
                DB::raw($saldo.' as saldo'),
            ]);

        $porMes = [];
        foreach ($facturas as $factura) {
            if (! $factura->created_at) {
                continue;
            }
            $mes = CobrosMesVentana::mesCicloDeFactura(
                Carbon::parse($factura->created_at),
                $factura->periodo_desde ? Carbon::parse($factura->periodo_desde) : null,
                $factura->periodo_hasta ? Carbon::parse($factura->periodo_hasta) : null,
                $factura->tipo_factura,
            )->toDateString();
            $porMes[$mes] = ($porMes[$mes] ?? 0) + (float) $factura->saldo;
        }

        foreach ($porMes as $mes => $monto) {
            $monto = round($monto, 2);
            if ($monto <= 0) {
                continue;
            }
            $resumen = CobroResumen::query()->where('mes', $mes)->first();
            if (! $resumen) {
                continue;
            }
            $resumen->update([
                'total_pendiente' => max(0, round((float) $resumen->total_pendiente - $monto, 2)),
            ]);
        }
    }

    /**
     * Al reactivar un servicio cancelado, si el cliente vuelve a contar, suma otra vez su saldo pendiente.
     * No borra facturas ni toca lo facturado ni lo cobrado.
     */
    public function sumarPendienteSiVuelveAContar(int $clienteId, bool $contabaAntes): void
    {
        if ($contabaAntes || ! $this->clienteCuentaEnTotalPendiente($clienteId)) {
            return;
        }

        $saldo = FacturaInterna::sqlSaldoPendienteExpr();
        $facturas = DB::table('factura_internas')
            ->where('cliente_id', $clienteId)
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw($saldo.' > 0.00001')
            ->get([
                'created_at',
                'periodo_desde',
                'periodo_hasta',
                'tipo_factura',
                DB::raw($saldo.' as saldo'),
            ]);

        $porMes = [];
        foreach ($facturas as $factura) {
            if (! $factura->created_at) {
                continue;
            }
            $mes = CobrosMesVentana::mesCicloDeFactura(
                Carbon::parse($factura->created_at),
                $factura->periodo_desde ? Carbon::parse($factura->periodo_desde) : null,
                $factura->periodo_hasta ? Carbon::parse($factura->periodo_hasta) : null,
                $factura->tipo_factura,
            )->toDateString();
            $porMes[$mes] = ($porMes[$mes] ?? 0) + (float) $factura->saldo;
        }

        foreach ($porMes as $mes => $monto) {
            $monto = round($monto, 2);
            if ($monto <= 0) {
                continue;
            }
            $resumen = CobroResumen::query()->where('mes', $mes)->first();
            if (! $resumen) {
                continue;
            }
            $resumen->update([
                'total_pendiente' => round((float) $resumen->total_pendiente + $monto, 2),
            ]);
        }
    }

    /**
     * Recalcula un mes completo (rebuild / auditoría).
     */
    public function recalcularMes(Carbon $mesReferencia): CobroResumen
    {
        $resumen = $this->recalcularFacturacionMes($mesReferencia);
        $this->recalcularCobrosMesDesdeTabla($mesReferencia);

        return $resumen->fresh();
    }

    /**
     * @param  list<string>  $meses  Fechas Y-m-d (primer día del mes)
     */
    public function recalcularMeses(array $meses): void
    {
        foreach (array_unique($meses) as $mes) {
            $this->recalcularMes(Carbon::parse($mes)->startOfMonth());
        }
    }

    public function sincronizarDesdeCero(?Carbon $desde = null, ?Carbon $hasta = null): int
    {
        $desde ??= Cobro::query()->min('fecha_pago')
            ? Carbon::parse(Cobro::query()->min('fecha_pago'))->startOfMonth()
            : now()->startOfMonth();
        $hasta ??= now()->endOfMonth();

        $cursor = $desde->copy()->startOfMonth();
        $fin = $hasta->copy()->startOfMonth();
        $count = 0;

        while ($cursor->lte($fin)) {
            $this->recalcularMes($cursor);
            $cursor->addMonthNoOverflow();
            $count++;
        }

        return $count;
    }

    /**
     * Totales esperados del mes según cobros/facturas reales (sin escribir en cobros_resumen).
     *
     * @return array{
     *     mes: string,
     *     total_facturado: float,
     *     total_pendiente: float,
     *     total_cobrado: float,
     *     pago_adelantado: float,
     *     pago_atrasado: float
     * }
     */
    public function totalesEsperadosMes(Carbon $mesReferencia): array
    {
        $mes = $mesReferencia->copy()->startOfMonth()->startOfDay();
        $mesClave = $mes->toDateString();
        $cobros = $this->calcularTotalesCobrosMes($mes);

        return [
            'mes' => $mesClave,
            'total_facturado' => round(CobrosMesVentana::calcularTotalFacturadoMesReferencia($mes), 2),
            'total_pendiente' => round(CobrosMesVentana::calcularTotalPendienteMesReferencia($mes), 2),
            'total_cobrado' => round($cobros['total_cobrado'], 2),
            'pago_adelantado' => round($cobros['pago_adelantado'], 2),
            'pago_atrasado' => round($cobros['pago_atrasado'], 2),
        ];
    }

    /**
     * @return array{total_cobrado: float, pago_adelantado: float, pago_atrasado: float}
     */
    public function calcularTotalesCobrosMes(Carbon $mesReferencia): array
    {
        $mes = $mesReferencia->copy()->startOfMonth()->startOfDay();
        $mesClave = $mes->toDateString();

        $totalCobrado = 0.0;
        $pagoAdelantado = 0.0;
        $pagoAtrasado = 0.0;

        $lineasPivot = DB::table('cobro_factura_interna as cfi')
            ->join('cobros', 'cobros.id', '=', 'cfi.cobro_id')
            ->join('factura_internas as fi', 'fi.id', '=', 'cfi.factura_interna_id')
            ->select([
                'cobros.fecha_pago',
                'cfi.monto as pivot_monto',
                'fi.created_at as factura_created_at',
                'fi.tipo_factura as factura_tipo',
            ])
            ->get();

        foreach ($lineasPivot as $linea) {
            $clasificado = CobrosMesVentana::clasificarLineaPivot(
                Carbon::parse($linea->fecha_pago),
                Carbon::parse($linea->factura_created_at),
                (float) $linea->pivot_monto,
                ($linea->factura_tipo ?? null) === FacturaInterna::TIPO_SERVICIO_ESPECIAL
            );
            if ($clasificado !== null && $clasificado['mes'] === $mesClave) {
                $totalCobrado += $clasificado['total_cobrado'];
                $pagoAdelantado += $clasificado['pago_adelantado'];
                $pagoAtrasado += $clasificado['pago_atrasado'];
            }
        }

        $legacyCobros = Cobro::query()
            ->with('facturaInterna')
            ->whereNotNull('factura_interna_id')
            ->whereDoesntHave('facturaInternas')
            ->get();

        foreach ($legacyCobros as $cobro) {
            if (! $cobro->facturaInterna) {
                continue;
            }
            $clasificado = CobrosMesVentana::clasificarLineaPivot(
                Carbon::parse($cobro->fecha_pago),
                Carbon::parse($cobro->facturaInterna->created_at),
                (float) $cobro->monto,
                $cobro->facturaInterna->esServicioEspecial()
            );
            if ($clasificado !== null && $clasificado['mes'] === $mesClave) {
                $totalCobrado += $clasificado['total_cobrado'];
                $pagoAdelantado += $clasificado['pago_adelantado'];
                $pagoAtrasado += $clasificado['pago_atrasado'];
            }
        }

        $sinFactura = Cobro::query()
            ->whereNull('factura_interna_id')
            ->whereDoesntHave('facturaInternas')
            ->get();

        foreach ($sinFactura as $cobro) {
            $clasificado = CobrosMesVentana::clasificarCobroSinFactura(
                Carbon::parse($cobro->fecha_pago),
                (float) $cobro->monto
            );
            if ($clasificado !== null && $clasificado['mes'] === $mesClave) {
                $totalCobrado += $clasificado['total_cobrado'];
            }
        }

        $multicobroExceso = Cobro::query()
            ->whereHas('facturaInternas')
            ->with('facturaInternas')
            ->get();

        foreach ($multicobroExceso as $cobro) {
            $sumaPivot = (float) $cobro->facturaInternas->sum(fn ($f) => (float) ($f->pivot->monto ?? 0));
            $exceso = (float) $cobro->monto - $sumaPivot;
            if ($exceso <= 0.009) {
                continue;
            }
            $clasificado = CobrosMesVentana::clasificarCobroSinFactura(
                Carbon::parse($cobro->fecha_pago),
                $exceso
            );
            if ($clasificado !== null && $clasificado['mes'] === $mesClave) {
                $totalCobrado += $clasificado['total_cobrado'];
            }
        }

        $adelantadoSinFactura = CobrosMesVentana::sumAdelantadoCiclo($mes);

        return [
            'total_cobrado' => CobrosMesVentana::sumCobradoDelMes($mes),
            'pago_adelantado' => round($pagoAdelantado + $adelantadoSinFactura, 2),
            'pago_atrasado' => round($pagoAtrasado, 2),
        ];
    }

    /**
     * @param  array{total_cobrado: float, reduccion_pendiente: float, pago_adelantado: float, pago_atrasado: float}  $montos
     */
    private function ajustarMesPorCobro(string $mesClave, array $montos, int $multiplicador): void
    {
        $totalCobrado = round((float) $montos['total_cobrado'], 2);
        $reduccionPendiente = round((float) $montos['reduccion_pendiente'], 2);
        $pagoAdelantado = round((float) $montos['pago_adelantado'], 2);
        $pagoAtrasado = round((float) $montos['pago_atrasado'], 2);

        if ($totalCobrado <= 0 && $reduccionPendiente <= 0 && $pagoAdelantado <= 0 && $pagoAtrasado <= 0) {
            return;
        }

        $resumen = CobroResumen::query()->firstOrCreate(
            ['mes' => $mesClave],
            [
                'total_facturado' => 0,
                'total_pendiente' => 0,
                'total_cobrado' => 0,
                'pago_adelantado' => 0,
                'pago_atrasado' => 0,
            ]
        );

        if ($multiplicador > 0) {
            if ($reduccionPendiente > 0) {
                $resumen->decrement('total_pendiente', $reduccionPendiente);
            }
            if ($pagoAdelantado > 0) {
                $resumen->increment('pago_adelantado', $pagoAdelantado);
            }
            if ($pagoAtrasado > 0) {
                $resumen->increment('pago_atrasado', $pagoAtrasado);
            }
        } else {
            if ($reduccionPendiente > 0) {
                $resumen->increment('total_pendiente', $reduccionPendiente);
            }
            if ($pagoAdelantado > 0) {
                $resumen->decrement('pago_adelantado', $pagoAdelantado);
            }
            if ($pagoAtrasado > 0) {
                $resumen->decrement('pago_atrasado', $pagoAtrasado);
            }
        }

        $resumen->refresh();
        $corregir = [];
        if ((float) $resumen->total_cobrado < 0) {
            $corregir['total_cobrado'] = 0;
        }
        if ((float) $resumen->total_pendiente < 0) {
            $corregir['total_pendiente'] = 0;
        }
        if ((float) $resumen->pago_adelantado < 0) {
            $corregir['pago_adelantado'] = 0;
        }
        if ((float) $resumen->pago_atrasado < 0) {
            $corregir['pago_atrasado'] = 0;
        }
        if ($corregir !== []) {
            $resumen->update($corregir);
        }
    }

    /**
     * @param  list<string>  $meses
     */
    private function recalcularFacturacionMeses(array $meses): void
    {
        foreach (array_unique($meses) as $mes) {
            $this->recalcularFacturacionMes(Carbon::parse($mes)->startOfMonth());
        }
    }

    private function recalcularFacturacionMes(Carbon $mesReferencia): CobroResumen
    {
        $mes = $mesReferencia->copy()->startOfMonth()->startOfDay();
        $mesClave = $mes->toDateString();

        $totalFacturado = CobrosMesVentana::calcularTotalFacturadoMesReferencia($mes);
        $totalPendiente = CobrosMesVentana::calcularTotalPendienteMesReferencia($mes);

        return CobroResumen::query()->updateOrCreate(
            ['mes' => $mesClave],
            [
                'total_facturado' => round($totalFacturado, 2),
                'total_pendiente' => round($totalPendiente, 2),
            ]
        );
    }

    private function recalcularCobrosMesDesdeTabla(Carbon $mesReferencia): void
    {
        $mes = $mesReferencia->copy()->startOfMonth()->startOfDay();
        $mesClave = $mes->toDateString();
        $totales = $this->calcularTotalesCobrosMes($mes);

        CobroResumen::query()->updateOrCreate(
            ['mes' => $mesClave],
            [
                'total_cobrado' => $totales['total_cobrado'],
                'pago_adelantado' => $totales['pago_adelantado'],
                'pago_atrasado' => $totales['pago_atrasado'],
            ]
        );
    }
}
