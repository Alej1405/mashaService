<?php

namespace App\Filament\Operaciones\Resources\ConteoInventarioResource\Pages;

use App\Filament\Operaciones\Resources\ConteoInventarioResource;
use App\Models\ConteoInventario;
use App\Models\ConteoInventarioLinea;
use App\Models\InventoryItem;
use App\Modules\Inventario\Actions\AplicarConteo;
use App\Modules\Inventario\Actions\ImportarConteo;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Storage;

/**
 * Una pantalla para revisar el conteo y aplicarlo: arriba la fecha, abajo las
 * líneas con su estado. «Aplicar» solo lleva al kardex lo que está listo.
 */
class RevisarConteo extends EditRecord
{
    protected static string $resource = ConteoInventarioResource::class;

    public function getTitle(): string
    {
        return 'Conteo del ' . $this->record->fecha->format('d/m/Y');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [$this->importar(), $this->agregarNoContados(), $this->aplicar()];
    }

    /** @return \Illuminate\Support\Collection<int, ConteoInventarioLinea> */
    private function pendientes()
    {
        return $this->record->lineas()->whereNull('aplicada_at')->with('item', 'unidad', 'conteo')->get();
    }

    private function aplicar(): Action
    {
        return Action::make('aplicar')
            ->label(fn () => 'Aplicar las listas (' . $this->pendientes()->filter(fn ($l) => $l->evaluar()['estado'] === ConteoInventarioLinea::LISTA)->count() . ')')
            ->icon('heroicon-o-check-badge')->color('success')
            ->requiresConfirmation()
            ->modalHeading('¿Aplicar el conteo al inventario?')
            ->modalDescription(function () {
                $listas = $this->pendientes()->filter(fn ($l) => $l->evaluar()['estado'] === ConteoInventarioLinea::LISTA);
                $sobra  = $listas->sum(fn ($l) => max(0, (float) (string) $l->evaluar()['valor']));
                $falta  = $listas->sum(fn ($l) => min(0, (float) (string) $l->evaluar()['valor']));

                return sprintf(
                    '%d líneas entran al kardex con fecha %s: sobrantes por $%s y faltantes por $%s, cada una con su asiento. Las que cuadran se cierran sin movimiento. Las que están por verificar no se tocan.',
                    $listas->count(), $this->record->fecha->format('d/m/Y'),
                    number_format($sobra, 2, ',', '.'), number_format(abs($falta), 2, ',', '.'),
                );
            })
            ->modalSubmitActionLabel('Aplicar')
            ->action(function () {
                try {
                    $r = app(AplicarConteo::class)->handle($this->record);
                    Notification::make()->success()->title('Conteo aplicado')
                        ->body("{$r['ajustadas']} ajustes en el kardex, {$r['cuadradas']} cuadraron, {$r['por_verificar']} siguen por verificar.")
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()->danger()->persistent()->title('No se aplicó nada')->body($e->getMessage())->send();
                }
            });
    }

    private function importar(): Action
    {
        return Action::make('importar')
            ->label('Importar CSV')->icon('heroicon-o-arrow-up-tray')->color('gray')
            ->modalHeading('Importar lo que contó bodega')
            ->modalDescription('Columnas: producto ; cantidad ; unidad ; ítem del ERP (id o código, opcional). Todo llega por verificar: cada emparejamiento se confirma aquí.')
            ->form([
                FileUpload::make('archivo')->label('Archivo CSV')->required()
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                    ->disk('local')->directory('tmp-conteos'),
            ])
            ->action(function (array $data) {
                $ruta = Storage::disk('local')->path($data['archivo']);
                try {
                    $n = app(ImportarConteo::class)->handle($this->record, $ruta);
                    Notification::make()->success()->title("{$n} líneas importadas")->body('Revisa y confirma cada una.')->send();
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('No se importó')->body($e->getMessage())->send();
                } finally {
                    Storage::disk('local')->delete($data['archivo']);
                }
            });
    }

    /** Lo que el ERP tiene con stock y nadie contó: se agrega a cero solo si alguien lo marca. */
    private function agregarNoContados(): Action
    {
        return Action::make('noContados')
            ->label('No contados')->icon('heroicon-o-eye-slash')->color('gray')
            ->modalHeading('Ítems con stock que no están en este conteo')
            ->modalDescription('Marca los que bodega confirma que ya no hay: entran con cantidad 0, sin confirmar. Los que estén en otra bodega no se marcan.')
            ->form([
                CheckboxList::make('items')->label('')
                    ->options(fn () => $this->noContados())
                    ->searchable()->bulkToggleable()->columns(1),
            ])
            ->modalSubmitActionLabel('Agregar al conteo')
            ->action(function (array $data) {
                $items = InventoryItem::withoutGlobalScopes()->with('purchaseUnit', 'measurementUnit')
                    ->whereIn('id', $data['items'] ?? [])->where('empresa_id', $this->record->empresa_id)->get();

                foreach ($items as $item) {
                    $this->record->lineas()->create([
                        'descripcion'         => $item->nombre,
                        'cantidad'            => 0,
                        'measurement_unit_id' => ($item->purchaseUnit ?? $item->measurementUnit)?->id,
                        'inventory_item_id'   => $item->id,
                        'confirmado'          => false,
                        'nota'                => 'No apareció en el conteo de bodega.',
                    ]);
                }

                Notification::make()->success()->title($items->count() . ' ítems agregados en 0')->send();
            });
    }

    /** @return array<int, string> */
    private function noContados(): array
    {
        /** @var ConteoInventario $conteo */
        $conteo = $this->record;

        return InventoryItem::withoutGlobalScopes()
            ->where('empresa_id', $conteo->empresa_id)
            ->where('activo', true)
            ->where('stock_actual', '>', 0)
            ->where('type', 'not like', 'activo_fijo%')   // los activos fijos no se cuentan en bodega
            ->whereNotIn('id', $conteo->lineas()->whereNotNull('inventory_item_id')->select('inventory_item_id'))
            ->orderBy('nombre')
            ->get()
            ->mapWithKeys(fn ($i) => [$i->id => sprintf('%s · %s %s · $%s', $i->nombre,
                rtrim(rtrim(number_format((float) $i->stock_actual, 4, ',', '.'), '0'), ','), $i->unidadDeKardex(),
                number_format((float) $i->saldo_valorado, 2, ',', '.'))])
            ->all();
    }
}
