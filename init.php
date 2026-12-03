<?php
// Inicjalizacja bazy danych SQLite — uruchom raz: php init.php

require_once __DIR__ . '/parser/db_path.php';

$db_path = db_path();
$sql_path = __DIR__ . '/data/init.sql';

if (file_exists($db_path)) {
    echo "Baza już istnieje: $db_path\n";
    echo "Aby zresetować: usuń plik i uruchom ponownie.\n";
    exit(0);
}

try {
    $db = new PDO('sqlite:' . $db_path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $sql = file_get_contents($sql_path);
    $db->exec($sql);

    echo "Baza utworzona: $db_path\n";
} catch (Exception $e) {
    echo "Błąd: " . $e->getMessage() . "\n";
    exit(1);
}
