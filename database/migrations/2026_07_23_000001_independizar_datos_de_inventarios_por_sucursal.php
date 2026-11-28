<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cada sucursal pasa a guardar sus propios datos de producto.
 *
 * Solo rellena campos VACIOS de inventarios con lo que la sucursal ya muestra
 * hoy (el valor del catalogo). No cambia existencias, ventas, cajas ni
 * productos. Cada campo rellenado queda registrado para poder revertirlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Todo o nada: la tabla y el relleno van en la misma transaccion, para
        // que un fallo no deje restos que impidan reintentar en el deploy.
        DB::transaction(function () {
            Schema::create('inventario_relleno_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('inventario_id')->index();
                $table->string('campo', 40);
                $table->text('valor_anterior')->nullable();
                $table->text('valor_nuevo')->nullable();
                $table->timestamp('created_at')->nullable();
            });

            $this->rellenarDatosVacios();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('inventario_relleno_log')) {
            return;
        }

        // Revierte solo lo que nadie ha modificado despues de la migracion.
        DB::table('inventario_relleno_log')->orderBy('id')->chunk(500, function ($registros) {
            foreach ($registros as $registro) {
                $actual = DB::table('inventarios')
                    ->where('id', $registro->inventario_id)
                    ->value($registro->campo);

                if ($actual !== null && $this->mismoValor($actual, $registro->valor_nuevo)) {
                    DB::table('inventarios')
                        ->where('id', $registro->inventario_id)
                        ->update([$registro->campo => $registro->valor_anterior]);
                }
            }
        });

        Schema::dropIfExists('inventario_relleno_log');
    }

    private function rellenarDatosVacios(): void
    {
        DB::table('inventarios')
            ->join('productos', 'productos.id', '=', 'inventarios.producto_id')
            ->leftJoin('categorias', 'categorias.id', '=', 'productos.categoria_id')
            ->select([
                'inventarios.id',
                'inventarios.nombre_local',
                'inventarios.categoria_local',
                'inventarios.laboratorio_local',
                'inventarios.descripcion_local',
                'inventarios.costo_local',
                'inventarios.precio_venta_local',
                'inventarios.stock_minimo_local',
                'productos.nombre',
                'productos.laboratorio',
                'productos.descripcion',
                'productos.costo',
                'productos.precio_venta',
                'productos.stock_minimo',
                'categorias.nombre as categoria',
            ])
            ->chunkById(500, function ($filas) {
                foreach ($filas as $fila) {
                    $cambios = [];

                    $textos = [
                        'nombre_local' => $fila->nombre,
                        'categoria_local' => $fila->categoria,
                        'laboratorio_local' => $fila->laboratorio,
                        'descripcion_local' => $fila->descripcion,
                    ];

                    foreach ($textos as $campo => $catalogo) {
                        if (trim((string) $fila->{$campo}) !== '') {
                            continue;
                        }

                        // Cadena vacia = "esta sucursal no tiene dato": ya no hereda.
                        $nuevo = (string) $catalogo;

                        if ($fila->{$campo} !== $nuevo) {
                            $cambios[$campo] = $nuevo;
                        }
                    }

                    $numeros = [
                        'costo_local' => $fila->costo,
                        'precio_venta_local' => $fila->precio_venta,
                        'stock_minimo_local' => $fila->stock_minimo,
                    ];

                    foreach ($numeros as $campo => $catalogo) {
                        if ($fila->{$campo} === null) {
                            $cambios[$campo] = $catalogo ?? 0;
                        }
                    }

                    if (! $cambios) {
                        continue;
                    }

                    DB::table('inventarios')->where('id', $fila->id)->update($cambios);

                    DB::table('inventario_relleno_log')->insert(
                        collect($cambios)->map(fn ($valor, $campo) => [
                            'inventario_id' => $fila->id,
                            'campo' => $campo,
                            'valor_anterior' => $fila->{$campo},
                            'valor_nuevo' => (string) $valor,
                            'created_at' => now(),
                        ])->values()->all()
                    );
                }
            }, 'inventarios.id', 'id');
    }

    private function mismoValor($actual, ?string $registrado): bool
    {
        if (is_numeric($actual) && is_numeric($registrado)) {
            return (float) $actual === (float) $registrado;
        }

        return (string) $actual === (string) $registrado;
    }
};
