<?php

namespace App\Filament\Compartido;

use App\Models\Cobro;
use App\Models\Sale;
use App\Models\StoreOrder;
use App\Modules\Cobros\Actions\GestionarCobro;
use App\Modules\Ecommerce\Actions\FacturarPedido;
use App\Services\MedioPago;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Actions\MountableAction;
use Filament\Tables\Actions\Action;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * La factura de un pedido y los pagos de una venta. Las mismas acciones sirven de
 * tabla (lista de pedidos, ventas y sus cobros: el registro es el pedido, la venta o
 * la venta dueña de la tabla) y de página (la tarjeta del pedido en Producción: el
 * pedido llega en los argumentos, `pedido_id`). Por eso cada una recibe la clase de
 * acción que debe crear. La lógica vive en FacturarPedido y GestionarCobro; aquí
 * solo están los formularios.
 */
final class AccionesDeCobro
{
    /** @return array<int, Action> todas, en el orden en que se usan */
    public static function todas(): array
    {
        return [self::agregarFactura(), self::registrarPago(), self::confirmarPago(), self::rechazarPago()];
    }

    /** @param class-string<MountableAction> $clase */
    public static function agregarFactura(string $clase = Action::class): MountableAction
    {
        return $clase::make('agregarFactura')
            ->label('Agregar factura')->icon('heroicon-o-document-arrow-up')->color('primary')
            ->visible(fn ($record, array $arguments = []) => ($p = self::pedido($record, $arguments)) && ! $p->sale_id
                && in_array($p->estado, FacturarPedido::ESTADOS, true))
            ->modalHeading(fn ($record, array $arguments = []) => 'Factura del pedido ' . self::pedido($record, $arguments)?->numero)
            ->modalDescription('Sube el PDF de la factura tal como lo genera el facturador. De ahí se lee la clave de acceso, se registra la venta por cobrar y se le envía al cliente.')
            ->modalSubmitActionLabel('Agregar y enviar al cliente')
            ->form([
                FileUpload::make('factura')->label('PDF de la factura')->required()
                    ->acceptedFileTypes(['application/pdf'])->maxSize(5120)
                    ->disk('local')->directory('tmp-facturas'),
            ])
            ->action(function ($record, array $data, array $arguments = []) {
                $ruta = Storage::disk('local')->path($data['factura']);
                try {
                    $venta = app(FacturarPedido::class)->handle(self::pedido($record, $arguments), $ruta, auth()->user());
                    Notification::make()->success()->title("Factura {$venta->referencia} agregada")
                        ->body('Se registró la venta por cobrar y se le envió la factura al cliente.')->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->danger()->title('No se agregó la factura')->body($e->getMessage())->persistent()->send();
                } finally {
                    Storage::disk('local')->delete($data['factura']);
                }
            });
    }

    /** @param class-string<MountableAction> $clase */
    public static function registrarPago(string $clase = Action::class): MountableAction
    {
        return $clase::make('registrarPago')
            ->label('Registrar pago')->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn ($record, $livewire, array $arguments = []) => bccomp(self::venta($record, $livewire, $arguments)?->saldoPorCobrar() ?? '0', '0', 2) > 0)
            ->modalHeading(fn ($record, $livewire, array $arguments = []) => 'Pago de la factura ' . self::venta($record, $livewire, $arguments)?->referencia)
            ->modalDescription(fn ($record, $livewire, array $arguments = []) => 'Falta cobrar $' . number_format((float) self::venta($record, $livewire, $arguments)?->saldoPorCobrar(), 2)
                . '. Si pagó una parte en efectivo y otra por depósito, registra cada una por separado.')
            ->fillForm(fn ($record, $livewire, array $arguments = []) => ['fecha' => now()->toDateString(), 'monto' => self::venta($record, $livewire, $arguments)?->saldoPorCobrar()])
            ->form(fn ($record, $livewire, array $arguments = []) => [
                DatePicker::make('fecha')->label('Fecha del pago')->required()->native(false)->displayFormat('d/m/Y')->maxDate(now()),
                TextInput::make('monto')->label('Monto')->prefix('$')->numeric()->minValue(0.01)->required(),
                Select::make('medio')->label('Dónde entró el dinero')->required()->native(false)
                    ->options(self::destinos(self::venta($record, $livewire, $arguments)?->empresa_id)),
                FileUpload::make('comprobante')->label('Comprobante (opcional)')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(5120)
                    ->disk('local')->directory('cobros/' . self::venta($record, $livewire, $arguments)?->empresa_id),
                Textarea::make('nota')->label('Nota (opcional)')->rows(2)->maxLength(500),
            ])
            ->action(function ($record, $livewire, array $data, array $arguments = []) {
                try {
                    app(GestionarCobro::class)->registrar(self::venta($record, $livewire, $arguments), $data, $data['comprobante'] ?? null, auth()->user());
                    Notification::make()->success()->title('Pago registrado')->body('Se generó su asiento y se le avisó al cliente.')->send();
                } catch (\RuntimeException $e) {
                    if (! empty($data['comprobante'])) {
                        Storage::disk('local')->delete($data['comprobante']);
                    }
                    Notification::make()->danger()->title('No se registró el pago')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    /** @param class-string<MountableAction> $clase */
    public static function confirmarPago(string $clase = Action::class): MountableAction
    {
        return $clase::make('confirmarPago')
            ->label('Confirmar pago del cliente')->icon('heroicon-o-check-badge')->color('warning')
            ->badge(fn ($record, $livewire, array $arguments = []) => self::porConfirmar($record, $livewire, $arguments)->count() ?: null)
            ->visible(fn ($record, $livewire, array $arguments = []) => self::porConfirmar($record, $livewire, $arguments)->isNotEmpty())
            ->modalHeading('Pago que subió el cliente')
            ->modalSubmitActionLabel('Confirmar')
            ->form(fn ($record, $livewire, array $arguments = []) => [
                Select::make('cobro')->label('Pago')->required()->native(false)->live()
                    ->options(self::porConfirmar($record, $livewire, $arguments)->mapWithKeys(fn (Cobro $c) => [$c->id => self::etiqueta($c)]))
                    ->default(self::porConfirmar($record, $livewire, $arguments)->first()?->id),
                Placeholder::make('archivo')->label('Comprobante')
                    ->content(fn (Get $get) => $get('cobro')
                        ? new HtmlString('<a href="' . route('erp.cobro.comprobante', $get('cobro')) . '" target="_blank" style="text-decoration:underline">Abrir el comprobante</a>')
                        : '—'),
                Select::make('medio')->label('Dónde entró el dinero')->required()->native(false)
                    ->options(self::destinos(self::venta($record, $livewire, $arguments)?->empresa_id)),
            ])
            ->action(function (array $data) {
                try {
                    app(GestionarCobro::class)->confirmar(Cobro::withoutGlobalScopes()->findOrFail($data['cobro']), $data['medio'], auth()->user());
                    Notification::make()->success()->title('Pago confirmado')->body('Se generó su asiento y se le avisó al cliente.')->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->danger()->title('No se confirmó el pago')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    /** @param class-string<MountableAction> $clase */
    public static function rechazarPago(string $clase = Action::class): MountableAction
    {
        return $clase::make('rechazarPago')
            ->label('Rechazar pago del cliente')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn ($record, $livewire, array $arguments = []) => self::porConfirmar($record, $livewire, $arguments)->isNotEmpty())
            ->modalHeading('Rechazar un pago que subió el cliente')
            ->modalDescription('El motivo le llega al cliente por correo y queda en el historial del pedido.')
            ->modalSubmitActionLabel('Rechazar')
            ->form(fn ($record, $livewire, array $arguments = []) => [
                Select::make('cobro')->label('Pago')->required()->native(false)
                    ->options(self::porConfirmar($record, $livewire, $arguments)->mapWithKeys(fn (Cobro $c) => [$c->id => self::etiqueta($c)]))
                    ->default(self::porConfirmar($record, $livewire, $arguments)->first()?->id),
                Textarea::make('motivo')->label('Motivo')->required()->rows(2)->maxLength(500)
                    ->placeholder('Ej.: el depósito no aparece en la cuenta; el comprobante no se lee.'),
            ])
            ->action(function (array $data) {
                try {
                    app(GestionarCobro::class)->rechazar(Cobro::withoutGlobalScopes()->findOrFail($data['cobro']), $data['motivo'], auth()->user());
                    Notification::make()->success()->title('Pago rechazado')->body('Se le avisó al cliente con el motivo.')->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->danger()->title('No se rechazó el pago')->body($e->getMessage())->send();
                }
            });
    }

    /** El pedido: el de la fila, o el de los argumentos (tarjeta de Producción), siempre de la empresa activa. */
    private static function pedido($record, array $arguments): ?StoreOrder
    {
        if ($record instanceof StoreOrder) {
            return $record;
        }
        if (empty($arguments['pedido_id'])) {
            return null;
        }

        return StoreOrder::withoutGlobalScopes()->where('empresa_id', \Filament\Facades\Filament::getTenant()?->id)
            ->find($arguments['pedido_id']);
    }

    /** La venta: la del pedido, la venta misma, o la dueña de la tabla de cobros. */
    private static function venta($record, $livewire, array $arguments = []): ?Sale
    {
        return match (true) {
            $record instanceof Sale => $record,
            ($p = self::pedido($record, $arguments)) !== null => $p->sale,
            default => method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null,
        };
    }

    private static function porConfirmar($record, $livewire, array $arguments = [])
    {
        return self::venta($record, $livewire, $arguments)?->cobros()->where('estado', Cobro::POR_CONFIRMAR)->get() ?? collect();
    }

    /** Cajas y cuentas bancarias de la empresa (sin «a crédito»: un pago entra a algún lado). */
    private static function destinos(?int $empresaId): array
    {
        return $empresaId ? array_diff_key(MedioPago::opciones($empresaId, true), ['credito' => true]) : [];
    }

    private static function etiqueta(Cobro $c): string
    {
        return '$' . number_format((float) $c->monto, 2) . ' · ' . $c->formaLegible() . ' · ' . $c->fecha->format('d/m/Y');
    }
}
