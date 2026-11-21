<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MovimientoCajaEdicion extends Model
{
    protected $table = 'movimiento_caja_ediciones';

    protected $fillable = [
        'movimiento_caja_id',
        'user_id',
        'monto_anterior',
        'monto_nuevo',
        'referencia_anterior',
        'referencia_nueva',
        'fecha_movimiento_anterior',
        'fecha_movimiento_nueva',
        'descripcion_anterior',
        'descripcion_nueva',
    ];

    protected $casts = [
        'fecha_movimiento_anterior' => 'datetime',
        'fecha_movimiento_nueva' => 'datetime',
    ];

    public function movimiento()
    {
        return $this->belongsTo(MovimientoCaja::class, 'movimiento_caja_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
