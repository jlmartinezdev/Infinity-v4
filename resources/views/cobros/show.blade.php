@extends('layouts.app')

@section('title', 'Recibo ' . $cobro->numero_recibo)

@section('content')
<div class="max-w-2xl mx-auto" id="recibo-print">
    <div class="mb-4 space-y-3 print:hidden">
        <div class="flex items-center justify-between gap-2">
            <a href="{{ route('cobros.index') }}" class="inline-flex items-center gap-1 text-sm font-medium text-green-600 hover:text-green-700 dark:text-green-400 dark:hover:text-green-300">&larr; Volver a cobros</a>
            @if(auth()->user()?->tienePermiso('cobros.eliminar'))
                <form action="{{ route('cobros.destroy', $cobro) }}" method="POST" class="inline-flex" onsubmit="return confirm('¿Eliminar este cobro? Se revertirá el estado de la factura asociada.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/20">
                        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        Eliminar
                    </button>
                </form>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800/60">
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="window.print()" class="inline-flex items-center gap-1.5 rounded-lg bg-green-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-700">
                    <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                    Imprimir recibo
                </button>
                <button type="button" data-copy-recibo-image data-target="#recibo-contenido" class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                    <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                    </svg>
                    Copiar imagen
                </button>
            </div>

            @if(config('whatsapp.enabled') || !empty($whatsappImagen))
            <div class="flex flex-wrap items-center gap-2">
                @if(config('whatsapp.enabled'))
                    <button type="button" id="btn-wa-recibo"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-emerald-600 text-emerald-700 dark:text-emerald-300 rounded-lg text-sm font-medium hover:bg-emerald-50 dark:hover:bg-emerald-900/30">
                        <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492a.75.75 0 0 0 .917.917l4.458-1.495A11.953 11.953 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-2.387 0-4.584-.832-6.314-2.222l-.447-.372-2.627.882.882-2.627-.372-.447A9.96 9.96 0 0 1 2 12C2 6.486 6.486 2 12 2s10 4.486 10 10-4.486 10-10 10z"/></svg>
                        Enviar recibo
                    </button>
                @endif
                @if(!empty($whatsappImagen))
                    @include('cobros._btn-wa-imagen', ['cobro' => $cobro, 'target' => '#recibo-contenido', 'label' => 'Enviar imagen'])
                @endif
            </div>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="mb-4 print:hidden rounded-lg bg-green-50 dark:bg-green-900/30 text-green-800 dark:text-green-200 px-4 py-3 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mb-4 print:hidden rounded-lg bg-red-50 dark:bg-red-900/30 text-red-800 dark:text-red-200 px-4 py-3 text-sm">{{ session('error') }}</div>
    @endif

    <div id="recibo-contenido">
        @include('cobros._recibo-contenido', ['esMulticobro' => false, 'pdfUrl' => route('cobros.recibo-pdf', $cobro)])
    </div>
</div>

@php
    $telRegistrado = trim((string) ($cobro->cliente?->telefono ?? ''));
@endphp
@if(!empty($whatsappImagen))
@include('cobros._modal-wa-imagen')
@endif
@if(config('whatsapp.enabled'))
<div id="modal-wa-recibo" class="fixed inset-0 z-50 hidden print:hidden" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="modal-wa-recibo-titulo">
    <div class="absolute inset-0 bg-black/60 backdrop-blur-sm" data-wa-cerrar></div>
    <div class="relative flex min-h-full items-center justify-center p-4">
        <div class="relative w-full max-w-md overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-800">
            <div class="flex items-start gap-3 border-b border-gray-200 px-5 py-4 dark:border-gray-700">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-400">
                    <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492a.75.75 0 0 0 .917.917l4.458-1.495A11.953 11.953 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-2.387 0-4.584-.832-6.314-2.222l-.447-.372-2.627.882.882-2.627-.372-.447A9.96 9.96 0 0 1 2 12C2 6.486 6.486 2 12 2s10 4.486 10 10-4.486 10-10 10z"/></svg>
                </span>
                <div class="min-w-0 flex-1">
                    <h2 id="modal-wa-recibo-titulo" class="text-base font-semibold text-gray-900 dark:text-gray-100">Enviar recibo por WhatsApp</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Recibo #{{ $cobro->numero_recibo }}@if($cobro->cliente) · {{ trim($cobro->cliente->nombre.' '.$cobro->cliente->apellido) }}@endif
                    </p>
                </div>
                <button type="button" data-wa-cerrar aria-label="Cerrar"
                        class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-700 dark:hover:text-gray-200">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <form action="{{ route('cobros.enviar-whatsapp', $cobro) }}" method="POST" id="form-wa-recibo">
                @csrf
                <input type="hidden" name="guardar_telefono" id="wa-guardar-telefono" value="0">

                <div class="space-y-3 px-5 py-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Enviar a</p>

                    <label data-wa-opcion class="flex items-center gap-3 rounded-xl border-2 p-3 transition {{ $telRegistrado === '' ? 'cursor-not-allowed opacity-50' : 'cursor-pointer' }}">
                        <input type="radio" name="destino" value="registrado" class="h-4 w-4 shrink-0 text-emerald-600 focus:ring-emerald-500"
                               {{ $telRegistrado !== '' ? 'checked' : 'disabled' }}>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-300">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">Número del cliente</span>
                            @if($telRegistrado !== '')
                                <span class="block font-mono text-sm text-gray-600 dark:text-gray-300">{{ $telRegistrado }}</span>
                            @else
                                <span class="block text-xs text-amber-700 dark:text-amber-300">El cliente no tiene teléfono registrado</span>
                            @endif
                        </span>
                    </label>

                    <label data-wa-opcion class="block cursor-pointer rounded-xl border-2 p-3 transition">
                        <span class="flex items-center gap-3">
                            <input type="radio" name="destino" value="otro" class="h-4 w-4 shrink-0 text-emerald-600 focus:ring-emerald-500"
                                   {{ $telRegistrado === '' ? 'checked' : '' }}>
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-300">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">Otro número</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">Se puede guardar como teléfono del cliente</span>
                            </span>
                        </span>
                        <span id="wa-telefono-otro-wrap" class="mt-3 block">
                            <input type="tel" name="telefono" id="wa-telefono-otro" maxlength="40" inputmode="tel" autocomplete="off"
                                   placeholder="Ej: 0981 123 456"
                                   class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 font-mono text-sm text-gray-900 focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                   {{ $telRegistrado === '' ? 'required' : 'disabled' }}>
                        </span>
                    </label>
                </div>

                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3 dark:border-gray-700 dark:bg-gray-900/40">
                    <button type="button" data-wa-cerrar
                            class="rounded-lg px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">
                        Cancelar
                    </button>
                    <button type="submit" id="btn-wa-recibo-enviar"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-500 disabled:cursor-wait disabled:opacity-70">
                        <svg class="h-4 w-4 shrink-0" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/><path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492a.75.75 0 0 0 .917.917l4.458-1.495A11.953 11.953 0 0 0 12 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-2.387 0-4.584-.832-6.314-2.222l-.447-.372-2.627.882.882-2.627-.372-.447A9.96 9.96 0 0 1 2 12C2 6.486 6.486 2 12 2s10 4.486 10 10-4.486 10-10 10z"/></svg>
                        <span data-wa-enviar-texto>Enviar</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@push('scripts')
<script src="{{ asset(mix('js/recibo-modo-local.js')) }}" defer></script>
<script src="{{ asset(mix('js/recibo-copy-image.js')) }}" defer></script>
<script>
(function() {
    var STORAGE_KEY = 'reciboPapelMm';
    function leerMm() {
        try {
            var v = localStorage.getItem(STORAGE_KEY);
            return v === '56' ? '56' : '80';
        } catch (e) {
            return '80';
        }
    }
    function aplicar() {
        var mm = leerMm();
        var el = document.getElementById('recibo-contenido');
        if (!el) return;
        el.style.maxWidth = mm + 'mm';
        el.style.marginLeft = 'auto';
        el.style.marginRight = 'auto';
        var sid = 'recibo-papel-print-css';
        var st = document.getElementById(sid);
        if (!st) {
            st = document.createElement('style');
            st.id = sid;
            document.head.appendChild(st);
        }
        st.textContent = '@media print { @page { margin: 4mm; size: ' + mm + 'mm auto; } #recibo-contenido { max-width: ' + mm + 'mm !important; } }';
    }
    aplicar();
    window.addEventListener('storage', function(e) {
        if (e.key === STORAGE_KEY) aplicar();
    });
})();

(function() {
    var modal = document.getElementById('modal-wa-recibo');
    var btn = document.getElementById('btn-wa-recibo');
    if (!modal || !btn) return;

    var inputOtro = document.getElementById('wa-telefono-otro');
    var radios = modal.querySelectorAll('input[name="destino"]');

    var wrapOtro = document.getElementById('wa-telefono-otro-wrap');
    var CLASES_ON = ['border-emerald-500', 'bg-emerald-50', 'dark:bg-emerald-900/20'];
    var CLASES_OFF = ['border-gray-200', 'dark:border-gray-600'];

    function syncDestino() {
        var destino = (modal.querySelector('input[name="destino"]:checked') || {}).value;
        var esOtro = destino === 'otro';
        if (inputOtro) {
            inputOtro.disabled = !esOtro;
            inputOtro.required = esOtro;
            if (esOtro) setTimeout(function() { inputOtro.focus(); }, 0);
        }
        if (wrapOtro) wrapOtro.classList.toggle('hidden', !esOtro);
        modal.querySelectorAll('[data-wa-opcion]').forEach(function(op) {
            var radio = op.querySelector('input[name="destino"]');
            var activa = !!(radio && radio.checked);
            CLASES_ON.forEach(function(c) { op.classList.toggle(c, activa); });
            CLASES_OFF.forEach(function(c) { op.classList.toggle(c, !activa); });
        });
    }

    function abrir() {
        modal.classList.remove('hidden');
        modal.setAttribute('aria-hidden', 'false');
        syncDestino();
    }
    function cerrar() {
        modal.classList.add('hidden');
        modal.setAttribute('aria-hidden', 'true');
    }

    var form = document.getElementById('form-wa-recibo');
    var btnEnviar = document.getElementById('btn-wa-recibo-enviar');
    var guardarInput = document.getElementById('wa-guardar-telefono');
    var telRegistrado = @json($telRegistrado);
    var enviando = false;

    function marcarEnviando() {
        enviando = true;
        if (btnEnviar) {
            btnEnviar.disabled = true;
            var texto = btnEnviar.querySelector('[data-wa-enviar-texto]');
            (texto || btnEnviar).textContent = 'Enviando…';
        }
        modal.querySelectorAll('[data-wa-cerrar]').forEach(function(el) {
            el.disabled = true;
            el.classList.add('pointer-events-none', 'opacity-50');
        });
    }

    function digitos(s) {
        return String(s || '').replace(/\D/g, '');
    }

    btn.addEventListener('click', abrir);
    modal.querySelectorAll('[data-wa-cerrar]').forEach(function(el) {
        el.addEventListener('click', function() {
            if (!enviando) cerrar();
        });
    });
    radios.forEach(function(r) {
        r.addEventListener('change', syncDestino);
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && !enviando && !modal.classList.contains('hidden')) cerrar();
    });
    syncDestino();
    if (form) {
        form.addEventListener('submit', function(e) {
            if (enviando) {
                e.preventDefault();
                return;
            }
            if (guardarInput) guardarInput.value = '0';

            var destino = (modal.querySelector('input[name="destino"]:checked') || {}).value;
            if (destino === 'otro' && inputOtro) {
                var tel = (inputOtro.value || '').trim();
                if (tel !== '') {
                    var distinto = digitos(tel) !== digitos(telRegistrado);
                    if (distinto) {
                        var msg = telRegistrado
                            ? '¿Guardar este número (' + tel + ') como teléfono del cliente?\n\nReemplaza el actual: ' + telRegistrado
                            : '¿Guardar este número (' + tel + ') como teléfono del cliente?';
                        if (confirm(msg)) {
                            if (guardarInput) guardarInput.value = '1';
                        }
                    }
                }
            }

            marcarEnviando();
        });
    }
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && !modal.classList.contains('hidden') && !enviando) cerrar();
    });
})();
</script>
@endpush

<style>
@media print {
    #recibo-print {
        max-width: none !important;
    }
    .recibo-termico,
    #recibo-print .recibo-bloque-linea-simple {
        box-shadow: none !important;
        border: none !important;
        border-radius: 0 !important;
        padding: 0.5rem !important;
        background: #fff !important;
        -webkit-print-color-adjust: economy;
        print-color-adjust: economy;
    }
    #recibo-print .recibo-matricial,
    #recibo-print .recibo-modo-wrapper[data-recibo-modo="sin_grafico"] > .recibo-bloque-estandar > .recibo-termico,
    #recibo-print .recibo-bloque-linea-simple {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace !important;
    }
    #recibo-print .recibo-modo-wrapper[data-recibo-modo="sin_grafico"] > .recibo-bloque-estandar > .recibo-termico {
        border: 1px dashed #000 !important;
    }
    /* Solo negro al imprimir (incluye modo oscuro y grises Tailwind) */
    #recibo-print .recibo-termico,
    #recibo-print .recibo-termico *,
    #recibo-print .recibo-bloque-linea-simple,
    #recibo-print .recibo-bloque-linea-simple * {
        color: #000 !important;
    }
    #recibo-print .recibo-termico svg:not(.qr-sorteo) {
        stroke: #000 !important;
        color: #000 !important;
    }
    #recibo-print svg.qr-sorteo,
    #recibo-print svg.qr-sorteo * {
        stroke: none !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}
</style>
@endsection
