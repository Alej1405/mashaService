<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un paso del flujo de un pedido: qué estado, cuándo y quién. */
class StoreOrderHistorial extends Model
{
    use HasEmpresa;

    protected $table = 'store_order_historial';

    protected $fillable = ['empresa_id', 'store_order_id', 'estado', 'ocurrido_en', 'user_id', 'nota'];

    protected $casts = ['ocurrido_en' => 'datetime'];

    /** Cómo se le cuenta cada paso al cliente en el portal. */
    public const ETIQUETAS = [
        'pendiente'       => 'Recibimos tu pedido',
        'pagado'          => 'Recibimos tu pago',
        'factura_pagada'  => 'Factura pagada por completo',
        'receptado'       => 'Pedido planificado',
        'procesando'      => 'Empezó la producción',
        'producido'       => 'Pedido listo',
        'enviado'         => 'Pedido enviado',
        'entregado'       => 'Pedido entregado',
        'cancelado'       => 'Pedido cancelado',
        'modificado'      => 'Ajustamos tu pedido',
        'facturado'       => 'Agregamos la factura',
        'pago_recibido'   => 'Recibimos tu comprobante de pago',
        'pago_confirmado' => 'Pago confirmado',
        'pago_rechazado'  => 'Pago no confirmado',
    ];

    public function etiqueta(): string
    {
        return self::ETIQUETAS[$this->estado] ?? ucfirst(str_replace('_', ' ', $this->estado));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
