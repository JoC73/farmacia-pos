<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('movimiento_cajas', 'es_corte_mensual')) {
            Schema::table('movimiento_cajas', function (Blueprint $table) {
                $table->boolean('es_corte_mensual')->default(false);
            });
        }

        Schema::create('movimiento_caja_ediciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('movimiento_caja_id')->constrained('movimiento_cajas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('monto_anterior', 12, 2);
            $table->decimal('monto_nuevo', 12, 2);
            $table->string('referencia_anterior')->nullable();
            $table->string('referencia_nueva')->nullable();
            $table->timestamp('fecha_movimiento_anterior')->nullable();
            $table->timestamp('fecha_movimiento_nueva')->nullable();
            $table->text('descripcion_anterior')->nullable();
            $table->text('descripcion_nueva')->nullable();
            $table->timestamps();
        });

        $this->marcarTransferenciasDeCortesExistentes();
    }

    public function down(): void
    {
        Schema::dropIfExists('movimiento_caja_ediciones');

        if (Schema::hasColumn('movimiento_cajas', 'es_corte_mensual')) {
            Schema::table('movimiento_cajas', function (Blueprint $table) {
                $table->dropColumn('es_corte_mensual');
            });
        }
    }

    /**
     * Las transferencias generadas por un corte mensual no se editan: el corte
     * guarda una foto de su monto. Se identifican por caja, monto y referencia.
     */
    private function marcarTransferenciasDeCortesExistentes(): void
    {
        $cortes = DB::table('corte_mensual_cajas')
            ->whereNotNull('caja_id')
            ->where('monto_transferido', '>', 0)
            ->get();

        foreach ($cortes as $corte) {
            $referencia = $corte->referencia
                ?: 'CORTE-MENSUAL-' . $corte->periodo_year . '-' . str_pad((string) $corte->periodo_month, 2, '0', STR_PAD_LEFT);

            DB::table('movimiento_cajas')
                ->where('caja_id', $corte->caja_id)
                ->where('tipo', 'TRANSFERENCIA_JEFE')
                ->where('referencia', $referencia)
                ->where('monto', $corte->monto_transferido)
                ->update(['es_corte_mensual' => true]);
        }
    }
};
