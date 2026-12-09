<?php

namespace App\Filament\Cms\Resources;

use App\Filament\Cms\Resources\CmsPostResource\Pages;
use App\Models\CmsPost;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CmsPostResource extends Resource
{
    protected static ?string $model = CmsPost::class;

    protected static ?string $tenantRelationshipName = 'cmsPosts';
    protected static ?string $navigationIcon         = 'heroicon-o-newspaper';
    protected static ?string $navigationLabel        = 'Noticias / Blog';
    protected static ?string $navigationGroup        = 'Blog';
    protected static ?int    $navigationSort         = 1;
    protected static ?string $modelLabel             = 'Noticia';
    protected static ?string $pluralModelLabel       = 'Noticias';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\TextInput::make('titulo')
                    ->label('Título de la noticia')->required()->maxLength(200)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Forms\Set $set, ?string $state) =>
                        $set('slug', Str::slug($state ?? ''))
                    )->columnSpanFull(),
                Forms\Components\TextInput::make('slug')
                    ->label('URL amigable (slug)')->required()->maxLength(200)
                    ->helperText('Se genera automáticamente del título.')->columnSpanFull(),
                // Categoría libre: la escribe el cliente (p. ej. Fotografía, Video, Branding).
                // Su web puede filtrar por ella, como hace Zeta con su portafolio.
                Forms\Components\TextInput::make('serie')
                    ->label('Categoría')->maxLength(100)
                    ->datalist(fn () => CmsPost::query()->whereNotNull('serie')->distinct()->orderBy('serie')->pluck('serie')->all())
                    ->helperText('Agrupa tus publicaciones. Escribe siempre igual la misma categoría.'),
                Forms\Components\Toggle::make('destacado')
                    ->label('Destacada')->helperText('Las destacadas salen primero en tu web.')
                    ->inline(false),
                Forms\Components\Textarea::make('resumen')
                    ->label('Resumen')->rows(2)->maxLength(300)
                    ->helperText('Una o dos líneas para la lista. Si lo dejas vacío, se usa el inicio del contenido.')
                    ->columnSpanFull(),
                Forms\Components\RichEditor::make('contenido')
                    ->label('Contenido')->required()
                    ->toolbarButtons(['bold','italic','underline','bulletList','orderedList','h2','h3','paragraph','link','blockquote','attachFiles','undo','redo'])
                    ->fileAttachmentsDisk('public')->fileAttachmentsDirectory('cms/posts')
                    ->helperText('Con el botón de imagen agregas fotos dentro del contenido.')
                    ->columnSpanFull(),
                Forms\Components\FileUpload::make('imagen')
                    ->label('Imagen principal')->image()->maxSize(2048)->disk('public')->directory('cms/posts')
                    ->imagePreviewHeight('120')
                    ->helperText('JPG o PNG. Recomendado: 1200×630 px.')->columnSpanFull(),
                Forms\Components\DateTimePicker::make('publicado_en')
                    ->label('Fecha de publicación')->placeholder('Dejar vacío para publicar ahora')->native(false),
                Forms\Components\Toggle::make('activo')->label('Publicada')->default(true),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('serie')->label('Categoría')
                    ->options(fn () => CmsPost::query()->whereNotNull('serie')->distinct()->orderBy('serie')->pluck('serie', 'serie')->all()),
            ])
            ->columns([
                Tables\Columns\ImageColumn::make('imagen')->label('')->height(40)->width(64),
                Tables\Columns\TextColumn::make('titulo')->label('Título')->searchable()
                    ->description(fn (CmsPost $r) => $r->slug)->weight('semibold'),
                Tables\Columns\TextColumn::make('serie')->label('Categoría')->badge()->placeholder('Sin categoría')->sortable(),
                Tables\Columns\IconColumn::make('destacado')->label('Destacada')->boolean(),
                Tables\Columns\TextColumn::make('publicado_en')->label('Publicada')
                    ->since()->placeholder('Sin fecha')->sortable()->color('gray'),
                Tables\Columns\ToggleColumn::make('activo')->label('Publicada'),
            ])
            ->actions([Tables\Actions\EditAction::make(), Tables\Actions\DeleteAction::make()])
            ->bulkActions([Tables\Actions\BulkActionGroup::make([Tables\Actions\DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListCmsPosts::route('/'),
            'create' => Pages\CreateCmsPost::route('/create'),
            'edit'   => Pages\EditCmsPost::route('/{record}/edit'),
        ];
    }
}
