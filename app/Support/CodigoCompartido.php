<?php

namespace App\Support;

use App\Models\Inventario;
use App\Models\Producto;
use Illuminate\Support\Str;

/**
 * Hay sucursales que usan el mismo codigo para productos distintos. Antes de
 * mezclar datos entre registros con nombres diferentes se pide confirmacion.
 */
class CodigoCompartido
{
    /**
     * Ignora mayusculas, tildes, espacios y signos, pero conserva el punto
     * decimal: 2.5 mg y 25 mg son medicamentos distintos.
     */
    public static function clave(?string $nombre): string
    {
        $texto = Str::lower(Str::ascii((string) $nombre));
        $texto = preg_replace('/(?<=\d)[.,](?=\d)/', 'd', $texto);
        $texto = preg_replace('/(?<![\d])[.,](?=\d)/', '0d', $texto); // .5 = 0.5

        return preg_replace('/[^a-z0-9]/', '', $texto);
    }

    /** Mismo nombre y laboratorio compatible (igual, o alguno sin dato). */
    public static function mismoProducto(?string $nombreA, ?string $laboratorioA, ?string $nombreB, ?string $laboratorioB): bool
    {
        if (self::clave($nombreA) !== self::clave($nombreB)) {
            return false;
        }

        $a = self::clave($laboratorioA);
        $b = self::clave($laboratorioB);

        return $a === '' || $b === '' || $a === $b;
    }

    /**
     * El mismo producto registrado en la sucursal bajo OTRO codigo. Incluye los
     * desactivados: se reactivan en vez de volver a crearse.
     */
    public static function duplicadoEnSucursal(int $sucursalId, string $nombre, ?string $laboratorio, ?int $excluirProductoId = null): ?Inventario
    {
        return Inventario::with('producto')
            ->where('sucursal_id', $sucursalId)
            ->when($excluirProductoId, fn ($query) => $query->where('producto_id', '!=', $excluirProductoId))
            ->orderByDesc('activo')
            ->orderBy('id')
            ->get()
            ->first(fn (Inventario $i) => self::mismoProducto($nombre, $laboratorio, $i->nombre_mostrado, $i->laboratorio_local));
    }

    public static function mensajeDuplicado(Inventario $existente, string $sucursal): string
    {
        $codigo = $existente->producto->codigo_barra ?? '-';

        return '"' . $existente->nombre_mostrado . '" ya esta registrado en ' . $sucursal . ' con el codigo ' . $codigo . '. No se creo un duplicado: '
            . ($existente->activo && ($existente->producto->estado ?? false)
                ? 'usa ese producto (codigo ' . $codigo . ').'
                : 'esta desactivado; reactivalo desde Productos desactivados.');
    }

    /** @param  iterable<Inventario>  $inventarios */
    public static function describir(iterable $inventarios): string
    {
        return collect($inventarios)
            ->map(fn (Inventario $i) => ($i->sucursal->nombre ?? 'Sucursal') . ': ' . $i->nombre_mostrado)
            ->implode('; ');
    }

    public static function nombresDifieren(iterable $inventarios): bool
    {
        return collect($inventarios)
            ->map(fn (Inventario $i) => self::clave($i->nombre_mostrado))
            ->unique()
            ->count() > 1;
    }

    /**
     * Devuelve con que nombres esta registrado el codigo cuando ninguno
     * coincide con el nombre nuevo; null si no hay conflicto.
     */
    public static function conflictoAlAsignar(Producto $producto, string $nombreNuevo): ?string
    {
        $inventarios = Inventario::with(['sucursal', 'producto'])
            ->where('producto_id', $producto->id)
            ->orderBy('sucursal_id')
            ->get();

        $clave = self::clave($nombreNuevo);

        if ($inventarios->isEmpty()) {
            return self::clave($producto->nombre) === $clave ? null : 'Catalogo: ' . $producto->nombre;
        }

        return $inventarios->contains(fn (Inventario $i) => self::clave($i->nombre_mostrado) === $clave)
            ? null
            : self::describir($inventarios);
    }
}
