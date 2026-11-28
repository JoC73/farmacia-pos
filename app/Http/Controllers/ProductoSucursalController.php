<?php

namespace App\Http\Controllers;

use App\Models\Inventario;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Activar y desactivar productos por sucursal. Nunca borra el producto ni
 * toca existencias, ventas o historial.
 */
class ProductoSucursalController extends Controller
{
    public function index(Producto $producto)
    {
        $this->authorizeGestion();

        $inventarios = $this->inventariosVisibles($producto)
            ->with(['sucursal', 'producto'])
            ->orderBy('sucursal_id')
            ->get();

        abort_if($inventarios->isEmpty(), 403, 'Este producto no pertenece a tu sucursal.');

        return view('productos.sucursales', compact('producto', 'inventarios'));
    }

    public function update(Request $request, Producto $producto)
    {
        $this->authorizeGestion();

        $data = $request->validate([
            'accion' => 'required|in:activar,desactivar',
            'sucursal_ids' => 'required|array|min:1',
            'sucursal_ids.*' => 'required|integer|exists:sucursales,id',
        ], [
            'sucursal_ids.required' => 'Marca al menos una sucursal.',
        ]);

        $sucursalIds = collect($data['sucursal_ids'])->map(fn ($id) => (int) $id)->unique()->values();

        foreach ($sucursalIds as $sucursalId) {
            abort_unless(auth()->user()->canAccessSucursal($sucursalId), 403);
        }

        $activar = $data['accion'] === 'activar';

        $afectadas = DB::transaction(function () use ($producto, $sucursalIds, $activar) {
            // Productos desactivados con el boton anterior (en todo el catalogo):
            // al reactivar uno, solo vuelve en las sucursales elegidas.
            if ($activar) {
                $producto->restaurarEnCatalogo();
            }

            $inventarios = Inventario::where('producto_id', $producto->id)
                ->whereIn('sucursal_id', $sucursalIds)
                ->lockForUpdate()
                ->get();

            foreach ($inventarios as $inventario) {
                $inventario->update(['activo' => $activar]);
            }

            return $inventarios->pluck('sucursal_id');
        });

        foreach ($afectadas as $sucursalId) {
            Cache::forever('pos_search_version:' . $sucursalId, now()->format('Uu'));
            Cache::forever('purchase_search_version:' . $sucursalId, now()->format('Uu'));
        }

        return redirect()
            ->route('productos.sucursales', $producto)
            ->with('success', ($activar ? 'Producto activado' : 'Producto desactivado')
                . ' en ' . $afectadas->count() . ' sucursal(es). Las demas no cambiaron.');
    }

    public function desactivados()
    {
        $this->authorizeGestion();

        $sucursalId = auth()->user()->visibleSucursalId();

        abort_if(! auth()->user()->canViewAllSucursales() && ! $sucursalId, 403);

        $inventarios = Inventario::with(['sucursal', 'producto'])
            ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
            ->where(function ($query) {
                $query->where('activo', false)
                    ->orWhereHas('producto', fn ($producto) => $producto->where('estado', false));
            })
            ->orderBy('sucursal_id')
            ->orderBy('nombre_local')
            ->paginate(50);

        return view('productos.desactivados', compact('inventarios'));
    }

    private function inventariosVisibles(Producto $producto)
    {
        $user = auth()->user();

        return Inventario::where('producto_id', $producto->id)
            ->when(! $user->canViewAllSucursales(), fn ($query) => $query->where('sucursal_id', (int) $user->sucursal_id));
    }

    private function authorizeGestion(): void
    {
        abort_unless(
            auth()->user()->hasAnyRole(['Administrador', 'Administrador Global', 'Super Usuario']),
            403
        );
    }
}
