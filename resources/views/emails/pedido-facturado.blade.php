{{-- Al cliente: la factura de su pedido ya está lista (va adjunta). --}}
@extends('emails.layouts.cliente')

@section('cuerpo')
    <tr>
      <td style="padding:12px 32px 0;">
        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">Hola {{ $nombre }},</p>
        <p style="margin:0 0 20px;font-size:15px;line-height:1.6;color:#3f3f46;">
          Agregamos la factura <strong>{{ $factura }}</strong> a tu pedido {{ $numero }}, por <strong>{{ $total }}</strong>.
          Va adjunta a este correo.
        </p>
        @if ($saldo > 0)
          <p style="margin:0 0 20px;padding:12px 14px;background:#fafafa;border-radius:8px;font-size:14px;line-height:1.6;color:#3f3f46;">
            Por pagar: <strong>${{ number_format($saldo, 2) }}</strong>. Puedes pagar en partes; cuando pagues,
            sube tu comprobante en el pedido.
          </p>
        @endif
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 28px;">
        <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:8px;font-size:15px;font-weight:700;">Ver mi pedido</a>
      </td>
    </tr>
@endsection

@section('pie')
  Te escribimos porque agregamos la factura de tu pedido {{ $numero }}.
@endsection
