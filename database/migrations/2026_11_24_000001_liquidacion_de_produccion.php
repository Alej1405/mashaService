<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Liquidación de producción: el costo real de lo producido.
 *
 * Por línea (producto) queda su materia prima (lo que salió del kardex), su parte de
 * la mano de obra (jornadas × tarifa por hora, repartida por cantidad producida), el
 * total y el costo unitario con el que entró al kardex. El detalle de cada insumo vive
 * en el kardex; aquí solo los totales.
 *
 * Mapeo base nuevo: la mano de obra aplicada se acredita a «Costo de mano de obra directa».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_order_lineas', function (Blueprint $t) {
            $t->decimal('costo_materia_prima', 14, 4)->nullable();
            $t->decimal('costo_mano_obra', 14, 4)->nullable();
            $t->decimal('costo_total', 14, 4)->nullable();
            $t->decimal('costo_unitario', 20, 10)->nullable();
        });

        Schema::table('production_orders', function (Blueprint $t) {
            $t->decimal('costo_materia_prima', 14, 4)->nullable();
            $t->decimal('costo_mano_obra', 14, 4)->nullable();
            $t->timestamp('liquidado_at')->nullable();
            $t->foreignId('liquidado_por')->nullable()->constrained('users')->nullOnDelete();
        });

        $cuenta = DB::table('account_plans')->whereNull('empresa_id')->where('code', '5.1.03')->value('id');
        $existe = DB::table('accounting_maps')->whereNull('empresa_id')
            ->where('tipo_item', 'mano_de_obra')->where('tipo_movimiento', 'aplicacion_produccion')->exists();
        if ($cuenta && ! $existe) {
            DB::table('accounting_maps')->insert([
                'empresa_id' => null, 'tipo_item' => 'mano_de_obra', 'tipo_movimiento' => 'aplicacion_produccion',
                'account_plan_id' => $cuenta, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('accounting_maps')->whereNull('empresa_id')
            ->where('tipo_item', 'mano_de_obra')->where('tipo_movimiento', 'aplicacion_produccion')->delete();

        Schema::table('production_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('liquidado_por');
            $t->dropColumn(['costo_materia_prima', 'costo_mano_obra', 'liquidado_at']);
        });
        Schema::table('production_order_lineas', function (Blueprint $t) {
            $t->dropColumn(['costo_materia_prima', 'costo_mano_obra', 'costo_total', 'costo_unitario']);
        });
    }
};
