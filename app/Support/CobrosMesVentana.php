<?php

namespace App\Support;

use App\Models\Cobro;
use App\Models\FacturaInterna;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class CobrosMesVentana
{
    /** Inicio de ventana de cobro: día del mes anterior (20 = desde el 20 inclusive). */
    public const DIA_INICIO_COBROS = 20;

    /**
     * Desde esta fecha, una factura creada el día 1 pertenece a ese mismo mes.
     * Antes, toda factura creada en un mes cuenta en el mes siguiente.
     */
    public const FECHA_CICLO_EN_EL_DIA = '2026-12-01';

    /**
     * Ciclo que cierra en el mes $mesReferencia (debe ser primer día del mes M).
     * Facturas: created_at en el mes natural anterior a M.
     * Cobros: fecha_pago desde el día 20 del mes anterior a M hasta el fin de M.
     * Atribución: si el pago y la factura son del día 20 de M o después, no suma en M (va al mes siguiente).
     *
     * @return array{desdeVentana: Carbon, hastaVentana: Carbon, facturaDesde: Carbon, facturaHasta: Carbon}
     */
    public static function rangosParaMesReferencia(Carbon $mesReferencia): array
    {
        $mesM = $mesReferencia->copy()->startOfMonth()->startOfDay();
        [$facturaDesde, $facturaHasta] = self::rangoCreacionFacturasDelCiclo($mesM);

        $desdeVentana = $mesM->copy()->subMonthNoOverflow()->startOfMonth()->addDays(self::DIA_INICIO_COBROS - 1)->startOfDay();
        $hastaVentana = $mesM->copy()->endOfMonth()->endOfDay();

        return [
            'desdeVentana' => $desdeVentana,
            'hastaVentana' => $hastaVentana,
            'facturaDesde' => $facturaDesde,
            'facturaHasta' => $facturaHasta,
        ];
    }

    /** Ciclo vigente según la fecha actual (mes calendario). */
    public static function rangosMesActual(?Carbon $ahora = null): array
    {
        $ahora ??= now();

        return self::rangosParaMesReferencia($ahora->copy()->startOfMonth());
    }

    /**
     * Recibos del ciclo: el cobro sigue el mes de la factura.
     * La factura del día 1 por el mes en curso suma en el mes siguiente, también su cobro.
     * Es el mismo criterio del listado de Cobros al abrir «Cobros del mes» y del PDF resumen.
     *
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function aplicarFiltroRecibosCiclo($query, Carbon $mesReferencia, string $table = 'cobros'): void
    {
        if (self::usaCobradoPorCicloDeFactura($mesReferencia)) {
            $mes = $mesReferencia->copy()->startOfMonth()->toDateString();
            $cicloSql = self::sqlMesCiclo('fi_ciclo.created_at');
            $ventanaSql = self::sqlPagoEnVentanaDeFactura($table, 'fi_ciclo', $mesReferencia);

            $query->whereExists(function ($sub) use ($table, $mes, $cicloSql, $ventanaSql) {
                $sub->selectRaw('1')
                    ->from('cobro_factura_interna as cfi_ciclo')
                    ->join('factura_internas as fi_ciclo', 'fi_ciclo.id', '=', 'cfi_ciclo.factura_interna_id')
                    ->whereColumn('cfi_ciclo.cobro_id', "{$table}.id")
                    ->whereRaw($cicloSql.' = ?', [$mes])
                    ->whereRaw($ventanaSql);
            });

            return;
        }

        $rangos = self::rangosParaMesReferencia($mesReferencia);
        $fd = $rangos['facturaDesde']->toDateString();
        $fh = $rangos['facturaHasta']->toDateString();

        $query->whereDate("{$table}.fecha_pago", '>=', $rangos['desdeVentana']->toDateString());
        $query->whereDate("{$table}.fecha_pago", '<=', $rangos['hastaVentana']->toDateString());
        $query->whereExists(function ($sub) use ($table, $fd, $fh) {
            $sub->selectRaw('1')
                ->from('cobro_factura_interna as cfi_ciclo')
                ->join('factura_internas as fi_ciclo', 'fi_ciclo.id', '=', 'cfi_ciclo.factura_interna_id')
                ->whereColumn('cfi_ciclo.cobro_id', "{$table}.id")
                ->whereDate('fi_ciclo.created_at', '>=', $fd)
                ->whereDate('fi_ciclo.created_at', '<=', $fh);
        });
    }

    public static function sumMontoRecibosCiclo(Carbon $mesReferencia): float
    {
        $q = DB::table('cobros');
        self::aplicarFiltroRecibosCiclo($q, $mesReferencia);

        return round((float) $q->sum('monto'), 2);
    }

    /**
     * Total cobrado del mes: cada recibo una sola vez.
     * Entra el del ciclo, el adelantado sin factura y el cobro de una factura especial en el mes del pago.
     * La especial creada desde el 1/12/2026 no sigue el ciclo: sale de ese filtro y suma en el mes de la fecha de pago.
     */
    public static function sumCobradoDelMes(Carbon $mesReferencia): float
    {
        $q = DB::table('cobros');
        self::aplicarFiltroCobradoDelMes($q, $mesReferencia);

        if (! self::usaCobradoPorCicloDeFactura($mesReferencia)) {
            return round((float) $q->sum('monto'), 2);
        }

        return self::sumCobradoAtribuido($q, $mesReferencia);
    }

    /**
     * Suma lo que de cada recibo corresponde a este mes.
     * Si un recibo paga facturas de dos ciclos, cada parte entra en su mes.
     *
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function sumCobradoAtribuido($query, Carbon $mesReferencia, string $table = 'cobros'): float
    {
        if (! self::usaCobradoPorCicloDeFactura($mesReferencia)) {
            return round((float) (clone $query)->sum($table === 'cobros' ? 'monto' : "{$table}.monto"), 2);
        }

        $ids = (clone $query)->pluck($table === 'cobros' ? 'id' : "{$table}.id")->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return 0.0;
        }

        $mes = $mesReferencia->copy()->startOfMonth();
        $mesClave = $mes->toDateString();
        $cicloSql = self::sqlMesCiclo('fi_ciclo.created_at');
        $ventanaSql = self::sqlPagoEnVentanaDeFactura('cobros', 'fi_ciclo', $mes);

        $especialIds = DB::table('cobros');
        self::aplicarFiltroCobroEspecialDelMes($especialIds, $mes);
        $especialIds = $especialIds->whereIn('cobros.id', $ids)->pluck('cobros.id');

        $pivots = (float) DB::table('cobro_factura_interna as cfi')
            ->join('cobros', 'cobros.id', '=', 'cfi.cobro_id')
            ->join('factura_internas as fi_ciclo', 'fi_ciclo.id', '=', 'cfi.factura_interna_id')
            ->whereIn('cobros.id', $ids)
            ->whereNotIn('cobros.id', $especialIds)
            ->where(function ($q) use ($cicloSql, $mesClave, $ventanaSql) {
                $q->where(function ($ciclo) use ($cicloSql, $mesClave, $ventanaSql) {
                    $ciclo->whereRaw($cicloSql.' = ?', [$mesClave])
                        ->whereRaw($ventanaSql);
                })->orWhere(function ($atrasado) use ($cicloSql, $mesClave) {
                    $atrasado->whereRaw($cicloSql.' <> ?', [$mesClave])
                        ->whereRaw("DATE_FORMAT(cobros.fecha_pago, '%Y-%m-01') = ?", [$mesClave])
                        ->whereRaw('DATE(cobros.fecha_pago) > LAST_DAY('.$cicloSql.')');
                });
            })
            ->sum('cfi.monto');

        $especial = (float) DB::table('cobros')
            ->whereIn('id', $especialIds)
            ->sum('monto');

        $adelanto = DB::table('cobros')->whereIn('cobros.id', $ids);
        self::aplicarFiltroAdelantadoDelMes($adelanto, $mes);
        self::excluirCobroFacturaEspecial($adelanto);
        $adelantado = (float) $adelanto->sum(DB::raw(
            'GREATEST(cobros.monto - COALESCE((SELECT SUM(monto) FROM cobro_factura_interna WHERE cobro_id = cobros.id), 0), 0)'
        ));

        return round($pivots + $especial + $adelantado, 2);
    }

    /**
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function aplicarFiltroCobradoDelMes($query, Carbon $mesReferencia, string $table = 'cobros'): void
    {
        $query->where(function ($q) use ($mesReferencia, $table) {
            $q->where(function ($ciclo) use ($mesReferencia, $table) {
                self::aplicarFiltroRecibosCiclo($ciclo, $mesReferencia, $table);
                self::excluirCobroFacturaEspecial($ciclo, $table);
            })->orWhere(function ($adelanto) use ($mesReferencia, $table) {
                self::aplicarFiltroAdelantadoDelMes($adelanto, $mesReferencia, $table);
                self::excluirCobroFacturaEspecial($adelanto, $table);
            })->orWhere(function ($especial) use ($mesReferencia, $table) {
                self::aplicarFiltroCobroEspecialDelMes($especial, $mesReferencia, $table);
            });
        });
    }

    /**
     * Cobro de una factura especial creada desde el corte: suma en el mes calendario del pago.
     *
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function aplicarFiltroCobroEspecialDelMes($query, Carbon $mesReferencia, string $table = 'cobros'): void
    {
        $mes = $mesReferencia->copy()->startOfMonth()->toDateString();
        $query->whereRaw("DATE_FORMAT({$table}.fecha_pago, '%Y-%m-01') = ?", [$mes]);
        $query->whereExists(function ($sub) use ($table) {
            self::subqueryCobroFacturaEspecial($sub, $table);
        });
    }

    /**
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function excluirCobroFacturaEspecial($query, string $table = 'cobros'): void
    {
        $query->whereNotExists(function ($sub) use ($table) {
            self::subqueryCobroFacturaEspecial($sub, $table);
        });
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $sub
     */
    private static function subqueryCobroFacturaEspecial($sub, string $table): void
    {
        $sub->selectRaw('1')
            ->from('cobro_factura_interna as cfi_esp')
            ->join('factura_internas as fi_esp', 'fi_esp.id', '=', 'cfi_esp.factura_interna_id')
            ->whereColumn('cfi_esp.cobro_id', "{$table}.id")
            ->where('fi_esp.tipo_factura', FacturaInterna::TIPO_SERVICIO_ESPECIAL)
            ->whereDate('fi_esp.created_at', '>=', self::FECHA_CICLO_EN_EL_DIA);
    }

    /**
     * Recibos con saldo sin aplicar, atribuidos a este mes (antes del 20, el mes del pago; desde el 20, el siguiente).
     *
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function aplicarFiltroAdelantadoDelMes($query, Carbon $mesReferencia, string $table = 'cobros'): void
    {
        $mes = $mesReferencia->copy()->startOfMonth()->toDateString();
        $dia = self::DIA_INICIO_COBROS;

        $query->where(function ($q) use ($table) {
            $q->whereExists(function ($sub) use ($table) {
                $sub->selectRaw('1')
                    ->from('cobro_factura_interna as cfi_ad')
                    ->whereColumn('cfi_ad.cobro_id', "{$table}.id");
            })->orWhereNull("{$table}.factura_interna_id");
        });
        $query->whereRaw(
            "GREATEST({$table}.monto - COALESCE((SELECT SUM(monto) FROM cobro_factura_interna WHERE cobro_id = {$table}.id), 0), 0) > 0.009"
        );
        $query->whereRaw(
            "((DAY({$table}.fecha_pago) >= ? AND DATE_FORMAT(DATE_ADD({$table}.fecha_pago, INTERVAL 1 MONTH), '%Y-%m-01') = ?)
              OR (DAY({$table}.fecha_pago) < ? AND DATE_FORMAT({$table}.fecha_pago, '%Y-%m-01') = ?))",
            [$dia, $mes, $dia, $mes]
        );
    }

    /**
     * Meses de resumen cuya ventana de cobro incluye esta fecha de pago.
     *
     * @return list<string> Fechas Y-m-01
     */
    public static function mesesVentanaDeFechaPago(Carbon $fechaPago): array
    {
        $dia = $fechaPago->copy()->startOfDay();
        $base = $dia->copy()->startOfMonth();
        $meses = [];

        foreach ([-1, 0, 1, 2] as $offset) {
            $mes = $base->copy()->addMonthsNoOverflow($offset)->startOfMonth();
            $rangos = self::rangosParaMesReferencia($mes);
            $desde = $rangos['desdeVentana']->copy()->startOfDay();
            $hasta = $rangos['hastaVentana']->copy()->startOfDay();
            $desdeDia1 = $mes->copy()->subMonthsNoOverflow(2)->startOfMonth()->addDays(self::DIA_INICIO_COBROS - 1)->startOfDay();
            if ($dia->between($desde, $hasta) || $dia->between($desdeDia1, $hasta)) {
                $meses[] = $mes->toDateString();
            }
        }

        return array_values(array_unique($meses));
    }

    /**
     * @param  array{desdeVentana: Carbon, hastaVentana: Carbon, facturaDesde: Carbon, facturaHasta: Carbon}  $rangos
     * @return array{desde: string, hasta: string, factura_desde: string, factura_hasta: string}
     */
    public static function queryParamsDesdeRangos(array $rangos): array
    {
        return [
            'desde' => $rangos['desdeVentana']->toDateString(),
            'hasta' => $rangos['hastaVentana']->copy()->toDateString(),
            'factura_desde' => $rangos['facturaDesde']->toDateString(),
            'factura_hasta' => $rangos['facturaHasta']->toDateString(),
        ];
    }

    /** Día 20 del mes de referencia M (corte pago/factura tardíos). */
    public static function diaCorteMesReferencia(Carbon $mesReferencia): Carbon
    {
        return $mesReferencia->copy()->startOfMonth()->addDays(self::DIA_INICIO_COBROS - 1)->startOfDay();
    }

    /**
     * Indica si un cobro cuenta en el total del mes M.
     * Excluye cuando fecha_pago y created_at de la factura son ambos el día 20 de M o después.
     */
    public static function cobroCuentaEnMesReferencia(Carbon $fechaPago, ?Carbon $facturaCreatedAt, Carbon $mesReferencia): bool
    {
        if ($facturaCreatedAt === null) {
            return true;
        }

        $diaCorte = self::diaCorteMesReferencia($mesReferencia);

        return ! (
            $fechaPago->copy()->startOfDay()->gte($diaCorte)
            && $facturaCreatedAt->copy()->startOfDay()->gte($diaCorte)
        );
    }

    /**
     * SQL: fecha de la factura asociada al cobro (MIN del pivote o legacy factura_interna_id).
     */
    private static function sqlFacturaCreatedAtCobro(string $table): string
    {
        return "COALESCE(
            (SELECT MIN(fi_attr.created_at) FROM cobro_factura_interna cfi_attr
             INNER JOIN factura_internas fi_attr ON fi_attr.id = cfi_attr.factura_interna_id
             WHERE cfi_attr.cobro_id = {$table}.id),
            (SELECT fi_legacy.created_at FROM factura_internas fi_legacy WHERE fi_legacy.id = {$table}.factura_interna_id)
        )";
    }

    /**
     * Excluye cobros con pago y factura del día 20 del mes de referencia o después.
     *
     * @param  Builder<Cobro>|QueryBuilder  $query
     */
    public static function aplicarFiltroAtribucionMesReferencia(Builder|QueryBuilder $query, Carbon $mesReferencia, string $table = 'cobros'): void
    {
        $diaCorte = self::diaCorteMesReferencia($mesReferencia)->toDateString();
        $sqlFactura = self::sqlFacturaCreatedAtCobro($table);

        $query->where(function ($q) use ($diaCorte, $table, $sqlFactura) {
            $q->where(function ($q2) use ($table) {
                $q2->whereNotExists(function ($sub) use ($table) {
                    $sub->selectRaw('1')
                        ->from('cobro_factura_interna as cfi_sin_f')
                        ->whereColumn('cfi_sin_f.cobro_id', "{$table}.id");
                })->whereNull("{$table}.factura_interna_id");
            })->orWhereRaw(
                "NOT (DATE({$table}.fecha_pago) >= ? AND DATE({$sqlFactura}) >= ?)",
                [$diaCorte, $diaCorte]
            );
        });
    }

    public static function sumPivotMontos(
        Carbon $desdeVentana,
        Carbon $hastaVentana,
        Carbon $facturaDesde,
        Carbon $facturaHasta,
        ?int $usuarioId = null,
        ?string $formaPago = null,
    ): float {
        $q = DB::table('cobro_factura_interna as cfi')
            ->join('cobros', 'cobros.id', '=', 'cfi.cobro_id')
            ->join('factura_internas as fi', 'fi.id', '=', 'cfi.factura_interna_id')
            ->whereBetween('cobros.fecha_pago', [$desdeVentana, $hastaVentana])
            ->whereBetween('fi.created_at', [$facturaDesde, $facturaHasta]);

        if ($usuarioId !== null) {
            $q->where('cobros.usuario_id', $usuarioId);
        }

        if ($formaPago !== null) {
            $formas = array_keys(Cobro::formasPago());
            if (in_array($formaPago, $formas, true)) {
                $q->where('cobros.forma_pago', $formaPago);
            }
        }

        return (float) ($q->sum('cfi.monto') ?? 0);
    }

    /**
     * Suma de ingreso real: usa cobros.monto (sin depender de distribucion en pivote).
     */
    public static function sumCobrosMontos(
        Carbon $desdeVentana,
        Carbon $hastaVentana,
        Carbon $mesReferencia,
        ?int $usuarioId = null,
        ?string $formaPago = null,
    ): float {
        $q = DB::table('cobros')
            ->whereBetween('fecha_pago', [$desdeVentana, $hastaVentana]);

        self::aplicarFiltroAtribucionMesReferencia($q, $mesReferencia);

        if ($usuarioId !== null) {
            $q->where('usuario_id', $usuarioId);
        }

        if ($formaPago !== null) {
            $formas = array_keys(Cobro::formasPago());
            if (in_array($formaPago, $formas, true)) {
                $q->where('forma_pago', $formaPago);
            }
        }

        return (float) ($q->sum('monto') ?? 0);
    }

    public static function sumPivotMesActualSinUsuario(?Carbon $ahora = null): float
    {
        $r = self::rangosMesActual($ahora);

        return self::sumPivotMontos(
            $r['desdeVentana'],
            $r['hastaVentana'],
            $r['facturaDesde'],
            $r['facturaHasta'],
            null,
            null,
        );
    }

    public static function sumCobrosMesActualSinUsuario(?Carbon $ahora = null): float
    {
        $ahora ??= now();
        $r = self::rangosMesActual($ahora);

        return self::sumCobrosMontos(
            $r['desdeVentana'],
            $r['hastaVentana'],
            $ahora->copy()->startOfMonth(),
            null,
            null,
        );
    }

    /**
     * Clasifica un monto del pivote (cobro → factura) para el resumen mensual.
     * Facturas especiales: el cobro suma siempre al mes de la fecha de pago (no siguen el ciclo mensual).
     *
     * @return array{mes: string, total_cobrado: float, reduccion_pendiente: float, pago_adelantado: float, pago_atrasado: float}|null
     */
    public static function clasificarLineaPivot(Carbon $fechaPago, Carbon $facturaCreatedAt, float $monto, bool $facturaEspecial = false): ?array
    {
        if ($monto <= 0) {
            return null;
        }

        if ($facturaEspecial) {
            return [
                'mes' => $fechaPago->copy()->startOfMonth()->startOfDay()->toDateString(),
                'total_cobrado' => $monto,
                'reduccion_pendiente' => 0.0,
                'pago_adelantado' => 0.0,
                'pago_atrasado' => 0.0,
            ];
        }

        $mesReferencia = $fechaPago->copy()->startOfMonth()->startOfDay();
        $diaCorte = self::diaCorteMesReferencia($mesReferencia);

        // Factura emitida el día 20 o después pertenece al ciclo del mes siguiente (no al mes actual).
        if ($facturaCreatedAt->copy()->startOfDay()->gte($diaCorte)) {
            $mesReferencia = $mesReferencia->copy()->addMonthNoOverflow()->startOfMonth();
        }

        $rangos = self::rangosParaMesReferencia($mesReferencia);
        $diaCorte = self::diaCorteMesReferencia($mesReferencia);
        $finMesM = $mesReferencia->copy()->endOfMonth()->endOfDay();

        $fechaPagoDia = $fechaPago->copy()->startOfDay();
        $facturaDia = $facturaCreatedAt->copy()->startOfDay();

        $pagoAdelantado = 0.0;
        $pagoAtrasado = 0.0;
        $reduccionPendiente = 0.0;

        if ($facturaDia->between($rangos['facturaDesde'], $rangos['facturaHasta'])) {
            $reduccionPendiente = $monto;
        } elseif ($facturaDia->lt($rangos['facturaDesde'])) {
            if ($fechaPagoDia->lt($diaCorte)) {
                return null;
            }
            $pagoAtrasado = $monto;
        } elseif ($facturaDia->between($diaCorte, $finMesM)) {
            $pagoAdelantado = $monto;
            $reduccionPendiente = $monto;
        } else {
            return null;
        }

        return [
            'mes' => $mesReferencia->toDateString(),
            'total_cobrado' => $monto,
            'reduccion_pendiente' => $reduccionPendiente,
            'pago_adelantado' => $pagoAdelantado,
            'pago_atrasado' => $pagoAtrasado,
        ];
    }

    /**
     * Desde diciembre 2026 el cobro sigue el mes de ciclo de la factura.
     * La del día 1 por el mes en curso, y su cobro, suman en el mes siguiente.
     * Los meses anteriores conservan la suma del recibo completo.
     */
    public static function usaCobradoPorCicloDeFactura(Carbon $mesReferencia): bool
    {
        return $mesReferencia->copy()->startOfMonth()->gte(Carbon::parse(self::FECHA_CICLO_EN_EL_DIA)->startOfMonth());
    }

    /**
     * Mes en el que suma un cobro adelantado (sin factura o con exceso).
     * Antes del día 20 queda en ese mes. Desde el día 20 pasa al mes siguiente.
     */
    public static function mesDeCobroAdelantado(Carbon $fechaPago): Carbon
    {
        $dia = $fechaPago->copy()->startOfDay();
        if ($dia->day >= self::DIA_INICIO_COBROS) {
            return $dia->copy()->addMonthNoOverflow()->startOfMonth();
        }

        return $dia->copy()->startOfMonth();
    }

    /**
     * Recibos sin factura, o el exceso no aplicado a una factura.
     * No cuenta el cobro viejo que solo tiene factura_interna_id.
     */
    public static function sumAdelantadoCiclo(Carbon $mesReferencia): float
    {
        $mes = $mesReferencia->copy()->startOfMonth()->toDateString();
        $dia = self::DIA_INICIO_COBROS;

        $total = DB::table('cobros as c')
            ->leftJoinSub(
                DB::table('cobro_factura_interna')
                    ->selectRaw('cobro_id, SUM(monto) as aplicado')
                    ->groupBy('cobro_id'),
                'p',
                'p.cobro_id',
                '=',
                'c.id'
            )
            ->where(function ($q) {
                $q->whereNotNull('p.cobro_id')
                    ->orWhereNull('c.factura_interna_id');
            })
            ->whereRaw('GREATEST(c.monto - COALESCE(p.aplicado, 0), 0) > 0.009')
            ->whereRaw(
                '((DAY(c.fecha_pago) >= ? AND DATE_FORMAT(DATE_ADD(c.fecha_pago, INTERVAL 1 MONTH), \'%Y-%m-01\') = ?)
                  OR (DAY(c.fecha_pago) < ? AND DATE_FORMAT(c.fecha_pago, \'%Y-%m-01\') = ?))',
                [$dia, $mes, $dia, $mes]
            )
            ->selectRaw('COALESCE(SUM(GREATEST(c.monto - COALESCE(p.aplicado, 0), 0)), 0) as total')
            ->value('total');

        return round((float) $total, 2);
    }

    /**
     * Clasifica cobro sin factura (saldo a favor).
     * Desde el día 20 suma en el mes siguiente; antes, en el mismo mes.
     *
     * @return array{mes: string, total_cobrado: float, reduccion_pendiente: float, pago_adelantado: float, pago_atrasado: float}|null
     */
    public static function clasificarCobroSinFactura(Carbon $fechaPago, float $monto): ?array
    {
        if ($monto <= 0) {
            return null;
        }

        $mesReferencia = self::mesDeCobroAdelantado($fechaPago);
        $rangos = self::rangosParaMesReferencia($mesReferencia);

        if ($fechaPago->lt($rangos['desdeVentana']) || $fechaPago->gt($rangos['hastaVentana'])) {
            return null;
        }

        return [
            'mes' => $mesReferencia->toDateString(),
            'total_cobrado' => $monto,
            'reduccion_pendiente' => 0.0,
            'pago_adelantado' => $monto,
            'pago_atrasado' => 0.0,
        ];
    }

    /**
     * Desglose por mes de un cobro (cada línea del pivote puede ir a un mes distinto).
     *
     * @return array<string, array{total_cobrado: float, reduccion_pendiente: float, pago_adelantado: float, pago_atrasado: float}>
     */
    public static function desgloseCobroParaResumen(Cobro $cobro): array
    {
        $cobro->loadMissing(['facturaInternas', 'facturaInterna']);

        $fechaPago = Carbon::parse($cobro->fecha_pago);
        $porMes = [];

        $agregar = static function (array $linea) use (&$porMes): void {
            $mes = $linea['mes'];
            if (! isset($porMes[$mes])) {
                $porMes[$mes] = [
                    'total_cobrado' => 0.0,
                    'reduccion_pendiente' => 0.0,
                    'pago_adelantado' => 0.0,
                    'pago_atrasado' => 0.0,
                ];
            }
            $porMes[$mes]['total_cobrado'] += $linea['total_cobrado'];
            $porMes[$mes]['reduccion_pendiente'] += $linea['reduccion_pendiente'];
            $porMes[$mes]['pago_adelantado'] += $linea['pago_adelantado'];
            $porMes[$mes]['pago_atrasado'] += $linea['pago_atrasado'];
        };

        if ($cobro->facturaInternas->isNotEmpty()) {
            foreach ($cobro->facturaInternas as $factura) {
                $monto = (float) ($factura->pivot->monto ?? 0);
                $esEspecial = $factura->esServicioEspecial();
                $linea = self::clasificarLineaPivot(
                    $fechaPago,
                    Carbon::parse($factura->created_at),
                    $monto,
                    $esEspecial
                );
                if ($linea !== null) {
                    $agregar($linea);
                }
                if ($esEspecial && $monto > 0) {
                    foreach (self::lineasReduccionPendienteEspecial($factura, $monto) as $lineaPendiente) {
                        $agregar($lineaPendiente);
                    }
                }
            }

            $sumaPivot = (float) $cobro->facturaInternas->sum(fn ($f) => (float) ($f->pivot->monto ?? 0));
            $exceso = (float) $cobro->monto - $sumaPivot;
            if ($exceso > 0.009) {
                $linea = self::clasificarCobroSinFactura($fechaPago, $exceso);
                if ($linea !== null) {
                    $agregar($linea);
                }
            }

            return $porMes;
        }

        if ($cobro->facturaInterna) {
            $esEspecial = $cobro->facturaInterna->esServicioEspecial();
            $linea = self::clasificarLineaPivot(
                $fechaPago,
                Carbon::parse($cobro->facturaInterna->created_at),
                (float) $cobro->monto,
                $esEspecial
            );
            if ($linea !== null) {
                $agregar($linea);
            }
            if ($esEspecial && (float) $cobro->monto > 0) {
                foreach (self::lineasReduccionPendienteEspecial($cobro->facturaInterna, (float) $cobro->monto) as $lineaPendiente) {
                    $agregar($lineaPendiente);
                }
            }

            return $porMes;
        }

        $linea = self::clasificarCobroSinFactura($fechaPago, (float) $cobro->monto);
        if ($linea !== null) {
            $agregar($linea);
        }

        return $porMes;
    }

    /**
     * Líneas de reducción de pendiente para una factura especial cobrada:
     * el cobro suma al mes de pago, pero el pendiente se descuenta en los meses
     * de ciclo donde la factura cuenta como facturado/pendiente.
     *
     * @return list<array{mes: string, total_cobrado: float, reduccion_pendiente: float, pago_adelantado: float, pago_atrasado: float}>
     */
    private static function lineasReduccionPendienteEspecial(FacturaInterna $factura, float $monto): array
    {
        if (! $factura->created_at) {
            return [];
        }

        $lineas = [];
        foreach (self::mesesReferenciaAfectadosPorFactura(Carbon::parse($factura->created_at), $factura) as $mes) {
            $lineas[] = [
                'mes' => $mes,
                'total_cobrado' => 0.0,
                'reduccion_pendiente' => $monto,
                'pago_adelantado' => 0.0,
                'pago_atrasado' => 0.0,
            ];
        }

        return $lineas;
    }

    /** Meses que pueden verse afectados al modificar o borrar un cobro. */
    public static function mesesPosiblesAfectadosPorCobro(Cobro $cobro): array
    {
        $meses = array_keys(self::desgloseCobroParaResumen($cobro));
        $base = Carbon::parse($cobro->fecha_pago)->startOfMonth();
        $meses[] = $base->toDateString();
        $meses[] = $base->copy()->addMonthNoOverflow()->toDateString();
        $meses[] = $base->copy()->subMonthNoOverflow()->toDateString();

        return array_values(array_unique($meses));
    }

    /**
     * Meses de cobros_resumen a recalcular tras registrar o eliminar un cobro.
     *
     * @return list<string> Fechas Y-m-01
     */
    public static function mesesResumenCompletosPorCobro(Cobro $cobro): array
    {
        $cobro->loadMissing(['facturaInternas', 'facturaInterna']);

        $meses = self::mesesPosiblesAfectadosPorCobro($cobro);

        foreach ($cobro->facturaInternas as $factura) {
            if ($factura->created_at) {
                $meses = array_merge(
                    $meses,
                    self::mesesReferenciaAfectadosPorFactura(Carbon::parse($factura->created_at), $factura)
                );
            }
        }

        if ($cobro->facturaInterna?->created_at) {
            $meses = array_merge(
                $meses,
                self::mesesReferenciaAfectadosPorFactura(Carbon::parse($cobro->facturaInterna->created_at), $cobro->facturaInterna)
            );
        }

        return array_values(array_unique($meses));
    }

    /**
     * Mes del resumen al que pertenece una factura según su creación.
     * Desde el 1/12/2026, lo creado el día 1 entra en ese mismo mes,
     * salvo la factura del mes en curso (período completo de ese mes): esa suma en el mes siguiente.
     * La factura especial creada desde esa fecha entra en el mes de su creación.
     * Lo creado cualquier otro día sigue contando en el mes siguiente.
     */
    public static function mesCicloDeFactura(
        Carbon $fechaFactura,
        ?Carbon $periodoDesde = null,
        ?Carbon $periodoHasta = null,
        ?string $tipoFactura = null,
    ): Carbon {
        $fecha = $fechaFactura->copy()->startOfDay();
        if (self::facturaEspecialCuentaEnElMes($fecha, $tipoFactura)) {
            return $fecha->copy()->startOfMonth();
        }
        if (self::facturaMesEnCursoCuentaAlSiguiente($fecha, $periodoDesde, $periodoHasta, $tipoFactura)) {
            return $fecha->copy()->addMonthNoOverflow()->startOfMonth();
        }

        $corte = Carbon::parse(self::FECHA_CICLO_EN_EL_DIA)->startOfDay();
        if ((int) $fecha->day === 1 && $fecha->gte($corte)) {
            return $fecha->copy()->startOfMonth();
        }

        return $fecha->copy()->addMonthNoOverflow()->startOfMonth();
    }

    /**
     * Factura del día 1 por el mes en curso (diciembre creada el 1/12 suma en enero).
     * La del mes anterior, creada el mismo día, se queda en el mes de la emisión.
     */
    public static function facturaMesEnCursoCuentaAlSiguiente(
        Carbon $fechaFactura,
        ?Carbon $periodoDesde,
        ?Carbon $periodoHasta,
        ?string $tipoFactura = null,
    ): bool {
        $fecha = $fechaFactura->copy()->startOfDay();
        $corte = Carbon::parse(self::FECHA_CICLO_EN_EL_DIA)->startOfDay();
        if ((int) $fecha->day !== 1 || $fecha->lt($corte) || $periodoDesde === null || $periodoHasta === null) {
            return false;
        }
        if ($tipoFactura === FacturaInterna::TIPO_SERVICIO_ESPECIAL) {
            return false;
        }

        $desde = $periodoDesde->copy()->startOfDay();
        $hasta = $periodoHasta->copy()->startOfDay();

        return $desde->day === 1
            && $desde->format('Y-m') === $fecha->format('Y-m')
            && $hasta->isSameDay($desde->copy()->endOfMonth()->startOfDay());
    }

    /**
     * Expresión SQL del mes de ciclo a partir de created_at.
     * Si la columna es alias.created_at, la factura del mes en curso pasa al mes siguiente.
     */
    public static function sqlMesCiclo(string $columna, string $formato = '%Y-%m-01'): string
    {
        $corte = self::FECHA_CICLO_EN_EL_DIA;
        $mismoMes = "DAY({$columna}) = 1 AND DATE({$columna}) >= '{$corte}'";
        $siguiente = "DATE_FORMAT(DATE_ADD({$columna}, INTERVAL 1 MONTH), '{$formato}')";

        if (! preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.created_at$/', $columna, $alias)) {
            return "CASE WHEN {$mismoMes} THEN DATE_FORMAT({$columna}, '{$formato}') ELSE {$siguiente} END";
        }

        $anticipo = self::sqlFacturaMesEnCurso($alias[1]);
        $especial = self::sqlFacturaEspecialEnElMes($alias[1]);
        $mismo = "DATE_FORMAT({$columna}, '{$formato}')";

        return "CASE
            WHEN {$especial} THEN {$mismo}
            WHEN {$anticipo} THEN {$siguiente}
            WHEN {$mismoMes} THEN {$mismo}
            ELSE {$siguiente}
        END";
    }

    /** Especial creada desde el corte: suma en el mes de created_at, no en el siguiente. */
    public static function facturaEspecialCuentaEnElMes(Carbon $fechaFactura, ?string $tipoFactura): bool
    {
        if ($tipoFactura !== FacturaInterna::TIPO_SERVICIO_ESPECIAL) {
            return false;
        }

        $corte = Carbon::parse(self::FECHA_CICLO_EN_EL_DIA)->startOfDay();

        return $fechaFactura->copy()->startOfDay()->gte($corte);
    }

    public static function sqlFacturaEspecialEnElMes(string $alias): string
    {
        $corte = self::FECHA_CICLO_EN_EL_DIA;
        $especial = FacturaInterna::TIPO_SERVICIO_ESPECIAL;
        $created = "{$alias}.created_at";

        return "(
            {$alias}.tipo_factura = '{$especial}'
            AND DATE({$created}) >= '{$corte}'
        )";
    }

    /**
     * El cobro entra en el mes de la factura si la fecha de pago cae en su ventana.
     * La del día 1 que pasa al mes siguiente puede cobrarse desde el 20 del mes anterior a su creación.
     */
    public static function sqlPagoEnVentanaDeFactura(string $cobroTable, string $facturaAlias, Carbon $mesReferencia): string
    {
        $mes = $mesReferencia->copy()->startOfMonth();
        $fin = $mes->copy()->endOfMonth()->toDateString();
        $inicioNormal = $mes->copy()->subMonthNoOverflow()->startOfMonth()->addDays(self::DIA_INICIO_COBROS - 1)->toDateString();
        $cicloSql = self::sqlMesCiclo("{$facturaAlias}.created_at");
        $mesSiguiente = "DATE_FORMAT(DATE_ADD({$facturaAlias}.created_at, INTERVAL 1 MONTH), '%Y-%m-01')";
        $inicioDia1 = "DATE_FORMAT(DATE_SUB({$facturaAlias}.created_at, INTERVAL 1 MONTH), '%Y-%m-".str_pad((string) self::DIA_INICIO_COBROS, 2, '0', STR_PAD_LEFT)."')";

        return "(
            DATE({$cobroTable}.fecha_pago) <= '{$fin}'
            AND DATE({$cobroTable}.fecha_pago) >= CASE
                WHEN DAY({$facturaAlias}.created_at) = 1 AND {$cicloSql} = {$mesSiguiente}
                THEN {$inicioDia1}
                ELSE '{$inicioNormal}'
            END
        )";
    }

    /** SQL de la factura del día 1 cuyo período es el mismo mes de la creación. */
    public static function sqlFacturaMesEnCurso(string $alias): string
    {
        $corte = self::FECHA_CICLO_EN_EL_DIA;
        $especial = FacturaInterna::TIPO_SERVICIO_ESPECIAL;
        $created = "{$alias}.created_at";

        return "(
            DAY({$created}) = 1
            AND DATE({$created}) >= '{$corte}'
            AND {$alias}.periodo_desde IS NOT NULL
            AND DAY({$alias}.periodo_desde) = 1
            AND DATE_FORMAT({$alias}.periodo_desde, '%Y-%m') = DATE_FORMAT({$created}, '%Y-%m')
            AND DATE({$alias}.periodo_hasta) = LAST_DAY({$alias}.periodo_desde)
            AND ({$alias}.tipo_factura IS NULL OR {$alias}.tipo_factura <> '{$especial}')
        )";
    }

    /**
     * Creaciones que entran en el ciclo de $mesReferencia.
     * Hasta noviembre 2026: todo el mes anterior.
     * Desde diciembre 2026: el mes anterior, sin el día 1 si ese día ya forma su propio ciclo, más el día 1 del mes.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function rangoCreacionFacturasDelCiclo(Carbon $mesReferencia): array
    {
        $mesM = $mesReferencia->copy()->startOfMonth()->startOfDay();
        $mesAnterior = $mesM->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay();
        $corte = Carbon::parse(self::FECHA_CICLO_EN_EL_DIA)->startOfDay();

        if ($mesM->lt($corte)) {
            return [$mesAnterior->copy(), $mesAnterior->copy()->endOfMonth()->endOfDay()];
        }

        $desde = $mesAnterior->gte($corte)
            ? $mesAnterior->copy()->addDay()->startOfDay()
            : $mesAnterior->copy();

        return [$desde, $mesM->copy()->endOfDay()];
    }

    /**
     * Facturas del ciclo M. La del mes en curso, creada el día 1, entra en el mes siguiente.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public static function aplicarFiltroFacturasCicloMesReferencia($query, Carbon $mesReferencia, string $table = 'factura_internas'): void
    {
        $mes = $mesReferencia->copy()->startOfMonth()->toDateString();
        $query->whereRaw(self::sqlMesCiclo("{$table}.created_at").' = ?', [$mes]);
    }

    public static function calcularTotalFacturadoMesReferencia(Carbon $mesReferencia): float
    {
        $q = DB::table('factura_internas');
        self::aplicarFiltroFacturasCicloMesReferencia($q, $mesReferencia);
        $total = (float) ($q->sum('factura_internas.total') ?? 0);

        $notas = DB::table('factura_interna_notas_credito')
            ->join('factura_internas', 'factura_internas.id', '=', 'factura_interna_notas_credito.factura_interna_id');
        self::aplicarFiltroFacturasCicloMesReferencia($notas, $mesReferencia);
        $totalNotas = (float) ($notas->sum('factura_interna_notas_credito.monto') ?? 0);

        return round($total - $totalNotas, 2);
    }

    public static function calcularTotalPendienteMesReferencia(Carbon $mesReferencia): float
    {
        $saldo = FacturaInterna::sqlSaldoPendienteExpr();
        $q = DB::table('factura_internas')
            ->selectRaw("SUM({$saldo}) as total_pendiente")
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw("{$saldo} > 0");
        self::aplicarClienteCuentaEnTotalPendiente($q);

        self::aplicarFiltroFacturasCicloMesReferencia($q, $mesReferencia);

        return (float) ($q->value('total_pendiente') ?? 0);
    }

    /**
     * Saldo impago de facturas pendiente/emitida, separado por vencimiento.
     * No incluye clientes dados de baja ni con todos los servicios cancelados. Las facturas quedan guardadas.
     * Vencidas: fecha_vencimiento anterior a hoy. Por vencer: hoy o posterior (o sin fecha).
     *
     * @return array{vencidas: float, por_vencer: float}
     */
    public static function totalesPendientePorVencimiento(?Carbon $mesReferencia = null, ?Carbon $hoy = null): array
    {
        $hoyStr = ($hoy ?? now())->toDateString();
        $saldo = FacturaInterna::sqlSaldoPendienteExpr();

        $q = DB::table('factura_internas')
            ->selectRaw("
                COALESCE(SUM(CASE
                    WHEN factura_internas.fecha_vencimiento IS NOT NULL AND factura_internas.fecha_vencimiento < ?
                    THEN {$saldo} ELSE 0 END), 0) as vencidas,
                COALESCE(SUM(CASE
                    WHEN factura_internas.fecha_vencimiento IS NULL OR factura_internas.fecha_vencimiento >= ?
                    THEN {$saldo} ELSE 0 END), 0) as por_vencer
            ", [$hoyStr, $hoyStr])
            ->whereIn('estado', ['pendiente', 'emitida'])
            ->whereRaw($saldo.' > 0');
        self::aplicarClienteCuentaEnTotalPendiente($q);

        if ($mesReferencia !== null) {
            self::aplicarFiltroFacturasCicloMesReferencia($q, $mesReferencia);
        }

        $row = $q->first();

        return [
            'vencidas' => (float) ($row->vencidas ?? 0),
            'por_vencer' => (float) ($row->por_vencer ?? 0),
        ];
    }

    /**
     * El total pendiente cuenta clientes activos con algún servicio no cancelado.
     * Una factura cancelada o anulada ya queda afuera por el estado. No se borra nada.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private static function aplicarClienteCuentaEnTotalPendiente($query): void
    {
        $query->whereRaw(FacturaInterna::sqlClienteCuentaEnTotalPendiente('factura_internas.cliente_id'));
    }

    /**
     * Meses de resumen a recalcular cuando se crea o modifica una factura interna.
     *
     * @return list<string> Fechas Y-m-01
     */
    public static function mesesReferenciaAfectadosPorFactura(Carbon $fechaFactura, ?FacturaInterna $factura = null): array
    {
        if ($factura !== null && $factura->created_at) {
            return [self::mesCicloDeFactura(
                Carbon::parse($factura->created_at),
                $factura->periodo_desde ? Carbon::parse($factura->periodo_desde) : null,
                $factura->periodo_hasta ? Carbon::parse($factura->periodo_hasta) : null,
                $factura->tipo_factura,
            )->toDateString()];
        }

        return [self::mesCicloDeFactura($fechaFactura)->toDateString()];
    }

    /** SQL (MySQL) para el monto del cobro registrado como saldo a favor. */
    public static function sqlMontoSaldoFavorRegistrado(): string
    {
        return '(
            CASE
                WHEN EXISTS (SELECT 1 FROM cobro_factura_interna cfi WHERE cfi.cobro_id = cobros.id)
                THEN GREATEST(cobros.monto - COALESCE((SELECT SUM(cfi2.monto) FROM cobro_factura_interna cfi2 WHERE cfi2.cobro_id = cobros.id), 0), 0)
                WHEN cobros.factura_interna_id IS NULL
                THEN cobros.monto
                ELSE 0
            END
        )';
    }

    public static function montoSaldoFavorRegistrado(Cobro $cobro): float
    {
        $cobro->loadMissing('facturaInternas');
        $monto = (float) $cobro->monto;

        if ($cobro->facturaInternas->isNotEmpty()) {
            $aplicado = (float) $cobro->facturaInternas->sum(fn ($f) => (float) ($f->pivot->monto ?? 0));

            return max(0, round($monto - $aplicado, 2));
        }

        if ($cobro->factura_interna_id) {
            return 0.0;
        }

        return round($monto, 2);
    }

    public static function tipoSaldoFavorRegistrado(Cobro $cobro): string
    {
        $cobro->loadMissing('facturaInternas');
        if ($cobro->facturaInternas->isEmpty() && ! $cobro->factura_interna_id) {
            return 'sin_factura';
        }

        return 'exceso';
    }

    /** @param  Builder<Cobro>  $query */
    public static function scopeConSaldoFavorRegistrado(Builder $query): Builder
    {
        return $query->whereRaw(self::sqlMontoSaldoFavorRegistrado().' > 0.009');
    }
}
