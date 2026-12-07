@php
    $telBtn = trim((string) ($cobro->cliente?->telefono ?? ''));
    $archivoBtn = 'recibo-'.preg_replace('/[^a-zA-Z0-9\-_.]+/', '_', (string) ($cobro->numero_recibo ?: $cobro->id)).'.png';
    $targetBtn = $target ?? '#recibo-contenido';
    $labelBtn = $label ?? 'Enviar imagen por WhatsApp';
    $ventanaAbierta = \App\Models\WhatsappMensaje::ventana24Abierta($telBtn);
    $clasesBtn = $class ?? (
        $ventanaAbierta
            ? 'inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white rounded-lg text-sm font-medium hover:bg-emerald-700'
            : 'inline-flex items-center gap-1.5 px-3 py-1 border border-gray-300 bg-gray-100 text-gray-400 rounded-lg text-sm font-medium cursor-not-allowed dark:border-gray-600 dark:bg-gray-800 dark:text-gray-500'
    );
    $tituloCerrada = 'Ventana de 24 h cerrada. La imagen se habilita cuando el cliente escribe por WhatsApp.';
@endphp
<button type="button"
        @if($ventanaAbierta)
            data-wa-abrir-imagen
            data-url="{{ route('cobros.enviar-whatsapp-imagen', $cobro) }}"
            data-target="{{ $targetBtn }}"
            data-telefono="{{ $telBtn }}"
            data-archivo="{{ $archivoBtn }}"
        @else
            disabled
            aria-disabled="true"
            title="{{ $tituloCerrada }}"
        @endif
        class="{{ $clasesBtn }}">
    <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492a.75.75 0 0 0 .917.917l4.458-1.495A11.953 11.953 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-2.387 0-4.584-.832-6.314-2.222l-.447-.372-2.627.882.882-2.627-.372-.447A9.96 9.96 0 0 1 2 12C2 6.486 6.486 2 12 2s10 4.486 10 10-4.486 10-10 10z"/></svg>
    <span class="flex flex-col items-start leading-tight">
        <span>{{ $labelBtn }}</span>
        @unless($ventanaAbierta)
            <span class="text-[10px] font-normal text-amber-700 dark:text-amber-300">Ventana 24 h</span>
        @endunless
    </span>
</button>
