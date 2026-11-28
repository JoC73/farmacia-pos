<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Productos desactivados
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
            <div class="mb-4">
                <a href="{{ route('productos.index') }}" class="rounded bg-gray-500 px-4 py-2 text-white">Volver</a>
            </div>

            <div class="bg-white shadow rounded p-4 overflow-x-auto">
                <table class="w-full min-w-[640px] border text-sm">
                    <thead>
                        <tr class="bg-gray-100 text-left">
                            <th class="p-2 border">Sucursal</th>
                            <th class="p-2 border">Codigo</th>
                            <th class="p-2 border">Producto</th>
                            <th class="p-2 border text-right">Existencia</th>
                            <th class="p-2 border">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($inventarios as $inventario)
                            <tr>
                                <td class="p-2 border">{{ $inventario->sucursal->nombre ?? '-' }}</td>
                                <td class="p-2 border">{{ $inventario->producto->codigo_barra ?? '-' }}</td>
                                <td class="p-2 border">{{ $inventario->nombre_mostrado }}</td>
                                <td class="p-2 border text-right">{{ $inventario->existencia }}</td>
                                <td class="p-2 border">
                                    <a href="{{ route('productos.sucursales', $inventario->producto_id) }}" class="text-blue-600 font-bold">
                                        Reactivar
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="p-4 text-center text-gray-500">No hay productos desactivados.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4">{{ $inventarios->links() }}</div>
        </div>
    </div>
</x-app-layout>
