<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Guía de atención sacada de los chats. Claude solo recibe las aprobadas. */
class WaGuia extends Model
{
    public const PROPUESTA = 'propuesta';

    public const APROBADA = 'aprobada';

    public const DESCARTADA = 'descartada';

    public const TEMAS = ['venta', 'cobertura', 'instalacion', 'pago', 'falla', 'wifi', 'tv', 'app', 'traslado', 'baja', 'trato', 'otro'];

    protected $table = 'wa_guias';

    protected $fillable = [
        'titulo', 'tema', 'situacion', 'guia', 'nota', 'veces', 'estado', 'revisada_por', 'revisada_at',
    ];

    protected function casts(): array
    {
        return ['veces' => 'integer', 'revisada_at' => 'datetime'];
    }
}
