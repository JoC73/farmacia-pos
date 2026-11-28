<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Inventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SucursalDatosIndependientesTest extends TestCase
{
    use RefreshDatabase;

    private array $sucursales = [];
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);

        foreach (['Mazate', 'Garibaldi', 'Tinajon'] as $nombre) {
            $this->sucursales[$nombre] = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
        }

        $this->super = User::factory()->create();
        $this->super->forceFill(['estado' => true])->save();
        $this->super->assignRole('Super Usuario');
    }

    private function producto(array $extra = []): Producto
    {
        return Producto::create(array_merge([
            'codigo_barra' => 'P-1',
            'nombre' => 'Acetaminofen',
            'laboratorio' => 'Lab Base',
            'costo' => 6,
            'precio_venta' => 10,
            'stock_minimo' => 5,
            'estado' => true,
        ], $extra));
    }

    /** Inventario antiguo, con campos vacios, creado sin pasar por el modelo. */
    private function inventarioAntiguo(Producto $producto, string $sucursal, array $extra = []): int
    {
        return DB::table('inventarios')->insertGetId(array_merge([
            'producto_id' => $producto->id,
            'sucursal_id' => $this->sucursales[$sucursal]->id,
            'existencia' => 20,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $extra));
    }

    private function inventario(Producto $producto, string $sucursal): Inventario
    {
        return Inventario::with('producto.categoria')
            ->where('producto_id', $producto->id)
            ->where('sucursal_id', $this->sucursales[$sucursal]->id)
            ->firstOrFail();
    }

    private function crearEnTres(Producto $producto): void
    {
        foreach (['Mazate' => 10, 'Garibaldi' => 17, 'Tinajon' => 19] as $sucursal => $precio) {
            Inventario::create([
                'producto_id' => $producto->id,
                'sucursal_id' => $this->sucursales[$sucursal]->id,
                'precio_venta_local' => $precio,
                'existencia' => 10,
                'activo' => true,
            ]);
        }
    }

    private function editar(Producto $producto, array $cambios)
    {
        return $this->actingAs($this->super)->put(route('productos.update', $producto), array_merge([
            'categoria_id' => $producto->categoria_id,
            'codigo_barra' => $producto->codigo_barra,
            'nombre' => $producto->nombre,
            'laboratorio' => $producto->laboratorio,
            'costo' => $producto->costo,
            'precio_venta' => $producto->precio_venta,
            'stock_minimo' => $producto->stock_minimo,
        ], $cambios));
    }

    private function precios(Producto $producto): array
    {
        return collect(array_keys($this->sucursales))
            ->mapWithKeys(fn ($s) => [$s => $this->inventario($producto, $s)->precio_venta_mostrado])
            ->all();
    }

    private function migracion()
    {
        return require base_path('database/migrations/2026_07_23_000001_independizar_datos_de_inventarios_por_sucursal.php');
    }

    private function rellenar(): void
    {
        $migracion = $this->migracion();
        $metodo = new \ReflectionMethod($migracion, 'rellenarDatosVacios');
        $metodo->setAccessible(true);
        $metodo->invoke($migracion);
    }

    private function foto(): array
    {
        return Inventario::with('producto.categoria')->orderBy('id')->get()->map(fn ($i) => [
            $i->id, $i->nombre_mostrado, $i->categoria_mostrada, $i->laboratorio_mostrado,
            $i->costo_mostrado, $i->precio_venta_mostrado, $i->stock_minimo_mostrado,
            (int) $i->existencia, (bool) $i->activo, optional($i->fecha_vencimiento)->format('Y-m-d'),
        ])->all();
    }

    public function test_inventario_nuevo_nace_con_datos_propios(): void
    {
        $producto = $this->producto();

        // como Entrada de inventario: solo nombre
        Inventario::create(['producto_id' => $producto->id, 'sucursal_id' => $this->sucursales['Garibaldi']->id, 'nombre_local' => 'Acetaminofen', 'existencia' => 1]);

        $fila = DB::table('inventarios')->first();
        $this->assertSame(10.0, (float) $fila->precio_venta_local);
        $this->assertSame(6.0, (float) $fila->costo_local);
        $this->assertSame(5, (int) $fila->stock_minimo_local);
        $this->assertSame('Lab Base', $fila->laboratorio_local);
        $this->assertSame('', $fila->categoria_local);
        $this->assertNull($fila->fecha_vencimiento);
    }

    public function test_inventario_nuevo_respeta_los_valores_que_recibe(): void
    {
        $producto = $this->producto();

        $inventario = Inventario::create(['producto_id' => $producto->id, 'sucursal_id' => $this->sucursales['Mazate']->id, 'costo_local' => 0, 'precio_venta_local' => 44, 'nombre_local' => 'Propio', 'existencia' => 1]);

        $this->assertSame('Propio', $inventario->nombre_local);
        $this->assertSame(0.0, (float) $inventario->fresh()->costo_local);
        $this->assertSame(44.0, (float) $inventario->fresh()->precio_venta_local);
    }

    /** Lo que mostraba el sistema ANTES de este cambio: vacio = heredar catalogo. */
    private function fotoConLogicaAnterior(): array
    {
        $o = fn ($local, $catalogo) => trim((string) $local) !== '' ? $local : $catalogo;

        return Inventario::with('producto.categoria')->orderBy('id')->get()->map(fn ($i) => [
            $i->id,
            $o($i->nombre_local, $i->producto->nombre),
            $o($i->categoria_local, $i->producto->categoria->nombre ?? 'Sin categoria'),
            $o($i->laboratorio_local, trim((string) $i->producto->laboratorio) ?: '-'),
            (float) ($i->costo_local ?? $i->producto->costo),
            (float) ($i->precio_venta_local ?? $i->producto->precio_venta),
            (int) ($i->stock_minimo_local ?? $i->producto->stock_minimo),
            (int) $i->existencia, (bool) $i->activo, optional($i->fecha_vencimiento)->format('Y-m-d'),
        ])->all();
    }

    public function test_migracion_rellena_vacios_sin_cambiar_lo_que_se_ve(): void
    {
        $categoria = Categoria::create(['nombre' => 'Analgesicos', 'nombre_normalizado' => 'analgesicos', 'estado' => true]);
        $producto = $this->producto(['categoria_id' => $categoria->id]);
        $this->inventarioAntiguo($producto, 'Mazate', ['precio_venta_local' => 15, 'nombre_local' => 'Nombre Mazate']);
        $this->inventarioAntiguo($producto, 'Garibaldi');
        $this->inventarioAntiguo($producto, 'Tinajon', ['costo_local' => 7, 'categoria_local' => '']);

        $antes = $this->fotoConLogicaAnterior();
        $this->rellenar();

        $this->assertSame($antes, $this->foto());
        $this->assertSame(0, DB::table('inventarios')->whereNull('precio_venta_local')->count());
        $this->assertSame(0, DB::table('inventarios')->whereNull('costo_local')->count());
        $this->assertSame(0, DB::table('inventarios')->whereNull('nombre_local')->count());

        // ya no heredan
        $producto->update(['precio_venta' => 99, 'nombre' => 'Otro', 'costo' => 50, 'laboratorio' => 'Otro Lab']);
        $this->assertSame($antes, $this->foto());
    }

    public function test_migracion_deja_vacios_los_textos_sin_dato_para_que_no_hereden_despues(): void
    {
        $producto = $this->producto(['laboratorio' => null]);
        $this->inventarioAntiguo($producto, 'Mazate');
        $this->rellenar();

        $producto->update(['laboratorio' => 'Nuevo Lab', 'descripcion' => 'Nueva']);

        $inventario = $this->inventario($producto, 'Mazate');
        $this->assertSame('-', $inventario->laboratorio_mostrado);
        $this->assertSame('', $inventario->descripcion_local);
    }

    public function test_migracion_es_reversible_sin_pisar_cambios_posteriores(): void
    {
        $producto = $this->producto();
        $mazate = $this->inventarioAntiguo($producto, 'Mazate');
        $this->rellenar();

        DB::table('inventarios')->where('id', $mazate)->update(['precio_venta_local' => 22]);

        $this->migracion()->down();

        $fila = DB::table('inventarios')->find($mazate);
        $this->assertSame(22.0, (float) $fila->precio_venta_local); // cambio posterior intacto
        $this->assertNull($fila->costo_local); // lo rellenado vuelve a vacio
    }

    public function test_elegir_una_sucursal_no_afecta_a_las_otras_ni_al_catalogo(): void
    {
        $producto = $this->producto();
        $this->inventarioAntiguo($producto, 'Mazate');
        $this->inventarioAntiguo($producto, 'Garibaldi');
        $this->inventarioAntiguo($producto, 'Tinajon');
        $this->rellenar();

        $this->editar($producto, [
            'precio_venta' => 25,
            'aplicar_en_sucursales' => 'seleccionadas',
            'sucursal_ids' => [$this->sucursales['Mazate']->id],
            'campos' => ['precio_venta'],
        ])->assertRedirect(route('productos.index'));

        $this->assertSame(['Mazate' => 25.0, 'Garibaldi' => 10.0, 'Tinajon' => 10.0], $this->precios($producto));
        $this->assertSame(10.0, (float) $producto->fresh()->precio_venta);
    }

    public function test_solo_catalogo_no_cambia_ninguna_sucursal(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);
        $antes = $this->foto();

        $this->editar($producto, [
            'precio_venta' => 40, 'nombre' => 'Nombre nuevo', 'costo' => 33, 'laboratorio' => 'X',
            'aplicar_en_sucursales' => 'catalogo',
        ])->assertRedirect(route('productos.index'));

        $this->assertSame(40.0, (float) $producto->fresh()->precio_venta);
        $this->assertSame($antes, $this->foto());
    }

    public function test_cambiar_solo_el_nombre_conserva_precio_costo_y_fecha_propios(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);
        $this->inventario($producto, 'Garibaldi')->update(['fecha_vencimiento' => '2027-05-05', 'costo_local' => 8]);

        $this->editar($producto, [
            'nombre' => 'Acetaminofen Caja',
            'aplicar_en_sucursales' => 'seleccionadas',
            'sucursal_ids' => [$this->sucursales['Garibaldi']->id],
            'campos' => ['nombre'],
        ]);

        $garibaldi = $this->inventario($producto, 'Garibaldi');
        $this->assertSame('Acetaminofen Caja', $garibaldi->nombre_mostrado);
        $this->assertSame(17.0, $garibaldi->precio_venta_mostrado);
        $this->assertSame(8.0, $garibaldi->costo_mostrado);
        $this->assertSame('2027-05-05', $garibaldi->fecha_vencimiento->format('Y-m-d'));
        $this->assertSame('Acetaminofen', $this->inventario($producto, 'Mazate')->nombre_mostrado);
    }

    public function test_todas_aplica_solo_los_campos_marcados(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);

        $this->editar($producto, [
            'nombre' => 'No marcado',
            'costo' => 9,
            'aplicar_en_sucursales' => 'todas',
            'campos' => ['costo'],
        ]);

        $this->assertSame(['Mazate' => 10.0, 'Garibaldi' => 17.0, 'Tinajon' => 19.0], $this->precios($producto));

        foreach (array_keys($this->sucursales) as $sucursal) {
            $this->assertSame(9.0, $this->inventario($producto, $sucursal)->costo_mostrado);
            $this->assertSame('Acetaminofen', $this->inventario($producto, $sucursal)->nombre_mostrado);
        }
    }

    public function test_aplicar_en_sucursales_exige_campos_y_sucursales(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);
        $antes = $this->foto();

        $this->editar($producto, ['precio_venta' => 50, 'aplicar_en_sucursales' => 'todas'])
            ->assertSessionHasErrors('campos');
        $this->editar($producto, ['precio_venta' => 50, 'aplicar_en_sucursales' => 'seleccionadas', 'campos' => ['precio_venta']])
            ->assertSessionHasErrors('sucursal_ids');

        $this->assertSame($antes, $this->foto());
        $this->assertSame(10.0, (float) $producto->fresh()->precio_venta);
    }

    public function test_editar_no_desactiva_el_producto(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);

        $this->editar($producto, ['aplicar_en_sucursales' => 'catalogo']);

        $this->assertTrue((bool) $producto->fresh()->estado);
    }

    public function test_pantalla_de_edicion_muestra_datos_por_sucursal_y_casillas(): void
    {
        $producto = $this->producto();
        $this->crearEnTres($producto);

        $this->actingAs($this->super)
            ->get(route('productos.edit', $producto))
            ->assertOk()
            ->assertSee('Campos a aplicar en las sucursales')
            ->assertSee('Q 17.00')
            ->assertSee('Q 19.00')
            ->assertSee('name="campos[]"', false)
            ->assertDontSee('name="estado"', false);
    }
}
