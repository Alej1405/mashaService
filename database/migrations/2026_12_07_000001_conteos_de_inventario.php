<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conteo físico de inventario: lo que bodega contó en una fecha, línea por línea.
 * Una línea solo mueve el kardex cuando concuerda con el ERP (ítem confirmado,
 * misma unidad, costo); lo demás queda por verificar. El estado de la línea no
 * se guarda: se calcula con el ERP de ese momento (ConteoInventarioLinea::evaluar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conteos_inventario', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $t->date('fecha');
            $t->string('notas', 500)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('conteo_inventario_lineas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conteo_inventario_id')->constrained('conteos_inventario')->cascadeOnDelete();
            $t->string('descripcion', 255);
            $t->decimal('cantidad', 18, 6);
            $t->foreignId('measurement_unit_id')->nullable()->constrained('measurement_units')->nullOnDelete();
            $t->foreignId('inventory_item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $t->boolean('confirmado')->default(false);
            $t->decimal('costo_unitario', 20, 10)->nullable();
            $t->string('nota', 500)->nullable();
            $t->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
            $t->timestamp('aplicada_at')->nullable();
            $t->timestamps();
            $t->index('inventory_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conteo_inventario_lineas');
        Schema::dropIfExists('conteos_inventario');
    }
};
