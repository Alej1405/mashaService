{{-- Confirmación al cliente: su pedido llegó, con el detalle de lo que pidió. --}}
@extends('emails.layouts.cliente')

@php
    $dinero = fn ($n) => '$' . number_format((float) $n, 2);
    $cantidad = fn ($n) => rtrim(rtrim(number_format((float) $n, 4, '.', ''), '0'), '.');
@endphp

@section('cuerpo')
    <tr>
      <td style="padding:12px 32px 0;">
        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">
          Hola {{ $nombre }},
        </p>
        <p style="margin:0 0 24px;font-size:15px;line-height:1.6;color:#3f3f46;">
          Recibimos tu pedido <strong>{{ $order->numero }}</strong>. Está pendiente de confirmación;
          te avisaremos cuando avance.
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 24px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#3f3f46;">
          @foreach ($order->orderItems as $item)
            <tr>
              <td style="padding:10px 0;border-bottom:1px solid #e4e4e7;vertical-align:top;">
                {{ $item->nombre_snapshot }} × {{ $cantidad($item->cantidad) }}
                @if ($item->nota)
                  <br><span style="font-size:13px;color:#71717a;">{{ $item->nota }}</span>
                @endif
              </td>
              <td style="padding:10px 0 10px 16px;border-bottom:1px solid #e4e4e7;text-align:right;white-space:nowrap;vertical-align:top;">
                {{ $dinero($item->subtotal) }}
              </td>
            </tr>
          @endforeach
          @if ((float) $order->descuento > 0)
            <tr>
              <td style="padding:10px 0 0;color:#71717a;">Descuento</td>
              <td style="padding:10px 0 0;text-align:right;color:#71717a;">−{{ $dinero($order->descuento) }}</td>
            </tr>
          @endif
          <tr>
            <td style="padding:12px 0 0;font-weight:700;color:#18181b;">Total <span style="font-weight:400;color:#71717a;font-size:12px;">(incluye IVA)</span></td>
            <td style="padding:12px 0 0;text-align:right;font-weight:700;color:#18181b;">{{ $dinero($order->total) }}</td>
          </tr>
        </table>
        @if ($order->notas_cliente)
          <p style="margin:16px 0 0;font-size:13px;line-height:1.6;color:#71717a;">Tu nota: {{ $order->notas_cliente }}</p>
        @endif
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 28px;">
        <a href="{{ $url }}"
           style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:8px;font-size:15px;font-weight:700;">
          Ver mi pedido
        </a>
      </td>
    </tr>
@endsection

@section('pie')
  Si tienes una consulta sobre tu pedido, responde a este correo.
@endsection
