<?php
// Parser plików JSON Lines — format importu sesji pracy.
// Każda niepusta linia pliku to jeden obiekt JSON opisujący jeden dzień.
//
// Format dnia:
//   {"date": "YYYY-MM-DD", "sessions": [...], "special": "...", "note": "..."}
//
// Warianty sesji:
//   {"type": "office"|"home"|"conference", "start": "HH:MM", "end": "HH:MM"}
//   {"type": "home", "minutes": 120}
//   {"type": "home", "hours": 2}
//
// Zwracana struktura jest kompatybilna z txt_parse_file() / csv_parse_file():
//   ['days' => [...], 'errors' => [...]]
// gdzie każdy element 'days' to:
//   ['date'=>'YYYY-MM-DD', 'sessions'=>[...], 'special'=>string|null,
//    'special_note'=>string|null, 'flags'=>[...]]

require_once __DIR__ . '/txt_parser.php'; // normalize_time(), time_diff_minutes()

const JSONL_VALID_TYPES   = ['office', 'home', 'conference'];
const JSONL_VALID_SPECIAL = ['L4', 'overtime_taken', 'holiday', 'day_off', 'vacation', 'info'];

function jsonl_parse_file(string $content): array
{
    $days   = [];
    $errors = [];
    $lines  = preg_split('/\r?\n/', trim($content));

    foreach ($lines as $line_no => $raw) {
        $line = trim($raw);
        if ($line === '') {
            continue;
        }

        $obj = json_decode($line, true);
        if (!is_array($obj)) {
            $errors[] = sprintf('Linia %d: nieprawidłowy JSON — %s', $line_no + 1, json_last_error_msg());
            continue;
        }

        $day = jsonl_parse_day($obj, $line_no + 1, $errors);
        if ($day !== null) {
            $days[] = $day;
        }
    }

    return ['days' => $days, 'errors' => $errors];
}

function jsonl_parse_day(array $obj, int $line_no, array &$errors): ?array
{
    if (empty($obj['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $obj['date'])) {
        $errors[] = sprintf('Linia %d: brak lub nieprawidłowe pole "date" (wymagane YYYY-MM-DD)', $line_no);
        return null;
    }

    $date         = $obj['date'];
    $special      = null;
    $special_note = null;
    $sessions     = [];
    $flags        = [];

    if (isset($obj['special'])) {
        if (!in_array($obj['special'], JSONL_VALID_SPECIAL, true)) {
            $errors[] = sprintf('Linia %d (%s): nieznany typ dnia specjalnego "%s" — pominięto', $line_no, $date, $obj['special']);
        } else {
            $special = $obj['special'];
        }
    }

    if (isset($obj['note']) && is_string($obj['note']) && $obj['note'] !== '') {
        $special_note = $obj['note'];
    }

    if (isset($obj['sessions'])) {
        if (!is_array($obj['sessions'])) {
            $errors[] = sprintf('Linia %d (%s): pole "sessions" musi być tablicą', $line_no, $date);
        } else {
            foreach ($obj['sessions'] as $idx => $s) {
                $session = jsonl_parse_session($s);
                if ($session === null) {
                    $errors[] = sprintf('Linia %d (%s): sesja #%d jest nieprawidłowa — pominięto', $line_no, $date, $idx + 1);
                    continue;
                }
                $sessions[] = $session;
                $flags      = array_merge($flags, $session['flags']);
            }
        }
    }

    if (empty($sessions) && $special === null) {
        return null;
    }

    return compact('date', 'sessions', 'special', 'special_note', 'flags');
}

function jsonl_parse_session(mixed $s): ?array
{
    if (!is_array($s)) {
        return null;
    }

    $raw_type = $s['type'] ?? null;
    if (!is_string($raw_type) || !in_array($raw_type, JSONL_VALID_TYPES, true)) {
        return null;
    }

    $type  = $raw_type === 'conference' ? 'office' : $raw_type;
    $notes = $raw_type === 'conference' ? 'Conference' : null;
    $flags = [];

    // Wariant z godzinami
    if (isset($s['start'], $s['end'])) {
        if (!is_string($s['start']) || !is_string($s['end'])) {
            return null;
        }
        if (!preg_match('/^\d{1,2}:\d{2}$/', $s['start']) || !preg_match('/^\d{1,2}:\d{2}$/', $s['end'])) {
            return null;
        }
        $start_time = normalize_time($s['start']);
        $end_time   = normalize_time($s['end']);
        $duration   = time_diff_minutes($start_time, $end_time);
        if ($duration <= 0) {
            return null;
        }
        return compact('type', 'notes', 'start_time', 'end_time', 'duration', 'flags');
    }

    // Wariant z minutami
    if (isset($s['minutes'])) {
        $duration = (int) $s['minutes'];
        if ($duration <= 0) {
            return null;
        }
        return compact('type', 'notes', 'flags') + ['start_time' => null, 'end_time' => null, 'duration' => $duration];
    }

    // Wariant z godzinami (ułamkowymi)
    if (isset($s['hours'])) {
        $duration = (int) round((float) $s['hours'] * 60);
        if ($duration <= 0) {
            return null;
        }
        return compact('type', 'notes', 'flags') + ['start_time' => null, 'end_time' => null, 'duration' => $duration];
    }

    return null;
}
