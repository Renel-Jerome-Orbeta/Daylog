<?php

declare(strict_types=1);

/**
 * Handles database queries for habits and daily check-ins using prepared statements.
 */
final class HabitRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Returns all non-archived habits ordered by custom sort_order ascending (newest first on ties),
     * along with check-in status and any check-in note for $date.
     * Supports optional category filter, search query (name, description, or check-in note),
     * and incomplete-only filtering for $date.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActiveHabitsWithStatusForDate(
        string $date,
        ?string $category = null,
        ?string $search = null,
        bool $incompleteOnly = false
    ): array {
        $normalizedDate = $this->normalizeDate($date);
        $trimmedCategory = $category !== null ? trim($category) : null;
        $trimmedSearch = $search !== null ? trim($search) : null;

        $sql = 'SELECT
                h.id,
                h.name,
                h.description,
                h.category,
                h.target_days,
                h.sort_order,
                h.is_archived,
                h.created_at,
                CASE WHEN c.id IS NOT NULL THEN 1 ELSE 0 END AS is_checked_in,
                COALESCE(c.note, \'\') AS check_in_note
             FROM habits h
             LEFT JOIN check_ins c
                ON c.habit_id = h.id AND c.check_in_date = :check_in_date
             WHERE h.is_archived = 0';

        $params = [
            ':check_in_date' => $normalizedDate,
        ];

        if ($trimmedCategory !== null && $trimmedCategory !== '' && $trimmedCategory !== 'all') {
            if ($trimmedCategory === '__uncategorized__') {
                $sql .= " AND h.category = ''";
            } else {
                $sql .= ' AND h.category = :category';
                $params[':category'] = $trimmedCategory;
            }
        }

        if ($incompleteOnly) {
            $sql .= ' AND c.id IS NULL';
        }

        if ($trimmedSearch !== null && $trimmedSearch !== '') {
            $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmedSearch);
            $likePattern = '%' . $escapedSearch . '%';
            $sql .= " AND (
                h.name LIKE :search ESCAPE '\\'
                OR h.description LIKE :search ESCAPE '\\'
                OR COALESCE(c.note, '') LIKE :search ESCAPE '\\'
            )";
            $params[':search'] = $likePattern;
        }

        $sql .= ' ORDER BY h.sort_order ASC, h.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Moves an active habit one position 'up' or 'down' in the active list
     * (optionally scoped to the currently active category filter).
     */
    public function moveHabit(int $habitId, string $direction, ?string $category = null): void
    {
        if ($habitId <= 0) {
            throw new InvalidArgumentException('Invalid habit selection.');
        }

        if ($direction !== 'up' && $direction !== 'down') {
            throw new InvalidArgumentException('Invalid move direction.');
        }

        $trimmedCategory = $category !== null ? trim($category) : null;

        $sql = 'SELECT id, sort_order
                FROM habits
                WHERE is_archived = 0';
        $params = [];

        if ($trimmedCategory !== null && $trimmedCategory !== '' && $trimmedCategory !== 'all') {
            if ($trimmedCategory === '__uncategorized__') {
                $sql .= " AND category = ''";
            } else {
                $sql .= ' AND category = :category';
                $params[':category'] = $trimmedCategory;
            }
        }

        $sql .= ' ORDER BY sort_order ASC, id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $targetIndex = null;
        foreach ($rows as $index => $row) {
            if ((int) $row['id'] === $habitId) {
                $targetIndex = $index;
                break;
            }
        }

        if ($targetIndex === null) {
            throw new InvalidArgumentException('Selected habit is not in the active list.');
        }

        $swapIndex = $direction === 'up' ? $targetIndex - 1 : $targetIndex + 1;
        if (!isset($rows[$swapIndex])) {
            return;
        }

        $currentId = (int) $rows[$targetIndex]['id'];
        $currentOrder = (int) $rows[$targetIndex]['sort_order'];
        $neighborId = (int) $rows[$swapIndex]['id'];
        $neighborOrder = (int) $rows[$swapIndex]['sort_order'];

        if ($currentOrder === $neighborOrder) {
            $neighborOrder = $direction === 'up' ? $currentOrder - 1 : $currentOrder + 1;
        }

        $this->pdo->beginTransaction();
        try {
            $updateStmt = $this->pdo->prepare('UPDATE habits SET sort_order = :sort_order WHERE id = :id');
            $updateStmt->execute([
                ':sort_order' => $neighborOrder,
                ':id' => $currentId,
            ]);
            $updateStmt->execute([
                ':sort_order' => $currentOrder,
                ':id' => $neighborId,
            ]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns all distinct non-empty habit categories across active and archived habits, sorted alphabetically.
     *
     * @return array<int, string>
     */
    public function getCategories(): array
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT category
             FROM habits
             WHERE category != ''
             ORDER BY category COLLATE NOCASE ASC"
        );

        $rows = $stmt->fetchAll();
        $trimValue = trim(?);
        $categories = [];
        foreach ($rows as $row) {
            $trimmed = $trimValue((string) $row['category']);
            if ($trimmed !== '') {
                $categories[] = $trimmed;
            }
        }

        return $categories;
    }

    /**
     * Returns all archived habits ordered by newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getArchivedHabits(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, name, description, category, target_days, sort_order, is_archived, created_at
             FROM habits
             WHERE is_archived = 1
             ORDER BY sort_order ASC, id DESC'
        );

        return $stmt->fetchAll();
    }

    /**
     * Fetches a single habit by ID, or returns null if not found.
     *
     * @return array<string, mixed>|null
     */
    public function findHabitById(int $habitId): ?array
    {
        if ($habitId <= 0) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, name, description, category, target_days, sort_order, is_archived, created_at
             FROM habits
             WHERE id = :id'
        );
        $stmt->execute([':id' => $habitId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Returns all check-in dates (YYYY-MM-DD) for a given habit in descending order.
     *
     * @return array<int, string>
     */
    public function getCheckInDatesForHabit(int $habitId): array
    {
        if ($habitId <= 0) {
            throw new InvalidArgumentException('Invalid habit ID.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT check_in_date
             FROM check_ins
             WHERE habit_id = :habit_id
             ORDER BY check_in_date DESC'
        );
        $stmt->execute([':habit_id' => $habitId]);

        $rows = $stmt->fetchAll();
        $dates = [];
        foreach ($rows as $row) {
            $dates[] = (string) $row['check_in_date'];
        }

        return $dates;
    }

    /**
     * Fetches check-ins with notes for a given habit ordered by most recent date first.
     *
     * @return array<int, array{check_in_date: string, note: string}>
     */
    public function getCheckInLogsForHabit(int $habitId, int $limit = 10): array
    {
        if ($habitId <= 0) {
            throw new InvalidArgumentException('Invalid habit ID.');
        }

        $safeLimit = (int) clamp($limit, min: 1, max: 100);
        $stmt = $this->pdo->prepare(
            'SELECT check_in_date, note
             FROM check_ins
             WHERE habit_id = :habit_id
             ORDER BY check_in_date DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':habit_id', $habitId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        $logs = [];
        foreach ($rows as $row) {
            $logs[] = [
                'check_in_date' => (string) $row['check_in_date'],
                'note' => (string) ($row['note'] ?? ''),
            ];
        }

        return $logs;
    }

    /**
     * Returns the full export dataset (all active and archived habits with their check-in history).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFullExportData(): array
    {
        $habitStmt = $this->pdo->query(
            'SELECT id, name, description, category, target_days, sort_order, is_archived, created_at
             FROM habits
             ORDER BY is_archived ASC, sort_order ASC, id ASC'
        );
        $habits = $habitStmt->fetchAll();

        $checkInStmt = $this->pdo->query(
            'SELECT id, habit_id, check_in_date, note, created_at
             FROM check_ins
             ORDER BY check_in_date ASC, id ASC'
        );
        $checkInsByHabit = [];
        foreach ($checkInStmt->fetchAll() as $row) {
            $hid = (int) $row['habit_id'];
            $checkInsByHabit[$hid][] = [
                'id' => (int) $row['id'],
                'check_in_date' => (string) $row['check_in_date'],
                'note' => (string) ($row['note'] ?? ''),
                'created_at' => (string) $row['created_at'],
            ];
        }

        $result = [];
        foreach ($habits as $habit) {
            $hid = (int) $habit['id'];
            $result[] = [
                'id' => $hid,
                'name' => (string) $habit['name'],
                'description' => (string) ($habit['description'] ?? ''),
                'category' => (string) ($habit['category'] ?? ''),
                'target_days' => (string) ($habit['target_days'] ?? ''),
                'sort_order' => (int) ($habit['sort_order'] ?? 0),
                'is_archived' => (int) $habit['is_archived'] === 1,
                'created_at' => (string) $habit['created_at'],
                'check_ins' => $checkInsByHabit[$hid] ?? [],
            ];
        }

        return $result;
    }

    /**
     * Creates a consistent SQLite backup copy at $backupFilePath using VACUUM INTO.
     */
    public function createDatabaseBackup(string $backupFilePath): void
    {
        $directory = dirname($backupFilePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create backup directory: {$directory}");
        }

        if (file_exists($backupFilePath) && !@unlink($backupFilePath)) {
            throw new RuntimeException("Unable to overwrite existing backup file: {$backupFilePath}");
        }

        $quotedPath = $this->pdo->quote($backupFilePath);
        if ($quotedPath === false) {
            throw new RuntimeException('Unable to escape backup file path.');
        }

        $this->pdo->exec("VACUUM INTO {$quotedPath};");
    }

    /**
     * Inserts a new habit at the top of the list and returns its newly created ID.
     *
     * @param string|array<int, int|string> $targetDays
     */
    public function createHabit(
        string $name,
        string $description = '',
        string $category = '',
        string|array $targetDays = ''
    ): int {
        [$trimmedName, $trimmedDescription, $trimmedCategory, $normalizedTargetDays] = $this->validateHabitFields(
            $name,
            $description,
            $category,
            $targetDays
        );
        $now = (new DateTimeImmutable('now'))->format(DATE_ATOM);

        $minOrderStmt = $this->pdo->query('SELECT COALESCE(MIN(sort_order), 1) FROM habits');
        $minOrder = $minOrderStmt !== false ? (int) $minOrderStmt->fetchColumn() : 1;
        $nextTopOrder = $minOrder - 1;

        $stmt = $this->pdo->prepare(
            'INSERT INTO habits (name, description, category, target_days, sort_order, is_archived, created_at)
             VALUES (:name, :description, :category, :target_days, :sort_order, 0, :created_at)'
        );

        $stmt->execute([
            ':name' => $trimmedName,
            ':description' => $trimmedDescription,
            ':category' => $trimmedCategory,
            ':target_days' => $normalizedTargetDays,
            ':sort_order' => $nextTopOrder,
            ':created_at' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Updates an existing habit's name, optional description, optional category, and target days.
     *
     * @param string|array<int, int|string> $targetDays
     */
    public function updateHabit(
        int $habitId,
        string $name,
        string $description = '',
        string $category = '',
        string|array $targetDays = ''
    ): void {
        if ($habitId <= 0 || $this->findHabitById($habitId) === null) {
            throw new InvalidArgumentException('Selected habit does not exist.');
        }

        [$trimmedName, $trimmedDescription, $trimmedCategory, $normalizedTargetDays] = $this->validateHabitFields(
            $name,
            $description,
            $category,
            $targetDays
        );

        $stmt = $this->pdo->prepare(
            'UPDATE habits
             SET name = :name, description = :description, category = :category, target_days = :target_days
             WHERE id = :id'
        );

        $stmt->execute([
            ':id' => $habitId,
            ':name' => $trimmedName,
            ':description' => $trimmedDescription,
            ':category' => $trimmedCategory,
            ':target_days' => $normalizedTargetDays,
        ]);
    }

    /**
     * Sets the archived state (0 = active, 1 = archived) of an existing habit.
     */
    public function setArchived(int $habitId, bool $archived): void
    {
        if ($habitId <= 0 || $this->findHabitById($habitId) === null) {
            throw new InvalidArgumentException('Selected habit does not exist.');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE habits
             SET is_archived = :is_archived
             WHERE id = :id'
        );

        $stmt->execute([
            ':id' => $habitId,
            ':is_archived' => $archived ? 1 : 0,
        ]);
    }

    /**
     * Permanently deletes a habit and its check-ins.
     */
    public function deleteHabit(int $habitId): void
    {
        if ($habitId <= 0 || $this->findHabitById($habitId) === null) {
            throw new InvalidArgumentException('Selected habit does not exist.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM habits WHERE id = :id');
        $stmt->execute([':id' => $habitId]);
    }

    /**
     * Toggles a check-in for an active habit on the given YYYY-MM-DD date,
     * optionally storing a check-in note when marking completed.
     * Returns true if now checked in, false if unchecked.
     */
    public function toggleCheckIn(int $habitId, string $date, string $note = ''): bool
    {
        if ($habitId <= 0) {
            throw new InvalidArgumentException('Invalid habit selection.');
        }

        $normalizedDate = $this->normalizeDate($date);
        $trimmedNote = $this->normalizeCheckInNote($note);

        $habitStmt = $this->pdo->prepare(
            'SELECT id FROM habits WHERE id = :id AND is_archived = 0'
        );
        $habitStmt->execute([':id' => $habitId]);
        if ($habitStmt->fetch() === false) {
            throw new InvalidArgumentException('Selected habit does not exist or is archived.');
        }

        $checkStmt = $this->pdo->prepare(
            'SELECT id FROM check_ins WHERE habit_id = :habit_id AND check_in_date = :check_in_date'
        );
        $checkStmt->execute([
            ':habit_id' => $habitId,
            ':check_in_date' => $normalizedDate,
        ]);
        $existing = $checkStmt->fetch();

        if ($existing !== false) {
            $deleteStmt = $this->pdo->prepare('DELETE FROM check_ins WHERE id = :id');
            $deleteStmt->execute([':id' => (int) $existing['id']]);
            return false;
        }

        $now = (new DateTimeImmutable('now'))->format(DATE_ATOM);
        $insertStmt = $this->pdo->prepare(
            'INSERT INTO check_ins (habit_id, check_in_date, note, created_at)
             VALUES (:habit_id, :check_in_date, :note, :created_at)'
        );
        $insertStmt->execute([
            ':habit_id' => $habitId,
            ':check_in_date' => $normalizedDate,
            ':note' => $trimmedNote,
            ':created_at' => $now,
        ]);

        return true;
    }

    /**
     * Updates the note on an existing check-in (or creates the check-in if not yet checked in).
     */
    public function saveCheckInNote(int $habitId, string $date, string $note): void
    {
        if ($habitId <= 0) {
            throw new InvalidArgumentException('Invalid habit selection.');
        }

        $normalizedDate = $this->normalizeDate($date);
        $trimmedNote = $this->normalizeCheckInNote($note);

        $habitStmt = $this->pdo->prepare(
            'SELECT id FROM habits WHERE id = :id AND is_archived = 0'
        );
        $habitStmt->execute([':id' => $habitId]);
        if ($habitStmt->fetch() === false) {
            throw new InvalidArgumentException('Selected habit does not exist or is archived.');
        }

        $checkStmt = $this->pdo->prepare(
            'SELECT id FROM check_ins WHERE habit_id = :habit_id AND check_in_date = :check_in_date'
        );
        $checkStmt->execute([
            ':habit_id' => $habitId,
            ':check_in_date' => $normalizedDate,
        ]);
        $existing = $checkStmt->fetch();

        if ($existing !== false) {
            $updateStmt = $this->pdo->prepare('UPDATE check_ins SET note = :note WHERE id = :id');
            $updateStmt->execute([
                ':id' => (int) $existing['id'],
                ':note' => $trimmedNote,
            ]);
            return;
        }

        $now = (new DateTimeImmutable('now'))->format(DATE_ATOM);
        $insertStmt = $this->pdo->prepare(
            'INSERT INTO check_ins (habit_id, check_in_date, note, created_at)
             VALUES (:habit_id, :check_in_date, :note, :created_at)'
        );
        $insertStmt->execute([
            ':habit_id' => $habitId,
            ':check_in_date' => $normalizedDate,
            ':note' => $trimmedNote,
            ':created_at' => $now,
        ]);
    }

    private function normalizeCheckInNote(string $note): string
    {
        $trimmed = trim($note);
        if (mb_strlen($trimmed) > 300) {
            throw new InvalidArgumentException('Check-in note must be 300 characters or fewer.');
        }

        return $trimmed;
    }

    /**
     * @param string|array<int, int|string> $targetDays
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function validateHabitFields(
        string $name,
        string $description,
        string $category = '',
        string|array $targetDays = ''
    ): array {
        $trimmedName = trim($name);
        $trimmedDescription = trim($description);
        $trimmedCategory = trim($category);

        if ($trimmedName === '') {
            throw new InvalidArgumentException('Habit name cannot be empty.');
        }

        if (mb_strlen($trimmedName) > 120) {
            throw new InvalidArgumentException('Habit name must be 120 characters or fewer.');
        }

        if (mb_strlen($trimmedDescription) > 500) {
            throw new InvalidArgumentException('Habit note must be 500 characters or fewer.');
        }

        if (mb_strlen($trimmedCategory) > 50) {
            throw new InvalidArgumentException('Category must be 50 characters or fewer.');
        }

        $normalizedTargetDays = $this->normalizeTargetDays($targetDays);

        return [$trimmedName, $trimmedDescription, $trimmedCategory, $normalizedTargetDays];
    }

    /**
     * @param string|array<int, int|string> $targetDays
     */
    private function normalizeTargetDays(string|array $targetDays): string
    {
        $rawItems = is_array($targetDays) ? $targetDays : explode(',', $targetDays);
        $days = [];

        foreach ($rawItems as $item) {
            $str = trim((string) $item);
            if ($str === '') {
                continue;
            }
            if (filter_var($str, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException('Invalid target day selection.');
            }
            $dayNum = (int) $str;
            if ($dayNum < 1 || $dayNum > 7) {
                throw new InvalidArgumentException('Target day must be between 1 (Mon) and 7 (Sun).');
            }
            $days[$dayNum] = $dayNum;
        }

        if ($days === [] || count($days) === 7) {
            return '';
        }

        ksort($days);
        return implode(',', array_values($days));
    }

    private function normalizeDate(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Invalid date format. Expected YYYY-MM-DD.');
        }

        return $parsed->format('Y-m-d');
    }
}