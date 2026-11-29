<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DispositivoToken;
use Illuminate\Http\Request;

class DispositivoTokenController extends Controller
{
    public function store(Request $request)
    {
        $datos = $request->validate([
            'token' => 'required|string|max:512',
            'plataforma' => 'nullable|string|max:20',
        ]);

        $dispositivo = DispositivoToken::updateOrCreate(
            ['token' => $datos['token']],
            [
                'user_id' => $request->user()->id,
                'plataforma' => $datos['plataforma'] ?? 'android',
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'mensaje' => 'Token de dispositivo registrado correctamente',
            'dispositivo' => $dispositivo,
        ]);
    }

    public function destroy(Request $request)
    {
        $datos = $request->validate([
            'token' => 'required|string|max:512',
        ]);

        $eliminados = DispositivoToken::where('token', $datos['token'])
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json([
            'mensaje' => $eliminados > 0
                ? 'Token de dispositivo eliminado correctamente'
                : 'No se encontró un token asociado al usuario',
            'eliminados' => $eliminados,
        ]);
    }
}
