<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Actions\EditAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\MessageResource\Pages;
use App\Models\Event;
use App\Models\Message;
use App\Models\MessageStatus;
use App\Models\OrderStatus;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class MessageResource extends Resource
{
    protected static ?string $model = Message::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-envelope';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Select::make('event_id')
                    ->relationship('event', 'name')
                    ->searchable()
                    ->required()
                    ->live(),

                Forms\Components\TextInput::make('subject')->required(),

                Forms\Components\TextInput::make('reply_to')
                    ->label('Reply-To Email (optional)')
                    ->helperText('If set, replies will go to this address instead of the recipient\'s email'),

                Forms\Components\MarkdownEditor::make('body')
                    ->columnSpanFull()
                    ->required()
                    ->helperText('Markdown email body. Recipients will also see any profile/event info fields you select below.'),

                Forms\Components\Select::make('recipient_filter')
                    ->label('Recipient Statuses')
                    ->multiple()
                    ->options(OrderStatus::class)
                    ->helperText('Orders with these statuses will receive the message'),

                Section::make('Personalization')
                    ->description('Select fields to include as a reminder section in the email')
                    ->schema([
                        Forms\Components\CheckboxList::make('include_profile_fields')
                            ->label('Profile Fields')
                            ->options([
                                'name' => 'Name',
                                'email' => 'Email',
                                'kennel' => 'Kennel',
                                'nerd_name' => 'Nerd Name',
                                'shirt_size' => 'Shirt Size',
                                'short_bus' => 'Short Bus',
                                'phone' => 'Phone',
                                'order_status' => 'Registration Status',
                            ]),
                        Forms\Components\CheckboxList::make('include_event_fields')
                            ->label('Event Info Fields')
                            ->options(function (Get $get) {
                                $eventId = $get('event_id');
                                if (! $eventId) {
                                    return [];
                                }
                                $event = Event::find($eventId);
                                if (! $event || ! $event->properties) {
                                    return [];
                                }
                                /** @var array<int, array{name: string, label: string}> $fields */
                                $fields = data_get($event->properties, 'fields', []);

                                return collect($fields)->pluck('label', 'name')->toArray();
                            }),
                    ])
                    ->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('event.name')
                    ->label('Event')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('subject')
                    ->searchable()
                    ->wrap(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (MessageStatus $state) => match ($state) {
                        MessageStatus::Draft => 'gray',
                        MessageStatus::Sending => 'warning',
                        MessageStatus::Sent => 'success',
                        MessageStatus::Failed => 'danger',
                    }),
                Tables\Columns\TextColumn::make('recipients_count')
                    ->label('Recipients')
                    ->counts('recipients'),
                Tables\Columns\TextColumn::make('sent_count')
                    ->label('Sent'),
                Tables\Columns\TextColumn::make('failed_count')
                    ->label('Failed'),
                Tables\Columns\TextColumn::make('last_sent_at')
                    ->dateTime('Y-m-d h:i A', 'America/New_York')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('event_id')
                    ->relationship('event', 'name')
                    ->label('Event'),
                SelectFilter::make('status')
                    ->options(MessageStatus::class),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(100)
            ->paginated([50, 100, 'all']);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMessages::route('/'),
            'create' => Pages\CreateMessage::route('/create'),
            'edit' => Pages\EditMessage::route('/{record}/edit'),
        ];
    }
}
