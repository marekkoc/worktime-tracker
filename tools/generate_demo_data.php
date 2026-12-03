<?php
// Generator fikcyjnych danych demo (do publicznego repo, zrzutów ekranu i testów).
// Buduje 3 miesiące (2026-01..2026-03) w bazie SQLite w pamięci i zapisuje je funkcjami
// eksportu aplikacji do TXT/CSV/JSONL — dokładnie te same formaty, co eksport z UI.
// Prawdziwa baza data/worktime-tracker.db NIE jest używana.
// Stałe ziarno losowania = przy każdym uruchomieniu identyczny wynik.
//
// Użycie: php tools/generate_demo_data.php [katalog_wyjściowy]   (domyślnie data/demo/)
//
// Created: 2026.12.03
// Updated: 2026.12.03

require_once __DIR__ . '/../parser/report_helpers.php';
require_once __DIR__ . '/../parser/export_helpers.php';

// Zdefiniowane w api.php, którego nie można tu dołączyć (uruchamia routing API).
if (!defined('WEEKDAY_LABELS')) {
    define('WEEKDAY_LABELS', [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']);
}

const DEMO_SEED   = 20260101;
const DEMO_MONTHS = ['2026-01', '2026-02', '2026-03'];

// Dni specjalne: data => [typ, notatka]. Pokrywają wszystkie typy z special_days.
const DEMO_SPECIAL_DAYS = [
    '2026-01-01' => ['holiday', "New Year's Day"],
    '2026-01-02' => ['day_off', 'Bridge day'],
    '2026-01-06' => ['holiday', 'Epiphany'],
    '2026-02-09' => ['L4', null],
    '2026-02-10' => ['L4', null],
    '2026-02-11' => ['L4', null],
    '2026-02-12' => ['L4', null],
    '2026-02-13' => ['L4', null],
    '2026-02-20' => ['info', 'Team offsite'],
    '2026-03-06' => ['overtime_taken', null],
    '2026-03-16' => ['vacation', null],
    '2026-03-17' => ['vacation', null],
    '2026-03-18' => ['vacation', null],
    '2026-03-19' => ['vacation', null],
    '2026-03-20' => ['vacation', null],
    '2026-03-30' => ['overtime_taken', null],
];

// Sesje ustalone ręcznie (zastępują losowe): data => lista [typ, start, koniec, minuty, notatka].
// Pokazują przypadki brzegowe: konferencja bez/z godzinami, praca w L4, praca w weekend,
// sesja domowa bez godzin.
const DEMO_FIXED_SESSIONS = [
    '2026-01-17' => [['home', '10:00', '13:00', null, null]],
    '2026-01-21' => [['office', null, null, 450, 'Conference']],
    '2026-02-11' => [['home', '10:00', '11:30', null, null]],
    '2026-02-22' => [['home', null, null, 120, null]],
    '2026-03-11' => [['office', '09:00', '17:30', null, 'Conference']],
];

// Minuty od północy -> "HH:MM".
function minutes_to_clock(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

// Losowa wartość z przedziału [min, max] z krokiem (np. co 5 minut).
function random_step(int $min, int $max, int $step): int
{
    return $min + $step * mt_rand(0, intdiv($max - $min, $step));
}

// Sesja z godzinami: [typ, start, koniec, minuty, notatka].
function timed_session(string $type, int $start, int $duration): array
{
    return [$type, minutes_to_clock($start), minutes_to_clock($start + $duration), $duration, null];
}

// Losowe sesje zwykłego dnia roboczego: biuro albo cały dzień w domu,
// czasem dodatkowa sesja domowa bez godzin (wieczorem).
function random_workday_sessions(): array
{
    $sessions = [];

    if (mt_rand(1, 100) <= 20) {
        $sessions[] = timed_session('home', random_step(480, 570, 5), random_step(420, 480, 5));
    } else {
        $sessions[] = timed_session('office', random_step(450, 570, 5), random_step(420, 570, 5));
    }

    $extra = mt_rand(1, 100);
    if ($extra <= 12) {
        $sessions[] = ['home', null, null, 120, null];
    } elseif ($extra <= 20) {
        $sessions[] = ['home', null, null, 60, null];
    }

    return $sessions;
}

// Sesje dla jednej daty: ustalone ręcznie, losowe (dzień roboczy) albo brak.
function sessions_for_date(string $date): array
{
    if (isset(DEMO_FIXED_SESSIONS[$date])) {
        return DEMO_FIXED_SESSIONS[$date];
    }

    $isWeekend = (int) (new DateTime($date))->format('N') > 5;
    $special   = DEMO_SPECIAL_DAYS[$date][0] ?? null;
    if ($isWeekend || in_array($special, NORM_REDUCING_TYPES, true)) {
        return [];
    }

    return random_workday_sessions();
}

// Baza w pamięci ze schematem aplikacji (data/init.sql).
function create_memory_db(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec(file_get_contents(__DIR__ . '/../data/init.sql'));
    return $db;
}

// Wypełnia bazę danymi demo; zwraca liczbę wstawionych sesji.
function fill_demo_db(PDO $db): int
{
    $insertSession = $db->prepare(
        "INSERT INTO sessions (date, type, start_time, end_time, duration, notes, source)
         VALUES (?, ?, ?, ?, ?, ?, 'demo')"
    );
    $insertSpecial = $db->prepare("INSERT INTO special_days (date, type, notes) VALUES (?, ?, ?)");

    foreach (DEMO_SPECIAL_DAYS as $date => [$type, $notes]) {
        $insertSpecial->execute([$date, $type, $notes]);
    }

    $count = 0;
    foreach (DEMO_MONTHS as $month) {
        foreach (all_dates_in_month($month) as $date) {
            foreach (sessions_for_date($date) as [$type, $start, $end, $duration, $notes]) {
                if ($duration === null) {
                    $duration = time_diff_minutes_simple($start, $end);
                }
                $insertSession->execute([$date, $type, $start, $end, $duration, $notes]);
                $count++;
            }
        }
    }

    return $count;
}

// Różnica "HH:MM" - "HH:MM" w minutach (bez zależności od parsera TXT).
function time_diff_minutes_simple(string $start, string $end): int
{
    [$sh, $sm] = array_map('intval', explode(':', $start));
    [$eh, $em] = array_map('intval', explode(':', $end));
    return ($eh * 60 + $em) - ($sh * 60 + $sm);
}

// Zapisuje jeden plik i wypisuje jego ścieżkę.
function write_output(string $path, string $content): void
{
    if (file_put_contents($path, $content) === false) {
        fwrite(STDERR, "Błąd zapisu: $path\n");
        exit(1);
    }
    echo "  $path\n";
}

$outDir = $argv[1] ?? __DIR__ . '/../data/demo';
if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "Nie można utworzyć katalogu: $outDir\n");
    exit(1);
}
$outDir = realpath($outDir);

mt_srand(DEMO_SEED);
$db    = create_memory_db();
$count = fill_demo_db($db);

echo "Wygenerowano $count sesji demo. Pliki:\n";
foreach (DEMO_MONTHS as $month) {
    $base = $outDir . '/demo-' . str_replace('-', '', $month);
    write_output("$base.txt", export_month_to_txt($db, $month));
    write_output("$base.csv", export_month_to_csv($db, $month));
    write_output("$base.jsonl", export_month_to_jsonl($db, $month));
}
