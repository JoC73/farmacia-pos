<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\PremiumModule;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class SucursalAislamientoTest extends TestCase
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

        $this->super = $this->usuario('Super Usuario', null);
    }

    private function usuario(string $rol, ?string $sucursal): User
    {
        $user = User::factory()->create();
        $user->forceFill(['sucursal_id' => $sucursal ? $this->sucursales[$sucursal]->id : null, 'estado' => true])->save();
        $user->assignRole($rol);

        return $user;
    }

    private function alta(User $user, string $sucursal, array $extra = [])
    {
        return $this->actingAs($user)->post(route('productos.store'), array_merge([
            'sucursal_id' => $this->sucursales[$sucursal]->id,
            'codigo_barra' => 'X-1',
            'nombre' => 'Solo ' . $sucursal,
            'costo' => 3,
            'precio_venta' => 8,
            'stock_minimo' => 2,
            'existencia_inicial' => 10,
        ], $extra));
    }

    private function inventario(string $sucursal, string $codigo = 'X-1'): ?Inventario
    {
        return Inventario::with('producto')
            ->where('sucursal_id', $this->sucursales[$sucursal]->id)
            ->whereHas('producto', fn ($q) => $q->where('codigo_barra', $codigo))
            ->first();
    }

    private function buscarPos(string $sucursal): array
    {
        $cajero = $this->usuario('Cajero', $sucursal);

        return $this->actingAs($cajero)
            ->getJson(route('ventas.productos.buscar', ['q' => 'X-1']))
            ->assertOk()
            ->json();
    }

    private function enTres(): Producto
    {
        $this->alta($this->super, 'Mazate', ['nombre' => 'Compartido', 'precio_venta' => 10]);
        $this->alta($this->super, 'Garibaldi', ['nombre' => 'Compartido', 'precio_venta' => 17]);
        $this->alta($this->super, 'Tinajon', ['nombre' => 'Compartido', 'precio_venta' => 19]);

        return Producto::where('codigo_barra', 'X-1')->firstOrFail();
    }

    private function cambiarEstado(User $user, Producto $producto, string $accion, array $sucursales)
    {
        return $this->actingAs($user)->patch(route('productos.sucursales.update', $producto), [
            'accion' => $accion,
            'sucursal_ids' => array_map(fn ($s) => $this->sucursales[$s]->id, $sucursales),
        ]);
    }

    public function test_producto_nuevo_queda_solo_en_su_sucursal(): void
    {
        $this->alta($this->super, 'Garibaldi')->assertRedirect(route('productos.index'));

        $this->assertSame(1, Inventario::count());
        $this->assertCount(1, $this->buscarPos('Garibaldi'));
        $this->assertCount(0, $this->buscarPos('Mazate'));
        $this->assertCount(0, $this->buscarPos('Tinajon'));

        foreach (['Mazate', 'Tinajon'] as $otra) {
            $this->actingAs($this->usuario('Administrador', $otra))
                ->get(route('productos.index'))
                ->assertOk()
                ->assertDontSee('Solo Garibaldi');

            $this->actingAs($this->super)
                ->getJson(route('inventarios.entrada.productos.buscar', ['q' => 'X-1', 'sucursal_id' => $this->sucursales[$otra]->id]))
                ->assertOk()
                ->assertExactJson([]);
        }
    }

    public function test_mismo_codigo_en_otra_sucursal_tiene_datos_propios(): void
    {
        $this->alta($this->super, 'Garibaldi', ['laboratorio' => 'Lab Gari', 'descripcion' => 'Desc Gari']);
        $this->alta($this->usuario('Administrador', 'Mazate'), 'Mazate', ['nombre' => 'Nombre Mazate', 'costo' => 4, 'precio_venta' => 12, 'confirmo_mismo_producto' => 1])
            ->assertRedirect(route('productos.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, Producto::count());
        $gari = $this->inventario('Garibaldi');
        $mazate = $this->inventario('Mazate');

        $this->assertSame(['Solo Garibaldi', 8.0, 3.0, 'Lab Gari'], [$gari->nombre_mostrado, $gari->precio_venta_mostrado, $gari->costo_mostrado, $gari->laboratorio_mostrado]);
        $this->assertSame(['Nombre Mazate', 12.0, 4.0, '-'], [$mazate->nombre_mostrado, $mazate->precio_venta_mostrado, $mazate->costo_mostrado, $mazate->laboratorio_mostrado]);
        $this->assertSame('', $mazate->descripcion_local);
        $this->assertSame('Solo Garibaldi', Producto::first()->nombre);
    }

    public function test_no_se_repite_el_codigo_dentro_de_la_misma_sucursal(): void
    {
        $this->alta($this->super, 'Garibaldi');
        $this->alta($this->super, 'Garibaldi', ['precio_venta' => 99])->assertSessionHasErrors('codigo_barra');

        $this->assertSame(8.0, $this->inventario('Garibaldi')->precio_venta_mostrado);
    }

    public function test_administrador_desactiva_solo_en_su_sucursal_y_conserva_existencia(): void
    {
        $producto = $this->enTres();

        $this->cambiarEstado($this->usuario('Administrador', 'Garibaldi'), $producto, 'desactivar', ['Garibaldi'])
            ->assertRedirect(route('productos.sucursales', $producto));

        $this->assertFalse($this->inventario('Garibaldi')->activo);
        $this->assertSame(10, (int) $this->inventario('Garibaldi')->existencia);
        $this->assertTrue($this->inventario('Mazate')->activo);
        $this->assertTrue($this->inventario('Tinajon')->activo);
        $this->assertTrue((bool) $producto->fresh()->estado);
        $this->assertCount(0, $this->buscarPos('Garibaldi'));
        $this->assertCount(1, $this->buscarPos('Mazate'));
        $this->assertCount(1, $this->buscarPos('Tinajon'));
    }

    public function test_reactivar_devuelve_el_producto_con_sus_datos(): void
    {
        $producto = $this->enTres();
        $admin = $this->usuario('Administrador', 'Garibaldi');
        $this->cambiarEstado($admin, $producto, 'desactivar', ['Garibaldi']);

        $this->actingAs($admin)->get(route('productos.desactivados'))->assertOk()->assertSee('Compartido')->assertSee('Reactivar');

        $this->cambiarEstado($admin, $producto, 'activar', ['Garibaldi']);

        $gari = $this->inventario('Garibaldi');
        $this->assertTrue($gari->activo);
        $this->assertSame(17.0, $gari->precio_venta_mostrado);
        $this->assertSame(10, (int) $gari->existencia);
    }

    public function test_super_usuario_desactiva_varias_sucursales(): void
    {
        $producto = $this->enTres();

        $this->cambiarEstado($this->super, $producto, 'desactivar', ['Mazate', 'Tinajon']);

        $this->assertFalse($this->inventario('Mazate')->activo);
        $this->assertTrue($this->inventario('Garibaldi')->activo);
        $this->assertFalse($this->inventario('Tinajon')->activo);
    }

    public function test_permisos_de_desactivacion(): void
    {
        $producto = $this->enTres();

        $this->cambiarEstado($this->usuario('Administrador', 'Mazate'), $producto, 'desactivar', ['Garibaldi'])->assertForbidden();
        $this->cambiarEstado($this->usuario('Administrador', 'Mazate'), $producto, 'desactivar', ['Mazate', 'Garibaldi'])->assertForbidden();
        $this->cambiarEstado($this->usuario('Cajero', 'Garibaldi'), $producto, 'desactivar', ['Garibaldi'])->assertForbidden();
        $this->cambiarEstado($this->usuario('Encargado Inventario', 'Garibaldi'), $producto, 'desactivar', ['Garibaldi'])->assertForbidden();

        $this->assertSame(3, Inventario::where('activo', true)->count());
    }

    public function test_producto_desactivado_globalmente_antes_solo_vuelve_donde_se_elige(): void
    {
        $producto = $this->enTres();
        $producto->update(['estado' => false]); // boton "Desactivar" anterior

        $this->cambiarEstado($this->super, $producto, 'activar', ['Tinajon']);

        $this->assertTrue((bool) $producto->fresh()->estado);
        $this->assertTrue($this->inventario('Tinajon')->activo);
        $this->assertFalse($this->inventario('Mazate')->activo);
        $this->assertFalse($this->inventario('Garibaldi')->activo);
    }

    public function test_asignar_codigo_desactivado_globalmente_no_revive_otras_sucursales(): void
    {
        $this->alta($this->super, 'Garibaldi');
        Producto::first()->update(['estado' => false]);

        $this->alta($this->super, 'Mazate', ['confirmo_mismo_producto' => 1])->assertRedirect(route('productos.index'));

        $this->assertTrue($this->inventario('Mazate')->activo);
        $this->assertFalse($this->inventario('Garibaldi')->activo);
    }

    public function test_ya_no_existe_la_desactivacion_global(): void
    {
        $producto = $this->enTres();

        $this->actingAs($this->super)->delete('/productos/' . $producto->id)->assertStatus(405);

        $this->assertTrue((bool) $producto->fresh()->estado);
    }

    public function test_entrada_de_inventario_rechaza_productos_de_otra_sucursal(): void
    {
        $this->alta($this->super, 'Garibaldi');
        $producto = Producto::first();

        $this->actingAs($this->super)->post(route('inventarios.entrada.store'), [
            'sucursal_id' => $this->sucursales['Mazate']->id,
            'productos' => [['producto_id' => $producto->id, 'cantidad' => 5]],
        ])->assertSessionHasErrors('productos');

        $this->assertNull($this->inventario('Mazate'));

        $this->actingAs($this->super)->post(route('inventarios.entrada.store'), [
            'sucursal_id' => $this->sucursales['Garibaldi']->id,
            'productos' => [['producto_id' => $producto->id, 'cantidad' => 5]],
        ])->assertRedirect(route('inventarios.index'));

        $this->assertSame(15, (int) $this->inventario('Garibaldi')->existencia);
        $this->assertSame(8.0, $this->inventario('Garibaldi')->precio_venta_mostrado);
    }

    public function test_pantalla_de_entrada_carga(): void
    {
        $this->actingAs($this->usuario('Administrador', 'Mazate'))
            ->get(route('inventarios.entrada'))
            ->assertOk()
            ->assertSee('sucursal-destino', false);
    }

    public function test_compra_solo_con_productos_de_la_sucursal_y_no_afecta_a_otras(): void
    {
        $this->alta($this->super, 'Garibaldi');
        $producto = Producto::first();
        $proveedor = Proveedor::create(['nombre' => 'Proveedor QA', 'estado' => true]);

        $compra = fn (string $sucursal) => $this->actingAs($this->usuario('Administrador', $sucursal))
            ->post(route('compras.store'), [
                'proveedor_id' => $proveedor->id,
                'productos' => [['producto_id' => $producto->id, 'cantidad' => 4, 'costo' => 5]],
            ]);

        $compra('Mazate')->assertSessionHas('error');
        $this->assertNull($this->inventario('Mazate'));

        $compra('Garibaldi')->assertSessionHasNoErrors();
        $gari = $this->inventario('Garibaldi');
        $this->assertSame(14, (int) $gari->existencia);
        $this->assertSame(5.0, $gari->costo_mostrado);
        $this->assertSame(8.0, $gari->precio_venta_mostrado);
        $this->assertSame(3.0, (float) $producto->fresh()->costo);
    }

    private function fisico(): User
    {
        PremiumModule::query()->update(['enabled' => true]);

        return $this->super;
    }

    public function test_inventario_fisico_solo_incluye_y_acepta_productos_de_la_sucursal(): void
    {
        $this->alta($this->super, 'Garibaldi');
        $producto = Producto::first();
        $user = $this->fisico();

        $plantilla = function (string $sucursal) use ($user) {
            $respuesta = $this->actingAs($user)->get(route('inventarios.fisico.plantilla', ['sucursal_id' => $this->sucursales[$sucursal]->id]))->assertOk();
            $reader = new \OpenSpout\Reader\XLSX\Reader();
            $reader->open($respuesta->baseResponse->getFile()->getPathname());
            $filas = 0;
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    $filas++;
                }
            }
            $reader->close();

            return $filas - 1;
        };

        $this->assertSame(1, $plantilla('Garibaldi'));
        $this->assertSame(0, $plantilla('Mazate'));

        $csv = UploadedFile::fake()->createWithContent('fisico.csv', "producto_id,codigo_barra,existencia_fisica\n{$producto->id},X-1,7\n");

        $this->actingAs($user)->post(route('inventarios.fisico.preview'), [
            'sucursal_id' => $this->sucursales['Mazate']->id,
            'archivo' => $csv,
        ])->assertOk()->assertSee('no esta activo en esta sucursal');

        $this->assertNull($this->inventario('Mazate'));
    }
}
