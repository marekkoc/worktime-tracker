<?php
// Import pliku JSONL do bazy SQLite
// Użycie: php import_jsonl.php plik.jsonl

require_once __DIR__ . '/parser/db_path.php';
require_once __DIR__ . '/parser/jsonl_parser.php';
require_once __DIR__ . '/parser/import_helpers.php';

if ($argc < 2) {
    echo "Użycie: php import_jsonl.php <plik.jsonl>\n";
    exit(1);
}

$jsonl_path = $argv[1];
if (!file_exists($jsonl_path)) {
    echo "Plik nie istnieje: $jsonl_path\n";
    exit(1);
}

$db_path = db_path();
if (!file_exists($db_path)) {
    echo "Baza nie istnieje. Uruchom najpierw: php init.php\n";
    exit(1);
}

$content = file_get_contents($jsonl_path);
$result  = jsonl_parse_file($content);
$days    = $result['days'];
$errors  = $result['errors'];

if (empty($days) && empty($errors)) {
    echo "Brak rozpoznanych wpisów w pliku.\n";
    exit(0);
}

$db = new PDO('sqlite:' . $db_path);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stats = insert_parsed_days($db, $days, 'import_jsonl');

$filename = basename($jsonl_path);
echo "Import zakończony: $filename\n";
echo "  Dni w pliku:     " . count($days) . "\n";
echo "  Sesje dodane:    {$stats['sessions']}\n";
echo "    biuro:         {$stats['by_type']['office']}\n";
echo "    dom:           {$stats['by_type']['home']}\n";
echo "  Dni specjalne:   {$stats['special']}\n";

if (!empty($errors)) {
    echo "\nUWAGA — błędy parsowania:\n";
    foreach ($errors as $e) {
        echo "  $e\n";
    }
}
