<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** El PVP del diseño es por cada unidad de la cantidad base (1 kg) o por la base completa (4 kg). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_designs', function (Blueprint $t) {
            $t->boolean('precio_por_unidad_base')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('product_designs', fn (Blueprint $t) => $t->dropColumn('precio_por_unidad_base'));
    }
};
