{{-- Marco común de los correos que recibe el cliente de una empresa: marca, título, cuerpo y pie. --}}
<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
    <tr>
      <td style="padding:28px 32px 8px;">
        <p style="margin:0;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#71717a;">{{ $empresa->name }}</p>
        <h1 style="margin:8px 0 0;font-size:20px;line-height:1.3;color:#18181b;">{{ $titulo }}</h1>
      </td>
    </tr>
    @yield('cuerpo')
    @include('emails.partials.portal')
    <tr>
      <td style="padding:16px 32px;background:#fafafa;border-top:1px solid #e4e4e7;">
        <p style="margin:0;font-size:12px;line-height:1.6;color:#a1a1aa;">
          @yield('pie')
        </p>
      </td>
    </tr>
  </table>
</body>
</html>
