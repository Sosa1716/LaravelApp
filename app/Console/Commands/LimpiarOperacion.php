<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LimpiarOperacion extends Command
{
    protected $signature = 'app:limpiar-operacion {--force : Ejecutar sin pedir confirmación}';

    protected $description = 'Elimina órdenes, detalles, pagos, notificaciones y tokens FCM, dejando todas las mesas disponibles.';

    public static function ejecutar(): void
    {
        DB::transaction(function () {
            if (Schema::hasTable('pagos')) {
                DB::table('pagos')->delete();
            }

            if (Schema::hasTable('orden_detalles')) {
                DB::table('orden_detalles')->delete();
            }

            if (Schema::hasTable('ordenes')) {
                DB::table('ordenes')->delete();
            }

            if (Schema::hasTable('notifications')) {
                DB::table('notifications')->delete();
            }

            if (Schema::hasTable('dispositivo_tokens')) {
                DB::table('dispositivo_tokens')->delete();
            }

            if (Schema::hasTable('mesas')) {
                DB::table('mesas')->update(['estado' => 'disponible']);
            }
        });
    }

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('¿Seguro que deseas eliminar todas las órdenes, pagos y notificaciones, y dejar todas las mesas disponibles?')) {
            $this->info('Operación cancelada.');

            return self::SUCCESS;
        }

        self::ejecutar();

        $this->info('Sistema limpio: sin órdenes, pagos ni notificaciones, y todas las mesas en estado disponible.');

        return self::SUCCESS;
    }
}
