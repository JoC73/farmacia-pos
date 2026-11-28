<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Venta extends Model
{
    protected $fillable = [
        'sucursal_id',
        'user_id',
        'cliente_id',
        'numero_factura',
        'cliente',
        'subtotal',
        'descuento',
        'total',
        'estado',
        'observacion',
        'anulada_por',
        'fecha_anulacion',
        'motivo_anulacion',
    ];

    protected $casts = [
        'fecha_anulacion' => 'datetime',
    ];

    /**
     * Correlativo por sucursal (FAC-02-000001). Debe llamarse dentro de la
     * transaccion de la venta: la fila queda bloqueada hasta confirmar, asi
     * dos ventas simultaneas no obtienen el mismo numero, y si la venta falla
     * el numero no se consume.
     */
    public static function siguienteNumeroFactura(int $sucursalId): string
    {
        $tabla = fn () => DB::table('correlativos_factura')->where('sucursal_id', $sucursalId);

        DB::table('correlativos_factura')->insertOrIgnore(['sucursal_id' => $sucursalId, 'ultimo' => 0]);

        $siguiente = (int) $tabla()->lockForUpdate()->value('ultimo') + 1;

        $tabla()->update(['ultimo' => $siguiente]);

        return sprintf('FAC-%02d-%06d', $sucursalId, $siguiente);
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cliente()
{
    return $this->belongsTo(Cliente::class);
}

    public function anulador()
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    public function detalles()
    {
        return $this->hasMany(DetalleVenta::class);
    }
}
