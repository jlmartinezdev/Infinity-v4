<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class FacturaInterna extends Model
{
    use Auditable;

    public const TIPO_SERVICIO = 'servicio';

    public const TIPO_SERVICIO_ESPECIAL = 'servicio_especial';

    /** La deuda del mes completo se muestra al cliente recién después de este día. */
    public const DIA_DEUDA_VISIBLE_CLIENTE = 20;

    protected $table = 'factura_internas';

    protected $fillable = [
        'cliente_id',
        'tipo_factura',
        'periodo_desde',
        'periodo_hasta',
        'fecha_emision',
        'fecha_vencimiento',
        'fecha_pago',
        'estado',
        'moneda',
        'tipo_cambio',
        'subtotal',
        'total_impuestos',
        'total',
        'descuento',
        'observaciones',
        'usuario_id',
    ];

    protected function casts(): array
    {
        return [
            'periodo_desde' => 'date',
            'periodo_hasta' => 'date',
            'fecha_emision' => 'date',
            'fecha_vencimiento' => 'date',
            'fecha_pago' => 'date',
            'tipo_cambio' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'total_impuestos' => 'decimal:2',
            'total' => 'decimal:2',
            'descuento' => 'decimal:2',
        ];
    }

    /** @return array<string, string> */
    public static function tiposFactura(): array
    {
        return [
            self::TIPO_SERVICIO => 'Servicio (período)',
            self::TIPO_SERVICIO_ESPECIAL => 'Servicio especial',
        ];
    }

    public function esServicioEspecial(): bool
    {
        return $this->tipo_factura === self::TIPO_SERVICIO_ESPECIAL;
    }

    public function etiquetaTipoFactura(): string
    {
        return self::tiposFactura()[$this->tipo_factura ?? self::TIPO_SERVICIO]
            ?? ($this->tipo_factura ?? self::TIPO_SERVICIO);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id', 'cliente_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id', 'usuario_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(FacturaInternaDetalle::class)->orderBy('id');
    }

    /**
     * Aliases de los servicios de las líneas (para distinguir varios en la misma casa).
     *
     * @return list<string>
     */
    public function aliasesServicio(): array
    {
        $this->loadMissing('detalles.servicio');

        return $this->detalles
            ->map(fn (FacturaInternaDetalle $d) => $d->servicio?->aliasNormalizado())
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function aliasesServicioTexto(): ?string
    {
        $aliases = $this->aliasesServicio();

        return $aliases === [] ? null : implode(', ', $aliases);
    }

    public function conceptoConAlias(): string
    {
        $this->loadMissing('detalles.servicio');

        return $this->detalles
            ->map(function (FacturaInternaDetalle $d) {
                $alias = $d->servicio?->aliasNormalizado();
                $desc = trim((string) ($d->descripcion ?? ''));
                if ($alias && $desc !== '') {
                    return $alias.' · '.$desc;
                }

                return $alias ?: $desc;
            })
            ->filter()
            ->implode(' / ');
    }

    /** Promesa de pago registrada para esta factura (como máximo una vigente). */
    public function promesaPago(): HasOne
    {
        return $this->hasOne(PromesaPago::class, 'factura_interna_id');
    }

    /** Cobros que aplican a esta factura (vía pivot cobro_factura_interna con monto por factura). */
    public function cobros(): BelongsToMany
    {
        return $this->belongsToMany(Cobro::class, 'cobro_factura_interna', 'factura_interna_id', 'cobro_id')
            ->withPivot('monto')
            ->withTimestamps();
    }

    public function notasCredito(): HasMany
    {
        return $this->hasMany(FacturaInternaNotaCredito::class)->orderByDesc('id');
    }

    public function tpagoPaymentLinks(): HasMany
    {
        return $this->hasMany(TpagoPaymentLink::class, 'factura_interna_id')->orderByDesc('id');
    }

    /** Monto aplicado a esta factura (suma de pivot.monto; cap en total para no exceder por sobrepagos). */
    public function getMontoPagadoAttribute(): float
    {
        if ($this->relationLoaded('cobros')) {
            $suma = (float) $this->cobros->sum(fn ($c) => (float) ($c->pivot->monto ?? 0));

            return min((float) $this->total, $suma);
        }

        $suma = (float) DB::table('cobro_factura_interna')
            ->where('factura_interna_id', $this->id)
            ->sum('monto');

        return min((float) $this->total, $suma);
    }

    public function getMontoNotasCreditoAttribute(): float
    {
        if ($this->relationLoaded('notasCredito')) {
            return (float) $this->notasCredito->sum('monto');
        }

        return (float) $this->notasCredito()->sum('monto');
    }

    public function getSaldoPendienteAttribute(): float
    {
        if (in_array($this->estado, ['pagada', 'anulada', 'cancelada'], true)) {
            return 0.0;
        }

        return $this->saldoContable();
    }

    /** Saldo según total, cobros y notas, aunque la factura ya esté marcada pagada. */
    public function saldoContable(): float
    {
        return max(0, (float) $this->total - $this->monto_pagado - $this->monto_notas_credito);
    }

    /** Suma de cobros aplicados a factura_internas (subconsulta SQL). */
    public static function sqlSumCobros(): string
    {
        return '(SELECT COALESCE(SUM(monto),0) FROM cobro_factura_interna WHERE factura_interna_id = factura_internas.id)';
    }

    /** Suma de notas de crédito emitidas sobre la factura (subconsulta SQL). */
    public static function sqlSumNotasCredito(): string
    {
        return '(SELECT COALESCE(SUM(monto),0) FROM factura_interna_notas_credito WHERE factura_interna_id = factura_internas.id)';
    }

    /** Saldo según total, cobros y notas, sin mirar el estado. */
    public static function sqlSaldoContableExpr(): string
    {
        $cobrado = 'LEAST(factura_internas.total, '.self::sqlSumCobros().')';

        return 'GREATEST(factura_internas.total - '.$cobrado.' - '.self::sqlSumNotasCredito().', 0)';
    }

    /** Saldo pendiente en SQL. Una factura pagada no debe. */
    public static function sqlSaldoPendienteExpr(): string
    {
        return "CASE WHEN factura_internas.estado = 'pagada' THEN 0 ELSE ".self::sqlSaldoContableExpr().' END';
    }

    /**
     * El mes completo no es deuda para el cliente hasta después del día 20 de ese mes.
     * Instalaciones, prorrateos y servicios especiales se ven enseguida.
     */
    public static function deudaMensualVisibleParaCliente(
        ?\Carbon\CarbonInterface $periodoDesde,
        ?\Carbon\CarbonInterface $periodoHasta,
        bool $esEspecial = false,
        ?\Carbon\CarbonInterface $hoy = null,
    ): bool {
        if ($esEspecial || $periodoDesde === null || $periodoHasta === null) {
            return true;
        }

        $desde = \Carbon\Carbon::parse($periodoDesde)->startOfDay();
        $hasta = \Carbon\Carbon::parse($periodoHasta)->startOfDay();
        if ($desde->day !== 1 || ! $hasta->isSameDay($desde->copy()->endOfMonth()->startOfDay())) {
            return true;
        }

        $hoy = \Carbon\Carbon::parse($hoy ?? now())->startOfDay();
        $dia = min(self::DIA_DEUDA_VISIBLE_CLIENTE, $desde->daysInMonth);

        return $hoy->gt($desde->copy()->day($dia));
    }

    /** SQL equivalente a deudaMensualVisibleParaCliente, para listados del cliente y de la app. */
    public static function sqlDeudaVisibleParaCliente(string $table = 'factura_internas'): string
    {
        $especial = self::TIPO_SERVICIO_ESPECIAL;
        $dia = str_pad((string) self::DIA_DEUDA_VISIBLE_CLIENTE, 2, '0', STR_PAD_LEFT);

        return "(
            {$table}.tipo_factura = '{$especial}'
            OR {$table}.periodo_desde IS NULL
            OR {$table}.periodo_hasta IS NULL
            OR DAY({$table}.periodo_desde) <> 1
            OR DATE({$table}.periodo_hasta) <> LAST_DAY({$table}.periodo_desde)
            OR CURDATE() > STR_TO_DATE(CONCAT(DATE_FORMAT({$table}.periodo_desde, '%Y-%m-'), '{$dia}'), '%Y-%m-%d')
        )";
    }

    public static function aplicarDeudaVisibleParaCliente($query, string $table = 'factura_internas'): void
    {
        $query->whereRaw(self::sqlDeudaVisibleParaCliente($table));
    }

    /**
     * Verdadero si el cliente debe contarse en totales de saldo pendiente (activo y con servicio no cancelado).
     *
     * @param  string  $clienteIdColumn  Columna SQL del cliente_id (ej. factura_internas.cliente_id, fi_stats.cliente_id)
     */
    public static function sqlClienteCuentaEnTotalPendiente(string $clienteIdColumn = 'factura_internas.cliente_id'): string
    {
        $cancelado = Servicio::ESTADO_CANCELADO;

        return "(
            (SELECT c.estado FROM clientes c WHERE c.cliente_id = {$clienteIdColumn} LIMIT 1) != 'inactivo'
            AND EXISTS (
                SELECT 1 FROM servicios s
                WHERE s.cliente_id = {$clienteIdColumn}
                AND s.estado != '{$cancelado}'
            )
        )";
    }

    public function getEstaPagadaAttribute(): bool
    {
        return $this->saldo_pendiente <= 0;
    }

    public static function estados(): array
    {
        return [
            'pendiente' => 'Pendiente de pago',
            'pagada' => 'Pagada',
            'cancelada' => 'Cancelada',
            'emitida' => 'Emitida (facturación electrónica)',
            'anulada' => 'Anulada (facturación electrónica)',
        ];
    }
}
