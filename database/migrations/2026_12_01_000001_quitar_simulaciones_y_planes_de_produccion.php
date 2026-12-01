<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fuera el flujo viejo de simulaciones → planes de producción: la producción nace
 * del pedido (store_order_id). Ninguna orden estaba ligada a un plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('production_orders', 'production_plan_id')) {
            Schema::table('production_orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('production_plan_id');
            });
        }

        Schema::dropIfExists('production_plans');
        Schema::dropIfExists('product_simulations');
    }

    public function down(): void
    {
        // Sin vuelta atrás: el flujo se eliminó.
    }
};
