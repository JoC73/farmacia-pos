<?php

namespace Tests\Feature;

use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardCajeroTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);

        $this->sucursal = Sucursal::create(['nombre' => 'FarmaVida Mazate', 'estado' => true]);
    }

    private function usuarioConRol(string $rol): User
    {
        $user = User::factory()->create();
        $user->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $user->assignRole($rol);

        return $user;
    }

    private function crearVentaDelMes(User $user): void
    {
        Venta::create([
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $user->id,
            'numero_factura' => 'FAC-DASH-1',
            'subtotal' => 5268,
            'descuento' => 0,
            'total' => 5268,
            'estado' => 'FINALIZADA',
        ]);
    }

    public function test_cajero_no_ve_tarjetas_de_ventas_ni_compras_del_mes(): void
    {
        $cajero = $this->usuarioConRol('Cajero');
        $this->crearVentaDelMes($cajero);

        $response = $this->actingAs($cajero)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('Ventas del Mes');
        $response->assertDontSee('Compras del Mes');

        // conserva las tarjetas operativas
        $response->assertSee('Ventas Hoy');
        $response->assertSee('Saldo de Caja');
        $response->assertSee('Cajas Abiertas');
    }

    public function test_otros_roles_siguen_viendo_las_tarjetas_mensuales(): void
    {
        foreach (['Administrador', 'Administrador Global', 'Super Usuario', 'Encargado Inventario'] as $rol) {
            $user = $this->usuarioConRol($rol);
            $this->crearVentaDelMes($user);

            $this->actingAs($user)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee('Ventas del Mes')
                ->assertSee('Compras del Mes');

            Venta::query()->delete();
        }
    }

    public function test_usuario_con_rol_cajero_y_administrador_conserva_las_tarjetas(): void
    {
        $mixto = $this->usuarioConRol('Cajero');
        $mixto->assignRole('Administrador');

        $this->actingAs($mixto)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Ventas del Mes')
            ->assertSee('Compras del Mes');
    }
}
