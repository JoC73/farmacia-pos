<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\PremiumModule;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\CodigoCompartido;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class SinDuplicadosTest extends TestCase
{
    use RefreshDatabase;

    private array $sucursales = [];
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);
        PremiumModule::query()->update(['enabled' => true]);

        foreach (['Mazate', 'Garibaldi'] as $nombre) {
            $this->sucursales[$nombre] = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
        }

        $this->super = User::factory()->create();
        $this->super->forceFill(['estado' => true])->save();
        $this->super->assignRole('Super Usuario');

        $this->registrar('Mazate', '828', 'METFORMINA 1000', 'INFASA');
        $this->registrar('Mazate', '900', 'LOSARTAN 50', '');
    }

    private function registrar(string $sucursal, string $codigo, string $nombre, string $laboratorio): Inventario
    {
        $producto = Producto::firstOrCreate(['codigo_barra' => $codigo], ['nombre' => $nombre, 'laboratorio' => $laboratorio, 'costo' => 1, 'precio_venta' => 2, 'stock_minimo' => 1, 'estado' => true]);
        $inventario = Inventario::create(['producto_id' => $producto->id, 'sucursal_id' => $this->sucursales[$sucursal]->id, 'nombre_local' => $nombre, 'existencia' => 10, 'activo' => true]);
        $inventario->update(['laboratorio_local' => $laboratorio]);

        return $inventario;
    }

    private function crear(string $sucursal, string $codigo, string $nombre, string $laboratorio = '', array $extra = [])
    {
        return $this->actingAs($this->super)->post(route('productos.store'), array_merge([
            'sucursal_id' => $this->sucursales[$sucursal]->id, 'codigo_barra' => $codigo, 'nombre' => $nombre,
            'laboratorio' => $laboratorio, 'costo' => 1, 'precio_venta' => 2, 'stock_minimo' => 1,
        ], $extra));
    }

    private function enSucursal(string $sucursal): int
    {
        return Inventario::where('sucursal_id', $this->sucursales[$sucursal]->id)->count();
    }

    public function test_el_punto_decimal_distingue_medicamentos(): void
    {
        $this->assertNotSame(CodigoCompartido::clave('WARFARINA 2.5MG'), CodigoCompartido::clave('WARFARINA 25MG'));
        $this->assertNotSame(CodigoCompartido::clave('SOL 0.5%'), CodigoCompartido::clave('SOL 05%'));
        $this->assertSame(CodigoCompartido::clave('SOL 0,5 %'), CodigoCompartido::clave('sol 0.5%'));
        $this->assertSame(CodigoCompartido::clave('SOL .5%'), CodigoCompartido::clave('SOL 0.5%'));
        $this->assertSame(CodigoCompartido::clave('Acetaminofén  500mg'), CodigoCompartido::clave('ACETAMINOFEN 500 MG'));
    }

    public function test_crear_el_mismo_producto_con_otro_codigo_se_bloquea(): void
    {
        $this->crear('Mazate', '5000', 'Metformina  1000', 'infasa')->assertSessionHasErrors('duplicado');

        $this->assertSame(2, $this->enSucursal('Mazate'));
        $this->assertSame(2, Producto::count()); // no queda producto huerfano
    }

    public function test_la_confirmacion_de_nombre_no_permite_saltarse_el_bloqueo(): void
    {
        $this->crear('Mazate', '5000', 'METFORMINA 1000', 'INFASA', ['confirmo_mismo_producto' => 1])
            ->assertSessionHasErrors('duplicado');

        $this->assertSame(2, $this->enSucursal('Mazate'));
    }

    public function test_laboratorio_vacio_cuenta_como_posible_duplicado_y_otro_laboratorio_no(): void
    {
        $this->crear('Mazate', '5001', 'METFORMINA 1000', '')->assertSessionHasErrors('duplicado');
        $this->crear('Mazate', '5002', 'METFORMINA 1000', 'CAPLIN')->assertSessionHasNoErrors();

        $this->assertSame(3, $this->enSucursal('Mazate'));
    }

    public function test_otra_presentacion_o_decimal_no_es_duplicado(): void
    {
        $this->crear('Mazate', '5003', 'METFORMINA 500', 'INFASA')->assertSessionHasNoErrors();
        $this->crear('Mazate', '5004', 'WARFARINA 2.5')->assertSessionHasNoErrors();
        $this->crear('Mazate', '5005', 'WARFARINA 25')->assertSessionHasNoErrors();
    }

    public function test_el_mismo_producto_en_otra_sucursal_se_permite(): void
    {
        $this->crear('Garibaldi', '828', 'METFORMINA 1000', 'INFASA')->assertSessionHasNoErrors();

        $this->assertSame(1, $this->enSucursal('Garibaldi'));
    }

    public function test_un_desactivado_no_se_vuelve_a_crear(): void
    {
        Inventario::where('nombre_local', 'LOSARTAN 50')->update(['activo' => false]);

        $this->crear('Mazate', '5006', 'LOSARTAN 50')->assertSessionHasErrors('duplicado');

        $this->assertSame(2, $this->enSucursal('Mazate'));
    }

    public function test_renombrar_no_puede_crear_un_duplicado(): void
    {
        $losartan = Producto::where('codigo_barra', '900')->first();

        $this->actingAs($this->super)->put(route('productos.update', $losartan), [
            'codigo_barra' => '900', 'nombre' => 'METFORMINA 1000', 'costo' => 1, 'precio_venta' => 9, 'stock_minimo' => 1,
            'aplicar_en_sucursales' => 'seleccionadas', 'sucursal_ids' => [$this->sucursales['Mazate']->id], 'campos' => ['nombre', 'precio_venta'],
        ])->assertSessionHasErrors('duplicado');

        $this->assertSame(1, Inventario::where('nombre_local', 'LOSARTAN 50')->count());
        $this->assertSame(0, Inventario::where('precio_venta_local', 9)->count());
    }

    private function excel(array $filas): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'qa') . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($ruta);
        $writer->addRow(Row::fromValues(['codigo_barra', 'nombre', 'laboratorio', 'costo', 'precio_venta', 'existencia_inicial']));

        foreach ($filas as [$codigo, $nombre, $laboratorio]) {
            $writer->addRow(Row::fromValues([$codigo, $nombre, $laboratorio, 1, 2, 5]));
        }

        $writer->close();

        return new UploadedFile($ruta, 'c.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function previsualizar(array $filas, string $modo = 'actualizar')
    {
        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.preview'), [
            'sucursal_ids' => [$this->sucursales['Mazate']->id], 'modo_carga' => $modo, 'archivo' => $this->excel($filas),
        ])->assertOk();
    }

    private function confirmar($preview, string $modo = 'actualizar')
    {
        return $this->actingAs($this->super)->post(route('inventarios.carga-inicial.confirmar'), [
            'sucursal_ids' => [$this->sucursales['Mazate']->id], 'modo_carga' => $modo, 'preview_token' => $preview->viewData('previewToken'),
        ]);
    }

    public function test_excel_con_codigo_cambiado_de_un_producto_existente_se_bloquea(): void
    {
        foreach (['actualizar', 'reemplazar'] as $modo) {
            // escrito de otra forma: no coincide exacto, pero es el mismo producto
            $preview = $this->previsualizar([['7777', 'METFORMINA-1000', 'INFASA']], $modo);

            $preview->assertSee('ya esta registrado en Mazate con el codigo 828');
            $this->assertNull($preview->viewData('previewToken'));
        }

        $this->assertSame(2, $this->enSucursal('Mazate'));
        $this->assertSame(2, Producto::count());
    }

    public function test_excel_con_nombre_y_laboratorio_iguales_reutiliza_el_codigo_registrado(): void
    {
        $preview = $this->previsualizar([['7777', 'METFORMINA 1000', 'INFASA']]);

        $this->assertSame('828', $preview->viewData('previewRows')->first()['codigo_barra']);
        $this->confirmar($preview)->assertRedirect(route('inventarios.index'));

        $this->assertSame(2, $this->enSucursal('Mazate'));
        $this->assertSame(2, Producto::count());
        $this->assertDatabaseMissing('productos', ['codigo_barra' => '7777']);
    }

    public function test_excel_que_repite_un_producto_nuevo_con_dos_codigos_se_bloquea(): void
    {
        $preview = $this->previsualizar([['A1', 'OMEPRAZOL 20', ''], ['A2', 'Omeprazol  20', '']]);

        $preview->assertSee('se repite en la linea');
        $this->assertNull($preview->viewData('previewToken'));
    }

    public function test_excel_con_el_codigo_correcto_actualiza_sin_duplicar(): void
    {
        $preview = $this->previsualizar([['828', 'METFORMINA 1000', 'INFASA'], ['900', 'LOSARTAN 50', '']]);
        $this->confirmar($preview)->assertRedirect(route('inventarios.index'));

        $this->assertSame(2, $this->enSucursal('Mazate'));
        $this->assertSame(10, (int) Inventario::sum('existencia'));
    }

    public function test_si_el_duplicado_aparece_despues_de_la_vista_previa_no_se_guarda_nada(): void
    {
        $preview = $this->previsualizar([['B1', 'ENALAPRIL 10', ''], ['B2', 'AMLODIPINO 5', '']]);
        $this->registrar('Mazate', 'Z9', 'AMLODIPINO-5', '');

        $this->confirmar($preview)->assertRedirect(route('inventarios.carga-inicial'))->assertSessionHas('error');

        $this->assertDatabaseMissing('productos', ['codigo_barra' => 'B1']);
        $this->assertDatabaseMissing('productos', ['codigo_barra' => 'B2']);
    }

    public function test_duplicados_antiguos_no_impiden_actualizar(): void
    {
        $this->registrar('Mazate', '901', 'LOSARTAN 50', ''); // duplicado ya existente

        $preview = $this->previsualizar([['900', 'LOSARTAN 50', ''], ['901', 'LOSARTAN 50', '']]);

        $this->assertNotNull($preview->viewData('previewToken'));
        $this->confirmar($preview)->assertRedirect(route('inventarios.index'));
        $this->assertSame(3, $this->enSucursal('Mazate'));
    }
}
