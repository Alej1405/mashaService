{{-- El enlace al portal de clientes que llevan todos los correos al cliente. --}}
<tr>
  <td style="padding:0 32px 24px;">
    <div style="padding:16px 18px;background:#f4f4f5;border-radius:10px;">
      <p style="margin:0 0 8px;font-size:14px;line-height:1.6;color:#3f3f46;">
        Tus pedidos, facturas, pagos y el historial de cada uno están en el portal de clientes.
      </p>
      <a href="{{ route('portal.dashboard', $empresa->slug) }}"
         style="font-size:14px;font-weight:700;color:#18181b;">Ir al portal de clientes &rarr;</a>
      <p style="margin:10px 0 0;font-size:12px;line-height:1.6;color:#71717a;">
        Si no recuerdas cómo ingresar, comunícate con soporte o con tu asesor.
      </p>
    </div>
  </td>
</tr>
