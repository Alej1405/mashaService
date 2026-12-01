{{-- Al cliente, por cada pago de una factura: recibido, confirmado o rechazado. --}}
@extends('emails.layouts.cliente')

@section('cuerpo')
    <tr>
      <td style="padding:12px 32px 0;">
        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">Hola {{ $nombre }},</p>
        <p style="margin:0 0 20px;font-size:15px;line-height:1.6;color:#3f3f46;">{{ $mensaje }}</p>
        @if ($motivo)
          <p style="margin:0 0 20px;padding:12px 14px;background:#fafafa;border-radius:8px;font-size:14px;line-height:1.6;color:#3f3f46;">{{ $motivo }}</p>
        @endif
        @if ($saldo !== null)
          <p style="margin:0 0 20px;padding:12px 14px;background:#fafafa;border-radius:8px;font-size:14px;line-height:1.6;color:#3f3f46;">
            @if ($saldo > 0)
              Te falta pagar <strong>${{ number_format($saldo, 2) }}</strong>.
            @else
              Tu factura quedó <strong>pagada por completo</strong>. ¡Gracias!
            @endif
          </p>
        @endif
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 28px;">
        <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:8px;font-size:15px;font-weight:700;">{{ $boton }}</a>
      </td>
    </tr>
@endsection

@section('pie')
  Te escribimos por un pago de tu factura.
@endsection
