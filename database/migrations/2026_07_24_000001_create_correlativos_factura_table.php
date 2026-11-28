<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ultimo numero de factura emitido por cada sucursal. Las facturas anteriores
 * conservan su numero; el correlativo nuevo usa otro formato y no choca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlativos_factura', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->primary()->constrained('sucursales')->cascadeOnDelete();
            $table->unsignedBigInteger('ultimo')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('correlativos_factura');
    }
};
