<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CajaDobleEnvioTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;
    private User $cajero;
    private Caja $caja;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);

        $this->sucursal = Sucursal::create(['nombre' => 'FarmaVida Mazate', 'estado' => true]);

        $this->cajero = User::factory()->create();
        $this->cajero->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $this->cajero->assignRole('Cajero');

        $this->caja = Caja::create([
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $this->cajero->id,
            'monto_apertura' => 100,
            'fecha_apertura' => now(),
            'estado' => 'ABIERTA',
        ]);

        MovimientoCaja::create([
            'caja_id' => $this->caja->id,
            'user_id' => $this->cajero->id,
            'tipo' => 'VENTA',
            'monto' => 900,
            'fecha_movimiento' => now(),
            'referencia' => 'FAC-X',
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'referencia' => 'BOLETA-1',
            'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
            'monto' => 300,
            'descripcion' => 'Transferencia a jefe',
            'form_token' => 'token-abc',
        ], $override);
    }

    private function transferenciasVigentes(): int
    {
        return MovimientoCaja::where('caja_id', $this->caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->count();
    }

    public function test_doble_clic_con_el_mismo_formulario_registra_una_sola_transferencia(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload())
            ->assertRedirect(route('cajas.index'));

        $segunda = $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $segunda->assertRedirect(route('cajas.index'));
        $segunda->assertSessionHas('success');
        $this->assertSame(1, $this->transferenciasVigentes());
    }

    public function test_formulario_repetido_no_duplica_aunque_la_primera_se_anule(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $movimiento = MovimientoCaja::where('form_token', 'token-abc')->first();
        $movimiento->update(['anulada_at' => now(), 'anulada_por' => $this->cajero->id, 'motivo_anulacion' => 'prueba anulada']);

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $this->assertSame(0, $this->transferenciasVigentes());
    }

    public function test_segunda_transferencia_distinta_reciente_muestra_aviso_y_no_se_guarda(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $respuesta = $this->actingAs($this->cajero)
            ->from(route('cajas.transferencia', $this->caja))
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                'form_token' => 'token-otro',
                'monto' => 320,
            ]));

        $respuesta->assertRedirect(route('cajas.transferencia', $this->caja));
        $respuesta->assertSessionHas('duplicado');
        $this->assertSame(1, $this->transferenciasVigentes());

        $this->actingAs($this->cajero)
            ->get(route('cajas.transferencia', $this->caja))
            ->assertOk();
    }

    public function test_el_aviso_se_muestra_en_pantalla_con_las_dos_opciones(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $this->actingAs($this->cajero)
            ->withSession(['duplicado' => ['id' => 1, 'monto' => 300.0, 'referencia' => 'BOLETA-1', 'usuario' => 'Maria', 'hace' => 2]])
            ->get(route('cajas.transferencia', $this->caja))
            ->assertOk()
            ->assertSee('Posible transferencia duplicada')
            ->assertSee('Es una correccion')
            ->assertSee('Es otra transferencia distinta');
    }

    public function test_corregir_anula_la_anterior_y_solo_cuenta_la_nueva(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());
        $anterior = MovimientoCaja::where('form_token', 'token-abc')->first();

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                'form_token' => 'token-nuevo',
                'monto' => 350,
                'referencia' => 'BOLETA-1-CORREGIDA',
                'accion' => 'corregir',
                'reemplaza_id' => $anterior->id,
            ]))
            ->assertRedirect(route('cajas.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, $this->transferenciasVigentes());
        $this->assertSame(350.0, (float) MovimientoCaja::where('caja_id', $this->caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->sum('monto'));

        $anterior = MovimientoCaja::withoutGlobalScope('vigentes')->find($anterior->id);
        $this->assertNotNull($anterior->anulada_at);
        $this->assertStringContainsString('Reemplazada por correccion', $anterior->motivo_anulacion);
        $this->assertSame($this->cajero->id, $anterior->anulada_por);
    }

    public function test_corregir_puede_usar_el_efectivo_liberado_por_la_anterior(): void
    {
        // disponible = 100 + 900 = 1000; la anterior ya transfirio 800 (quedan 200)
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload(['monto' => 800]));
        $anterior = MovimientoCaja::where('form_token', 'token-abc')->first();

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                'form_token' => 'token-nuevo',
                'monto' => 1000,
                'accion' => 'corregir',
                'reemplaza_id' => $anterior->id,
            ]))
            ->assertRedirect(route('cajas.index'));

        $this->assertSame(1000.0, (float) MovimientoCaja::where('caja_id', $this->caja->id)->where('tipo', 'TRANSFERENCIA_JEFE')->sum('monto'));
    }

    public function test_corregir_con_monto_superior_al_disponible_no_anula_la_anterior(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());
        $anterior = MovimientoCaja::where('form_token', 'token-abc')->first();

        $this->actingAs($this->cajero)
            ->from(route('cajas.transferencia', $this->caja))
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                'form_token' => 'token-nuevo',
                'monto' => 1000.01,
                'accion' => 'corregir',
                'reemplaza_id' => $anterior->id,
            ]))
            ->assertSessionHasErrors('monto');

        $this->assertNull(MovimientoCaja::withoutGlobalScope('vigentes')->find($anterior->id)->anulada_at);
        $this->assertSame(1, $this->transferenciasVigentes());
    }

    public function test_otra_transferencia_distinta_registra_las_dos(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload());

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                'form_token' => 'token-otro',
                'monto' => 200,
                'referencia' => 'BOLETA-2',
                'accion' => 'otra',
            ]))
            ->assertRedirect(route('cajas.index'));

        $this->assertSame(2, $this->transferenciasVigentes());
    }

    public function test_no_se_puede_reemplazar_una_transferencia_de_otra_caja_ni_de_corte_mensual(): void
    {
        $otraCaja = Caja::create([
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $this->cajero->id,
            'monto_apertura' => 50,
            'fecha_apertura' => now(),
            'estado' => 'CERRADA',
        ]);
        $ajena = MovimientoCaja::create([
            'caja_id' => $otraCaja->id,
            'user_id' => $this->cajero->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 10,
            'fecha_movimiento' => now(),
            'referencia' => 'AJENA',
        ]);
        $corte = MovimientoCaja::create([
            'caja_id' => $this->caja->id,
            'user_id' => $this->cajero->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 20,
            'fecha_movimiento' => now(),
            'referencia' => 'CORTE-MENSUAL-2026-07',
            'es_corte_mensual' => true,
        ]);

        foreach ([$ajena, $corte] as $objetivo) {
            $this->actingAs($this->cajero)
                ->from(route('cajas.transferencia', $this->caja))
                ->post(route('cajas.transferencia.store', $this->caja), $this->payload([
                    'form_token' => 'token-' . $objetivo->id,
                    'monto' => 100,
                    'accion' => 'corregir',
                    'reemplaza_id' => $objetivo->id,
                ]))
                ->assertSessionHasErrors('monto');

            $this->assertNull(MovimientoCaja::withoutGlobalScope('vigentes')->find($objetivo->id)->anulada_at);
        }
    }

    public function test_una_transferencia_de_corte_mensual_reciente_no_dispara_el_aviso(): void
    {
        MovimientoCaja::create([
            'caja_id' => $this->caja->id,
            'user_id' => $this->cajero->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 20,
            'fecha_movimiento' => now(),
            'referencia' => 'CORTE-MENSUAL-2026-07',
            'es_corte_mensual' => true,
        ]);

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload())
            ->assertRedirect(route('cajas.index'))
            ->assertSessionMissing('duplicado');

        $this->assertSame(2, $this->transferenciasVigentes());
    }

    public function test_transferencia_anterior_fuera_de_ventana_no_dispara_aviso(): void
    {
        $antigua = MovimientoCaja::create([
            'caja_id' => $this->caja->id,
            'user_id' => $this->cajero->id,
            'tipo' => 'TRANSFERENCIA_JEFE',
            'monto' => 20,
            'fecha_movimiento' => now(),
            'referencia' => 'ANTIGUA',
        ]);
        $antigua->forceFill(['created_at' => now()->subMinutes(11)])->save();

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload())
            ->assertRedirect(route('cajas.index'))
            ->assertSessionMissing('duplicado');
    }

    public function test_transferencia_sin_token_sigue_funcionando(): void
    {
        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), [
                'referencia' => 'BOLETA-SIN-TOKEN',
                'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
                'monto' => 100,
            ])
            ->assertRedirect(route('cajas.index'));

        $this->assertSame(1, $this->transferenciasVigentes());
    }

    public function test_transferencia_en_caja_cerrada_no_se_registra(): void
    {
        $this->caja->update(['estado' => 'CERRADA']);

        $this->actingAs($this->cajero)
            ->post(route('cajas.transferencia.store', $this->caja), $this->payload())
            ->assertForbidden();

        $this->assertSame(0, $this->transferenciasVigentes());
    }

    // ---------------------------------------------------------------- egresos

    private function egresoPayload(array $override = []): array
    {
        return array_merge([
            'referencia' => 'FACT-100',
            'fecha_movimiento' => now()->format('Y-m-d H:i:s'),
            'monto' => 50,
            'descripcion' => 'Pago proveedor',
            'form_token' => 'egreso-token',
        ], $override);
    }

    private function conEgresosActivos(): void
    {
        \App\Models\PremiumModule::query()->where('code', 'cash_expenses')->update(['enabled' => true]);
    }

    public function test_doble_clic_en_egreso_registra_uno_solo(): void
    {
        $this->conEgresosActivos();

        $admin = User::factory()->create();
        $admin->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $admin->assignRole('Administrador');

        $this->actingAs($admin)
            ->post(route('cajas.egreso.store', $this->caja), $this->egresoPayload())
            ->assertRedirect(route('cajas.show', $this->caja));

        $segunda = $this->actingAs($admin)
            ->post(route('cajas.egreso.store', $this->caja), $this->egresoPayload());

        $segunda->assertRedirect(route('cajas.show', $this->caja));
        $segunda->assertSessionHas('success');

        $this->assertSame(1, MovimientoCaja::where('caja_id', $this->caja->id)->where('tipo', 'EGRESO')->count());
    }

    public function test_egresos_distintos_con_tokens_distintos_se_registran_ambos(): void
    {
        $this->conEgresosActivos();

        $admin = User::factory()->create();
        $admin->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $admin->assignRole('Administrador');

        $this->actingAs($admin)->post(route('cajas.egreso.store', $this->caja), $this->egresoPayload());
        $this->actingAs($admin)->post(route('cajas.egreso.store', $this->caja), $this->egresoPayload(['form_token' => 'egreso-token-2']));

        $this->assertSame(2, MovimientoCaja::where('caja_id', $this->caja->id)->where('tipo', 'EGRESO')->count());
    }

    public function test_formularios_incluyen_token_y_proteccion_de_doble_clic(): void
    {
        $this->conEgresosActivos();

        $admin = User::factory()->create();
        $admin->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $admin->assignRole('Administrador');

        $this->actingAs($admin)
            ->get(route('cajas.transferencia', $this->caja))
            ->assertOk()
            ->assertSee('name="form_token"', false)
            ->assertSee('data-once', false);

        $this->actingAs($admin)
            ->get(route('cajas.egreso', $this->caja))
            ->assertOk()
            ->assertSee('name="form_token"', false)
            ->assertSee('data-once', false);
    }
}
