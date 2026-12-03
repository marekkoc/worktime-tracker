<?php
// Jednorazowa migracja istniejącej bazy: dodaje kolumnę gcal_event_id do sessions i
// special_days. Uruchom raz: php migrate_add_gcal.php
// Bezpieczne do wielokrotnego uruchomienia — sprawdza, czy kolumna już istnieje, dla każdej
// tabeli osobno (np. gdy sessions ma już kolumnę z wcześniejszego uruchomienia, a
// special_days jeszcze nie).

require_once __DIR__ . '/parser/db_path.php';

$db_path = db_path();

if (!file_exists($db_path)) {
    echo "Database does not exist: $db_path\n";
    echo "Run first: php init.php\n";
    exit(1);
}

function add_gcal_column_if_missing(PDO $db, string $table): void
{
    $columns = $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($columns as $column) {
        if ($column['name'] === 'gcal_event_id') {
            echo "Column gcal_event_id already exists on $table — nothing to do.\n";
            return;
        }
    }
    $db->exec("ALTER TABLE $table ADD COLUMN gcal_event_id TEXT");
    echo "Column gcal_event_id added to $table.\n";
}

try {
    $db = new PDO('sqlite:' . $db_path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    add_gcal_column_if_missing($db, 'sessions');
    add_gcal_column_if_missing($db, 'special_days');
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
