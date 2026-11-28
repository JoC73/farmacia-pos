<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Support\CodigoCompartido;
use DateTimeInterface;
use InvalidArgumentException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

class CargaInicialProductoController extends Controller
{
    public function index()
    {
        return view('inventarios.carga-inicial', [
            'sucursales' => $this->sucursales(),
            'previewRows' => collect(),
            'importErrors' => collect(),
            'selectedSucursales' => [],
            'modoCarga' => 'actualizar',
            'previewToken' => null,
        ]);
    }

    public function download()
    {
        $filename = 'plantilla-carga-inicial-productos.xlsx';
        $path = storage_path('app/' . $filename);
        $writer = new XlsxWriter();

        $writer->openToFile($path);
        $writer->addRow(Row::fromValues([
            'codigo_barra',
            'nombre',
            'categoria',
            'laboratorio',
            'costo',
            'precio_venta',
            'stock_minimo',
            'fecha_vencimiento',
            'existencia_inicial',
            'descripcion',
        ]));
        $writer->addRow(Row::fromValues([
            '',
            'Acetaminofen 500mg',
            'Analgesicos',
            'Generico',
            0.50,
            1.25,
            10,
            '2027-12-31',
            100,
            'La existencia se aplicara a las sucursales seleccionadas.',
        ]));
        $writer->close();

        return response()
            ->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    public function preview(Request $request)
    {
        $data = $request->validate([
            'sucursal_ids' => ['required', 'array', 'min:1'],
            'sucursal_ids.*' => ['required', 'integer', 'exists:sucursales,id'],
            'modo_carga' => ['required', 'in:actualizar,reemplazar'],
            'archivo' => ['required', 'file', 'mimes:xlsx', 'max:4096'],
        ]);

        $sucursalIds = $this->normalizeSucursalIds($data['sucursal_ids']);
        $this->authorizeSucursalesAccess($sucursalIds);
        $modoCarga = $data['modo_carga'];

        if ($modoCarga === 'reemplazar' && count($sucursalIds) !== 1) {
            return view('inventarios.carga-inicial', [
                'sucursales' => $this->sucursales(),
                'previewRows' => collect(),
                'importErrors' => collect([
                    'El modo reemplazar inventario solo permite seleccionar una sucursal por carga.',
                ]),
                'selectedSucursales' => $sucursalIds,
                'modoCarga' => $modoCarga,
                'previewToken' => null,
            ]);
        }

        try {
            [$previewRows, $importErrors] = $this->parseXlsx(
                $request->file('archivo')->getRealPath()
            );

            if ($importErrors->isEmpty()) {
                [$previewRows, $importErrors] = $this->compararConSucursales($previewRows->values(), $sucursalIds);
            }
        } catch (\Throwable $exception) {
            report($exception);

            $previewRows = collect();
            $importErrors = collect([
                'No se pudo leer el archivo Excel. Verifica que uses la plantilla oficial y que las fechas esten en formato valido.',
            ]);
        }

        $previewToken = null;

        if ($previewRows->isNotEmpty() && $importErrors->isEmpty()) {
            $previewRows = $this->assignMissingCodes($previewRows);
            $previewToken = (string) Str::uuid();

            session([
                "carga_inicial_productos.{$previewToken}" => [
                    'sucursal_ids' => $sucursalIds,
                    'modo_carga' => $modoCarga,
                    'rows' => $previewRows->values()->all(),
                ],
            ]);
        }

        return view('inventarios.carga-inicial', [
            'sucursales' => $this->sucursales(),
            'previewRows' => $previewRows,
            'importErrors' => $importErrors,
            'selectedSucursales' => $sucursalIds,
            'modoCarga' => $modoCarga,
            'previewToken' => $previewToken,
        ]);
    }

    public function confirm(Request $request)
    {
        $data = $request->validate([
            'sucursal_ids' => ['required', 'array', 'min:1'],
            'sucursal_ids.*' => ['required', 'integer', 'exists:sucursales,id'],
            'modo_carga' => ['required', 'in:actualizar,reemplazar'],
            'preview_token' => ['required', 'string'],
            'decisiones' => ['nullable', 'json'],
        ]);

        // Cada elemento "fila|sucursal|campo" significa "usar el valor del Excel".
        // Lo que no venga en la lista conserva el valor actual de la sucursal.
        $usarExcel = array_flip(array_filter(
            (array) json_decode($data['decisiones'] ?? '[]', true),
            'is_string'
        ));

        $sucursalIds = $this->normalizeSucursalIds($data['sucursal_ids']);
        $this->authorizeSucursalesAccess($sucursalIds);
        $modoCarga = $data['modo_carga'];

        if ($modoCarga === 'reemplazar' && count($sucursalIds) !== 1) {
            return redirect()
                ->route('inventarios.carga-inicial')
                ->with('error', 'El modo reemplazar inventario solo permite una sucursal por carga.');
        }

        $preview = session()->pull("carga_inicial_productos.{$data['preview_token']}");

        if (!$preview
            || $this->normalizeSucursalIds($preview['sucursal_ids'] ?? []) !== $sucursalIds
            || ($preview['modo_carga'] ?? null) !== $modoCarga) {
            return redirect()
                ->route('inventarios.carga-inicial')
                ->with('error', 'La vista previa expiro. Vuelve a validar el archivo antes de confirmar.');
        }

        $rows = collect($preview['rows']);

        if ($rows->isEmpty()) {
            return redirect()
                ->route('inventarios.carga-inicial')
                ->with('error', 'No hay productos para importar.');
        }

        $creados = 0;
        $existentes = 0;
        $inventariosActualizados = 0;
        $inventariosOcultados = 0;
        $movimientos = 0;

        DB::transaction(function () use ($rows, $sucursalIds, $modoCarga, $usarExcel, &$creados, &$existentes, &$inventariosActualizados, &$inventariosOcultados, &$movimientos) {
            $productIdsInFile = collect();

            Sucursal::whereIn('id', $sucursalIds)->orderBy('id')->lockForUpdate()->get();

            // Respaldo de la pantalla, con los datos actuales: si algo no pasa,
            // no se guarda nada de la carga.
            $this->validarCargaAntesDeGuardar($rows->values(), $sucursalIds, $usarExcel);

            foreach ($rows->values() as $indice => $row) {
                $producto = $this->findExistingProduct($row['codigo_barra'], $row['nombre'], $row['laboratorio']);

                if ($producto) {
                    $existentes++;
                } else {
                    $categoria = null;

                    if ($row['categoria']) {
                        $categoria = $this->resolveCategory($row['categoria']);
                    }

                    $producto = Producto::create([
                        'categoria_id' => $categoria?->id,
                        'codigo_barra' => $row['codigo_barra'],
                        'nombre' => $row['nombre'],
                        'laboratorio' => $row['laboratorio'],
                        'costo' => $row['costo'],
                        'precio_venta' => $row['precio_venta'],
                        'stock_minimo' => $row['stock_minimo'] ?? 5,
                        'fecha_vencimiento' => $row['fecha_vencimiento'],
                        'descripcion' => $row['descripcion'],
                        'estado' => true,
                    ]);
                    $creados++;
                }

                $producto->restaurarEnCatalogo();

                $productIdsInFile->push($producto->id);

                foreach ($sucursalIds as $sucursalId) {
                    $inventario = Inventario::where('producto_id', $producto->id)
                        ->where('sucursal_id', $sucursalId)
                        ->lockForUpdate()
                        ->first();

                    if (! $inventario) {
                        $inventario = $this->crearInventarioDesdeFila($producto, $sucursalId, $row);
                        $existenciaAnterior = 0;
                        $existenciaNueva = (int) $inventario->existencia;
                        $inventariosActualizados++;
                    } else {
                        $existenciaAnterior = (int) $inventario->existencia;

                        $inventario->fill($this->cambiosParaInventario($row, $indice, $sucursalId, $usarExcel));

                        if ($inventario->isDirty()) {
                            $inventario->save();
                            $inventariosActualizados++;
                        }

                        $existenciaNueva = (int) $inventario->existencia;
                    }

                    if ($existenciaNueva !== $existenciaAnterior) {

                        MovimientoInventario::create([
                            'producto_id' => $producto->id,
                            'sucursal_id' => $sucursalId,
                            'user_id' => auth()->id(),
                            'tipo_movimiento' => $existenciaNueva >= $existenciaAnterior ? 'AJUSTE_ENTRADA' : 'AJUSTE_SALIDA',
                            'cantidad' => abs($existenciaNueva - $existenciaAnterior),
                            'existencia_anterior' => $existenciaAnterior,
                            'existencia_nueva' => $existenciaNueva,
                            'referencia' => 'Carga inicial masiva',
                            'observacion' => 'Carga inicial masiva de productos multi-sucursal',
                        ]);

                        $movimientos++;
                    }
                }
            }

            if ($modoCarga === 'reemplazar') {
                $sucursalId = $sucursalIds[0];
                $productIdsInFile = $productIdsInFile->unique()->values();

                $inventariosFueraDelArchivo = Inventario::where('sucursal_id', $sucursalId)
                    ->where('activo', true)
                    ->when($productIdsInFile->isNotEmpty(), fn ($query) => $query->whereNotIn('producto_id', $productIdsInFile))
                    ->get();

                foreach ($inventariosFueraDelArchivo as $inventario) {
                    $existenciaAnterior = (int) $inventario->existencia;

                    $inventario->update([
                        'activo' => false,
                        'existencia' => 0,
                    ]);

                    $inventariosOcultados++;
                    $inventariosActualizados++;

                    if ($existenciaAnterior > 0) {
                        MovimientoInventario::create([
                            'producto_id' => $inventario->producto_id,
                            'sucursal_id' => $sucursalId,
                            'user_id' => auth()->id(),
                            'tipo_movimiento' => 'AJUSTE_SALIDA',
                            'cantidad' => $existenciaAnterior,
                            'existencia_anterior' => $existenciaAnterior,
                            'existencia_nueva' => 0,
                            'referencia' => 'Reemplazo de inventario masivo',
                            'observacion' => 'Producto ocultado porque no venia en el Excel de reemplazo de la sucursal.',
                        ]);

                        $movimientos++;
                    }
                }
            }
        });

        return redirect()
            ->route('inventarios.index')
            ->with('success', "Carga aplicada en " . count($sucursalIds) . " sucursal(es). Modo: {$modoCarga}. Productos creados: {$creados}. Productos existentes reutilizados: {$existentes}. Inventarios actualizados: {$inventariosActualizados}. Ocultados por reemplazo: {$inventariosOcultados}. Movimientos: {$movimientos}.");
    }

    private function validarCargaAntesDeGuardar($rows, array $sucursalIds, array $confirmados): void
    {
        [$comparadas, $errores] = $this->compararConSucursales($rows, $sucursalIds);

        if ($errores->isNotEmpty()) {
            $this->cancelarCarga('No se aplico la carga. ' . $errores->take(3)->implode(' | '));
        }

        $sinConfirmar = $comparadas->flatMap(fn (array $row, int $indice) => collect($row['sucursales'])
            ->filter(fn (array $s) => $s['conflicto'] && ! isset($confirmados["{$indice}|{$s['sucursal_id']}|mismo"]))
            ->map(fn (array $s) => "codigo {$row['codigo_barra']} en {$s['sucursal']}: Excel '{$row['nombre']}'"))
            ->values();

        if ($sinConfirmar->isNotEmpty()) {
            $this->cancelarCarga('No se aplico la carga. Hay ' . $sinConfirmar->count() . ' codigo(s) con nombre distinto sin confirmar, por ejemplo: ' . $sinConfirmar->take(3)->implode(' | ') . '.');
        }
    }

    private function cancelarCarga(string $mensaje): never
    {
        throw new HttpResponseException(
            redirect()->route('inventarios.carga-inicial')->with('error', $mensaje)
        );
    }

    /**
     * Ninguna sucursal puede terminar con el mismo producto bajo dos codigos.
     * Solo se revisan las filas que crean o renombran un producto, para que
     * los duplicados antiguos no impidan actualizar precios o existencias.
     */
    private function duplicadosEnLaCarga($rows, Sucursal $sucursal, $inventarios)
    {
        $final = $inventarios
            ->values()
            ->mapWithKeys(fn (Inventario $i) => [(string) $i->producto_id => [
                'nombre' => $i->nombre_mostrado,
                'laboratorio' => (string) $i->laboratorio_local,
                'codigo' => $i->producto->codigo_barra ?? '-',
                'activo' => $i->activo,
                'linea' => null,
            ]])
            ->all();

        $errores = collect();
        $porRevisar = [];

        foreach ($rows as $indice => $row) {
            $clave = $row['producto_id'] ? (string) $row['producto_id'] : "nuevo:{$indice}";
            $actual = $final[$clave] ?? null;

            if ($actual && $actual['linea']) {
                $errores->push("Linea {$row['linea']}: es el mismo producto de la linea {$actual['linea']}. Deja una sola fila.");

                continue;
            }

            if (! $actual || CodigoCompartido::clave($actual['nombre']) !== CodigoCompartido::clave($row['nombre'])) {
                $porRevisar[$clave] = $row['linea'];
            }

            $final[$clave] = [
                'nombre' => $row['nombre'],
                'laboratorio' => $row['laboratorio'] !== '' ? $row['laboratorio'] : ($actual['laboratorio'] ?? ''),
                'codigo' => $actual['codigo'] ?? $row['codigo_barra'],
                'activo' => true,
                'linea' => $row['linea'],
            ];
        }

        $porNombre = [];

        foreach ($final as $otraClave => $otro) {
            $porNombre[CodigoCompartido::clave($otro['nombre'])][$otraClave] = $otro;
        }

        foreach ($porRevisar as $clave => $linea) {
            $producto = $final[$clave];

            foreach ($porNombre[CodigoCompartido::clave($producto['nombre'])] as $otraClave => $otro) {
                if ((string) $otraClave === (string) $clave
                    || ! CodigoCompartido::mismoProducto($producto['nombre'], $producto['laboratorio'], $otro['nombre'], $otro['laboratorio'])) {
                    continue;
                }

                $errores->push($otro['linea']
                    ? "Linea {$linea}: \"{$producto['nombre']}\" se repite en la linea {$otro['linea']} con otro codigo ({$sucursal->nombre}). Deja un solo codigo."
                    : "Linea {$linea}: \"{$producto['nombre']}\" ya esta registrado en {$sucursal->nombre} con el codigo {$otro['codigo']}" . ($otro['activo'] ? '' : ' (desactivado; con ese codigo se reactiva)') . ". Usa ese codigo en el Excel; no se creara un duplicado.");

                break;
            }
        }

        return $errores;
    }

    /** Producto nuevo en la sucursal: se guarda exactamente lo que trae el Excel. */
    private function crearInventarioDesdeFila(Producto $producto, int $sucursalId, array $row): Inventario
    {
        if ($row['costo'] === null || $row['precio_venta'] === null) {
            throw ValidationException::withMessages([
                'archivo' => "Falta costo o precio de {$row['nombre']}. Vuelve a validar el archivo.",
            ]);
        }

        $inventario = Inventario::create([
            'producto_id' => $producto->id,
            'sucursal_id' => $sucursalId,
            'nombre_local' => $row['nombre'],
            'costo_local' => $row['costo'],
            'precio_venta_local' => $row['precio_venta'],
            'stock_minimo_local' => $row['stock_minimo'] ?? 5,
            'fecha_vencimiento' => $row['fecha_vencimiento'],
            'activo' => true,
            'existencia' => $row['existencia_inicial'] ?? 0,
        ]);

        // Un texto vacio queda vacio: no hereda datos del catalogo comun.
        $inventario->update([
            'categoria_local' => (string) $row['categoria'],
            'laboratorio_local' => (string) $row['laboratorio'],
            'descripcion_local' => (string) $row['descripcion'],
        ]);

        return $inventario;
    }

    /**
     * Producto que ya existe en la sucursal: las celdas vacias conservan el
     * valor actual, y costo y precio solo cambian si se eligio el del Excel.
     */
    private function cambiosParaInventario(array $row, int $indice, int $sucursalId, array $usarExcel): array
    {
        $cambios = [
            'nombre_local' => trim((string) $row['nombre']),
            'activo' => true,
        ];

        $opcionales = [
            'categoria_local' => $row['categoria'],
            'laboratorio_local' => $row['laboratorio'],
            'descripcion_local' => $row['descripcion'],
            'stock_minimo_local' => $row['stock_minimo'],
            'fecha_vencimiento' => $row['fecha_vencimiento'],
            'existencia' => $row['existencia_inicial'],
        ];

        foreach ($opcionales as $columna => $valor) {
            if ($valor !== null && $valor !== '') {
                $cambios[$columna] = $valor;
            }
        }

        foreach (['costo' => 'costo_local', 'precio_venta' => 'precio_venta_local'] as $campo => $columna) {
            if ($row[$campo] !== null && isset($usarExcel["{$indice}|{$sucursalId}|{$campo}"])) {
                $cambios[$columna] = $row[$campo];
            }
        }

        return $cambios;
    }

    /**
     * Agrega a cada fila los datos actuales de cada sucursal elegida y exige
     * costo y precio cuando el producto es nuevo en alguna de ellas.
     */
    private function compararConSucursales($rows, array $sucursalIds): array
    {
        $errors = collect();
        $sucursales = Sucursal::whereIn('id', $sucursalIds)->orderBy('nombre')->get();

        // Todo se consulta una sola vez: con archivos grandes, consultar por
        // fila podia superar el tiempo limite del servidor.
        $porCodigo = Producto::whereIn('codigo_barra', $rows->pluck('codigo_barra')->filter()->values()->all())
            ->get()
            ->keyBy('codigo_barra');
        $porIdentidad = $this->productLookup()['by_identity'];

        $inventariosPorSucursal = Inventario::with(['producto.categoria', 'sucursal'])
            ->whereIn('sucursal_id', $sucursales->pluck('id'))
            ->get()
            ->groupBy('sucursal_id')
            ->map(fn ($grupo) => $grupo->keyBy('producto_id'));

        $nombresRegistrados = [];

        $rows = $rows->map(function (array $row, int $indice) use ($sucursales, $errors, $porCodigo, $porIdentidad, $inventariosPorSucursal, &$nombresRegistrados) {
            $codigo = trim((string) $row['codigo_barra']);
            $producto = ($codigo !== '' ? $porCodigo->get($codigo) : null)
                ?? $porIdentidad->get($this->productIdentityKey($row['nombre'], $row['laboratorio']));

            $row['producto_id'] = $producto?->id;

            $row['sucursales'] = $sucursales->map(function (Sucursal $sucursal) use ($producto, $row, $errors, $inventariosPorSucursal, &$nombresRegistrados) {
                $inventario = $producto
                    ? $inventariosPorSucursal->get($sucursal->id)?->get($producto->id)
                    : null;

                if (! $inventario && ($row['costo'] === null || $row['precio_venta'] === null)) {
                    $errors->push("Linea {$row['linea']}: costo y precio_venta son obligatorios porque el producto es nuevo en {$sucursal->nombre}.");
                }

                $conflicto = null;

                if ($inventario) {
                    $conflicto = CodigoCompartido::clave($inventario->nombre_mostrado) === CodigoCompartido::clave($row['nombre'])
                        ? null
                        : $sucursal->nombre . ': ' . $inventario->nombre_mostrado;
                } elseif ($producto) {
                    // solo para codigos nuevos en la sucursal; se consulta una vez por producto
                    $nombresRegistrados[$producto->id . '|' . $row['nombre']] ??= [CodigoCompartido::conflictoAlAsignar($producto, $row['nombre'])];
                    $conflicto = $nombresRegistrados[$producto->id . '|' . $row['nombre']][0];
                }

                return [
                    'sucursal_id' => $sucursal->id,
                    'sucursal' => $sucursal->nombre,
                    'conflicto' => $conflicto,
                    'actual' => $inventario ? [
                        'activo' => $inventario->activo && $producto->estado,
                        'nombre' => $inventario->nombre_mostrado,
                        'categoria' => (string) $inventario->categoria_local,
                        'laboratorio' => (string) $inventario->laboratorio_local,
                        'descripcion' => (string) $inventario->descripcion_local,
                        'costo' => $inventario->costo_mostrado,
                        'precio_venta' => $inventario->precio_venta_mostrado,
                        'stock_minimo' => $inventario->stock_minimo_mostrado,
                        'existencia' => (int) $inventario->existencia,
                        'fecha_vencimiento' => optional($inventario->fecha_vencimiento)->format('Y-m-d'),
                    ] : null,
                ];
            })->values()->all();

            return $row;
        });

        foreach ($sucursales as $sucursal) {
            $errors = $errors->merge($this->duplicadosEnLaCarga(
                $rows,
                $sucursal,
                $inventariosPorSucursal->get($sucursal->id, collect())
            ));
        }

        return [$rows, $errors];
    }

    private function parseXlsx(string $path): array
    {
        $reader = new XlsxReader();
        $reader->open($path);

        $headers = null;
        $previewRows = collect();
        $errors = collect();
        $line = 0;
        $codesInFile = [];
        $identitiesInFile = [];
        $productLookup = $this->productLookup();

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $line++;
                $values = $row->toArray();

                if ($headers === null) {
                    $headers = $this->normalizeHeaders($values);
                    $errors = $this->validateHeaders($headers);

                    if ($errors->isNotEmpty()) {
                        $reader->close();
                        return [$previewRows, $errors];
                    }

                    continue;
                }

                $row = array_combine($headers, array_slice(array_pad($values, count($headers), null), 0, count($headers)));

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                try {
                    $this->addPreviewRow($row, $line, $previewRows, $errors, $codesInFile, $identitiesInFile, $productLookup);
                } catch (InvalidArgumentException $exception) {
                    $errors->push("Linea {$line}: {$exception->getMessage()}");
                }
            }

            break;
        }

        $reader->close();

        if ($headers === null) {
            $errors->push('El archivo esta vacio o no tiene encabezados.');
        }

        if ($previewRows->isEmpty() && $errors->isEmpty()) {
            $errors->push('No se encontraron productos para importar.');
        }

        return [$previewRows, $errors];
    }

    private function addPreviewRow(array $row, int $line, $previewRows, $errors, array &$codesInFile, array &$identitiesInFile, array $productLookup): void
    {
        $nombre = $this->textValue($row['nombre'] ?? '');
        $codigo = $this->textValue($row['codigo_barra'] ?? '');
        $existencia = $this->integerTextValue($row['existencia_inicial'] ?? '');

        if ($nombre === '') {
            $errors->push("Linea {$line}: el nombre es obligatorio.");
            return;
        }

        if (Str::length($nombre) > 200) {
            $errors->push("Linea {$line}: el nombre no puede superar 200 caracteres.");
            return;
        }

        if ($existencia !== '' && !ctype_digit($existencia)) {
            $errors->push("Linea {$line}: existencia_inicial debe ser un numero entero mayor o igual a 0.");
            return;
        }

        $costo = $this->numberValue($row['costo'] ?? null);
        $precio = $this->numberValue($row['precio_venta'] ?? null);
        $stockMinimo = $this->integerTextValue($row['stock_minimo'] ?? '');

        if (($costo !== null && $costo < 0) || ($precio !== null && $precio < 0)) {
            $errors->push("Linea {$line}: costo y precio_venta no pueden ser negativos.");
            return;
        }

        if ($stockMinimo !== '' && !ctype_digit($stockMinimo)) {
            $errors->push("Linea {$line}: stock_minimo debe ser un numero entero mayor o igual a 0.");
            return;
        }

        if ($codigo !== '') {
            if (isset($codesInFile[$codigo])) {
                $errors->push("Linea {$line}: codigo_barra duplicado dentro del archivo.");
                return;
            }

            $codesInFile[$codigo] = true;
        } else {
            $identity = $this->productIdentityKey($nombre, $this->textValue($row['laboratorio'] ?? ''));

            if (isset($identitiesInFile[$identity])) {
                $errors->push("Linea {$line}: producto duplicado dentro del archivo sin codigo_barra.");
                return;
            }

            $identitiesInFile[$identity] = true;
        }

        $categoria = $this->textValue($row['categoria'] ?? '');
        $laboratorio = $this->textValue($row['laboratorio'] ?? '');
        $descripcion = $this->textValue($row['descripcion'] ?? '');
        $fechaVencimiento = $this->dateValue($row['fecha_vencimiento'] ?? null);

        if (Str::length($categoria) > 120) {
            $errors->push("Linea {$line}: la categoria no puede superar 120 caracteres.");
            return;
        }

        if (Str::length($laboratorio) > 150) {
            $errors->push("Linea {$line}: el laboratorio no puede superar 150 caracteres.");
            return;
        }

        $productoExistente = $this->findExistingProductFromLookup($productLookup, $codigo, $nombre, $laboratorio);

        $previewRows->push([
            'linea' => $line,
            'codigo_barra' => $productoExistente?->codigo_barra ?? $codigo,
            'codigo_generado' => $codigo === '' && ! $productoExistente,
            'accion' => $productoExistente ? 'Actualizar inventario' : 'Crear producto',
            'nombre' => $nombre,
            'nombre_archivo' => $nombre,
            'nombre_catalogo' => $productoExistente?->nombre,
            'nombre_catalogo_diferente' => $productoExistente
                && $this->productNameKey($productoExistente->nombre) !== $this->productNameKey($nombre),
            'categoria' => $categoria,
            'laboratorio' => $laboratorio,
            'costo' => $costo,
            'precio_venta' => $precio,
            'stock_minimo' => $stockMinimo === '' ? null : (int) $stockMinimo,
            'fecha_vencimiento' => $fechaVencimiento,
            'existencia_inicial' => $existencia === '' ? null : (int) $existencia,
            'descripcion' => $descripcion,
        ]);
    }

    private function assignMissingCodes($rows)
    {
        $nextNumber = $this->nextInternalCodeNumber();
        $usedCodes = Producto::pluck('codigo_barra')->flip()->all();

        foreach ($rows as $row) {
            if ($row['codigo_barra'] !== '') {
                $usedCodes[$row['codigo_barra']] = true;
            }
        }

        return $rows->map(function ($row) use (&$nextNumber, &$usedCodes) {
            if ($row['codigo_barra'] !== '') {
                return $row;
            }

            do {
                $code = str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
                $nextNumber++;
            } while (isset($usedCodes[$code]));

            $usedCodes[$code] = true;
            $row['codigo_barra'] = $code;

            return $row;
        });
    }

    private function productLookup(): array
    {
        $productos = Producto::orderByDesc('estado')
            ->orderBy('id')
            ->get();

        return [
            'by_code' => $productos
                ->filter(fn ($producto) => trim((string) $producto->codigo_barra) !== '')
                ->unique('codigo_barra')
                ->keyBy('codigo_barra'),
            'by_identity' => $productos
                ->unique(fn ($producto) => $this->productIdentityKey($producto->nombre, $producto->laboratorio))
                ->keyBy(fn ($producto) => $this->productIdentityKey($producto->nombre, $producto->laboratorio)),
        ];
    }

    private function findExistingProductFromLookup(array $lookup, ?string $codigo, string $nombre, ?string $laboratorio): ?Producto
    {
        $codigo = trim((string) $codigo);

        if ($codigo !== '' && isset($lookup['by_code'][$codigo])) {
            return $lookup['by_code'][$codigo];
        }

        $identity = $this->productIdentityKey($nombre, $laboratorio);

        return $lookup['by_identity'][$identity] ?? null;
    }

    private function findExistingProduct(?string $codigo, string $nombre, ?string $laboratorio): ?Producto
    {
        $codigo = trim((string) $codigo);

        if ($codigo !== '') {
            $producto = Producto::where('codigo_barra', $codigo)->first();

            if ($producto) {
                return $producto;
            }
        }

        return Producto::whereRaw('LOWER(nombre) = ?', [Str::lower(trim($nombre))])
            ->whereRaw("LOWER(COALESCE(laboratorio, '')) = ?", [Str::lower(trim((string) $laboratorio))])
            ->orderByDesc('estado')
            ->orderBy('id')
            ->first();
    }

    private function resolveCategory(?string $name): ?Categoria
    {
        $displayName = Categoria::displayName($name);

        if ($displayName === '') {
            return null;
        }

        $normalizedName = Categoria::normalizeName($displayName);

        $categoria = Categoria::where('nombre_normalizado', $normalizedName)
            ->orderByDesc('estado')
            ->orderBy('id')
            ->first();

        if ($categoria) {
            if (!$categoria->estado) {
                $categoria->update(['estado' => true]);
            }

            return $categoria;
        }

        return Categoria::create([
            'nombre' => $displayName,
            'nombre_normalizado' => $normalizedName,
            'estado' => true,
        ]);
    }

    private function productIdentityKey(string $nombre, ?string $laboratorio): string
    {
        return $this->productNameKey($nombre) . '|' . Str::lower(trim((string) $laboratorio));
    }

    private function productNameKey(string $nombre): string
    {
        return Str::lower(trim($nombre));
    }

    private function nextInternalCodeNumber(): int
    {
        $max = Producto::pluck('codigo_barra')
            ->filter(fn ($codigo) => ctype_digit((string) $codigo) && strlen((string) $codigo) <= 9)
            ->map(fn ($codigo) => (int) $codigo)
            ->max();

        return ((int) $max) + 1;
    }

    private function normalizeHeaders(array $headers): array
    {
        return collect($headers)
            ->map(function ($header) {
                $normalized = Str::snake(Str::lower(Str::ascii(trim((string) $header))));

                return $this->headerAliases()[$normalized] ?? $normalized;
            })
            ->all();
    }

    private function headerAliases(): array
    {
        return [
            'codigo' => 'codigo_barra',
            'codigo_barra' => 'codigo_barra',
            'codigo_de_barra' => 'codigo_barra',
            'codigo_barras' => 'codigo_barra',
            'codigo_de_barras' => 'codigo_barra',
            'cod_barra' => 'codigo_barra',
            'barra' => 'codigo_barra',

            'categoria' => 'categoria',

            'stock_minimo' => 'stock_minimo',
            'stock_min' => 'stock_minimo',
            'stock' => 'stock_minimo',

            'fecha' => 'fecha_vencimiento',
            'vence' => 'fecha_vencimiento',
            'vencimiento' => 'fecha_vencimiento',
            'fecha_vencimiento' => 'fecha_vencimiento',
            'fecha_de_vencimiento' => 'fecha_vencimiento',

            'existencia' => 'existencia_inicial',
            'existencia_inicial' => 'existencia_inicial',
            'existencia_actual' => 'existencia_inicial',

            'presentacion' => 'descripcion',
            'descripcion' => 'descripcion',
        ];
    }

    private function validateHeaders(array $headers)
    {
        $errors = collect();
        $required = ['nombre', 'costo', 'precio_venta', 'existencia_inicial'];

        foreach ($required as $header) {
            if (!in_array($header, $headers, true)) {
                $errors->push("Falta la columna requerida: {$header}.");
            }
        }

        return $errors;
    }

    private function isEmptyRow(array $row): bool
    {
        return collect($row)
            ->filter(fn ($value) => $this->textValue($value) !== '')
            ->isEmpty();
    }

    private function numberValue($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $value = $this->textValue($value);

        if ($value === '') {
            return null;
        }

        $value = str_replace(['Q', 'q', ' '], '', $value);
        $value = str_replace(',', '.', $value);

        if (!is_numeric($value)) {
            throw new InvalidArgumentException('costo y precio_venta deben ser numeros validos.');
        }

        return (float) $value;
    }

    private function dateValue($value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_int($value) || is_float($value)) {
            if ($value <= 0) {
                return null;
            }

            return now()
                ->setDate(1899, 12, 30)
                ->startOfDay()
                ->addDays((int) $value)
                ->format('Y-m-d');
        }

        $value = $this->textValue($value);

        if ($value === '') {
            return null;
        }

        $formats = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'm/d/Y'];

        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);

            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        $normalizedOverflowDate = $this->normalizeOverflowDate($value);

        if ($normalizedOverflowDate) {
            return $normalizedOverflowDate;
        }

        throw new InvalidArgumentException('fecha_vencimiento debe tener formato YYYY-MM-DD, DD/MM/YYYY o MM/DD/YYYY.');
    }

    private function normalizeOverflowDate(string $value): ?string
    {
        if (!preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $value, $matches)) {
            return null;
        }

        $day = (int) $matches[1];
        $month = (int) $matches[2];
        $year = (int) $matches[3];

        if ($month < 1 || $month > 12 || $day < 1) {
            return null;
        }

        $lastDayOfMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);

        if ($day <= $lastDayOfMonth) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $lastDayOfMonth);
    }

    private function textValue($value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Str::of((string) $value)
            ->squish()
            ->toString();
    }

    private function integerTextValue($value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return $this->textValue($value);
    }

    private function sucursales()
    {
        $sucursalId = auth()->user()->visibleSucursalId();

        return Sucursal::where('estado', true)
            ->when($sucursalId, fn ($query) => $query->whereKey($sucursalId))
            ->orderBy('nombre')
            ->get();
    }

    private function normalizeSucursalIds(array $sucursalIds): array
    {
        return collect($sucursalIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function authorizeSucursalesAccess(array $sucursalIds): void
    {
        foreach ($sucursalIds as $sucursalId) {
            abort_unless(auth()->user()->canAccessSucursal($sucursalId), 403);
        }
    }
}
