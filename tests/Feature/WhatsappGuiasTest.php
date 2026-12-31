<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Models\User;
use App\Models\WaGuia;
use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ClaudeSugerenciaService;
use App\Services\WhatsApp\Soporte\AnonimizadorChat;
use App\Services\WhatsApp\WaGuiaService;
use App\Support\ScheduleOnceAfter;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsappGuiasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['whatsapp.agent.claude.api_key' => 'clave-de-prueba']);
        (require database_path('migrations/2026_12_31_150000_create_wa_guias_table.php'))->up();
        // La consulta el programador de tareas al cargar la consola.
        Schema::create('facturacion_parametros', function (Blueprint $table) {
            $table->string('clave')->primary();
            $table->text('valor')->nullable();
        });
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            foreach (['direccion', 'telefono', 'contacto_nombre', 'tipo', 'contexto_tipo'] as $c) {
                $table->string($c)->nullable();
            }
            $table->text('cuerpo')->nullable();
            $table->text('payload')->nullable();
            $table->timestamps();
        });
    }

    private function msg(string $dir, string $cuerpo, ?string $ctx = null, array $payload = [], string $tel = '595981000001'): void
    {
        WhatsappMensaje::query()->insert([
            'direccion' => $dir, 'telefono' => $tel, 'contacto_nombre' => 'Yohana Cantero', 'tipo' => 'text',
            'contexto_tipo' => $ctx, 'cuerpo' => $cuerpo, 'payload' => json_encode($payload),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function guia(array $datos = []): array
    {
        return $datos + [
            'titulo' => 'Cambio de clave', 'tema' => 'wifi', 'situacion' => 'Pide cambiar la clave.',
            'guia' => 'Pida foto de la cédula del titular.', 'veces' => 5, 'nota' => '',
        ];
    }

    /** @param  list<array{0: int, 1: mixed}>  $respuestas */
    private function conApi(array $respuestas): object
    {
        $s = new class($respuestas) extends WaGuiaService
        {
            public array $pedidos = [];

            public function __construct(private array $respuestas) {}

            protected function cliente(): Client
            {
                return new Client(apiKey: 'x', requestOptions: ['middleware' => [function ($request, $next) {
                    $this->pedidos[] = json_decode((string) $request->getBody(), true);
                    [$codigo, $guias] = array_shift($this->respuestas);
                    $cuerpo = $codigo === 200 ? [
                        'id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-6',
                        'content' => [['type' => 'text', 'text' => json_encode(['guias' => $guias])]],
                        'stop_reason' => 'end_turn', 'stop_sequence' => null,
                        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
                    ] : ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'error de prueba']];

                    return new Response($codigo, ['content-type' => 'application/json'], json_encode($cuerpo));
                }]]);
            }
        };
        $this->app->instance(WaGuiaService::class, $s);

        return $s;
    }

    public function test_quita_datos_personales_y_deja_lo_util(): void
    {
        $casos = [
            'Mi numero es 0981 123 456 y mi ci 4.555.666' => ['0981', '4.555.666'],
            'Entendido, Sra. Yohana Cantero. La esperamos' => ['Yohana', 'Cantero'],
            'mi nueva contraseña es Perrito' => ['Perrito'],
            'clave: juan2024 por favor' => ['juan2024'],
            'MRA1977@ Asi quiero' => ['MRA1977'],
            'vea https://maps.google.com/?q=-25.1,-55.2' => ['google'],
            'escribame a ana.perez@correo.com' => ['ana.perez'],
            'le habla yohana, la titular' => ['yohana'],
            'Hernán Gustavo Cáceres Ramírez 1234567' => ['Hernán', 'Ramírez'],
            'Ceferina Insfran' => ['Insfran'],
            'quiero cambiar la contraseña / Florcita' => ['Florcita'],
        ];
        foreach ($casos as $texto => $prohibidos) {
            $limpio = AnonimizadorChat::limpiar($texto, ['Yohana Cantero']);
            foreach ($prohibidos as $p) {
                $this->assertStringNotContainsString($p, $limpio, $texto);
            }
        }
        foreach (['El plan de 100Mbps vale Gs. 150.000 por mes', 'Hola buenas tardes, no anda mi internet', 'Son 150mil nomas'] as $igual) {
            $this->assertSame($igual, AnonimizadorChat::limpiar($igual));
        }
    }

    public function test_solo_estudia_respuestas_de_personas(): void
    {
        $this->msg('entrada', 'Quiero cambiar la clave del wifi');
        $this->msg('salida', 'Con gusto, Sra. Yohana. Envíe foto de la cédula del titular.', 'manual_panel');
        $this->msg('entrada', 'Cuanto debo este mes por favor');
        $this->msg('salida', 'Su factura del mes ya está disponible para el pago', 'factura');
        $this->msg('entrada', 'Tienen planes con television incluida', null, ['wa_agent' => ['reply' => 'Sí, el plan Estándar incluye televisión.']]);
        $this->msg('salida', 'Sí, el plan Estándar incluye televisión.', 'manual_panel');
        $this->msg('entrada', 'Y puedo usar en cualquier tele', null, ['wa_agent' => ['reply' => 'Sí, en cualquiera.', 'backend' => 'claude']]);
        $this->msg('salida', 'Debe ser un televisor con Play Store, ¿nos pasa una foto?', 'manual_panel');

        $pares = app(WaGuiaService::class)->pares(now()->subDay());

        $this->assertCount(2, $pares);
        $this->assertStringNotContainsString('Yohana', $pares[0]['equipo']);
        $this->assertSame('Sí, en cualquiera.', $pares[1]['borrador']);
    }

    public function test_el_comando_propone_y_nada_se_usa_sin_aprobar(): void
    {
        $this->msg('entrada', 'Quiero cambiar la clave del wifi');
        $this->msg('salida', 'Con gusto. Envíe foto de la cédula del titular.', 'manual_panel');
        $api = $this->conApi([[200, [$this->guia()]], [200, [$this->guia()]]]);

        $this->artisan('whatsapp:estudiar-chats', ['--si' => true])->assertSuccessful();

        $this->assertCount(2, $api->pedidos);
        $this->assertSame('propuesta', WaGuia::query()->sole()->estado);
        $this->assertSame('', $api->textoAprobadas());

        WaGuia::query()->update(['estado' => 'aprobada']);
        $this->assertStringContainsString('foto de la cédula', $api->textoAprobadas());

        $sistema = new \ReflectionMethod(ClaudeSugerenciaService::class, 'sistema');
        $this->assertStringContainsString('foto de la cédula', $sistema->invoke(app(ClaudeSugerenciaService::class), []));
    }

    public function test_si_falla_la_union_se_puede_retomar_sin_pagar_de_nuevo(): void
    {
        $this->msg('entrada', 'Quiero cambiar la clave del wifi');
        $this->msg('salida', 'Con gusto. Envíe foto de la cédula del titular.', 'manual_panel');
        $api = $this->conApi([[200, [$this->guia()]], [400, null], [200, [$this->guia()]]]);

        $this->artisan('whatsapp:estudiar-chats', ['--si' => true])->assertFailed();
        $this->assertSame(0, WaGuia::query()->count());
        $this->artisan('whatsapp:estudiar-chats', ['--si' => true, '--retomar' => true])->assertSuccessful();
        $this->assertSame(1, WaGuia::query()->count());
        $this->assertCount(3, $api->pedidos);
    }

    public function test_la_tarea_semanal_corre_una_sola_vez_por_dia(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->assertTrue(ScheduleOnceAfter::due('whatsapp-estudiar-chats', '05:30'));
        $this->artisan('whatsapp:estudiar-chats', ['--semanal' => true, '--si' => true]);
        $this->assertFalse(ScheduleOnceAfter::due('whatsapp-estudiar-chats', '05:30'));
    }

    public function test_estimar_no_llama_a_la_api(): void
    {
        $this->msg('entrada', 'Quiero cambiar la clave del wifi');
        $this->msg('salida', 'Con gusto. Envíe foto de la cédula del titular.', 'manual_panel');
        $api = $this->conApi([]);
        $this->artisan('whatsapp:estudiar-chats', ['--estimar' => true])->assertSuccessful();
        $this->assertSame([], $api->pedidos);
    }

    public function test_panel_aprobar_corregida_y_descartar(): void
    {
        $this->withoutMiddleware([
            \Illuminate\Auth\Middleware\Authenticate::class,
            app('router')->getMiddleware()['permiso'],
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        ]);
        $g = WaGuia::query()->create($this->guia());
        $this->put("/whatsapp/guias/{$g->id}", ['accion' => 'aprobar'] + $this->guia(['guia' => 'Texto corregido']))->assertRedirect();
        $this->assertSame(['aprobada', 'Texto corregido'], [$g->fresh()->estado, $g->fresh()->guia]);
        $this->put("/whatsapp/guias/{$g->id}", ['accion' => 'descartar', 'titulo' => ''])->assertRedirect();
        $this->assertSame('descartada', $g->fresh()->estado);
        $this->assertSame('', app(WaGuiaService::class)->textoAprobadas());
    }

    public function test_la_pantalla_muestra_las_propuestas(): void
    {
        // Marco mínimo: el menú real consulta media base de datos.
        $dir = sys_get_temp_dir().'/wa-guias-vistas-'.uniqid();
        File::makeDirectory($dir.'/layouts', 0755, true);
        File::makeDirectory($dir.'/whatsapp', 0755, true);
        File::put($dir.'/layouts/app.blade.php', "@yield('content')");
        File::put($dir.'/whatsapp/_tabs.blade.php', '');
        app('view')->getFinder()->prependLocation($dir);

        WaGuia::query()->create($this->guia(['nota' => 'Confirmar con el equipo']));
        WaGuia::query()->create($this->guia(['titulo' => 'Otra ya aprobada', 'estado' => 'aprobada']));
        $this->withoutMiddleware([
            \Illuminate\Auth\Middleware\Authenticate::class,
            app('router')->getMiddleware()['permiso'],
        ]);
        $this->actingAs(new class extends User
        {
            public function tienePermiso($permiso): bool
            {
                return true;
            }
        });
        $this->get('/whatsapp/guias')->assertOk()
            ->assertSee('Cambio de clave')->assertSee('Confirmar con el equipo')->assertSee('Aprobar')
            ->assertDontSee('Otra ya aprobada');
        $this->get('/whatsapp/guias?estado=aprobada')->assertOk()->assertSee('Otra ya aprobada')->assertSee('Escribir una guía');
        File::deleteDirectory($dir);
    }
}
