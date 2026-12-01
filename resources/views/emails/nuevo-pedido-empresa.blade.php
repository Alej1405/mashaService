{{-- A los administradores de la empresa: entró un pedido nuevo desde el portal. --}}
@php
    $dinero = fn ($n) => '$' . number_format((float) $n, 2);
    $cantidad = fn ($n) => rtrim(rtrim(number_format((float) $n, 4, '.', ''), '0'), '.');
@endphp
<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
    <tr>
      <td style="padding:28px 32px 8px;">
        <p style="margin:0;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#71717a;">{{ $empresa->name }}</p>
        <h1 style="margin:8px 0 0;font-size:20px;line-height:1.3;color:#18181b;">Nuevo pedido {{ $order->numero }}</h1>
        <p style="margin:6px 0 0;font-size:15px;color:#3f3f46;">{{ $cliente }}</p>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 32px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#3f3f46;">
          @foreach ($order->orderItems as $item)
            <tr>
              <td style="padding:10px 0;border-bottom:1px solid #e4e4e7;vertical-align:top;">
                {{ $item->nombre_snapshot }} × {{ $cantidad($item->cantidad) }}
                @if ($item->nota)
                  <br><span style="font-size:13px;color:#71717a;">Nota: {{ $item->nota }}</span>
                @endif
              </td>
              <td style="padding:10px 0 10px 16px;border-bottom:1px solid #e4e4e7;text-align:right;white-space:nowrap;vertical-align:top;">{{ $dinero($item->subtotal) }}</td>
            </tr>
          @endforeach
          <tr>
            <td style="padding:12px 0 0;font-weight:700;color:#18181b;">Total <span style="font-weight:400;color:#71717a;font-size:12px;">(incluye IVA)</span></td>
            <td style="padding:12px 0 0;text-align:right;font-weight:700;color:#18181b;">{{ $dinero($order->total) }}</td>
          </tr>
        </table>
        @if ($order->notas_cliente)
          <p style="margin:16px 0 0;font-size:13px;line-height:1.6;color:#71717a;">Nota del cliente: {{ $order->notas_cliente }}</p>
        @endif
        <p style="margin:16px 0 0;font-size:13px;line-height:1.6;color:#71717a;">
          Orden de producción: {{ $ordenes ? implode(', ', $ordenes) : 'ninguna' }}
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:20px 32px 28px;">
        <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:8px;font-size:15px;font-weight:700;">Ver en Producción</a>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 32px;background:#fafafa;border-top:1px solid #e4e4e7;">
        <p style="margin:0;font-size:12px;line-height:1.6;color:#a1a1aa;">Te llega porque eres administrador de {{ $empresa->name }} en el ERP.</p>
      </td>
    </tr>
  </table>
</body>
</html>
