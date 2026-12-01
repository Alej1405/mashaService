<?php

namespace App\Filament\Operaciones\Pages;

use App\Filament\Compartido\AccionesDeCobro;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Los pedidos que se fabrican bajo pedido: aquí se planifican sus fechas y, ya
 * terminados, se les agrega la factura y se registran o confirman sus pagos. Las
 * jornadas, el cierre y los lotes se registran desde Telegram con /produccion.
 */
class ProduccionPage extends Page
{
    protected static ?string $navigationIcon  = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Producción';
    protected static ?string $title           = 'Producción';
    protected static ?string $navigationGroup = 'Producto';
    protected static ?int    $navigationSort  = 6;

    protected static string $view = 'filament.operaciones.produccion';

    public static function canAccess(): bool
    {
        if (\App\Helpers\PlanHelper::aislarProducto()) {
            return false;
        }

        return \App\Helpers\PlanHelper::hasModule('produccion');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function getViewData(): array
    {
        $empresa = Filament::getTenant();

        // Pedidos que se fabrican bajo pedido: llegan desde el portal de clientes.
        $pedidos = \App\Models\StoreOrder::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)
            ->whereIn('estado', ['pendiente', 'receptado', 'procesando', 'producido'])
            ->whereHas('productionOrders')
            ->with(['customer', 'productionOrders.lineas.itemPedido', 'jornadas.iniciadaPor', 'sale.cobros'])
            ->orderByRaw("CASE estado WHEN 'procesando' THEN 1 WHEN 'receptado' THEN 2 WHEN 'pendiente' THEN 3 ELSE 4 END")
            ->orderBy('created_at')
            ->get();

        return compact('pedidos');
    }

    /** Fechas previstas de inicio y fin de la producción de un pedido. */
    public function planificarPedidoAction(): Action
    {
        return Action::make('planificarPedido')
            ->modalHeading(fn (array $arguments) => 'Planificar ' . ($arguments['numero'] ?? 'pedido'))
            ->modalDescription('Al planificarlo por primera vez se avisa al cliente que su pedido fue receptado y está en planificación.')
            ->modalSubmitActionLabel('Guardar fechas')
            ->fillForm(function (array $arguments) {
                $o = \App\Models\ProductionOrder::withoutGlobalScopes()->where('store_order_id', $arguments['pedido_id'] ?? 0);
                return ['inicio' => (clone $o)->min('fecha'), 'fin' => (clone $o)->max('fecha_fin')];
            })
            ->form([
                \Filament\Forms\Components\DatePicker::make('inicio')->label('Inicio de producción')->required()->native(false)->displayFormat('d/m/Y'),
                \Filament\Forms\Components\DatePicker::make('fin')->label('Fin de producción')->required()->native(false)->displayFormat('d/m/Y')->afterOrEqual('inicio'),
            ])
            ->action(function (array $data, array $arguments) {
                $pedido = \App\Models\StoreOrder::withoutGlobalScopes()
                    ->where('empresa_id', Filament::getTenant()->id)->findOrFail($arguments['pedido_id'] ?? 0);
                app(\App\Modules\Produccion\Actions\ProduccionDePedido::class)->planificar($pedido, $data['inicio'], $data['fin']);
                Notification::make()->title("{$pedido->numero} planificado")->success()->send();
            });
    }

    // ── Factura y pagos del pedido terminado (las mismas acciones de Tienda › Pedidos) ──

    public function agregarFacturaAction(): Action
    {
        return AccionesDeCobro::agregarFactura(Action::class);
    }

    public function registrarPagoAction(): Action
    {
        return AccionesDeCobro::registrarPago(Action::class);
    }

    public function confirmarPagoAction(): Action
    {
        return AccionesDeCobro::confirmarPago(Action::class);
    }

    public function rechazarPagoAction(): Action
    {
        return AccionesDeCobro::rechazarPago(Action::class);
    }
}
