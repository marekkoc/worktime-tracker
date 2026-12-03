<?php
// Eksport danych miesiąca do plików TXT/CSV — odwrotność import_helpers.php.
// Używane przez api.php/export/txt i api.php/export/csv.

// "H:MM" bez wiodącego zera w godzinie (np. 595 -> "9:55", 20 -> "0:20").
function minutes_to_hhmm(int $minutes): string
{
    return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
}

// Usuwa wiodące zero z godziny w zapisie "HH:MM" -> "H:MM" (np. "08:15" -> "8:15"),
// zgodnie ze stylem plików CSV w data/demo/.
function csv_strip_leading_zero(string $hhmm): string
{
    [$h, $m] = explode(':', $hhmm);
    return ((int) $h) . ':' . $m;
}

// Minuty jako liczba godzin bez zbędnych zer (120 -> "2", 90 -> "1.5").
function format_duration_hours(int $minutes): string
{
    $hours = $minutes / 60;
    if ($hours == (int) $hours) {
        return (string) (int) $hours;
    }
    return rtrim(rtrim(sprintf('%.2f', $hours), '0'), '.');
}

// Znaczniki dni specjalnych w formacie TXT. 'info' nie ma odpowiednika —
// parser go nie rozpoznaje, więc nie da się go wyeksportować jako znacznik.
const SPECIAL_DAY_MARKERS = [
    'L4'             => '[L4]',
    'day_off'        => '[W]',
    'holiday'        => '[S]',
    'vacation'       => '[U]',
    'overtime_taken' => '[OD]',
];

// Jedna linia sesji w nowym formacie TXT, np. "[B] 08:15 - 17:10" albo "[D] 2h".
function export_session_line(array $s): string
{
    $marker = $s['type'] === 'home' ? '[D]' : '[B]';
    $notes  = $s['notes'] ?? null;
    if ($s['type'] === 'office' && $notes === 'Conference') {
        $marker = '[K]';
    }

    if ($s['start_time'] !== null && $s['end_time'] !== null) {
        $line = "$marker {$s['start_time']} - {$s['end_time']}";
    } else {
        $line = "$marker " . format_duration_hours((int) $s['duration']) . 'h';
    }

    if ($notes !== null && $notes !== '' && $notes !== 'Conference') {
        $line .= "  -- $notes";
    }

    return $line;
}

// Eksport miesiąca do formatu TXT (nowy format z nawiasami, od 06.2026).
// Dni bez sesji i bez dnia specjalnego są pomijane (tak jak w plikach źródłowych).
function export_month_to_txt(PDO $db, string $month): string
{
    $sessionsByDate = fetch_sessions_grouped_by_date($db, $month);
    $specialMap     = fetch_special_days_map($db, $month);

    $blocks = [];
    foreach (all_dates_in_month($month) as $date) {
        $sessions = $sessionsByDate[$date] ?? [];
        $special  = $specialMap[$date] ?? null;
        $marker   = $special !== null ? (SPECIAL_DAY_MARKERS[$special['type']] ?? null) : null;

        // Dzień bez sesji i bez rozpoznawanego znacznika (np. samotny "info") nie ma czego
        // wyeksportować — pusty nagłówek dnia nic by nie wniósł przy ponownym imporcie.
        if (empty($sessions) && $marker === null) {
            continue;
        }

        $lines = [$date];
        if ($marker !== null) {
            $lines[] = $marker;
        }
        foreach ($sessions as $s) {
            $lines[] = export_session_line($s);
        }

        $blocks[] = implode("\n", $lines);
    }

    return $blocks === [] ? '' : implode("\n\n", $blocks) . "\n";
}

// Eksport miesiąca do formatu JSON Lines — odwrotność jsonl_parse_file().
// Jeden obiekt JSON na linię, jeden dzień = jedna linia.
// W przeciwieństwie do eksportu TXT, typ 'info' i notatki dni specjalnych są eksportowane.
function export_month_to_jsonl(PDO $db, string $month): string
{
    $sessionsByDate = fetch_sessions_grouped_by_date($db, $month);
    $specialMap     = fetch_special_days_map($db, $month);

    $lines = [];
    foreach (all_dates_in_month($month) as $date) {
        $sessions = $sessionsByDate[$date] ?? [];
        $special  = $specialMap[$date] ?? null;

        if (empty($sessions) && $special === null) {
            continue;
        }

        $obj = ['date' => $date];

        if ($special !== null) {
            $obj['special'] = $special['type'];
            if (!empty($special['notes'])) {
                $obj['note'] = $special['notes'];
            }
        }

        if (!empty($sessions)) {
            $obj['sessions'] = array_map('export_session_to_jsonl_obj', $sessions);
        }

        $lines[] = json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $lines === [] ? '' : implode("\n", $lines) . "\n";
}

function export_session_to_jsonl_obj(array $s): array
{
    $type = $s['type'];
    if ($type === 'office' && ($s['notes'] ?? null) === 'Conference') {
        $type = 'conference';
    }

    $obj = ['type' => $type];

    if ($s['start_time'] !== null && $s['end_time'] !== null) {
        $obj['start'] = $s['start_time'];
        $obj['end']   = $s['end_time'];
    } else {
        $obj['minutes'] = (int) $s['duration'];
    }

    return $obj;
}

// Eksport miesiąca do formatu CSV (jak pliki w data/demo/, bez sekcji SUMMARY).
// Dni robocze (Pon-Pt) są zawsze wiersze (nawet bez pracy); weekendy tylko gdy była praca.
function export_month_to_csv(PDO $db, string $month): string
{
    $sessionsByDate = fetch_sessions_grouped_by_date($db, $month);
    $specialMap     = fetch_special_days_map($db, $month);
    $weekLabels     = compute_week_labels($month, $specialMap);

    $rows   = [];
    $rows[] = [
        'date', 'week', 'day', 'office:start', 'office:end', 'office:h:min', 'office:min',
        'remote:start', 'remote:end', 'remote:h:min', 'remote:min', 'total:min',
    ];

    foreach (all_dates_in_month($month) as $date) {
        $dow      = (int) (new DateTime($date))->format('N');
        $sessions = $sessionsByDate[$date] ?? [];

        if ($dow > 5 && empty($sessions)) {
            continue;
        }

        $office = array_values(array_filter($sessions, fn($s) => $s['type'] === 'office'));
        $home   = array_values(array_filter($sessions, fn($s) => $s['type'] === 'home'));
        $rowCount = max(1, count($office), count($home));

        $dateCol = substr($date, 8, 2) . '.' . substr($date, 5, 2);
        $weekCol = $weekLabels[$date];
        $dayCol  = WEEKDAY_LABELS[$dow];

        for ($i = 0; $i < $rowCount; $i++) {
            $o     = $office[$i] ?? null;
            $h     = $home[$i] ?? null;
            $oMin  = $o !== null ? (int) $o['duration'] : 0;
            $hMin  = $h !== null ? (int) $h['duration'] : 0;
            $total = $oMin + $hMin;

            $rows[] = [
                $dateCol,
                $weekCol,
                $dayCol,
                $o && $o['start_time'] ? csv_strip_leading_zero($o['start_time']) : '',
                $o && $o['end_time']   ? csv_strip_leading_zero($o['end_time'])   : '',
                $oMin > 0 ? minutes_to_hhmm($oMin) : '',
                $oMin > 0 ? (string) $oMin : '',
                $h && $h['start_time'] ? csv_strip_leading_zero($h['start_time']) : '',
                $h && $h['end_time']   ? csv_strip_leading_zero($h['end_time'])   : '',
                $hMin > 0 ? minutes_to_hhmm($hMin) : '',
                $hMin > 0 ? (string) $hMin : '',
                $total > 0 ? (string) $total : '',
            ];
        }
    }

    $tmp = fopen('php://temp', 'r+');
    foreach ($rows as $row) {
        fputcsv($tmp, $row);
    }
    rewind($tmp);
    $csv = stream_get_contents($tmp);
    fclose($tmp);

    return $csv;
}
