<?php

namespace App\Filament\Resources\Bookings\Tables;

use App\Enums\BookingStatus;
use App\Enums\CourseStatus;
use App\Mail\BookingUpdateMail;
use App\Models\Booking;
use App\Models\CourseUser;
use App\Services\BookingScheduleService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

class BookingsTable

{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('course.name')
                    ->label('Course Name')
                    ->getStateUsing(fn ($record) => $record->booking_mode === 'misc'
                        ? $record->title
                        : $record->course?->name
                    )
                    ->searchable(['title'])
                    ->sortable(),

                TextColumn::make('customer.company_name')
                    ->label('Company Name')
                    ->getStateUsing(fn ($record) => $record->customer?->company_name ?: $record->customer?->full_name)
                    ->searchable([ 'company_name', 'first_name', 'last_name' ])
                    ->sortable(),

                TextColumn::make('instructor.full_name')
                    ->label('Instructor')
                    ->searchable([ 'first_name', 'last_name' ])
                    ->sortable(),

                TextColumn::make('start')
                    ->label('Start')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),


                TextColumn::make('location')
                    ->label('Location')
                    ->getStateUsing(fn($record) => $record->location_lkst_yard
                        ? 'LKST Yard'
                        : $record->training_location
                    )
                    ->searchable([
                        'training_location_line1',
                        'training_location_city',
                        'training_location_postcode',
                    ])
                    ->wrap(),

                TextColumn::make('site_contact_name')
                    ->label('Site Contact')
                    ->getStateUsing(fn($record) => trim(($record->site_contact_name ?? '') . ' ' . ($record->site_contact_number ? '(' . $record->site_contact_number . ')' : '')))
                    ->url(fn($record) => $record->site_contact_number
                        ? 'tel:' . $record->site_contact_number
                        : null,
                        shouldOpenInNewTab: true,
                    )
                    ->searchable([ 'site_contact_name', 'site_contact_number' ])
                    ->wrap(),
                TextColumn::make('delegates_count')
                    ->label('Delegates')
                    ->counts('delegates')
                    ->formatStateUsing(fn($state, $record) => $state . ' / ' . ($record->max_delegates ?? '∞'))
                    ->sortable(),

                TextColumn::make('cards_required_count')
                    ->label('Cards Required')
                    ->getStateUsing(fn($record) => $record->delegates()->wherePivot('requires_card', true)->count())
                    ->badge()
                    ->color(fn($state) => $state > 0 ? 'warning' : 'gray'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(BookingStatus::class)
                    ->multiple(),

                SelectFilter::make('booking_mode')
                    ->label('Mode')
                    ->options([
                        'course' => 'Course Booking',
                        'misc' => 'Miscellaneous',
                    ]),
            ])
            ->recordActions([
                Action::make('complete')
                    ->iconButton()
                    ->modalHeading('Complete Booking')
                    ->modalDescription('Select the completion date, enter the reference number and mark each delegate as PASS or FAIL.')
                    ->modalWidth('2xl')
                    ->label('Complete Booking')
                    ->icon('heroicon-o-check-circle')
                    ->visible(fn($record) => $record->status === BookingStatus::Confirmed)
                    ->fillForm(fn(Booking $record) => [
                        'date_completed' => ($record->end ?? $record->start)?->toDateString(),
                        'ref_number' => $record->ref_number,
                        'delegates' => $record->delegates
                            ->sortBy('first_name')
                            ->map(fn($delegate) => [
                                'user_id' => $delegate->id,
                                'name' => $delegate->full_name,
                                'result' => null,
                            ])
                            ->values()
                            ->all(),
                    ])
                    ->schema([
                        DatePicker::make('date_completed')
                            ->label('Date Completed')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->displayFormat('d/m/Y')
                            ->minDate(fn(Booking $record) => $record->start?->copy()->startOfDay())
                            ->required(),

                        TextInput::make('ref_number')
                            ->label('Ref Number')
                            ->required()
                            ->maxLength(255),

                        Repeater::make('delegates')
                            ->label('Delegates')
                            ->schema([
                                Hidden::make('user_id'),
                                TextInput::make('name')
                                    ->label('Delegate')
                                    ->disabled()
                                    ->dehydrated(false),
                                ToggleButtons::make('result')
                                    ->label('Result')
                                    ->options([ 'pass' => 'PASS', 'fail' => 'FAIL' ])
                                    ->colors([ 'pass' => 'success', 'fail' => 'danger' ])
                                    ->icons([ 'pass' => 'heroicon-o-check-circle', 'fail' => 'heroicon-o-x-circle' ])
                                    ->inline()
                                    ->required(),
                            ])
                            ->columns(2)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->visible(fn(Booking $record) => $record->booking_mode !== 'misc'
                                && $record->course_id
                                && $record->delegates()->exists()
                            ),
                    ])
                    ->action(function (Booking $record, array $data): void {
                        $record->update([
                            'status' => BookingStatus::Completed,
                            'ref_number' => $data['ref_number'],
                        ]);

                        if ($record->booking_mode === 'misc' || !$record->course_id) {
                            return;
                        }

                        $dateCompleted = Carbon::parse($data['date_completed'])->toDateString();
                        $noteDate = Carbon::parse($dateCompleted)->format('d/m/Y');
                        $delegateIds = $record->delegates()->pluck('users.id')->map(fn($id) => (int) $id)->all();

                        DB::transaction(function () use ($record, $data, $dateCompleted, $noteDate, $delegateIds) {
                            foreach ($data['delegates'] ?? [] as $row) {
                                $userId = (int) ($row['user_id'] ?? 0);
                                $result = $row['result'] ?? null;

                                if (!in_array($userId, $delegateIds, true) || !in_array($result, [ 'pass', 'fail' ], true)) {
                                    continue;
                                }

                                $existing = CourseUser::query()
                                    ->where('course_id', $record->course_id)
                                    ->where('user_id', $userId)
                                    ->first();

                                $note = 'Booking ref ' . $data['ref_number'] . ': ' . strtoupper($result) . ' on ' . $noteDate;
                                $notes = trim(($existing?->notes ? $existing->notes . "\n" : '') . $note);

                                // A failed attempt must not overwrite an existing passed qualification:
                                // keep its dates/certificate and only log the attempt in the notes.
                                if ($result === 'fail' && $existing && $existing->result !== 'fail') {
                                    $existing->update([ 'notes' => $notes ]);
                                    continue;
                                }

                                CourseUser::updateOrCreate(
                                    [ 'course_id' => $record->course_id, 'user_id' => $userId ],
                                    [ 'date_completed' => $dateCompleted, 'result' => $result, 'notes' => $notes ],
                                );
                            }
                        });

                        Notification::make()
                            ->title('Booking completed')
                            ->body('Delegate results were saved to their courses.')
                            ->success()
                            ->send();
                    }),
                Action::make('resend')
                    ->iconButton()
                    ->label('Resend Booking Form')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->modalHeading('Resend Booking Form')
                    ->modalDescription('This will reset the form link expiry, set the booking back to Pending and email the customer a fresh link. The end date is recalculated automatically from the new start.')
                    ->visible(fn($record) => $record->booking_mode !== 'misc'
                        && $record->customer
                        && in_array($record->status, [BookingStatus::Expired, BookingStatus::Pending], true)
                    )
                    ->fillForm(fn($record) => [
                        'start' => $record->start,
                    ])
                    ->schema([
                        DateTimePicker::make('start')
                            ->label('Start')
                            ->required()
                            ->native(false)
                            ->displayFormat('d/m/Y H:i')
                            ->seconds(false),
                    ])
                    ->action(function ($record, array $data): void {
                        $service = app(BookingScheduleService::class);

                        $start = $service->normalizeStart($data['start']);
                        $end = $service->calculateEnd($start, (int) $record->course_duration);

                        $expiresAt = $service->addBusinessHours(Carbon::now(), 48);

                        $update = [
                            'status' => BookingStatus::Pending,
                            'start' => $start,
                            'form_expires_at' => $expiresAt,
                            'reminder_sent_at' => null,
                        ];

                        if ($end) {
                            $update['end'] = $end;
                        }

                        $record->update($update);

                        $url = URL::signedRoute('public.booking.form', [
                            'booking' => $record->id,
                        ]);

                        $record->loadMissing('customer.emailRecipients');
                        $additionalEmails = $record->customer->emailRecipients->pluck('email')->all();

                        Mail::to($record->customer->email)
                            ->cc($additionalEmails)
                            ->send(new BookingUpdateMail($url, $record));

                        Notification::make()
                            ->title('Booking form resent')
                            ->success()
                            ->send();
                    }),
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton(),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
