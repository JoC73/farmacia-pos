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
        'anulada_at',
        'anulada_por',
        'motivo_anulacion',
        'form_token',

    ];

    protected $casts = [
        'fecha_movimiento' => 'datetime',
        'es_corte_mensual' => 'boolean',
        'anulada_at' => 'datetime',
    ];

    /**
     * Las anuladas quedan fuera de todas las consultas y sumas de caja por
     * defecto. Para listarlas se usa withoutGlobalScope('vigentes').
     */
    protected static function booted(): void
    {
        static::addGlobalScope('vigentes', function ($query) {
            $query->whereNull('movimiento_cajas.anulada_at');
        });
    }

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
        return $this->tipo === 'TRANSFERENCIA_JEFE'
            && ! $this->es_corte_mensual
            && ! $this->estaAnulada();
    }

    public function estaAnulada(): bool
    {
        return $this->anulada_at !== null;
    }

    public function anulador()
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }
}
