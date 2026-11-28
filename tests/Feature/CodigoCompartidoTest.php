<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\PremiumModule;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use App\Models\DetalleVenta;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** Caso real: Mazate usa el mismo codigo que las otras para otro medicamento. */
class CodigoCompartidoTest extends TestCase
{
    use RefreshDatabase;

    private array $sucursales = [];
    private User $super;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);
        PremiumModule::query()->update(['enabled' => true]);

        foreach (['Tinajon', 'Garibaldi', 'Mazate'] as $nombre) {
            $this->sucursales[$nombre] = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
        }

        $this->super = User::factory()->create();
        $this->super->forceFill(['estado' => true])->save();
        $this->super->assignRole('Super Usuario');

        $this->producto = Producto::create(['codigo_barra' => '828', 'nombre' => 'MELOXICAM 10TAB', 'costo' => 5, 'precio_venta' => 20, 'stock_minimo' => 1, 'estado' => true]);

        foreach (['Tinajon' => ['MELOXICAM 10TAB', 20], 'Garibaldi' => ['Meloxicam  10tab', 21], 'Mazate' => ['METFORMINA 1000', 40]] as $sucursal => [$nombre, $precio]) {
            Inventario::create(['producto_id' => $this->producto->id, 'sucursal_id' => $this->sucursales[$sucursal]->id, 'nombre_local' => $nombre, 'precio_venta_local' => $precio, 'existencia' => 10, 'activo' => true]);
        }
    }

    private function ids(array $nombres): array
    {
        return array_map(fn ($n) => $this->sucursales[$n]->id, $nombres);
    }

    private function precios(): array
    {
        return collect($this->sucursales)->map(fn ($s) => Inventario::where('sucursal_id', $s->id)->where('producto_id', $this->producto->id)->first()?->precio_venta_mostrado)->all();
    }

    private function editar(array $extra)
    {
        return $this->actingAs($this->super)->from(route('productos.edit', $this->producto))
            ->put(route('productos.update', $this->producto), array_merge([
                'codigo_barra' => '828', 'nombre' => 'MELOXICAM 10TAB', 'costo' => 5, 'precio_venta' => 25, 'stock_minimo' => 1,
                'campos' => ['precio_venta'],
            ], $extra));
    }

    public function test_aplicar_a_todas_con_nombres_distintos_no_guarda_sin_confirmacion(): void
    {
        $this->editar(['aplicar_en_sucursales' => 'todas'])->assertSessionHasErrors('confirmo_mismo_producto');

        $this->assertSame(['Tinajon' => 20.0, 'Garibaldi' => 21.0, 'Mazate' => 40.0], $this->precios());
        $this->assertSame(20.0, (float) $this->producto->fresh()->precio_venta); // el catalogo tampoco
    }

    public function test_varias_elegidas_con_nombres_distintos_piden_confirmacion_y_la_muestran(): void
    {
        $this->followingRedirects()
            ->editar(['aplicar_en_sucursales' => 'seleccionadas', 'sucursal_ids' => $this->ids(['Garibaldi', 'Mazate'])])
            ->assertOk()
            ->assertSee('METFORMINA 1000')
            ->assertSee('confirmo que es el mismo producto');

        $this->assertSame(21.0, $this->precios()['Garibaldi']);
        $this->assertSame(40.0, $this->precios()['Mazate']);
    }

    public function test_con_confirmacion_expresa_se_aplica(): void
    {
        $this->editar(['aplicar_en_sucursales' => 'todas', 'confirmo_mismo_producto' => 1])->assertRedirect(route('productos.index'));

        $this->assertSame(['Tinajon' => 25.0, 'Garibaldi' => 25.0, 'Mazate' => 25.0], $this->precios());
    }

    public function test_diferencias_solo_de_mayusculas_y_espacios_no_piden_confirmacion(): void
    {
        $this->editar(['aplicar_en_sucursales' => 'seleccionadas', 'sucursal_ids' => $this->ids(['Tinajon', 'Garibaldi'])])
            ->assertRedirect(route('productos.index'));

        $this->assertSame(['Tinajon' => 25.0, 'Garibaldi' => 25.0, 'Mazate' => 40.0], $this->precios());
    }

    public function test_una_sola_sucursal_no_pide_confirmacion(): void
    {
        $this->editar(['aplicar_en_sucursales' => 'seleccionadas', 'sucursal_ids' => $this->ids(['Mazate'])])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Tinajon' => 20.0, 'Garibaldi' => 21.0, 'Mazate' => 25.0], $this->precios());
    }

    private function crear(string $nombre, array $extra = [])
    {
        $nueva = Sucursal::firstOrCreate(['nombre' => 'Central'], ['estado' => true]);

        return $this->actingAs($this->super)->post(route('productos.store'), array_merge([
            'sucursal_id' => $nueva->id, 'codigo_barra' => '828', 'nombre' => $nombre,
            'costo' => 1, 'precio_venta' => 2, 'stock_minimo' => 1,
        ], $extra));
    }

    public function test_crear_con_codigo_de_otro_medicamento_pide_confirmacion(): void
    {
        $this->crear('VITAMINA C')->assertSessionHasErrors('confirmo_mismo_producto');
        $this->assertSame(3, Inventario::count());

        $this->crear('VITAMINA C', ['confirmo_mismo_producto' => 1])->assertSessionHasNoErrors();
        $this->assertSame(4, Inventario::count());
    }

    public function test_crear_con_nombre_ya_registrado_en_alguna_sucursal_no_pide_confirmacion(): void
    {
        $this->crear('metformina 1000')->assertSessionHasNoErrors();

        $this->assertSame(4, Inventario::count());
    }

    private function previsualizar(string $nombre, array $sucursales)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'qa') . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($ruta);
        $writer->addRow(Row::fromValues(['codigo_barra', 'nombre', 'costo', 'precio_venta', 'existencia_inicial']));
        $writer->addRow(Row::fromValues(['828', $nombre, 6, 30, 3]));
        $writer->close();

        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.preview'), [
            'sucursal_ids' => $this->ids($sucursales),
            'modo_carga' => 'actualizar',
            'archivo' => new UploadedFile($ruta, 'c.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertOk();
    }

    private function confirmar($preview, array $sucursales, array $decisiones = [])
    {
        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.confirmar'), [
            'sucursal_ids' => $this->ids($sucursales),
            'modo_carga' => 'actualizar',
            'preview_token' => $preview->viewData('previewToken'),
            'decisiones' => json_encode($decisiones),
        ]);
    }

    public function test_excel_advierte_solo_en_la_sucursal_con_nombre_distinto(): void
    {
        $this->previsualizar('MELOXICAM 10TAB', ['Tinajon', 'Mazate'])
            ->assertSee('1 aviso(s)')
            ->assertSee('Registrado: Mazate: METFORMINA 1000')
            ->assertDontSee('Registrado: Tinajon');
    }

    public function test_excel_sin_confirmar_nombres_no_guarda_nada(): void
    {
        $preview = $this->previsualizar('MELOXICAM 10TAB', ['Tinajon', 'Mazate']);

        $this->confirmar($preview, ['Tinajon', 'Mazate'], ['0|' . $this->sucursales['Tinajon']->id . '|precio_venta'])
            ->assertRedirect(route('inventarios.carga-inicial'))
            ->assertSessionHas('error');

        $this->assertSame(['Tinajon' => 20.0, 'Garibaldi' => 21.0, 'Mazate' => 40.0], $this->precios());
        $this->assertSame(30, (int) Inventario::sum('existencia'));
    }

    public function test_excel_con_confirmacion_aplica(): void
    {
        $preview = $this->previsualizar('MELOXICAM 10TAB', ['Mazate']);

        $this->confirmar($preview, ['Mazate'], ['0|' . $this->sucursales['Mazate']->id . '|mismo'])
            ->assertRedirect(route('inventarios.index'))
            ->assertSessionHas('success');

        $this->assertSame('MELOXICAM 10TAB', Inventario::where('sucursal_id', $this->sucursales['Mazate']->id)->first()->nombre_local);
        $this->assertSame(40.0, $this->precios()['Mazate']); // confirmar el nombre no cambia el precio
    }

    public function test_excel_sin_conflicto_no_pide_confirmacion(): void
    {
        $preview = $this->previsualizar('METFORMINA 1000', ['Mazate']);
        $preview->assertDontSee('aviso(s)');

        $this->confirmar($preview, ['Mazate'])->assertSessionHas('success');
    }

    public function test_ranking_no_mezcla_productos_distintos_y_suma_los_iguales(): void
    {
        foreach (['Tinajon' => 3, 'Garibaldi' => 4, 'Mazate' => 5] as $sucursal => $cantidad) {
            $venta = Venta::create(['sucursal_id' => $this->sucursales[$sucursal]->id, 'user_id' => $this->super->id, 'numero_factura' => "R-$sucursal", 'subtotal' => $cantidad, 'descuento' => 0, 'total' => $cantidad, 'estado' => 'FINALIZADA']);
            DetalleVenta::create(['venta_id' => $venta->id, 'producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => 1, 'subtotal' => $cantidad]);
        }

        $ranking = $this->actingAs($this->super)->get(route('dashboard'))->assertOk()->viewData('topProductos');

        $this->assertCount(2, $ranking);
        $this->assertSame([7, 5], $ranking->pluck('total_vendido')->all());
        $this->assertSame('METFORMINA 1000', $ranking[1]->nombre);
    }
}
