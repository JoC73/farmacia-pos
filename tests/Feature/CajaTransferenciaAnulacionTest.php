<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CajaTransferenciaAnulacionTest extends TestCase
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

    /** @return array{0: Caja, 1: MovimientoCaja} apertura 100, venta 900, transferencia 300 */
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

    private function anular(User $user, Caja $caja, MovimientoCaja $movimiento, string $motivo = 'Monto digitado incorrecto')
    {
        return $this->actingAs($user)
            ->post(route('cajas.transferencia.anular', [$caja, $movimiento]), ['motivo_anulacion' => $motivo]);
    }

    public function test_cajero_anula_transferencia_con_motivo_y_queda_registro(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($cajero, $caja, $transferencia)
            ->assertRedirect(route('cajas.show', $caja))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('movimiento_cajas', [
            'id' => $transferencia->id,
            'anulada_por' => $cajero->id,
            'motivo_anulacion' => 'Monto digitado incorrecto',
            'monto' => 300,
        ]);
        $this->assertNotNull(MovimientoCaja::withoutGlobalScope('vigentes')->find($transferencia->id)->anulada_at);
    }

    public function test_el_efectivo_anulado_vuelve_al_disponible_y_el_cierre_lo_refleja(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        // antes: 100 + 900 - 300 = 700
        $this->actingAs($cajero)
            ->get(route('cajas.transferencia', $caja))
            ->assertOk()
            ->assertSee('700.00');

        $this->anular($cajero, $caja, $transferencia);

        // despues: 100 + 900 = 1000
        $this->actingAs($cajero)
            ->get(route('cajas.transferencia', $caja))
            ->assertOk()
            ->assertSee('1,000.00');

        $this->actingAs($cajero)
            ->post(route('cajas.cierre.store', $caja), ['monto_cierre' => 1000])
            ->assertRedirect(route('cajas.index'));

        $caja->refresh();
        $this->assertSame(1000.0, (float) $caja->total_sistema);
        $this->assertSame(0.0, (float) $caja->diferencia);
    }

    public function test_permite_registrar_una_transferencia_correcta_despues_de_anular(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($cajero, $caja, $transferencia);

        $this->actingAs($cajero)
            ->post(route('cajas.transferencia.store', $caja), [
                'referencia' => 'BOLETA-1-CORREGIDA',
                'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
                'monto' => 1000,
            ])
            ->assertRedirect(route('cajas.index'));

        $this->assertSame(1, MovimientoCaja::where('caja_id', $caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->count());
        $this->assertSame(2, MovimientoCaja::withoutGlobalScope('vigentes')->where('caja_id', $caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->count());
    }

    public function test_motivo_es_obligatorio(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($cajero, $caja, $transferencia, '')->assertSessionHasErrors('motivo_anulacion');
        $this->anular($cajero, $caja, $transferencia, 'abc')->assertSessionHasErrors('motivo_anulacion');

        $this->assertNull($transferencia->fresh()->anulada_at);
    }

    public function test_no_se_anula_en_caja_cerrada(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero, 'CERRADA');

        $this->anular($cajero, $caja, $transferencia)->assertForbidden();

        $this->assertNull($transferencia->fresh()->anulada_at);
    }

    public function test_no_se_anula_dos_veces(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($cajero, $caja, $transferencia);
        $primera = MovimientoCaja::withoutGlobalScope('vigentes')->find($transferencia->id)->anulada_at;

        $this->anular($cajero, $caja, $transferencia, 'Otro motivo distinto')->assertNotFound();

        $this->assertEquals(
            $primera,
            MovimientoCaja::withoutGlobalScope('vigentes')->find($transferencia->id)->anulada_at
        );
    }

    public function test_no_se_edita_una_transferencia_anulada(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($cajero, $caja, $transferencia);

        $this->actingAs($cajero)
            ->put(route('cajas.transferencia.update', [$caja, $transferencia]), [
                'referencia' => 'X',
                'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
                'monto' => 10,
            ])
            ->assertNotFound();
    }

    public function test_no_se_anula_transferencia_de_otra_sucursal(): void
    {
        $mazate = $this->sucursal('FarmaVida Mazate');
        $otra = $this->sucursal('Garibaldi');
        $cajeroMazate = $this->usuario($mazate, 'Cajero');
        $cajeroOtra = $this->usuario($otra, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($mazate, $cajeroMazate);

        $this->anular($cajeroOtra, $caja, $transferencia)->assertForbidden();

        $this->assertNull($transferencia->fresh()->anulada_at);
    }

    public function test_no_se_anulan_transferencias_de_corte_mensual_ni_otros_movimientos(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);
        $venta = $caja->movimientos()->where('tipo', 'VENTA')->first();
        $transferencia->update(['es_corte_mensual' => true]);

        $this->anular($cajero, $caja, $transferencia)->assertForbidden();
        $this->anular($cajero, $caja, $venta)->assertForbidden();

        $this->assertNull($transferencia->fresh()->anulada_at);
        $this->assertNull($venta->fresh()->anulada_at);
    }

    public function test_usuario_sin_permisos_de_caja_no_puede_anular(): void
    {
        $sucursal = $this->sucursal();
        $cajero = $this->usuario($sucursal, 'Cajero');
        $inventario = $this->usuario($sucursal, 'Encargado Inventario');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $cajero);

        $this->anular($inventario, $caja, $transferencia)->assertForbidden();
    }

    public function test_administrador_puede_anular(): void
    {
        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $admin);

        $this->anular($admin, $caja, $transferencia)->assertRedirect(route('cajas.show', $caja));

        $this->assertNotNull(MovimientoCaja::withoutGlobalScope('vigentes')->find($transferencia->id)->anulada_at);
    }

    public function test_totales_de_dashboard_reportes_y_venta_excluyen_anuladas(): void
    {
        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $admin);

        $this->anular($admin, $caja, $transferencia);

        $this->assertSame(0.0, (float) MovimientoCaja::where('tipo', 'TRANSFERENCIA_JEFE')->sum('monto'));

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('reportes.movimientos-sucursal'))->assertOk();
    }

    public function test_pantallas_muestran_la_anulada_marcada_y_sin_acciones(): void
    {
        $sucursal = $this->sucursal();
        $admin = $this->usuario($sucursal, 'Administrador');
        [$caja, $transferencia] = $this->cajaConTransferencia($sucursal, $admin);

        $this->anular($admin, $caja, $transferencia, 'Boleta equivocada');

        $this->actingAs($admin)
            ->get(route('cajas.show', $caja))
            ->assertOk()
            ->assertSee('ANULADA')
            ->assertSee('Boleta equivocada')
            ->assertDontSee(route('cajas.transferencia.edit', [$caja, $transferencia]), false)
            ->assertDontSee(route('cajas.transferencia.anular', [$caja, $transferencia]), false);

        $this->actingAs($admin)
            ->get(route('cajas.index'))
            ->assertOk()
            ->assertSee('ANULADA');
    }
}
