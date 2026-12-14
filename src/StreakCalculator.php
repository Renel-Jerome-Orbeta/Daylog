<?php

declare(strict_types=1);

/**
 * Calculates current streak, best streak, rolling completion rates, and 7-day windows
 * from YYYY-MM-DD dates, respecting optional ISO weekday target days (1=Mon .. 7=Sun).
 */
final class StreakCalculator
{
    /**
     * Parses target days CSV (or empty/null for every day) into a map keyed by ISO weekday (1..7).
     *
     * @return array<int, bool>
     */
    public function parseTargetDaySet(string|array|null $targetDays): array
    {
        if ($targetDays === null || $targetDays === '') {
            return [];
        }

        $items = is_array($targetDays) ? $targetDays : explode(',', $targetDays);
        $set = [];

        foreach ($items as $item) {
            $dayNum = (int) trim((string) $item);
            if ($dayNum >= 1 && $dayNum <= 7) {
                $set[$dayNum] = true;
            }
        }

        return count($set) === 7 ? [] : $set;
    }

    /**
     * Returns whether a given date is a target day for the habit (true when every day is targeted).
     *
     * @param array<int, bool> $targetDaySet
     */
    public function isTargetDay(DateTimeImmutable $date, array $targetDaySet = []): bool
    {
        if ($targetDaySet === []) {
            return true;
        }

        $isoWeekday = (int) $date->format('N');
        return isset($targetDaySet[$isoWeekday]);
    }

    /**
     * Calculates the consecutive scheduled-day streak ending on or before $referenceDate.
     * Off-days for habits with specific target days are skipped without breaking a streak.
     *
     * @param array<int, string> $checkInDates
     * @param array<int, bool> $targetDaySet
     */
    public function currentStreak(
        array $checkInDates,
        DateTimeImmutable $referenceDate,
        array $targetDaySet = []
    ): int {
        $dateSet = $this->toUniqueDateSet($checkInDates);
        if ($dateSet === []) {
            return 0;
        }

        $cursor = $referenceDate;
        if ($targetDaySet !== []) {
            // Find the most recent scheduled target day on or before $referenceDate.
            $steps = 0;
            while (!$this->isTargetDay($cursor, $targetDaySet) && $steps < 7) {
                $cursor = $cursor->modify('-1 day');
                $steps++;
            }
            if (!$this->isTargetDay($cursor, $targetDaySet)) {
                return 0;
            }
        }

        $cursorIso = $cursor->format('Y-m-d');
        $prevScheduled = $this->previousScheduledDate($cursor, $targetDaySet);
        $prevScheduledIso = $prevScheduled->format('Y-m-d');

        if (isset($dateSet[$cursorIso])) {
            $activeCursor = $cursor;
        } elseif (isset($dateSet[$prevScheduledIso])) {
            $activeCursor = $prevScheduled;
        } else {
            return 0;
        }

        $streak = 0;
        while (isset($dateSet[$activeCursor->format('Y-m-d')])) {
            $streak++;
            $activeCursor = $this->previousScheduledDate($activeCursor, $targetDaySet);
        }

        return $streak;
    }

    /**
     * Calculates the longest consecutive scheduled-day streak across all recorded check-in dates.
     *
     * @param array<int, string> $checkInDates
     * @param array<int, bool> $targetDaySet
     */
    public function bestStreak(array $checkInDates, array $targetDaySet = []): int
    {
        $dateSet = $this->toUniqueDateSet($checkInDates);
        if ($dateSet === []) {
            return 0;
        }

        $sortedDates = array_keys($dateSet);
        sort($sortedDates);

        $best = 1;
        $run = 1;

        for ($i = 1, $count = count($sortedDates); $i < $count; $i++) {
            $prev = DateTimeImmutable::createFromFormat('Y-m-d', $sortedDates[$i - 1]);
            $curr = DateTimeImmutable::createFromFormat('Y-m-d', $sortedDates[$i]);

            if ($prev === false || $curr === false) {
                continue;
            }

            $expectedNext = $this->nextScheduledDate($prev, $targetDaySet)->format('Y-m-d');
            if ($expectedNext === $curr->format('Y-m-d')) {
                $run++;
                if ($run > $best) {
                    $best = $run;
                }
            } else {
                $run = 1;
            }
        }

        return $best;
    }

    /**
     * Calculates percentage (0-100) of scheduled days checked in over a trailing window of $days ending on $referenceDate.
     *
     * @param array<int, string> $checkInDates
     * @param array<int, bool> $targetDaySet
     */
    public function completionRate(
        array $checkInDates,
        DateTimeImmutable $referenceDate,
        int $days,
        array $targetDaySet = []
    ): int {
        if ($days <= 0) {
            throw new InvalidArgumentException('Window size in days must be greater than zero.');
        }

        $dateSet = $this->toUniqueDateSet($checkInDates);
        $scheduledDays = 0;
        $completedDays = 0;

        for ($offset = 0; $offset < $days; $offset++) {
            $day = $referenceDate->modify("-{$offset} days");
            if (!$this->isTargetDay($day, $targetDaySet)) {
                continue;
            }
            $scheduledDays++;
            if (isset($dateSet[$day->format('Y-m-d')])) {
                $completedDays++;
            }
        }

        if ($scheduledDays === 0) {
            return 0;
        }

        return (int) round(($completedDays / $scheduledDays) * 100);
    }

    /**
     * Returns daily status items for a trailing window ending on $referenceDate (oldest to newest).
     *
     * @param array<int, string> $checkInDates
     * @param array<int, bool> $targetDaySet
     * @return array<int, array{date: string, label: string, checked: bool, is_target: bool}>
     */
    public function recentWindow(
        array $checkInDates,
        DateTimeImmutable $referenceDate,
        int $days,
        array $targetDaySet = []
    ): array {
        if ($days <= 0) {
            throw new InvalidArgumentException('Window size in days must be greater than zero.');
        }

        $dateSet = $this->toUniqueDateSet($checkInDates);
        $items = [];

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $day = $referenceDate->modify("-{$offset} days");
            $iso = $day->format('Y-m-d');
            $items[] = [
                'date' => $iso,
                'label' => $day->format('D'),
                'checked' => isset($dateSet[$iso]),
                'is_target' => $this->isTargetDay($day, $targetDaySet),
            ];
        }

        return $items;
    }

    /**
     * Finds the previous scheduled target day strictly before $date (or previous calendar day when every day is targeted).
     *
     * @param array<int, bool> $targetDaySet
     */
    private function previousScheduledDate(DateTimeImmutable $date, array $targetDaySet): DateTimeImmutable
    {
        $cursor = $date->modify('-1 day');
        if ($targetDaySet === []) {
            return $cursor;
        }

        $steps = 0;
        while (!$this->isTargetDay($cursor, $targetDaySet) && $steps < 7) {
            $cursor = $cursor->modify('-1 day');
            $steps++;
        }

        return $cursor;
    }

    /**
     * Finds the next scheduled target day strictly after $date (or next calendar day when every day is targeted).
     *
     * @param array<int, bool> $targetDaySet
     */
    private function nextScheduledDate(DateTimeImmutable $date, array $targetDaySet): DateTimeImmutable
    {
        $cursor = $date->modify('+1 day');
        if ($targetDaySet === []) {
            return $cursor;
        }

        $steps = 0;
        while (!$this->isTargetDay($cursor, $targetDaySet) && $steps < 7) {
            $cursor = $cursor->modify('+1 day');
            $steps++;
        }

        return $cursor;
    }

    /**
     * Normalizes valid YYYY-MM-DD strings into a set keyed by date string.
     *
     * @param array<int, string> $dates
     * @return array<string, bool>
     */
    private function toUniqueDateSet(array $dates): array
    {
        $set = [];
        foreach ($dates as $date) {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $date);
            if ($parsed !== false && $parsed->format('Y-m-d') === $date) {
                $set[$date] = true;
            }
        }

        return $set;
    }
}