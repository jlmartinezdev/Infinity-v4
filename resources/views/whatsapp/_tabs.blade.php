{{-- Tabs navegación WhatsApp --}}
@php
    $waTab = $waTab ?? 'estado';
    $tabs = [
        'estado' => ['label' => 'Estado', 'route' => 'whatsapp.index'],
        'mensajes' => ['label' => 'Mensajes', 'route' => 'whatsapp.mensajes'],
    ];
    if (\Illuminate\Support\Facades\Route::has('whatsapp.test-agente')) {
        $tabs['test-n8n'] = ['label' => 'Test agente', 'route' => 'whatsapp.test-agente'];
    } elseif (\Illuminate\Support\Facades\Route::has('whatsapp.test-n8n')) {
        $tabs['test-n8n'] = ['label' => 'Test agente', 'route' => 'whatsapp.test-n8n'];
    }
    $tabs += [
        'kpi' => ['label' => 'KPI', 'route' => 'whatsapp.kpi'],
        'accesos' => ['label' => 'Sin acceso', 'route' => 'whatsapp.accesos'],
        'disco' => ['label' => 'Disco', 'route' => 'sistema.disco'],
        'guias' => ['label' => 'Guías', 'route' => 'whatsapp.guias.index'],
        'casos' => ['label' => 'Casos', 'route' => 'whatsapp.casos.index'],
        'memoria' => ['label' => 'Memoria', 'route' => 'whatsapp.memoria.index'],
        'contactos' => ['label' => 'Contactos', 'route' => 'whatsapp.contactos'],
        'asuntos' => ['label' => 'Asuntos', 'route' => 'whatsapp.asuntos.index'],
        'recursos' => ['label' => 'Recursos', 'route' => 'whatsapp.recursos.index'],
        'enviar' => ['label' => 'Enviar', 'route' => 'whatsapp.enviar'],
    ];
    $waChats = \App\Models\WhatsappMensaje::cantidadChats();
@endphp
<div class="mb-4 flex flex-wrap items-center gap-2">
    @foreach($tabs as $key => $tab)
        @php $active = $waTab === $key; @endphp
        <a href="{{ route($tab['route']) }}"
           class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-sm transition
                  {{ $active
                      ? 'bg-emerald-600 text-white shadow-sm'
                      : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
            {{ $tab['label'] }}
            @if ($key === 'mensajes' && $waChats > 0)
                <span class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full px-1.5 text-[11px] font-semibold leading-5 {{ $active ? 'bg-white/25 text-white' : 'bg-emerald-600 text-white' }}">{{ number_format($waChats, 0, ',', '.') }}</span>
            @endif
        </a>
    @endforeach
</div>
