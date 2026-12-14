<?php

declare(strict_types=1);

session_start();

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/HabitRepository.php';
require_once dirname(__DIR__) . '/src/StreakCalculator.php';

final class AppStateConfig
{
    public function __construct(
        public readonly string $defaultTheme = 'light',
        public readonly int $recentLogLimit = 5,
    ) {
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function resolveSelectedDate(?string $rawDate, DateTimeImmutable $defaultDate): DateTimeImmutable
{
    if ($rawDate === null || $rawDate === '') {
        return $defaultDate;
    }

    $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $rawDate);
    if ($parsed === false || $parsed->format('Y-m-d') !== $rawDate) {
        return $defaultDate;
    }

    return $parsed;
}

function resolveCategoryFilter(?string $rawCategory): string
{
    if ($rawCategory === null) {
        return 'all';
    }

    $trimmed = trim($rawCategory);
    if ($trimmed === '' || $trimmed === 'all') {
        return 'all';
    }

    if ($trimmed === '__uncategorized__') {
        return '__uncategorized__';
    }

    return mb_substr($trimmed, 0, 50);
}

function resolveSearchQuery(?string $rawSearch): string
{
    if ($rawSearch === null) {
        return '';
    }

    return mb_substr(trim($rawSearch), 0, 100);
}

function resolveIncompleteOnly(mixed $rawValue): bool
{
    if (is_bool($rawValue)) {
        return $rawValue;
    }

    if (!is_scalar($rawValue)) {
        return false;
    }

    $str = strtolower(trim((string) $rawValue));
    return $str === '1' || $str === 'true' || $str === 'on';
}

function buildAppUrl(
    string $todayIso,
    string $dateIso,
    string $categoryFilter,
    int $editId = 0,
    string $searchQuery = '',
    bool $incompleteOnly = false
): string {
    $queryParams = [];
    if ($dateIso !== $todayIso) {
        $queryParams['date'] = $dateIso;
    }
    if ($categoryFilter !== 'all') {
        $queryParams['category'] = $categoryFilter;
    }
    if ($searchQuery !== '') {
        $queryParams['q'] = $searchQuery;
    }
    if ($incompleteOnly) {
        $queryParams['incomplete'] = '1';
    }
    if ($editId > 0) {
        $queryParams['edit'] = (string) $editId;
    }

    return '/' . ($queryParams !== [] ? '?' . http_build_query($queryParams) : '');
}

/**
 * @return array<int, string>
 */
function getWeekdayLabels(): array
{
    return [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];
}

function formatTargetSchedule(string $targetDaysCsv, StreakCalculator $calculator): string
{
    $set = $calculator->parseTargetDaySet($targetDaysCsv);
    if ($set === []) {
        return 'Every day';
    }

    if ($set === [1 => true, 2 => true, 3 => true, 4 => true, 5 => true]) {
        return 'Weekdays';
    }

    if ($set === [6 => true, 7 => true]) {
        return 'Weekends';
    }

    $labels = getWeekdayLabels();
    $parts = [];
    foreach ($labels as $dayNum => $shortLabel) {
        if (isset($set[$dayNum])) {
            $parts[] = $shortLabel;
        }
    }

    return implode(', ', $parts);
}

function getCsrfToken(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token']) || $_SESSION['csrf_token'] === '') {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? null;
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($token) || $token === '') {
        return false;
    }

    return hash_equals($sessionToken, $token);
}

function getThemeMode(string $defaultTheme = 'light'): string
{
    $theme = $_SESSION['theme'] ?? $defaultTheme;
    return $theme === 'dark' ? 'dark' : 'light';
}

function toggleThemeMode(): string
{
    $next = getThemeMode() === 'dark' ? 'light' : 'dark';
    $_SESSION['theme'] = $next;
    return $next;
}

function streamCsvExport(HabitRepository $repository, StreakCalculator $calculator, string $todayIso): never
{
    $habits = $repository->getFullExportData();
    $filename = "habits_export_{$todayIso}.csv";

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        throw new RuntimeException('Unable to open output stream for CSV export.');
    }

    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'habit_id',
        'habit_name',
        'description',
        'category',
        'schedule',
        'status',
        'habit_created_at',
        'check_in_date',
        'check_in_note',
        'check_in_created_at',
    ]);

    foreach ($habits as $habit) {
        $schedule = formatTargetSchedule((string) $habit['target_days'], $calculator);
        $status = $habit['is_archived'] ? 'archived' : 'active';
        $checkIns = (array) $habit['check_ins'];

        if ($checkIns === []) {
            fputcsv($out, [
                $habit['id'],
                $habit['name'],
                $habit['description'],
                $habit['category'],
                $schedule,
                $status,
                $habit['created_at'],
                '',
                '',
                '',
            ]);
            continue;
        }

        foreach ($checkIns as $checkIn) {
            fputcsv($out, [
                $habit['id'],
                $habit['name'],
                $habit['description'],
                $habit['category'],
                $schedule,
                $status,
                $habit['created_at'],
                $checkIn['check_in_date'],
                $checkIn['note'],
                $checkIn['created_at'],
            ]);
        }
    }

    fclose($out);
    exit;
}

function streamJsonExport(HabitRepository $repository, StreakCalculator $calculator, string $todayIso): never
{
    $habits = $repository->getFullExportData();
    foreach ($habits as &$habit) {
        $habit['schedule_label'] = formatTargetSchedule((string) $habit['target_days'], $calculator);
    }
    unset($habit);

    $payload = [
        'exported_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
        'habit_count' => count($habits),
        'habits' => $habits,
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Unable to encode JSON export.');
    }

    $filename = "habits_export_{$todayIso}.json";
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    echo $json . "\n";
    exit;
}

$appConfig = new AppStateConfig();
$csrfToken = getCsrfToken();
$themeMode = getThemeMode($appConfig->defaultTheme);
$weekdayLabels = getWeekdayLabels();
$today = new DateTimeImmutable('today');
$todayIso = $today->format('Y-m-d');

$selectedDate = resolveSelectedDate(
    isset($_GET['date']) ? (string) $_GET['date'] : null,
    $today
);
$selectedIso = $selectedDate->format('Y-m-d');
$selectedLabel = $selectedDate->format('l, M j, Y');
$prevIso = $selectedDate->modify('-1 day')->format('Y-m-d');
$nextIso = $selectedDate->modify('+1 day')->format('Y-m-d');

$categoryFilter = resolveCategoryFilter(
    isset($_GET['category']) ? (string) $_GET['category'] : null
);
$searchQuery = resolveSearchQuery(
    isset($_GET['q']) ? (string) $_GET['q'] : null
);
$incompleteOnly = resolveIncompleteOnly($_GET['incomplete'] ?? null);
$hasActiveFilter = $categoryFilter !== 'all' || $searchQuery !== '' || $incompleteOnly;

$dbPath = dirname(__DIR__) . '/data/habits.sqlite';
$backupDir = dirname(__DIR__) . '/data/backups';
$fatalError = null;
$repository = null;
$calculator = new StreakCalculator();

try {
    $pdo = getDatabaseConnection($dbPath);
    $repository = new HabitRepository($pdo);
} catch (Throwable $e) {
    error_log('Database initialization error: ' . $e->getMessage());
    $fatalError = 'Unable to connect to the local habit database. Check file permissions on the data folder.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'create_habit');
    $postDate = resolveSelectedDate(
        isset($_POST['date']) ? (string) $_POST['date'] : null,
        $selectedDate
    );
    $postDateIso = $postDate->format('Y-m-d');
    $postCategory = resolveCategoryFilter(
        isset($_POST['category']) ? (string) $_POST['category'] : $categoryFilter
    );
    $postSearch = resolveSearchQuery(
        isset($_POST['q']) ? (string) $_POST['q'] : $searchQuery
    );
    $postIncompleteOnly = isset($_POST['incomplete'])
        ? resolveIncompleteOnly($_POST['incomplete'])
        : $incompleteOnly;
    $redirectId = (int) (filter_var($_POST['redirect_edit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);

    try {
        if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
            throw new InvalidArgumentException('Invalid or expired form token. Please try again.');
        }

        if ($action === 'toggle_theme') {
            $newTheme = toggleThemeMode();
            $_SESSION['flash_success'] = $newTheme === 'dark'
                ? 'Dark mode enabled.'
                : 'Light mode enabled.';
        } elseif ($repository === null) {
            throw new RuntimeException('Database connection is unavailable.');
        } elseif ($action === 'export_csv') {
            streamCsvExport($repository, $calculator, $todayIso);
        } elseif ($action === 'export_json') {
            streamJsonExport($repository, $calculator, $todayIso);
        } elseif ($action === 'backup_db') {
            $timestamp = (new DateTimeImmutable('now'))->format('Y-m-d_His');
            $backupFilename = "habits_backup_{$timestamp}.sqlite";
            $backupPath = $backupDir . '/' . $backupFilename;
            $repository->createDatabaseBackup($backupPath);

            if (isset($_POST['download_backup']) && (string) $_POST['download_backup'] === '1') {
                header('Content-Type: application/x-sqlite3');
                header('Content-Disposition: attachment; filename="' . $backupFilename . '"');
                header('Content-Length: ' . (string) filesize($backupPath));
                header('Cache-Control: no-store, no-cache, must-revalidate');
                readfile($backupPath);
                exit;
            }

            $_SESSION['flash_success'] = "Database backup created: data/backups/{$backupFilename}";
        } elseif ($action === 'create_habit') {
            $habitName = (string) ($_POST['name'] ?? '');
            $habitDescription = (string) ($_POST['description'] ?? '');
            $habitCategory = (string) ($_POST['habit_category'] ?? '');
            $rawTargetDays = isset($_POST['target_days']) && is_array($_POST['target_days'])
                ? $_POST['target_days']
                : [];
            $repository->createHabit($habitName, $habitDescription, $habitCategory, $rawTargetDays);
            $_SESSION['flash_success'] = 'Habit added.';
        } elseif ($action === 'update_habit') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $habitName = (string) ($_POST['name'] ?? '');
            $habitDescription = (string) ($_POST['description'] ?? '');
            $habitCategory = (string) ($_POST['habit_category'] ?? '');
            $rawTargetDays = isset($_POST['target_days']) && is_array($_POST['target_days'])
                ? $_POST['target_days']
                : [];
            $repository->updateHabit($habitId, $habitName, $habitDescription, $habitCategory, $rawTargetDays);
            $_SESSION['flash_success'] = 'Habit updated.';
        } elseif ($action === 'move_habit') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $direction = (string) ($_POST['direction'] ?? '');
            $repository->moveHabit($habitId, $direction, $postCategory);
            $_SESSION['flash_success'] = $direction === 'up'
                ? 'Habit moved up.'
                : 'Habit moved down.';
        } elseif ($action === 'archive_habit') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $repository->setArchived($habitId, true);
            $_SESSION['flash_success'] = 'Habit archived.';
        } elseif ($action === 'restore_habit') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $repository->setArchived($habitId, false);
            $_SESSION['flash_success'] = 'Habit restored to active list.';
        } elseif ($action === 'delete_habit') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $repository->deleteHabit($habitId);
            $_SESSION['flash_success'] = 'Habit deleted.';
        } elseif ($action === 'toggle_checkin') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $checkinNote = (string) ($_POST['checkin_note'] ?? '');
            $checkedIn = $repository->toggleCheckIn($habitId, $postDateIso, $checkinNote);
            $_SESSION['flash_success'] = $checkedIn
                ? "Marked completed for {$postDateIso}."
                : "Removed check-in for {$postDateIso}.";
        } elseif ($action === 'save_checkin_note') {
            $habitId = (int) (filter_var($_POST['habit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0);
            $checkinNote = (string) ($_POST['checkin_note'] ?? '');
            $repository->saveCheckInNote($habitId, $postDateIso, $checkinNote);
            $_SESSION['flash_success'] = "Saved check-in note for {$postDateIso}.";
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    } catch (InvalidArgumentException $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Habit action error: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'A database error occurred while saving your changes.';
    }

    $location = buildAppUrl($todayIso, $postDateIso, $postCategory, $redirectId, $postSearch, $postIncompleteOnly);
    header('Location: ' . $location, true, 303);
    exit;
}

$errorMessage = $_SESSION['flash_error'] ?? null;
$successMessage = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$habitToEdit = null;
$editTargetDaySet = [];
$categories = [];
$habits = [];
$archivedHabits = [];
$completedCount = 0;

if ($repository !== null) {
    try {
        $editId = (int) (filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0);
        $habitToEdit = $editId > 0 ? $repository->findHabitById($editId) : null;
        if ($habitToEdit !== null) {
            $editTargetDaySet = $calculator->parseTargetDaySet((string) ($habitToEdit['target_days'] ?? ''));
        }

        $categories = $repository->getCategories();
        $rawHabits = $repository->getActiveHabitsWithStatusForDate(
            $selectedIso,
            $categoryFilter !== 'all' ? $categoryFilter : null,
            $searchQuery !== '' ? $searchQuery : null,
            $incompleteOnly
        );

        foreach ($rawHabits as $habit) {
            $habitId = (int) $habit['id'];
            $isCheckedIn = (int) $habit['is_checked_in'] === 1;
            if ($isCheckedIn) {
                $completedCount++;
            }

            $targetDaySet = $calculator->parseTargetDaySet((string) ($habit['target_days'] ?? ''));
            $dates = $repository->getCheckInDatesForHabit($habitId);
            $habit['is_checked_in_bool'] = $isCheckedIn;
            $habit['check_in_note_str'] = (string) ($habit['check_in_note'] ?? '');
            $habit['recent_logs'] = $repository->getCheckInLogsForHabit($habitId, $appConfig->recentLogLimit);
            $habit['is_target_today'] = $calculator->isTargetDay($selectedDate, $targetDaySet);
            $habit['schedule_label'] = formatTargetSchedule((string) ($habit['target_days'] ?? ''), $calculator);
            $habit['current_streak'] = $calculator->currentStreak($dates, $selectedDate, $targetDaySet);
            $habit['best_streak'] = $calculator->bestStreak($dates, $targetDaySet);
            $habit['rate_7d'] = $calculator->completionRate($dates, $selectedDate, 7, $targetDaySet);
            $habit['recent_7d'] = $calculator->recentWindow($dates, $selectedDate, 7, $targetDaySet);
            $habits[] = $habit;
        }

        $archivedHabits = $repository->getArchivedHabits();
    } catch (Throwable $e) {
        error_log('Habit load error: ' . $e->getMessage());
        $fatalError = 'Unable to read habit records from the database.';
    }
}

$habitCount = count($habits);
$rawPercent = $habitCount > 0 ? (int) round(($completedCount / $habitCount) * 100) : 0;
$completionPercent = (int) clamp($rawPercent, min: 0, max: 100);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= h($themeMode) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daylog</title>
    <style>
        :root {
            --bg: #f4f6f9;
            --surface: #ffffff;
            --surface-subtle: #f9fafb;
            --text: #111827;
            --text-secondary: #4b5563;
            --muted: #6b7280;
            --border: #e5e7eb;
            --input-border: #cbd5e1;
            --shadow: 0 1px 2px rgba(17, 24, 39, 0.04);
            --primary: #1d4ed8;
            --primary-hover: #1e40af;
            --badge-bg: #eff6ff;
            --badge-border: #bfdbfe;
            --badge-text: #1e40af;
            --schedule-bg: #f3f4f6;
            --schedule-border: #d1d5db;
            --schedule-text: #374151;
            --success: #15803d;
            --success-hover: #166534;
            --success-bg: #dcfce7;
            --success-border: #86efac;
            --success-text: #166534;
            --alert-success-bg: #f0fdf4;
            --alert-success-border: #bbf7d0;
            --danger: #b91c1c;
            --danger-hover: #991b1b;
            --danger-bg: #fef2f2;
            --danger-border: #fecaca;
            --danger-text: #991b1b;
            --neutral-btn: #374151;
            --neutral-hover: #1f2937;
            --secondary-btn: #e5e7eb;
            --secondary-hover: #d1d5db;
            --radius: 10px;
        }
        html[data-theme="dark"] {
            --bg: #0f172a;
            --surface: #1e293b;
            --surface-subtle: #0f172a;
            --text: #f1f5f9;
            --text-secondary: #cbd5e1;
            --muted: #94a3b8;
            --border: #334155;
            --input-border: #475569;
            --shadow: 0 1px 3px rgba(0, 0, 0, 0.35);
            --primary: #3b82f6;
            --primary-hover: #2563eb;
            --badge-bg: rgba(59, 130, 246, 0.16);
            --badge-border: rgba(96, 165, 250, 0.4);
            --badge-text: #93c5fd;
            --schedule-bg: rgba(148, 163, 184, 0.14);
            --schedule-border: rgba(148, 163, 184, 0.32);
            --schedule-text: #cbd5e1;
            --success: #16a34a;
            --success-hover: #15803d;
            --success-bg: rgba(22, 163, 74, 0.18);
            --success-border: rgba(74, 222, 128, 0.4);
            --success-text: #86efac;
            --alert-success-bg: rgba(22, 163, 74, 0.16);
            --alert-success-border: rgba(74, 222, 128, 0.35);
            --danger: #dc2626;
            --danger-hover: #b91c1b;
            --danger-bg: rgba(220, 38, 38, 0.16);
            --danger-border: rgba(248, 113, 113, 0.35);
            --danger-text: #fca5a5;
            --neutral-btn: #334155;
            --neutral-hover: #475569;
            --secondary-btn: #334155;
            --secondary-hover: #475569;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            max-width: 820px;
            margin: 2rem auto;
            padding: 0 1rem 3rem;
            line-height: 1.5;
            color: var(--text);
            background: var(--bg);
        }
        .page-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem 1rem;
            margin-bottom: 1rem;
        }
        .page-header h1 {
            margin: 0;
            font-size: 1.65rem;
            letter-spacing: -0.02em;
        }
        .header-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.65rem;
        }
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 1.15rem 1.35rem;
            margin-bottom: 1rem;
            box-shadow: var(--shadow);
        }
        .card h2 {
            margin: 0 0 0.75rem;
            font-size: 1.1rem;
        }
        .date-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 0.9rem;
        }
        .progress-summary {
            display: flex;
            align-items: center;
            gap: 0.6rem;
            margin-top: 0.35rem;
            font-size: 0.9rem;
            color: var(--muted);
        }
        .progress-track {
            width: 120px;
            height: 8px;
            background: var(--secondary-btn);
            border-radius: 999px;
            overflow: hidden;
        }
        .progress-fill {
            height: 100%;
            background: var(--success);
            border-radius: 999px;
        }
        .date-nav {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.45rem;
        }
        .export-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
        }
        .export-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
        }
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.4rem;
            margin-bottom: 0.65rem;
        }
        .search-filter-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.45rem;
            margin-bottom: 0.9rem;
            padding-bottom: 0.75rem;
            border-bottom: 1px solid var(--border);
        }
        .search-filter-row input[type="search"] {
            flex: 1 1 200px;
            width: auto;
            margin-top: 0;
            padding: 0.36rem 0.6rem;
            font-size: 0.85rem;
            border: 1px solid var(--input-border);
            border-radius: 7px;
            color: var(--text);
            background: var(--surface-subtle);
        }
        .search-filter-row input[type="search"]:focus {
            outline: 2px solid rgba(59, 130, 246, 0.35);
            border-color: var(--primary);
        }
        .filter-label {
            font-size: 0.84rem;
            font-weight: 600;
            color: var(--muted);
            margin-right: 0.25rem;
        }
        .filter-chip {
            display: inline-flex;
            align-items: center;
            padding: 0.28rem 0.65rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 600;
            text-decoration: none;
            background: var(--secondary-btn);
            color: var(--text);
            border: 1px solid transparent;
        }
        .filter-chip:hover {
            background: var(--secondary-hover);
        }
        .filter-chip-active {
            background: var(--badge-bg);
            color: var(--badge-text);
            border-color: var(--badge-border);
        }
        .category-badge {
            display: inline-block;
            margin-left: 0.45rem;
            padding: 0.12rem 0.5rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
            background: var(--badge-bg);
            color: var(--badge-text);
            border: 1px solid var(--badge-border);
            vertical-align: middle;
        }
        .schedule-badge {
            display: inline-block;
            margin-left: 0.35rem;
            padding: 0.12rem 0.5rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
            background: var(--schedule-bg);
            color: var(--schedule-text);
            border: 1px solid var(--schedule-border);
            vertical-align: middle;
        }
        .days-picker {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            margin-top: 0.35rem;
        }
        .day-check {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.32rem 0.6rem;
            border: 1px solid var(--input-border);
            border-radius: 7px;
            background: var(--surface-subtle);
            font-size: 0.84rem;
            font-weight: 600;
            cursor: pointer;
            margin-top: 0;
        }
        .day-check input[type="checkbox"] {
            margin: 0;
            cursor: pointer;
        }
        label {
            display: block;
            font-weight: 600;
            font-size: 0.92rem;
            margin-top: 0.6rem;
        }
        label:first-child {
            margin-top: 0;
        }
        input[type="text"], input[type="date"], textarea {
            width: 100%;
            padding: 0.55rem 0.65rem;
            margin-top: 0.25rem;
            border: 1px solid var(--input-border);
            border-radius: 7px;
            font: inherit;
            color: var(--text);
            background: var(--surface-subtle);
        }
        input[type="text"]:focus, input[type="date"]:focus, textarea:focus {
            outline: 2px solid rgba(59, 130, 246, 0.35);
            border-color: var(--primary);
        }
        .date-nav input[type="date"] {
            width: auto;
            margin-top: 0;
            padding: 0.35rem 0.55rem;
        }
        .checkin-note-box {
            margin-top: 0.6rem;
            padding: 0.55rem 0.7rem;
            background: var(--surface-subtle);
            border: 1px solid var(--border);
            border-radius: 8px;
        }
        .checkin-note-row {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
            align-items: center;
        }
        .checkin-note-row input[type="text"] {
            flex: 1 1 200px;
            width: auto;
            margin-top: 0;
            padding: 0.36rem 0.55rem;
            font-size: 0.84rem;
        }
        .checkin-note-display {
            margin-top: 0.35rem;
            font-size: 0.84rem;
            color: var(--text-secondary);
        }
        .recent-logs {
            margin-top: 0.4rem;
            font-size: 0.8rem;
            color: var(--muted);
        }
        .recent-logs summary {
            cursor: pointer;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .recent-logs ul {
            margin: 0.3rem 0 0;
            padding-left: 1.1rem;
        }
        .inline-form {
            display: inline;
            margin: 0;
        }
        button, .btn-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.48rem 0.9rem;
            border: 0;
            border-radius: 7px;
            background: var(--primary);
            color: #ffffff;
            font-weight: 600;
            font-size: 0.88rem;
            line-height: 1.2;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }
        button:hover:not(:disabled), .btn-link:hover {
            background: var(--primary-hover);
        }
        button:disabled {
            opacity: 0.42;
            cursor: not-allowed;
        }
        .btn-sm {
            padding: 0.36rem 0.65rem;
            font-size: 0.82rem;
        }
        .btn-order {
            padding: 0.48rem 0.58rem;
            min-width: 2rem;
        }
        .form-submit-spaced {
            margin-top: 0.85rem;
        }
        .btn-done {
            background: var(--success);
        }
        .btn-done:hover:not(:disabled) {
            background: var(--success-hover);
        }
        .btn-pending {
            background: var(--neutral-btn);
        }
        .btn-pending:hover:not(:disabled) {
            background: var(--neutral-hover);
        }
        .btn-secondary {
            background: var(--secondary-btn);
            color: var(--text);
        }
        .btn-secondary:hover:not(:disabled) {
            background: var(--secondary-hover);
        }
        .btn-danger {
            background: var(--danger);
        }
        .btn-danger:hover:not(:disabled) {
            background: var(--danger-hover);
        }
        .habit-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .habit-item {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 1rem;
            padding: 0.95rem 0;
            border-top: 1px solid var(--border);
        }
        .habit-item:first-child {
            border-top: 0;
            padding-top: 0.15rem;
        }
        .habit-item:last-child {
            padding-bottom: 0.15rem;
        }
        .habit-main {
            flex: 1 1 auto;
            min-width: 0;
        }
        .habit-title {
            font-size: 1rem;
            font-weight: 700;
            color: var(--text);
        }
        .habit-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
            justify-content: flex-end;
            flex-shrink: 0;
        }
        .stats {
            margin-top: 0.4rem;
            font-size: 0.84rem;
            color: var(--text-secondary);
        }
        .window-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 0.3rem;
            margin-top: 0.5rem;
        }
        .day-pill {
            display: inline-block;
            padding: 0.16rem 0.48rem;
            border-radius: 5px;
            font-size: 0.74rem;
            font-weight: 600;
            text-decoration: none;
        }
        .day-pill-on {
            background: var(--success-bg);
            color: var(--success-text);
            border: 1px solid var(--success-border);
        }
        .day-pill-off {
            background: var(--surface-subtle);
            color: var(--muted);
            border: 1px solid var(--border);
        }
        .day-pill-rest {
            opacity: 0.65;
            border-style: dashed;
        }
        .alert-error {
            background: var(--danger-bg);
            color: var(--danger-text);
            border: 1px solid var(--danger-border);
            padding: 0.8rem 1rem;
            border-radius: var(--radius);
            margin-bottom: 1rem;
            font-weight: 500;
        }
        .alert-success {
            background: var(--alert-success-bg);
            color: var(--success-text);
            border: 1px solid var(--alert-success-border);
            padding: 0.8rem 1rem;
            border-radius: var(--radius);
            margin-bottom: 1rem;
            font-weight: 500;
        }
        .muted {
            color: var(--muted);
            font-size: 0.9rem;
        }
        @media (max-width: 640px) {
            body {
                margin: 1rem auto;
            }
            .habit-item {
                flex-direction: column;
                align-items: stretch;
            }
            .habit-actions {
                justify-content: flex-start;
            }
        }
    </style>
</head>
<body>
    <header class="page-header">
        <h1>Daylog</h1>
        <div class="header-meta">
            <span class="muted">Local SQLite &middot; PHP 8.6</span>
            <form method="post" action="/" class="inline-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="toggle_theme">
                <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                <?php if ($habitToEdit !== null): ?>
                    <input type="hidden" name="redirect_edit_id" value="<?= (int) $habitToEdit['id'] ?>">
                <?php endif; ?>
                <button type="submit" class="btn-secondary btn-sm">
                    <?= $themeMode === 'dark' ? 'Light Mode' : 'Dark Mode' ?>
                </button>
            </form>
        </div>
    </header>

    <?php if ($fatalError !== null): ?>
        <div class="alert-error"><?= h($fatalError) ?></div>
    <?php else: ?>
        <section class="card date-bar">
            <div>
                <strong>Viewing:</strong> <?= h($selectedLabel) ?>
                <?php if ($selectedIso === $todayIso): ?>
                    <span class="muted">(Today)</span>
                <?php endif; ?>
                <div class="progress-summary">
                    <span>Completed: <strong><?= $completedCount ?> / <?= $habitCount ?></strong> (<?= $completionPercent ?>%)</span>
                    <?php if ($habitCount > 0): ?>
                        <span class="progress-track" aria-hidden="true">
                            <span class="progress-fill" style="width: <?= $completionPercent ?>%;"></span>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="date-nav">
                <a class="btn-link btn-secondary btn-sm" href="<?= h(buildAppUrl($todayIso, $prevIso, $categoryFilter, 0, $searchQuery, $incompleteOnly)) ?>">&larr; Prev Day</a>
                <a class="btn-link btn-secondary btn-sm" href="<?= h(buildAppUrl($todayIso, $nextIso, $categoryFilter, 0, $searchQuery, $incompleteOnly)) ?>">Next Day &rarr;</a>
                <?php if ($selectedIso !== $todayIso): ?>
                    <a class="btn-link btn-sm" href="<?= h(buildAppUrl($todayIso, $todayIso, $categoryFilter, 0, $searchQuery, $incompleteOnly)) ?>">Jump to Today</a>
                <?php endif; ?>
                <form method="get" action="/" class="date-nav inline-form">
                    <?php if ($categoryFilter !== 'all'): ?>
                        <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                    <?php endif; ?>
                    <?php if ($searchQuery !== ''): ?>
                        <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                    <?php endif; ?>
                    <?php if ($incompleteOnly): ?>
                        <input type="hidden" name="incomplete" value="1">
                    <?php endif; ?>
                    <label for="jump-date" class="muted" style="margin-top: 0;">Date:</label>
                    <input id="jump-date" name="date" type="date" value="<?= h($selectedIso) ?>">
                    <button type="submit" class="btn-secondary btn-sm">Go</button>
                </form>
            </div>
        </section>

        <?php if ($errorMessage !== null): ?>
            <div class="alert-error"><?= h($errorMessage) ?></div>
        <?php endif; ?>

        <?php if ($successMessage !== null): ?>
            <div class="alert-success"><?= h($successMessage) ?></div>
        <?php endif; ?>

        <?php if ($habitToEdit !== null): ?>
            <section class="card">
                <h2>Edit Habit</h2>
                <form method="post" action="/">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_habit">
                    <input type="hidden" name="habit_id" value="<?= (int) $habitToEdit['id'] ?>">
                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                    <input type="hidden" name="redirect_edit_id" value="<?= (int) $habitToEdit['id'] ?>">

                    <label for="edit-name">Habit Name</label>
                    <input
                        id="edit-name"
                        name="name"
                        type="text"
                        maxlength="120"
                        required
                        value="<?= h((string) $habitToEdit['name']) ?>"
                    >

                    <label for="edit-category">Category (Optional)</label>
                    <input
                        id="edit-category"
                        name="habit_category"
                        type="text"
                        maxlength="50"
                        list="category-suggestions"
                        placeholder="e.g., Health, Study, Work"
                        value="<?= h((string) ($habitToEdit['category'] ?? '')) ?>"
                    >

                    <span style="display: block; font-weight: 600; font-size: 0.92rem; margin-top: 0.6rem;">
                        Target Days <span class="muted" style="font-weight: 400;">(leave unchecked for every day)</span>
                    </span>
                    <div class="days-picker">
                        <?php foreach ($weekdayLabels as $dayNum => $dayLabel): ?>
                            <label class="day-check">
                                <input
                                    type="checkbox"
                                    name="target_days[]"
                                    value="<?= $dayNum ?>"
                                    <?= isset($editTargetDaySet[$dayNum]) ? 'checked' : '' ?>
                                >
                                <?= h($dayLabel) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <label for="edit-description">Optional Note</label>
                    <textarea
                        id="edit-description"
                        name="description"
                        rows="2"
                        maxlength="500"
                    ><?= h((string) $habitToEdit['description']) ?></textarea>

                    <div class="habit-actions form-submit-spaced" style="justify-content: flex-start;">
                        <button type="submit">Save Changes</button>
                        <a class="btn-link btn-secondary" href="<?= h(buildAppUrl($todayIso, $selectedIso, $categoryFilter, 0, $searchQuery, $incompleteOnly)) ?>">Cancel</a>
                    </div>
                </form>
            </section>
        <?php else: ?>
            <section class="card">
                <h2>New Habit</h2>
                <form method="post" action="/">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_habit">
                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">

                    <label for="name">Habit Name</label>
                    <input id="name" name="name" type="text" maxlength="120" required placeholder="e.g., Read 20 pages">

                    <label for="habit-category">Category (Optional)</label>
                    <input
                        id="habit-category"
                        name="habit_category"
                        type="text"
                        maxlength="50"
                        list="category-suggestions"
                        placeholder="e.g., Health, Study, Work"
                        value="<?= h($categoryFilter !== 'all' && $categoryFilter !== '__uncategorized__' ? $categoryFilter : '') ?>"
                    >

                    <span style="display: block; font-weight: 600; font-size: 0.92rem; margin-top: 0.6rem;">
                        Target Days <span class="muted" style="font-weight: 400;">(leave unchecked for every day)</span>
                    </span>
                    <div class="days-picker">
                        <?php foreach ($weekdayLabels as $dayNum => $dayLabel): ?>
                            <label class="day-check">
                                <input type="checkbox" name="target_days[]" value="<?= $dayNum ?>">
                                <?= h($dayLabel) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <label for="description">Optional Note</label>
                    <textarea id="description" name="description" rows="2" maxlength="500" placeholder="Why this habit matters or when you do it"></textarea>

                    <button type="submit" class="form-submit-spaced">Add Habit</button>
                </form>
            </section>
        <?php endif; ?>

        <datalist id="category-suggestions">
            <?php foreach ($categories as $cat): ?>
                <option value="<?= h($cat) ?>"></option>
            <?php endforeach; ?>
        </datalist>

        <section class="card">
            <h2>Check-Ins for <?= h($selectedIso) ?></h2>

            <?php if ($categories !== [] || $habits !== [] || $hasActiveFilter): ?>
                <div class="filter-bar" role="navigation" aria-label="Filter habits by category">
                    <span class="filter-label">Category:</span>
                    <a
                        class="filter-chip <?= $categoryFilter === 'all' ? 'filter-chip-active' : '' ?>"
                        href="<?= h(buildAppUrl($todayIso, $selectedIso, 'all', 0, $searchQuery, $incompleteOnly)) ?>"
                    >All</a>
                    <?php foreach ($categories as $cat): ?>
                        <a
                            class="filter-chip <?= $categoryFilter === $cat ? 'filter-chip-active' : '' ?>"
                            href="<?= h(buildAppUrl($todayIso, $selectedIso, $cat, 0, $searchQuery, $incompleteOnly)) ?>"
                        ><?= h($cat) ?></a>
                    <?php endforeach; ?>
                    <a
                        class="filter-chip <?= $categoryFilter === '__uncategorized__' ? 'filter-chip-active' : '' ?>"
                        href="<?= h(buildAppUrl($todayIso, $selectedIso, '__uncategorized__', 0, $searchQuery, $incompleteOnly)) ?>"
                    >Uncategorized</a>
                </div>
            <?php endif; ?>

            <form method="get" action="/" class="search-filter-row" role="search" aria-label="Search and filter habits">
                <?php if ($selectedIso !== $todayIso): ?>
                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                <?php endif; ?>
                <?php if ($categoryFilter !== 'all'): ?>
                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                <?php endif; ?>
                <?php if ($incompleteOnly): ?>
                    <input type="hidden" name="incomplete" value="1">
                <?php endif; ?>
                <label for="habit-search" class="filter-label" style="margin-top: 0;">Search:</label>
                <input
                    id="habit-search"
                    name="q"
                    type="search"
                    maxlength="100"
                    placeholder="Search habits by name or note..."
                    value="<?= h($searchQuery) ?>"
                >
                <button type="submit" class="btn-secondary btn-sm">Search</button>
                <a
                    class="filter-chip <?= $incompleteOnly ? 'filter-chip-active' : '' ?>"
                    href="<?= h(buildAppUrl($todayIso, $selectedIso, $categoryFilter, 0, $searchQuery, !$incompleteOnly)) ?>"
                >Incomplete only</a>
                <?php if ($hasActiveFilter): ?>
                    <a
                        class="filter-chip"
                        href="<?= h(buildAppUrl($todayIso, $selectedIso, 'all', 0, '', false)) ?>"
                    >Reset</a>
                <?php endif; ?>
            </form>

            <?php if ($habits === []): ?>
                <p class="muted">
                    <?= $hasActiveFilter
                        ? 'No active habits match your current search or filter.'
                        : 'No active habits yet. Add a habit above or restore one from the archive.' ?>
                </p>
            <?php else: ?>
                <ul class="habit-list">
                    <?php foreach ($habits as $index => $habit): ?>
                        <?php
                        $habitId = (int) $habit['id'];
                        $isCheckedIn = (bool) $habit['is_checked_in_bool'];
                        $checkInNote = (string) $habit['check_in_note_str'];
                        $recentLogs = (array) $habit['recent_logs'];
                        $isTargetToday = (bool) $habit['is_target_today'];
                        $scheduleLabel = (string) $habit['schedule_label'];
                        $habitCategory = (string) ($habit['category'] ?? '');
                        $editUrl = buildAppUrl($todayIso, $selectedIso, $categoryFilter, $habitId, $searchQuery, $incompleteOnly);
                        $isFirst = $index === 0;
                        $isLast = $index === ($habitCount - 1);
                        ?>
                        <li class="habit-item">
                            <div class="habit-main">
                                <div class="habit-title">
                                    <?= h((string) $habit['name']) ?>
                                    <?php if ($habitCategory !== ''): ?>
                                        <span class="category-badge"><?= h($habitCategory) ?></span>
                                    <?php endif; ?>
                                    <span class="schedule-badge"><?= h($scheduleLabel) ?></span>
                                </div>
                                <?php if ((string) $habit['description'] !== ''): ?>
                                    <div class="muted"><?= h((string) $habit['description']) ?></div>
                                <?php endif; ?>
                                <div class="stats">
                                    Streak: <strong><?= (int) $habit['current_streak'] ?>d</strong>
                                    &middot; Best: <strong><?= (int) $habit['best_streak'] ?>d</strong>
                                    &middot; 7-day target: <strong><?= (int) $habit['rate_7d'] ?>%</strong>
                                    <?php if (!$isTargetToday): ?>
                                        &middot; <span class="muted">Off-target day</span>
                                    <?php endif; ?>
                                </div>
                                <div class="window-strip" aria-label="Last 7 days ending on selected date">
                                    <?php foreach ($habit['recent_7d'] as $dayCell): ?>
                                        <?php
                                        $pillClass = $dayCell['checked']
                                            ? 'day-pill-on'
                                            : 'day-pill-off' . (!$dayCell['is_target'] ? ' day-pill-rest' : '');
                                        $statusText = $dayCell['checked']
                                            ? 'Completed'
                                            : ($dayCell['is_target'] ? 'Not completed' : 'Off-target day');
                                        ?>
                                        <a
                                            class="day-pill <?= $pillClass ?>"
                                            href="<?= h(buildAppUrl($todayIso, (string) $dayCell['date'], $categoryFilter, 0, $searchQuery, $incompleteOnly)) ?>"
                                            title="<?= h($dayCell['date'] . ' (' . $statusText . ')') ?>"
                                        >
                                            <?= h($dayCell['label']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>

                                <div class="checkin-note-box">
                                    <?php if ($isCheckedIn): ?>
                                        <form method="post" action="/" class="checkin-note-row">
                                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="save_checkin_note">
                                            <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                            <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                            <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                            <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                            <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                            <input
                                                type="text"
                                                name="checkin_note"
                                                maxlength="300"
                                                placeholder="Add or edit a note for <?= h($selectedIso) ?>..."
                                                value="<?= h($checkInNote) ?>"
                                            >
                                            <button type="submit" class="btn-secondary btn-sm">Save Note</button>
                                        </form>
                                        <?php if ($checkInNote !== ''): ?>
                                            <div class="checkin-note-display">
                                                <strong>Note (<?= h($selectedIso) ?>):</strong> <?= h($checkInNote) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <form method="post" action="/" class="checkin-note-row">
                                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle_checkin">
                                            <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                            <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                            <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                            <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                            <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                            <input
                                                type="text"
                                                name="checkin_note"
                                                maxlength="300"
                                                placeholder="Optional log/note for <?= h($selectedIso) ?>..."
                                            >
                                            <button type="submit" class="btn-pending btn-sm">Mark Done</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($recentLogs !== []): ?>
                                        <details class="recent-logs">
                                            <summary>Recent check-in logs (<?= count($recentLogs) ?>)</summary>
                                            <ul>
                                                <?php foreach ($recentLogs as $logEntry): ?>
                                                    <li>
                                                        <strong><?= h($logEntry['check_in_date']) ?>:</strong>
                                                        <?= $logEntry['note'] !== '' ? h($logEntry['note']) : '<span class="muted">Completed</span>' ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="habit-actions">
                                <?php if ($isCheckedIn): ?>
                                    <form method="post" action="/" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="toggle_checkin">
                                        <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                        <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                        <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                        <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                        <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                        <button type="submit" class="btn-done">Completed</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($habitCount > 1): ?>
                                    <form method="post" action="/" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="move_habit">
                                        <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                        <input type="hidden" name="direction" value="up">
                                        <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                        <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                        <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                        <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                        <button
                                            type="submit"
                                            class="btn-secondary btn-order"
                                            title="Move habit up"
                                            aria-label="Move <?= h((string) $habit['name']) ?> up"
                                            <?= $isFirst ? 'disabled' : '' ?>
                                        >&uarr;</button>
                                    </form>

                                    <form method="post" action="/" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="move_habit">
                                        <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                        <input type="hidden" name="direction" value="down">
                                        <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                        <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                        <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                        <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                        <button
                                            type="submit"
                                            class="btn-secondary btn-order"
                                            title="Move habit down"
                                            aria-label="Move <?= h((string) $habit['name']) ?> down"
                                            <?= $isLast ? 'disabled' : '' ?>
                                        >&darr;</button>
                                    </form>
                                <?php endif; ?>

                                <a class="btn-link btn-secondary" href="<?= h($editUrl) ?>">Edit</a>

                                <form method="post" action="/" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="archive_habit">
                                    <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                    <button type="submit" class="btn-secondary">Archive</button>
                                </form>

                                <form method="post" action="/" class="inline-form" onsubmit="return confirm('Delete this habit and all of its check-ins permanently?');">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_habit">
                                    <input type="hidden" name="habit_id" value="<?= $habitId ?>">
                                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                    <button type="submit" class="btn-danger">Delete</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <?php if ($archivedHabits !== []): ?>
            <section class="card">
                <h2>Archived Habits (<?= count($archivedHabits) ?>)</h2>
                <ul class="habit-list">
                    <?php foreach ($archivedHabits as $archived): ?>
                        <?php
                        $archivedCategory = (string) ($archived['category'] ?? '');
                        $archivedSchedule = formatTargetSchedule((string) ($archived['target_days'] ?? ''), $calculator);
                        ?>
                        <li class="habit-item">
                            <div class="habit-main">
                                <div class="habit-title">
                                    <?= h((string) $archived['name']) ?>
                                    <?php if ($archivedCategory !== ''): ?>
                                        <span class="category-badge"><?= h($archivedCategory) ?></span>
                                    <?php endif; ?>
                                    <span class="schedule-badge"><?= h($archivedSchedule) ?></span>
                                </div>
                                <?php if ((string) $archived['description'] !== ''): ?>
                                    <div class="muted"><?= h((string) $archived['description']) ?></div>
                                <?php endif; ?>
                            </div>

                            <div class="habit-actions">
                                <form method="post" action="/" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="restore_habit">
                                    <input type="hidden" name="habit_id" value="<?= (int) $archived['id'] ?>">
                                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                    <button type="submit" class="btn-secondary">Restore</button>
                                </form>

                                <form method="post" action="/" class="inline-form" onsubmit="return confirm('Delete this archived habit and all of its check-ins permanently?');">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_habit">
                                    <input type="hidden" name="habit_id" value="<?= (int) $archived['id'] ?>">
                                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                                    <button type="submit" class="btn-danger">Delete</button>
                                </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <section class="card export-bar">
            <div>
                <h2 style="margin-bottom: 0.25rem;">Data Export &amp; Backup</h2>
                <div class="muted">Download your habits and check-in history as CSV or JSON, or create a SQLite backup copy.</div>
            </div>

            <div class="export-actions">
                <form method="post" action="/" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="export_csv">
                    <button type="submit" class="btn-secondary btn-sm">Export CSV</button>
                </form>

                <form method="post" action="/" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="export_json">
                    <button type="submit" class="btn-secondary btn-sm">Export JSON</button>
                </form>

                <form method="post" action="/" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="backup_db">
                    <input type="hidden" name="date" value="<?= h($selectedIso) ?>">
                    <input type="hidden" name="category" value="<?= h($categoryFilter) ?>">
                    <input type="hidden" name="q" value="<?= h($searchQuery) ?>">
                    <input type="hidden" name="incomplete" value="<?= $incompleteOnly ? '1' : '0' ?>">
                    <button type="submit" class="btn-secondary btn-sm">Save Backup</button>
                </form>

                <form method="post" action="/" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="backup_db">
                    <input type="hidden" name="download_backup" value="1">
                    <button type="submit" class="btn-sm">Download .sqlite</button>
                </form>
            </div>
        </section>
    <?php endif; ?>
</body>
</html>