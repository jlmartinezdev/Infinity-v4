<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotspotPlan extends Model
{
    use Auditable;

    protected $table = 'hotspot_planes';

    protected $primaryKey = 'hotspot_plan_id';

    protected $fillable = [
        'nombre',
        'gigas',
        'precio',
        'vigencia_horas',
        'rate_limit',
        'orden',
        'mejor_gb',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'gigas' => 'integer',
            'precio' => 'integer',
            'vigencia_horas' => 'integer',
            'orden' => 'integer',
            'mejor_gb' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(HotspotVenta::class, 'hotspot_plan_id', 'hotspot_plan_id');
    }

    public function moverEnPortal(string $direccion): bool
    {
        $planes = static::query()
            ->orderBy('orden')
            ->orderBy('precio')
            ->orderBy('gigas')
            ->orderBy('hotspot_plan_id')
            ->get()
            ->values();
        $indice = $planes->search(fn (self $plan) => (int) $plan->getKey() === (int) $this->getKey());
        if ($indice === false) {
            return false;
        }
        $destino = $direccion === 'subir' ? $indice - 1 : $indice + 1;
        if ($destino < 0 || $destino >= $planes->count()) {
            return false;
        }

        $actual = $planes[$indice];
        $planes[$indice] = $planes[$destino];
        $planes[$destino] = $actual;
        foreach ($planes->values() as $posicion => $plan) {
            $orden = $posicion + 1;
            if ((int) $plan->orden !== $orden) {
                $plan->update(['orden' => $orden]);
            }
        }

        return true;
    }

    public function marcarMejorPrecio(bool $marcar): void
    {
        if ($marcar && $this->esIlimitado()) {
            return;
        }
        if ($marcar) {
            static::query()->where('mejor_gb', true)->update(['mejor_gb' => false]);
        }
        $this->update(['mejor_gb' => $marcar]);
    }

    public function esIlimitado(): bool
    {
        return (int) $this->gigas <= 0;
    }

    public function gigasTexto(): string
    {
        return $this->esIlimitado() ? 'Ilimitado' : ((int) $this->gigas).' GB';
    }

    public function precioTexto(): string
    {
        return number_format((int) $this->precio, 0, ',', '.').' Gs.';
    }

    public function vigenciaTexto(): string
    {
        $horas = (int) $this->vigencia_horas;
        if ($horas <= 0) {
            return $this->esIlimitado() ? 'Sin vencimiento' : 'Hasta agotar los gigas';
        }
        if ($horas % 24 === 0) {
            $dias = (int) ($horas / 24);

            return $dias === 1 ? '1 día' : $dias.' días';
        }

        return $horas === 1 ? '1 hora' : $horas.' horas';
    }
}
