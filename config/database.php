<?php

declare(strict_types=1);

/**
 * Creates and initializes a local SQLite PDO connection without external services or Docker.
 */
function getDatabaseConnection(string $dbPath): PDO
{
    $directory = dirname($dbPath);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException("Unable to create database directory: {$directory}");
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Enforce foreign key constraints in SQLite.
    $pdo->exec('PRAGMA foreign_keys = ON;');

    initializeSchema($pdo);

    return $pdo;
}

/**
 * Creates the habits and check_ins tables if they do not already exist,
 * and migrates older tables to include category, target_days, sort_order, and check_ins.note columns.
 */
function initializeSchema(PDO $pdo): void
{
    $pdo->exec(
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS habits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '',
            target_days TEXT NOT NULL DEFAULT '',
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_archived INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS check_ins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            habit_id INTEGER NOT NULL,
            check_in_date TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            UNIQUE(habit_id, check_in_date),
            FOREIGN KEY (habit_id) REFERENCES habits(id) ON DELETE CASCADE
        );
        SQL
    );

    $habitColumnsStmt = $pdo->query('PRAGMA table_info(habits);');
    $habitColumns = $habitColumnsStmt !== false ? $habitColumnsStmt->fetchAll() : [];
    $existingHabitColumns = [];

    foreach ($habitColumns as $column) {
        if (isset($column['name']) && is_string($column['name'])) {
            $existingHabitColumns[$column['name']] = true;
        }
    }

    if (!isset($existingHabitColumns['category'])) {
        $pdo->exec("ALTER TABLE habits ADD COLUMN category TEXT NOT NULL DEFAULT '';");
    }

    if (!isset($existingHabitColumns['target_days'])) {
        $pdo->exec("ALTER TABLE habits ADD COLUMN target_days TEXT NOT NULL DEFAULT '';");
    }

    if (!isset($existingHabitColumns['sort_order'])) {
        $pdo->exec('ALTER TABLE habits ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0;');
    }

    // Ensure every habit has a distinct sequential sort_order preserving newest-first order for legacy rows.
    $duplicateOrZeroStmt = $pdo->query(
        'SELECT COUNT(*) FROM habits WHERE sort_order = 0'
    );
    $zeroCount = $duplicateOrZeroStmt !== false ? (int) $duplicateOrZeroStmt->fetchColumn() : 0;
    if ($zeroCount > 0) {
        $allHabitsStmt = $pdo->query('SELECT id FROM habits ORDER BY sort_order ASC, id DESC');
        $allHabits = $allHabitsStmt !== false ? $allHabitsStmt->fetchAll() : [];
        $updateOrder = $pdo->prepare('UPDATE habits SET sort_order = :sort_order WHERE id = :id');
        $position = 1;
        foreach ($allHabits as $row) {
            $updateOrder->execute([
                ':sort_order' => $position++,
                ':id' => (int) $row['id'],
            ]);
        }
    }

    $checkInColumnsStmt = $pdo->query('PRAGMA table_info(check_ins);');
    $checkInColumns = $checkInColumnsStmt !== false ? $checkInColumnsStmt->fetchAll() : [];
    $existingCheckInColumns = [];

    foreach ($checkInColumns as $column) {
        if (isset($column['name']) && is_string($column['name'])) {
            $existingCheckInColumns[$column['name']] = true;
        }
    }

    if (!isset($existingCheckInColumns['note'])) {
        $pdo->exec("ALTER TABLE check_ins ADD COLUMN note TEXT NOT NULL DEFAULT '';");
    }
}