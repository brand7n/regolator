<?php

namespace App\Support;

use App\Models\Event;
use Illuminate\Support\Carbon;

/**
 * Scores an outside track (a Strava activity, an uploaded GPX) against the
 * event it was probably recorded at. Shared by `app:import-strava` and the
 * admin import page so the two never disagree about what "a match" means.
 */
class EventMatch
{
    /**
     * Imported events hold New York wall-clock time in UTC columns, so the
     * calendar zone is re-attached before comparing to UTC stamps.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(Event $event): array
    {
        $zone = (string) config('services.google.timezone', 'America/New_York');
        $stamp = fn (Carbon $t): string => $t->format('Y-m-d H:i:s');

        return [
            Carbon::parse($stamp($event->starts_at), $zone)->utc(),
            Carbon::parse($stamp($event->ends_at ?? $event->starts_at->copy()->addHours(6)), $zone)->utc(),
        ];
    }

    /**
     * Minutes between the event start and the track start, negative when the
     * track started before the hash.
     */
    public static function delta(Event $event, Carbon $at): int
    {
        return (int) round(self::window($event)[0]->diffInMinutes($at, false));
    }

    /**
     * A matching run number beats everything; "hash", the kennel name, or
     * simply starting inside the event window add to the score. Zero means
     * nothing tied this track to this event, so it needs a human.
     *
     * `$at` is null for a GPX file with no timestamps, which only leaves the
     * title to match on.
     */
    public static function score(Event $event, string $name, ?Carbon $at = null): int
    {
        $name = mb_strtolower($name);
        $score = 0;

        // "NVHHH #1317: HARE NEEDED" -> match the run number in the title.
        if (preg_match_all('/\d{2,5}/', (string) $event->name, $matches)) {
            foreach ($matches[0] as $number) {
                if (str_contains($name, $number)) {
                    $score += 100;
                    break;
                }
            }
        }

        if (str_contains($name, 'hash')) {
            $score += 20;
        }

        $kennel = $event->kennel;

        foreach (array_filter([$kennel?->abbreviation, $kennel?->full_name]) as $term) {
            if (str_contains($name, mb_strtolower($term))) {
                $score += 20;
                break;
            }
        }

        [$start, $end] = self::window($event);

        if ($at !== null && $at->gte($start) && $at->lte($end)) {
            $score += 50;
        }

        return $score;
    }
}
