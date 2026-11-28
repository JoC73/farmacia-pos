<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Models\Categoria;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\Sucursal;
use App\Support\CodigoCompartido;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductoController extends Controller
{
    /** Campo del formulario => columna propia de cada sucursal. */
    public const CAMPOS_REPLICABLES = [
        'nombre' => 'nombre_local',
        'categoria' => 'categoria_local',
        'laboratorio' => 'laboratorio_local',
        'costo' => 'costo_local',
        'precio_venta' => 'precio_venta_local',
        'stock_minimo' => 'stock_minimo_local',
        'descripcion' => 'descripcion_local',
        'fecha_vencimiento' => 'fecha_vencimiento',
    ];

    public function index(Request $request)
    {
        $sucursalId = auth()->user()->visibleSucursalId();
        $perPage = $this->validPerPage($request->integer('per_page', 50));
        $search = trim((string) $request->input('q', ''));
        $categoriaId = $request->input('categoria_id');

        $productos = Producto::with('categoria')
            ->when($sucursalId, fn ($query) => $query->with([
                'inventarios' => fn ($inventario) => $inventario
                    ->where('sucursal_id', $sucursalId)
                    ->where('activo', true),
            ]))
            ->where('estado', true)
            ->when($sucursalId, fn ($query) => $query->whereHas(
                'inventarios',
                fn ($inventario) => $inventario
                    ->where('sucursal_id', $sucursalId)
                    ->where('activo', true)
            ))
            ->when($search !== '', fn ($query) => $query->where(function ($subquery) use ($search, $sucursalId) {
                $subquery
                    ->where('nombre', 'like', "%{$search}%")
                    ->orWhere('codigo_barra', 'like', "%{$search}%")
                    ->orWhere('laboratorio', 'like', "%{$search}%");

                if ($sucursalId) {
                    $subquery->orWhereHas(
                        'inventarios',
                        fn ($inventario) => $inventario
                            ->where('sucursal_id', $sucursalId)
                            ->where('activo', true)
                            ->where(function ($localQuery) use ($search) {
                                $localQuery
                                    ->where('nombre_local', 'like', "%{$search}%")
                                    ->orWhere('categoria_local', 'like', "%{$search}%")
                                    ->orWhere('laboratorio_local', 'like', "%{$search}%");
                            })
                    );
                }

                $subquery
                    ->orWhereHas('categoria', fn ($categoria) => $categoria->where('nombre', 'like', "%{$search}%"));
            }))
            ->when($categoriaId, fn ($query) => $query->where('categoria_id', $categoriaId))
            ->ordenadoPorNombre()
            ->paginate($perPage)
            ->withQueryString();

        $categorias = Categoria::where('estado', true)
            ->orderBy('nombre')
            ->get();

        $canCreateProducts = $this->canCreateProducts();
        $canManageGlobalProducts = $this->canManageGlobalProducts();
        $canAdjustLocalInventory = auth()->user()->hasRole('Administrador')
            && ! $canManageGlobalProducts
            && auth()->user()->can('inventario.ajustar')
            && $sucursalId;
        $canChangeLocalPrices = $this->canChangeLocalPrices();

        if ($request->ajax()) {
            return view('productos.partials.results', compact(
                'productos',
                'canCreateProducts',
                'canManageGlobalProducts',
                'canAdjustLocalInventory',
                'canChangeLocalPrices'
            ));
        }

        return view('productos.index', compact(
            'productos',
            'categorias',
            'perPage',
            'search',
            'categoriaId',
            'canCreateProducts',
            'canManageGlobalProducts',
            'canAdjustLocalInventory',
            'canChangeLocalPrices'
        ));
    }

    public function create()
    {
        $this->authorizeProductCreation();

        $categorias = Categoria::where('estado', true)
            ->orderBy('nombre')
            ->get();

        $canSelectSucursal = auth()->user()->canViewAllSucursales();
        $sucursales = $canSelectSucursal
            ? Sucursal::where('estado', true)->orderBy('nombre')->get()
            : collect();
        $selectedSucursal = $canSelectSucursal ? null : auth()->user()->sucursal;

        return view('productos.create', compact(
            'categorias',
            'sucursales',
            'canSelectSucursal',
            'selectedSucursal'
        ));
    }

    public function store(Request $request)
    {
        $this->authorizeProductCreation();

        $rules = [

            'categoria_id' => 'nullable|exists:categorias,id',

            'codigo_barra' => 'required|string|max:120',

            'nombre' => 'required|string|max:200',

            'laboratorio' => 'nullable|string|max:150',

            'costo' => 'required|numeric|min:0',

            'precio_venta' => 'required|numeric|min:0',

            'stock_minimo' => 'required|integer|min:0',

            'fecha_vencimiento' => 'nullable|date',

            'descripcion' => 'nullable|string',

            'existencia_inicial' => 'nullable|integer|min:0',

        ];

        if (auth()->user()->canViewAllSucursales()) {
            $rules['sucursal_id'] = 'required|exists:sucursales,id';
        }

        $data = $request->validate($rules);
        $sucursal = $this->targetSucursalForCreation($request);

        $confirmado = $request->boolean('confirmo_mismo_producto');

        $asignadoAExistente = DB::transaction(function () use ($data, $sucursal, $confirmado) {
            // Un alta a la vez por sucursal, para que no se cuelen dos iguales.
            Sucursal::whereKey($sucursal->id)->lockForUpdate()->first();

            $producto = Producto::where('codigo_barra', $data['codigo_barra'])
                ->lockForUpdate()
                ->first();

            $existente = (bool) $producto;

            $mismoCodigoAqui = $existente && Inventario::where('producto_id', $producto->id)
                ->where('sucursal_id', $sucursal->id)
                ->exists();

            if (! $mismoCodigoAqui) {
                $duplicado = CodigoCompartido::duplicadoEnSucursal(
                    (int) $sucursal->id,
                    $data['nombre'],
                    $data['laboratorio'] ?? null,
                    $producto?->id
                );

                if ($duplicado) {
                    throw ValidationException::withMessages([
                        'duplicado' => CodigoCompartido::mensajeDuplicado($duplicado, $sucursal->nombre),
                    ]);
                }
            }

            if ($existente) {
                $actual = Inventario::where('producto_id', $producto->id)
                    ->where('sucursal_id', $sucursal->id)
                    ->first();

                if ($actual) {
                    throw ValidationException::withMessages([
                        'codigo_barra' => $actual->activo && $producto->estado
                            ? 'Este codigo ya existe en ' . $sucursal->nombre . '.'
                            : 'Este codigo esta desactivado en ' . $sucursal->nombre . '. Reactivalo desde Productos desactivados.',
                    ]);
                }

                $conflicto = CodigoCompartido::conflictoAlAsignar($producto, $data['nombre']);

                if ($conflicto && ! $confirmado) {
                    throw ValidationException::withMessages([
                        'confirmo_mismo_producto' => 'El codigo ' . $data['codigo_barra'] . ' ya esta registrado con otro nombre (' . $conflicto . '). Si es un producto distinto, usa otro codigo. Si es el mismo producto, marca la casilla de confirmacion y guarda de nuevo.',
                    ]);
                }

                $producto->restaurarEnCatalogo();
            } else {
                $producto = Producto::create([
                    'categoria_id' => $data['categoria_id'] ?? null,
                    'codigo_barra' => $data['codigo_barra'],
                    'nombre' => $data['nombre'],
                    'laboratorio' => $data['laboratorio'] ?? null,
                    'costo' => $data['costo'],
                    'precio_venta' => $data['precio_venta'],
                    'stock_minimo' => $data['stock_minimo'],
                    'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
                    'descripcion' => $data['descripcion'] ?? null,
                    'estado' => true,
                ]);
            }

            $existenciaInicial = (int) ($data['existencia_inicial'] ?? 0);

            $inventario = Inventario::create([
                'producto_id' => $producto->id,
                'sucursal_id' => $sucursal->id,
                'nombre_local' => $data['nombre'],
                'costo_local' => $data['costo'],
                'precio_venta_local' => $data['precio_venta'],
                'stock_minimo_local' => $data['stock_minimo'],
                'activo' => true,
                'existencia' => $existenciaInicial,
                'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
            ]);

            // Exactamente lo que se escribio: un texto vacio no hereda datos
            // que otra sucursal haya puesto en el catalogo.
            $inventario->update([
                'categoria_local' => (string) Categoria::find($data['categoria_id'] ?? null)?->nombre,
                'laboratorio_local' => (string) ($data['laboratorio'] ?? ''),
                'descripcion_local' => (string) ($data['descripcion'] ?? ''),
            ]);

            if ($existenciaInicial > 0) {
                MovimientoInventario::create([
                    'producto_id' => $producto->id,
                    'sucursal_id' => $sucursal->id,
                    'user_id' => auth()->id(),
                    'tipo_movimiento' => 'AJUSTE_ENTRADA',
                    'cantidad' => $existenciaInicial,
                    'existencia_anterior' => 0,
                    'existencia_nueva' => $existenciaInicial,
                    'referencia' => 'Alta de producto',
                    'observacion' => 'Producto creado y asignado a sucursal',
                ]);
            }

            return $existente;
        });

        $this->refreshSearchCaches([(int) $sucursal->id]);

        return redirect()
            ->route('productos.index')
            ->with('success', $asignadoAExistente
                ? 'El codigo ya existia: se asigno a ' . $sucursal->nombre . ' con sus propios datos. Las demas sucursales no cambiaron.'
                : 'Producto creado y asignado a ' . $sucursal->nombre . '.');
    }

    public function show(Producto $producto)
    {
        return redirect()->route('productos.index');
    }

    public function edit(Producto $producto)
    {
        if (! $this->canManageGlobalProducts()) {
            $inventario = $this->localInventoryForUser($producto);
            abort_unless($inventario && $this->canChangeLocalPrices(), 403);

            return view('productos.edit-local-price', compact(
                'producto',
                'inventario'
            ));
        }

        $categorias = Categoria::where('estado', true)
            ->orderBy('nombre')
            ->get();

        $sucursales = Sucursal::where('estado', true)
            ->orderBy('nombre')
            ->get();

        $inventariosPorSucursal = Inventario::with(['sucursal', 'producto'])
            ->where('producto_id', $producto->id)
            ->where('activo', true)
            ->orderBy('sucursal_id')
            ->get();

        return view('productos.edit', compact(
            'producto',
            'categorias',
            'sucursales',
            'inventariosPorSucursal'
        ));
    }

    public function update(Request $request, Producto $producto)
    {
        if (! $this->canManageGlobalProducts()) {
            return $this->updateLocalPrice($request, $producto);
        }

        $request->validate([

            'categoria_id' => 'nullable|exists:categorias,id',

            'codigo_barra' => 'required|string|max:120|unique:productos,codigo_barra,' . $producto->id,

            'nombre' => 'required|string|max:200',

            'laboratorio' => 'nullable|string|max:150',

            'costo' => 'required|numeric|min:0',

            'precio_venta' => 'required|numeric|min:0',

            'stock_minimo' => 'required|integer|min:0',

            'fecha_vencimiento' => 'nullable|date',

            'descripcion' => 'nullable|string',

            'aplicar_en_sucursales' => 'required|in:catalogo,todas,seleccionadas',

            'sucursal_ids' => 'required_if:aplicar_en_sucursales,seleccionadas|array',

            'sucursal_ids.*' => 'integer|exists:sucursales,id',

            'campos' => 'required_unless:aplicar_en_sucursales,catalogo|array',

            'campos.*' => 'in:' . implode(',', array_keys(self::CAMPOS_REPLICABLES)),

        ], [
            'campos.required_unless' => 'Marca al menos un campo para aplicar en las sucursales.',
            'sucursal_ids.required_if' => 'Marca al menos una sucursal.',
        ]);

        $affectedSucursalIds = [];

        DB::transaction(function () use ($request, $producto, &$affectedSucursalIds) {
            $datos = [
                'categoria_id' => $request->categoria_id,
                'codigo_barra' => $request->codigo_barra,
                'nombre' => $request->nombre,
                'laboratorio' => $request->laboratorio,
                'costo' => $request->costo,
                'precio_venta' => $request->precio_venta,
                'stock_minimo' => $request->stock_minimo,
                'fecha_vencimiento' => $request->fecha_vencimiento,
                'descripcion' => $request->descripcion,
            ];

            // "Elegir sucursales" no toca el catalogo comun.
            if ($request->input('aplicar_en_sucursales') !== 'seleccionadas') {
                $producto->update($datos);
            }

            $affectedSucursalIds = $this->syncLocalInventoriesFromProduct($request, $producto, $datos);
        });

        $this->refreshSearchCaches($affectedSucursalIds);

        return redirect()
            ->route('productos.index')
            ->with('success', $this->productUpdateMessage($request));
    }

    private function authorizeProductCreation(): void
    {
        abort_unless($this->canCreateProducts(), 403);
        abort_if(! auth()->user()->canViewAllSucursales() && ! auth()->user()->sucursal_id, 403);
    }

    private function canCreateProducts(): bool
    {
        return auth()->user()->hasAnyRole(['Administrador', 'Administrador Global', 'Super Usuario']);
    }

    private function canManageGlobalProducts(): bool
    {
        return auth()->user()->hasAnyRole(['Administrador Global', 'Super Usuario']);
    }

    private function canChangeLocalPrices(): bool
    {
        $user = auth()->user();

        return $user->hasRole('Administrador')
            && $user->can('productos.cambiar_precio')
            && ! $user->canViewAllSucursales()
            && (bool) $user->sucursal_id;
    }

    private function localInventoryForUser(Producto $producto): ?Inventario
    {
        $sucursalId = auth()->user()->sucursal_id;

        if (! $sucursalId) {
            return null;
        }

        return Inventario::where('producto_id', $producto->id)
            ->where('sucursal_id', $sucursalId)
            ->where('activo', true)
            ->first();
    }

    private function updateLocalPrice(Request $request, Producto $producto)
    {
        abort_unless($this->canChangeLocalPrices(), 403);

        $inventario = $this->localInventoryForUser($producto);
        abort_unless($inventario, 404);

        $data = $request->validate([
            'precio_venta' => 'required|numeric|min:0',
        ]);

        $inventario->update([
            'precio_venta_local' => $data['precio_venta'],
        ]);

        $this->refreshSearchCaches([(int) $inventario->sucursal_id]);

        return redirect()
            ->route('productos.index')
            ->with('success', 'Precio actualizado para ' . ($inventario->sucursal->nombre ?? 'tu sucursal') . '. El nuevo precio ya aplica en ventas.');
    }

    private function targetSucursalForCreation(Request $request): Sucursal
    {
        if (auth()->user()->canViewAllSucursales()) {
            return Sucursal::where('estado', true)
                ->findOrFail($request->integer('sucursal_id'));
        }

        return Sucursal::where('estado', true)
            ->findOrFail(auth()->user()->sucursal_id);
    }

    private function validPerPage(int $perPage): int
    {
        return in_array($perPage, [25, 50, 100, 200], true) ? $perPage : 50;
    }

    private function syncLocalInventoriesFromProduct(Request $request, Producto $producto, array $datos): array
    {
        $mode = $request->input('aplicar_en_sucursales', 'catalogo');

        if ($mode === 'catalogo') {
            return [];
        }

        $query = Inventario::where('producto_id', $producto->id)
            ->where('activo', true);

        if ($mode === 'seleccionadas') {
            $query->whereIn(
                'sucursal_id',
                collect($request->input('sucursal_ids', []))->map(fn ($id) => (int) $id)->unique()->all()
            );
        }

        $inventarios = $query->lockForUpdate()->get();

        if ($inventarios->count() > 1 && ! $request->boolean('confirmo_mismo_producto')) {
            $inventarios->load(['sucursal', 'producto']);

            if (CodigoCompartido::nombresDifieren($inventarios)) {
                // La excepcion revierte tambien el cambio del catalogo.
                throw ValidationException::withMessages([
                    'confirmo_mismo_producto' => 'Este codigo tiene nombres distintos entre las sucursales que vas a cambiar (' . CodigoCompartido::describir($inventarios) . '). No se guardo nada. Si son productos distintos, cambia una sola sucursal a la vez. Si es el mismo producto, marca la casilla de confirmacion y guarda de nuevo.',
                ]);
            }
        }

        if (in_array('nombre', $request->input('campos', []), true)) {
            $this->impedirDuplicadoAlRenombrar($request, $inventarios, $datos);
        }

        $valores = [];

        foreach ($request->input('campos', []) as $campo) {
            $columna = self::CAMPOS_REPLICABLES[$campo];

            $valores[$columna] = match ($campo) {
                'categoria' => (string) Categoria::find($datos['categoria_id'])?->nombre,
                'laboratorio', 'descripcion' => (string) $datos[$campo],
                default => $datos[$campo],
            };
        }

        foreach ($inventarios as $inventario) {
            $inventario->update($valores);
        }

        return $inventarios
            ->pluck('sucursal_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function impedirDuplicadoAlRenombrar(Request $request, $inventarios, array $datos): void
    {
        $inventarios->load(['sucursal', 'producto']);

        Sucursal::whereIn('id', $inventarios->pluck('sucursal_id'))->orderBy('id')->lockForUpdate()->get();

        foreach ($inventarios as $inventario) {
            if (CodigoCompartido::clave($inventario->nombre_mostrado) === CodigoCompartido::clave($datos['nombre'])) {
                continue;
            }

            $duplicado = CodigoCompartido::duplicadoEnSucursal(
                (int) $inventario->sucursal_id,
                (string) $datos['nombre'],
                in_array('laboratorio', $request->input('campos', []), true)
                    ? $datos['laboratorio']
                    : $inventario->laboratorio_local,
                (int) $inventario->producto_id
            );

            if ($duplicado) {
                throw ValidationException::withMessages([
                    'duplicado' => CodigoCompartido::mensajeDuplicado($duplicado, $inventario->sucursal->nombre ?? 'la sucursal') . ' No se guardo ningun cambio.',
                ]);
            }
        }
    }

    private function refreshSearchCaches(array $sucursalIds): void
    {
        foreach (array_unique($sucursalIds) as $sucursalId) {
            $version = now()->format('Uu');

            Cache::forever('pos_search_version:' . $sucursalId, $version);
            Cache::forever('purchase_search_version:' . $sucursalId, $version);
        }
    }

    private function productUpdateMessage(Request $request): string
    {
        return match ($request->input('aplicar_en_sucursales')) {
            'todas' => 'Catálogo actualizado y campos marcados aplicados en las sucursales donde el producto está activo.',
            'seleccionadas' => 'Campos marcados aplicados solo en las sucursales seleccionadas. El catálogo no cambió.',
            default => 'Producto actualizado solo en catálogo global. Ninguna sucursal cambió.',
        };
    }
}
