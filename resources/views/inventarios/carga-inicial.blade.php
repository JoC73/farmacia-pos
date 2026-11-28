<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-lg sm:text-xl text-gray-800 leading-tight">
            Carga Inicial Masiva
        </h2>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            @if (session('error'))
                <div class="rounded bg-red-100 p-4 text-sm text-red-800">
                    {{ session('error') }}
                </div>
            @endif

            @if ($importErrors->isNotEmpty())
                <div class="rounded bg-red-100 p-4 text-sm text-red-800">
                    <div class="font-semibold mb-2">Revisa el archivo antes de continuar:</div>
                    <ul class="list-disc pl-5 space-y-1">
                        @foreach ($importErrors as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="bg-white shadow rounded p-4 sm:p-6 border-l-4 border-indigo-500">
                <h3 class="font-bold text-gray-800 mb-2">
                    Importacion inicial de productos por sucursal
                </h3>

                <p class="text-sm text-gray-600">
                    Este modulo premium permite crear productos nuevos desde Excel y actualizar los datos operativos
                    de la sucursal seleccionada: nombre, categoria, laboratorio, costo, precio, stock minimo,
                    existencia y fecha de vencimiento. Los productos existentes no modifican sus datos globales ni
                    afectan otras sucursales durante la carga. Las celdas vacias conservan el valor actual y,
                    si el costo o el precio cambian, tu eliges cual queda.
                </p>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="bg-white shadow rounded p-4 sm:p-6">
                    <h3 class="font-bold text-gray-800 mb-2">
                        1. Descargar plantilla
                    </h3>

                    <p class="text-sm text-gray-600 mb-4">
                        Llena los productos que deseas crear o cargar en inventario. El codigo de barra es opcional,
                        pero ayuda a reconocer productos existentes sin cambiar su nombre global.
                    </p>

                    <a href="{{ route('inventarios.carga-inicial.plantilla') }}"
                       class="inline-flex rounded bg-blue-600 px-4 py-2 text-white">
                        Descargar Excel
                    </a>
                </div>

                <div class="bg-white shadow rounded p-4 sm:p-6">
                    <h3 class="font-bold text-gray-800 mb-2">
                        2. Subir archivo
                    </h3>

                    <form method="POST" action="{{ route('inventarios.carga-inicial.preview') }}" enctype="multipart/form-data" class="space-y-4">
                        @csrf

                        <div>
                            <label class="block text-sm font-medium text-gray-700">
                                Sucursales a afectar
                            </label>

                            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                                @foreach ($sucursales as $sucursal)
                                    <label class="flex items-center gap-2 rounded border border-gray-200 p-2 text-sm">
                                        <input type="checkbox"
                                               name="sucursal_ids[]"
                                               value="{{ $sucursal->id }}"
                                               @checked(in_array($sucursal->id, $selectedSucursales ?? [], true))
                                               class="rounded border-gray-300">
                                        <span>{{ $sucursal->nombre }}</span>
                                    </label>
                                @endforeach
                            </div>

                            <p class="mt-1 text-xs text-gray-500">
                                La existencia del Excel se aplicara solo a las sucursales seleccionadas. No se tocaran
                                inventarios de otras sucursales.
                            </p>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700">
                                Modo de carga
                            </label>

                            <div class="mt-2 grid gap-2">
                                <label class="rounded border border-gray-200 p-3 text-sm">
                                    <div class="flex items-start gap-2">
                                        <input type="radio"
                                               name="modo_carga"
                                               value="actualizar"
                                               @checked(($modoCarga ?? 'actualizar') === 'actualizar')
                                               class="mt-1 border-gray-300">
                                        <div>
                                            <div class="font-semibold text-gray-800">Actualizar productos del Excel</div>
                                            <div class="text-xs text-gray-500">
                                                Solo actualiza o crea lo que viene en el archivo. Lo que no venga se conserva.
                                            </div>
                                        </div>
                                    </div>
                                </label>

                                <label class="rounded border border-amber-200 bg-amber-50 p-3 text-sm">
                                    <div class="flex items-start gap-2">
                                        <input type="radio"
                                               name="modo_carga"
                                               value="reemplazar"
                                               @checked(($modoCarga ?? 'actualizar') === 'reemplazar')
                                               class="mt-1 border-gray-300">
                                        <div>
                                            <div class="font-semibold text-amber-900">Reemplazar inventario de la sucursal</div>
                                            <div class="text-xs text-amber-800">
                                                Recomendado para inventario fisico. Los productos que no vengan en el Excel se ocultaran solo en esa sucursal y quedaran con existencia 0. No borra ventas, cajas ni historial.
                                            </div>
                                        </div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700">
                                Archivo Excel
                            </label>

                            <input name="archivo" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required class="mt-1 block w-full text-sm">
                        </div>

                        <button type="submit" class="inline-flex rounded bg-slate-800 px-4 py-2 text-white">
                            Validar archivo
                        </button>
                    </form>
                </div>
            </div>

            @if ($previewRows->isNotEmpty() && $importErrors->isEmpty())
                <div class="bg-white shadow rounded p-4 sm:p-6">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-4">
                        <div>
                            <h3 class="font-bold text-gray-800">
                                Vista previa
                            </h3>
                            <p class="text-sm text-gray-600">
                                Revisa los productos antes de aplicar la carga inicial en {{ count($selectedSucursales ?? []) }} sucursal(es).
                            </p>
                        </div>

                        <form method="POST" action="{{ route('inventarios.carga-inicial.confirmar') }}" id="form-confirmar-carga">
                            @csrf
                            @foreach (($selectedSucursales ?? []) as $sucursalId)
                                <input type="hidden" name="sucursal_ids[]" value="{{ $sucursalId }}">
                            @endforeach
                            <input type="hidden" name="modo_carga" value="{{ $modoCarga ?? 'actualizar' }}">
                            <input type="hidden" name="preview_token" value="{{ $previewToken }}">
                            <input type="hidden" name="decisiones" id="decisiones" value="[]">

                            <button type="submit"
                                    onclick="return confirm('{{ ($modoCarga ?? 'actualizar') === 'reemplazar' ? 'Vas a reemplazar el inventario de la sucursal seleccionada. Los productos que no vengan en el Excel se ocultaran solo en esa sucursal. Deseas continuar?' : 'Deseas aplicar esta carga inicial masiva?' }}')"
                                    class="rounded bg-green-600 px-4 py-2 text-white">
                                Confirmar carga
                            </button>
                        </form>
                    </div>

                    <div class="mb-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                        Cuando el costo o el precio son distintos, <strong>se mantiene el actual</strong>
                        salvo que marques "Usar Excel". Un producto nuevo en la sucursal toma los datos del Excel.
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button type="button" data-marcar-todo="1" class="rounded bg-slate-800 px-3 py-1 text-white">Usar todo del Excel</button>
                            <button type="button" data-marcar-todo="0" class="rounded bg-gray-500 px-3 py-1 text-white">Mantener todo lo actual</button>
                        </div>
                    </div>

                    @php
                        $totalConflictos = $previewRows->sum(fn ($fila) => collect($fila['sucursales'])->whereNotNull('conflicto')->count());
                    @endphp

                    @if ($totalConflictos > 0)
                        <div class="mb-4 rounded border-2 border-red-400 bg-red-50 p-3 text-sm text-red-800">
                            <div class="font-bold">{{ $totalConflictos }} aviso(s): el codigo ya existe con un nombre distinto</div>
                            <p class="mt-1">
                                Revisa cada uno. Si <strong>es el mismo producto</strong> escrito de otra forma, confirmalo.
                                Si <strong>es un producto distinto</strong>, no confirmes: en el Excel usa el codigo que ese producto ya tiene en la sucursal,
                                o un codigo sin usar si todavia no existe en ella. El sistema no permite duplicarlo. No se guarda nada mientras falte una confirmacion.
                            </p>
                            <button type="button" data-confirmar-nombres class="mt-2 rounded px-3 py-1" style="background-color: #b91c1c; color: white;">
                                Ya revise todos: son los mismos productos
                            </button>
                        </div>
                    @endif

                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[980px] border text-sm">
                            <thead>
                                <tr class="bg-gray-100">
                                    <th class="p-2 border text-left">Producto</th>
                                    <th class="p-2 border text-left">Sucursal</th>
                                    <th class="p-2 border text-left">Costo</th>
                                    <th class="p-2 border text-left">Precio</th>
                                    <th class="p-2 border text-left">Existencia</th>
                                    <th class="p-2 border text-left">Vence</th>
                                    <th class="p-2 border text-left">Otros cambios</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($previewRows->values() as $indice => $row)
                                    @foreach ($row['sucursales'] as $comparacion)
                                        @php
                                            $actual = $comparacion['actual'];
                                            $formatoFecha = fn ($fecha) => $fecha ? \Carbon\Carbon::parse($fecha)->format('d/m/Y') : 'Sin fecha';
                                            $otros = [];

                                            if ($actual) {
                                                $etiquetas = [
                                                    'nombre' => 'Nombre',
                                                    'categoria' => 'Categoria',
                                                    'laboratorio' => 'Laboratorio',
                                                    'stock_minimo' => 'Stock min.',
                                                    'descripcion' => 'Descripcion',
                                                ];

                                                foreach ($etiquetas as $campo => $etiqueta) {
                                                    if ($row[$campo] !== null && $row[$campo] !== '' && (string) $row[$campo] !== (string) $actual[$campo]) {
                                                        $otros[] = $etiqueta . ': ' . ($actual[$campo] === '' ? '(vacio)' : $actual[$campo]) . ' -> ' . $row[$campo];
                                                    }
                                                }
                                            }
                                        @endphp
                                        <tr class="align-top">
                                            <td class="p-2 border">
                                                <div class="font-semibold">{{ $row['nombre'] }}</div>
                                                <div class="text-xs text-gray-500">
                                                    {{ $row['codigo_barra'] }}
                                                    @if($row['codigo_generado']) (generado) @endif
                                                </div>
                                                @if($row['nombre_catalogo_diferente'] ?? false)
                                                    <div class="mt-1 text-xs text-amber-700">
                                                        Catalogo: {{ $row['nombre_catalogo'] }}. Verifica que sea el mismo producto.
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="p-2 border">
                                                {{ $comparacion['sucursal'] }}
                                                <div class="text-xs {{ $actual ? 'text-gray-500' : 'text-green-700 font-semibold' }}">
                                                    @if(! $actual)
                                                        Nuevo en la sucursal
                                                    @elseif(! $actual['activo'])
                                                        Desactivado: se reactivara
                                                    @else
                                                        Ya existe
                                                    @endif
                                                </div>
                                                @if ($comparacion['conflicto'])
                                                    <div class="mt-2 rounded border border-red-300 bg-red-50 p-2 text-xs text-red-800">
                                                        <div class="font-bold">Nombre distinto</div>
                                                        <div>Registrado: {{ $comparacion['conflicto'] }}</div>
                                                        <div>Excel: {{ $row['nombre'] }}</div>
                                                        <label class="mt-1 inline-flex items-center gap-1 font-semibold">
                                                            <input type="checkbox" data-conflicto data-decision="{{ $indice }}|{{ $comparacion['sucursal_id'] }}|mismo">
                                                            Es el mismo producto
                                                        </label>
                                                    </div>
                                                @endif
                                            </td>
                                            @foreach (['costo', 'precio_venta'] as $campo)
                                                <td class="p-2 border whitespace-nowrap">
                                                    @if (! $actual)
                                                        Excel: <strong>Q {{ number_format($row[$campo], 2) }}</strong>
                                                    @else
                                                        <div>Actual: Q {{ number_format($actual[$campo], 2) }}</div>
                                                        @if ($row[$campo] === null)
                                                            <div class="text-xs text-gray-500">Celda vacia: se conserva</div>
                                                        @elseif (round($row[$campo], 2) === round($actual[$campo], 2))
                                                            <div class="text-xs text-gray-500">Excel: sin cambio</div>
                                                        @else
                                                            <div class="font-semibold text-amber-800">Excel: Q {{ number_format($row[$campo], 2) }}</div>
                                                            <label class="mt-1 inline-flex items-center gap-1 text-xs">
                                                                <input type="checkbox" data-decision="{{ $indice }}|{{ $comparacion['sucursal_id'] }}|{{ $campo }}">
                                                                Usar Excel
                                                            </label>
                                                        @endif
                                                    @endif
                                                </td>
                                            @endforeach
                                            <td class="p-2 border whitespace-nowrap">
                                                @if (! $actual)
                                                    {{ $row['existencia_inicial'] ?? 0 }}
                                                @elseif ($row['existencia_inicial'] === null)
                                                    {{ $actual['existencia'] }} (se conserva)
                                                @else
                                                    {{ $actual['existencia'] }} -> <strong>{{ $row['existencia_inicial'] }}</strong>
                                                @endif
                                            </td>
                                            <td class="p-2 border whitespace-nowrap">
                                                @if (! $actual)
                                                    {{ $formatoFecha($row['fecha_vencimiento']) }}
                                                @elseif (! $row['fecha_vencimiento'])
                                                    {{ $formatoFecha($actual['fecha_vencimiento']) }} (se conserva)
                                                @else
                                                    {{ $formatoFecha($actual['fecha_vencimiento']) }} -> <strong>{{ $formatoFecha($row['fecha_vencimiento']) }}</strong>
                                                @endif
                                            </td>
                                            <td class="p-2 border text-xs">
                                                @forelse ($otros as $otro)
                                                    <div>{{ $otro }}</div>
                                                @empty
                                                    -
                                                @endforelse
                                            </td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                    (function () {
                        const casillas = () => Array.from(document.querySelectorAll('[data-decision]'));

                        const conflictos = () => Array.from(document.querySelectorAll('[data-conflicto]'));

                        document.querySelector('[data-confirmar-nombres]')?.addEventListener('click', function () {
                            if (window.confirm('Vas a confirmar ' + conflictos().length + ' nombres distintos como el mismo producto. Si alguno es otro medicamento, quedaran mezclados. ¿Continuar?')) {
                                conflictos().forEach(function (casilla) {
                                    casilla.checked = true;
                                });
                            }
                        });

                        document.querySelectorAll('[data-marcar-todo]').forEach(function (boton) {
                            boton.addEventListener('click', function () {
                                // Los botones de precios nunca confirman nombres.
                                casillas().filter((c) => ! c.hasAttribute('data-conflicto')).forEach(function (casilla) {
                                    casilla.checked = boton.dataset.marcarTodo === '1';
                                });
                            });
                        });

                        // Un solo campo: evita el limite de variables de PHP en archivos grandes.
                        document.getElementById('form-confirmar-carga').addEventListener('submit', function (evento) {
                            const pendientes = conflictos().filter((c) => ! c.checked);

                            if (pendientes.length > 0) {
                                evento.preventDefault();
                                window.alert('Faltan ' + pendientes.length + ' confirmaciones de nombres distintos. No se guardo nada.');
                                pendientes[0].scrollIntoView({ block: 'center' });
                                return;
                            }

                            document.getElementById('decisiones').value = JSON.stringify(
                                casillas().filter((c) => c.checked).map((c) => c.dataset.decision)
                            );
                        });
                    })();
                </script>
            @endif

        </div>
    </div>
</x-app-layout>
