<?php
// Parser plików TXT — obsługuje format historyczny i format bieżący (od 06.2026)
//
// Obsługiwane linie sesji:
//   [B] HH:MM - HH:MM (XXX min)   — biuro, z godzinami (minuty w nawiasie opcjonalne)
//   [D] HH:MM - HH:MM (XXX min)   — dom, z godzinami
//   [D] 2h / [D] 2g                — dom, bez godzin → wartość podana ("g" = godziny, alias "h")
//   [K] HH:MM - HH:MM              — konferencja, z godzinami (zapisywana jako biuro + notatka "Conference")
//   [K]                            — konferencja, bez godzin → cały dzień (450 min), notatka "Conference"
//   HH:MM - HH:MM                  — brak etykiety = domyślnie biuro
//   [OD] wolne-Odbiór nadgodzin    — odbiór nadgodzin
//   [W]                            — dzień wolny (odejmuje od normy)
//   [S]                            — święto (odejmuje od normy)
//   [U]                            — urlop (odejmuje od normy)
//
// Linia daty — wszystko co nie jest linią sesji i nie jest puste. Obsługiwane formaty:
//   "2026.06.01"  (nowy format, sama data, bez dnia tygodnia)
//   "Poniedziałek, 2 marca"  |  "Piątek 27.03"  |  "2026-03-27"  |  "27.03"

function txt_parse_file(string $content, string $year): array
{
    $blocks  = split_into_blocks($content);
    $results = [];

    foreach ($blocks as $block) {
        $day = parse_block($block, $year);
        if ($day !== null) {
            $results[] = $day;
        }
    }

    return $results;
}

// Zwraca tablicę bloków — każdy blok to tablica niepustych linii.
function split_into_blocks(string $content): array
{
    $lines   = preg_split('/\r?\n/', $content);
    $blocks  = [];
    $current = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            if (!empty($current)) {
                $blocks[] = $current;
                $current  = [];
            }
        } else {
            $current[] = $line;
        }
    }
    if (!empty($current)) {
        $blocks[] = $current;
    }

    return $blocks;
}

// Przetwarza jeden blok linii → rekord dnia lub null.
function parse_block(array $lines, string $year): ?array
{
    $date          = null;
    $session_lines = [];
    $special       = null;

    foreach ($lines as $line) {
        if (preg_match('/^\[OD\]/i', $line)) {
            $special = 'overtime_taken';
            continue;
        }

        if (preg_match('/^\[L4\]/i', $line)) {
            $special = 'L4';
            continue;
        }

        if (preg_match('/^\[W\]/i', $line)) {
            $special = 'day_off';
            continue;
        }

        if (preg_match('/^\[S\]/i', $line)) {
            $special = 'holiday';
            continue;
        }

        if (preg_match('/^\[U\]/i', $line)) {
            $special = 'vacation';
            continue;
        }

        if (preg_match('/^\[(B|D|K)\]/i', $line)) {
            $session_lines[] = $line;
            continue;
        }

        // Spróbuj jako datę
        $parsed = parse_date_line($line, $year);
        if ($parsed !== null) {
            $date = $parsed;
            continue;
        }

        // Linia bez etykiety [B]/[D]/[K], ale wygląda na zapis sesji → domyślnie biuro
        if (looks_like_session_content($line)) {
            $session_lines[] = $line;
            continue;
        }
        // Inne nierozpoznane linie (nagłówki, komentarze) — ignoruj
    }

    if ($date === null) {
        return null;
    }

    // Blok z samym OD/L4 i bez sesji — OK, to dzień specjalny
    if (empty($session_lines) && $special === null) {
        return null;
    }

    $sessions = [];
    $flags    = [];

    foreach ($session_lines as $line) {
        $session = parse_session_line($line);
        if ($session !== null) {
            $sessions[] = $session;
            $flags      = array_merge($flags, $session['flags']);
        }
    }

    return [
        'date'     => $date,
        'sessions' => $sessions,
        'special'  => $special,
        'flags'    => $flags,
    ];
}

// Sprawdza, czy linia bez etykiety [B]/[D]/[K] wygląda na zapis sesji
// (przedział godzin albo sam czas trwania), a nie np. nagłówek czy komentarz.
function looks_like_session_content(string $line): bool
{
    if (preg_match('/\d{1,2}:\d{2}\s*[-–]\s*\d{1,2}:\d{2}/', $line)) {
        return true;
    }
    if (preg_match('/^\+?\s*\d+(?:[.,]\d+)?\s*[hg]\b/i', $line)) {
        return true;
    }
    if (preg_match('/^\+?\s*\d+\s*min\b/i', $line)) {
        return true;
    }
    return false;
}

// Parsuje linię sesji [B]/[D]/[K] (lub bez etykiety = biuro) → array lub null.
function parse_session_line(string $line): ?array
{
    $type  = 'office';
    $notes = null;
    $flags = [];

    if (preg_match('/^\[B\]\s*/i', $line)) {
        $type = 'office';
        $line = preg_replace('/^\[B\]\s*/i', '', $line);
    } elseif (preg_match('/^\[D\]\s*/i', $line)) {
        $type = 'home';
        $line = preg_replace('/^\[D\]\s*/i', '', $line);
    } elseif (preg_match('/^\[K\]\s*/i', $line)) {
        // Konferencja nie jest osobnym typem sesji — biuro + notatka.
        $type  = 'office';
        $notes = 'Conference';
        $line  = preg_replace('/^\[K\]\s*/i', '', $line);
    }

    $line = trim($line);

    // [K] bez podanych godzin = przyjmij cały dzień pracy (450 min)
    if ($notes === 'Conference' && !preg_match('/\d{1,2}:\d{2}\s*[-–]\s*\d{1,2}:\d{2}/', $line)) {
        $flags[] = 'FULL_DAY_ASSUMED';
        return compact('type', 'notes', 'flags') + ['start_time' => null, 'end_time' => null, 'duration' => 450];
    }

    // Tylko czas trwania: "2h"/"2g", "1.5h", "1,5h", "90min", "90 min" ("g" = godziny, alias "h")
    if (preg_match('/^(\d+(?:[.,]\d+)?)\s*[hg]$/i', $line, $m)) {
        $hours    = (float) str_replace(',', '.', $m[1]);
        $duration = (int) round($hours * 60);
        $flags[]  = 'CALCULATED';
        return compact('type', 'notes', 'flags') + ['start_time' => null, 'end_time' => null, 'duration' => $duration];
    }
    if (preg_match('/^(\d+)\s*min$/i', $line, $m)) {
        $flags[] = 'CALCULATED';
        return compact('type', 'notes', 'flags') + ['start_time' => null, 'end_time' => null, 'duration' => (int)$m[1]];
    }

    // Linia z godzinami: HH:MM - HH:MM [...] (XXX min) [...]
    $start_time = null;
    $end_time   = null;
    $duration   = null;

    // Minuty w nawiasach = źródło prawdy
    if (preg_match('/\((\d+)\s*mi?n/i', $line, $m)) {
        $duration = (int) $m[1];
    }

    // Wyciągnij godziny startową i końcową
    if (preg_match('/(\d{1,2}:\d{2})\s*[-–]\s*(\d{1,2}:\d{2})/', $line, $m)) {
        $start_time = normalize_time($m[1]);
        $end_time   = normalize_time($m[2]);

        if ($duration === null) {
            $duration = time_diff_minutes($start_time, $end_time);
            $flags[]  = 'CALCULATED';
        } else {
            $calc = time_diff_minutes($start_time, $end_time);
            if (abs($calc - $duration) > 1) {
                $flags[] = sprintf('CHECK(calc=%d,txt=%d)', $calc, $duration);
            }
        }
    }

    if ($duration === null) {
        return null;
    }

    return compact('type', 'notes', 'start_time', 'end_time', 'duration', 'flags');
}

// Parsuje linię daty → 'YYYY-MM-DD' lub null.
function parse_date_line(string $line, string $year): ?string
{
    static $months = [
        'stycznia'     => '01', 'lutego'    => '02', 'marca'      => '03',
        'kwietnia'     => '04', 'maja'      => '05', 'czerwca'    => '06',
        'lipca'        => '07', 'sierpnia'  => '08', 'września'   => '09',
        'października' => '10', 'listopada' => '11', 'grudnia'    => '12',
    ];

    // Format nowy: "2026.06.01" — sama data, rok-miesiąc-dzień. Sprawdzane
    // jako pierwsze, żeby regex DD.MM (poniżej) nie złapał błędnie fragmentu tej daty.
    if (preg_match('/^(\d{4})\.(\d{2})\.(\d{2})\b/', trim($line), $m)) {
        return sprintf('%s-%s-%s', $m[1], $m[2], $m[3]);
    }

    // Format: "Poniedziałek, 2 marca" lub "Piątek 27 marca"
    $day_rx = 'Poniedzia[łl]e?k|Wtorek|[ŚS]rod[ay]|Czwartek|Pi[ąa]tek|Sobota|Niedziela';
    if (preg_match('/(?:' . $day_rx . ')[,\s]+(\d{1,2})\s+([a-zA-ZżźćńółęąśŻŹĆŃÓŁĘĄŚ]+)/ui', $line, $m)) {
        $month_str = mb_strtolower(trim($m[2]), 'UTF-8');
        if (isset($months[$month_str])) {
            return sprintf('%s-%s-%02d', $year, $months[$month_str], (int) $m[1]);
        }
    }

    // Format: "Piątek 27.03" lub "27.03" lub "27.03.2026"
    // Uwaga: nie mylić z godzinami (HH:MM używa dwukropka, nie kropki)
    if (preg_match('/\b(\d{1,2})\.(\d{2})(?:\.(\d{4}))?\b/', $line, $m)) {
        $day   = (int) $m[1];
        $month = (int) $m[2];
        $y     = isset($m[3]) && $m[3] ? $m[3] : $year;
        if ($day >= 1 && $day <= 31 && $month >= 1 && $month <= 12) {
            return sprintf('%s-%02d-%02d', $y, $month, $day);
        }
    }

    // Format ISO: "2026-03-27"
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($line), $m)) {
        return "$m[1]-$m[2]-$m[3]";
    }

    return null;
}

function normalize_time(string $time): string
{
    [$h, $m] = explode(':', $time);
    return sprintf('%02d:%02d', (int) $h, (int) $m);
}

function time_diff_minutes(string $start, string $end): int
{
    [$sh, $sm] = explode(':', $start);
    [$eh, $em] = explode(':', $end);
    return ((int) $eh * 60 + (int) $em) - ((int) $sh * 60 + (int) $sm);
}
