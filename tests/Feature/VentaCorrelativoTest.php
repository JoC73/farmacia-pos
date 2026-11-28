<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Inventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VentaCorrelativoTest extends TestCase
{
    use RefreshDatabase;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);
        $this->producto = Producto::create(['codigo_barra' => 'C-1', 'nombre' => 'Correlativo', 'costo' => 1, 'precio_venta' => 10, 'stock_minimo' => 1, 'estado' => true]);
    }

    /** @return array{0: Sucursal, 1: User, 2: Caja} */
    private function mostrador(string $nombre, int $existencia = 100): array
    {
        $sucursal = Sucursal::create(['nombre' => $nombre, 'estado' => true]);
        $user = User::factory()->create();
        $user->forceFill(['sucursal_id' => $sucursal->id, 'estado' => true])->save();
        $user->assignRole('Cajero');
        $caja = Caja::create(['sucursal_id' => $sucursal->id, 'user_id' => $user->id, 'monto_apertura' => 0, 'fecha_apertura' => now(), 'estado' => 'ABIERTA']);
        Inventario::create(['producto_id' => $this->producto->id, 'sucursal_id' => $sucursal->id, 'existencia' => $existencia, 'activo' => true]);

        return [$sucursal, $user, $caja];
    }

    private function vender(User $user, int $cantidad = 1)
    {
        return $this->actingAs($user)->post(route('ventas.store'), [
            'productos' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad]],
        ]);
    }

    public function test_varias_ventas_en_el_mismo_segundo_reciben_numeros_consecutivos(): void
    {
        [$sucursal, $user] = $this->mostrador('Mazate');

        foreach (range(1, 5) as $i) {
            $this->vender($user)->assertRedirect(route('ventas.index'));
        }

        $this->assertSame(
            array_map(fn ($n) => sprintf('FAC-%02d-%06d', $sucursal->id, $n), range(1, 5)),
            Venta::orderBy('id')->pluck('numero_factura')->all()
        );
    }

    public function test_cada_sucursal_tiene_su_propio_correlativo(): void
    {
        [$a, $userA] = $this->mostrador('Mazate');
        [$b, $userB] = $this->mostrador('Garibaldi');

        $this->vender($userA);
        $this->vender($userB);
        $this->vender($userA);

        $this->assertSame(
            [sprintf('FAC-%02d-000001', $a->id), sprintf('FAC-%02d-000001', $b->id), sprintf('FAC-%02d-000002', $a->id)],
            Venta::orderBy('id')->pluck('numero_factura')->all()
        );
    }

    public function test_venta_fallida_no_consume_numero_ni_cambia_existencia(): void
    {
        [$sucursal, $user] = $this->mostrador('Mazate', 3);

        $this->vender($user, 10)->assertStatus(400);
        $this->assertSame(0, Venta::count());
        $this->assertSame(3, (int) Inventario::first()->existencia);

        $this->vender($user, 1);
        $this->assertSame(sprintf('FAC-%02d-000001', $sucursal->id), Venta::first()->numero_factura);
    }

    public function test_facturas_antiguas_se_conservan_y_no_chocan(): void
    {
        [$sucursal, $user, $caja] = $this->mostrador('Mazate');
        Venta::create(['sucursal_id' => $sucursal->id, 'user_id' => $user->id, 'numero_factura' => 'FAC-1790000000', 'subtotal' => 1, 'descuento' => 0, 'total' => 1, 'estado' => 'FINALIZADA']);

        $this->vender($user);

        $this->assertDatabaseHas('ventas', ['numero_factura' => 'FAC-1790000000']);
        $this->assertDatabaseHas('ventas', ['numero_factura' => sprintf('FAC-%02d-000001', $sucursal->id)]);
    }

    public function test_anulacion_revierte_la_venta_correcta(): void
    {
        [, $cajero, $caja] = $this->mostrador('Mazate');
        $this->vender($cajero, 2);
        $this->vender($cajero, 5);
        $primera = Venta::orderBy('id')->first();

        $admin = User::factory()->create();
        $admin->forceFill(['sucursal_id' => $caja->sucursal_id, 'estado' => true])->save();
        $admin->assignRole('Administrador');

        $this->actingAs($admin)->post(route('ventas.anular', $primera), ['motivo_anulacion' => 'Error de cobro'])
            ->assertRedirect(route('ventas.show', $primera));

        $this->assertSame(95, (int) Inventario::first()->existencia);
        $this->assertSame(20.0, (float) DB::table('movimiento_cajas')->where('tipo', 'EGRESO')->sum('monto'));
    }

    public function test_rechaza_el_mismo_producto_repetido_en_la_venta(): void
    {
        [, $user] = $this->mostrador('Mazate', 3);

        $this->actingAs($user)->post(route('ventas.store'), [
            'productos' => [
                ['producto_id' => $this->producto->id, 'cantidad' => 3],
                ['producto_id' => $this->producto->id, 'cantidad' => 3],
            ],
        ])->assertSessionHasErrors('productos.0.producto_id');

        $this->assertSame(0, Venta::count());
        $this->assertSame(3, (int) Inventario::first()->existencia);
    }
}
