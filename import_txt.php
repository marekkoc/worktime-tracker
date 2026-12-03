<?php
// Import pliku TXT (format historyczny lub bieżący, od 06.2026) do bazy SQLite
// Użycie: php import_txt.php data/demo/demo-202603.txt
//
// Przed importem usuwa z bazy sesje źródła 'import_txt' i 'import_csv'
// dla dat znalezionych w pliku — bezpieczne wielokrotne uruchamianie.

require_once __DIR__ . '/parser/db_path.php';
require_once __DIR__ . '/parser/txt_parser.php';
require_once __DIR__ . '/parser/import_helpers.php';

if ($argc < 2) {
    echo "Użycie: php import_txt.php <plik.txt>\n";
    exit(1);
}

$txt_path = $argv[1];
if (!file_exists($txt_path)) {
    echo "Plik nie istnieje: $txt_path\n";
    exit(1);
}

$db_path = db_path();
if (!file_exists($db_path)) {
    echo "Baza nie istnieje. Uruchom najpierw: php init.php\n";
    exit(1);
}

// Rok z nazwy pliku (praca-202603.txt → 2026) — używany tylko jako fallback
// przy formacie historycznym, gdzie linia daty nie zawiera roku (np. "27.03").
// Nowy format ("2026.06.01") niesie rok w sobie, więc fallback nie jest tu potrzebny.
$filename = basename($txt_path);
if (preg_match('/(\d{4})\d{2}/', $filename, $m)) {
    $year = $m[1];
} else {
    $year = date('Y');
    echo "UWAGA: nie można odczytać roku z nazwy pliku ($filename), używam roku bieżącego ($year) jako fallback.\n";
    echo "       Dotyczy to tylko dat bez roku w treści (format historyczny) — nowy format ma rok w dacie.\n";
}

$content = file_get_contents($txt_path);
$days    = txt_parse_file($content, $year);

if (empty($days)) {
    echo "Brak rozpoznanych wpisów w pliku.\n";
    exit(0);
}

$db = new PDO('sqlite:' . $db_path);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stats = insert_parsed_days($db, $days, 'import_txt');

echo "Import zakończony: $filename ($year)\n";
echo "  Dni w pliku:     " . count($days) . "\n";
echo "  Sesje dodane:    {$stats['sessions']}\n";
echo "    biuro:         {$stats['by_type']['office']}\n";
echo "    dom:           {$stats['by_type']['home']}\n";
echo "  Dni specjalne:   {$stats['special']}\n";

if (!empty($stats['full_days'])) {
    echo "\nUWAGA — [K] bez podanych godzin, przyjęto cały dzień (450 min):\n";
    foreach ($stats['full_days'] as $d) {
        echo "  $d\n";
    }
}

if (!empty($stats['checks'])) {
    echo "\nUWAGA — rozbieżności do sprawdzenia:\n";
    foreach ($stats['checks'] as $c) {
        echo "  $c\n";
    }
} elseif (empty($stats['full_days'])) {
    echo "  Rozbieżności:    brak\n";
}
