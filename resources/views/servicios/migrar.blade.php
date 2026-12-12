@extends('layouts.app')

@section('title', 'Migrar servicio')

@section('content')
<div class="max-w-2xl mx-auto">
    <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100 mb-6">Migrar servicio #{{ $servicio->servicio_id }}</h1>

    <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-4 mb-6">
        <p class="text-sm font-medium text-amber-800 dark:text-amber-200">Origen (nodo actual)</p>
        <p class="text-sm text-amber-700 dark:text-amber-300 mt-1">
            {{ $servicio->cliente->nombre ?? '' }} {{ $servicio->cliente->apellido ?? '' }} —
            Nodo: {{ $servicio->pool?->router?->nodo?->descripcion ?? '—' }} —
            Pool: {{ trim((string) ($servicio->pool?->descripcion ?? '')) !== '' ? $servicio->pool->descripcion : ($servicio->pool?->ip_range ?? '—') }}
            @if(trim((string) ($servicio->pool?->descripcion ?? '')) !== '' && $servicio->pool?->ip_range)
                · {{ $servicio->pool->ip_range }}
            @endif
            ({{ $servicio->pool?->router?->nombre ?? '—' }}) —
            IP: {{ $servicio->ip ?? '—' }} —
            Plan: {{ $servicio->plan?->nombre ?? '—' }}
        </p>
        @if($servicio->usuario_pppoe)
            <p class="text-xs text-amber-700/90 dark:text-amber-300/90 mt-2">
                Al confirmar, se eliminará el usuario PPPoE <strong class="font-mono">{{ $servicio->usuario_pppoe }}</strong> del MikroTik del nodo actual y se creará o actualizará en el router del nodo destino.
            </p>
        @endif
    </div>

    <div class="bg-white dark:bg-gray-800 rounded-xl shadow border border-gray-200 dark:border-gray-700 p-6">
        <form action="{{ route('servicios.migrar-store', $servicio->servicio_id) }}" method="POST" id="form-migrar">
            @csrf
            <div class="space-y-6">
                <div>
                    <label for="pool-picker-btn" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Pool destino (otro nodo) *</label>
                    @php
                        $gruposPool = $poolsDestino
                            ->sortBy(function ($p) {
                                $nodo = mb_strtolower(trim((string) ($p->router?->nodo?->descripcion ?? 'sin nodo')));
                                $pool = mb_strtolower(trim((string) ($p->descripcion ?: $p->ip_range ?: '')));

                                return $nodo.' '.$pool;
                            })
                            ->groupBy(fn ($p) => trim((string) ($p->router?->nodo?->descripcion ?? '')) ?: 'Sin nodo');
                    @endphp
                    <div class="relative" id="pool-picker" hidden>
                        <button type="button" id="pool-picker-btn" aria-haspopup="listbox" aria-expanded="false"
                            class="w-full px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 flex items-center justify-between gap-3 text-left">
                            <span class="min-w-0">
                                <span id="pool-picker-title" class="block truncate text-sm text-gray-500 dark:text-gray-400">Seleccione pool destino</span>
                                <span id="pool-picker-sub" class="hidden truncate text-xs text-gray-500 dark:text-gray-400"></span>
                            </span>
                            <svg class="w-4 h-4 shrink-0 text-gray-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
                        </button>
                        <div id="pool-picker-menu" hidden role="listbox" aria-labelledby="pool-picker-btn"
                            class="absolute z-30 mt-1 w-full max-h-80 overflow-auto rounded-lg border border-gray-200 dark:border-gray-600 bg-white dark:bg-gray-800 shadow-xl py-1">
                            @foreach($gruposPool as $nodoNom => $poolsNodo)
                                @php
                                    $nodoTxt = trim((string) $nodoNom);
                                    $etiquetaNodo = $nodoTxt;
                                    if (preg_match('/^(N\d+)/u', $nodoTxt, $nodoMatch) && mb_strtolower($nodoMatch[1]) !== mb_strtolower($nodoTxt)) {
                                        $etiquetaNodo = $nodoMatch[1].' · '.$nodoTxt;
                                    }
                                @endphp
                                <div class="sticky top-0 z-10 px-3 pt-2.5 pb-1 text-xs font-medium text-gray-500 dark:text-gray-400 bg-white dark:bg-gray-800">{{ $etiquetaNodo }}</div>
                                @foreach($poolsNodo as $p)
                                    @php
                                        $poolDesc = trim((string) ($p->descripcion ?? ''));
                                        $poolRango = trim((string) ($p->ip_range ?? ''));
                                        $poolNom = $poolDesc !== '' ? $poolDesc : ($poolRango !== '' ? $poolRango : '#'.$p->pool_id);
                                        $routerNom = $p->router?->nombre ?? '—';
                                        $poolSub = $poolRango !== '' ? $poolRango.' · '.$routerNom : $routerNom;
                                    @endphp
                                    <button type="button" role="option" data-pool-id="{{ $p->pool_id }}" data-title="{{ $poolNom }}" data-sub="{{ $etiquetaNodo }} · {{ $poolSub }}"
                                        class="pool-opt w-full text-left px-3 py-2 hover:bg-gray-100 dark:hover:bg-gray-700/80">
                                        <span class="block text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $poolNom }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $poolSub }}</span>
                                    </button>
                                @endforeach
                            @endforeach
                        </div>
                    </div>
                    <select name="pool_id" id="pool_id" required
                        class="w-full px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100">
                        <option value="">Seleccione pool destino</option>
                        @foreach($gruposPool as $nodoNom => $poolsNodo)
                            @php
                                $nodoTxt = trim((string) $nodoNom);
                                $etiquetaNodo = $nodoTxt;
                                if (preg_match('/^(N\d+)/u', $nodoTxt, $nodoMatch) && mb_strtolower($nodoMatch[1]) !== mb_strtolower($nodoTxt)) {
                                    $etiquetaNodo = $nodoMatch[1].' · '.$nodoTxt;
                                }
                            @endphp
                            <optgroup label="{{ $etiquetaNodo }}">
                                @foreach($poolsNodo as $p)
                                    @php
                                        $poolDesc = trim((string) ($p->descripcion ?? ''));
                                        $poolRango = trim((string) ($p->ip_range ?? ''));
                                        $poolNom = $poolDesc !== '' ? $poolDesc : ($poolRango !== '' ? $poolRango : '#'.$p->pool_id);
                                        $routerNom = $p->router?->nombre ?? '—';
                                        $opcion = $poolNom.($poolRango !== '' && $poolDesc !== '' ? ' · '.$poolRango : '').' ('.$routerNom.')';
                                    @endphp
                                    <option value="{{ $p->pool_id }}" @selected(old('pool_id') == $p->pool_id)>{{ $opcion }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @error('pool_id')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="ip" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">IP asignada *</label>
                    <select name="ip" id="ip" required
                        class="w-full px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100">
                        <option value="">Primero seleccione un pool</option>
                    </select>
                    @error('ip')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="plan_id" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Plan (opcional: cambiar plan)</label>
                    <select name="plan_id" id="plan_id"
                        class="w-full px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100">
                        @foreach($planes as $plan)
                            <option value="{{ $plan->plan_id }}" {{ old('plan_id', $servicio->plan_id) == $plan->plan_id ? 'selected' : '' }}>
                                {{ $plan->nombre }}
                            </option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Si cambia el plan, se sincronizará con MikroTik al migrar.</p>
                    @error('plan_id')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="mt-6 flex flex-wrap gap-3">
                <button type="submit"
                    class="inline-flex items-center px-4 py-2 bg-blue-600 text-white rounded-lg font-medium hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800">
                    Migrar servicio
                </button>
                <a href="{{ route('servicios.index') }}"
                    class="inline-flex items-center px-4 py-2 bg-gray-200 dark:bg-gray-600 text-gray-800 dark:text-gray-200 rounded-lg font-medium hover:bg-gray-300 dark:hover:bg-gray-500 focus:outline-none">
                    Cancelar
                </a>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<style>
    #pool-picker-menu .pool-opt.is-on { background: rgb(243 244 246); }
    .dark #pool-picker-menu .pool-opt.is-on { background: rgb(55 65 81); }
</style>
<script>
(function() {
    var poolSelect = document.getElementById('pool_id');
    var ipSelect = document.getElementById('ip');
    var ipsUrl = "{{ $ipsDisponiblesUrl }}";
    var oldIp = "{{ old('ip') }}";
    var picker = document.getElementById('pool-picker');
    var pickerBtn = document.getElementById('pool-picker-btn');
    var pickerMenu = document.getElementById('pool-picker-menu');
    var pickerTitle = document.getElementById('pool-picker-title');
    var pickerSub = document.getElementById('pool-picker-sub');

    function cerrarPicker() {
        if (!pickerMenu) return;
        pickerMenu.hidden = true;
        pickerBtn.setAttribute('aria-expanded', 'false');
    }

    function pintarSeleccion() {
        if (!picker) return;
        var id = poolSelect.value;
        var elegido = null;
        pickerMenu.querySelectorAll('[data-pool-id]').forEach(function(el) {
            var activo = el.getAttribute('data-pool-id') === id;
            el.classList.toggle('is-on', activo);
            el.setAttribute('aria-selected', activo ? 'true' : 'false');
            if (activo) elegido = el;
        });
        if (!elegido) {
            pickerTitle.textContent = 'Seleccione pool destino';
            pickerTitle.classList.add('text-gray-500', 'dark:text-gray-400');
            pickerTitle.classList.remove('font-medium', 'text-gray-900', 'dark:text-gray-100');
            pickerSub.textContent = '';
            pickerSub.classList.add('hidden');
            return;
        }
        pickerTitle.textContent = elegido.getAttribute('data-title') || '';
        pickerTitle.classList.remove('text-gray-500', 'dark:text-gray-400');
        pickerTitle.classList.add('font-medium', 'text-gray-900', 'dark:text-gray-100');
        pickerSub.textContent = elegido.getAttribute('data-sub') || '';
        pickerSub.classList.remove('hidden');
    }

    if (picker && pickerMenu && pickerBtn) {
        poolSelect.hidden = true;
        poolSelect.removeAttribute('required');
        picker.hidden = false;
        pintarSeleccion();

        pickerBtn.addEventListener('click', function() {
            var abrir = pickerMenu.hidden;
            pickerMenu.hidden = !abrir;
            pickerBtn.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        });

        pickerMenu.addEventListener('click', function(e) {
            var opt = e.target.closest('[data-pool-id]');
            if (!opt) return;
            poolSelect.value = opt.getAttribute('data-pool-id');
            poolSelect.dispatchEvent(new Event('change'));
            pintarSeleccion();
            cerrarPicker();
        });

        document.addEventListener('click', function(e) {
            if (!picker.contains(e.target)) cerrarPicker();
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') cerrarPicker();
        });

        poolSelect.form.addEventListener('submit', function(e) {
            if (!poolSelect.value) {
                e.preventDefault();
                pickerMenu.hidden = false;
                pickerBtn.setAttribute('aria-expanded', 'true');
                pickerBtn.focus();
            }
        });
    }

    function cargarIps() {
        var poolId = poolSelect.value;
        ipSelect.innerHTML = '<option value="">Cargando...</option>';
        ipSelect.disabled = true;

        if (!poolId) {
            ipSelect.innerHTML = '<option value="">Primero seleccione un pool</option>';
            return;
        }

        fetch(ipsUrl + '?pool_id=' + encodeURIComponent(poolId))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var ips = data.ips || [];
                ipSelect.innerHTML = '<option value="">Seleccione IP</option>';
                ips.forEach(function(ip) {
                    var opt = document.createElement('option');
                    opt.value = ip;
                    opt.textContent = ip;
                    if (ip === oldIp) opt.selected = true;
                    ipSelect.appendChild(opt);
                });
                ipSelect.disabled = false;
            })
            .catch(function() {
                ipSelect.innerHTML = '<option value="">Error al cargar IPs</option>';
                ipSelect.disabled = false;
            });
    }

    poolSelect.addEventListener('change', cargarIps);

    if (poolSelect.value) {
        cargarIps();
    }
})();
</script>
@endpush
@endsection
