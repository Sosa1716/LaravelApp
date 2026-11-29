<?php

namespace App\Services;

use App\Models\DispositivoToken;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use Google\Client as GoogleClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmService
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function notificarOrdenLista(Orden $orden): int
    {
        $orden->loadMissing(['mesa', 'user']);
        $mesaNumero = (string) ($orden->mesa?->numero ?? 'S/N');

        $resultado = $this->enviarNotificacionATokens(
            $this->obtenerTokensDestinatarios($orden),
            'Pedido listo en cocina',
            "Mesa {$mesaNumero} lista para entregar.",
            [
                'orden_id' => (string) $orden->id,
                'mesa_id' => (string) $orden->mesa_id,
                'mesa_numero' => $mesaNumero,
                'route' => '/tabs/tab3',
            ],
            ['orden_id' => $orden->id]
        );

        return $resultado['enviados'];
    }

    /**
     * Envía aviso FCM cuando un platillo específico está listo para entregarse.
     *
     * @return array{enviados: int, errores: int, sin_tokens: bool, sin_credenciales: bool}
     */
    public function notificarPlatilloListo(OrdenDetalle $detalle): array
    {
        $detalle->loadMissing(['orden.mesa', 'orden.user', 'platillo']);
        $orden = $detalle->orden;
        $mesaNumero = (string) ($orden?->mesa?->numero ?? 'S/N');
        $platilloNombre = (string) ($detalle->platillo?->nombre ?? 'Platillo');

        return $this->enviarNotificacionATokens(
            $this->obtenerTokensDestinatarios($orden),
            'Platillo listo en cocina',
            "Mesa {$mesaNumero} · Orden #{$orden->id}: {$platilloNombre} está listo.",
            [
                'orden_id' => (string) $orden->id,
                'mesa_id' => (string) $orden->mesa_id,
                'mesa_numero' => $mesaNumero,
                'platillo_id' => (string) $detalle->platillo_id,
                'platillo_nombre' => $platilloNombre,
                'route' => '/tabs/tab3',
            ],
            ['orden_id' => $orden->id, 'orden_detalle_id' => $detalle->id]
        );
    }

    /**
     * @param  Collection<int, DispositivoToken>  $tokens
     * @param  array<string, string>  $data
     * @param  array<string, mixed>  $logContext
     * @return array{enviados: int, errores: int, sin_tokens: bool, sin_credenciales: bool}
     */
    private function enviarNotificacionATokens($tokens, string $title, string $body, array $data, array $logContext): array
    {
        $projectId = (string) config('services.firebase.project_id');
        if ($projectId === '') {
            return ['enviados' => 0, 'errores' => 0, 'sin_tokens' => false, 'sin_credenciales' => true];
        }

        if ($tokens->isEmpty()) {
            return ['enviados' => 0, 'errores' => 0, 'sin_tokens' => true, 'sin_credenciales' => false];
        }

        $accessToken = $this->obtenerAccessToken();
        if (! $accessToken) {
            return ['enviados' => 0, 'errores' => 0, 'sin_tokens' => false, 'sin_credenciales' => true];
        }

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $enviados = 0;
        $errores = 0;

        foreach ($tokens as $dispositivo) {
            $payload = [
                'message' => [
                    'token' => $dispositivo->token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => $data,
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'channel_id' => 'cocina-pedidos',
                            'visibility' => 'PRIVATE',
                        ],
                    ],
                ],
            ];

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->post($endpoint, $payload);

            if ($response->successful()) {
                $dispositivo->update(['last_used_at' => now()]);
                $enviados++;

                continue;
            }

            if ($this->esTokenInvalido($response->status(), $response->json() ?? [], $response->body())) {
                DispositivoToken::where('token', $dispositivo->token)->delete();
                Log::info('FCM token inválido eliminado automáticamente.', [
                    'token_id' => $dispositivo->id,
                    'status' => $response->status(),
                ]);
                $errores++;

                continue;
            }

            $errores++;
            Log::warning('Error al enviar notificación FCM HTTP v1.', array_merge($logContext, [
                'status' => $response->status(),
                'body' => $response->body(),
            ]));
        }

        return [
            'enviados' => $enviados,
            'errores' => $errores,
            'sin_tokens' => false,
            'sin_credenciales' => false,
        ];
    }

    /**
     * Obtiene los tokens del mesero asignado y de meseros activos sin duplicados.
     */
    protected function obtenerTokensDestinatarios(?Orden $orden)
    {
        $query = DispositivoToken::query();

        if ($orden && $orden->user_id) {
            $tokensAsignado = (clone $query)
                ->where('user_id', $orden->user_id)
                ->get();

            if ($tokensAsignado->isNotEmpty()) {
                return $tokensAsignado->unique('token')->values();
            }
        }

        return $query->whereHas('user.role', function ($q) {
            $q->where('nombre', 'Mesero');
        })
            ->get()
            ->unique('token')
            ->values();
    }

    protected function obtenerAccessToken(): ?string
    {
        $credentialsRaw = (string) config('services.firebase.credentials_json');
        if (trim($credentialsRaw) === '') {
            return null;
        }

        $credentials = is_file($credentialsRaw)
            ? json_decode((string) file_get_contents($credentialsRaw), true)
            : json_decode($credentialsRaw, true);

        if (! is_array($credentials)) {
            Log::warning('FIREBASE_CREDENTIALS_JSON no contiene un JSON válido.');

            return null;
        }

        try {
            $client = new GoogleClient;
            $client->setAuthConfig($credentials);
            $client->addScope(self::FCM_SCOPE);

            $tokenData = $client->fetchAccessTokenWithAssertion();

            return $tokenData['access_token'] ?? null;
        } catch (\Throwable $e) {
            Log::error('No se pudo obtener el token OAuth2 de Firebase.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function esTokenInvalido(int $status, array $json, string $rawBody): bool
    {
        if (! in_array($status, [400, 404], true)) {
            return false;
        }

        $errorStatus = (string) ($json['error']['status'] ?? '');
        if (in_array($errorStatus, ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND'], true)) {
            return true;
        }

        foreach ($json['error']['details'] ?? [] as $detail) {
            if (in_array($detail['errorCode'] ?? '', ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                return true;
            }
        }

        return str_contains($rawBody, 'UNREGISTERED') || str_contains($rawBody, 'INVALID_ARGUMENT');
    }
}
