<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El kardex se lleva en la unidad de compra (la de la factura) y producción
 * descuenta en la de uso: 900 g de un ítem en libras son 1,984160 lb. Con 4
 * decimales cada consumo perdería un poco y el saldo se desviaría; con 6 no.
 * Ampliar la escala de numeric no cambia ningún valor guardado.
 */
return new class extends Migration
{
    private const COLUMNAS = [
        'inventory_movements'  => ['quantity', 'saldo_cantidad'],
        'inventory_items'      => ['stock_actual'],
        'inventory_stocks'     => ['cantidad'],
        'production_materials' => ['cantidad_consumida'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                DB::statement("ALTER TABLE {$tabla} ALTER COLUMN {$columna} TYPE numeric(20,6)");
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                DB::statement("ALTER TABLE {$tabla} ALTER COLUMN {$columna} TYPE numeric(16,4)");
            }
        }
    }
};
