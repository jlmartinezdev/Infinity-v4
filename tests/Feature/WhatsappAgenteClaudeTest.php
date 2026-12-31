<?php

namespace Tests\Feature;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ClaudeSugerenciaService;
use App\Services\WhatsApp\WhatsAppAgentService;
use App\Support\WaAgenteSalud;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsappAgenteClaudeTest extends TestCase
{
    private const TEL = '595981000001';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config([
            'whatsapp.agent.enabled' => true,
            'whatsapp.agent.backend' => 'claude',
            'whatsapp.agent.gemini_api_key' => null,
        ]);

        // Vacía: quien escribe no es cliente.
        Schema::create('clientes', function (Blueprint $table) {
            $table->increments('cliente_id');
            foreach (['telefono', 'cedula', 'nombre', 'apellido'] as $c) {
                $table->string($c)->nullable();
            }
        });
        Schema::create('wa_incidentes_zona', function (Blueprint $table) {
            $table->id();
            $table->string('estado')->nullable();
        });
        Schema::create('wa_zona_avisos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('incidente_id')->nullable();
            $table->string('telefono')->nullable();
        });
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            foreach (['direccion', 'telefono', 'contacto_nombre', 'tipo', 'wamid', 'estado', 'contexto_tipo', 'template_name', 'error_code', 'error_message'] as $c) {
                $table->string($c)->nullable();
            }
            foreach (['cliente_id', 'ticket_id', 'contexto_id', 'usuario_id'] as $c) {
                $table->unsignedBigInteger($c)->nullable();
            }
            $table->text('cuerpo')->nullable();
            $table->text('payload')->nullable();
            $table->timestamp('enviado_at')->nullable();
            $table->timestamp('leido_at')->nullable();
            $table->timestamps();
        });
    }

    private function entrada(string $cuerpo, array $payload = []): WhatsappMensaje
    {
        return WhatsappMensaje::query()->create([
            'direccion' => WhatsappMensaje::DIRECCION_ENTRADA,
            'telefono' => self::TEL,
            'tipo' => 'text',
            'cuerpo' => $cuerpo,
            'wamid' => uniqid('in-', true),
            'estado' => WhatsappMensaje::ESTADO_RECIBIDO,
            'payload' => $payload,
        ]);
    }

    private function motorQueDevuelve(array $resultado): object
    {
        $motor = new class($resultado) extends ClaudeSugerenciaService
        {
            public array $body = [];

            public function __construct(private array $resultado) {}

            public function sugerir(WhatsappMensaje $mensaje, array $body, array $hechos, bool $sandbox = false, ?array $imagen = null): array
            {
                $this->body = $body;

                return $this->resultado + [
                    'reply' => null, 'escalate' => false, 'cliente_id' => null, 'motivo_escalado' => null,
                    'n8n_latency_ms' => 10, 'total_latency_ms' => 10, 'error' => null, 'modo' => 'claude',
                    'tokens_in' => 0, 'tokens_out' => 0, 'hechos' => $hechos,
                ];
            }
        };
        $this->app->instance(ClaudeSugerenciaService::class, $motor);

        return $motor;
    }

    public function test_la_sugerencia_queda_pendiente_y_no_se_envia(): void
    {
        $motor = $this->motorQueDevuelve(['reply' => 'Con gusto lo ayudamos con su consulta.', 'modo' => 'claude_otro', 'tokens_in' => 50]);
        $mensaje = $this->entrada('Tengo una consulta sobre mi servicio');

        $out = app(WhatsAppAgentService::class)->procesar($mensaje);

        $this->assertNull($out['error']);
        $this->assertFalse($out['enviado']);
        $this->assertStringContainsString('Tengo una consulta', $motor->body['mensaje']);
        $this->assertSame('claude', data_get($mensaje->fresh()->payload, 'wa_agent.backend'));
        $sugerencia = app(WhatsAppAgentService::class)->sugerenciaPendientePara(self::TEL);
        $this->assertStringContainsString('Con gusto lo ayudamos', $sugerencia['reply']);
        $this->assertSame(1, WhatsappMensaje::query()->count());
    }

    public function test_sin_credito_avisa_y_no_inventa_un_texto(): void
    {
        $this->motorQueDevuelve(['error' => 'claude_sin_credito']);
        $out = app(WhatsAppAgentService::class)->procesar($this->entrada('Hola, una consulta'));

        $this->assertSame('claude_sin_credito', $out['error']);
        $this->assertTrue(blank($out['reply']));
        $this->assertSame('sin_credito', WaAgenteSalud::aviso()['motivo']);
        $this->assertStringContainsString('crédito', WaAgenteSalud::explicar($out['error']));
    }

    public function test_el_historial_separa_enviado_usado_descartado_y_pendiente(): void
    {
        $this->entrada('uno', ['wa_agent' => ['reply' => 'borrador usado', 'usada' => true]]);
        $this->entrada('dos', ['wa_agent' => ['reply' => 'borrador descartado', 'descartada' => true]]);
        $this->entrada('tres', ['wa_agent' => ['reply' => 'borrador pendiente']]);

        $texto = app(WhatsAppAgentService::class)->hiloParaTelefono(self::TEL)['historial_texto'];

        $this->assertStringNotContainsString('borrador usado', $texto);
        $this->assertStringNotContainsString('borrador descartado', $texto);
        $this->assertMatchesRegularExpression('/Borrador IA \(no enviado\).*borrador pendiente/', $texto);
    }
}
