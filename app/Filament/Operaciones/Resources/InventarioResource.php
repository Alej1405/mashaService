<?php

namespace App\Filament\Operaciones\Resources;

use App\Filament\Operaciones\Resources\InventarioResource\Pages;

use App\Filament\Operaciones\Resources\SupplierResource;
use App\Models\Almacen;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Models\UbicacionAlmacen;
use App\Models\ZonaAlmacen;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class InventarioResource extends Resource
{
    protected static ?string $navigationLabel = 'Inventario';
    protected static ?string $navigationGroup = 'Producto';
    protected static ?string $model = InventoryItem::class;
    protected static ?string $tenantRelationshipName = 'inventoryItems';

    protected static ?string $navigationIcon = 'heroicon-o-cube';
    protected static ?int $navigationSort = 1;
    protected static ?string $modelLabel = 'ítem';
    protected static ?string $pluralModelLabel = 'Inventario';
    protected static ?string $tenantOwnershipRelationshipName = 'empresa';

    public static function canAccess(): bool
    {
        return \App\Helpers\PlanHelper::hasModule('inventario');
    }

    /** Campos para crear una unidad de medida al vuelo (con familia + factor). */
    public static function unidadCreateForm(): array
    {
        return [
            Forms\Components\TextInput::make('nombre')->label('Nombre')->required()->maxLength(100),
            Forms\Components\TextInput::make('abreviatura')->label('Abreviatura')->maxLength(10),
            Forms\Components\Select::make('tipo')
                ->label('Familia')
                ->options(['conteo' => 'Conteo', 'longitud' => 'Longitud', 'masa' => 'Masa', 'volumen' => 'Volumen'])
                ->native(false)
                ->helperText('Solo se convierte entre unidades de la misma familia.'),
            Forms\Components\TextInput::make('factor')
                ->label('Factor (base de su familia)')
                ->numeric()->default(1)
                ->helperText('1 Litro = 1000 (base mL); 1 kg = 1000 (base g). Deja 1 para empaques (rollo, caja).'),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Tabs::make('Tabs')
                    ->tabs([
                        Forms\Components\Tabs\Tab::make('Información General')
                            ->schema([
                                Forms\Components\FileUpload::make('foto_path')
                                    ->label('Foto del Producto')
                                    ->image()
                                    ->imageResizeMode('cover')
                                    ->imageCropAspectRatio('1:1')
                                    ->imageResizeTargetWidth('400')
                                    ->imageResizeTargetHeight('400')
                                    ->disk('public')
                                    ->directory('inventario/fotos')
                                    ->visibility('public')
                                    ->maxSize(2048)
                                    ->columnSpanFull(),
                                Forms\Components\TextInput::make('codigo')
                                    ->label('Código')
                                    ->default(fn () => 'INV-' . strtoupper(uniqid()))
                                    ->readOnly()
                                    ->required(),
                                Forms\Components\TextInput::make('nombre')
                                    ->label('Nombre del Ítem')
                                    ->required()
                                    ->maxLength(255),
                                Forms\Components\Select::make('type')
                                    ->label('Tipo de Ítem')
                                    ->options([
                                        'insumo' => 'Insumo',
                                        'materia_prima' => 'Materia Prima',
                                        'producto_terminado' => 'Producto Terminado',
                                        'materia_prima_procesada' => 'Materia prima procesada',
                                        'activo_fijo' => 'Activo Fijo',
                                        'servicio' => 'Servicio',
                                    ])
                                    ->reactive()
                                    ->required(),
                                Forms\Components\Select::make('measurement_unit_id')
                                    ->label('Unidad de Medida')
                                    ->relationship('measurementUnit', 'nombre', fn ($query) => $query->where('activo', true))
                                    ->searchable()
                                    ->preload()
                                    ->label('Unidad de uso / stock')
                                    ->helperText('En esta unidad consumes el insumo y se lleva el stock (ej: metros, ml, gramos).')
                                    ->createOptionModalHeading('Nueva Unidad de Medida')
                                    ->createOptionForm(static::unidadCreateForm())
                                    ->createOptionUsing(fn (array $data): int =>
                                        MeasurementUnit::create([...$data, 'empresa_id' => Filament::getTenant()->id])->getKey()),
                                // ── Ubicación en cascada: Almacén → Zona → Posición ──────
                                Forms\Components\Select::make('almacen_id')
                                    ->label('Almacén')
                                    ->options(fn () => Almacen::where('empresa_id', Filament::getTenant()->id)
                                        ->where('activo', true)
                                        ->orderBy('nombre')
                                        ->pluck('nombre', 'id'))
                                    ->live()
                                    ->dehydrated(false)
                                    ->nullable()
                                    ->placeholder('— Sin almacén —')
                                    ->afterStateHydrated(function (Forms\Components\Select $component, $record) {
                                        if ($record?->ubicacion_almacen_id) {
                                            $ub = UbicacionAlmacen::find($record->ubicacion_almacen_id);
                                            $component->state(ZonaAlmacen::find($ub?->zona_id)?->almacen_id);
                                        }
                                    })
                                    ->afterStateUpdated(function (Forms\Set $set) {
                                        $set('zona_id', null);
                                        $set('ubicacion_almacen_id', null);
                                    }),

                                Forms\Components\Select::make('zona_id')
                                    ->label('Zona')
                                    ->options(fn (Forms\Get $get) =>
                                        $get('almacen_id')
                                            ? ZonaAlmacen::where('almacen_id', $get('almacen_id'))
                                                ->where('activo', true)
                                                ->orderBy('nombre')
                                                ->get()
                                                ->mapWithKeys(fn ($z) => [$z->id => "{$z->nombre} ({$z->codigo})"])
                                            : []
                                    )
                                    ->live()
                                    ->dehydrated(false)
                                    ->nullable()
                                    ->placeholder('— Selecciona zona —')
                                    ->hidden(fn (Forms\Get $get) => empty($get('almacen_id')))
                                    ->afterStateHydrated(function (Forms\Components\Select $component, $record) {
                                        if ($record?->ubicacion_almacen_id) {
                                            $ub = UbicacionAlmacen::find($record->ubicacion_almacen_id);
                                            $component->state($ub?->zona_id);
                                        }
                                    })
                                    ->afterStateUpdated(function (Forms\Set $set) {
                                        $set('ubicacion_almacen_id', null);
                                    }),

                                Forms\Components\Select::make('ubicacion_almacen_id')
                                    ->label('Posición')
                                    ->options(fn (Forms\Get $get) =>
                                        $get('zona_id')
                                            ? UbicacionAlmacen::where('zona_id', $get('zona_id'))
                                                ->where('activo', true)
                                                ->orderBy('nombre')
                                                ->get()
                                                ->mapWithKeys(fn ($u) => [$u->id => "{$u->nombre} ({$u->codigo_ubicacion})"])
                                            : []
                                    )
                                    ->nullable()
                                    ->placeholder('— Selecciona posición —')
                                    ->hidden(fn (Forms\Get $get) => empty($get('zona_id')))
                                    ->helperText('Solo se guarda la posición final; el almacén y zona se derivan de ella.'),
                                Forms\Components\RichEditor::make('descripcion')
                                    ->label('Descripción')
                                    ->columnSpanFull(),
                            ])->columns(2),

                        Forms\Components\Tabs\Tab::make('Precios y Stock')
                            ->schema([
                                Forms\Components\TextInput::make('purchase_price')
                                    ->label('Precio de Compra')
                                    ->numeric()
                                    ->prefix('$')
                                    ->default(0),
                                Forms\Components\Radio::make('precio_compra_es_total')
                                    ->label('Ese precio es')
                                    ->options([0 => 'Por unidad de compra', 1 => 'Por toda la compra'])
                                    ->default(0)
                                    ->inline(),
                                Forms\Components\TextInput::make('sale_price')
                                    ->label('Precio de Venta')
                                    ->numeric()
                                    ->prefix('$'),
                                Forms\Components\TextInput::make('stock_actual')
                                    ->label('Stock Actual')
                                    ->numeric()
                                    ->default(0),
                                Forms\Components\TextInput::make('stock_minimo')
                                    ->label('Stock Mínimo (Alerta)')
                                    ->numeric()
                                    ->default(0),
                                Forms\Components\Section::make('Cómo compras vs cómo usas')
                                    ->description('Si compras el insumo en una unidad distinta a la que consumes (rollos→metros, kg→ml…). El stock siempre se lleva en la unidad de uso.')
                                    ->schema([
                                        Forms\Components\Select::make('purchase_unit_id')
                                            ->label('Unidad de compra')
                                            ->relationship('purchaseUnit', 'nombre', fn ($query) => $query->where('activo', true))
                                            ->getOptionLabelFromRecordUsing(fn ($record) => "{$record->nombre} ({$record->abreviatura})")
                                            ->searchable()
                                            ->preload()
                                            ->nullable()
                                            ->live()
                                            ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                                // Misma familia (kg→g, L→ml): calcula la equivalencia sola.
                                                $compra = $state ? MeasurementUnit::find($state) : null;
                                                $uso    = ($u = $get('measurement_unit_id')) ? MeasurementUnit::find($u) : null;
                                                if ($compra && $uso && $compra->esCompatibleCon($uso)) {
                                                    $set('conversion_factor', $compra->convertir(1, $uso));
                                                }
                                            })
                                            ->helperText('Déjala en blanco si compras y usas la misma unidad.')
                                            ->createOptionModalHeading('Nueva Unidad de Medida')
                                            ->createOptionForm(static::unidadCreateForm())
                                            ->createOptionUsing(fn (array $data): int =>
                                                MeasurementUnit::create([...$data, 'empresa_id' => Filament::getTenant()->id])->getKey())
                                            ->columnSpan(1),
                                        Forms\Components\TextInput::make('conversion_factor')
                                            ->label(fn (Forms\Get $get) => '1 ' . (MeasurementUnit::find($get('purchase_unit_id'))?->abreviatura ?? 'compra') . ' = ? ' . (MeasurementUnit::find($get('measurement_unit_id'))?->abreviatura ?? 'uso'))
                                            ->numeric()
                                            ->default(1)
                                            ->minValue(0.00000001)
                                            ->live(onBlur: true)
                                            ->visible(fn (Forms\Get $get) => !empty($get('purchase_unit_id')))
                                            ->helperText(function (Forms\Get $get) {
                                                $compra = ($p = $get('purchase_unit_id')) ? MeasurementUnit::find($p) : null;
                                                $uso    = ($u = $get('measurement_unit_id')) ? MeasurementUnit::find($u) : null;
                                                if (! $compra || ! $uso) return 'Cuántas unidades de uso hay en 1 de compra.';
                                                if ($compra->esCompatibleCon($uso)) return 'Misma familia: se calculó solo; puedes ajustarlo.';
                                                return 'Distinta familia (ej. kg→ml): defínelo tú. En líquidos, es la densidad.';
                                            })
                                            ->columnSpan(1),
                                        Forms\Components\Placeholder::make('_conv_preview')
                                            ->label('')
                                            ->content(function (Forms\Get $get): \Illuminate\Support\HtmlString {
                                                $compra = ($p = $get('purchase_unit_id')) ? MeasurementUnit::find($p) : null;
                                                $uso    = ($u = $get('measurement_unit_id')) ? MeasurementUnit::find($u) : null;
                                                $f      = (float) ($get('conversion_factor') ?? 0);
                                                if (! $compra || ! $uso || $f <= 0) {
                                                    return new \Illuminate\Support\HtmlString('<span style="color:#9ca3af">Elige la unidad de compra para ver la equivalencia.</span>');
                                                }
                                                return new \Illuminate\Support\HtmlString("📦 Compras <b>1 {$compra->abreviatura}</b> → entran <b>{$f} {$uso->abreviatura}</b> al stock.");
                                            })
                                            ->visible(fn (Forms\Get $get) => ! empty($get('purchase_unit_id')))
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2)
                                    ->columnSpanFull(),
                            ])->columns(2),

                        Forms\Components\Tabs\Tab::make('Lote y Caducidad')
                            ->schema([
                                Forms\Components\TextInput::make('lote')
                                    ->label('Lote o Nro. de Serie')
                                    ->maxLength(255),
                                Forms\Components\DatePicker::make('fecha_caducidad')
                                    ->label('Fecha de Caducidad'),
                            ])
                            ->columns(2)
                            ->visible(fn (Forms\Get $get) => in_array($get('type'), ['insumo', 'materia_prima'])),

                        Forms\Components\Tabs\Tab::make('Cómo se prepara')
                            ->schema([
                                Forms\Components\Toggle::make('solo_bajo_pedido')
                                    ->label('Se elabora solo cuando hay pedido')
                                    ->helperText('No se mantiene en stock: se prepara fresco cada vez que un pedido lo necesita. Si lo apagas, se prepara solo lo que falte respecto al stock.')
                                    ->default(false)
                                    ->columnSpanFull(),
                                Forms\Components\Repeater::make('_receta')
                                    ->label('Receta — qué consume para prepararse')
                                    ->dehydrated(true)
                                    ->default([])
                                    ->afterStateHydrated(function (Forms\Components\Repeater $component, $record) {
                                        // Al editar: la receta se lee de la presentación del ítem.
                                        if ($record?->presentation) {
                                            $component->state(
                                                $record->presentation->formulaLines
                                                    ->map(fn ($l) => [
                                                        'inventory_item_id'   => $l->inventory_item_id,
                                                        'cantidad'            => (float) $l->cantidad,
                                                        'measurement_unit_id' => $l->measurement_unit_id,
                                                    ])->values()->toArray()
                                            );
                                        }
                                    })
                                    ->schema([
                                        Forms\Components\Select::make('inventory_item_id')
                                            ->label('Insumo / Materia prima')
                                            ->options(fn () => InventoryItem::where('activo', true)
                                                ->whereIn('type', ['insumo', 'materia_prima'])
                                                ->orderBy('nombre')
                                                ->get()
                                                ->mapWithKeys(fn ($i) => [$i->id => trim("{$i->codigo} — {$i->nombre}")]))
                                            ->searchable()
                                            ->required()
                                            ->columnSpan(3),
                                        Forms\Components\TextInput::make('cantidad')
                                            ->label('Cantidad')
                                            ->numeric()
                                            ->required()
                                            ->columnSpan(2),
                                        Forms\Components\Select::make('measurement_unit_id')
                                            ->label('Unidad')
                                            ->options(fn () => MeasurementUnit::where('activo', true)->pluck('abreviatura', 'id'))
                                            ->searchable()
                                            ->columnSpan(2),
                                    ])
                                    ->columns(7)
                                    ->addActionLabel('Agregar insumo')
                                    ->columnSpanFull(),
                            ])
                            ->visible(fn (Forms\Get $get) => $get('type') === 'materia_prima_procesada'),

                        Forms\Components\Tabs\Tab::make('Contabilidad y Proveedor')
                            ->schema([
                                Forms\Components\Select::make('supplier_id')
                                    ->label('Proveedor Predeterminado')
                                    ->relationship('supplier', 'nombre')
                                    ->searchable()
                                    ->preload()
                                    ->createOptionModalHeading('Nuevo Proveedor')
                                    ->createOptionForm(fn () => SupplierResource::getQuickCreateFormSchema())
                                    ->createOptionUsing(function (array $data): int {
                                        return \App\Models\Supplier::create([
                                            ...$data,
                                            'empresa_id' => \Filament\Facades\Filament::getTenant()->id,
                                        ])->getKey();
                                    }),
                            ])->columns(2),

                        Forms\Components\Tabs\Tab::make('Archivos y Fichas (PDFs)')
                            ->schema([
                                Forms\Components\Repeater::make('files')
                                    ->label('Documentos PDF Relacionados')
                                    ->relationship('files')
                                    ->schema([
                                        Forms\Components\TextInput::make('nombre_archivo')
                                            ->label('Nombre Mnemónico')
                                            ->required()
                                            ->maxLength(255),
                                        Forms\Components\Select::make('tipo')
                                            ->label('Tipo de Documento')
                                            ->options([
                                                'ficha_tecnica' => 'Ficha Técnica',
                                                'certificado' => 'Certificado de Calidad',
                                                'hoja_seguridad' => 'Hoja de Seguridad',
                                                'otro' => 'Otro',
                                            ])
                                            ->required(),
                                        Forms\Components\TextInput::make('descripcion')
                                            ->label('Descripción Breve')
                                            ->maxLength(255)
                                            ->columnSpanFull(),
                                        Forms\Components\FileUpload::make('path')
                                            ->label('Archivo PDF')
                                            ->acceptedFileTypes(['application/pdf'])
                                            ->disk('fichas')
                                            ->visibility('private')
                                            ->maxSize(5120) // 5MB max
                                            ->required()
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2)
                                    ->maxItems(10)
                                    ->itemLabel(fn (array $state): ?string => $state['nombre_archivo'] ?? null),
                            ]),
                    ])
                    ->columnSpanFull()
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['stocks.ubicacion', 'stocks.almacen', 'measurementUnit']))
            ->columns([
                Tables\Columns\ImageColumn::make('foto_path')
                    ->label('')
                    ->disk('public')
                    ->circular()
                    ->size(40)
                    ->defaultImageUrl(fn () => null)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('codigo')
                    ->label('Código')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('nombre')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'materia_prima'      => 'Materia prima',
                        'producto_terminado' => 'Producto terminado',
                        'materia_prima_procesada' => 'Materia prima procesada',
                        'activo_fijo'        => 'Activo fijo',
                        'insumo'             => 'Insumo',
                        'servicio'           => 'Servicio',
                        default              => ucfirst(str_replace('_', ' ', (string) $state)),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'materia_prima'      => 'info',
                        'producto_terminado' => 'success',
                        'materia_prima_procesada' => 'info',
                        'activo_fijo'        => 'warning',
                        default              => 'gray',
                    }),
                Tables\Columns\TextColumn::make('measurementUnit.abreviatura')
                    ->label('U.M.')
                    ->sortable(),
                Tables\Columns\TextColumn::make('purchaseUnit.abreviatura')
                    ->label('Compra')
                    ->placeholder('igual a U.M.')
                    ->formatStateUsing(function ($state, $record) {
                        if (! $record->purchase_unit_id || ! $state) {
                            return '—';
                        }
                        $um = $record->measurementUnit?->abreviatura ?? 'u.';
                        $f  = rtrim(rtrim(number_format((float) $record->conversion_factor, 4, '.', ''), '0'), '.');
                        return "{$state}  ·  1 = {$f} {$um}";
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('stock_actual')
                    ->label('Stock')
                    ->badge()
                    ->sortable()
                    ->color(fn ($record) => match (true) {
                        (float) $record->stock_actual <= 0 => 'danger',
                        (bool) $record->stock_bajo         => 'warning',
                        default                            => 'success',
                    })
                    ->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format((float) $state, 4, '.', ''), '0'), '.') . ' ' . ($record->measurementUnit?->abreviatura ?? ''))
                    ->description(fn ($record) => 'mín: ' . rtrim(rtrim(number_format((float) $record->stock_minimo, 4, '.', ''), '0'), '.')),
                Tables\Columns\TextColumn::make('ubicacion')
                    ->label('Ubicación')
                    ->getStateUsing(function ($record): ?string {
                        $stock = $record->stocks->firstWhere('cantidad', '>', 0) ?? $record->stocks->first();
                        return $stock?->ubicacion?->codigo_ubicacion;
                    })
                    ->description(fn ($record): ?string => ($record->stocks->first()?->almacen?->nombre))
                    ->placeholder('sin ubicar'),
                Tables\Columns\TextColumn::make('costo_promedio')
                    ->label('Costo prom.')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => '$ ' . number_format((float) $state, 4, ',', '.')),
                Tables\Columns\TextColumn::make('saldo_valorado')
                    ->label('Valor')
                    ->alignEnd()
                    ->sortable()
                    ->weight('bold')
                    ->formatStateUsing(fn ($state): string => '$ ' . number_format((float) $state, 2, ',', '.')),
                Tables\Columns\TextColumn::make('purchase_price')
                    ->label('P. compra')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => '$ ' . number_format((float) $state, 2, ',', '.'))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('supplier.nombre')
                    ->label('Proveedor')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('activo')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('Filtrar por Tipo')
                    ->options([
                        'insumo' => 'Insumo',
                        'materia_prima' => 'Materia Prima',
                        'producto_terminado' => 'Producto Terminado',
                        'materia_prima_procesada' => 'Materia prima procesada',
                        'activo_fijo' => 'Activo Fijo',
                        'servicio' => 'Servicio',
                    ]),
                Tables\Filters\Filter::make('stock_bajo')
                    ->label('Alerta de Stock Bajo')
                    ->query(fn (Builder $query): Builder => $query->whereColumn('stock_actual', '<=', 'stock_minimo')),
            ])
            ->recordUrl(fn (InventoryItem $record): string => static::getUrl('view', ['record' => $record]))
            ->actions([
                Tables\Actions\ActionGroup::make([
                Tables\Actions\ViewAction::make()->label('Ficha'),
                Tables\Actions\EditAction::make()->slideOver()
                    ->using(fn ($record, array $data): InventoryItem => static::guardarConReceta($data, $record)),
                Tables\Actions\Action::make('movimiento')
                    ->label('Registrar movimiento')
                    ->icon('heroicon-o-arrows-right-left')
                    ->url(fn (InventoryItem $record): string => \App\Filament\Operaciones\Pages\RegistrarMovimiento::getUrl() . '?item=' . $record->id),
                // La etiqueta se ve y se imprime desde la ficha del producto:
                // quien registra el ítem es quien va a pegar el QR en la gaveta.
                Tables\Actions\Action::make('etiqueta')
                    ->label('Etiqueta')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->modalHeading(fn (InventoryItem $record): string => $record->nombre)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (InventoryItem $record): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString(
                        '<div style="display:flex;gap:20px;align-items:center;padding:18px">'
                        . '<div style="flex-shrink:0">' . $record->qrSvg(150) . '</div>'
                        . '<div>'
                        . '<p style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#64748b">' . e($record->codigo) . '</p>'
                        . '<p style="font-size:17px;font-weight:700;color:#0f172a;margin-top:2px">' . e($record->nombre) . '</p>'
                        . '<p style="font-size:26px;font-weight:700;color:#0f172a;margin-top:8px">'
                        . e(optional($record->stocks->first())->ubicacion->codigo_ubicacion ?? 'sin ubicación') . '</p>'
                        . '<p style="font-size:12px;color:#64748b;margin-top:10px">Al escanearlo se abre la ficha del producto.</p>'
                        . '<p style="font-size:12px;color:#94a3b8;font-family:ui-monospace,monospace;margin-top:4px">' . e($record->urlQr()) . '</p>'
                        . '<p style="margin-top:12px"><a href="' . route('inventario.etiquetas.pdf', ['item' => $record->id, 'empresa' => $record->empresa_id])
                        . '" style="display:inline-block;background:#4f46e5;color:#fff;font-weight:700;font-size:13px;padding:8px 14px;border-radius:8px;text-decoration:none">Descargar PDF</a></p>'
                        . '</div></div>'
                    )),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    /**
     * Guarda el ítem y, si es materia prima procesada, su receta. Lo usan tanto el
     * botón «Crear» como los «Editar», para no repetir la lógica de la receta.
     */
    public static function guardarConReceta(array $data, ?InventoryItem $record = null): InventoryItem
    {
        $receta = $data['_receta'] ?? [];
        unset($data['_receta']);

        if ($record) {
            $record->update($data);
            $item = $record;
        } else {
            $data['empresa_id'] = \Filament\Facades\Filament::getTenant()->id;
            $item = InventoryItem::create($data);
        }

        if ($item->type === 'materia_prima_procesada') {
            app(\App\Modules\Produccion\Services\SincronizarSemielaborado::class)
                ->sincronizar($item, is_array($receta) ? $receta : []);
        }

        return $item;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventario::route('/'),
            // Sin página de edición: la ficha con su kardex es la pantalla del
            // ítem, y editar es una acción dentro de ella. Un formulario suelto
            // no dice nada de lo que pasa con el producto.
            'view'  => Pages\FichaItem::route('/{record}'),
        ];
    }

    public static function getQuickCreateFormSchema(): array
    {
        return [
            Forms\Components\TextInput::make('nombre')
                ->label('Nombre del Ítem')
                ->required()
                ->maxLength(255),
            Forms\Components\Select::make('type')
                ->label('Tipo de Ítem')
                ->options([
                    'insumo' => 'Insumo',
                    'materia_prima' => 'Materia Prima',
                    'producto_terminado' => 'Producto Terminado',
                    'materia_prima_procesada' => 'Materia prima procesada',
                    'activo_fijo' => 'Activo Fijo',
                    'servicio' => 'Servicio',
                ])
                ->required(),
            Forms\Components\Select::make('measurement_unit_id')
                ->label('Unidad de Medida')
                ->relationship('measurementUnit', 'nombre', fn ($query) => $query->where('activo', true))
                ->required()
                ->searchable()
                ->preload(),
            Forms\Components\TextInput::make('purchase_price')
                ->label('Precio de Compra')
                ->numeric()
                ->prefix('$')
                ->default(0),
        ];
    }
}
