<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappRecurso extends Model
{
    protected $table = 'whatsapp_recursos';

    protected $fillable = [
        'nombre',
        'tipo',
        'mime',
        'path',
        'tamanio',
        'usuario_id',
    ];

    protected function casts(): array
    {
        return [
            'tamanio' => 'integer',
            'usuario_id' => 'integer',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id', 'usuario_id');
    }

    public function etiqueta(): string
    {
        return match ($this->tipo) {
            'image' => 'Foto',
            'video' => 'Video',
            'audio' => 'Audio',
            default => 'Archivo',
        };
    }

    public function tamanioLegible(): string
    {
        $bytes = (int) $this->tamanio;
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024).' KB';
        }

        return number_format($bytes / 1048576, 1, ',', '.').' MB';
    }

    public function nombreArchivo(): string
    {
        $ext = match ($this->mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'video/mp4' => 'mp4',
            'video/3gpp' => '3gp',
            'audio/mpeg' => 'mp3',
            'audio/aac' => 'aac',
            'audio/amr' => 'amr',
            'audio/ogg', 'audio/opus' => 'ogg',
            'audio/mp4' => 'm4a',
            default => 'bin',
        };

        $base = trim((string) $this->nombre) ?: 'recurso';
        $base = preg_replace('/[^\p{L}\p{N}\-_ ]+/u', '', $base) ?: 'recurso';

        return mb_substr($base, 0, 80).'.'.$ext;
    }
}
