<?php

namespace Tests\Feature;

use App\Models\Inventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolesPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CostosCajeroTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermisosSeeder::class);

        $this->sucursal = Sucursal::create(['nombre' => 'FarmaVida Mazate', 'estado' => true]);

        $producto = Producto::create([
            'codigo_barra' => '7000001',
            'nombre' => 'Paracetamol 500mg',
            'costo' => 7.77,
            'precio_venta' => 12.50,
            'stock_minimo' => 5,
            'estado' => true,
        ]);

        Inventario::create([
            'producto_id' => $producto->id,
            'sucursal_id' => $this->sucursal->id,
            'existencia' => 10,
            'activo' => true,
        ]);
    }

    private function usuarioConRol(string $rol): User
    {
        $user = User::factory()->create();
        $user->forceFill(['sucursal_id' => $this->sucursal->id, 'estado' => true])->save();
        $user->assignRole($rol);

        return $user;
    }

    public function test_cajero_no_ve_costos_en_listado_de_productos(): void
    {
        $cajero = $this->usuarioConRol('Cajero');

        $response = $this->actingAs($cajero)->get(route('productos.index'));

        $response->assertOk();
        $response->assertSee('Paracetamol 500mg');
        $response->assertSee('Precio');
        $response->assertDontSee('7.77');
        $response->assertDontSee('>Costo<', false);
    }

    public function test_cajero_no_ve_costos_en_busqueda_asincrona(): void
    {
        $cajero = $this->usuarioConRol('Cajero');

        $response = $this
            ->actingAs($cajero)
            ->get(route('productos.index', ['q' => 'Paracetamol']), ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $response->assertSee('Paracetamol 500mg');
        $response->assertDontSee('7.77');
        $response->assertDontSee('>Costo<', false);
    }

    public function test_cajero_no_puede_abrir_edicion_de_productos(): void
    {
        $cajero = $this->usuarioConRol('Cajero');
        $producto = Producto::first();

        $this->actingAs($cajero)
            ->get(route('productos.edit', $producto))
            ->assertForbidden();

        $this->actingAs($cajero)
            ->get(route('productos.create'))
            ->assertForbidden();
    }

    public function test_administrador_y_encargado_inventario_siguen_viendo_costos(): void
    {
        foreach (['Administrador', 'Encargado Inventario', 'Super Usuario'] as $rol) {
            $user = $this->usuarioConRol($rol);

            $this->actingAs($user)
                ->get(route('productos.index'))
                ->assertOk()
                ->assertSee('7.77');
        }
    }

    public function test_can_view_costs_segun_rol(): void
    {
        $this->assertFalse($this->usuarioConRol('Cajero')->canViewCosts());
        $this->assertTrue($this->usuarioConRol('Administrador')->canViewCosts());
        $this->assertTrue($this->usuarioConRol('Administrador Global')->canViewCosts());

        $mixto = $this->usuarioConRol('Cajero');
        $mixto->assignRole('Administrador');
        $this->assertTrue($mixto->fresh()->canViewCosts());
    }
}
