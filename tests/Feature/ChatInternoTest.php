<?php

namespace Tests\Feature;

use App\Events\AccionChatAtendida;
use App\Events\MensajeChatCreado;
use App\Events\MensajeChatEliminado;
use App\Models\User;
use App\Services\FcmPushService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatInternoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('roles', function (Blueprint $table) {
            $table->increments('rol_id');
            $table->string('descripcion')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->increments('usuario_id');
            $table->unsignedInteger('rol_id')->nullable();
            $table->unsignedInteger('cliente_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('contrasena')->nullable();
            $table->text('permisos')->nullable();
            $table->string('estado')->default('activo');
            $table->string('cargo')->nullable();
            $table->string('push_token')->nullable();
            $table->timestamps();
        });

        DB::table('roles')->insert([
            ['rol_id' => 1, 'descripcion' => 'Administrador', 'created_at' => now(), 'updated_at' => now()],
            ['rol_id' => 2, 'descripcion' => 'Tecnico', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->usuario(1, 'Ana', 2);
        $this->usuario(2, 'Beto', 2);
        $this->usuario(3, 'Carla', 2);
        $this->usuario(4, 'Admin', 1);
        $this->usuario(5, 'Portal', 2, 9, ['chat-interno.ver']);

        $migration = require base_path('database/migrations/2026_11_10_150000_create_chat_interno_tables.php');
        $migration->up();
    }

    public function test_envio_accion_archivo_y_acceso(): void
    {
        Storage::fake('local');
        Event::fake([MensajeChatCreado::class, AccionChatAtendida::class]);

        $avisos = [];
        $fcm = \Mockery::mock(FcmPushService::class);
        $fcm->shouldReceive('notifyUser')->andReturnUsing(function ($user, $title, $body, $data) use (&$avisos) {
            $avisos[] = [
                'usuario_id' => (int) $user->usuario_id,
                'title' => $title,
                'requiere_accion' => $data['requiere_accion'] ?? null,
                'type' => $data['type'] ?? null,
            ];

            return true;
        });
        $this->app->instance(FcmPushService::class, $fcm);

        $ana = User::query()->find(1);
        $this->actingAs($ana)->get('/')->assertOk();
        $this->assertContains('chat-interno.ver', $ana->permisos);
        $this->assertNotContains('chat-interno.ver', User::query()->find(4)->permisos ?? []);

        $directo = $this->actingAs($ana)->postJson('/chat/directos', ['usuario_id' => 2]);
        $directo->assertCreated();
        $conversacionId = $directo->json('conversacion.id');

        $this->actingAs($ana)->post('/chat/directos', ['usuario_id' => 2])->assertOk();

        $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'cuerpo' => 'Revisar el enlace',
            'requiere_accion' => '1',
        ])->assertCreated();

        Event::assertDispatched(MensajeChatCreado::class, function (MensajeChatCreado $evento) {
            return ($evento->mensaje['cuerpo'] ?? null) === 'Revisar el enlace'
                && ($evento->mensaje['requiere_accion'] ?? false) === true
                && ! array_key_exists('ruta', $evento->mensaje)
                && ($evento->mensaje['adjunto'] === null || ! isset($evento->mensaje['adjunto']['ruta']));
        });

        $this->assertSame('chat_interno', $avisos[0]['type'] ?? null);
        $this->assertSame(2, $avisos[0]['usuario_id'] ?? null);
        $this->assertSame('1', $avisos[0]['requiere_accion'] ?? null);
        $this->assertSame('Acción requerida', $avisos[0]['title'] ?? null);

        $beto = User::query()->find(2);
        $pendientes = $this->actingAs($beto)->getJson('/chat/pendientes');
        $pendientes->assertOk();
        $pendientes->assertJsonPath('acciones.0.cuerpo', 'Revisar el enlace');
        $mensajeId = $pendientes->json('acciones.0.mensaje_id');

        $archivo = $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'archivo' => UploadedFile::fake()->create('plano.pdf', 20, 'application/pdf'),
        ]);
        $archivo->assertCreated();
        $adjuntoId = $archivo->json('mensaje.adjunto.id');
        $this->assertNotNull($adjuntoId);
        $this->assertArrayNotHasKey('ruta', $archivo->json('mensaje.adjunto'));
        Storage::disk('local')->assertExists($this->rutaAdjunto());

        $this->actingAs($beto)->get('/chat/adjuntos/'.$adjuntoId)->assertOk();
        $this->actingAs(User::query()->find(3))->getJson('/chat/conversaciones/'.$conversacionId.'/mensajes')->assertForbidden();
        $this->actingAs(User::query()->find(3))->getJson('/chat/adjuntos/'.$adjuntoId)->assertForbidden();

        $this->actingAs($beto)->getJson('/chat/conversaciones/'.$conversacionId.'/mensajes')->assertOk();
        $vistaAna = $this->actingAs($ana)->getJson('/chat/conversaciones/'.$conversacionId.'/mensajes');
        $vistaAna->assertOk();
        $cursorBeto = collect($vistaAna->json('conversacion.participantes'))->firstWhere('usuario_id', 2);
        $this->assertGreaterThanOrEqual($mensajeId, $cursorBeto['ultimo_leido_mensaje_id'] ?? 0);

        $this->actingAs($beto)->postJson('/chat/mensajes/'.$mensajeId.'/atender')->assertOk();
        Event::assertDispatched(AccionChatAtendida::class);
        $this->actingAs($beto)->getJson('/chat/pendientes')->assertJsonPath('acciones', []);

        $this->actingAs(User::query()->find(5), 'sanctum')
            ->getJson('/api/v1/staff/chat/conversaciones')
            ->assertForbidden();
    }

    public function test_grupo_sin_elegir_asigna_la_accion_al_resto(): void
    {
        Event::fake([MensajeChatCreado::class]);
        $this->app->instance(FcmPushService::class, \Mockery::mock(FcmPushService::class)->shouldIgnoreMissing());

        $ana = User::query()->find(1);
        $grupo = $this->actingAs($ana)->postJson('/chat/grupos', [
            'titulo' => 'Cuadrilla norte',
            'usuario_ids' => [2, 3],
        ]);
        $grupo->assertCreated();
        $id = $grupo->json('conversacion.id');

        $this->actingAs($ana)->post('/chat/conversaciones/'.$id.'/mensajes', [
            'cuerpo' => 'Hay que subir al nodo',
            'requiere_accion' => '1',
        ])->assertCreated();

        $this->actingAs(User::query()->find(2))->getJson('/chat/pendientes')
            ->assertJsonPath('acciones.0.cuerpo', 'Hay que subir al nodo');
        $this->actingAs(User::query()->find(3))->getJson('/chat/pendientes')
            ->assertJsonPath('acciones.0.cuerpo', 'Hay que subir al nodo');
    }

    public function test_eliminar_y_reenviar_un_mensaje(): void
    {
        Storage::fake('local');
        Event::fake([MensajeChatCreado::class, MensajeChatEliminado::class]);
        $this->app->instance(FcmPushService::class, \Mockery::mock(FcmPushService::class)->shouldIgnoreMissing());

        $ana = User::query()->find(1);
        $beto = User::query()->find(2);
        $carla = User::query()->find(3);

        $directo = $this->actingAs($ana)->postJson('/chat/directos', ['usuario_id' => 2]);
        $directo->assertCreated();
        $directoId = $directo->json('conversacion.id');

        $enviado = $this->actingAs($ana)->post('/chat/conversaciones/'.$directoId.'/mensajes', [
            'cuerpo' => 'A',
            'archivo' => UploadedFile::fake()->create('nota.txt', 4, 'text/plain'),
        ]);
        $enviado->assertCreated();
        $mensajeId = $enviado->json('mensaje.id');
        $this->assertCount(1, Storage::disk('local')->allFiles('chat'));

        $this->actingAs($beto)->deleteJson('/chat/mensajes/'.$mensajeId)->assertForbidden();
        $this->actingAs($carla)->deleteJson('/chat/mensajes/'.$mensajeId)->assertForbidden();

        $grupo = $this->actingAs($ana)->postJson('/chat/grupos', [
            'titulo' => 'Cuadrilla',
            'usuario_ids' => [3],
        ]);
        $grupo->assertCreated();
        $grupoId = $grupo->json('conversacion.id');

        $this->actingAs($ana)->postJson('/chat/mensajes/'.$mensajeId.'/reenviar', [
            'conversacion_id' => $directoId,
        ])->assertStatus(422);

        $this->actingAs($carla)->postJson('/chat/mensajes/'.$mensajeId.'/reenviar', [
            'conversacion_id' => $grupoId,
        ])->assertForbidden();

        $reenvio = $this->actingAs($ana)->postJson('/chat/mensajes/'.$mensajeId.'/reenviar', [
            'conversacion_id' => $grupoId,
        ]);
        $reenvio->assertCreated();
        $reenvio->assertJsonPath('mensaje.cuerpo', 'A');
        $reenvio->assertJsonPath('mensaje.usuario_id', 1);
        $reenvio->assertJsonPath('mensaje.conversacion_id', $grupoId);
        $reenvio->assertJsonPath('mensaje.adjunto.nombre', 'nota.txt');
        $this->assertNotSame($mensajeId, $reenvio->json('mensaje.id'));
        $this->assertCount(2, Storage::disk('local')->allFiles('chat'));

        $this->actingAs($carla)->getJson('/chat/conversaciones/'.$grupoId.'/mensajes')
            ->assertJsonPath('mensajes.0.cuerpo', 'A');

        $this->actingAs($ana)->deleteJson('/chat/mensajes/'.$mensajeId)->assertOk();
        Event::assertDispatched(MensajeChatEliminado::class, function (MensajeChatEliminado $evento) use ($mensajeId, $directoId) {
            return $evento->mensajeId === (int) $mensajeId
                && $evento->conversacionId === (int) $directoId;
        });
        $this->actingAs($ana)->getJson('/chat/conversaciones/'.$directoId.'/mensajes')
            ->assertJsonPath('mensajes', []);
        $this->assertCount(1, Storage::disk('local')->allFiles('chat'));
    }

    public function test_los_avisos_siguen_al_staff_en_otra_pantalla(): void
    {
        Event::fake([MensajeChatCreado::class]);
        $this->app->instance(FcmPushService::class, \Mockery::mock(FcmPushService::class)->shouldIgnoreMissing());

        $ana = User::query()->find(1);
        $directo = $this->actingAs($ana)->postJson('/chat/directos', ['usuario_id' => 2]);
        $directo->assertCreated();
        $conversacionId = $directo->json('conversacion.id');

        $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'cuerpo' => 'Hola Beto',
        ])->assertCreated();

        $beto = User::query()->find(2);
        $primero = $this->actingAs($beto)->getJson('/chat/avisos');
        $primero->assertOk()->assertJsonPath('nuevos', []);
        $cursor = (int) $primero->json('ultimo_id');
        $this->assertGreaterThan(0, $cursor);

        $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'cuerpo' => 'Llegó otro',
        ])->assertCreated();

        $aviso = $this->actingAs($beto)->getJson('/chat/avisos?desde='.$cursor);
        $aviso->assertOk();
        $aviso->assertJsonPath('nuevos.0.cuerpo', 'Llegó otro');
        $aviso->assertJsonPath('nuevos.0.autor', 'Ana');
        $aviso->assertJsonPath('nuevos.0.titulo', 'Ana');
        $aviso->assertJsonPath('nuevos.0.conversacion_id', $conversacionId);

        $this->actingAs($beto)->getJson('/chat/conversaciones/'.$conversacionId.'/mensajes')->assertOk();
        $leido = $this->actingAs($beto)->getJson('/chat/avisos?desde='.$cursor);
        $leido->assertOk()->assertJsonPath('nuevos', []);
        $this->assertGreaterThan($cursor, (int) $leido->json('ultimo_id'));

        $cursorAna = (int) $this->actingAs($ana)->getJson('/chat/avisos')->json('ultimo_id');
        $this->actingAs($beto)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'cuerpo' => 'Respondo',
        ])->assertCreated();
        $this->actingAs($ana)->getJson('/chat/avisos?desde='.$cursorAna)
            ->assertOk()
            ->assertJsonPath('nuevos.0.cuerpo', 'Respondo')
            ->assertJsonPath('nuevos.0.autor', 'Beto');

        $this->actingAs(User::query()->find(3))->getJson('/chat/avisos?desde=1')
            ->assertOk()
            ->assertJsonPath('nuevos', [])
            ->assertJsonPath('ultimo_id', 0);
    }

    public function test_la_imagen_se_puede_descargar(): void
    {
        Storage::fake('local');
        Event::fake([MensajeChatCreado::class]);
        $this->app->instance(FcmPushService::class, \Mockery::mock(FcmPushService::class)->shouldIgnoreMissing());

        $ana = User::query()->find(1);
        $directo = $this->actingAs($ana)->postJson('/chat/directos', ['usuario_id' => 2]);
        $directo->assertCreated();
        $conversacionId = $directo->json('conversacion.id');

        $imagen = $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'archivo' => UploadedFile::fake()->create('captura.png', 12, 'image/png'),
        ]);
        $imagen->assertCreated();
        $imagen->assertJsonPath('mensaje.adjunto.es_imagen', true);
        $imagenId = $imagen->json('mensaje.adjunto.id');

        $beto = User::query()->find(2);
        $ver = $this->actingAs($beto)->get('/chat/adjuntos/'.$imagenId);
        $ver->assertOk();
        $this->assertStringContainsString('inline', (string) $ver->headers->get('content-disposition'));

        $bajar = $this->actingAs($beto)->get('/chat/adjuntos/'.$imagenId.'?descarga=1');
        $bajar->assertOk();
        $this->assertStringContainsString('attachment', (string) $bajar->headers->get('content-disposition'));
        $this->assertStringContainsString('captura.png', (string) $bajar->headers->get('content-disposition'));
    }

    public function test_se_puede_enviar_cualquier_archivo(): void
    {
        Storage::fake('local');
        Event::fake([MensajeChatCreado::class]);
        $this->app->instance(FcmPushService::class, \Mockery::mock(FcmPushService::class)->shouldIgnoreMissing());

        $ana = User::query()->find(1);
        $directo = $this->actingAs($ana)->postJson('/chat/directos', ['usuario_id' => 2]);
        $directo->assertCreated();
        $conversacionId = $directo->json('conversacion.id');

        $zip = $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'archivo' => UploadedFile::fake()->create('respaldo.zip', 20, 'application/zip'),
        ]);
        $zip->assertCreated();
        $zip->assertJsonPath('mensaje.adjunto.nombre', 'respaldo.zip');
        $zip->assertJsonPath('mensaje.adjunto.es_imagen', false);

        $beto = User::query()->find(2);
        $descarga = $this->actingAs($beto)->get('/chat/adjuntos/'.$zip->json('mensaje.adjunto.id'));
        $descarga->assertOk();
        $this->assertStringContainsString('attachment', (string) $descarga->headers->get('content-disposition'));

        $this->actingAs($ana)->post('/chat/conversaciones/'.$conversacionId.'/mensajes', [
            'archivo' => UploadedFile::fake()->create('plano.dwg', 8, 'application/octet-stream'),
        ])->assertCreated()
            ->assertJsonPath('mensaje.adjunto.nombre', 'plano.dwg')
            ->assertJsonPath('mensaje.adjunto.es_imagen', false);

        $chat = app(\App\Services\ChatInternoService::class);
        $this->assertTrue($chat->esImagenVista('image/png'));
        $this->assertFalse($chat->esImagenVista('image/svg+xml'));
    }

    public function test_el_chat_busca_un_cliente_para_mencionar(): void
    {
        Schema::create('clientes', function (Blueprint $table) {
            $table->increments('cliente_id');
            $table->string('nombre')->nullable();
            $table->string('apellido')->nullable();
            $table->string('cedula')->nullable();
            $table->string('telefono')->nullable();
            $table->string('estado')->nullable();
            $table->timestamps();
        });
        Schema::create('servicios', function (Blueprint $table) {
            $table->increments('servicio_id');
            $table->unsignedInteger('cliente_id');
            $table->string('alias')->nullable();
            $table->string('estado')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', function (...$partes) {
            return implode('', $partes);
        }, -1);

        DB::table('clientes')->insert([
            'cliente_id' => 15,
            'nombre' => 'Rosa',
            'apellido' => 'Benitez',
            'cedula' => '4567890',
            'estado' => 'activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ana = User::query()->find(1);
        $this->actingAs($ana)->getJson('/chat/clientes?q=r')->assertOk()->assertJsonPath('clientes', []);
        $this->actingAs($ana)->getJson('/chat/clientes?q=rosa')
            ->assertOk()
            ->assertJsonPath('clientes.0.id', 15)
            ->assertJsonPath('clientes.0.nombre', 'Rosa Benitez')
            ->assertJsonPath('clientes.0.cedula', '4567890');
        $this->actingAs($ana)->getJson('/chat/clientes?q=4567890')
            ->assertOk()
            ->assertJsonPath('clientes.0.id', 15);
    }

    private function usuario(int $id, string $nombre, int $rolId, ?int $clienteId = null, array $permisos = []): void
    {
        DB::table('users')->insert([
            'usuario_id' => $id,
            'rol_id' => $rolId,
            'cliente_id' => $clienteId,
            'name' => $nombre,
            'email' => strtolower($nombre).'@test.local',
            'contrasena' => 'secreto',
            'permisos' => json_encode($permisos),
            'estado' => 'activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function rutaAdjunto(): string
    {
        $archivos = Storage::disk('local')->allFiles('chat');

        $this->assertNotEmpty($archivos);

        return $archivos[0];
    }
}
