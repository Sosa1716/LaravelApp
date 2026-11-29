<?php

namespace App\Notifications;

use App\Models\Mesa;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class PlatilloListoNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Mesa $mesa,
        public Orden $orden,
        public OrdenDetalle $detalle,
        public string $notificacionKey,
        public ?string $notificadoPor = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $platilloNombre = $this->detalle->platillo?->nombre ?? 'Platillo';

        return [
            'mesa_id' => $this->mesa->id,
            'mesa_numero' => $this->mesa->numero,
            'orden_id' => $this->orden->id,
            'orden_detalle_id' => $this->detalle->id,
            'platillo_id' => $this->detalle->platillo_id,
            'platillo_nombre' => $platilloNombre,
            'cantidad' => $this->detalle->cantidad,
            'notificacion_key' => $this->notificacionKey,
            'titulo' => "Mesa {$this->mesa->numero} · {$platilloNombre} listo",
            'mensaje' => "Mesa {$this->mesa->numero} (Orden #{$this->orden->id}): {$this->detalle->cantidad}x {$platilloNombre} está listo para llevar al comensal.",
            'notificado_por' => $this->notificadoPor,
            'notificado_at' => now()->toIso8601String(),
        ];
    }
}

