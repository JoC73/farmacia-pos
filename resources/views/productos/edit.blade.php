<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Editar Producto
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">

            <div class="bg-white shadow rounded p-6">

                <form method="POST" action="{{ route('productos.update', $producto) }}">
                    @csrf
                    @method('PUT')

                    @if ($errors->any())
                        @error('confirmo_mismo_producto')
                            <p class="mb-2 font-bold text-red-700">No se guardo: revisa el aviso junto al boton "Actualizar Producto".</p>
                        @enderror
                        <div class="mb-4 rounded border border-red-300 bg-red-100 p-4 text-sm text-red-700">
                            <ul class="list-disc list-inside">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <p class="mb-4 text-sm text-gray-600">
                        Los datos de este formulario son los del <strong>catalogo comun</strong>. Los de cada sucursal aparecen mas abajo.
                    </p>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

                        <div>
                            <label class="block font-medium">Código de barras</label>
                            <input type="text" name="codigo_barra" value="{{ old('codigo_barra', $producto->codigo_barra) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                            @error('codigo_barra')
                                <p class="text-red-600 text-sm">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label class="block font-medium">Nombre del producto</label>
                            <input type="text" name="nombre" value="{{ old('nombre', $producto->nombre) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                            @error('nombre')
                                <p class="text-red-600 text-sm">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label class="block font-medium">Categoría</label>
                            <select name="categoria_id" class="w-full border-gray-300 rounded mt-1">
                                <option value="">Sin categoría</option>
                                @foreach ($categorias as $categoria)
                                    <option value="{{ $categoria->id }}" @selected(old('categoria_id', $producto->categoria_id) == $categoria->id)>
                                        {{ $categoria->nombre }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="block font-medium">Laboratorio / Casa comercial</label>
                            <input type="text" name="laboratorio" value="{{ old('laboratorio', $producto->laboratorio) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                        </div>

                        <div>
                            <label class="block font-medium">Costo</label>
                            <input type="number" step="0.01" min="0" name="costo" value="{{ old('costo', $producto->costo) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                        </div>

                        <div>
                            <label class="block font-medium">Precio de venta</label>
                            <input type="number" step="0.01" min="0" name="precio_venta" value="{{ old('precio_venta', $producto->precio_venta) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                        </div>

                        <div>
                            <label class="block font-medium">Stock mínimo</label>
                            <input type="number" min="0" name="stock_minimo" value="{{ old('stock_minimo', $producto->stock_minimo) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                        </div>

                        <div>
                            <label class="block font-medium">Fecha de vencimiento</label>
                            <input type="date" name="fecha_vencimiento" value="{{ old('fecha_vencimiento', $producto->fecha_vencimiento) }}"
                                   class="w-full border-gray-300 rounded mt-1">
                        </div>

                    </div>

                    <div class="mt-4">
                        <label class="block font-medium">Descripción</label>
                        <textarea name="descripcion" class="w-full border-gray-300 rounded mt-1">{{ old('descripcion', $producto->descripcion) }}</textarea>
                    </div>

                    <div class="mt-6 rounded border border-blue-100 bg-blue-50 p-4">
                        <h3 class="font-semibold text-blue-950">
                            Aplicar cambios en sucursales
                        </h3>
                        <p class="mt-1 text-sm text-blue-900">
                            Cada sucursal tiene sus propios datos. Solo cambian si eliges aplicarlos y marcas los campos.
                        </p>

                        <div class="mt-3 overflow-x-auto rounded border bg-white">
                            <table class="w-full min-w-[560px] text-sm">
                                <thead>
                                    <tr class="bg-gray-100 text-left">
                                        <th class="p-2">Sucursal (datos actuales)</th>
                                        <th class="p-2">Nombre</th>
                                        <th class="p-2 text-right">Costo</th>
                                        <th class="p-2 text-right">Precio</th>
                                        <th class="p-2">Vence</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($inventariosPorSucursal as $inventarioActual)
                                        <tr class="border-t">
                                            <td class="p-2">{{ $inventarioActual->sucursal->nombre ?? '-' }}</td>
                                            <td class="p-2">{{ $inventarioActual->nombre_mostrado }}</td>
                                            <td class="p-2 text-right whitespace-nowrap">Q {{ number_format($inventarioActual->costo_mostrado, 2) }}</td>
                                            <td class="p-2 text-right whitespace-nowrap">Q {{ number_format($inventarioActual->precio_venta_mostrado, 2) }}</td>
                                            <td class="p-2">{{ optional($inventarioActual->fecha_vencimiento)->format('d/m/Y') ?? 'Sin fecha' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="p-3 text-center text-gray-500">Ninguna sucursal tiene este producto activo.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @php
                            $syncMode = old('aplicar_en_sucursales', 'catalogo');
                            $selectedSucursalIds = collect(old('sucursal_ids', []))->map(fn($id) => (int) $id)->all();
                        @endphp

                        <div class="mt-4 grid grid-cols-1 gap-3 md:grid-cols-3">
                            <label class="flex cursor-pointer items-start gap-3 rounded border bg-white p-3">
                                <input type="radio"
                                       name="aplicar_en_sucursales"
                                       value="catalogo"
                                       class="mt-1"
                                       @checked($syncMode === 'catalogo')>
                                <span>
                                    <span class="block font-semibold">Solo catalogo</span>
                                    <span class="text-sm text-gray-600">Cambia el catalogo. Ninguna sucursal cambia.</span>
                                </span>
                            </label>

                            <label class="flex cursor-pointer items-start gap-3 rounded border bg-white p-3">
                                <input type="radio"
                                       name="aplicar_en_sucursales"
                                       value="todas"
                                       class="mt-1"
                                       @checked($syncMode === 'todas')>
                                <span>
                                    <span class="block font-semibold">Todas las sucursales</span>
                                    <span class="text-sm text-gray-600">Cambia el catalogo y los campos marcados en cada sucursal donde esta activo.</span>
                                </span>
                            </label>

                            <label class="flex cursor-pointer items-start gap-3 rounded border bg-white p-3">
                                <input type="radio"
                                       name="aplicar_en_sucursales"
                                       value="seleccionadas"
                                       class="mt-1"
                                       @checked($syncMode === 'seleccionadas')>
                                <span>
                                    <span class="block font-semibold">Elegir sucursales</span>
                                    <span class="text-sm text-gray-600">Cambia solo las sucursales marcadas. No cambia el catalogo, el codigo ni las demas sucursales.</span>
                                </span>
                            </label>
                        </div>

                        <div class="mt-4 rounded border bg-white p-3">
                            <div class="mb-2 text-sm font-semibold text-gray-700">
                                Campos a aplicar en las sucursales
                            </div>

                            @php
                                $etiquetasCampos = [
                                    'nombre' => 'Nombre',
                                    'categoria' => 'Categoria',
                                    'laboratorio' => 'Laboratorio',
                                    'costo' => 'Costo',
                                    'precio_venta' => 'Precio de venta',
                                    'stock_minimo' => 'Stock minimo',
                                    'descripcion' => 'Descripcion',
                                    'fecha_vencimiento' => 'Fecha de vencimiento',
                                ];
                            @endphp

                            <div class="grid grid-cols-2 gap-2 md:grid-cols-4">
                                @foreach($etiquetasCampos as $campo => $etiqueta)
                                    <label class="inline-flex items-center gap-2 text-sm">
                                        <input type="checkbox"
                                               name="campos[]"
                                               value="{{ $campo }}"
                                               data-campo="{{ $campo }}"
                                               @checked(in_array($campo, old('campos', []), true))>
                                        <span>{{ $etiqueta }}</span>
                                    </label>
                                @endforeach
                            </div>

                            <p class="mt-2 text-xs text-gray-500">
                                Se marcan solos al modificar un campo. Solo se copia lo marcado.
                            </p>
                        </div>

                        <div class="mt-4 rounded border bg-white p-3">
                            <div class="mb-2 text-sm font-semibold text-gray-700">
                                Sucursales disponibles
                            </div>

                            <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
                                @foreach($sucursales as $sucursal)
                                    <label class="inline-flex items-center gap-2 text-sm">
                                        <input type="checkbox"
                                               name="sucursal_ids[]"
                                               value="{{ $sucursal->id }}"
                                               @checked(in_array($sucursal->id, $selectedSucursalIds, true))>
                                        <span>{{ $sucursal->nombre }}</span>
                                    </label>
                                @endforeach
                            </div>

                            <p class="mt-2 text-xs text-gray-500">
                                Esta seleccion solo aplica cuando eliges "Elegir sucursales". No crea inventario nuevo; solo actualiza el inventario activo existente.
                            </p>
                        </div>
                    </div>

                    <div class="mt-4">
                    @error('confirmo_mismo_producto')
                        <div class="mb-4 rounded border-2 border-red-400 bg-red-50 p-4 text-sm text-red-800">
                            <div class="font-bold mb-1">Verifica que sea el mismo producto</div>
                            <p>{{ $message }}</p>
                            <label class="mt-3 flex items-start gap-2 font-semibold">
                                <input type="checkbox" name="confirmo_mismo_producto" value="1" class="mt-1">
                                <span>Revise los nombres y confirmo que es el mismo producto.</span>
                            </label>
                        </div>
                    @enderror

                    </div>

                    <div class="flex justify-between mt-6">
                        <a href="{{ route('productos.index') }}" class="px-4 py-2 bg-gray-500 text-white rounded">
                            Cancelar
                        </a>

                        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded">
                            Actualizar Producto
                        </button>
                    </div>

                </form>

            </div>

        </div>
    </div>
    <script>
        (function () {
            const inputs = {
                nombre: 'nombre',
                categoria_id: 'categoria',
                laboratorio: 'laboratorio',
                costo: 'costo',
                precio_venta: 'precio_venta',
                stock_minimo: 'stock_minimo',
                descripcion: 'descripcion',
                fecha_vencimiento: 'fecha_vencimiento',
            };

            Object.entries(inputs).forEach(function ([name, campo]) {
                const input = document.querySelector('[name="' + name + '"]');
                const check = document.querySelector('[data-campo="' + campo + '"]');

                if (!input || !check) {
                    return;
                }

                ['input', 'change'].forEach(function (evento) {
                    input.addEventListener(evento, function () {
                        check.checked = true;
                    });
                });
            });
        })();
    </script>
</x-app-layout>
