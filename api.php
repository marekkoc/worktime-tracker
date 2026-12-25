<?php
// REST API — cała logika zapisu/odczytu sesji. Wywoływane jako api.php/<ścieżka>,
// np. POST api.php/sessions/start, GET api.php/sessions?date=2026-06-01
//
// Endpointy zaimplementowane w tym pliku:
//   GET    sessions?date=YYYY-MM-DD
//   GET    sessions?month=YYYY-MM
//   POST   sessions/start   {"type":"office"|"home","start_time"?:"HH:MM"}
//   POST   sessions/stop    {"id":N,"end_time"?:"HH:MM"}
//   POST   sessions         {"date","type","start_time"?,"end_time"?,"duration"?,"notes"?}
//   PUT    sessions/{id}    pola jak wyżej, tylko podane są aktualizowane
//   DELETE sessions/{id}
//   POST   import/txt       multipart: file=<plik.txt>, year_month?="YYYY-MM" (override)
//   POST   import/csv       multipart: file=<plik.csv>, year_month?="YYYY-MM" (override)
//   POST   import/jsonl     multipart: file=<plik.jsonl>
//   GET    reports/month?month=YYYY-MM
//   GET    reports/week?week=YYYY-Www
//   GET    reports/stats     statystyki overtime narastające, miesiąc po miesiącu
//   GET    reports/balance   saldo bieżącego miesiąca do wczoraj + dziś + pula nadgodzin
//   GET    special_days?month=YYYY-MM
//   POST   special_days     {"date","type","notes"?}
//   PUT    special_days/{date}   pola jak wyżej (date w ścieżce), tylko podane są aktualizowane
//   DELETE special_days/{date}
//   POST   special_days/{date}/export-gcal  eksportuj dzień specjalny jako zdarzenie Google Calendar (nie dla type='info')
//   GET    export/txt?month=YYYY-MM   eksport miesiąca do pliku TXT (nowy format z nawiasami)
//   GET    export/csv?month=YYYY-MM   eksport miesiąca do pliku CSV (jak data/demo/, bez sekcji SUMMARY)
//   GET    export/jsonl?month=YYYY-MM eksport miesiąca do pliku JSON Lines
//   GET    backup/db                  pobierz kopię całej bazy SQLite (spójny snapshot, VACUUM INTO)
//   POST   sessions/{id}/export-gcal  eksportuj jedną sesję jako zdarzenie Google Calendar

declare(strict_types=1);

// Prefiks nazwy pliku eksportu — zmień tu przy zmianie nazwy aplikacji.
const APP_EXPORT_PREFIX = 'worktime-tracker';

require_once __DIR__ . '/parser/db_path.php';
require_once __DIR__ . '/parser/txt_parser.php'; // reuse: normalize_time(), time_diff_minutes()
require_once __DIR__ . '/parser/csv_parser.php';
require_once __DIR__ . '/parser/jsonl_parser.php';
require_once __DIR__ . '/parser/import_helpers.php';
require_once __DIR__ . '/parser/report_helpers.php';
require_once __DIR__ . '/parser/export_helpers.php';
require_once __DIR__ . '/parser/gcal_helpers.php';

header('Content-Type: application/json; charset=utf-8');

const SESSION_TYPES = ['office', 'home'];
const SPECIAL_DAY_TYPES = ['L4', 'holiday', 'day_off', 'vacation', 'overtime_taken', 'info'];

function respond_ok($data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode(['status' => 'ok', 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function respond_error(string $message, int $code = 400): never
{
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function get_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond_error('Nieprawidłowy JSON w treści żądania.');
    }
    return $data;
}

function is_valid_date(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
        return false;
    }
    // Odrzuca literówki w roku (np. 0009-09-19 z pola daty) i nieistniejące daty (np. 2026-02-30)
    $year = (int) $m[1];
    return $year >= 2000 && $year <= 2100 && checkdate((int) $m[2], (int) $m[3], $year);
}

function is_valid_month(string $month): bool
{
    return (bool) preg_match('/^\d{4}-\d{2}$/', $month);
}

function is_valid_time(string $time): bool
{
    return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time);
}

function db(): PDO
{
    static $db = null;
    if ($db === null) {
        $db_path = db_path();
        if (!file_exists($db_path)) {
            respond_error('Baza nie istnieje. Uruchom najpierw: php init.php', 500);
        }
        $db = new PDO('sqlite:' . $db_path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $db;
}

// Liczy duration z różnicy godzin, jeśli oba podane; inaczej zwraca null.
function compute_duration(?string $start, ?string $end): ?int
{
    if ($start === null || $end === null) {
        return null;
    }
    return time_diff_minutes(normalize_time($start), normalize_time($end));
}

// Sprawdza, że koniec jest później niż start, gdy oba podane.
function validate_time_order(?string $start, ?string $end): void
{
    if ($start !== null && $end !== null
        && time_diff_minutes(normalize_time($start), normalize_time($end)) <= 0
    ) {
        respond_error('Czas zakończenia musi być późniejszy niż czas początku.');
    }
}

function find_session(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

// --- GET sessions ---

function action_get_sessions(): void
{
    $date  = $_GET['date']  ?? null;
    $month = $_GET['month'] ?? null;

    if ($date !== null) {
        if (!is_valid_date($date)) {
            respond_error('Nieprawidłowy format daty, wymagany YYYY-MM-DD.');
        }
        $stmt = db()->prepare('SELECT * FROM sessions WHERE date = :date ORDER BY start_time IS NULL, start_time');
        $stmt->execute([':date' => $date]);
    } elseif ($month !== null) {
        if (!is_valid_month($month)) {
            respond_error('Nieprawidłowy format miesiąca, wymagany YYYY-MM.');
        }
        $stmt = db()->prepare("SELECT * FROM sessions WHERE date LIKE :month ORDER BY date, start_time IS NULL, start_time");
        $stmt->execute([':month' => $month . '-%']);
    } else {
        respond_error('Wymagany parametr "date" lub "month".');
    }

    respond_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
}

// --- POST sessions/start ---

function action_start_session(): void
{
    $body = get_json_body();
    $type = $body['type'] ?? null;

    if (!in_array($type, SESSION_TYPES, true)) {
        respond_error('Pole "type" musi być jednym z: ' . implode(', ', SESSION_TYPES) . '.');
    }

    $start_time = $body['start_time'] ?? date('H:i');
    if (!is_valid_time($start_time)) {
        respond_error('Nieprawidłowy format "start_time", wymagany HH:MM.');
    }

    $open = db()->query('SELECT id FROM sessions WHERE end_time IS NULL AND start_time IS NOT NULL')->fetch();
    if ($open !== false) {
        respond_error('Jest już otwarta sesja (id=' . $open['id'] . '). Zatrzymaj ją przed rozpoczęciem nowej.', 409);
    }

    $stmt = db()->prepare(
        'INSERT INTO sessions (date, type, start_time, end_time, duration, source)
         VALUES (:date, :type, :start_time, NULL, NULL, :source)'
    );
    $stmt->execute([
        ':date'       => date('Y-m-d'),
        ':type'       => $type,
        ':start_time' => $start_time,
        ':source'     => 'manual',
    ]);

    respond_ok(find_session((int) db()->lastInsertId()), 201);
}

// --- POST sessions/stop ---

function action_stop_session(): void
{
    $body = get_json_body();
    $id   = $body['id'] ?? null;

    if (!is_int($id) && !ctype_digit((string) $id)) {
        respond_error('Wymagane pole "id".');
    }
    $id = (int) $id;

    $session = find_session($id);
    if ($session === null) {
        respond_error('Sesja nie istnieje.', 404);
    }
    if ($session['end_time'] !== null) {
        respond_error('Sesja jest już zamknięta.', 409);
    }

    $end_time = $body['end_time'] ?? date('H:i');
    if (!is_valid_time($end_time)) {
        respond_error('Nieprawidłowy format "end_time", wymagany HH:MM.');
    }
    validate_time_order($session['start_time'], $end_time);

    $duration = compute_duration($session['start_time'], $end_time);

    $stmt = db()->prepare('UPDATE sessions SET end_time = :end_time, duration = :duration WHERE id = :id');
    $stmt->execute([':end_time' => $end_time, ':duration' => $duration, ':id' => $id]);

    respond_ok(find_session($id));
}

// --- POST sessions (ręczny wpis) ---

function action_create_session(): void
{
    $body = get_json_body();

    $date = $body['date'] ?? null;
    $type = $body['type'] ?? null;
    if (!is_string($date) || !is_valid_date($date)) {
        respond_error('Wymagane pole "date" w formacie YYYY-MM-DD.');
    }
    if (!in_array($type, SESSION_TYPES, true)) {
        respond_error('Pole "type" musi być jednym z: ' . implode(', ', SESSION_TYPES) . '.');
    }

    $start_time = $body['start_time'] ?? null;
    $end_time   = $body['end_time'] ?? null;
    foreach (['start_time' => $start_time, 'end_time' => $end_time] as $field => $value) {
        if ($value !== null && !is_valid_time($value)) {
            respond_error("Nieprawidłowy format \"$field\", wymagany HH:MM.");
        }
    }

    validate_time_order($start_time, $end_time);

    $duration = $body['duration'] ?? compute_duration($start_time, $end_time);
    if ($duration === null) {
        respond_error('Podaj "duration" albo parę "start_time"/"end_time".');
    }

    $stmt = db()->prepare(
        'INSERT INTO sessions (date, type, start_time, end_time, duration, notes, source)
         VALUES (:date, :type, :start_time, :end_time, :duration, :notes, :source)'
    );
    $stmt->execute([
        ':date'       => $date,
        ':type'       => $type,
        ':start_time' => $start_time,
        ':end_time'   => $end_time,
        ':duration'   => $duration,
        ':notes'      => $body['notes'] ?? null,
        ':source'     => 'manual',
    ]);

    respond_ok(find_session((int) db()->lastInsertId()), 201);
}

// --- PUT sessions/{id} ---

function action_update_session(int $id): void
{
    $session = find_session($id);
    if ($session === null) {
        respond_error('Sesja nie istnieje.', 404);
    }

    $body = get_json_body();

    $fields = ['date', 'type', 'start_time', 'end_time', 'duration', 'notes'];
    $updates = [];
    foreach ($fields as $field) {
        if (array_key_exists($field, $body)) {
            $updates[$field] = $body[$field];
        }
    }

    if (isset($updates['date']) && !is_valid_date($updates['date'])) {
        respond_error('Nieprawidłowy format "date", wymagany YYYY-MM-DD.');
    }
    if (isset($updates['type']) && !in_array($updates['type'], SESSION_TYPES, true)) {
        respond_error('Pole "type" musi być jednym z: ' . implode(', ', SESSION_TYPES) . '.');
    }
    foreach (['start_time', 'end_time'] as $field) {
        if (isset($updates[$field]) && !is_valid_time($updates[$field])) {
            respond_error("Nieprawidłowy format \"$field\", wymagany HH:MM.");
        }
    }

    // Jeśli podano nowe godziny, a nie podano wprost "duration" — przelicz.
    if (array_key_exists('start_time', $updates) || array_key_exists('end_time', $updates)) {
        $start = $updates['start_time'] ?? $session['start_time'];
        $end   = $updates['end_time']   ?? $session['end_time'];
        validate_time_order($start, $end);
        if (!array_key_exists('duration', $updates)) {
            $updates['duration'] = compute_duration($start, $end);
        }
    }

    if (empty($updates)) {
        respond_error('Brak pól do aktualizacji.');
    }

    $set = implode(', ', array_map(fn($f) => "$f = :$f", array_keys($updates)));
    $updates['id'] = $id;
    db()->prepare("UPDATE sessions SET $set WHERE id = :id")->execute($updates);

    $result = find_session($id);
    $gcalWarning = sync_session_gcal($result);
    if ($gcalWarning !== null) {
        $result['gcal_warning'] = $gcalWarning;
    }
    respond_ok($result);
}

// Przenosi zmiany wyeksportowanej sesji do jej zdarzenia w Google Calendar. Problem z Google
// nie cofa zapisu w bazie — zwracany jest tylko tekst ostrzeżenia (null = bez problemu).
function sync_session_gcal(array $session): ?string
{
    if ($session['gcal_event_id'] === null) {
        return null;
    }
    if ($session['start_time'] === null || $session['end_time'] === null) {
        return 'Sesja zapisana, ale zdarzenie w Google Calendar pozostało bez zmian: sesja nie ma godziny startu i końca.';
    }
    try {
        $accessToken = gcal_access_token();
        $calendarId  = gcal_ensure_calendar($accessToken);
        gcal_update_session_event($session, $calendarId, $accessToken);
    } catch (Throwable $e) {
        return 'Sesja zapisana, ale nie udało się zaktualizować zdarzenia w Google Calendar: ' . $e->getMessage();
    }
    return null;
}

// --- DELETE sessions/{id} ---

function action_delete_session(int $id): void
{
    $session = find_session($id);
    if ($session === null) {
        respond_error('Sesja nie istnieje.', 404);
    }

    // Sesja była wcześniej wyeksportowana do Google Calendar — usuń też tamto zdarzenie,
    // żeby nie zostawić w kalendarzu "ducha" po lokalnie usuniętej sesji. Problem z Google
    // (np. brak autoryzacji, sieć) nie blokuje usunięcia sesji — tylko ostrzega o tym w
    // odpowiedzi, bo to dane użytkownika i nie powinny zależeć od zewnętrznej usługi.
    $gcalWarning = null;
    if ($session['gcal_event_id'] !== null) {
        try {
            $accessToken = gcal_access_token();
            $calendarId  = gcal_ensure_calendar($accessToken);
            gcal_delete_event($calendarId, $session['gcal_event_id'], $accessToken);
        } catch (Throwable $e) {
            $gcalWarning = 'Sesja usunięta, ale nie udało się usunąć powiązanego zdarzenia w Google Calendar: ' . $e->getMessage();
        }
    }

    db()->prepare('DELETE FROM sessions WHERE id = :id')->execute([':id' => $id]);

    $result = ['deleted' => $id];
    if ($gcalWarning !== null) {
        $result['gcal_warning'] = $gcalWarning;
    }
    respond_ok($result);
}

// --- POST sessions/{id}/export-gcal ---

function action_export_session_gcal(int $id): void
{
    $session = find_session($id);
    if ($session === null) {
        respond_error('Sesja nie istnieje.', 404);
    }
    if ($session['gcal_event_id'] !== null) {
        respond_error('Sesja została już wyeksportowana do Google Calendar.', 409);
    }
    if ($session['start_time'] === null || $session['end_time'] === null) {
        respond_error('Zamknij sesję (godzina startu i końca) przed eksportem do Google Calendar.');
    }

    try {
        $accessToken = gcal_access_token();
        $calendarId  = gcal_ensure_calendar($accessToken);
        $eventId     = gcal_create_session_event($session, $calendarId, $accessToken);
    } catch (Throwable $e) {
        respond_error('Eksport do Google Calendar nie powiódł się: ' . $e->getMessage(), 502);
    }

    db()->prepare('UPDATE sessions SET gcal_event_id = :eid WHERE id = :id')
        ->execute([':eid' => $eventId, ':id' => $id]);

    respond_ok(find_session($id));
}

// --- POST import/txt, POST import/csv ---

// Wyciąga "YYYY" z nazwy pliku w stylu praca-202603.txt
function detect_year_from_filename(string $filename): ?string
{
    return preg_match('/(\d{4})\d{2}/', $filename, $m) ? $m[1] : null;
}

// Wyciąga ["YYYY","MM"] z nazwy pliku w stylu praca-202603.csv
function detect_year_month_from_filename(string $filename): ?array
{
    return preg_match('/(\d{4})(\d{2})/', $filename, $m) ? [$m[1], $m[2]] : null;
}

// Opcjonalne pole formularza "year_month" (YYYY-MM) — nadpisuje wykrywanie z nazwy pliku.
function parse_year_month_field(): ?array
{
    $value = $_POST['year_month'] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (!preg_match('/^(\d{4})-(\d{2})$/', $value, $m)) {
        respond_error('Nieprawidłowy format "year_month", wymagany YYYY-MM.');
    }
    return [$m[1], $m[2]];
}

function get_uploaded_file(): array
{
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        respond_error('Nie przesłano pliku (pole "file").');
    }
    return $_FILES['file'];
}

function action_import_txt(): void
{
    $file     = get_uploaded_file();
    $override = parse_year_month_field();
    $year     = $override[0] ?? detect_year_from_filename($file['name']) ?? date('Y');

    $content = file_get_contents($file['tmp_name']);
    $days    = txt_parse_file($content, $year);

    $stats = insert_parsed_days(db(), $days, 'import_txt');
    respond_ok($stats + ['days' => count($days), 'year_used' => $year], 201);
}

function action_import_jsonl(): void
{
    $file    = get_uploaded_file();
    $content = file_get_contents($file['tmp_name']);
    $result  = jsonl_parse_file($content);

    $stats = insert_parsed_days(db(), $result['days'], 'import_jsonl');
    respond_ok($stats + ['days' => count($result['days']), 'parse_errors' => $result['errors']], 201);
}

function action_import_csv(): void
{
    $file     = get_uploaded_file();
    $override = parse_year_month_field();
    $detected = $override ?? detect_year_month_from_filename($file['name']);

    if ($detected === null) {
        respond_error('Nie można odczytać roku i miesiąca z nazwy pliku — podaj je w polu "Rok i miesiąc".');
    }
    [$year] = $detected;

    $days  = csv_parse_file($file['tmp_name'], $year);
    $stats = insert_parsed_days(db(), $days, 'import_csv');
    respond_ok($stats + ['days' => count($days), 'year_used' => $year], 201);
}

// --- GET export/txt, export/csv ---

function action_export_txt(): void
{
    $month = $_GET['month'] ?? null;
    if (!is_string($month) || !is_valid_month($month)) {
        respond_error('Wymagany parametr "month" w formacie YYYY-MM.');
    }
    $content = export_month_to_txt(db(), $month);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . APP_EXPORT_PREFIX . '-' . $month . '.txt"');
    echo $content;
    exit;
}

function action_export_jsonl(): void
{
    $month = $_GET['month'] ?? null;
    if (!is_string($month) || !is_valid_month($month)) {
        respond_error('Wymagany parametr "month" w formacie YYYY-MM.');
    }
    $content = export_month_to_jsonl(db(), $month);
    header('Content-Type: application/jsonl; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . APP_EXPORT_PREFIX . '-' . $month . '.jsonl"');
    echo $content;
    exit;
}

function action_export_csv(): void
{
    $month = $_GET['month'] ?? null;
    if (!is_string($month) || !is_valid_month($month)) {
        respond_error('Wymagany parametr "month" w formacie YYYY-MM.');
    }
    $content = export_month_to_csv(db(), $month);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . APP_EXPORT_PREFIX . '-' . $month . '.csv"');
    echo $content;
    exit;
}

// --- GET backup/db ---

function action_backup_db(): void
{
    // Backup demo/testowej bazy trafiłby do prawdziwego _backup/ (rotacja, pominięcie dziennej kopii).
    if (is_alternate_db()) {
        respond_error('Backup do _backup/ jest wyłączony dla bazy innej niż domyślna (WORKTIME_DB).');
    }
    $db_path = db_path();
    if (!file_exists($db_path)) {
        respond_error('Baza nie istnieje.', 500);
    }

    // VACUUM INTO daje spójną kopię (point-in-time snapshot), nawet gdyby w tym
    // momencie trwał inny zapis do bazy — bezpieczniejsze niż surowe skopiowanie pliku.
    $tmp_path = $db_path . '.backup-' . uniqid() . '.tmp';
    db()->exec('VACUUM INTO ' . db()->quote($tmp_path));

    // Format z literką "T" (jak w ISO 8601 YYYY-MM-DDThh:mm:ss), bez dwukropków w części
    // czasu — niedozwolone/problematyczne w nazwach plików (m.in. na Windows).
    $filename = 'worktime-tracker-backup-' . date('Y-m-d\THis') . '.db';

    // Zapisz kopię lokalnie w katalogu projektu — to jedyne miejsce zapisu backupu (bez
    // pobierania przez przeglądarkę, żeby nie mieć dwóch kopii tego samego pliku).
    $backup_dir = __DIR__ . '/_backup';
    if (!is_dir($backup_dir)) {
        mkdir($backup_dir);
    }
    rename($tmp_path, $backup_dir . '/' . $filename);

    respond_ok(['filename' => $filename, 'path' => '_backup/' . $filename]);
}

// --- GET/POST/PUT/DELETE special_days ---

function find_special_day(string $date): ?array
{
    $stmt = db()->prepare('SELECT * FROM special_days WHERE date = :date');
    $stmt->execute([':date' => $date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

function action_get_special_days(): void
{
    $month = $_GET['month'] ?? null;
    if (!is_string($month) || !is_valid_month($month)) {
        respond_error('Wymagany parametr "month" w formacie YYYY-MM.');
    }
    $stmt = db()->prepare('SELECT * FROM special_days WHERE date LIKE :month ORDER BY date');
    $stmt->execute([':month' => $month . '-%']);
    respond_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
}

function action_create_special_day(): void
{
    $body = get_json_body();
    $date = $body['date'] ?? null;
    $type = $body['type'] ?? null;

    if (!is_string($date) || !is_valid_date($date)) {
        respond_error('Wymagane pole "date" w formacie YYYY-MM-DD.');
    }
    if (!in_array($type, SPECIAL_DAY_TYPES, true)) {
        respond_error('Pole "type" musi być jednym z: ' . implode(', ', SPECIAL_DAY_TYPES) . '.');
    }
    if (find_special_day($date) !== null) {
        respond_error('Dzień specjalny dla tej daty już istnieje — użyj edycji.', 409);
    }

    db()->prepare('INSERT INTO special_days (date, type, notes) VALUES (:date, :type, :notes)')
        ->execute([':date' => $date, ':type' => $type, ':notes' => $body['notes'] ?? null]);

    respond_ok(find_special_day($date), 201);
}

function action_update_special_day(string $date): void
{
    if (find_special_day($date) === null) {
        respond_error('Dzień specjalny nie istnieje.', 404);
    }

    $body    = get_json_body();
    $updates = [];
    if (array_key_exists('type', $body)) {
        if (!in_array($body['type'], SPECIAL_DAY_TYPES, true)) {
            respond_error('Pole "type" musi być jednym z: ' . implode(', ', SPECIAL_DAY_TYPES) . '.');
        }
        $updates['type'] = $body['type'];
    }
    if (array_key_exists('notes', $body)) {
        $updates['notes'] = $body['notes'];
    }
    if (empty($updates)) {
        respond_error('Brak pól do aktualizacji.');
    }

    $set = implode(', ', array_map(fn($f) => "$f = :$f", array_keys($updates)));
    $updates['date'] = $date;
    db()->prepare("UPDATE special_days SET $set WHERE date = :date")->execute($updates);

    $result = find_special_day($date);
    $gcalWarning = sync_special_day_gcal($result);
    if ($gcalWarning !== null) {
        $result['gcal_warning'] = $gcalWarning;
    }
    respond_ok($result);
}

// Odpowiednik sync_session_gcal() dla dnia specjalnego (null = bez problemu).
function sync_special_day_gcal(array $special): ?string
{
    if ($special['gcal_event_id'] === null) {
        return null;
    }
    if ($special['type'] === 'info') {
        return 'Dzień specjalny zapisany, ale zdarzenie w Google Calendar pozostało bez zmian: typ "info" nie jest eksportowany.';
    }
    try {
        $accessToken = gcal_access_token();
        $calendarId  = gcal_ensure_calendar($accessToken);
        gcal_update_special_day_event($special, $calendarId, $accessToken);
    } catch (Throwable $e) {
        return 'Dzień specjalny zapisany, ale nie udało się zaktualizować zdarzenia w Google Calendar: ' . $e->getMessage();
    }
    return null;
}

function action_delete_special_day(string $date): void
{
    $special = find_special_day($date);
    if ($special === null) {
        respond_error('Dzień specjalny nie istnieje.', 404);
    }

    // Tak jak przy sesjach: usunięcie zdarzenia w Calendar nie blokuje usunięcia lokalnego —
    // problem z Google tylko zwraca ostrzeżenie, nie wstrzymuje usunięcia danych użytkownika.
    $gcalWarning = null;
    if ($special['gcal_event_id'] !== null) {
        try {
            $accessToken = gcal_access_token();
            $calendarId  = gcal_ensure_calendar($accessToken);
            gcal_delete_event($calendarId, $special['gcal_event_id'], $accessToken);
        } catch (Throwable $e) {
            $gcalWarning = 'Dzień specjalny usunięty, ale nie udało się usunąć powiązanego zdarzenia w Google Calendar: ' . $e->getMessage();
        }
    }

    db()->prepare('DELETE FROM special_days WHERE date = :date')->execute([':date' => $date]);

    $result = ['deleted' => $date];
    if ($gcalWarning !== null) {
        $result['gcal_warning'] = $gcalWarning;
    }
    respond_ok($result);
}

// --- POST special_days/{date}/export-gcal ---

function action_export_special_day_gcal(string $date): void
{
    $special = find_special_day($date);
    if ($special === null) {
        respond_error('Dzień specjalny nie istnieje.', 404);
    }
    if ($special['type'] === 'info') {
        respond_error('Dni typu "info" nie są eksportowane do Google Calendar — to czysta adnotacja, bez bloku czasowego.');
    }
    if ($special['gcal_event_id'] !== null) {
        respond_error('Dzień specjalny został już wyeksportowany do Google Calendar.', 409);
    }

    try {
        $accessToken = gcal_access_token();
        $calendarId  = gcal_ensure_calendar($accessToken);
        $eventId     = gcal_create_special_day_event($special, $calendarId, $accessToken);
    } catch (Throwable $e) {
        respond_error('Eksport do Google Calendar nie powiódł się: ' . $e->getMessage(), 502);
    }

    db()->prepare('UPDATE special_days SET gcal_event_id = :eid WHERE date = :date')
        ->execute([':eid' => $eventId, ':date' => $date]);

    respond_ok(find_special_day($date));
}

// --- GET reports/month, reports/week, reports/stats, reports/balance ---

const WEEKDAY_LABELS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

// Buduje jeden wiersz raportu dla daty na podstawie jej sesji i ew. dnia specjalnego.
// $special: null albo ['type' => ..., 'notes' => ...].
function build_day_row(string $date, array $sessions, ?array $special): array
{
    return [
        'date'    => $date,
        'weekday' => WEEKDAY_LABELS[(int) (new DateTime($date))->format('N')],
        'special' => $special,
        'sessions' => $sessions,
        'sums'    => sum_sessions_by_category($sessions),
    ];
}

function action_report_month(): void
{
    $month = $_GET['month'] ?? null;
    if (!is_string($month) || !is_valid_month($month)) {
        respond_error('Wymagany parametr "month" w formacie YYYY-MM.');
    }

    $norm         = compute_month_norm(db(), $month);
    $sessionsByDate = fetch_sessions_grouped_by_date(db(), $month);
    $specialMap   = fetch_special_days_map(db(), $month);
    $weekLabels   = compute_week_labels($month, $specialMap);

    $daily = [];
    $allSessions = [];
    foreach (all_dates_in_month($month) as $date) {
        $sessions = $sessionsByDate[$date] ?? [];
        $allSessions = array_merge($allSessions, $sessions);
        $row = build_day_row($date, $sessions, $specialMap[$date] ?? null);
        $row['week'] = $weekLabels[$date];
        $daily[] = $row;
    }

    $totals = sum_sessions_by_category($allSessions);

    respond_ok([
        'month'           => $month,
        'work_days'       => $norm['work_days'],
        'norma_pelna'     => $norm['norma_pelna'],
        'norma_efektywna' => $norm['norma_efektywna'],
        'special_days'    => $norm['special_days'],
        'overtime_taken_minutes' => $norm['overtime_taken_minutes'],
        'totals'          => $totals,
        'overtime_month'  => $totals['total'] - $norm['norma_efektywna'],
        // Tylko dla bieżącego miesiąca (inaczej null): saldo do wczoraj, dzisiejszy dzień, pula nadgodzin.
        'progress'        => $month === substr(date('Y-m-d'), 0, 7)
            ? compute_current_month_progress(db(), date('Y-m-d'))
            : null,
        'daily'           => $daily,
    ]);
}

function action_report_week(): void
{
    $week = $_GET['week'] ?? null;
    if (!is_string($week) || !preg_match('/^(\d{4})-W(\d{2})$/', $week, $m)) {
        respond_error('Wymagany parametr "week" w formacie YYYY-Www (np. 2026-W24).');
    }

    $monday = new DateTime();
    $monday->setISODate((int) $m[1], (int) $m[2], 1);

    $dates = [];
    for ($i = 0; $i < 7; $i++) {
        $dates[] = (clone $monday)->modify("+$i days")->format('Y-m-d');
    }

    $placeholders = implode(',', array_fill(0, 7, '?'));
    $stmt = db()->prepare("SELECT * FROM sessions WHERE date IN ($placeholders) ORDER BY date, start_time IS NULL, start_time");
    $stmt->execute($dates);
    $sessionsByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sessionsByDate[$row['date']][] = $row;
    }

    $stmt = db()->prepare("SELECT date, type, notes, gcal_event_id FROM special_days WHERE date IN ($placeholders)");
    $stmt->execute($dates);
    $specialMap = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $specialMap[$row['date']] = ['type' => $row['type'], 'notes' => $row['notes'], 'gcal_event_id' => $row['gcal_event_id']];
    }

    $daily = [];
    $allSessions = [];
    foreach ($dates as $date) {
        $sessions = $sessionsByDate[$date] ?? [];
        $allSessions = array_merge($allSessions, $sessions);
        $daily[] = build_day_row($date, $sessions, $specialMap[$date] ?? null);
    }

    $norm = compute_norm_for_dates($dates, $specialMap);

    respond_ok([
        'week'            => $week,
        'monday'          => $dates[0],
        'sunday'          => $dates[6],
        'norma_pelna'     => $norm['norma_pelna'],
        'norma_efektywna' => $norm['norma_efektywna'],
        'totals'          => sum_sessions_by_category($allSessions),
        // Tylko dla bieżącego tygodnia (inaczej null).
        'progress'        => compute_progress_to_date($dates, $sessionsByDate, $specialMap, date('Y-m-d')),
        'daily'           => $daily,
    ]);
}

function action_report_stats(): void
{
    $cumulative = 0;
    $rows = [];
    foreach (fetch_months_with_data(db()) as $month) {
        $balance = compute_month_balance(db(), $month);
        $norm    = $balance['norm'];
        $cumulative += $balance['month_balance'];

        $rows[] = [
            'month'                   => $month,
            'norma_pelna'             => $norm['norma_pelna'],
            'norma_efektywna'         => $norm['norma_efektywna'],
            'total'                   => $balance['total'],
            'overtime_month'          => $balance['overtime_month'],
            'overtime_taken_minutes'  => $norm['overtime_taken_minutes'],
            'month_balance'           => $balance['month_balance'],
            'cumulative_overtime'     => $cumulative,
            'special_days'            => $norm['special_days'],
        ];
    }

    respond_ok($rows);
}

// Saldo bieżącego miesiąca do dziś + pula nadgodzin — dla ekranu głównego (index.php).
function action_report_balance(): void
{
    respond_ok(compute_current_month_progress(db(), date('Y-m-d')));
}

// --- Routing ---

$method = $_SERVER['REQUEST_METHOD'];
$path   = trim($_SERVER['PATH_INFO'] ?? '', '/');
$parts  = $path === '' ? [] : explode('/', $path);

$resource = $parts[0] ?? null;
$sub      = $parts[1] ?? null;
$action   = $parts[2] ?? null;

if ($resource === 'sessions') {
    if ($method === 'GET' && $sub === null) {
        action_get_sessions();
    } elseif ($method === 'POST' && $sub === 'start') {
        action_start_session();
    } elseif ($method === 'POST' && $sub === 'stop') {
        action_stop_session();
    } elseif ($method === 'POST' && $sub === null) {
        action_create_session();
    } elseif ($method === 'PUT' && $sub !== null && ctype_digit($sub)) {
        action_update_session((int) $sub);
    } elseif ($method === 'DELETE' && $sub !== null && ctype_digit($sub)) {
        action_delete_session((int) $sub);
    } elseif ($method === 'POST' && $sub !== null && ctype_digit($sub) && $action === 'export-gcal') {
        action_export_session_gcal((int) $sub);
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} elseif ($resource === 'special_days') {
    if ($method === 'GET' && $sub === null) {
        action_get_special_days();
    } elseif ($method === 'POST' && $sub === null) {
        action_create_special_day();
    } elseif ($method === 'PUT' && $sub !== null && is_valid_date($sub)) {
        action_update_special_day($sub);
    } elseif ($method === 'DELETE' && $sub !== null && is_valid_date($sub)) {
        action_delete_special_day($sub);
    } elseif ($method === 'POST' && $sub !== null && is_valid_date($sub) && $action === 'export-gcal') {
        action_export_special_day_gcal($sub);
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} elseif ($resource === 'reports') {
    if ($method === 'GET' && $sub === 'month') {
        action_report_month();
    } elseif ($method === 'GET' && $sub === 'week') {
        action_report_week();
    } elseif ($method === 'GET' && $sub === 'stats') {
        action_report_stats();
    } elseif ($method === 'GET' && $sub === 'balance') {
        action_report_balance();
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} elseif ($resource === 'import') {
    if ($method === 'POST' && $sub === 'txt') {
        action_import_txt();
    } elseif ($method === 'POST' && $sub === 'csv') {
        action_import_csv();
    } elseif ($method === 'POST' && $sub === 'jsonl') {
        action_import_jsonl();
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} elseif ($resource === 'export') {
    if ($method === 'GET' && $sub === 'txt') {
        action_export_txt();
    } elseif ($method === 'GET' && $sub === 'csv') {
        action_export_csv();
    } elseif ($method === 'GET' && $sub === 'jsonl') {
        action_export_jsonl();
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} elseif ($resource === 'backup') {
    if ($method === 'GET' && $sub === 'db') {
        action_backup_db();
    } else {
        respond_error('Nieznany endpoint lub metoda: ' . $method . ' /' . $path, 404);
    }
} else {
    respond_error('Nieznany endpoint: /' . $path, 404);
}
