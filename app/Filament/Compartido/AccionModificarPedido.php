<?php

namespace App\Filament\Compartido;

use App\Models\StoreOrder;
use App\Models\StoreProduct;
use App\Modules\Ecommerce\Actions\ModificarPedido;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;

/**
 * «Modificar productos» de un pedido sin factura, en la lista de pedidos de cada
 * panel. Aquí solo está el formulario; la lógica vive en ModificarPedido.
 */
final class AccionModificarPedido
{
    public static function make(): Action
    {
        return Action::make('modificarPedido')
            ->label('Modificar productos')->icon('heroicon-o-pencil-square')->color('gray')
            ->visible(fn (StoreOrder $record) => ModificarPedido::sePuedeModificar($record))
            ->modalHeading(fn (StoreOrder $record) => "Productos del pedido {$record->numero}")
            ->modalDescription('La fecha del pedido no cambia. El total se recalcula y la producción se ajusta; lo que ya se está produciendo no se puede bajar.')
            ->modalSubmitActionLabel('Guardar cambios')
            ->fillForm(fn (StoreOrder $record) => [
                'lineas' => $record->orderItems->map(fn ($i) => [
                    'id'               => $i->id,
                    'store_product_id' => $i->store_product_id,
                    'cantidad'         => (float) $i->cantidad,
                    'precio'           => (float) $i->precio_unitario,
                    'nota'             => $i->nota,
                ])->all(),
            ])
            ->form([
                Repeater::make('lineas')->label('Productos')
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('precio'),
                        Select::make('store_product_id')->label('Producto')
                            ->options(fn (StoreOrder $record) => self::productos($record))
                            ->searchable()->required()->live()
                            // Una línea que ya estaba no cambia de producto: se quita y se agrega otra.
                            ->disabled(fn (Get $get) => filled($get('id')))->dehydrated()
                            ->columnSpan(3),
                        TextInput::make('cantidad')->label('Cantidad')
                            ->numeric()->minValue(0.0001)->required()->live(onBlur: true)
                            ->columnSpan(1),
                        Placeholder::make('precio_unitario')->label('Precio unitario')
                            ->content(fn (Get $get, StoreOrder $record) => self::precio($get, $record))
                            ->columnSpan(2),
                        TextInput::make('nota')->label('Nota para producción')->maxLength(500)
                            ->columnSpanFull(),
                    ])
                    ->columns(6)
                    ->minItems(1)
                    ->reorderable(false)
                    ->addActionLabel('Agregar producto'),
            ])
            ->action(function (StoreOrder $record, array $data, Action $action) {
                try {
                    $resumen = app(ModificarPedido::class)->handle($record, array_values($data['lineas'] ?? []));
                    Notification::make()->success()->title("Pedido {$record->numero} actualizado")->body($resumen)->send();
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('No se guardó el cambio')->body($e->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /** Lo que se le puede agregar al cliente, más lo que ya tiene el pedido. */
    private static function productos(StoreOrder $pedido): array
    {
        return StoreProduct::query()
            ->where(fn ($q) => $q->pedibleParaCliente($pedido->customer)
                ->orWhereIn('id', $pedido->orderItems->pluck('store_product_id')))
            ->orderBy('nombre')
            ->pluck('nombre', 'id')
            ->all();
    }

    /** El de la línea si ya estaba; el de hoy si es nueva. */
    private static function precio(Get $get, StoreOrder $pedido): string
    {
        if (filled($get('id'))) {
            return '$' . number_format((float) $get('precio'), 2, ',', '.');
        }

        $producto = StoreProduct::with('productPresentation')->find($get('store_product_id'));
        if (! $producto) {
            return '—';
        }

        $precio = $producto->precioPorCantidad((float) ($get('cantidad') ?: 1), $pedido->origen === 'cliente');

        return '$' . number_format($precio, 2, ',', '.');
    }
}
