<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\Category;
use App\Services\DigitecSyncService;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('category_id')
                    ->label('Kategorie')
                    ->relationship('category', 'name')
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('price')
                    ->label('Preis (CHF)')
                    ->nullable()
                    ->numeric()
                    ->prefix('CHF ')
                    ->minValue(0),
                TextInput::make('name')
                    ->label('Produktname')
                    ->required()
                    ->columnSpanFull(),
                Toggle::make('in_stock')
                    ->label('Auf Lager')
                    ->default(true),
                TextInput::make('url')
                    ->label('Digitec-URL')
                    ->url()
                    ->placeholder('https://www.digitec.ch/...')
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set, DigitecSyncService $service): void {
                        if (blank($state)) {
                            return;
                        }

                        try {
                            $category = Category::query()->find($get('category_id'));
                            $product = $service->fetchProductDetails($state, $category?->slug);
                            $set('name', $product['name']);
                            $set('price', $product['price']);
                            $set('in_stock', $product['in_stock']);
                            $set('specs', json_encode(
                                $product['specs'],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                            ));

                            Notification::make()
                                ->title($product['found'] ? 'Produktdaten geladen' : 'Produkt nicht gefunden')
                                ->body($product['message'] ?? 'Name, Preis, Lagerstatus und Spezifikationen wurden übernommen.')
                                ->color($product['found'] ? 'success' : 'warning')
                                ->send();
                        } catch (\Throwable $exception) {
                            Notification::make()
                                ->title('Digitec-Daten konnten nicht geladen werden')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->helperText('Link einfügen und das Feld verlassen, um Produktdaten automatisch zu laden.')
                    ->columnSpanFull(),
                CodeEditor::make('specs')
                    ->label('Spezifikationen (JSON)')
                    ->language(Language::Json)
                    ->formatStateUsing(fn (?array $state): ?string => is_null($state)
                        ? null
                        : json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                    ->dehydrateStateUsing(function (?string $state): ?array {
                        if (blank($state)) {
                            return null;
                        }

                        $decoded = json_decode($state, true);

                        return is_array($decoded) ? $decoded : null;
                    })
                    ->json()
                    ->helperText('JSON-Objekt mit den Specs dieser Kategorie, z.B. socket, cores, threads, wattage.')
                    ->columnSpanFull(),
            ]);
    }
}
