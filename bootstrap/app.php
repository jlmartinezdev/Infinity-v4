<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'auth']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permiso' => \App\Http\Middleware\CheckPermiso::class,
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'flota.staff' => \App\Http\Middleware\EnsurePuedeVerFlotaStaff::class,
            'api.staff' => \App\Http\Middleware\EnsureStaffApi::class,
            'api.cliente' => \App\Http\Middleware\EnsureClientePortalApi::class,
            'wa.agent.secret' => \App\Http\Middleware\VerifyInterplusAgentSecret::class,
            'web.consulta' => \App\Http\Middleware\VerifyWebConsultaToken::class,
            'widget.red' => \App\Http\Middleware\VerifyWidgetRedToken::class,
            'mcp.whatsapp' => \App\Http\Middleware\VerifyMcpWhatsappToken::class,
        ]);
        // Usuario ya autenticado que visita /login → su dashboard
        $middleware->redirectUsersTo(function () {
            $user = auth()->user();
            if ($user && $user->esClientePortal()) {
                return '/login';
            }

            return '/';
        });
        $middleware->redirectGuestsTo(function (\Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return '/login';
        });
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Creación automática de facturas internas: clientes activos con servicio; líneas A/S/C (día configurable)
        $diaFactura = (int) \App\Models\FacturacionParametro::obtener('dia_creacion_factura_automatica', 1);
        $horaFactura = '01:00'; // Ejecuta a la 1:00 AM el día configurado
        $schedule->command('facturas:crear-internas-automaticas')
            ->monthlyOn($diaFactura, (string) $horaFactura)
            ->before(function () {
                Log::info('Tarea iniciado: facturas:crear-internas-automaticas');
            });

        // Corte automático por falta de pago (día y hora configurables; si cae domingo se ejecuta el lunes)
        $hora = \App\Models\FacturacionParametro::obtener('hora_corte_automatico', '09:00');
        $schedule->command('servicios:corte-automatico')
            ->dailyAt((string) $hora)
            ->when(fn () => \App\Models\FacturacionParametro::esDiaCorteEfectivo())
            ->before(function () {
                Log::info('Tarea iniciado: servicios:corte-automatico');
            });

        // Promesas de pago vencidas (fecha/hora acordada superada → suspender si sigue el saldo)
        $schedule->command('promesas:procesar-vencidas')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->before(function () {
                Log::info('Tarea iniciado: promesas:procesar-vencidas');
            });

        $schedule->command('mikrotik:procesar-pendientes')
            ->everyTenMinutes()
            ->withoutOverlapping()
            ->before(function () {
                Log::info('Tarea iniciado: mikrotik:procesar-pendientes');
            });

        // Ping ICMP a IP de gestión de routers (cada 60 s; sin auditoría/notificaciones)
        $schedule->command('mikrotik:ping-routers')
            ->everyMinute()
            ->withoutOverlapping(1)
            ->before(function () {
                Log::info('Tarea iniciado: mikrotik:ping-routers');
            });

        $schedule->command('sistema:vigilar-disco')
            ->everyFifteenMinutes()
            ->withoutOverlapping(5);

        $schedule->command('soporte:vigilar-puertos')
            ->everyMinute()
            ->withoutOverlapping(2);

        $schedule->command('aps-wireless:ping')
            ->everyMinute()
            ->withoutOverlapping(2)
            ->before(function () {
                Log::info('Tarea iniciado: aps-wireless:ping');
            });

        $schedule->command('mikrotik:check-isp-salida')
            ->everyMinute()
            ->withoutOverlapping(2)
            ->before(function () {
                Log::info('Tarea iniciado: mikrotik:check-isp-salida');
            });

        if (config('monitoreo.habilitado', true)) {
            $schedule->command('monitoreo:ping-servicios')
                ->cron('*/7 * * * *')
                ->withoutOverlapping(10)
                ->before(function () {
                    Log::info('Tarea iniciado: monitoreo:ping-servicios');
                });
        }

        // Avisos WhatsApp vencimiento cuentas TV (hora del panel; si el PC estaba apagado, corre al encender)
        $schedule->command('tv:avisar-vencimientos')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->when(fn () => \App\Support\TvAvisoConfig::enabled()
                && \App\Support\ScheduleOnceAfter::due('tv-avisar', \App\Support\TvAvisoConfig::hora()))
            ->before(function () {
                Log::info('Tarea iniciado: tv:avisar-vencimientos');
            });

        // Push FCM: facturas internas por vencer (días = notificacion_dias_antes)
        $schedule->command('fcm:avisar-facturas-por-vencer')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->when(fn () => \App\Support\ScheduleOnceAfter::due('fcm-facturas', '09:00'))
            ->before(function () {
                Log::info('Tarea iniciado: fcm:avisar-facturas-por-vencer');
            });

        // Recorrido de técnicos: a la noche (o al encender, si el PC estaba apagado)
        // queda el resumen del día y se borran los puntos detallados.
        // Señal óptica y de antena: madrugada, o al encender si el equipo estaba apagado.
        $schedule->command('senal:leer-diaria')
            ->everyFifteenMinutes()
            ->withoutOverlapping(150)
            ->when(fn () => \App\Support\ScheduleOnceAfter::due('senal-diaria', '04:00'))
            ->before(function () {
                Log::info('Tarea iniciado: senal:leer-diaria');
            });

        // El encargo de un chat de WhatsApp dura solo el día. A la noche se suelta.
        $schedule->command('whatsapp:soltar-encargos')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->when(fn () => \App\Support\ScheduleOnceAfter::due('whatsapp-soltar-encargos', '00:10'))
            ->before(function () {
                Log::info('Tarea iniciado: whatsapp:soltar-encargos');
            });

        // Los lunes Claude estudia la semana y propone guías. Nadie las usa hasta aprobarlas.
        $schedule->command('whatsapp:estudiar-chats --dias=7 --tope-usd=1 --si --semanal')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->runInBackground()
            ->when(fn () => config('whatsapp.agent.backend') === 'claude'
                && now()->isMonday()
                && \App\Support\ScheduleOnceAfter::due('whatsapp-estudiar-chats', '05:30'))
            ->before(function () {
                Log::info('Tarea iniciado: whatsapp:estudiar-chats');
            });

        $schedule->command('staff:cerrar-recorridos')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->when(fn () => \App\Support\ScheduleOnceAfter::due('staff-cerrar-recorridos', '00:10'))
            ->before(function () {
                Log::info('Tarea iniciado: staff:cerrar-recorridos');
            });

        // Loyalty: vencer lotes de puntos (FIFO)
        $schedule->command('loyalty:expirar-puntos')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->when(fn () => \App\Support\ScheduleOnceAfter::due('loyalty-expirar', '00:15'))
            ->before(function () {
                Log::info('Tarea iniciado: loyalty:expirar-puntos');
            });

        // Backup BD → Google Drive (hora configurable; reintenta si falló)
        $schedule->command('backup:drive')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/schedule-backup-drive.log'))
            ->when(function () {
                if (! app(\App\Services\GoogleDriveUploader::class)->isConfigured()) {
                    return false;
                }

                return \App\Support\ScheduleOnceAfter::due(
                    'backup-drive',
                    \App\Support\BackupScheduleConfig::hora()
                );
            })
            ->before(function () {
                Log::info('Tarea iniciado: backup:drive');
            });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function ($request, \Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })->create();
