<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\CorteMensualCaja;
use App\Models\Inventario;
use App\Models\MovimientoCaja;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlujoCompletoSucursalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_operacion_completa_con_inventarios_antiguos_ya_migrados(): void
    {
        $this->travelTo(now()->setDate(2026, 8, 10)->setTime(9, 0));
        $this->seed(RolesPermisosSeeder::class);

        $producto = Producto::create(['codigo_barra' => 'F-1', 'nombre' => 'Producto flujo', 'costo' => 5, 'precio_venta' => 100, 'stock_minimo' => 1, 'estado' => true]);
        $sucursales = [];

        foreach (['Mazate', 'Garibaldi', 'Tinajon'] as $nombre) {
            $sucursales[$nombre] = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
            // inventario antiguo: sin datos propios
            DB::table('inventarios')->insert(['producto_id' => $producto->id, 'sucursal_id' => $sucursales[$nombre]->id, 'existencia' => 50, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        $migracion = require base_path('database/migrations/2026_07_23_000001_independizar_datos_de_inventarios_por_sucursal.php');
        $rellenar = new \ReflectionMethod($migracion, 'rellenarDatosVacios');
        $rellenar->setAccessible(true);
        $rellenar->invoke($migracion);

        $admin = User::factory()->create();
        $admin->forceFill(['sucursal_id' => $sucursales['Garibaldi']->id, 'estado' => true])->save();
        $admin->assignRole('Administrador');
        $this->actingAs($admin);

        $inventario = fn (string $s) => Inventario::where('sucursal_id', $sucursales[$s]->id)->where('producto_id', $producto->id)->firstOrFail();

        // 1. Abrir caja
        $this->post(route('cajas.apertura.store'), ['monto_apertura' => 100])->assertRedirect(route('cajas.index'));
        $caja = Caja::firstOrFail();

        // 2. Cambio de precio local y venta
        $this->put(route('productos.update', $producto), ['precio_venta' => 120])->assertRedirect(route('productos.index'));
        $this->post(route('ventas.store'), ['productos' => [['producto_id' => $producto->id, 'cantidad' => 5]]])->assertRedirect(route('ventas.index'));
        $venta = Venta::firstOrFail();
        $this->assertSame(600.0, (float) $venta->total);
        $this->assertSame(45, (int) $inventario('Garibaldi')->existencia);

        // 3. Segunda venta y anulacion
        // varias ventas pueden ocurrir en el mismo segundo
        $this->post(route('ventas.store'), ['productos' => [['producto_id' => $producto->id, 'cantidad' => 1]]])->assertRedirect(route('ventas.index'));
        $anulable = Venta::latest('id')->firstOrFail();
        $this->post(route('ventas.anular', $anulable), ['motivo_anulacion' => 'Venta de prueba'])->assertRedirect(route('ventas.show', $anulable));
        $this->assertSame('ANULADA', $anulable->fresh()->estado);
        $this->assertSame(45, (int) $inventario('Garibaldi')->existencia);

        // 4. Compra
        $proveedor = Proveedor::create(['nombre' => 'Proveedor', 'estado' => true]);
        $this->post(route('compras.store'), ['proveedor_id' => $proveedor->id, 'productos' => [['producto_id' => $producto->id, 'cantidad' => 10, 'costo' => 6]]])->assertSessionHasNoErrors();
        $this->assertSame(55, (int) $inventario('Garibaldi')->existencia);

        // 5. Transferencia, edicion, segunda transferencia y anulacion
        $transferir = fn (array $extra) => $this->post(route('cajas.transferencia.store', $caja), array_merge(['referencia' => 'B-1', 'fecha_movimiento' => now()->format('Y-m-d H:i:s'), 'monto' => 200], $extra));
        $transferir(['form_token' => 't1'])->assertRedirect(route('cajas.index'));
        $transferir(['form_token' => 't1'])->assertRedirect(route('cajas.index')); // doble clic
        $primera = MovimientoCaja::where('tipo', 'TRANSFERENCIA_JEFE')->firstOrFail();
        $this->put(route('cajas.transferencia.update', [$caja, $primera]), ['referencia' => 'B-1', 'fecha_movimiento' => now()->format('Y-m-d H:i:s'), 'monto' => 250])->assertRedirect(route('cajas.show', $caja));
        $transferir(['form_token' => 't2', 'referencia' => 'B-2', 'monto' => 50, 'accion' => 'otra'])->assertRedirect(route('cajas.index'));
        $segunda = MovimientoCaja::where('referencia', 'B-2')->firstOrFail();
        $this->post(route('cajas.transferencia.anular', [$caja, $segunda]), ['motivo_anulacion' => 'Prueba de anulacion'])->assertRedirect(route('cajas.show', $caja));

        // 6. Cierre: 100 + 600 (ventas netas) - 250 = 450
        $this->post(route('cajas.cierre.store', $caja), ['monto_cierre' => 450])->assertRedirect(route('cajas.index'));
        $caja->refresh();
        $this->assertSame('CERRADA', $caja->estado);
        $this->assertSame(450.0, (float) $caja->total_sistema);
        $this->assertSame(0.0, (float) $caja->diferencia);

        // 7. Mes siguiente: corte mensual obligatorio y luego se puede vender
        $this->travelTo(now()->setDate(2026, 9, 2));
        $this->get(route('ventas.create'))->assertRedirect(route('cajas.corte-mensual'));
        $this->post(route('cajas.apertura.store'), [])->assertRedirect(route('cajas.index'));
        $this->post(route('cajas.corte-mensual.store'), ['periodo_year' => 2026, 'periodo_month' => 8, 'monto_transferido' => 400])->assertRedirect(route('cajas.index'));
        $this->assertSame(1, CorteMensualCaja::count());
        $this->get(route('ventas.create'))->assertOk();

        // 8. Las otras sucursales nunca cambiaron
        foreach (['Mazate', 'Tinajon'] as $otra) {
            $this->assertSame(50, (int) $inventario($otra)->existencia);
            $this->assertSame(100.0, $inventario($otra)->precio_venta_mostrado);
            $this->assertSame(5.0, $inventario($otra)->costo_mostrado);
        }
        $this->assertSame(120.0, $inventario('Garibaldi')->precio_venta_mostrado);
        $this->assertSame(100.0, (float) $producto->fresh()->precio_venta);

        // 9. Paginas principales cargan
        foreach (['dashboard', 'productos.index', 'productos.desactivados', 'inventarios.index', 'ventas.index', 'compras.index', 'compras.create', 'cajas.index', 'inventarios.entrada'] as $ruta) {
            $this->get(route($ruta))->assertOk();
        }
        $this->get(route('productos.sucursales', $producto))->assertOk();
        $this->get(route('cajas.show', $caja))->assertOk();
        $this->get(route('ventas.show', $venta))->assertOk();
    }
}
