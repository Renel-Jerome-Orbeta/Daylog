<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/HabitRepository.php';
require_once dirname(__DIR__) . '/src/StreakCalculator.php';

/**
 * Simple assertion helper for CLI tests.
 */
function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/**
 * Strict equality assertion helper for CLI tests.
 */
function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        $expStr = var_export($expected, true);
        $actStr = var_export($actual, true);
        fwrite(STDERR, "FAIL: {$message} (expected {$expStr}, got {$actStr})\n");
        exit(1);
    }
}

$tempDbPath = sys_get_temp_dir() . '/habit_tracker_test_' . uniqid('', true) . '.sqlite';
$tempBackupPath = sys_get_temp_dir() . '/habit_tracker_backup_' . uniqid('', true) . '.sqlite';

try {
    $pdo = getDatabaseConnection($tempDbPath);
    $repo = new HabitRepository($pdo);
    $calc = new StreakCalculator();

    // 1. Create, update, categorize, target-day schedule, reorder, archive, restore, and delete habits.
    $habitId = $repo->createHabit('  Stretch 10 mins  ', '  Morning mobility  ', '  Health  ', [1, 3, 5]);
    $habit = $repo->findHabitById($habitId);
    assertTrue($habit !== null, 'Created habit should exist');
    assertSame('Stretch 10 mins', $habit['name'], 'Habit name should be trimmed');
    assertSame('Morning mobility', $habit['description'], 'Habit description should be trimmed');
    assertSame('Health', $habit['category'], 'Habit category should be trimmed');
    assertSame('1,3,5', $habit['target_days'], 'Target days should normalize to sorted CSV');

    $repo->updateHabit($habitId, 'Stretch 15 mins', 'Post-walk mobility', 'Fitness', '1,2,3,4,5,6,7');
    $updated = $repo->findHabitById($habitId);
    assertSame('Stretch 15 mins', $updated['name'], 'Habit name should update');
    assertSame('Fitness', $updated['category'], 'Habit category should update');
    assertSame('', $updated['target_days'], 'All 7 days selected should normalize to empty string (every day)');

    $studyHabitId = $repo->createHabit('Read PHP docs', 'Daily study', 'Study');
    $uncatHabitId = $repo->createHabit('Drink water', '');

    // Newly added habits appear at the top: Drink water, Read PHP docs, Stretch 15 mins.
    $orderedList = $repo->getActiveHabitsWithStatusForDate('2026-12-10');
    assertSame(['Drink water', 'Read PHP docs', 'Stretch 15 mins'], array_column($orderedList, 'name'), 'New habits should appear newest first');

    // Move 'Stretch 15 mins' up twice to reach the top.
    $repo->moveHabit($habitId, 'up');
    $repo->moveHabit($habitId, 'up');
    $reorderedUp = $repo->getActiveHabitsWithStatusForDate('2026-12-10');
    assertSame(['Stretch 15 mins', 'Drink water', 'Read PHP docs'], array_column($reorderedUp, 'name'), 'Moving habit up twice should put it first');

    // Moving the top habit up again is a safe no-op; moving it down swaps with the second item.
    $repo->moveHabit($habitId, 'up');
    $repo->moveHabit($habitId, 'down');
    $reorderedDown = $repo->getActiveHabitsWithStatusForDate('2026-12-10');
    assertSame(['Drink water', 'Stretch 15 mins', 'Read PHP docs'], array_column($reorderedDown, 'name'), 'Moving habit down should swap with next habit');

    assertSame(['Fitness', 'Study'], $repo->getCategories(), 'Distinct non-empty categories should be returned sorted');
    assertSame(1, count($repo->getActiveHabitsWithStatusForDate('2026-12-10', 'Study')), 'Category filter should return matching habit');
    assertSame(1, count($repo->getActiveHabitsWithStatusForDate('2026-12-10', '__uncategorized__')), 'Uncategorized filter should return habit without category');

    // Search and incomplete-only filtering.
    $repo->toggleCheckIn($studyHabitId, '2026-12-10', 'Completed chapter 4');
    assertSame(['Read PHP docs'], array_column($repo->getActiveHabitsWithStatusForDate('2026-12-10', null, 'PHP'), 'name'), 'Search should match habit name');
    assertSame(['Read PHP docs'], array_column($repo->getActiveHabitsWithStatusForDate('2026-12-10', null, 'chapter 4'), 'name'), 'Search should match check-in note');
    $incompleteRows = $repo->getActiveHabitsWithStatusForDate('2026-12-10', null, null, true);
    assertSame(['Drink water', 'Stretch 15 mins'], array_column($incompleteRows, 'name'), 'Incomplete filter should exclude habits already checked in on date');
    $repo->toggleCheckIn($studyHabitId, '2026-12-10');

    $repo->deleteHabit($studyHabitId);
    $repo->deleteHabit($uncatHabitId);

    $repo->setArchived($habitId, true);
    assertSame(0, count($repo->getActiveHabitsWithStatusForDate('2026-12-09')), 'Archived habit should not be active');
    assertSame(1, count($repo->getArchivedHabits()), 'Archived habit should appear in archive');

    $repo->setArchived($habitId, false);
    assertSame(1, count($repo->getActiveHabitsWithStatusForDate('2026-12-09')), 'Restored habit should be active again');

    // 2. Toggle check-ins with notes, update note, and verify export & backup.
    $checkedIn = $repo->toggleCheckIn($habitId, '2026-12-09', '  Felt great after walk  ');
    assertSame(true, $checkedIn, 'First toggle should mark checked in');
    assertSame(['2026-12-09'], $repo->getCheckInDatesForHabit($habitId), 'Check-in date should be recorded');

    $activeRows = $repo->getActiveHabitsWithStatusForDate('2026-12-09');
    assertSame('Felt great after walk', $activeRows[0]['check_in_note'], 'Check-in note should be saved and trimmed');

    $repo->saveCheckInNote($habitId, '2026-12-09', 'Updated note: 20 mins');
    $updatedRows = $repo->getActiveHabitsWithStatusForDate('2026-12-09');
    assertSame('Updated note: 20 mins', $updatedRows[0]['check_in_note'], 'Check-in note should update in place');

    $logs = $repo->getCheckInLogsForHabit($habitId, 5);
    assertSame(1, count($logs), 'Should return 1 check-in log entry');
    assertSame('2026-12-09', $logs[0]['check_in_date'], 'Log entry date should match');
    assertSame('Updated note: 20 mins', $logs[0]['note'], 'Log entry note should match');

    $exportData = $repo->getFullExportData();
    assertSame(1, count($exportData), 'Export data should include 1 habit');
    assertSame('Stretch 15 mins', $exportData[0]['name'], 'Export habit name should match');
    assertSame(1, count($exportData[0]['check_ins']), 'Export habit should include 1 check-in');
    assertSame('Updated note: 20 mins', $exportData[0]['check_ins'][0]['note'], 'Export check-in note should match');

    $repo->createDatabaseBackup($tempBackupPath);
    assertTrue(file_exists($tempBackupPath) && filesize($tempBackupPath) > 0, 'Database backup file should be created');
    $backupPdo = getDatabaseConnection($tempBackupPath);
    $backupRepo = new HabitRepository($backupPdo);
    assertSame(1, count($backupRepo->getFullExportData()), 'Backup database should contain exported habit');
    $backupPdo = null;

    $unchecked = $repo->toggleCheckIn($habitId, '2026-12-09');
    assertSame(false, $unchecked, 'Second toggle should remove check-in');
    assertSame([], $repo->getCheckInDatesForHabit($habitId), 'Check-in date should be removed');

    $repo->toggleCheckIn($habitId, '2026-12-09', 'Logged before delete');
    $repo->deleteHabit($habitId);
    assertTrue($repo->findHabitById($habitId) === null, 'Deleted habit should no longer exist');

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM check_ins WHERE habit_id = :id');
    $countStmt->execute([':id' => $habitId]);
    assertSame(0, (int) $countStmt->fetchColumn(), 'Deleting habit should cascade to check_ins');

    // 3. Streak & completion math across year boundary (daily target).
    // 7-day window ending 2026-01-03 spans 2025-12-28 through 2026-01-03 (5 checked days; 2025-12-27 is 8 days back).
    $refDate = new DateTimeImmutable('2026-01-03');
    $dates = ['2026-01-03', '2026-01-02', '2026-01-01', '2025-12-31', '2025-12-28', '2025-12-27'];
    assertSame(4, $calc->currentStreak($dates, $refDate), 'Current streak should cross 2025->2026 boundary');
    assertSame(4, $calc->bestStreak($dates), 'Best streak should be 4 days');
    assertSame(71, $calc->completionRate($dates, $refDate, 7), '5 of 7 days in window should round to 71%');

    // 4. Target-day streak & completion rate (e.g., Mon/Wed/Fri = 1, 3, 5).
    // 2026-12-11 is Friday (5), 2026-12-09 is Wednesday (3), 2026-12-07 is Monday (1).
    $mwfSet = $calc->parseTargetDaySet('1,3,5');
    $mwfRef = new DateTimeImmutable('2026-12-12'); // Saturday (6): most recent target day is Fri 2026-12-11.
    $mwfDates = ['2026-12-11', '2026-12-09', '2026-12-07'];
    assertSame(3, $calc->currentStreak($mwfDates, $mwfRef, $mwfSet), 'Mon/Wed/Fri streak should skip Tue/Thu/Sat');
    assertSame(100, $calc->completionRate($mwfDates, $mwfRef, 7, $mwfSet), 'All 3 scheduled target days in 7-day window completed = 100%');

    // Yesterday-only streak still counts as active until missed.
    $yesterdayOnly = ['2026-12-08', '2026-12-07'];
    assertSame(2, $calc->currentStreak($yesterdayOnly, new DateTimeImmutable('2026-12-09')), '2-day streak ending yesterday should remain active');

    echo "All Day 8 CLI tests passed.\n";
} finally {
    if (file_exists($tempDbPath)) {
        @unlink($tempDbPath);
    }
    if (file_exists($tempBackupPath)) {
        @unlink($tempBackupPath);
    }
}