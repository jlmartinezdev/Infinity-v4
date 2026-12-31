<?php

namespace App\Http\Controllers;

use App\Models\WaGuia;
use App\Services\WhatsApp\WaGuiaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WhatsAppGuiaController extends Controller
{
    public function index(Request $request, WaGuiaService $servicio): View
    {
        $conteo = WaGuia::query()->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado');
        $estado = (string) $request->query('estado', WaGuia::PROPUESTA);
        if (! in_array($estado, [WaGuia::PROPUESTA, WaGuia::APROBADA, WaGuia::DESCARTADA], true)) {
            $estado = WaGuia::PROPUESTA;
        }

        return view('whatsapp.guias', [
            'estado' => $estado,
            'conteo' => $conteo,
            'guias' => WaGuia::query()->where('estado', $estado)->orderByDesc('veces')->orderBy('id')->get(),
            'lleno' => mb_strlen($servicio->textoAprobadas()) > WaGuiaService::MAX_CARACTERES * 0.9,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        WaGuia::query()->create($this->validar($request) + $this->revision($request, WaGuia::APROBADA));

        return redirect()->route('whatsapp.guias.index', ['estado' => WaGuia::APROBADA])
            ->with('success', 'Guía guardada. Claude la usa desde el próximo mensaje.');
    }

    /** Guarda los cambios y, según el botón, aprueba, descarta o solo guarda. */
    public function update(Request $request, WaGuia $guia): RedirectResponse
    {
        $accion = $request->validate(['accion' => ['required', Rule::in(['aprobar', 'descartar', 'guardar'])]])['accion'];
        $datos = $accion === 'descartar' ? [] : $this->validar($request);
        if ($accion !== 'guardar') {
            $datos += $this->revision($request, $accion === 'aprobar' ? WaGuia::APROBADA : WaGuia::DESCARTADA);
        }
        $guia->update($datos);

        return back()->with('success', match ($accion) {
            'aprobar' => 'Guía aprobada. Claude la usa desde el próximo mensaje.',
            'descartar' => 'Guía descartada. Claude no la usa.',
            default => 'Cambios guardados.',
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validar(Request $request): array
    {
        return $request->validate([
            'titulo' => ['required', 'string', 'max:120'],
            'tema' => ['required', Rule::in(WaGuia::TEMAS)],
            'situacion' => ['required', 'string', 'max:300'],
            'guia' => ['required', 'string', 'max:2000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function revision(Request $request, string $estado): array
    {
        return ['estado' => $estado, 'revisada_por' => $request->user()?->getKey(), 'revisada_at' => now()];
    }
}
