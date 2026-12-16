<?php

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\CourseUser;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * One-off: records the course of every already completed booking in each
 * delegate's "Manage Courses" table (course_user), as PASS.
 * Existing records are only updated when the booking is newer than the
 * recorded date_completed; certificates are never touched.
 */
class BackfillDelegateCourses extends Command
{
    protected $signature = 'bookings:backfill-delegate-courses {--dry-run : Only show what would be written}';

    protected $description = 'Record the course of all completed bookings in each delegate\'s courses (as PASS)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $rows = [];

        Booking::query()
            ->where('status', BookingStatus::Completed)
            ->where(fn($q) => $q->whereNull('booking_mode')->orWhere('booking_mode', '!=', 'misc'))
            ->whereNotNull('course_id')
            ->with([ 'delegates', 'course' ])
            ->orderBy('start')
            ->each(function (Booking $booking) use ($dryRun, &$created, &$updated, &$skipped, &$rows): void {
                $date = $booking->end ?? $booking->start;
                if (!$date) {
                    return;
                }

                $dateCompleted = $date->toDateString();
                $note = 'Booking ref ' . ($booking->ref_number ?: '#' . $booking->id) . ': PASS on ' . $date->format('d/m/Y') . ' (imported)';

                foreach ($booking->delegates as $delegate) {
                    $existing = CourseUser::query()
                        ->where('course_id', $booking->course_id)
                        ->where('user_id', $delegate->id)
                        ->first();

                    if ($existing && $existing->date_completed
                        && Carbon::parse($existing->date_completed)->gte($date->copy()->startOfDay())) {
                        $skipped++;
                        continue;
                    }

                    $rows[] = [
                        $existing ? 'update' : 'create',
                        $delegate->full_name,
                        $booking->course?->name,
                        $date->format('d/m/Y'),
                    ];

                    if ($dryRun) {
                        $existing ? $updated++ : $created++;
                        continue;
                    }

                    $notes = trim(($existing?->notes ? $existing->notes . "\n" : '') . $note);

                    CourseUser::updateOrCreate(
                        [ 'course_id' => $booking->course_id, 'user_id' => $delegate->id ],
                        [ 'date_completed' => $dateCompleted, 'result' => 'pass', 'notes' => $notes ],
                    );

                    $existing ? $updated++ : $created++;
                }
            });

        if ($rows) {
            $this->table([ 'Action', 'Delegate', 'Course', 'Date Completed' ], $rows);
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Created: {$created}, updated: {$updated}, skipped (already up to date): {$skipped}");

        return self::SUCCESS;
    }
}
