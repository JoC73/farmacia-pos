<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Estado del producto por sucursal
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow rounded p-6">
                @if (session('success'))
                    <div class="mb-4 rounded border border-green-300 bg-green-100 p-4 text-green-700">
                        {{ session('success') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="mb-4 rounded border border-red-300 bg-red-100 p-4 text-red-700">
                        {{ $errors->first() }}
                    </div>
                @endif

                <p class="mb-4 text-sm text-gray-600">
                    Codigo <strong>{{ $producto->codigo_barra }}</strong>.
                    Desactivar solo oculta el producto en las sucursales que marques. Se conservan sus existencias e historial.
                </p>

                <form method="POST" action="{{ route('productos.sucursales.update', $producto) }}">
                    @csrf
                    @method('PATCH')

                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[560px] border text-sm">
                            <thead>
                                <tr class="bg-gray-100 text-left">
                                    <th class="p-2 border">Elegir</th>
                                    <th class="p-2 border">Sucursal</th>
                                    <th class="p-2 border">Nombre en la sucursal</th>
                                    <th class="p-2 border text-right">Precio</th>
                                    <th class="p-2 border text-right">Existencia</th>
                                    <th class="p-2 border">Estado</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($inventarios as $inventario)
                                    @php
                                        $activo = $inventario->activo && $producto->estado;
                                    @endphp
                                    <tr>
                                        <td class="p-2 border text-center">
                                            <input type="checkbox"
                                                   name="sucursal_ids[]"
                                                   value="{{ $inventario->sucursal_id }}"
                                                   @checked($inventarios->count() === 1)>
                                        </td>
                                        <td class="p-2 border">{{ $inventario->sucursal->nombre ?? '-' }}</td>
                                        <td class="p-2 border">{{ $inventario->nombre_mostrado }}</td>
                                        <td class="p-2 border text-right whitespace-nowrap">Q {{ number_format($inventario->precio_venta_mostrado, 2) }}</td>
                                        <td class="p-2 border text-right">{{ $inventario->existencia }}</td>
                                        <td class="p-2 border font-semibold {{ $activo ? 'text-green-700' : 'text-red-700' }}">
                                            {{ $activo ? 'Activo' : 'Desactivado' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-6 flex flex-wrap gap-3">
                        <a href="{{ route('productos.index') }}" class="rounded bg-gray-500 px-4 py-2 text-white">
                            Volver
                        </a>
                        <button type="submit" name="accion" value="desactivar"
                                onclick="return confirm('¿Desactivar el producto en las sucursales marcadas?')"
                                class="rounded px-4 py-2" style="background-color: #b91c1c; color: white;">
                            Desactivar en las marcadas
                        </button>
                        <button type="submit" name="accion" value="activar"
                                class="rounded px-4 py-2" style="background-color: #047857; color: white;">
                            Activar en las marcadas
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
