-- Schema bazy worktime-tracker
-- Uruchamiaj przez: php init.php

CREATE TABLE IF NOT EXISTS sessions (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    date        TEXT NOT NULL,           -- YYYY-MM-DD
    type        TEXT NOT NULL,           -- 'office' | 'home'
    start_time  TEXT,                    -- HH:MM (NULL gdy czas nieznany)
    end_time    TEXT,                    -- HH:MM (NULL gdy sesja otwarta)
    duration    INTEGER,                 -- minuty
    notes       TEXT,
    source      TEXT DEFAULT 'manual',   -- 'manual' | 'import_txt' | 'import_csv'
    created_at  TEXT DEFAULT (datetime('now')),
    gcal_event_id TEXT                   -- ID zdarzenia w Google Calendar, NULL = nie wyeksportowano
);

CREATE TABLE IF NOT EXISTS special_days (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    date        TEXT NOT NULL UNIQUE,    -- YYYY-MM-DD
    type        TEXT NOT NULL,           -- 'L4' | 'overtime_taken' | 'holiday' | 'day_off' | 'vacation'
    notes       TEXT,
    gcal_event_id TEXT                   -- ID zdarzenia w Google Calendar, NULL = nie wyeksportowano
);
