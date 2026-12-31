@extends('layouts.app')

@section('title', 'WhatsApp - Guías')

@section('content')
@php
    $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
    $etiqueta = 'mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300';
    $temas = \App\Models\WaGuia::TEMAS;
    $filtros = ['propuesta' => 'Por revisar', 'aprobada' => 'Aprobadas', 'descartada' => 'Descartadas'];
    $puedeEditar = auth()->user()?->tienePermiso('whatsapp.editar') ?? false;
    $vacio = [
        'propuesta' => 'No hay guías por revisar.',
        'aprobada' => 'Todavía no hay guías aprobadas.',
        'descartada' => 'No hay guías descartadas.',
    ];
@endphp
<div class="mx-auto max-w-5xl">
    <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">WhatsApp</h1>
    <p class="mt-1 mb-4 text-sm text-gray-500 dark:text-gray-400">
        Claude estudia los chats y propone cómo atender cada situación. Solo usa las guías aprobadas.
    </p>

    @include('whatsapp._tabs', ['waTab' => 'guias'])

    @if(session('success'))
        <p class="mb-4 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-950/40 dark:text-red-200" role="alert">{{ $errors->first() }}</p>
    @endif
    @if($lleno)
        <p class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-100">
            Las guías aprobadas están llegando al límite. Las últimas pueden quedar afuera: descarte o acorte alguna.
        </p>
    @endif

    <div class="mb-4 flex flex-wrap items-center gap-2">
        @foreach($filtros as $clave => $nombre)
            <a href="{{ route('whatsapp.guias.index', ['estado' => $clave]) }}"
               @if($estado === $clave) aria-current="page" @endif
               class="rounded-lg px-3 py-1.5 text-sm {{ $estado === $clave
                    ? 'bg-emerald-600 font-medium text-white'
                    : 'border border-gray-300 text-gray-700 dark:border-gray-600 dark:text-gray-200' }}">
                {{ $nombre }} ({{ (int) ($conteo[$clave] ?? 0) }})
            </a>
        @endforeach
    </div>

    @if($puedeEditar && $estado === 'aprobada')
        <details class="mb-4 rounded-2xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
            <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100">Escribir una guía</summary>
            <form method="POST" action="{{ route('whatsapp.guias.store') }}" class="grid gap-3 border-t border-gray-200 p-4 dark:border-gray-700">
                @csrf
                @include('whatsapp._guia-campos', ['guia' => null])
                <div><button class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white">Guardar guía</button></div>
            </form>
        </details>
    @endif

    <div class="grid gap-4">
        @forelse($guias as $guia)
            <form method="POST" action="{{ route('whatsapp.guias.update', $guia) }}"
                  class="grid gap-3 rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                @csrf
                @method('PUT')
                <fieldset class="grid gap-3" @disabled(! $puedeEditar)>
                    @include('whatsapp._guia-campos', ['guia' => $guia])
                </fieldset>
                @if($guia->nota)
                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-100">Para revisar: {{ $guia->nota }}</p>
                @endif
                <div class="flex flex-wrap items-center gap-2">
                    @if($puedeEditar)
                        @if($estado !== 'aprobada')
                            <button name="accion" value="aprobar" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white">Aprobar</button>
                        @else
                            <button name="accion" value="guardar" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white">Guardar</button>
                        @endif
                        @if($estado !== 'descartada')
                            <button name="accion" value="descartar" formnovalidate class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 dark:border-gray-600 dark:text-gray-200">Descartar</button>
                        @endif
                    @endif
                    @if($guia->veces > 0)
                        <span class="text-xs text-gray-500 dark:text-gray-400">Vista en unos {{ $guia->veces }} chats</span>
                    @endif
                </div>
            </form>
        @empty
            <p class="rounded-2xl border border-gray-200 bg-white px-4 py-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">{{ $vacio[$estado] }}</p>
        @endforelse
    </div>
</div>
@endsection
