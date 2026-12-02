<?php

namespace App\Http\Controllers;

use App\Exceptions\ChatInternoException;
use App\Models\Cliente;
use App\Services\ChatInternoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatInternoController extends Controller
{
    public function __construct(private readonly ChatInternoService $chat) {}

    public function index(Request $request)
    {
        return view('chat.index', [
            'config' => [
                'usuarioId' => (int) $request->user()->usuario_id,
                'nombre' => (string) $request->user()->name,
                'cargo' => $request->user()->cargo,
                'abrir' => $request->integer('c') ?: null,
                'urls' => [
                    'conversaciones' => route('chat.conversaciones'),
                    'usuarios' => route('chat.usuarios'),
                    'clientes' => route('chat.clientes'),
                    'clienteDetalle' => url('/clientes'),
                    'directos' => route('chat.directos'),
                    'grupos' => route('chat.grupos'),
                    'mensajes' => url('/chat/conversaciones'),
                    'atender' => url('/chat/mensajes'),
                ],
            ],
        ]);
    }

    public function conversaciones(Request $request): JsonResponse
    {
        return $this->responder(fn () => $this->chat->listarConversaciones($request->user()));
    }

    public function usuarios(Request $request): JsonResponse
    {
        return $this->responder(fn () => $this->chat->listarUsuarios($request->user()));
    }

    public function clientes(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['clientes' => []]);
        }

        $filas = Cliente::query()
            ->whereIn('estado', ['activo', 'inactivo', 'suspendido', 'solo_pedido'])
            ->buscarTexto($q)
            ->orderBy('nombre')
            ->limit(8)
            ->get(['cliente_id', 'nombre', 'apellido', 'cedula']);

        return response()->json([
            'clientes' => $filas->map(fn (Cliente $cliente) => [
                'id' => (int) $cliente->cliente_id,
                'nombre' => trim($cliente->nombre.' '.$cliente->apellido),
                'cedula' => $cliente->cedula,
            ])->values(),
        ]);
    }

    public function pendientes(Request $request): JsonResponse
    {
        return $this->responder(fn () => $this->chat->pendientes($request->user()));
    }

    public function avisos(Request $request): JsonResponse
    {
        $desde = max(0, (int) $request->query('desde', 0));

        return $this->responder(fn () => $this->chat->avisos($request->user(), $desde));
    }

    public function directos(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'usuario_id' => ['required', 'integer'],
        ]);

        return $this->responder(function () use ($request, $datos) {
            $resultado = $this->chat->abrirDirecto($request->user(), (int) $datos['usuario_id']);

            return response()->json($resultado, $resultado['creada'] ? 201 : 200);
        });
    }

    public function grupos(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'titulo' => ['required', 'string', 'max:120'],
            'usuario_ids' => ['required', 'array', 'min:1'],
            'usuario_ids.*' => ['integer'],
        ]);

        return $this->responder(fn () => response()->json(
            $this->chat->crearGrupo($request->user(), $datos['titulo'], $datos['usuario_ids']),
            201
        ));
    }

    public function mensajes(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'despues_de' => ['nullable', 'integer'],
        ]);

        return $this->responder(fn () => $this->chat->mensajes(
            $request->user(),
            $id,
            isset($datos['despues_de']) ? (int) $datos['despues_de'] : null,
        ));
    }

    public function enviar(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'cuerpo' => ['nullable', 'string', 'max:4000'],
            'archivo' => ['nullable', 'file', 'max:15360'],
            'asignados' => ['nullable', 'array'],
            'asignados.*' => ['integer'],
        ]);

        return $this->responder(fn () => response()->json($this->chat->enviar(
            $request->user(),
            $id,
            $datos['cuerpo'] ?? null,
            $request->file('archivo'),
            $request->boolean('requiere_accion'),
            $datos['asignados'] ?? [],
        ), 201));
    }

    public function atender(Request $request, int $id): JsonResponse
    {
        return $this->responder(fn () => $this->chat->atender($request->user(), $id));
    }

    public function eliminar(Request $request, int $id): JsonResponse
    {
        return $this->responder(fn () => $this->chat->eliminar($request->user(), $id));
    }

    public function reenviar(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'conversacion_id' => ['required', 'integer'],
        ]);

        return $this->responder(fn () => response()->json(
            $this->chat->reenviar($request->user(), $id, (int) $datos['conversacion_id']),
            201
        ));
    }

    public function adjunto(Request $request, int $id): StreamedResponse|\Symfony\Component\HttpFoundation\BinaryFileResponse|JsonResponse
    {
        try {
            $adjunto = $this->chat->adjuntoPara($request->user(), $id);
        } catch (ChatInternoException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $disco = Storage::disk($adjunto->disco ?: 'local');
        if (! $disco->exists($adjunto->ruta)) {
            return response()->json(['message' => 'El archivo ya no está disponible.'], 404);
        }

        $nombre = $this->nombreDescarga($adjunto->nombre_original);
        if ($this->chat->esImagenVista($adjunto->mime) && ! $request->boolean('descarga')) {
            return response()->file($disco->path($adjunto->ruta), [
                'Content-Type' => $adjunto->mime,
                'Content-Disposition' => 'inline; filename="'.$nombre.'"',
            ]);
        }

        return $disco->download($adjunto->ruta, $nombre);
    }

    /**
     * @param  callable(): mixed  $accion
     */
    private function responder(callable $accion): JsonResponse
    {
        try {
            $resultado = $accion();
            if ($resultado instanceof JsonResponse) {
                return $resultado;
            }

            return response()->json($resultado);
        } catch (ChatInternoException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    private function nombreDescarga(string $nombre): string
    {
        return str_replace(['"', "\r", "\n"], '', $nombre);
    }
}
