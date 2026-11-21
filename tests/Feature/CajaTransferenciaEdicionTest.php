<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\CorteMensualCaja;
use App\Models\MovimientoCaja;
use App\Models\MovimientoCajaEdicion;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CajaTransferenciaEdicionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);
    }

    private function sucursal(string $nombre = 'FarmaVida Mazate'): Sucursal
    {
        return Sucursal::create(['nombre' => $nombre, 'estado' => true]);
    }

    private function usuario(Sucursal $sucursal, string $rol): User
    {
        $user = User::factory()->create();
        $user->forceFill(['sucursal_id' => $sucursal->id, 'estado' => true])->save();
        $user->assignRole($rol);

        return $user;
    }

    /** @return array{0: Caja, 1: MovimientoCaja} caja con apertura 100, venta 900 y transferencia 300 */
    private function cajaConTransferencia(Sucursal $sucursal, User $user, string $estado = 'ABIERTA'): array
    {
        $caja = Caja::create([
            'sucursal_id' => $sucursal->id,
            'user_id' => $user->id,
            'monto_apertura' => 100,
            'fecha_apertura' => now(),
            'estado' => $estado,
        ]);

        MovimientoCaja::create([
            'caja_id' => $caja->id,
            'user_id' => $user->id,
            'tipo' => 'VENTA',
            'monto' => 900,
            'fecha_movimiento' => now(),
            'referencia' => 'FAC-X',
        ]);

        $transferencia = MovimientoCaja::create([
            'caja_id' => $caja->id,
            'user_id' => $user->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 300,
            'fecha_movimiento' => now()->subHour(),
            'referencia' => 'BOLETA-1',
            'descripcion' => 'Transferencia a jefe',
        ]);

        return [$caja, $transferencia];
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'referencia' => 'BOLETA-1',
            'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
            'monto' => 300,
            'descripcion' => 'Transferencia a jefe',
        ], $override);
    }

    public function test_cajero_edita_transferencia_y_queda_historial_automatico(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($cajero)
            ->get(route('cajas.transferencia.edit', [$caja, $transferencia]))
            ->assertOk()
            ->assertSee('Esta transferencia no ha sido editada.');

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload([
                'monto' => 450,
                'referencia' => 'BOLETA-2',
            ]))
            ->assertRedirect(route('cajas.show', $caja));

        $this->assertDatabaseHas('movimiento_cajas', [
            'id' => $transferencia->id,
            'monto' => 450,
            'referencia' => 'BOLETA-2',
        ]);

        $this->assertDatabaseHas('movimiento_caja_ediciones', [
            'movimiento_caja_id' => $transferencia->id,
            'user_id' => $cajero->id,
            'monto_anterior' => 300,
            'monto_nuevo' => 450,
            'referencia_anterior' => 'BOLETA-1',
            'referencia_nueva' => 'BOLETA-2',
        ]);
    }

    public function test_permite_multiples_ediciones_sin_pedir_comentario(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        foreach ([310, 320, 330, 340] as $monto) {
            $this->actingAs($cajero)
                ->put(route('cajas.transferencia.update', [$caja, $transferencia]), [
                    'referencia' => 'BOLETA-1',
                    'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
                    'monto' => $monto,
                ])
                ->assertRedirect(route('cajas.show', $caja));
        }

        $this->assertSame(340.0, (float) $transferencia->fresh()->monto);
        $this->assertSame(4, MovimientoCajaEdicion::where('movimiento_caja_id', $transferencia->id)->count());
    }

    public function test_administrador_tambien_puede_editar(): void
    {
        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $admin);

        $this->actingAs($admin)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 200]))
            ->assertRedirect(route('cajas.show', $caja));

        $this->assertSame(200.0, (float) $transferencia->fresh()->monto);
    }

    public function test_sin_cambios_no_genera_historial(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), [
                'referencia' => 'BOLETA-1',
                'fecha_movimiento' => $transferencia->fecha_movimiento->format('Y-m-d H:i:s'),
                'monto' => 300,
                'descripcion' => 'Transferencia a jefe',
            ])
            ->assertRedirect(route('cajas.show', $caja));

        $this->assertSame(0, MovimientoCajaEdicion::count());
    }

    public function test_no_se_edita_en_caja_cerrada(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero, 'CERRADA');

        $this->actingAs($cajero)
            ->get(route('cajas.transferencia.edit', [$caja, $transferencia]))
            ->assertForbidden();

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 10]))
            ->assertForbidden();

        $this->assertSame(300.0, (float) $transferencia->fresh()->monto);
        $this->assertSame(0, MovimientoCajaEdicion::count());
    }

    public function test_no_supera_el_efectivo_disponible(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        // disponible sin esta transferencia = 100 + 900 = 1000
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($cajero)
            ->from(route('cajas.transferencia.edit', [$caja, $transferencia]))
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 1000.01]))
            ->assertSessionHasErrors('monto');

        $this->assertSame(300.0, (float) $transferencia->fresh()->monto);

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 1000]))
            ->assertRedirect(route('cajas.show', $caja));

        $this->assertSame(1000.0, (float) $transferencia->fresh()->monto);
    }

    public function test_no_se_edita_transferencia_de_otra_sucursal(): void
    {
        $mazate = $this->sucursal('FarmaVida Mazate');
        $otra = $this->sucursal('Garibaldi');
        $cajeroMazate = $this->usuario($mazate, 'Cajero');
        $cajeroOtra = $this->usuario($otra, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($mazate, $cajeroMazate);

        $this->actingAs($cajeroOtra)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 10]))
            ->assertForbidden();

        $this->assertSame(300.0, (float) $transferencia->fresh()->monto);
    }

    public function test_no_se_puede_editar_un_movimiento_de_otra_caja_ni_que_no_sea_transferencia(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);
        [$otraCaja] = $this->cajaConTransferencia($sucursal, $cajero, 'CERRADA');
        $venta = $caja->movimientos()->where('tipo', 'VENTA')->first();

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$otraCaja, $transferencia]), $this->payload())
            ->assertForbidden();

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $venta]), $this->payload(['monto' => 1]))
            ->assertForbidden();

        $this->assertSame(900.0, (float) $venta->fresh()->monto);
    }

    public function test_transferencia_de_corte_mensual_no_es_editable(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);
        $transferencia->update(['es_corte_mensual' => true]);

        $this->actingAs($cajero)
            ->get(route('cajas.transferencia.edit', [$caja, $transferencia]))
            ->assertForbidden();

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 10]))
            ->assertForbidden();
    }

    public function test_usuario_sin_permisos_de_caja_no_puede_editar(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        $inventario = $this->usuario($sucursal, 'Encargado Inventario');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($inventario)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 10]))
            ->assertForbidden();
    }

    public function test_el_cierre_toma_el_monto_editado(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 400]));

        // 100 + 900 - 400 = 600
        $this->actingAs($cajero)
            ->post(route('cajas.cierre.store', $caja), ['monto_cierre' => 600])
            ->assertRedirect(route('cajas.index'));

        $caja->refresh();
        $this->assertSame('CERRADA', $caja->estado);
        $this->assertSame(600.0, (float) $caja->total_sistema);
        $this->assertSame(0.0, (float) $caja->diferencia);

        // ya cerrada: no se puede volver a editar
        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), $this->payload(['monto' => 10]))
            ->assertForbidden();
    }

    public function test_corte_mensual_marca_su_transferencia_como_no_editable(): void
    {
        $this->travelTo(now()->setDate(2026, 8, 5));

        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');

        $caja = Caja::create([
            'sucursal_id' => $sucursal->id,
            'user_id' => $admin->id,
            'monto_apertura' => 500,
            'fecha_apertura' => now()->setDate(2026, 7, 10),
            'estado' => 'ABIERTA',
        ]);

        $this->actingAs($admin)
            ->post(route('cajas.corte-mensual.store'), [
                'periodo_year' => 2026,
                'periodo_month' => 7,
                'monto_transferido' => 200,
            ])
            ->assertRedirect(route('cajas.index'));

        $this->assertSame(1, CorteMensualCaja::count());

        $movimiento = MovimientoCaja::where('caja_id', $caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->first();
        $this->assertNotNull($movimiento);
        $this->assertTrue($movimiento->es_corte_mensual);
    }

    public function test_pantalla_de_caja_muestra_editar_solo_en_cajas_abiertas(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$abierta, $transferenciaAbierta] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->actingAs($cajero)
            ->get(route('cajas.show', $abierta))
            ->assertOk()
            ->assertSee(route('cajas.transferencia.edit', [$abierta, $transferenciaAbierta]), false);

        $abierta->update(['estado' => 'CERRADA']);

        $this->actingAs($cajero)
            ->get(route('cajas.show', $abierta))
            ->assertOk()
            ->assertDontSee(route('cajas.transferencia.edit', [$abierta, $transferenciaAbierta]), false);
    }

    public function test_migracion_marca_transferencias_de_cortes_existentes(): void
    {
        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');
        [$caja, $transferenciaCorte] = $this->cajaConTransferencia($sucursal, $admin);
        $transferenciaManual = MovimientoCaja::create([
            'caja_id' => $caja->id,
            'user_id' => $admin->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 300,
            'fecha_movimiento' => now(),
            'referencia' => 'BOLETA-MANUAL',
        ]);
        $transferenciaCorte->update(['referencia' => 'CORTE-MENSUAL-2026-07']);

        CorteMensualCaja::create([
            'sucursal_id' => $sucursal->id,
            'caja_id' => $caja->id,
            'user_id' => $admin->id,
            'periodo_year' => 2026,
            'periodo_month' => 7,
            'saldo_inicial' => 100,
            'ventas' => 900,
            'egresos' => 0,
            'transferencias_previas' => 0,
            'disponible_antes' => 1000,
            'monto_transferido' => 300,
            'saldo_restante' => 700,
            'fecha_corte' => now(),
        ]);

        $migration = require base_path('database/migrations/2026_07_20_000001_add_transfer_edit_history.php');
        $metodo = new \ReflectionMethod($migration, 'marcarTransferenciasDeCortesExistentes');
        $metodo->setAccessible(true);
        $metodo->invoke($migration);

        $this->assertTrue($transferenciaCorte->fresh()->es_corte_mensual);
        $this->assertFalse($transferenciaManual->fresh()->es_corte_mensual);
    }
}
