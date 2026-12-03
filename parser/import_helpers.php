<?php
// Wspólna logika zapisu sparsowanych dni (z TXT lub CSV) do bazy.
// Używana przez import_txt.php, import_csv.php oraz endpointy api.php/import/*.
//
// $days musi mieć strukturę zwracaną przez txt_parse_file()/csv_parse_file():
// [['date'=>'YYYY-MM-DD', 'sessions'=>[...], 'special'=>string|null, 'flags'=>[...]], ...]

function insert_parsed_days(PDO $db, array $days, string $source): array
{
    $stats = [
        'sessions'  => 0,
        'special'   => 0,
        'by_type'   => ['office' => 0, 'home' => 0],
        'checks'    => [],
        'full_days' => [],
    ];

    if (empty($days)) {
        return $stats;
    }

    // Zbierz wszystkie daty z pliku i usuń istniejące dane importowe dla tych dat
    // (pozwala bezpiecznie re-importować bez duplikowania; wpisy 'manual' nie są dotykane)
    $dates = array_unique(array_column($days, 'date'));
    sort($dates);

    $placeholders = implode(',', array_fill(0, count($dates), '?'));

    // Zapamiętaj gcal_event_id przed usunięciem — klucz: "date|type|start_time|end_time".
    // Tylko sesje z podanymi godzinami (start+end) mają pewny klucz dopasowania po re-imporcie.
    $gcal_map = [];
    $rows = $db->prepare(
        "SELECT date, type, start_time, end_time, gcal_event_id
         FROM sessions
         WHERE date IN ($placeholders)
           AND gcal_event_id IS NOT NULL
           AND start_time IS NOT NULL
           AND end_time IS NOT NULL"
    );
    $rows->execute($dates);
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = $row['date'] . '|' . $row['type'] . '|' . $row['start_time'] . '|' . $row['end_time'];
        $gcal_map[$key] = $row['gcal_event_id'];
    }

    $db->prepare("DELETE FROM sessions WHERE date IN ($placeholders) AND source IN ('import_txt','import_csv','import_jsonl')")->execute($dates);
    $db->prepare("DELETE FROM special_days WHERE date IN ($placeholders)")->execute($dates);

    $insert_session = $db->prepare(
        'INSERT INTO sessions (date, type, start_time, end_time, duration, notes, source)
         VALUES (:date, :type, :start_time, :end_time, :duration, :notes, :source)'
    );
    $insert_special = $db->prepare(
        'INSERT OR IGNORE INTO special_days (date, type, notes)
         VALUES (:date, :type, :notes)'
    );

    foreach ($days as $day) {
        if ($day['special'] !== null) {
            $insert_special->execute([
                ':date'  => $day['date'],
                ':type'  => $day['special'],
                ':notes' => $day['special_note'] ?? null,
            ]);
            $stats['special']++;
        }

        foreach ($day['sessions'] as $s) {
            $insert_session->execute([
                ':date'       => $day['date'],
                ':type'       => $s['type'],
                ':start_time' => $s['start_time'],
                ':end_time'   => $s['end_time'],
                ':duration'   => $s['duration'],
                ':notes'      => $s['notes'] ?? null,
                ':source'     => $source,
            ]);
            $stats['sessions']++;
            $stats['by_type'][$s['type']] = ($stats['by_type'][$s['type']] ?? 0) + 1;
        }

        foreach ($day['flags'] as $flag) {
            if (str_starts_with($flag, 'CHECK')) {
                $stats['checks'][] = $day['date'] . ': ' . $flag;
            }
            if ($flag === 'FULL_DAY_ASSUMED') {
                $stats['full_days'][] = $day['date'];
            }
        }
    }

    // Przywróć gcal_event_id dla sesji które były już wyeksportowane do Kalendarza.
    if (!empty($gcal_map)) {
        $update_gcal = $db->prepare(
            'UPDATE sessions SET gcal_event_id = :gcal_event_id
             WHERE date = :date AND type = :type AND start_time = :start_time AND end_time = :end_time'
        );
        foreach ($gcal_map as $key => $gcal_event_id) {
            [$date, $type, $start_time, $end_time] = explode('|', $key);
            $update_gcal->execute(compact('gcal_event_id', 'date', 'type', 'start_time', 'end_time'));
        }
        $stats['gcal_restored'] = count($gcal_map);
    }

    return $stats;
}
