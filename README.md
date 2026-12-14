# Habit & Daily Check-In Tracker

A **Habit & Daily Check-In Tracker** built with PHP (8.6+) and SQLite via `PDO`.

## Features

- **Habit CRUD, Ordering & Archiving:** Create, edit, reorder (`↑` / `↓`), archive, restore, and delete habits (with cascading check-in cleanup).
- **Categories & Custom Target Days:** Group habits by category (e.g., *Health*, *Study*, *Work*) and configure daily or specific weekday schedules (such as Mon/Wed/Fri or Weekdays).
- **Daily Check-Ins & Notes/Logs:** Toggle habit completions on today or any selected date using Post/Redirect/Get (`PRG`) and a `UNIQUE(habit_id, check_in_date)` database constraint, and attach or edit progress notes per check-in.
- **Streak & Completion Analytics:** Calculates target-aware current streak, best streak, 7-day completion rate, and a clickable 7-day history strip using `DateTimeImmutable`.
- **Search, Filter & Date Navigation:** Search habits by name or note, filter by category or incomplete status, step forward/backward by day, or jump to any `YYYY-MM-DD` date.
- **Data Export & Backup:** Export full habit and check-in history to CSV or JSON, or create and download consistent SQLite database backups (`VACUUM INTO`) in `data/backups/`.
- **Session Dark Mode Toggle:** Switch between light and dark themes via a CSRF-protected `POST` action stored in the PHP session.
- **Security & CLI Test Suite:** Uses prepared SQL statements (`PDO`), session CSRF tokens (`random_bytes` + `hash_equals`), `htmlspecialchars` output escaping, and a self-contained test runner (`tests/run_tests.php`).

## Project Structure

```text
habit-tracker/
├── config/
│   └── database.php
├── data/
│   └── backups/
├── public/
│   └── index.php
├── src/
│   ├── HabitRepository.php
│   └── StreakCalculator.php
├── tests/
│   └── run_tests.php
├── .gitignore
└── README.md
```

## Requirements & Running Locally

- **PHP 8.6+** with the `pdo_sqlite`, `sqlite3`, and `mbstring` extensions enabled.

Start the built-in PHP development server from the project root:

```bash
php -S localhost:8000 -t public
```

Open `http://localhost:8000` in your browser. The SQLite database (`data/habits.sqlite`) and schema migrations are created automatically on first run.

## Stopping the Program

Press **`Ctrl + C`** in the terminal window running `php -S localhost:8000 -t public` to stop the local server.

## Running Tests

From the project root, run:

```bash
php tests/run_tests.php
```