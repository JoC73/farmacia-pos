<?php

namespace App\Http\Controllers;

use App\Models\Caja;
use App\Models\Compra;
use App\Models\DetalleVenta;
use App\Models\Inventario;
use App\Models\MovimientoCaja;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\Venta;
use App\Support\CodigoCompartido;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $sucursalId = $user->visibleSucursalId();
        $scopeLabel = $sucursalId
            ? ($user->sucursal?->nombre ?? 'Sucursal asignada')
            : 'Todas las sucursales';

        $ventasHoy = Venta::where('estado', 'FINALIZADA')
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->whereDate('created_at', today())
            ->sum('total');

        $ventasMes = Venta::where('estado', 'FINALIZADA')
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('total');

        $comprasMes = Compra::whereMonth('created_at', now()->month)
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->whereYear('created_at', now()->year)
            ->sum('total');

        $cajasAbiertas = Caja::where('estado', 'ABIERTA')
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->count();

        [$saldoCajaActual, $estadoSaldoCaja] = $this->saldoCajaActual($sucursalId);

        $productosPorVencer = Inventario::with(['producto', 'sucursal'])
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->where('activo', true)
            ->where('existencia', '>', 0)
            ->whereNotNull('inventarios.fecha_vencimiento')
            ->whereDate('inventarios.fecha_vencimiento', '<=', Carbon::now()->addDays(90))
            ->whereDate('inventarios.fecha_vencimiento', '>=', Carbon::now())
            ->whereHas('producto', fn ($query) => $query->where('estado', true))
            ->join('productos', 'inventarios.producto_id', '=', 'productos.id')
            ->select('inventarios.*')
            ->orderBy('inventarios.fecha_vencimiento')
            ->limit(12)
            ->get();

        $productosVencidos = Inventario::with(['producto', 'sucursal'])
            ->where('existencia', '>', 0)
            ->where('activo', true)
            ->whereNotNull('inventarios.fecha_vencimiento')
            ->when($sucursalId, fn ($query) => $query->whereHas(
                'sucursal',
                fn ($sucursal) => $sucursal->whereKey($sucursalId)
            ))
            ->whereHas('producto', fn ($query) => $query->where('estado', true))
            ->whereDate('inventarios.fecha_vencimiento', '<', Carbon::now())
            ->orderBy('inventarios.fecha_vencimiento')
            ->get();

        $topProductos = $this->productosMasVendidos($sucursalId);

        return view('dashboard', compact(
            'ventasHoy',
            'ventasMes',
            'comprasMes',
            'cajasAbiertas',
            'saldoCajaActual',
            'estadoSaldoCaja',
            'productosPorVencer',
            'productosVencidos',
            'topProductos',
            'scopeLabel'
        ));
    }

    /**
     * Se agrupa por codigo Y por el nombre que usa cada sucursal: el mismo
     * producto se suma entre sucursales, pero dos productos distintos que
     * comparten codigo aparecen separados.
     */
    private function productosMasVendidos(?int $sucursalId)
    {
        $porSucursal = DetalleVenta::query()
            ->join('ventas', 'ventas.id', '=', 'detalle_ventas.venta_id')
            ->where('ventas.estado', 'FINALIZADA')
            ->when($sucursalId, fn ($query) => $query->where('ventas.sucursal_id', $sucursalId))
            ->groupBy('detalle_ventas.producto_id', 'ventas.sucursal_id')
            ->toBase()
            ->get([
                'detalle_ventas.producto_id',
                'ventas.sucursal_id',
                DB::raw('SUM(detalle_ventas.cantidad) as total_vendido'),
                DB::raw('SUM(detalle_ventas.subtotal) as total_generado'),
            ]);

        $idsProductos = $porSucursal->pluck('producto_id')->unique();

        $nombresLocales = Inventario::whereIn('producto_id', $idsProductos)
            ->get(['producto_id', 'sucursal_id', 'nombre_local'])
            ->keyBy(fn ($i) => $i->producto_id . '|' . $i->sucursal_id);

        $nombresCatalogo = Producto::whereIn('id', $idsProductos)->pluck('nombre', 'id');

        return $porSucursal
            ->map(function ($fila) use ($nombresLocales, $nombresCatalogo) {
                $local = trim((string) $nombresLocales->get($fila->producto_id . '|' . $fila->sucursal_id)?->nombre_local);
                $fila->nombre = $local !== '' ? $local : ($nombresCatalogo[$fila->producto_id] ?? 'Producto eliminado');

                return $fila;
            })
            ->groupBy(fn ($fila) => $fila->producto_id . '|' . CodigoCompartido::clave($fila->nombre))
            ->map(fn ($grupo) => (object) [
                'nombre' => $grupo->first()->nombre,
                'total_vendido' => (int) $grupo->sum('total_vendido'),
                'total_generado' => (float) $grupo->sum('total_generado'),
            ])
            ->sortByDesc('total_vendido')
            ->take(5)
            ->values();
    }

    private function saldoCajaActual(?int $sucursalId): array
    {
        if ($sucursalId) {
            $caja = $this->ultimaCajaSucursal($sucursalId);

            return [
                $caja ? $this->saldoCaja($caja) : 0,
                $caja ? $caja->estado : 'SIN CAJA',
            ];
        }

        $total = Sucursal::where('estado', true)
            ->get()
            ->sum(function (Sucursal $sucursal) {
                $caja = $this->ultimaCajaSucursal($sucursal->id);

                return $caja ? $this->saldoCaja($caja) : 0;
            });

        return [(float) $total, 'TODAS'];
    }

    private function ultimaCajaSucursal(int $sucursalId): ?Caja
    {
        return Caja::where('sucursal_id', $sucursalId)
            ->latest('fecha_apertura')
            ->latest('id')
            ->first();
    }

    private function saldoCaja(Caja $caja): float
    {
        if ($caja->estado === 'CERRADA' && $caja->monto_cierre !== null) {
            return (float) $caja->monto_cierre;
        }

        $ventas = $this->sumMovimientosCaja($caja, ['VENTA']);
        $egresos = $this->sumMovimientosCaja($caja, ['EGRESO']);
        $transferencias = $this->sumMovimientosCaja($caja, ['TRANSFERENCIA_JEFE']);

        return (float) $caja->monto_apertura + $ventas - $egresos - $transferencias;
    }

    private function sumMovimientosCaja(Caja $caja, array $tipos): float
    {
        return (float) MovimientoCaja::where('caja_id', $caja->id)
            ->whereIn('tipo', $tipos)
            ->sum('monto');
    }
}
