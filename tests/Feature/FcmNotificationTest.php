<?php

namespace Tests\Feature;

use App\Models\DispositivoToken;
use App\Models\Mesa;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\Platillo;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FcmNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed');
        config(['services.firebase.project_id' => 'tvstream-46fda']);
    }

    public function test_usuario_puede_registrar_actualizar_y_eliminar_su_token_de_dispositivo(): void
    {
        $mesero = User::where('email', 'mesero@restaurante.com')->first();
        $otroUsuario = User::where('email', 'cocina@restaurante.com')->first();

        // Registrar token
        $resStore = $this->actingAs($mesero, 'sanctum')
            ->postJson('/api/dispositivos/token', [
                'token' => 'fcm-token-abc-123',
                'plataforma' => 'android',
            ]);

        $resStore->assertStatus(200)
            ->assertJsonPath('dispositivo.token', 'fcm-token-abc-123')
            ->assertJsonPath('dispositivo.user_id', $mesero->id);

        // Otro usuario no puede eliminar un token que no le pertenece
        $resDeleteAjeno = $this->actingAs($otroUsuario, 'sanctum')
            ->deleteJson('/api/dispositivos/token', [
                'token' => 'fcm-token-abc-123',
            ]);

        $resDeleteAjeno->assertStatus(200)
            ->assertJsonPath('eliminados', 0);
        $this->assertDatabaseHas('dispositivo_tokens', ['token' => 'fcm-token-abc-123']);

        // updateOrCreate reasigna el token si otro usuario inicia sesión en el mismo dispositivo
        $this->app['auth']->forgetGuards();
        $this->actingAs($otroUsuario, 'sanctum')
            ->postJson('/api/dispositivos/token', [
                'token' => 'fcm-token-abc-123',
                'plataforma' => 'android',
            ])->assertStatus(200)
            ->assertJsonPath('dispositivo.user_id', $otroUsuario->id);

        $this->assertDatabaseCount('dispositivo_tokens', 1);

        // El dueño actual sí puede eliminarlo
        $resDeletePropio = $this->actingAs($otroUsuario, 'sanctum')
            ->deleteJson('/api/dispositivos/token', [
                'token' => 'fcm-token-abc-123',
            ]);

        $resDeletePropio->assertStatus(200)
            ->assertJsonPath('eliminados', 1);
        $this->assertDatabaseMissing('dispositivo_tokens', ['token' => 'fcm-token-abc-123']);
    }

    public function test_marcar_orden_como_lista_envia_fcm_v1_y_evita_duplicados(): void
    {
        $cocina = User::where('email', 'cocina@restaurante.com')->first();
        $mesero = User::where('email', 'mesero@restaurante.com')->first();
        $mesa = Mesa::create(['numero' => 55, 'estado' => 'ocupada']);
        $platillo = Platillo::where('disponible', true)->first();

        DispositivoToken::create([
            'user_id' => $mesero->id,
            'token' => 'token-mesero-valido',
            'plataforma' => 'android',
        ]);

        $orden = Orden::create([
            'mesa_id' => $mesa->id,
            'user_id' => $mesero->id,
            'estado' => 'preparando',
            'total' => $platillo->precio,
        ]);

        OrdenDetalle::create([
            'orden_id' => $orden->id,
            'platillo_id' => $platillo->id,
            'cantidad' => 1,
            'precio' => $platillo->precio,
            'estado' => 'preparando',
        ]);

        $this->app->instance(FcmService::class, new class extends FcmService
        {
            protected function obtenerAccessToken(): ?string
            {
                return 'fake-oauth2-token';
            }
        });

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/tvstream-46fda/messages:send' => Http::response(['name' => 'projects/tvstream-46fda/messages/1'], 200),
        ]);

        // Primer cambio a listo -> debe enviar 1 notificación
        $this->actingAs($cocina, 'sanctum')
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'listo'])
            ->assertStatus(200)
            ->assertJsonPath('orden.estado', 'listo');

        // Reintento estando ya en listo -> no debe duplicar envío
        $this->actingAs($cocina, 'sanctum')
            ->patchJson("/api/ordenes/{$orden->id}/estado", ['estado' => 'listo'])
            ->assertStatus(200);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($orden, $mesa) {
            $data = $request->data();

            return $request->url() === 'https://fcm.googleapis.com/v1/projects/tvstream-46fda/messages:send'
                && $data['message']['token'] === 'token-mesero-valido'
                && $data['message']['data']['orden_id'] === (string) $orden->id
                && $data['message']['data']['mesa_id'] === (string) $mesa->id
                && $data['message']['data']['mesa_numero'] === '55'
                && $data['message']['data']['route'] === '/tabs/tab3'
                && $data['message']['android']['notification']['channel_id'] === 'cocina-pedidos'
                && $data['message']['android']['notification']['visibility'] === 'PRIVATE'
                && ! str_contains($data['message']['notification']['body'], 'Mesero');
        });
    }

    public function test_elimina_token_invalido_cuando_fcm_responde_unregistered_o_invalid_argument(): void
    {
        $cocina = User::where('email', 'cocina@restaurante.com')->first();
        $mesero = User::where('email', 'mesero@restaurante.com')->first();
        $mesa = Mesa::create(['numero' => 56, 'estado' => 'ocupada']);
        $platillo = Platillo::where('disponible', true)->first();

        DispositivoToken::create([
            'user_id' => $mesero->id,
            'token' => 'token-unregistered',
            'plataforma' => 'android',
        ]);

        DispositivoToken::create([
            'user_id' => $mesero->id,
            'token' => 'token-invalid-arg',
            'plataforma' => 'android',
        ]);

        $orden = Orden::create([
            'mesa_id' => $mesa->id,
            'user_id' => $mesero->id,
            'estado' => 'preparando',
            'total' => $platillo->precio,
        ]);

        $detalle = OrdenDetalle::create([
            'orden_id' => $orden->id,
            'platillo_id' => $platillo->id,
            'cantidad' => 1,
            'precio' => $platillo->precio,
            'estado' => 'preparando',
        ]);

        $this->app->instance(FcmService::class, new class extends FcmService
        {
            protected function obtenerAccessToken(): ?string
            {
                return 'fake-oauth2-token';
            }
        });

        Http::fakeSequence()
            ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
            ->push(['error' => ['status' => 'INVALID_ARGUMENT']], 400);

        $this->actingAs($cocina, 'sanctum')
            ->patchJson("/api/orden-detalles/{$detalle->id}/estado", ['estado' => 'listo'])
            ->assertStatus(200)
            ->assertJsonPath('orden.estado', 'listo');

        $this->actingAs($cocina, 'sanctum')
            ->postJson("/api/orden-detalles/{$detalle->id}/notificar")
            ->assertStatus(200)
            ->assertJsonPath('notificacion_enviada', true)
            ->assertJsonPath('fcm_errores', 2);

        $this->assertDatabaseMissing('dispositivo_tokens', ['token' => 'token-unregistered']);
        $this->assertDatabaseMissing('dispositivo_tokens', ['token' => 'token-invalid-arg']);
    }
}
