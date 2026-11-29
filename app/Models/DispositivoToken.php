<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DispositivoToken extends Model
{
    protected $table = 'dispositivo_tokens';

    protected $fillable = [
        'user_id',
        'token',
        'plataforma',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
