<?php
// Logika raportów: norma czasu pracy, sumy wg typu sesji, etykiety tygodni.
// Zasady biznesowe — patrz CLAUDE.md, sekcja "Zasady biznesowe".

const DAY_NORM_MINUTES = 450;

// Typy dni specjalnych, które odejmują dzień od normy efektywnej (jak L4).
// 'overtime_taken' też tu jest — to dzień już "zapłacony" z banku nadgodzin, nie dzień,
// w którym praca była oczekiwana (inaczej dzień ten liczyłby się jako deficyt w normie
// ORAZ byłby odjęty z puli nadgodzin — podwójne obciążenie tego samego dnia).
const NORM_REDUCING_TYPES = ['L4', 'holiday', 'day_off', 'vacation', 'overtime_taken'];

// Wszystkie daty YYYY-MM-DD danego miesiąca.
function all_dates_in_month(string $month): array
{
    $first = new DateTime($month . '-01');
    $days  = (int) $first->format('t');
    $dates = [];
    for ($d = 1; $d <= $days; $d++) {
        $dates[] = $month . '-' . sprintf('%02d', $d);
    }
    return $dates;
}

// special_days danego miesiąca jako mapa date => ['type' => ..., 'notes' => ..., 'gcal_event_id' => ...].
function fetch_special_days_map(PDO $db, string $month): array
{
    $stmt = $db->prepare("SELECT date, type, notes, gcal_event_id FROM special_days WHERE date LIKE :month");
    $stmt->execute([':month' => $month . '-%']);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $map[$row['date']] = ['type' => $row['type'], 'notes' => $row['notes'], 'gcal_event_id' => $row['gcal_event_id']];
    }
    return $map;
}

// Sesje danego miesiąca, pogrupowane po dacie.
function fetch_sessions_grouped_by_date(PDO $db, string $month): array
{
    $stmt = $db->prepare("SELECT * FROM sessions WHERE date LIKE :month ORDER BY date, start_time IS NULL, start_time");
    $stmt->execute([':month' => $month . '-%']);
    $byDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDate[$row['date']][] = $row;
    }
    return $byDate;
}

// Sumy minut wg kategorii dla jednej listy sesji.
function sum_sessions_by_category(array $sessions): array
{
    $sums = ['office' => 0, 'home' => 0, 'total' => 0];
    foreach ($sessions as $s) {
        $minutes = (int) ($s['duration'] ?? 0);
        $sums['total'] += $minutes;
        if ($s['type'] === 'office') {
            $sums['office'] += $minutes;
        } elseif ($s['type'] === 'home') {
            $sums['home'] += $minutes;
        }
    }
    return $sums;
}

// Norma pełna i efektywna dla zbioru dat + liczba dni specjalnych wg typu.
// $specialMap: date => ['type' => ..., 'notes' => ..., 'gcal_event_id' => ...] (z fetch_special_days_map), ograniczona do $dates.
function compute_norm_for_dates(array $dates, array $specialMap): array
{
    $work_days = 0;
    foreach ($dates as $date) {
        if ((int) (new DateTime($date))->format('N') <= 5) {
            $work_days++;
        }
    }
    $norma_pelna = $work_days * DAY_NORM_MINUTES;

    $counts = ['L4' => 0, 'holiday' => 0, 'day_off' => 0, 'vacation' => 0, 'overtime_taken' => 0, 'info' => 0];
    $reducing_days = 0;
    foreach ($dates as $date) {
        $info = $specialMap[$date] ?? null;
        if ($info === null || !array_key_exists($info['type'], $counts)) {
            continue;
        }
        $type = $info['type'];
        $counts[$type]++;
        // Tylko dni robocze (Pon-Pt) zmniejszają normę — weekend i tak nie wchodzi do normy pełnej.
        if (in_array($type, NORM_REDUCING_TYPES, true) && (int) (new DateTime($date))->format('N') <= 5) {
            $reducing_days++;
        }
    }

    $norma_efektywna = $norma_pelna - $reducing_days * DAY_NORM_MINUTES;

    return [
        'work_days'              => $work_days,
        'norma_pelna'             => $norma_pelna,
        'norma_efektywna'         => $norma_efektywna,
        'special_days'            => $counts,
        'overtime_taken_minutes'  => $counts['overtime_taken'] * DAY_NORM_MINUTES,
    ];
}

// Norma pełna i efektywna dla miesiąca + liczba dni specjalnych wg typu.
function compute_month_norm(PDO $db, string $month): array
{
    return compute_norm_for_dates(all_dates_in_month($month), fetch_special_days_map($db, $month));
}

// Pierwszy dzień (Pon) tygodnia ISO zawierającego $date (YYYY-MM-DD).
function week_monday(string $date): string
{
    $dt  = new DateTime($date);
    $dow = (int) $dt->format('N'); // 1=Pon .. 7=Niedz
    $dt->modify('-' . ($dow - 1) . ' days');
    return $dt->format('Y-m-d');
}

// Etykiety tygodni (W1, W2, ... albo "L4" gdy cały tydzień roboczy był L4) dla dni miesiąca.
// $specialMap: date => ['type' => ..., 'notes' => ..., 'gcal_event_id' => ...] (z fetch_special_days_map).
function compute_week_labels(string $month, array $specialMap): array
{
    $dates = all_dates_in_month($month);

    // Kolejność pierwszego wystąpienia tygodnia (po poniedziałku tygodnia) -> numer.
    $weekOrder = [];
    foreach ($dates as $date) {
        $monday = week_monday($date);
        if (!isset($weekOrder[$monday])) {
            $weekOrder[$monday] = count($weekOrder) + 1;
        }
    }

    // Dla każdego tygodnia: czy wszystkie dni robocze (Pon-Pt) tego tygodnia, które
    // leżą w tym miesiącu, są oznaczone jako L4? (tydzień bez dni roboczych w miesiącu -> nie L4)
    $weekIsL4    = [];
    $weekHasWday = [];
    foreach (array_keys($weekOrder) as $monday) {
        $weekIsL4[$monday]    = true;
        $weekHasWday[$monday] = false;
    }
    foreach ($dates as $date) {
        $dow = (int) (new DateTime($date))->format('N');
        if ($dow > 5) {
            continue; // tylko dni robocze decydują
        }
        $monday = week_monday($date);
        $weekHasWday[$monday] = true;
        if (($specialMap[$date]['type'] ?? null) !== 'L4') {
            $weekIsL4[$monday] = false;
        }
    }
    foreach ($weekIsL4 as $monday => $_) {
        if (!$weekHasWday[$monday]) {
            $weekIsL4[$monday] = false;
        }
    }

    $labels = [];
    foreach ($dates as $date) {
        $monday = week_monday($date);
        $labels[$date] = $weekIsL4[$monday] ? 'L4' : ('W' . $weekOrder[$monday]);
    }
    return $labels;
}

// Norma jednego dnia: 450 min dla Pon-Pt bez dnia specjalnego redukującego normę, inaczej 0.
function day_norm_minutes(string $date, ?array $special): int
{
    if ((int) (new DateTime($date))->format('N') > 5) {
        return 0;
    }
    if ($special !== null && in_array($special['type'], NORM_REDUCING_TYPES, true)) {
        return 0;
    }
    return DAY_NORM_MINUTES;
}

// Postęp okresu (miesiąc/tydzień) "do dziś" — null, gdy $today nie leży w okresie.
// Saldo liczone tylko z zamkniętych dni (do wczoraj włącznie), żeby nie skakało w ciągu dnia;
// dzień dzisiejszy zwracany osobno. Otwarta sesja dzisiaj nie ma duration — zwracamy jej
// start_time, a frontend dolicza upływający czas na żywo.
// $sessionsByDate / $specialMap: jak z fetch_sessions_grouped_by_date / fetch_special_days_map.
function compute_progress_to_date(array $dates, array $sessionsByDate, array $specialMap, string $today): ?array
{
    if (!in_array($today, $dates, true)) {
        return null;
    }

    $closedDates = array_values(array_filter($dates, fn($d) => $d < $today));
    $closedSessions = [];
    foreach ($closedDates as $date) {
        $closedSessions = array_merge($closedSessions, $sessionsByDate[$date] ?? []);
    }
    $closedNorm  = compute_norm_for_dates($closedDates, $specialMap);
    $totalToDate = sum_sessions_by_category($closedSessions)['total'];

    $todaySessions = $sessionsByDate[$today] ?? [];
    $openStartTime = null;
    foreach ($todaySessions as $s) {
        if ($s['end_time'] === null && $s['start_time'] !== null) {
            $openStartTime = $s['start_time'];
        }
    }

    // Dni robocze z normą od dziś (włącznie) do końca okresu — do średniej "ile dziennie".
    $workDaysLeft = 0;
    foreach ($dates as $date) {
        if ($date >= $today && day_norm_minutes($date, $specialMap[$date] ?? null) > 0) {
            $workDaysLeft++;
        }
    }

    return [
        'today'                  => $today,
        'as_of'                  => $closedDates === [] ? null : end($closedDates),
        'norma_efektywna_to_date' => $closedNorm['norma_efektywna'],
        'total_to_date'          => $totalToDate,
        'balance_to_date'        => $totalToDate - $closedNorm['norma_efektywna'],
        'overtime_taken_to_date' => $closedNorm['overtime_taken_minutes'],
        'today_worked'           => sum_sessions_by_category($todaySessions)['total'],
        'today_open_start_time'  => $openStartTime,
        'today_norm'             => day_norm_minutes($today, $specialMap[$today] ?? null),
        'norma_efektywna_period' => compute_norm_for_dates($dates, $specialMap)['norma_efektywna'],
        'work_days_left'         => $workDaysLeft,
    ];
}

// Miesiące (YYYY-MM), w których są jakiekolwiek sesje lub dni specjalne, rosnąco.
function fetch_months_with_data(PDO $db): array
{
    return $db->query(
        "SELECT month FROM (
            SELECT substr(date, 1, 7) AS month FROM sessions
            UNION
            SELECT substr(date, 1, 7) AS month FROM special_days
        ) ORDER BY month"
    )->fetchAll(PDO::FETCH_COLUMN);
}

// Bilans całego miesiąca: overtime względem normy efektywnej i saldo netto (po odbiorze nadgodzin).
function compute_month_balance(PDO $db, string $month): array
{
    $norm   = compute_month_norm($db, $month);
    $totals = sum_sessions_by_category(array_merge(...array_values(
        fetch_sessions_grouped_by_date($db, $month) ?: [[]]
    )));
    $overtime_month = $totals['total'] - $norm['norma_efektywna'];

    return [
        'norm'           => $norm,
        'total'          => $totals['total'],
        'overtime_month' => $overtime_month,
        'month_balance'  => $overtime_month - $norm['overtime_taken_minutes'],
    ];
}

// Postęp bieżącego miesiąca do dziś + pula nadgodzin narastająco (jak "Cumulative" w Statistics,
// ale bieżący miesiąc liczony tylko z zamkniętych dni, a przyszłe miesiące pominięte).
function compute_current_month_progress(PDO $db, string $today): array
{
    $month    = substr($today, 0, 7);
    $progress = compute_progress_to_date(
        all_dates_in_month($month),
        fetch_sessions_grouped_by_date($db, $month),
        fetch_special_days_map($db, $month),
        $today
    );

    $bank = 0;
    foreach (fetch_months_with_data($db) as $m) {
        if ($m < $month) {
            $bank += compute_month_balance($db, $m)['month_balance'];
        }
    }
    $progress['overtime_bank'] = $bank + $progress['balance_to_date'] - $progress['overtime_taken_to_date'];

    return $progress;
}
