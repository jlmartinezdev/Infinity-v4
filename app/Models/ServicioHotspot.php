<?php

namespace App\Models;

use App\Services\RadiusHotspotSyncService;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServicioHotspot extends Model
{
    use Auditable;

    public const MAX_POR_CLIENTE = 3;

    public const PIN_DIGITOS = 4;

    public const RECIENTES_MAX = 8;

    public const SESSION_RECIENTES = 'hotspot_recientes';

    protected $table = 'servicio_hotspot';

    protected $fillable = [
        'cliente_id',
        'slot_numero',
        'servicio_id',
        'router_id',
        'hotspot_perfil_id',
        'username',
        'password',
        'hotspot_venta_id',
        'gigas',
        'vence_at',
        'comment',
        'ros_id',
        'last_synced',
    ];

    protected function casts(): array
    {
        return [
            'last_synced' => 'datetime',
            'slot_numero' => 'integer',
            'hotspot_venta_id' => 'integer',
            'gigas' => 'integer',
            'vence_at' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id', 'cliente_id');
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class, 'servicio_id', 'servicio_id');
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(HotspotVenta::class, 'hotspot_venta_id');
    }

    public function esCompra(): bool
    {
        return (int) $this->hotspot_venta_id > 0;
    }

    public function compraVencida(): bool
    {
        return $this->esCompra() && $this->vence_at !== null && $this->vence_at->isPast();
    }

    /**
     * Hay tope de gigas y el tráfico ya lo cubrió. Un ilimitado no se renueva por cuota.
     */
    public function puedeRenovar(int $bytesUsados): bool
    {
        $cuotaGb = $this->esCompra() ? $this->gigas : $this->hotspotPerfil?->cuota_gb;
        $cuota = RadiusHotspotSyncService::cuotaGbABytes($cuotaGb);

        return $cuota !== null && max(0, $bytesUsados) >= $cuota;
    }

    /**
     * @return list<int>
     */
    public static function slotsDisponibles(?int $permitidos = null): array
    {
        $tope = $permitidos === null ? self::MAX_POR_CLIENTE : max(1, min(self::MAX_POR_CLIENTE, $permitidos));

        return range(1, $tope);
    }

    /**
     * @param  list<int>  $ocupados
     * @return list<int>
     */
    public static function slotsLibresDe(array $ocupados, ?int $permitidos = null): array
    {
        return array_values(array_diff(self::slotsDisponibles($permitidos), array_map('intval', $ocupados)));
    }

    /**
     * Slots por encima del plan, hasta el tope de 3. Esos se habilitan comprando gigas o ilimitado.
     *
     * @param  list<int>  $ocupados
     * @return list<int>
     */
    public static function slotsCompraDe(array $ocupados, int $delPlan): array
    {
        $desde = $delPlan + 1;
        if ($desde > self::MAX_POR_CLIENTE) {
            return [];
        }

        return array_values(array_diff(range($desde, self::MAX_POR_CLIENTE), array_map('intval', $ocupados)));
    }

    /**
     * La cuenta ocupa un slot que el plan actual del cliente ya no incluye: queda suspendida.
     */
    public function fueraDelPlan(?int $permitidos = null): bool
    {
        if ($this->esCompra()) {
            return false;
        }

        if ($permitidos === null) {
            $cliente = $this->relationLoaded('cliente')
                ? $this->cliente
                : ($this->cliente_id ? $this->cliente : null);
            if (! $cliente) {
                return false;
            }
            $permitidos = $cliente->slotsHotspotPermitidos();
        }

        return (int) $this->slot_numero > $permitidos;
    }

    public static function usernameDesdeDocumento(Cliente $cliente, int $slot): ?string
    {
        $base = Cliente::cedulaSinSeparadores($cliente->cedula);
        if ($base === '') {
            return null;
        }

        return $slot <= 1 ? $base : $base.'-'.$slot;
    }

    public static function generarPassword(): string
    {
        $min = 10 ** (self::PIN_DIGITOS - 1);
        $max = (10 ** self::PIN_DIGITOS) - 1;

        return (string) random_int($min, $max);
    }

    public static function pinOculto(?string $password = null): string
    {
        $n = ($password !== null && $password !== '')
            ? mb_strlen($password)
            : self::PIN_DIGITOS;

        return str_repeat('•', max($n, 1));
    }

    /**
     * @return list<string>
     */
    public static function reglasPin(bool $requerido = false): array
    {
        return [
            $requerido ? 'required' : 'nullable',
            'digits:'.self::PIN_DIGITOS,
        ];
    }

    public static function mensajePin(): string
    {
        return 'El PIN tiene que tener '.self::PIN_DIGITOS.' números.';
    }

    public static function recordarCliente(int $clienteId): void
    {
        if ($clienteId <= 0) {
            return;
        }

        $ids = collect(session(self::SESSION_RECIENTES, []))
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => $id <= 0 || $id === $clienteId)
            ->prepend($clienteId)
            ->unique()
            ->take(self::RECIENTES_MAX)
            ->values()
            ->all();

        session([self::SESSION_RECIENTES => $ids]);
    }

    /**
     * @return list<int>
     */
    public static function idsRecientes(): array
    {
        $session = collect(session(self::SESSION_RECIENTES, []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $ids = $session->take(self::RECIENTES_MAX);
        $faltan = self::RECIENTES_MAX - $ids->count();
        if ($faltan <= 0) {
            return $ids->all();
        }

        $fallback = self::query()
            ->select('cliente_id')
            ->selectRaw('MAX(COALESCE(last_synced, updated_at)) as tocado')
            ->whereNotNull('cliente_id')
            ->when($ids->isNotEmpty(), fn ($q) => $q->whereNotIn('cliente_id', $ids->all()))
            ->groupBy('cliente_id')
            ->orderByDesc('tocado')
            ->limit($faltan)
            ->pluck('cliente_id')
            ->map(fn ($id) => (int) $id);

        return $ids->concat($fallback)->all();
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class, 'router_id', 'router_id');
    }

    public function hotspotPerfil(): BelongsTo
    {
        return $this->belongsTo(HotspotPerfil::class, 'hotspot_perfil_id', 'hotspot_perfil_id');
    }
}
