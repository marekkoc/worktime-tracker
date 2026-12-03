<?php
// Import pliku CSV do bazy SQLite
// Użycie: php import_csv.php data/demo/demo-202601.csv

require_once __DIR__ . '/parser/db_path.php';
require_once __DIR__ . '/parser/csv_parser.php';
require_once __DIR__ . '/parser/import_helpers.php';

if ($argc < 2) {
    echo "Użycie: php import_csv.php <plik.csv>\n";
    exit(1);
}

$csv_path = $argv[1];
if (!file_exists($csv_path)) {
    echo "Plik nie istnieje: $csv_path\n";
    exit(1);
}

$db_path = db_path();
if (!file_exists($db_path)) {
    echo "Baza nie istnieje. Uruchom najpierw: php init.php\n";
    exit(1);
}

// Wyciągnij rok-miesiąc z nazwy pliku (praca-202601.csv → 2026-01)
$filename = basename($csv_path);
if (!preg_match('/(\d{4})(\d{2})/', $filename, $m)) {
    echo "Nie można odczytać roku/miesiąca z nazwy pliku: $filename\n";
    exit(1);
}
$year  = $m[1];
$month = $m[2];

$days = csv_parse_file($csv_path, $year);

if (empty($days)) {
    echo "Brak rozpoznanych wpisów w pliku.\n";
    exit(0);
}

$db = new PDO('sqlite:' . $db_path);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stats = insert_parsed_days($db, $days, 'import_csv');

echo "Import zakończony: $filename ($year-$month)\n";
echo "  Dni w pliku:     " . count($days) . "\n";
echo "  Sesje dodane:    {$stats['sessions']}\n";
echo "    biuro:         {$stats['by_type']['office']}\n";
echo "    dom:           {$stats['by_type']['home']}\n";
echo "  Dni specjalne:   {$stats['special']}\n";

if (!empty($stats['checks'])) {
    echo "\nUWAGA — rozbieżności do sprawdzenia:\n";
    foreach ($stats['checks'] as $c) {
        echo "  $c\n";
    }
} else {
    echo "  Rozbieżności:    brak\n";
}
