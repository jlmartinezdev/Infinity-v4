@extends('layouts.app')

@section('title', 'WhatsApp - Recursos')

@section('content')
<div class="mx-auto max-w-[1400px]">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">WhatsApp</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Fotos, videos y audios para enviar desde un chat</p>
        </div>
    </div>

    @include('whatsapp._tabs')

    @if (session('ok'))
        <p class="mb-4 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">{{ session('ok') }}</p>
    @endif
    @if ($errors->any())
        <p class="mb-4 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950/40 dark:text-rose-200">{{ $errors->first() }}</p>
    @endif

    @if ($puedeEditar)
        <form method="POST" action="{{ route('whatsapp.recursos.store') }}" enctype="multipart/form-data" id="form-recurso" class="mb-5 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
            @csrf
            <div id="zona-recurso" class="flex flex-wrap items-end gap-3 rounded-lg border border-dashed border-gray-300 px-3 py-3 dark:border-gray-600">
                <label class="block min-w-[220px] flex-1">
                    <span class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">Archivos</span>
                    <input type="file" name="archivos[]" multiple required accept="image/jpeg,image/png,video/mp4,video/3gpp,audio/mpeg,audio/ogg,audio/aac,audio/mp4,.mp3,.ogg,.m4a,.aac,.amr,.jpg,.jpeg,.png,.mp4,.3gp" class="block w-full text-sm text-gray-700 file:mr-3 file:rounded-full file:border-0 file:bg-emerald-600 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-white dark:text-gray-200">
                </label>
                <label class="block w-full max-w-xs">
                    <span class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">Nombre</span>
                    <input type="text" name="nombre" maxlength="120" placeholder="Opcional, si subís uno solo" class="w-full rounded-lg border-0 bg-gray-100 px-3 py-2 text-sm dark:bg-gray-900">
                </label>
                <button type="submit" class="rounded-full bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-500">Subir</button>
            </div>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">JPG o PNG hasta 5 MB. MP4, MP3, OGG o M4A hasta 16 MB. Podés soltar los archivos en el recuadro.</p>
        </form>
    @endif

    <div class="mb-4 flex flex-wrap gap-2">
        @foreach (['' => 'Todos', 'image' => 'Fotos', 'video' => 'Videos', 'audio' => 'Audios'] as $clave => $texto)
            <a href="{{ route('whatsapp.recursos.index', $clave === '' ? [] : ['tipo' => $clave]) }}"
               class="rounded-full px-3 py-1 text-sm {{ ($tipo ?? '') === $clave ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300' }}">{{ $texto }}</a>
        @endforeach
    </div>

    @if ($recursos->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 px-6 py-16 text-center dark:border-gray-700">
            <p class="text-sm text-gray-500 dark:text-gray-400">Todavía no hay recursos. Subí una foto, un video o un audio para tenerlos a mano en el chat.</p>
        </div>
    @else
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
            @foreach ($recursos as $recurso)
                @php $url = route('whatsapp.recursos.archivo', $recurso); @endphp
                <article class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                    <div class="relative aspect-square bg-gray-100 dark:bg-gray-900">
                        @if ($recurso->tipo === 'image')
                            <img src="{{ $url }}" alt="" class="h-full w-full object-cover" loading="lazy">
                        @elseif ($recurso->tipo === 'video')
                            <video src="{{ $url }}" class="h-full w-full object-cover" muted preload="metadata" controls></video>
                        @else
                            <div class="flex h-full flex-col items-center justify-center gap-2 px-3">
                                <span class="text-xs font-semibold uppercase tracking-wide text-emerald-600">Audio</span>
                                <audio src="{{ $url }}" controls preload="none" class="w-full"></audio>
                            </div>
                        @endif
                        <span class="absolute left-2 top-2 rounded-full bg-black/60 px-2 py-0.5 text-[11px] font-semibold text-white">{{ $recurso->etiqueta() }}</span>
                    </div>
                    <div class="flex items-start gap-2 px-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-900 dark:text-gray-100" title="{{ $recurso->nombre }}">{{ $recurso->nombre }}</p>
                            <p class="text-[11px] text-gray-500">{{ $recurso->tamanioLegible() }}</p>
                        </div>
                        @if ($puedeEditar)
                            <form method="POST" action="{{ route('whatsapp.recursos.destroy', $recurso) }}" onsubmit="return confirm('¿Eliminar este recurso? No se borra de los chats donde ya se envió.')">
                                @csrf
                                @method('DELETE')
                                @if ($tipo)
                                    <input type="hidden" name="tipo" value="{{ $tipo }}">
                                @endif
                                <button type="submit" class="rounded-full px-2 py-1 text-[11px] font-semibold text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40">Quitar</button>
                            </form>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
<script>
(function () {
    var zona = document.getElementById('zona-recurso');
    var form = document.getElementById('form-recurso');
    if (!zona || !form) return;
    var input = form.querySelector('input[type="file"]');
    ['dragenter', 'dragover'].forEach(function (nombre) {
        zona.addEventListener(nombre, function (ev) {
            ev.preventDefault();
            zona.classList.add('bg-emerald-50', 'dark:bg-emerald-950/30');
        });
    });
    ['dragleave', 'drop'].forEach(function (nombre) {
        zona.addEventListener(nombre, function (ev) {
            ev.preventDefault();
            zona.classList.remove('bg-emerald-50', 'dark:bg-emerald-950/30');
        });
    });
    zona.addEventListener('drop', function (ev) {
        if (!ev.dataTransfer || !ev.dataTransfer.files || !ev.dataTransfer.files.length) return;
        input.files = ev.dataTransfer.files;
        form.requestSubmit();
    });
})();
</script>
@endsection
