<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EntradaInventarioController extends Controller
{
    public function create()
    {
        $sucursalId = auth()->user()->visibleSucursalId();

        $sucursalPropia = auth()->user()->sucursal_id;
        $productos = $this->availableProductsForEntry('', 18, $sucursalPropia);

        $sucursales = Sucursal::where('estado', true)
            ->when($sucursalId, fn ($query) => $query->whereKey($sucursalId))
            ->orderBy('nombre')
            ->get();

        return view('inventarios.entrada', compact(
            'productos',
            'sucursales',
            'sucursalPropia'
        ));
    }

    public function searchProducts(Request $request)
    {
        $search = trim((string) $request->input('q', ''));
        $sucursalId = (int) $request->input('sucursal_id');

        if (! $sucursalId || ($search !== '' && mb_strlen($search) < 2)) {
            return response()->json([]);
        }

        abort_unless(auth()->user()->canAccessSucursal($sucursalId), 403);

        return response()->json($this->availableProductsForEntry($search, 30, $sucursalId));
    }

    public function store(Request $request)
    {
        $request->validate([

            'sucursal_id' => 'required|exists:sucursales,id',

            'productos' => 'required|array|min:1',

            'productos.*.producto_id' => 'required|exists:productos,id',

            'productos.*.cantidad' => 'required|integer|min:1',

            'observacion' => 'nullable|string|max:500',

        ]);

        abort_unless(auth()->user()->canAccessSucursal((int) $request->sucursal_id), 403);

        $idsPedidos = collect($request->productos)->pluck('producto_id')->map(fn ($id) => (int) $id)->unique();

        $idsDeLaSucursal = Inventario::where('sucursal_id', $request->sucursal_id)
            ->where('activo', true)
            ->whereIn('producto_id', $idsPedidos)
            ->whereHas('producto', fn ($query) => $query->where('estado', true))
            ->pluck('producto_id');

        if ($idsPedidos->diff($idsDeLaSucursal)->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'productos' => 'Hay productos que no estan activos en la sucursal destino. Agregalos primero con Crear producto o con el Excel.',
            ]);
        }

        DB::transaction(function () use ($request) {

            foreach ($request->productos as $item) {
                $producto = Producto::findOrFail($item['producto_id']);

                $inventario = Inventario::firstOrCreate(
                    [
                        'producto_id' => $item['producto_id'],
                        'sucursal_id' => $request->sucursal_id,
                    ],
                    [
                        'nombre_local' => $producto->nombre,
                        'activo' => true,
                        'existencia' => 0,
                    ]
                );

                $existenciaAnterior = $inventario->existencia;

                $existenciaNueva =
                    $existenciaAnterior + $item['cantidad'];

                $inventario->update([
                    'activo' => true,
                    'existencia' => $existenciaNueva,
                ]);

                MovimientoInventario::create([
                    'producto_id' => $item['producto_id'],
                    'sucursal_id' => $request->sucursal_id,
                    'user_id' => auth()->id(),
                    'tipo_movimiento' => 'COMPRA',
                    'cantidad' => $item['cantidad'],
                    'existencia_anterior' => $existenciaAnterior,
                    'existencia_nueva' => $existenciaNueva,
                    'referencia' => 'Entrada manual de inventario',
                    'observacion' => $request->observacion,
                ]);
            }
        });

        return redirect()
            ->route('inventarios.index')
            ->with('success', 'Inventario ingresado correctamente.');
    }

    private function availableProductsForEntry(string $search = '', int $limit = 30, ?int $sucursalId = null)
    {
        if (! $sucursalId) {
            return collect();
        }

        $normalizedSearch = mb_strtolower($search);

        return Producto::query()
            ->join('inventarios', 'inventarios.producto_id', '=', 'productos.id')
            ->where('inventarios.sucursal_id', $sucursalId)
            ->where('inventarios.activo', true)
            ->where('productos.estado', true)
            ->when($normalizedSearch !== '', function ($query) use ($normalizedSearch) {
                $like = "%{$normalizedSearch}%";

                $query->where(function ($subquery) use ($like) {
                    $subquery
                        ->whereRaw('LOWER(COALESCE(inventarios.nombre_local, productos.nombre)) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(productos.codigo_barra) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(inventarios.laboratorio_local, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(inventarios.categoria_local, \'\')) LIKE ?', [$like]);
                });
            })
            ->select([
                'productos.id',
                'productos.nombre',
                'productos.codigo_barra',
                'inventarios.nombre_local',
            ])
            ->orderByRaw("LOWER(COALESCE(NULLIF(inventarios.nombre_local, ''), productos.nombre))")
            ->limit($limit)
            ->get()
            ->map(fn ($producto) => [
                'id' => (string) $producto->id,
                'nombre' => trim((string) $producto->nombre_local) !== '' ? $producto->nombre_local : $producto->nombre,
                'codigo_barra' => $producto->codigo_barra,
            ]);
    }
}
