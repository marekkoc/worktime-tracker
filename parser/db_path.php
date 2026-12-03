<?php
// Ścieżka do pliku bazy SQLite — jedno źródło prawdy dla api.php, backup.php i skryptów CLI.
//
// Domyślnie data/worktime-tracker.db. Zmienna środowiskowa WORKTIME_DB wskazuje inną bazę
// (ścieżka bezwzględna albo względna od katalogu projektu), np. demo:
//   WORKTIME_DB=data/demo.db php -S localhost:7531
//
// Dla bazy innej niż domyślna backup do _backup/ i Google Calendar są wyłączone
// (is_alternate_db()) — żeby demo/testy nie dotknęły prawdziwych kopii ani kalendarza.

const DEFAULT_DB_RELATIVE_PATH = 'data/worktime-tracker.db';

function project_root(): string
{
    return dirname(__DIR__);
}

function default_db_path(): string
{
    return project_root() . '/' . DEFAULT_DB_RELATIVE_PATH;
}

function db_path(): string
{
    $env = getenv('WORKTIME_DB');
    if ($env === false || $env === '') {
        return default_db_path();
    }
    return str_starts_with($env, '/') ? $env : project_root() . '/' . $env;
}

// Ścieżka znormalizowana przez realpath() katalogu — plik nie musi istnieć (np. przed init.php).
function normalize_db_path(string $path): string
{
    $dir = realpath(dirname($path));
    return ($dir === false ? dirname($path) : $dir) . '/' . basename($path);
}

function is_alternate_db(): bool
{
    return normalize_db_path(db_path()) !== normalize_db_path(default_db_path());
}
