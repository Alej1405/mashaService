<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** El costo sale solo del kardex: la marca de "precio por toda la compra" sobra. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE inventory_items DROP COLUMN IF EXISTS precio_compra_es_total');
        DB::table('migrations')->where('migration', '2026_11_23_000002_precio_de_compra_por_unidad_o_total')->delete();
    }

    public function down(): void {}
};
