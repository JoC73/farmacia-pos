<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MovimientoCaja extends Model
{
    protected $table = 'movimiento_cajas';

    protected $fillable = [

        'caja_id',
        'user_id',
        'tipo',
        'monto',
        'fecha_movimiento',
        'referencia',
        'descripcion',
        'es_corte_mensual',

    ];

    protected $casts = [
        'fecha_movimiento' => 'datetime',
        'es_corte_mensual' => 'boolean',
    ];

    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function ediciones()
    {
        return $this->hasMany(MovimientoCajaEdicion::class, 'movimiento_caja_id')->latest('id');
    }

    public function esTransferenciaEditable(): bool
    {
        return $this->tipo === 'TRANSFERENCIA_JEFE' && ! $this->es_corte_mensual;
    }
}
