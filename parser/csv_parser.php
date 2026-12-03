<?php
// Parser pliku CSV → ta sama struktura co txt_parse_file() (date/sessions/special/flags),
// żeby insert_parsed_days() w import_helpers.php obsłużył oba formaty jedną funkcją.

function csv_parse_file(string $csv_path, string $year): array
{
    $days   = [];
    $handle = fopen($csv_path, 'r');
    fgetcsv($handle); // pomiń nagłówek

    while (($row = fgetcsv($handle)) !== false) {
        // Pomiń puste wiersze i sekcję SUMMARY
        if (empty($row[0]) || !preg_match('/^\d{2}\.\d{2}$/', trim($row[0]))) {
            continue;
        }

        [$day_part, $month_part] = explode('.', trim($row[0]));
        $date = "$year-$month_part-$day_part";

        $week         = trim($row[1] ?? '');
        $office_start = trim($row[3] ?? '');
        $office_end   = trim($row[4] ?? '');
        $office_min   = csv_parse_minutes($row[6] ?? '');
        $remote_start = trim($row[7] ?? '');
        $remote_end   = trim($row[8] ?? '');
        $remote_min   = csv_parse_minutes($row[10] ?? '');

        $sessions = [];
        if ($office_min > 0) {
            $sessions[] = [
                'type'       => 'office',
                'notes'      => null,
                'start_time' => $office_start ?: null,
                'end_time'   => $office_end ?: null,
                'duration'   => $office_min,
                'flags'      => [],
            ];
        }
        if ($remote_min > 0) {
            $sessions[] = [
                'type'       => 'home',
                'notes'      => null,
                'start_time' => $remote_start ?: null,
                'end_time'   => $remote_end ?: null,
                'duration'   => $remote_min,
                'flags'      => [],
            ];
        }

        $days[] = [
            'date'     => $date,
            'sessions' => $sessions,
            'special'  => $week === 'L4' ? 'L4' : null,
            'flags'    => [],
        ];
    }

    fclose($handle);
    return $days;
}

// Parsuje minuty z pola: liczba całkowita lub format HH:MM
function csv_parse_minutes(string $value): int
{
    $v = trim($value);
    if ($v === '') {
        return 0;
    }
    if (str_contains($v, ':')) {
        [$h, $m] = explode(':', $v, 2);
        return (int) $h * 60 + (int) $m;
    }
    return (int) $v;
}
