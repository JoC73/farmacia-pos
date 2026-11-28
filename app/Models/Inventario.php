<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Inventario extends Model
{
    protected $fillable = [
        'producto_id',
        'sucursal_id',
        'nombre_local',
        'categoria_local',
        'laboratorio_local',
        'costo_local',
        'precio_venta_local',
        'stock_minimo_local',
        'descripcion_local',
        'activo',
        'existencia',
        'fecha_vencimiento',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'costo_local' => 'decimal:2',
        'precio_venta_local' => 'decimal:2',
        'fecha_vencimiento' => 'date',
    ];

    private const TEXTOS_LOCALES = [
        'nombre_local',
        'categoria_local',
        'laboratorio_local',
        'descripcion_local',
    ];

    /**
     * Todo inventario nace con datos propios, venga de compras, entradas,
     * Excel o cualquier otro flujo. Asi un cambio posterior del catalogo no
     * se propaga a las sucursales.
     */
    protected static function booted(): void
    {
        static::creating(function (Inventario $inventario) {
            $inventario->completarDatosLocales();
        });
    }

    public function completarDatosLocales(): void
    {
        $producto = Producto::with('categoria')->find($this->producto_id);

        if (! $producto) {
            return;
        }

        $catalogo = [
            'nombre_local' => $producto->nombre,
            'categoria_local' => $producto->categoria?->nombre,
            'laboratorio_local' => $producto->laboratorio,
            'descripcion_local' => $producto->descripcion,
            'costo_local' => $producto->costo ?? 0,
            'precio_venta_local' => $producto->precio_venta ?? 0,
            'stock_minimo_local' => $producto->stock_minimo ?? 0,
        ];

        foreach ($catalogo as $campo => $valor) {
            $actual = $this->getAttributes()[$campo] ?? null;
            $esTexto = in_array($campo, self::TEXTOS_LOCALES, true);
            $vacio = $esTexto ? trim((string) $actual) === '' : ($actual === null || $actual === '');

            if ($vacio) {
                $this->setAttribute($campo, $esTexto ? (string) $valor : $valor);
            }
        }
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }

    public function getNombreMostradoAttribute(): string
    {
        return trim((string) $this->nombre_local) !== ''
            ? $this->nombre_local
            : ($this->producto->nombre ?? 'Producto eliminado');
    }

    public function getCategoriaMostradaAttribute(): string
    {
        if ($this->categoria_local !== null) {
            return trim($this->categoria_local) !== '' ? $this->categoria_local : 'Sin categoria';
        }

        return $this->producto->categoria->nombre ?? 'Sin categoria';
    }

    public function getLaboratorioMostradoAttribute(): string
    {
        if ($this->laboratorio_local !== null) {
            return trim($this->laboratorio_local) !== '' ? $this->laboratorio_local : '-';
        }

        return trim((string) ($this->producto->laboratorio ?? '')) ?: '-';
    }

    public function getCostoMostradoAttribute(): float
    {
        return $this->costo_local !== null
            ? (float) $this->costo_local
            : (float) ($this->producto->costo ?? 0);
    }

    public function getPrecioVentaMostradoAttribute(): float
    {
        return $this->precio_venta_local !== null
            ? (float) $this->precio_venta_local
            : (float) ($this->producto->precio_venta ?? 0);
    }

    public function getStockMinimoMostradoAttribute(): int
    {
        return $this->stock_minimo_local !== null
            ? (int) $this->stock_minimo_local
            : (int) ($this->producto->stock_minimo ?? 0);
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }
}
