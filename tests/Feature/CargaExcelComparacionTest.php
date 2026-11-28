<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\PremiumModule;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class CargaExcelComparacionTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADOS = ['codigo_barra', 'nombre', 'categoria', 'laboratorio', 'costo', 'precio_venta', 'stock_minimo', 'fecha_vencimiento', 'existencia_inicial', 'descripcion'];

    private array $sucursales = [];
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);
        PremiumModule::query()->update(['enabled' => true]);

        foreach (['Mazate', 'Garibaldi', 'Tinajon'] as $nombre) {
            $this->sucursales[$nombre] = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
        }

        $this->super = User::factory()->create();
        $this->super->forceFill(['estado' => true])->save();
        $this->super->assignRole('Super Usuario');

        $producto = Producto::create(['codigo_barra' => 'E-1', 'nombre' => 'Acetaminofen', 'laboratorio' => 'Lab', 'costo' => 6, 'precio_venta' => 10, 'stock_minimo' => 5, 'estado' => true]);

        foreach (['Mazate' => 10, 'Garibaldi' => 17, 'Tinajon' => 19] as $sucursal => $precio) {
            Inventario::create(['producto_id' => $producto->id, 'sucursal_id' => $this->sucursales[$sucursal]->id, 'precio_venta_local' => $precio, 'costo_local' => 6, 'fecha_vencimiento' => '2027-01-31', 'existencia' => 20, 'activo' => true]);
        }
    }

    private function fila(array $valores = []): array
    {
        $base = ['codigo_barra' => 'E-1', 'nombre' => 'Acetaminofen', 'categoria' => '', 'laboratorio' => '', 'costo' => 7, 'precio_venta' => 12, 'stock_minimo' => '', 'fecha_vencimiento' => '', 'existencia_inicial' => '', 'descripcion' => ''];

        return array_values(array_merge($base, $valores));
    }

    private function excel(array $filas): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'qa') . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($ruta);
        $writer->addRow(Row::fromValues(self::ENCABEZADOS));

        foreach ($filas as $fila) {
            $writer->addRow(Row::fromValues($fila));
        }

        $writer->close();

        return new UploadedFile($ruta, 'carga.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function ids(array $sucursales): array
    {
        return array_map(fn ($s) => $this->sucursales[$s]->id, $sucursales);
    }

    private function previsualizar(array $filas, array $sucursales, string $modo = 'actualizar')
    {
        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.preview'), [
            'sucursal_ids' => $this->ids($sucursales),
            'modo_carga' => $modo,
            'archivo' => $this->excel($filas),
        ])->assertOk();
    }

    private function confirmar($preview, array $sucursales, ?array $decisiones = null, string $modo = 'actualizar')
    {
        $datos = [
            'sucursal_ids' => $this->ids($sucursales),
            'modo_carga' => $modo,
            'preview_token' => $preview->viewData('previewToken'),
        ];

        if ($decisiones !== null) {
            $datos['decisiones'] = json_encode($decisiones);
        }

        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.confirmar'), $datos)
            ->assertRedirect(route('inventarios.index'))
            ->assertSessionHas('success');
    }

    private function inv(string $sucursal, string $codigo = 'E-1'): ?Inventario
    {
        return Inventario::with('producto')->where('sucursal_id', $this->sucursales[$sucursal]->id)
            ->whereHas('producto', fn ($q) => $q->where('codigo_barra', $codigo))->first();
    }

    private function datos(string $sucursal): array
    {
        $i = $this->inv($sucursal);

        return [$i->costo_mostrado, $i->precio_venta_mostrado, (int) $i->existencia, optional($i->fecha_vencimiento)->format('Y-m-d')];
    }

    private function decision(string $sucursal, string $campo, int $fila = 0): string
    {
        return $fila . '|' . $this->sucursales[$sucursal]->id . '|' . $campo;
    }

    public function test_vista_previa_muestra_actual_contra_excel_solo_de_las_sucursales_elegidas(): void
    {
        $this->previsualizar([$this->fila()], ['Garibaldi'])
            ->assertSee('Actual: Q 6.00')
            ->assertSee('Excel: Q 7.00')
            ->assertSee('Actual: Q 17.00')
            ->assertSee('Excel: Q 12.00')
            ->assertSee('Usar todo del Excel')
            ->assertSee('Mantener todo lo actual')
            ->assertDontSee('Actual: Q 19.00')
            ->assertDontSee('Actual: Q 10.00');

        $this->assertSame([6.0, 17.0, 20, '2027-01-31'], $this->datos('Garibaldi')); // previsualizar no cambia nada
    }

    public function test_por_defecto_se_mantiene_costo_y_precio_actual(): void
    {
        $preview = $this->previsualizar([$this->fila()], ['Garibaldi']);
        $this->confirmar($preview, ['Garibaldi']);

        $this->assertSame([6.0, 17.0, 20, '2027-01-31'], $this->datos('Garibaldi'));
    }

    public function test_decision_por_campo_y_por_sucursal(): void
    {
        $preview = $this->previsualizar([$this->fila()], ['Mazate', 'Garibaldi']);
        $this->confirmar($preview, ['Mazate', 'Garibaldi'], [
            $this->decision('Mazate', 'precio_venta'),
            $this->decision('Garibaldi', 'costo'),
        ]);

        $this->assertSame([6.0, 12.0, 20, '2027-01-31'], $this->datos('Mazate'));
        $this->assertSame([7.0, 17.0, 20, '2027-01-31'], $this->datos('Garibaldi'));
        $this->assertSame([6.0, 19.0, 20, '2027-01-31'], $this->datos('Tinajon'));
        $this->assertSame(10.0, (float) Producto::first()->precio_venta); // catalogo intacto
    }

    public function test_decision_para_una_sucursal_no_elegida_se_ignora(): void
    {
        $preview = $this->previsualizar([$this->fila()], ['Garibaldi']);
        $this->confirmar($preview, ['Garibaldi'], [$this->decision('Tinajon', 'precio_venta')]);

        $this->assertSame(19.0, $this->datos('Tinajon')[1]);
        $this->assertSame(17.0, $this->datos('Garibaldi')[1]);
    }

    public function test_celdas_vacias_conservan_costo_precio_fecha_y_existencia(): void
    {
        $preview = $this->previsualizar([$this->fila(['costo' => '', 'precio_venta' => ''])], ['Garibaldi']);
        $this->confirmar($preview, ['Garibaldi'], [
            $this->decision('Garibaldi', 'costo'),
            $this->decision('Garibaldi', 'precio_venta'),
        ]);

        $this->assertSame([6.0, 17.0, 20, '2027-01-31'], $this->datos('Garibaldi'));
        $this->assertSame('Lab', $this->inv('Garibaldi')->laboratorio_mostrado);
        $this->assertSame(5, $this->inv('Garibaldi')->stock_minimo_mostrado);
    }

    public function test_existencia_y_fecha_con_valor_se_aplican(): void
    {
        $preview = $this->previsualizar([$this->fila(['existencia_inicial' => 0, 'fecha_vencimiento' => '2028-02-15'])], ['Garibaldi']);
        $this->confirmar($preview, ['Garibaldi']);

        $this->assertSame([6.0, 17.0, 0, '2028-02-15'], $this->datos('Garibaldi'));
        $this->assertDatabaseHas('movimiento_inventarios', ['existencia_anterior' => 20, 'existencia_nueva' => 0]);
    }

    public function test_producto_nuevo_queda_solo_en_las_sucursales_elegidas(): void
    {
        $preview = $this->previsualizar([$this->fila(['codigo_barra' => 'N-1', 'nombre' => 'Nuevo', 'costo' => 2, 'precio_venta' => 4, 'existencia_inicial' => 9])], ['Garibaldi']);
        $preview->assertSee('Nuevo en la sucursal');
        $this->confirmar($preview, ['Garibaldi']);

        $this->assertSame(4.0, $this->inv('Garibaldi', 'N-1')->precio_venta_mostrado);
        $this->assertSame(9, (int) $this->inv('Garibaldi', 'N-1')->existencia);
        $this->assertNull($this->inv('Mazate', 'N-1'));
        $this->assertNull($this->inv('Tinajon', 'N-1'));
    }

    public function test_producto_nuevo_sin_costo_o_precio_se_rechaza(): void
    {
        $preview = $this->previsualizar([$this->fila(['codigo_barra' => 'N-2', 'nombre' => 'Sin precio', 'precio_venta' => ''])], ['Garibaldi']);

        $preview->assertSee('costo y precio_venta son obligatorios');
        $this->assertNull($preview->viewData('previewToken'));
        $this->assertSame(1, Producto::count());
    }

    public function test_codigos_generados_funcionan_sin_codigo_en_el_excel(): void
    {
        $preview = $this->previsualizar([$this->fila(['codigo_barra' => '', 'nombre' => 'Sin codigo'])], ['Tinajon']);
        $this->confirmar($preview, ['Tinajon']);

        $this->assertDatabaseHas('productos', ['nombre' => 'Sin codigo', 'codigo_barra' => '001']);
    }

    public function test_modo_reemplazar_solo_oculta_en_la_sucursal_elegida(): void
    {
        $fila = $this->fila(['codigo_barra' => 'N-3', 'nombre' => 'Unico', 'existencia_inicial' => 3]);
        $preview = $this->previsualizar([$fila], ['Garibaldi'], 'reemplazar');
        $this->confirmar($preview, ['Garibaldi'], null, 'reemplazar');

        $this->assertFalse($this->inv('Garibaldi')->activo);
        $this->assertTrue($this->inv('Mazate')->activo);
        $this->assertTrue($this->inv('Tinajon')->activo);
        $this->assertSame(20, (int) $this->inv('Mazate')->existencia);
    }

    public function test_archivo_grande_con_todas_las_decisiones(): void
    {
        $filas = [];
        $decisiones = [];
        $todas = ['Mazate', 'Garibaldi', 'Tinajon'];

        for ($i = 0; $i < 220; $i++) {
            $producto = Producto::create(['codigo_barra' => "G-$i", 'nombre' => "Grande $i", 'costo' => 1, 'precio_venta' => 2, 'stock_minimo' => 1, 'estado' => true]);

            foreach ($todas as $sucursal) {
                Inventario::create(['producto_id' => $producto->id, 'sucursal_id' => $this->sucursales[$sucursal]->id, 'existencia' => 1, 'activo' => true]);
                $decisiones[] = $this->decision($sucursal, 'costo', $i);
                $decisiones[] = $this->decision($sucursal, 'precio_venta', $i);
            }

            $filas[] = $this->fila(['codigo_barra' => "G-$i", 'nombre' => "Grande $i", 'costo' => 3, 'precio_venta' => 5]);
        }

        $this->assertGreaterThan(1000, count($decisiones)); // mas que max_input_vars

        $preview = $this->previsualizar($filas, $todas);
        $this->confirmar($preview, $todas, $decisiones);

        $this->assertSame(660, Inventario::where('precio_venta_local', 5)->where('costo_local', 3)->count());
    }
}
