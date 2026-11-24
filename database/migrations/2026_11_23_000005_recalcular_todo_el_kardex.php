<?php

use App\Models\InventoryItem;
use App\Services\KardexService;
use Illuminate\Database\Migrations\Migration;

/**
 * Las reglas del kardex se corrigieron (aritmética exacta y entradas que llegan con
 * el saldo en negativo). Se aplican a TODO el kardex, de todas las empresas, de una
 * vez: cada ítem se recorre en orden y queda con su saldo, valor y promedio correctos.
 */
return new class extends Migration
{
    public function up(): void
    {
        InventoryItem::withoutGlobalScopes()
            ->whereHas('movimientos', fn ($q) => $q->withoutGlobalScopes())
            ->orderBy('id')
            ->each(fn (InventoryItem $item) => app(KardexService::class)->recorrerTodo($item));
    }

    public function down(): void {}
};
