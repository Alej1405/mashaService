<?php

namespace App\Filament\App\Resources\SaleResource\RelationManagers;

use App\Filament\Compartido\AccionesDeCobro;
use App\Models\Cobro;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Los pagos de una venta a crédito: cuánto, cómo, a dónde entró y su comprobante. */
class CobrosRelationManager extends RelationManager
{
    protected static string $relationship = 'cobros';

    protected static ?string $title = 'Pagos';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->forma_pago === 'credito';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('fecha')->label('Fecha')->date('d/m/Y'),
                Tables\Columns\TextColumn::make('monto')->label('Monto')->money('USD'),
                Tables\Columns\TextColumn::make('forma')->label('Forma')->formatStateUsing(fn ($state, Cobro $record) => $record->formaLegible()),
                Tables\Columns\TextColumn::make('destino')->label('Entró a')
                    ->state(fn (Cobro $record) => $record->cashRegister?->nombre
                        ?? ($record->bankAccount ? 'Banco ·' . substr((string) $record->bankAccount->numero_cuenta, -4) : null))
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        Cobro::CONFIRMADO => 'Confirmado',
                        Cobro::RECHAZADO  => 'Rechazado',
                        default           => 'Por confirmar',
                    })
                    ->color(fn (string $state) => match ($state) {
                        Cobro::CONFIRMADO => 'success',
                        Cobro::RECHAZADO  => 'danger',
                        default           => 'warning',
                    }),
                Tables\Columns\TextColumn::make('origen')->label('Lo registró')
                    ->formatStateUsing(fn (string $state) => $state === 'cliente' ? 'El cliente (portal)' : 'La empresa'),
                Tables\Columns\TextColumn::make('comprobante')->label('Comprobante')
                    ->formatStateUsing(fn ($state) => $state ? 'Abrir' : null)
                    ->url(fn (Cobro $record) => $record->comprobante ? route('erp.cobro.comprobante', $record->id) : null, true)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('motivo_rechazo')->label('Motivo del rechazo')->placeholder('—')->wrap(),
            ])
            ->headerActions([
                AccionesDeCobro::registrarPago(),
                AccionesDeCobro::confirmarPago(),
                AccionesDeCobro::rechazarPago(),
            ])
            ->emptyStateHeading('Sin pagos todavía')
            ->emptyStateDescription('Registra cada pago con «Registrar pago». Los que suba el cliente desde el portal aparecen aquí por confirmar.');
    }
}
