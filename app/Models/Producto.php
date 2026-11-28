<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Producto extends Model
{
    protected $fillable = [
        'categoria_id',
        'codigo_barra',
        'nombre',
        'laboratorio',
        'costo',
        'precio_venta',
        'stock_minimo',
        'fecha_vencimiento',
        'descripcion',
        'estado',
    ];

    public function categoria()
    {
        return $this->belongsTo(Categoria::class);
    }

    public function scopeOrdenadoPorNombre($query)
    {
        return $query
            ->orderByRaw('LOWER(nombre)')
            ->orderBy('nombre');
    }

    /**
     * Un producto desactivado en todo el catalogo vuelve a estar disponible,
     * pero queda desactivado en cada sucursal: solo reaparece donde se active
     * o se asigne expresamente.
     */
    public function restaurarEnCatalogo(): void
    {
        if ($this->estado) {
            return;
        }

        $this->inventarios()->update(['activo' => false]);
        $this->update(['estado' => true]);
    }

    public function inventarios()
    {
        return $this->hasMany(Inventario::class);
    }
}
