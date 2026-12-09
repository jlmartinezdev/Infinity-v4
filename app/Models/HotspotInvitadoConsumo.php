<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HotspotInvitadoConsumo extends Model
{
    protected $table = 'hotspot_invitado_consumo';

    protected $fillable = [
        'router_id',
        'mac',
        'hostname',
        'ip',
        'bytes_bajada',
        'bytes_subida',
        'sesion_bajada',
        'sesion_subida',
    ];

    protected $casts = [
        'router_id' => 'integer',
        'bytes_bajada' => 'integer',
        'bytes_subida' => 'integer',
        'sesion_bajada' => 'integer',
        'sesion_subida' => 'integer',
    ];

    public function total(): int
    {
        return max(0, (int) $this->bytes_bajada) + max(0, (int) $this->bytes_subida);
    }
}
