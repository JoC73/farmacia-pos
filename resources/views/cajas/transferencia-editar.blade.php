<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Editar Transferencia a Jefe
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow rounded p-6">
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h3 class="text-lg font-bold text-gray-800">Editar transferencia</h3>
                        <p class="text-sm text-gray-500">
                            Puedes corregirla mientras la caja siga abierta. Cada cambio queda guardado en el historial.
                        </p>
                    </div>

                    <a href="{{ route('cajas.show', $caja) }}"
                       class="px-4 py-2 rounded text-center"
                       style="background-color: #6b7280; color: white;">
                        Volver
                    </a>
                </div>

                @if ($errors->any())
                    <div class="mb-4 bg-red-100 border border-red-300 text-red-700 p-4 rounded">
                        <ul class="list-disc list-inside">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="mb-6 grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Caja</div>
                        <div class="font-bold">#{{ $caja->id }}</div>
                    </div>

                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Sucursal</div>
                        <div class="font-bold">{{ $caja->sucursal->nombre ?? '-' }}</div>
                    </div>

                    <div class="p-4 bg-emerald-50 rounded">
                        <div class="text-sm text-emerald-700">Monto maximo permitido</div>
                        <div class="text-xl font-bold text-emerald-800">Q {{ number_format($maximo, 2) }}</div>
                    </div>
                </div>

                <form method="POST" action="{{ route('cajas.transferencia.update', [$caja, $movimiento]) }}">
                    @csrf
                    @method('PUT')

                    <div class="mb-4">
                        <label class="block font-medium mb-1">No. de boleta, recibo o referencia</label>
                        <input type="text"
                               name="referencia"
                               value="{{ old('referencia', $movimiento->referencia) }}"
                               class="w-full border-gray-300 rounded"
                               required>
                    </div>

                    <div class="mb-4">
                        <label class="block font-medium mb-1">Fecha de transferencia</label>
                        <input type="datetime-local"
                               name="fecha_movimiento"
                               value="{{ old('fecha_movimiento', ($movimiento->fecha_movimiento ?? $movimiento->created_at)->timezone(config('app.timezone'))->format('Y-m-d\TH:i')) }}"
                               class="w-full border-gray-300 rounded"
                               required>
                    </div>

                    <div class="mb-4">
                        <label class="block font-medium mb-1">Monto a transferir</label>
                        <input type="number"
                               step="0.01"
                               min="0.01"
                               max="{{ number_format($maximo, 2, '.', '') }}"
                               name="monto"
                               value="{{ old('monto', number_format((float) $movimiento->monto, 2, '.', '')) }}"
                               class="w-full border-gray-300 rounded"
                               required>
                    </div>

                    <div class="mb-4">
                        <label class="block font-medium mb-1">Observacion</label>
                        <textarea name="descripcion"
                                  rows="3"
                                  class="w-full border-gray-300 rounded">{{ old('descripcion', $movimiento->descripcion) }}</textarea>
                    </div>

                    <div class="mt-6 flex gap-3">
                        <a href="{{ route('cajas.show', $caja) }}"
                           class="px-4 py-2 rounded"
                           style="background-color: gray; color: white;">
                            Cancelar
                        </a>

                        <button type="submit"
                                class="px-4 py-2 rounded"
                                style="background-color: #047857; color: white;">
                            Guardar cambios
                        </button>
                    </div>
                </form>

                <div class="mt-8">
                    <h4 class="font-bold text-gray-800 mb-2">Historial de cambios</h4>

                    <div class="overflow-x-auto border border-gray-200 rounded">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="bg-gray-100">
                                    <th class="p-2 border-b text-left">Fecha del cambio</th>
                                    <th class="p-2 border-b text-left">Usuario</th>
                                    <th class="p-2 border-b text-right">Monto anterior</th>
                                    <th class="p-2 border-b text-right">Monto nuevo</th>
                                    <th class="p-2 border-b text-left">Referencia anterior</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($movimiento->ediciones as $edicion)
                                    <tr>
                                        <td class="p-2 border-b whitespace-nowrap">{{ $edicion->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td>
                                        <td class="p-2 border-b">{{ $edicion->usuario->name ?? '-' }}</td>
                                        <td class="p-2 border-b text-right whitespace-nowrap">Q {{ number_format($edicion->monto_anterior, 2) }}</td>
                                        <td class="p-2 border-b text-right whitespace-nowrap">Q {{ number_format($edicion->monto_nuevo, 2) }}</td>
                                        <td class="p-2 border-b">{{ $edicion->referencia_anterior ?? '-' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="p-4 text-center text-gray-500">Esta transferencia no ha sido editada.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
