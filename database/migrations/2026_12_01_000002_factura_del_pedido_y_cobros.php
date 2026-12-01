<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La factura del pedido (el PDF que emite el facturador) y los cobros de una venta.
 *
 * Un cobro es un pago del cliente contra una venta a crédito: puede haber varios
 * (una parte en efectivo, otra por depósito), cada uno con su comprobante y su
 * asiento. El que sube el cliente queda por confirmar hasta que la empresa dice a
 * qué caja o banco entró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', function (Blueprint $table) {
            $table->string('factura_pdf')->nullable()->after('sale_id');
            $table->timestamp('facturado_at')->nullable()->after('factura_pdf');
        });

        Schema::create('cobros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->date('fecha');
            $table->decimal('monto', 14, 2);
            // Cómo dice el cliente que pagó: efectivo, depósito o transferencia.
            $table->string('forma', 20);
            // A dónde entró el dinero (MedioPago): lo pone la empresa.
            $table->foreignId('cash_register_id')->nullable()->constrained('cash_registers')->nullOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->string('comprobante')->nullable();
            $table->string('estado', 20)->default('por_confirmar'); // por_confirmar · confirmado · rechazado
            $table->string('origen', 10);                           // empresa · cliente
            $table->string('nota', 500)->nullable();
            $table->string('motivo_rechazo', 500)->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmado_at')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();

            $table->index(['sale_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros');
        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropColumn(['factura_pdf', 'facturado_at']);
        });
    }
};
