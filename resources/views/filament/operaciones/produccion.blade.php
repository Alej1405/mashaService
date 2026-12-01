<x-filament-panels::page>
@include('filament.operaciones._estilos')

{{-- Pedidos de clientes: se fabrican bajo pedido. --}}
@if($pedidos->isNotEmpty())
    @php
        $estadoPedido = ['pendiente' => 'Por planificar', 'receptado' => 'Planificado', 'procesando' => 'En producción', 'producido' => 'Terminado', 'enviado' => 'Enviado', 'entregado' => 'Entregado'];
        $fmt = fn ($n, $d = 2) => rtrim(rtrim(number_format((float) $n, $d, ',', '.'), '0'), ',');
    @endphp
    <div class="op" style="margin-bottom:28px">
        @foreach($pedidos as $pedido)
            @php
                $ordenes = $pedido->productionOrders;
                $cerradas = $pedido->jornadas->whereNotNull('fin');
                $abierta = $pedido->jornadas->firstWhere('fin', null);
                $inicioPlan = $ordenes->min('fecha'); $finPlan = $ordenes->max('fecha_fin');
            @endphp
            <section class="op-panel">
                <header>
                    <div>
                        <p class="op-fila-titulo" style="font-size:15px">{{ $pedido->numero }} · {{ $pedido->customer?->nombre_completo ?? 'Cliente' }}</p>
                        <p class="op-fila-sub">
                            {{ $inicioPlan ? 'Previsto del ' . \Illuminate\Support\Carbon::parse($inicioPlan)->format('d/m/Y') . ' al ' . \Illuminate\Support\Carbon::parse($finPlan)->format('d/m/Y') : 'Sin fechas: planifícalo' }}
                            · Mano de obra {{ $fmt($cerradas->sum(fn ($j) => (float) $j->horas * $j->personas)) }} h-persona · $ {{ number_format((float) $cerradas->sum('costo_mano_obra'), 2, ',', '.') }}
                        </p>
                    </div>
                    <div style="display:flex; gap:10px; align-items:center">
                        <span class="op-chip" @if($pedido->estado === 'producido') style="background:#ecfdf5;color:var(--op-ok)" @endif>{{ $estadoPedido[$pedido->estado] ?? $pedido->estado }}</span>
                        @if(in_array($pedido->estado, ['pendiente', 'receptado'], true))
                            <button type="button" class="op-btn {{ $pedido->estado === 'pendiente' ? 'op-btn-principal' : '' }}"
                                    wire:click="mountAction('planificarPedido', {{ \Illuminate\Support\Js::from(['pedido_id' => $pedido->id, 'numero' => $pedido->numero]) }})">
                                {{ $pedido->estado === 'pendiente' ? 'Planificar' : 'Cambiar fechas' }}
                            </button>
                        @endif
                    </div>
                </header>
                @foreach($ordenes as $o)
                    <div class="op-fila" style="background:#f8fafc">
                        <p class="op-fila-sub" style="margin:0"><strong>{{ $o->referencia }}</strong> · {{ str_replace('_', ' ', $o->estado) }} · {{ $o->lineas->count() }} {{ $o->lineas->count() === 1 ? 'producto' : 'productos' }}</p>
                    </div>
                    @foreach($o->lineas as $l)
                        <div class="op-fila">
                            <div style="min-width:0">
                                <p class="op-fila-titulo">{{ $l->descripcion }} × {{ $fmt($l->cantidad, 4) }}</p>
                                <p class="op-fila-sub">@if($l->lote)Lote <strong>{{ $l->lote }}</strong>@else Lote por asignar al terminar @endif</p>
                                @if($l->itemPedido?->nota)
                                    <p class="op-fila-sub" style="color:var(--op-warn)">Nota del cliente: {{ $l->itemPedido->nota }}</p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                @endforeach
                @if($pedido->jornadas->isNotEmpty())
                    <div class="op-fila" style="display:block">
                        @foreach($pedido->jornadas as $j)
                            <p class="op-fila-sub" style="margin:2px 0">
                                Jornada {{ $j->numero }}: {{ $j->inicio->timezone('America/Guayaquil')->format('d/m H:i') }}
                                – {{ $j->fin ? $j->fin->timezone('America/Guayaquil')->format('H:i') . ' · ' . $fmt($j->horas) . ' h' : 'abierta' }}
                                · {{ $j->personas }} {{ $j->personas === 1 ? 'persona' : 'personas' }}
                                @if($j->fin) · $ {{ number_format((float) $j->costo_mano_obra, 2, ',', '.') }} @endif
                                @if($j->motivo_cierre) · {{ $j->motivo_cierre }} @endif
                                · {{ $j->iniciadaPor?->name }}
                            </p>
                        @endforeach
                        @if($ordenes->first()?->notas_cierre)
                            <p class="op-fila-sub" style="margin-top:6px">Nota de cierre: {{ $ordenes->first()->notas_cierre }}</p>
                        @endif
                    </div>
                @endif

                {{-- Terminado: la factura y sus pagos. --}}
                @if(in_array($pedido->estado, \App\Modules\Ecommerce\Actions\FacturarPedido::ESTADOS, true))
                    @php
                        $arg = \Illuminate\Support\Js::from(['pedido_id' => $pedido->id]);
                        $venta = $pedido->sale;
                        $saldo = $venta ? (float) $venta->saldoPorCobrar() : 0;
                        $porConfirmar = $venta?->cobros->where('estado', \App\Models\Cobro::POR_CONFIRMAR)->count() ?? 0;
                    @endphp
                    <div class="op-fila" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between">
                        @if(! $venta)
                            <p class="op-fila-sub" style="margin:0">Terminado. Agrega la factura del facturador: se registra la venta y se le envía al cliente.</p>
                            <button type="button" class="op-btn op-btn-principal" wire:click="mountAction('agregarFactura', {{ $arg }})">Agregar factura</button>
                        @else
                            <div style="min-width:0">
                                <p class="op-fila-titulo">
                                    Factura {{ $venta->referencia }} · $ {{ number_format((float) $venta->total, 2, ',', '.') }}
                                    @if($pedido->factura_pdf)
                                        · <a href="{{ route('erp.pedido.factura', $pedido->id) }}" target="_blank" style="text-decoration:underline">ver PDF</a>
                                    @endif
                                </p>
                                <p class="op-fila-sub" style="margin:0">
                                    @if($saldo > 0) Por cobrar <strong>$ {{ number_format($saldo, 2, ',', '.') }}</strong> @else <span style="color:var(--op-ok)">Pagada</span> @endif
                                    @foreach($venta->cobros as $c)
                                        · $ {{ number_format((float) $c->monto, 2, ',', '.') }} {{ mb_strtolower($c->formaLegible()) }}
                                        ({{ $c->estado === \App\Models\Cobro::CONFIRMADO ? 'confirmado' : ($c->estado === \App\Models\Cobro::RECHAZADO ? 'rechazado' : 'por confirmar') }})
                                    @endforeach
                                </p>
                            </div>
                            <div style="display:flex; flex-wrap:wrap; gap:8px">
                                @if($porConfirmar)
                                    <button type="button" class="op-btn op-btn-principal" wire:click="mountAction('confirmarPago', {{ $arg }})">Confirmar pago del cliente ({{ $porConfirmar }})</button>
                                    <button type="button" class="op-btn" wire:click="mountAction('rechazarPago', {{ $arg }})">Rechazar</button>
                                @endif
                                @if($saldo > 0)
                                    <button type="button" class="op-btn {{ $porConfirmar ? '' : 'op-btn-principal' }}" wire:click="mountAction('registrarPago', {{ $arg }})">Registrar pago</button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
            </section>
        @endforeach
        <p class="op-hint">Las jornadas, el cierre y los lotes se registran desde Telegram con /produccion. Al terminar, la factura y los pagos se registran aquí.</p>
    </div>
@endif

@if($pedidos->isEmpty())
    <div class="op">
        <p class="op-hint">No hay pedidos por producir. Cuando un cliente haga un pedido desde el portal, aparece aquí para planificarlo.</p>
    </div>
@endif

<x-filament-actions::modals />

</x-filament-panels::page>
