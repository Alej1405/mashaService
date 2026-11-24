<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** El precio de compra de un ítem puede ser por unidad de compra o por toda la compra. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->boolean('precio_compra_es_total')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', fn (Blueprint $t) => $t->dropColumn('precio_compra_es_total'));
    }
};
