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
use Filament\Tables\Actions\Action;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * La factura de un pedido y los pagos de una venta, como acciones de tabla. Las usan
 * la lista de pedidos (el registro es el pedido) y los cobros de una venta (el
 * registro es la venta, o la venta dueña de la tabla). La lógica vive en
 * FacturarPedido y GestionarCobro; aquí solo están los formularios.
 */
final class AccionesDeCobro
{
    /** @return array<int, Action> todas, en el orden en que se usan */
    public static function todas(): array
    {
        return [self::agregarFactura(), self::registrarPago(), self::confirmarPago(), self::rechazarPago()];
    }

    public static function agregarFactura(): Action
    {
        return Action::make('agregarFactura')
            ->label('Agregar factura')->icon('heroicon-o-document-arrow-up')->color('primary')
            ->visible(fn ($record) => $record instanceof StoreOrder && ! $record->sale_id
                && in_array($record->estado, FacturarPedido::ESTADOS, true))
            ->modalHeading(fn (StoreOrder $record) => "Factura del pedido {$record->numero}")
            ->modalDescription('Sube el PDF de la factura tal como lo genera el facturador. De ahí se lee la clave de acceso, se registra la venta por cobrar y se le envía al cliente.')
            ->modalSubmitActionLabel('Agregar y enviar al cliente')
            ->form([
                FileUpload::make('factura')->label('PDF de la factura')->required()
                    ->acceptedFileTypes(['application/pdf'])->maxSize(5120)
                    ->disk('local')->directory('tmp-facturas'),
            ])
            ->action(function (StoreOrder $record, array $data) {
                $ruta = Storage::disk('local')->path($data['factura']);
                try {
                    $venta = app(FacturarPedido::class)->handle($record, $ruta, auth()->user());
                    Notification::make()->success()->title("Factura {$venta->referencia} agregada")
                        ->body('Se registró la venta por cobrar y se le envió la factura al cliente.')->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->danger()->title('No se agregó la factura')->body($e->getMessage())->persistent()->send();
                } finally {
                    Storage::disk('local')->delete($data['factura']);
                }
            });
    }

    public static function registrarPago(): Action
    {
        return Action::make('registrarPago')
            ->label('Registrar pago')->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn ($record, $livewire) => bccomp(self::venta($record, $livewire)?->saldoPorCobrar() ?? '0', '0', 2) > 0)
            ->modalHeading(fn ($record, $livewire) => 'Pago de la factura ' . self::venta($record, $livewire)?->referencia)
            ->modalDescription(fn ($record, $livewire) => 'Falta cobrar $' . number_format((float) self::venta($record, $livewire)?->saldoPorCobrar(), 2)
                . '. Si pagó una parte en efectivo y otra por depósito, registra cada una por separado.')
            ->fillForm(fn ($record, $livewire) => ['fecha' => now()->toDateString(), 'monto' => self::venta($record, $livewire)?->saldoPorCobrar()])
            ->form(fn ($record, $livewire) => [
                DatePicker::make('fecha')->label('Fecha del pago')->required()->native(false)->displayFormat('d/m/Y')->maxDate(now()),
                TextInput::make('monto')->label('Monto')->prefix('$')->numeric()->minValue(0.01)->required(),
                Select::make('medio')->label('Dónde entró el dinero')->required()->native(false)
                    ->options(self::destinos(self::venta($record, $livewire)?->empresa_id)),
                FileUpload::make('comprobante')->label('Comprobante (opcional)')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(5120)
                    ->disk('local')->directory('cobros/' . self::venta($record, $livewire)?->empresa_id),
                Textarea::make('nota')->label('Nota (opcional)')->rows(2)->maxLength(500),
            ])
            ->action(function ($record, $livewire, array $data) {
                try {
                    app(GestionarCobro::class)->registrar(self::venta($record, $livewire), $data, $data['comprobante'] ?? null, auth()->user());
                    Notification::make()->success()->title('Pago registrado')->body('Se generó su asiento y se le avisó al cliente.')->send();
                } catch (\RuntimeException $e) {
                    if (! empty($data['comprobante'])) {
                        Storage::disk('local')->delete($data['comprobante']);
                    }
                    Notification::make()->danger()->title('No se registró el pago')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    public static function confirmarPago(): Action
    {
        return Action::make('confirmarPago')
            ->label('Confirmar pago del cliente')->icon('heroicon-o-check-badge')->color('warning')
            ->badge(fn ($record, $livewire) => self::porConfirmar($record, $livewire)->count() ?: null)
            ->visible(fn ($record, $livewire) => self::porConfirmar($record, $livewire)->isNotEmpty())
            ->modalHeading('Pago que subió el cliente')
            ->modalSubmitActionLabel('Confirmar')
            ->form(fn ($record, $livewire) => [
                Select::make('cobro')->label('Pago')->required()->native(false)->live()
                    ->options(self::porConfirmar($record, $livewire)->mapWithKeys(fn (Cobro $c) => [$c->id => self::etiqueta($c)]))
                    ->default(self::porConfirmar($record, $livewire)->first()?->id),
                Placeholder::make('archivo')->label('Comprobante')
                    ->content(fn (Get $get) => $get('cobro')
                        ? new HtmlString('<a href="' . route('erp.cobro.comprobante', $get('cobro')) . '" target="_blank" style="text-decoration:underline">Abrir el comprobante</a>')
                        : '—'),
                Select::make('medio')->label('Dónde entró el dinero')->required()->native(false)
                    ->options(self::destinos(self::venta($record, $livewire)?->empresa_id)),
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

    public static function rechazarPago(): Action
    {
        return Action::make('rechazarPago')
            ->label('Rechazar pago del cliente')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn ($record, $livewire) => self::porConfirmar($record, $livewire)->isNotEmpty())
            ->modalHeading('Rechazar un pago que subió el cliente')
            ->modalDescription('El motivo le llega al cliente por correo y queda en el historial del pedido.')
            ->modalSubmitActionLabel('Rechazar')
            ->form(fn ($record, $livewire) => [
                Select::make('cobro')->label('Pago')->required()->native(false)
                    ->options(self::porConfirmar($record, $livewire)->mapWithKeys(fn (Cobro $c) => [$c->id => self::etiqueta($c)]))
                    ->default(self::porConfirmar($record, $livewire)->first()?->id),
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

    /** La venta de la fila: la del pedido, la venta misma, o la dueña de la tabla de cobros. */
    private static function venta($record, $livewire): ?Sale
    {
        return match (true) {
            $record instanceof StoreOrder => $record->sale,
            $record instanceof Sale       => $record,
            default                       => method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null,
        };
    }

    private static function porConfirmar($record, $livewire)
    {
        return self::venta($record, $livewire)?->cobros()->where('estado', Cobro::POR_CONFIRMAR)->get() ?? collect();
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
