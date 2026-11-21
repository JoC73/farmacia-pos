<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimiento_cajas', function (Blueprint $table) {
            $table->string('form_token', 64)->nullable();
            $table->unique(['caja_id', 'form_token'], 'movimiento_cajas_caja_form_token_unique');
        });
    }

    public function down(): void
    {
        Schema::table('movimiento_cajas', function (Blueprint $table) {
            $table->dropUnique('movimiento_cajas_caja_form_token_unique');
            $table->dropColumn('form_token');
        });
    }
};
