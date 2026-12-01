@extends('portal.layout')
@section('content')

@php
    $estados = [
        'pendiente'  => ['Recibido', 'bg-amber-100 text-amber-700'],
        'pagado'     => ['Pagado', 'bg-indigo-100 text-indigo-700'],
        'receptado'  => ['Planificado', 'bg-indigo-100 text-indigo-700'],
        'procesando' => ['En producción', 'bg-sky-100 text-sky-700'],
        'producido'  => ['Listo', 'bg-green-100 text-green-700'],
        'enviado'    => ['Enviado', 'bg-sky-100 text-sky-700'],
        'entregado'  => ['Entregado', 'bg-green-100 text-green-700'],
        'cancelado'  => ['Cancelado', 'bg-red-100 text-red-700'],
    ];
    [$estadoTexto, $estadoClase] = $estados[$order->estado] ?? [ucfirst($order->estado), 'bg-amber-100 text-amber-700'];
    $dinero = fn ($n) => '$' . number_format((float) $n, 2);

    // Cuánto pasó desde que hizo el pedido: «a las 3 horas», «al día 2».
    $desde = function ($momento) use ($order) {
        $horas = (int) $order->created_at->diffInHours($momento);
        if ($horas < 1) return 'al momento';
        if ($horas < 24) return 'a las ' . $horas . ' ' . ($horas === 1 ? 'hora' : 'horas');
        $dias = (int) ceil($horas / 24);
        return 'al día ' . $dias;
    };
    $listo = $order->historial->firstWhere('estado', 'producido');
    $pagos = $order->sale?->cobros ?? collect();
@endphp

<div class="space-y-5">

    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('portal.orders', $empresa->slug) }}" class="text-sm text-indigo-600 hover:underline">← Volver</a>
        <h1 class="text-xl font-bold text-gray-800">Pedido {{ $order->numero ?? '#' . $order->id }}</h1>
        <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $estadoClase }}">{{ $estadoTexto }}</span>
    </div>

    @if($errors->any())
        <div class="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
            {{ $errors->first('pago') ?: $errors->first() }}
        </div>
    @endif

    {{-- Ítems --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <h2 class="text-sm font-semibold text-gray-800">Productos</h2>
        </div>
        <div class="divide-y divide-gray-100">
            @foreach($order->orderItems as $item)
            <div class="px-5 py-3 flex items-center justify-between gap-4">
                <div class="flex-1">
                    <p class="text-sm font-medium text-gray-800">{{ $item->product?->nombre ?? $item->nombre_snapshot }}</p>
                    <p class="text-xs text-gray-500">Cantidad: {{ rtrim(rtrim(number_format((float) $item->cantidad, 4, ',', '.'), '0'), ',') }} × {{ $dinero($item->precio_unitario) }}</p>
                    @if($item->nota)
                        <p class="text-xs text-gray-600 mt-1">Nota: {{ $item->nota }}</p>
                    @endif
                </div>
                <p class="text-sm font-semibold text-gray-800">{{ $dinero($item->subtotal) }}</p>
            </div>
            @endforeach
        </div>
        <div class="px-5 py-4 border-t border-gray-100 bg-gray-50 space-y-1">
            <div class="flex justify-between text-sm text-gray-600">
                <span>Suma de productos</span>
                <span>{{ $dinero($order->subtotal) }}</span>
            </div>
            @if($order->descuento > 0)
            <div class="flex justify-between text-sm text-green-700">
                <span>Descuento @if($order->coupon)({{ $order->coupon->codigo }})@endif</span>
                <span>-{{ $dinero($order->descuento) }}</span>
            </div>
            @endif
            <div class="flex justify-between text-base font-bold text-gray-800 pt-1 border-t border-gray-200">
                <span>Total del pedido <span class="text-xs font-normal text-gray-500">(incluye IVA)</span></span>
                <span>{{ $dinero($order->total) }}</span>
            </div>
        </div>
    </div>

    {{-- Factura y pagos --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-sm font-semibold text-gray-800">Factura y pagos</h2>
            @if($order->factura_pdf)
                <a href="{{ route('portal.orders.factura', [$empresa->slug, $order->id]) }}" target="_blank"
                   class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3 py-2 text-xs font-semibold text-white hover:bg-gray-700 transition-colors">
                    Descargar factura
                </a>
            @endif
        </div>

        @if(! $order->sale)
            <p class="px-5 py-4 text-sm text-gray-600">Cuando tu pedido esté listo, agregamos aquí la factura y te la enviamos por correo.</p>
        @else
            <div class="px-5 py-4 grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
                <div>
                    <p class="text-xs text-gray-500">Factura</p>
                    <p class="font-semibold text-gray-800">{{ $order->sale->referencia }}</p>
                </div>
                <div>
                    <p class="text-xs text-gray-500">Total facturado</p>
                    <p class="font-semibold text-gray-800">{{ $dinero($order->sale->total) }}</p>
                </div>
                <div>
                    <p class="text-xs text-gray-500">Por pagar</p>
                    <p class="font-semibold {{ $saldo > 0 ? 'text-amber-700' : 'text-green-700' }}">
                        {{ $saldo > 0 ? $dinero($saldo) : 'Pagada' }}
                    </p>
                </div>
            </div>

            @if($pagos->isNotEmpty())
                <div class="divide-y divide-gray-100 border-t border-gray-100">
                    @foreach($pagos as $pago)
                        @php
                            [$pagoTexto, $pagoClase] = match ($pago->estado) {
                                \App\Models\Cobro::CONFIRMADO => ['Confirmado', 'bg-green-100 text-green-700'],
                                \App\Models\Cobro::RECHAZADO  => ['No confirmado', 'bg-red-100 text-red-700'],
                                default                       => ['En revisión', 'bg-amber-100 text-amber-700'],
                            };
                        @endphp
                        <div class="px-5 py-3 flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p class="text-sm font-medium text-gray-800">{{ $dinero($pago->monto) }} · {{ $pago->formaLegible() }}</p>
                                <p class="text-xs text-gray-500">
                                    {{ $pago->fecha->format('d/m/Y') }}
                                    @if($pago->comprobante)
                                        · <a href="{{ route('portal.orders.pagos.comprobante', [$empresa->slug, $order->id, $pago->id]) }}" target="_blank" class="text-indigo-600 hover:underline">ver comprobante</a>
                                    @endif
                                </p>
                                @if($pago->motivo_rechazo)
                                    <p class="text-xs text-red-700 mt-1">{{ $pago->motivo_rechazo }}</p>
                                @endif
                            </div>
                            <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $pagoClase }}">{{ $pagoTexto }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if($saldo > 0)
                <form method="POST" action="{{ route('portal.orders.pagos.store', [$empresa->slug, $order->id]) }}" enctype="multipart/form-data"
                      class="px-5 py-4 border-t border-gray-100 bg-gray-50 space-y-3">
                    @csrf
                    <div>
                        <p class="text-sm font-semibold text-gray-800">Subir comprobante de pago</p>
                        <p class="text-xs text-gray-500">Puedes pagar en partes: sube un comprobante por cada pago.</p>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <label class="block text-xs text-gray-600">Monto
                            <input type="number" name="monto" step="0.01" min="0.01" max="{{ $saldo }}" required
                                   value="{{ old('monto', number_format($saldo, 2, '.', '')) }}"
                                   class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800">
                        </label>
                        <label class="block text-xs text-gray-600">Fecha del pago
                            <input type="date" name="fecha" required max="{{ now()->toDateString() }}"
                                   value="{{ old('fecha', now()->toDateString()) }}"
                                   class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800">
                        </label>
                        <label class="block text-xs text-gray-600">Cómo pagaste
                            <select name="forma" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800">
                                @foreach($formas as $valor => $texto)
                                    <option value="{{ $valor }}" @selected(old('forma') === $valor)>{{ $texto }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <label class="block text-xs text-gray-600">Comprobante (PDF, JPG o PNG, hasta 5 MB)
                        <input type="file" name="comprobante" required accept="application/pdf,image/jpeg,image/png"
                               class="mt-1 block w-full text-sm text-gray-700">
                    </label>
                    <label class="block text-xs text-gray-600">Nota (opcional)
                        <input type="text" name="nota" maxlength="500" value="{{ old('nota') }}"
                               class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800">
                    </label>
                    <button type="submit" class="inline-flex items-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 transition-colors">
                        Enviar comprobante
                    </button>
                </form>
            @endif
        @endif
    </div>

    {{-- Historial --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <h2 class="text-sm font-semibold text-gray-800">Historial</h2>
            @if($listo)
                <p class="text-xs text-gray-500 mt-0.5">Tu pedido estuvo listo {{ $desde($listo->ocurrido_en) }} de haberlo hecho.</p>
            @endif
        </div>
        <ol class="px-5 py-4 space-y-4">
            @forelse($order->historial as $paso)
                <li class="flex gap-3">
                    <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $loop->last ? 'bg-indigo-600' : 'bg-gray-300' }}"></span>
                    <div>
                        <p class="text-sm font-medium text-gray-800">{{ $paso->etiqueta() }}</p>
                        <p class="text-xs text-gray-500">{{ $paso->ocurrido_en->timezone('America/Guayaquil')->format('d/m/Y H:i') }} · {{ $desde($paso->ocurrido_en) }}</p>
                        @if($paso->nota)
                            <p class="text-xs text-gray-600 mt-0.5">{{ $paso->nota }}</p>
                        @endif
                    </div>
                </li>
            @empty
                <li class="text-sm text-gray-600">Pedido hecho el {{ $order->created_at->timezone('America/Guayaquil')->format('d/m/Y H:i') }}.</li>
            @endforelse
        </ol>
    </div>

    @if($order->notas_cliente)
    <div class="bg-white rounded-xl border border-gray-200 px-5 py-4 text-sm text-gray-600">
        <span class="font-semibold text-gray-700">Tu nota:</span> {{ $order->notas_cliente }}
    </div>
    @endif

</div>

@endsection
