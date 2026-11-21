<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Detalle de Caja
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow rounded p-6">
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 print:hidden">
                    <div>
                        <h3 class="text-lg font-bold text-gray-800">Resumen de caja</h3>
                        <p class="text-sm text-gray-500">Consulta movimientos, cierre y diferencia registrada.</p>
                    </div>

                    <div class="flex flex-col sm:flex-row gap-2">
                        <a href="{{ route('cajas.index') }}"
                           class="px-4 py-2 rounded text-center"
                           style="background-color: #6b7280; color: white;">
                            Volver
                        </a>

                        <button onclick="window.print()"
                                class="px-4 py-2 rounded"
                                style="background-color: green; color: white;">
                            Imprimir
                        </button>
                    </div>
                </div>

                @if(session('success'))
                    <div class="mb-4 bg-green-100 border border-green-300 text-green-700 p-4 rounded">
                        {{ session('success') }}
                    </div>
                @endif

                @if(session('error'))
                    <div class="mb-4 bg-red-100 border border-red-300 text-red-700 p-4 rounded">
                        {{ session('error') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="mb-4 bg-red-100 border border-red-300 text-red-700 p-4 rounded">
                        <ul class="list-disc list-inside">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
                    <div>
                        <strong>Usuario:</strong><br>
                        {{ $caja->usuario->name ?? 'Usuario eliminado' }}
                    </div>

                    <div>
                        <strong>Sucursal:</strong><br>
                        {{ $caja->sucursal->nombre ?? 'Sucursal eliminada' }}
                    </div>

                    <div>
                        <strong>Fecha apertura:</strong><br>
                        {{ $caja->fecha_apertura ? $caja->fecha_apertura->timezone(config('app.timezone'))->format('d/m/Y H:i') : '-' }}
                    </div>

                    <div>
                        <strong>Fecha cierre:</strong><br>
                        {{ $caja->fecha_cierre ? $caja->fecha_cierre->timezone(config('app.timezone'))->format('d/m/Y H:i') : '-' }}
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-5 gap-4 mb-6">
                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Apertura</div>
                        <div class="text-xl font-bold">Q {{ number_format($caja->monto_apertura, 2) }}</div>
                    </div>

                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Ventas</div>
                        <div class="text-xl font-bold">Q {{ number_format($ventas, 2) }}</div>
                    </div>

                    <div class="p-4 bg-red-50 rounded">
                        <div class="text-sm text-red-600">Egresos</div>
                        <div class="text-xl font-bold text-red-700">Q {{ number_format($egresos, 2) }}</div>
                    </div>

                    <div class="p-4 bg-emerald-50 rounded">
                        <div class="text-sm text-emerald-700">Transferencias</div>
                        <div class="text-xl font-bold text-emerald-800">Q {{ number_format($transferencias, 2) }}</div>
                    </div>

                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Cierre</div>
                        <div class="text-xl font-bold">
                            {{ $caja->monto_cierre !== null ? 'Q '.number_format($caja->monto_cierre, 2) : '-' }}
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Sistema</div>
                        <div class="text-xl font-bold">Q {{ number_format($totalSistema, 2) }}</div>
                    </div>

                    <div class="p-4 bg-gray-100 rounded">
                        <div class="text-sm text-gray-500">Diferencia</div>
                        <div class="text-xl font-bold">Q {{ number_format($diferencia, 2) }}</div>
                    </div>
                </div>

                <h3 class="font-bold text-lg mb-3">Movimientos</h3>

                <div class="overflow-x-auto">
                    <table class="w-full border text-sm">
                        <thead>
                            <tr class="bg-gray-100">
                                <th class="p-2 border">Tipo</th>
                                <th class="p-2 border">Monto</th>
                                <th class="p-2 border">Referencia</th>
                                <th class="p-2 border">Descripción</th>
                                <th class="p-2 border">Usuario</th>
                                <th class="p-2 border">Fecha</th>
                                @if($caja->estado === 'ABIERTA')
                                    <th class="p-2 border print:hidden">Acciones</th>
                                @endif
                            </tr>
                        </thead>

                        <tbody>
                            @forelse($caja->movimientos as $movimiento)
                                <tr @class(['bg-gray-50 text-gray-400 line-through' => $movimiento->estaAnulada()])>
                                    <td class="p-2 border">{{ $movimiento->tipo }}@if($movimiento->estaAnulada()) <span class="text-red-600 font-bold" style="text-decoration: none; display: inline-block;">ANULADA</span>@endif</td>
                                    <td class="p-2 border">Q {{ number_format($movimiento->monto, 2) }}</td>
                                    <td class="p-2 border">{{ $movimiento->referencia ?? '-' }}</td>
                                    <td class="p-2 border">
                                        {{ $movimiento->descripcion ?? '-' }}
                                        @if($movimiento->estaAnulada())
                                            <div class="text-xs text-red-700" style="text-decoration: none;">Anulada por {{ $movimiento->anulador->name ?? '-' }}: {{ $movimiento->motivo_anulacion }}</div>
                                        @endif
                                        @if($movimiento->ediciones->isNotEmpty())
                                            <div class="text-xs text-amber-700">Editada {{ $movimiento->ediciones->count() }} {{ $movimiento->ediciones->count() === 1 ? 'vez' : 'veces' }}</div>
                                        @endif
                                    </td>
                                    <td class="p-2 border">{{ $movimiento->usuario->name ?? '-' }}</td>
                                    <td class="p-2 border">
                                        @php($fechaMovimiento = $movimiento->fecha_movimiento ?? $movimiento->created_at)
                                        {{ $fechaMovimiento ? $fechaMovimiento->timezone(config('app.timezone'))->format('d/m/Y H:i') : '-' }}
                                    </td>
                                    @if($caja->estado === 'ABIERTA')
                                        <td class="p-2 border print:hidden">
                                            @if($movimiento->esTransferenciaEditable())
                                                <a href="{{ route('cajas.transferencia.edit', [$caja, $movimiento]) }}" class="text-blue-600 font-bold">Editar</a>

                                                <details class="mt-1">
                                                    <summary class="cursor-pointer text-red-600 font-bold">Anular</summary>
                                                    <form method="POST" action="{{ route('cajas.transferencia.anular', [$caja, $movimiento]) }}" class="mt-1 flex flex-col gap-1">
                                                        @csrf
                                                        <input type="text" name="motivo_anulacion" required minlength="5" maxlength="500"
                                                               placeholder="Motivo (minimo 5 caracteres)"
                                                               class="border-gray-300 rounded text-xs">
                                                        <button type="submit"
                                                                onclick="return confirm('¿Anular esta transferencia? El efectivo volvera al disponible de la caja.')"
                                                                class="px-2 py-1 rounded text-xs"
                                                                style="background-color: #b91c1c; color: white;">
                                                            Confirmar anulacion
                                                        </button>
                                                    </form>
                                                </details>
                                            @else
                                                -
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="p-4 text-center text-gray-500">
                                        No hay movimientos registrados.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </div>
</x-app-layout>
