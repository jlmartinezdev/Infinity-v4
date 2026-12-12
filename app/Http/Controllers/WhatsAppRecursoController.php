<?php

namespace App\Http\Controllers;

use App\Models\WhatsappMensaje;
use App\Models\WhatsappRecurso;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WhatsAppRecursoController extends Controller
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
    ) {}

    public function index(Request $request): View
    {
        $tipo = $this->tipoFiltro($request->query('tipo'));
        $recursos = WhatsappRecurso::query()
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->latest('id')
            ->limit(200)
            ->get();

        return view('whatsapp.recursos', [
            'waTab' => 'recursos',
            'recursos' => $recursos,
            'tipo' => $tipo,
            'puedeEditar' => (bool) $request->user()?->tienePermiso('whatsapp.editar'),
        ]);
    }

    public function json(Request $request): JsonResponse
    {
        $tipo = $this->tipoFiltro($request->query('tipo'));
        $recursos = WhatsappRecurso::query()
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (WhatsappRecurso $r) => $this->tarjeta($r));

        return response()->json(['ok' => true, 'recursos' => $recursos]);
    }

    public function archivo(WhatsappRecurso $recurso): BinaryFileResponse
    {
        $absolute = Storage::disk('local')->path($recurso->path);
        abort_unless(is_file($absolute), 404);

        return response()->file($absolute, [
            'Content-Type' => $recurso->mime,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->tienePermiso('whatsapp.editar'), 403);

        $request->validate([
            'archivos' => ['required', 'array', 'min:1', 'max:20'],
            'archivos.*' => ['file', 'max:16384'],
            'nombre' => ['nullable', 'string', 'max:120'],
        ]);

        $nombreUnico = $this->limpiarNombre((string) $request->input('nombre', ''));
        $guardados = 0;
        $errores = [];

        foreach ($request->file('archivos', []) as $archivo) {
            if (! $archivo instanceof UploadedFile) {
                continue;
            }
            $detectado = $this->tipoYMime($archivo);
            if ($detectado === null) {
                $errores[] = ($archivo->getClientOriginalName() ?: 'Archivo').': usá JPG, PNG, MP4, MP3, OGG o M4A.';
                continue;
            }
            $limite = $detectado['tipo'] === 'image' ? 5 * 1024 * 1024 : 16 * 1024 * 1024;
            if ($archivo->getSize() > $limite) {
                $mb = (int) round($limite / 1048576);
                $errores[] = ($archivo->getClientOriginalName() ?: 'Archivo').": supera {$mb} MB.";
                continue;
            }

            $relative = 'whatsapp-recursos/'.Str::uuid().'.'.$detectado['ext'];
            $binario = file_get_contents($archivo->getRealPath());
            if ($binario === false) {
                $errores[] = ($archivo->getClientOriginalName() ?: 'Archivo').': no se pudo leer.';
                continue;
            }
            Storage::disk('local')->put($relative, $binario);

            $nombre = $nombreUnico !== '' && count($request->file('archivos', [])) === 1
                ? $nombreUnico
                : $this->limpiarNombre(pathinfo((string) $archivo->getClientOriginalName(), PATHINFO_FILENAME));
            if ($nombre === '') {
                $nombre = 'Recurso';
            }

            WhatsappRecurso::query()->create([
                'nombre' => $nombre,
                'tipo' => $detectado['tipo'],
                'mime' => $detectado['mime'],
                'path' => $relative,
                'tamanio' => strlen($binario),
                'usuario_id' => $request->user()?->usuario_id ?: $request->user()?->getAuthIdentifier(),
            ]);
            $guardados++;
        }

        if ($guardados === 0) {
            return back()->withErrors(['archivos' => $errores[0] ?? 'No se guardó ningún archivo.'])->withInput();
        }

        $aviso = $guardados === 1 ? 'Recurso guardado.' : "Se guardaron {$guardados} recursos.";
        if ($errores !== []) {
            $aviso .= ' '.implode(' ', $errores);
        }

        return redirect()->route('whatsapp.recursos.index')->with('ok', $aviso);
    }

    public function destroy(Request $request, WhatsappRecurso $recurso)
    {
        abort_unless($request->user()?->tienePermiso('whatsapp.editar'), 403);
        Storage::disk('local')->delete($recurso->path);
        $recurso->delete();

        return redirect()->route('whatsapp.recursos.index', array_filter([
            'tipo' => $this->tipoFiltro($request->input('tipo')),
        ]))->with('ok', 'Recurso eliminado.');
    }

    public function enviar(Request $request, WhatsappRecurso $recurso): JsonResponse
    {
        abort_unless($request->user()?->tienePermiso('whatsapp.editar'), 403);

        $telefono = preg_replace('/\D+/', '', (string) $request->input('telefono', '')) ?: '';
        $telefono = $this->whatsapp->normalizePhone($telefono) ?? $telefono;
        if ($telefono === '') {
            return response()->json(['ok' => false, 'error' => 'Abrí un chat para enviar el recurso.'], 422);
        }

        $ultimaEntrada = WhatsappMensaje::query()
            ->where('telefono', $telefono)
            ->where('direccion', WhatsappMensaje::DIRECCION_ENTRADA)
            ->latest('id')
            ->first();
        $fuera = ! $ultimaEntrada
            || ($ultimaEntrada->created_at && $ultimaEntrada->created_at->lt(now()->subHours(24)));
        if ($fuera) {
            return response()->json(['ok' => false, 'error' => 'Fuera de la ventana de 24 h. El archivo no se puede enviar.'], 422);
        }

        $absolute = Storage::disk('local')->path($recurso->path);
        if (! is_file($absolute)) {
            return response()->json(['ok' => false, 'error' => 'El archivo ya no está guardado.'], 422);
        }

        $caption = trim((string) $request->input('caption', ''));
        $caption = $caption === '' ? null : mb_substr($caption, 0, 1024);
        $upload = new UploadedFile($absolute, $recurso->nombreArchivo(), $recurso->mime, null, true);
        $mensaje = $this->whatsapp->sendUploadedMedia($telefono, $upload, $caption, array_filter([
            'contexto_tipo' => 'manual_panel',
            'usuario_id' => $request->user()?->usuario_id ?: $request->user()?->getAuthIdentifier(),
        ]));
        $mensaje->load('usuario:usuario_id,name');

        if ($mensaje->estado === WhatsappMensaje::ESTADO_FALLIDO) {
            return response()->json([
                'ok' => false,
                'error' => 'Falló el envío: '.($mensaje->error_message ?: 'error Meta'),
                'mensaje' => $this->tarjetaMensaje($mensaje),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'mensaje' => $this->tarjetaMensaje($mensaje),
        ]);
    }

    /**
     * @return array{id:int,nombre:string,tipo:string,etiqueta:string,mime:string,url:string,tamanio:string}
     */
    private function tarjeta(WhatsappRecurso $recurso): array
    {
        return [
            'id' => $recurso->id,
            'nombre' => $recurso->nombre,
            'tipo' => $recurso->tipo,
            'etiqueta' => $recurso->etiqueta(),
            'mime' => $recurso->mime,
            'url' => route('whatsapp.recursos.archivo', $recurso, absolute: false),
            'tamanio' => $recurso->tamanioLegible(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tarjetaMensaje(WhatsappMensaje $m): array
    {
        $mediaReady = filled(data_get($m->payload, '_local.path'))
            && Storage::disk('local')->exists((string) data_get($m->payload, '_local.path'));

        return [
            'id' => $m->id,
            'direccion' => $m->direccion,
            'telefono' => $m->telefono,
            'tipo' => $m->tipo,
            'cuerpo' => $this->whatsapp->cuerpoVisibleMensaje($m),
            'estado' => $m->estado,
            'error_code' => $m->error_code,
            'error_message' => $m->error_message,
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
            'hora' => $m->created_at?->format('H:i'),
            'autor' => $m->esSalida() ? (trim((string) ($m->usuario?->name ?? '')) ?: null) : null,
            'dia' => $m->created_at?->format('Y-m-d'),
            'dia_label' => $m->created_at?->translatedFormat('d M Y'),
            'fallo' => $m->esFallido() ? $m->detalleFallo() : null,
            'media_url' => $mediaReady
                ? route('whatsapp.media', $m, absolute: false).'?v='.(data_get($m->payload, '_local.size') ?: $m->id)
                : null,
            'media_mime' => data_get($m->payload, '_local.mime'),
            'media_voice' => false,
            'media_ready' => $mediaReady,
        ];
    }

    private function tipoFiltro(mixed $tipo): ?string
    {
        $tipo = is_string($tipo) ? $tipo : '';

        return in_array($tipo, ['image', 'video', 'audio'], true) ? $tipo : null;
    }

    private function limpiarNombre(string $nombre): string
    {
        $nombre = trim(preg_replace('/\s+/', ' ', $nombre) ?? '');

        return mb_substr($nombre, 0, 120);
    }

    /**
     * @return array{tipo:string,mime:string,ext:string}|null
     */
    private function tipoYMime(UploadedFile $archivo): ?array
    {
        $mime = strtolower(trim(explode(';', (string) ($archivo->getMimeType() ?: $archivo->getClientMimeType()))[0]));
        $porExtension = [
            'jpg' => ['image', 'image/jpeg', 'jpg'],
            'jpeg' => ['image', 'image/jpeg', 'jpg'],
            'png' => ['image', 'image/png', 'png'],
            'mp4' => ['video', 'video/mp4', 'mp4'],
            '3gp' => ['video', 'video/3gpp', '3gp'],
            'mp3' => ['audio', 'audio/mpeg', 'mp3'],
            'aac' => ['audio', 'audio/aac', 'aac'],
            'amr' => ['audio', 'audio/amr', 'amr'],
            'ogg' => ['audio', 'audio/ogg', 'ogg'],
            'opus' => ['audio', 'audio/ogg', 'ogg'],
            'm4a' => ['audio', 'audio/mp4', 'm4a'],
        ];
        $tipo = $this->whatsapp->tipoDesdeMime($mime);
        if (in_array($tipo, ['image', 'video', 'audio'], true)) {
            $ext = match ($tipo) {
                'image' => $mime === 'image/png' ? 'png' : 'jpg',
                'video' => $mime === 'video/3gpp' ? '3gp' : 'mp4',
                default => match ($mime) {
                    'audio/mpeg' => 'mp3',
                    'audio/aac' => 'aac',
                    'audio/amr' => 'amr',
                    'audio/mp4' => 'm4a',
                    default => 'ogg',
                },
            };
            if ($mime === 'image/jpg') {
                $mime = 'image/jpeg';
            }

            return ['tipo' => $tipo, 'mime' => $mime, 'ext' => $ext];
        }

        $ext = strtolower($archivo->getClientOriginalExtension());
        if (! isset($porExtension[$ext])) {
            return null;
        }
        [$tipo, $mime, $ext] = $porExtension[$ext];

        return ['tipo' => $tipo, 'mime' => $mime, 'ext' => $ext];
    }
}
