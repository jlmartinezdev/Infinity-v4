<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\ClaudeSugerenciaService;
use App\Services\WhatsApp\WaGuiaService;
use App\Support\ScheduleOnceAfter;
use App\Support\WaAgenteSalud;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class WhatsAppEstudiarChatsCommand extends Command
{
    protected $signature = 'whatsapp:estudiar-chats
                            {--dias=180 : Cuántos días de chats leer}
                            {--tope-usd=6 : Deja de estudiar al llegar a este gasto}
                            {--estimar : Solo muestra cantidad y costo estimado}
                            {--retomar : Usa lo ya estudiado si la unión final falló}
                            {--si : No pregunta antes de gastar}
                            {--semanal : Lo usa la tarea programada; corre una sola vez por día}';

    protected $description = 'Claude estudia los chats y propone guías para aprobar en /whatsapp/guias';

    private const ARCHIVO = 'wa-guias/candidatas.json';

    public function handle(WaGuiaService $guias): int
    {
        // Se marca al empezar: si falla, no vuelve a gastar cada 15 minutos.
        if ($this->option('semanal')) {
            ScheduleOnceAfter::markDone('whatsapp-estudiar-chats');
        }
        $retomar = (bool) $this->option('retomar');
        $candidatas = $retomar ? (json_decode((string) Storage::disk('local')->get(self::ARCHIVO), true) ?: []) : [];
        if ($retomar && $candidatas === []) {
            $this->error('No hay un estudio anterior para retomar.');

            return self::FAILURE;
        }

        $pares = $retomar ? [] : $guias->pares(now()->subDays(max(1, (int) $this->option('dias'))));
        if (! $retomar) {
            $this->info(count($pares).' respuestas del equipo para estudiar. Costo estimado: USD '.number_format($guias->estimarUsd($pares), 2));
        }
        if ($this->option('estimar') || ($pares === [] && ! $retomar)) {
            return self::SUCCESS;
        }
        if (! filled(config('whatsapp.agent.claude.api_key'))) {
            $this->error('Falta ANTHROPIC_API_KEY en el .env.');

            return self::FAILURE;
        }
        if (! Schema::hasTable('wa_guias')) {
            $this->error('Falta la tabla wa_guias. Corra: php artisan migrate');

            return self::FAILURE;
        }
        if (! $this->option('si') && ! $this->confirm('¿Empezar el estudio?')) {
            return self::SUCCESS;
        }

        $tope = max(0.1, (float) $this->option('tope-usd'));
        $lotes = array_chunk($pares, WaGuiaService::PARES_POR_LOTE);
        // Los más nuevos primero: si se llega al tope, queda afuera lo más viejo.
        foreach (array_reverse($lotes) as $i => $lote) {
            if ($guias->costoUsd >= $tope) {
                $this->warn('Se llegó al tope de gasto. Quedaron '.(count($lotes) - $i).' lotes sin leer.');
                break;
            }
            try {
                $nuevas = $guias->estudiarLote($lote);
            } catch (\Throwable $e) {
                $motivo = ClaudeSugerenciaService::motivoDeError($e);
                $this->warn('Lote '.($i + 1).' falló: '.($motivo === 'excepcion' ? $e->getMessage() : WaAgenteSalud::explicar('claude_'.$motivo)));
                if (in_array($motivo, ['sin_credito', 'clave_invalida'], true)) {
                    break;
                }

                continue;
            }
            $candidatas = array_merge($candidatas, $nuevas);
            Storage::disk('local')->put(self::ARCHIVO, (string) json_encode($candidatas, JSON_UNESCAPED_UNICODE));
            $this->line('Lote '.($i + 1).' de '.count($lotes).': '.count($nuevas).' ideas');
        }
        if ($candidatas === []) {
            $this->warn('No salió ninguna guía.');

            return $lotes === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $n = $guias->guardarPropuestas($guias->unificar($candidatas));
        } catch (\Throwable $e) {
            $this->error('Falló la unión final: '.$e->getMessage());
            $this->line('Lo estudiado quedó guardado. Siga con: php artisan whatsapp:estudiar-chats --retomar');

            return self::FAILURE;
        }
        Storage::disk('local')->delete(self::ARCHIVO);
        $this->info("{$n} guías nuevas para revisar en ".route('whatsapp.guias.index').'. Gasto: USD '.number_format($guias->costoUsd, 2));

        return self::SUCCESS;
    }
}
