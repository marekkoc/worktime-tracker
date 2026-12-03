<?php
// Backup bazy — uruchamiany przez systemd --user timer (worktime-tracker-backup.timer,
// codziennie o 03:00, Persistent=true dogania spóźnione uruchomienie po zalogowaniu, gdy laptop
// był wyłączony o tej porze) albo przez cron na maszynach, które jeszcze go używają. Patrz
// CLAUDE.md → "Uruchomienie" → "Automatyczny backup". Można też odpalić ręcznie: php backup.php
//
// Dwa poziomy, oba w _backup/:
//   - dzienny:    worktime-tracker-backup-YYYY-MM-DDTHHMMSS.db — rotacja, zachowuje DAILY_KEEP_COUNT
//     najnowszych (ten sam format nazwy co przycisk "Save database backup" w manual.php).
//     Idempotentny PER DZIEŃ, sprawdzany na całym _backup/ (nie tylko po tej maszynie) — ważne,
//     gdy _backup/ jest współdzielony między kilkoma maszynami (np. przez synchronizację
//     katalogów) — gdyby obie były włączone o 03:00 jednocześnie, druga zobaczy plik już
//     utworzony przez pierwszą i pominie tworzenie duplikatu tego samego dnia.
//   - miesięczny: worktime-tracker-monthly-YYYY-MM.db — jeden plik na miesiąc, nigdy nie usuwany.
//     Tworzony idempotentnie (sprawdzenie file_exists na każdym uruchomieniu), więc dogania
//     się sam, nawet jeśli komputer był wyłączony kilka dni na przełomie miesiąca.

const DAILY_KEEP_COUNT = 10;

require_once __DIR__ . '/parser/db_path.php';

// Backup demo/testowej bazy trafiłby do prawdziwego _backup/ (rotacja, pominięcie dziennej kopii).
if (is_alternate_db()) {
    echo "Backup disabled for a non-default database (WORKTIME_DB is set).\n";
    exit(1);
}

$db_path = db_path();
if (!file_exists($db_path)) {
    echo "Database does not exist. Run first: php init.php\n";
    exit(1);
}

$backup_dir = __DIR__ . '/_backup';
if (!is_dir($backup_dir)) {
    mkdir($backup_dir);
}

$db = new PDO('sqlite:' . $db_path);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// --- Backup dzienny ---

$today = date('Y-m-d');
$existing_today = glob($backup_dir . "/worktime-tracker-backup-{$today}T*.db");

if ($existing_today) {
    $daily_path = $existing_today[0];
    echo 'Daily backup for ' . $today . ' already exists (' . basename($daily_path)
        . "), skipping — possibly already created by the other synced machine.\n";
} else {
    // VACUUM INTO daje spójną kopię (point-in-time snapshot), nawet gdyby w tym
    // momencie trwał inny zapis do bazy — bezpieczniejsze niż surowe skopiowanie pliku.
    $tmp_path = $db_path . '.backup-' . uniqid() . '.tmp';
    $db->exec('VACUUM INTO ' . $db->quote($tmp_path));

    $daily_filename = 'worktime-tracker-backup-' . date('Y-m-d\THis') . '.db';
    $daily_path = $backup_dir . '/' . $daily_filename;
    rename($tmp_path, $daily_path);
    echo "Daily backup saved: $daily_filename\n";
}

// Rotacja — zostaw tylko DAILY_KEEP_COUNT najnowszych backupów dziennych. Nazwa zawiera datę
// w formacie sortowalnym leksykograficznie, więc proste sort() wystarcza.
$daily_backups = glob($backup_dir . '/worktime-tracker-backup-*.db');
sort($daily_backups);
$to_delete = array_slice($daily_backups, 0, max(0, count($daily_backups) - DAILY_KEEP_COUNT));
foreach ($to_delete as $old_path) {
    unlink($old_path);
    echo 'Removed older daily backup: ' . basename($old_path) . "\n";
}

// --- Backup miesięczny (archiwalny, idempotentny) ---

$prev_month = date('Y-m', strtotime('first day of last month'));
$monthly_filename = "worktime-tracker-monthly-{$prev_month}.db";
$monthly_path = $backup_dir . '/' . $monthly_filename;

if (!file_exists($monthly_path)) {
    copy($daily_path, $monthly_path);
    echo "Monthly backup created: $monthly_filename\n";
}
