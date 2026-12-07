<?php

namespace Tests\Feature;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class McpWhatsappTest extends TestCase
{
    private const TOKEN = 'token-mcp-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mcp.whatsapp.token' => self::TOKEN]);
    }

    public function test_sin_token_no_entra(): void
    {
        $this->postJson('/api/mcp/whatsapp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertStatus(401);
    }

    public function test_lista_las_herramientas(): void
    {
        $nombres = $this->postJson('/api/mcp/whatsapp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ], ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->json('result.tools');

        $this->assertSame(
            ['whatsapp_pendientes', 'whatsapp_hilo', 'whatsapp_contexto', 'whatsapp_enviar'],
            array_column($nombres, 'name')
        );
    }

    public function test_initialize_pide_confirmacion_antes_de_enviar(): void
    {
        $instrucciones = $this->postJson('/api/mcp/whatsapp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26'],
        ], ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->assertHeader('Mcp-Session-Id')
            ->json('result.instructions');

        $this->assertStringContainsString('confirmar=true', $instrucciones);
    }

    public function test_enviar_sin_confirmar_no_llama_a_whatsapp(): void
    {
        $this->mock(WhatsAppService::class, function ($mock) {
            $mock->shouldNotReceive('sendText');
        });

        $texto = $this->postJson('/api/mcp/whatsapp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'whatsapp_enviar',
                'arguments' => [
                    'telefono' => '595981000000',
                    'texto' => 'Hola, le escribimos de Interplus.',
                    'confirmar' => false,
                ],
            ],
        ], ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->json('result.content.0.text');

        $this->assertStringContainsString('sin_confirmacion', $texto);
        $this->assertStringContainsString('No se envió', $texto);
    }

    public function test_el_hilo_adjunta_foto_y_audio_para_el_agente(): void
    {
        config(['whatsapp.agent.gemini_api_key' => '']);
        Storage::fake('local');
        Schema::dropIfExists('whatsapp_mensajes');
        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->string('direccion', 20);
            $table->string('telefono', 20);
            $table->string('tipo', 40)->default('text');
            $table->text('cuerpo')->nullable();
            $table->string('estado', 30)->default('recibido');
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        $telefono = '595981222333';
        $jpeg = "\xFF\xD8\xFF".str_repeat('a', 32);
        $png = "\x89PNG".str_repeat('b', 32);
        $ogg = 'OggS'.str_repeat('c', 32);
        Storage::disk('local')->put('whatsapp-media/vieja.jpg', $jpeg);
        Storage::disk('local')->put('whatsapp-media/foto.jpg', $jpeg);
        Storage::disk('local')->put('whatsapp-media/otra.png', $png);
        Storage::disk('local')->put('whatsapp-media/voz.ogg', $ogg);

        $this->mensajeMedia($telefono, 'image', 'foto vieja', 'whatsapp-media/vieja.jpg', 'image/jpeg');
        $this->mensajeMedia($telefono, 'image', 'el modem', 'whatsapp-media/foto.jpg', 'image/jpeg');
        WhatsappMensaje::create([
            'direccion' => 'entrada',
            'telefono' => $telefono,
            'tipo' => 'text',
            'cuerpo' => 'no tengo internet',
            'estado' => 'recibido',
        ]);
        $this->mensajeMedia($telefono, 'image', 'Imagen', 'whatsapp-media/otra.png', 'image/png');
        $this->mensajeMedia($telefono, 'audio', 'Nota de voz', 'whatsapp-media/voz.ogg', 'audio/ogg; codecs=opus');

        $result = $this->postJson('/api/mcp/whatsapp', [
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/call',
            'params' => [
                'name' => 'whatsapp_hilo',
                'arguments' => ['telefono' => $telefono, 'limite' => 20],
            ],
        ], ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->json('result');

        $this->assertFalse($result['isError']);
        $content = $result['content'];
        $this->assertCount(4, $content);
        $this->assertSame('text', $content[0]['type']);
        $datos = json_decode($content[0]['text'], true);
        $this->assertSame('[imagen] el modem', $datos['mensajes'][1]['texto']);
        $this->assertSame(1, $datos['mensajes'][1]['adjunto']);
        $this->assertArrayNotHasKey('adjunto', $datos['mensajes'][0]);
        $this->assertSame('[imagen]', $datos['mensajes'][3]['texto']);
        $this->assertSame('[audio]', $datos['mensajes'][4]['texto']);
        $this->assertStringNotContainsString(base64_encode($jpeg), $content[0]['text']);

        $this->assertSame('image', $content[1]['type']);
        $this->assertSame('image/jpeg', $content[1]['mimeType']);
        $this->assertSame(base64_encode($jpeg), $content[1]['data']);
        $this->assertSame('image', $content[2]['type']);
        $this->assertSame('image/png', $content[2]['mimeType']);
        $this->assertSame('audio', $content[3]['type']);
        $this->assertSame('audio/ogg', $content[3]['mimeType']);
        $this->assertSame(base64_encode($ogg), $content[3]['data']);
    }

    private function mensajeMedia(string $telefono, string $tipo, string $cuerpo, string $path, string $mime): void
    {
        WhatsappMensaje::create([
            'direccion' => 'entrada',
            'telefono' => $telefono,
            'tipo' => $tipo,
            'cuerpo' => $cuerpo,
            'estado' => 'recibido',
            'payload' => ['_local' => ['path' => $path, 'mime' => $mime]],
        ]);
    }
}
