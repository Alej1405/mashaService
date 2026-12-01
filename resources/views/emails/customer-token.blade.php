@extends('emails.layouts.cliente')

@section('cuerpo')
    <tr>
      <td style="padding:12px 32px 0;">
        <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">
          Hola {{ $nombre }},
        </p>
        <p style="margin:0 0 24px;font-size:15px;line-height:1.6;color:#3f3f46;">
          {{ $mensaje }}
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 24px;">
        <a href="{{ $url }}"
           style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:8px;font-size:15px;font-weight:700;">
          {{ $boton }}
        </a>
      </td>
    </tr>
    <tr>
      <td style="padding:0 32px 28px;">
        <p style="margin:0 0 6px;font-size:13px;line-height:1.6;color:#71717a;">
          Si el botón no funciona, copia esta dirección en tu navegador:
        </p>
        <p style="margin:0;font-size:12px;line-height:1.5;color:#a1a1aa;word-break:break-all;">{{ $url }}</p>
        @if ($caducidad)
          <p style="margin:16px 0 0;font-size:13px;line-height:1.6;color:#71717a;">{{ $caducidad }}</p>
        @endif
      </td>
    </tr>
@endsection

@section('pie')
  Si no solicitaste esto, ignora este correo y no pasará nada.
@endsection
