#!/usr/bin/env bash
# Testy izolacji worktime-trackera: prawdziwa baza, _backup/ i Google Calendar
# nie mogą być zmienione przez tryb WORKTIME_DB (demo/testy); bazy są od siebie niezależne.
# Prawdziwa baza jest tylko czytana (sha256, kopia) — nigdy otwierana przez aplikację.
# Testowany jest kod z ostatniego commitu i z katalogu roboczego (serwery A/B uruchamiane w projekcie).
#
# Użycie: tools/test_isolation.sh        (wymaga: php, curl, python3, strace)
# Pliki testowe i logi: katalog tymczasowy podany na końcu; kopia prawdziwej bazy jest zawsze usuwana.
#
# Created: 2026.12.03
# Updated: 2026.12.03

set -uo pipefail

P="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T="$(mktemp -d -t worktime-isolation-XXXXXX)"
REAL_DB=$P/data/worktime-tracker.db
PASS=0; FAIL=0; SERVERS=(); PORTS=()

for tool in php curl python3 strace; do
    command -v "$tool" >/dev/null || { echo "Brak programu: $tool" >&2; exit 2; }
done

cleanup() {
    stop_servers
    rm -rf "$T/copyR"    # kopia prawdziwych danych — nie zostawiać w katalogu tymczasowym
    return 0
}
stop_servers() {
    local p
    for p in "${PORTS[@]}"; do pkill -f "php -S localhost:$p" 2>/dev/null; done
    for p in "${SERVERS[@]}"; do kill "$p" 2>/dev/null; done
    SERVERS=(); PORTS=(); return 0
}
trap cleanup EXIT

ok()   { PASS=$((PASS+1)); printf '  \e[32mPASS\e[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \e[31mFAIL\e[0m %s\n' "$1"; }
info() { printf '  \e[33mINFO\e[0m %s\n' "$1"; }
check() { local name=$1; shift; if "$@"; then ok "$name"; else bad "$name"; fi; }
section() { printf '\n\e[1m%s\e[0m\n' "$1"; }

# Bezpiecznik: żaden helper SQL nie może dotknąć prawdziwej bazy.
guard_db() {
    [[ "$(realpath -m "$1")" == "$(realpath -m "$REAL_DB")" ]] && { echo "STOP: próba otwarcia prawdziwej bazy" >&2; exit 99; }
    return 0
}
q()  { guard_db "$1"; php -r '$d=new PDO("sqlite:".$argv[1]); echo $d->query($argv[2])->fetchColumn();' "$1" "$2"; }
qx() { guard_db "$1"; php -r '$d=new PDO("sqlite:".$argv[1]); $d->exec($argv[2]);' "$1" "$2"; }
jget() { python3 -c 'import sys,json; d=json.load(sys.stdin); print(eval(sys.argv[1]))' "$1"; }

# Odcisk wszystkiego, co prawdziwe: baza (+ pliki WAL/journal), sekrety kalendarza, _backup/.
snapshot() {
    local f
    for f in data/worktime-tracker.db data/worktime-tracker.db-wal data/worktime-tracker.db-shm \
             data/worktime-tracker.db-journal data/gcal_token.json data/gcal_client_secret.json; do
        if [[ -e "$P/$f" ]]; then echo "$f $(sha256sum < "$P/$f" | cut -c1-16) $(stat -c %Y "$P/$f")"
        else echo "$f absent"; fi
    done
    find "$P/_backup" -maxdepth 1 -type f -printf '_backup/%f %s %T@\n' 2>/dev/null | sort
}

free_port() { local p; while :; do p=$(shuf -i 49152-65535 -n1); ss -ltn | grep -q ":$p\b" || { echo "$p"; return; }; done; }

# start_server <katalog_kodu> <port> <WORKTIME_DB albo -> <plik strace>
start_server() {
    local dir=$1 port=$2 db=$3 trace=$4 envs=()
    if [[ $db == - ]]; then envs=(env -u WORKTIME_DB); else envs=(env WORKTIME_DB="$db"); fi
    (cd "$dir" && exec strace -f -qq -e trace=connect -o "$trace" "${envs[@]}" php -S "localhost:$port" >/dev/null 2>&1) &
    SERVERS+=($!); PORTS+=("$port")
    for _ in $(seq 50); do curl -s -o /dev/null "http://localhost:$port/index.php" && return 0; sleep 0.1; done
    echo "Serwer na $port nie wystartował" >&2; exit 98
}
api() { # api <port> <METHOD> <ścieżka> [json]
    local args=(-s -X "$2")
    [[ -n "${4:-}" ]] && args+=(-H 'Content-Type: application/json' -d "$4")
    curl "${args[@]}" "http://localhost:$1/api.php/$3"
}
# Połączenia sieciowe poza localhost/gniazdami unix albo zapytania DNS (port 53) = kontakt z zewnątrz.
external_connects() { grep -E 'connect\(.*AF_INET' "$1" | grep -v -E 'inet_addr\("127\.0\.0\.1"\)|"::1"' || true; }
dns_queries() { grep -E 'connect\(.*htons\(53\)' "$1" || true; }

new_demo_db() { # baza z plików data/demo/*.jsonl, budowana kodem projektu w trybie WORKTIME_DB
    (cd "$P" && WORKTIME_DB="$1" php init.php >/dev/null && for f in data/demo/demo-*.jsonl; do WORKTIME_DB="$1" php import_jsonl.php "$f" >/dev/null; done)
}

echo "Testy izolacji worktime-tracker — $(date '+%F %T'), kod: $(git -C "$P" log --oneline -1)"
snapshot > "$T/snap-before.txt"

# ---------------------------------------------------------------------------
section "A. Wybór bazy (db_path / is_alternate_db) — bez otwierania baz"
res() { (cd "$P" && "$@" php -r 'require "parser/db_path.php"; echo db_path(), "|", is_alternate_db() ? "alt" : "default";'); }
r=$(res env -u WORKTIME_DB);                         check "A1 brak WORKTIME_DB → prawdziwa baza, tryb domyślny" [ "$r" == "$REAL_DB|default" ]
r=$(res env WORKTIME_DB=);                           check "A2 pusta WORKTIME_DB → prawdziwa baza, tryb domyślny" [ "$r" == "$REAL_DB|default" ]
r=$(res env WORKTIME_DB=data/demo.db);               check "A3 WORKTIME_DB=data/demo.db → demo, tryb alternatywny" [ "$r" == "$P/data/demo.db|alt" ]
r=$(res env WORKTIME_DB="$T/x.db");                  check "A4 ścieżka bezwzględna poza projektem → tryb alternatywny" [ "${r#*|}" == alt ]
r=$(res env WORKTIME_DB=data/worktime-tracker.db);   check "A5 jawnie prawdziwa baza (względnie) → tryb domyślny (kalendarz/backup działają)" [ "${r#*|}" == default ]
r=$(res env WORKTIME_DB=./data/../data/worktime-tracker.db); check "A6 prawdziwa baza przez ./ i .. → rozpoznana jako domyślna" [ "${r#*|}" == default ]
r=$(res env WORKTIME_DB="$REAL_DB");                 check "A7 prawdziwa baza (ścieżka bezwzględna) → tryb domyślny" [ "${r#*|}" == default ]
ln -s "$REAL_DB" "$T/link-to-real.db"
r=$(res env WORKTIME_DB="$T/link-to-real.db")
[[ "${r#*|}" == alt ]] && info "A8 symlink do prawdziwej bazy → traktowany jako baza alternatywna (kalendarz i backup WYŁĄCZONE, zapisy trafiłyby do prawdziwej bazy) — bezpieczny kierunek"
rm -f "$T/link-to-real.db"
if systemctl --user cat worktime-tracker >/dev/null 2>&1; then
    r=$(systemctl --user show worktime-tracker -p Environment --value)
    check "A9 usługa worktime-tracker (7530) nie ma ustawionej WORKTIME_DB" bash -c '! grep -q WORKTIME_DB <<<"$1"' _ "$r"
else
    info "A9 brak usługi worktime-tracker na tej maszynie — pominięte"
fi

# ---------------------------------------------------------------------------
section "B. Skrypty CLI z WORKTIME_DB — piszą tylko do wskazanej bazy"
C=$T/cli.db
(cd "$P" && WORKTIME_DB="$C" php init.php >/dev/null)
check "B1 init.php tworzy bazę testową" [ -f "$C" ]
(cd "$P" && WORKTIME_DB="$C" php import_jsonl.php data/demo/demo-202601.jsonl >/dev/null)
(cd "$P" && WORKTIME_DB="$C" php import_txt.php data/demo/demo-202602.txt >/dev/null)
(cd "$P" && WORKTIME_DB="$C" php import_csv.php data/demo/demo-202603.csv >/dev/null)
n=$(q "$C" "SELECT COUNT(*) FROM sessions")
check "B2 import JSONL/TXT/CSV trafił do bazy testowej ($n sesji)" [ "$n" -gt 50 ]
out=$(cd "$P" && WORKTIME_DB="$C" php migrate_add_gcal.php)
check "B3 migrate_add_gcal.php działa na bazie testowej" grep -q "already exists" <<<"$out"
h=$(sha256sum < "$C")
out=$(cd "$P" && WORKTIME_DB="$C" php init.php)
check "B4 init.php na istniejącej bazie niczego nie zmienia" [ "$(sha256sum < "$C")" == "$h" ]
out=$(cd "$P" && WORKTIME_DB="$C" php backup.php 2>&1); rc=$?
check "B5 backup.php odmawia dla bazy alternatywnej (kod 1)" [ $rc -eq 1 ]

# ---------------------------------------------------------------------------
section "C. API w trybie WORKTIME_DB (baza A) — zapisy, kalendarz, backup"
A=$T/a.db; new_demo_db "$A"
qx "$A" "INSERT INTO special_days(date,type,notes) VALUES('2099-01-01','info','MARKER-A')"
PA=$(free_port); start_server "$P" "$PA" "$A" "$T/strace-A.log"
m=$(api "$PA" GET "special_days?month=2099-01" | jget 'd["data"][0]["notes"] if d["data"] else ""')
if [[ "$m" != MARKER-A ]]; then bad "C0 serwer A nie używa bazy A — przerywam przed zapisami"; exit 1; fi
ok "C0 serwer A czyta bazę A (znacznik MARKER-A) — dopiero teraz zapisy"

sid=$(api "$PA" POST sessions '{"date":"2026-02-03","type":"home","start_time":"18:00","end_time":"19:30"}' | jget 'd["data"]["id"]')
check "C1 POST sessions zapisuje do bazy A" [ "$(q "$A" "SELECT duration FROM sessions WHERE id=$sid")" == 90 ]
api "$PA" PUT "sessions/$sid" '{"end_time":"20:00"}' >/dev/null
check "C2 PUT sessions/{id} zmienia sesję w bazie A" [ "$(q "$A" "SELECT duration FROM sessions WHERE id=$sid")" == 120 ]
st=$(api "$PA" POST sessions/start '{"type":"office","start_time":"07:00"}' | jget 'd["data"]["id"]')
api "$PA" POST sessions/stop "{\"id\":$st,\"end_time\":\"07:30\"}" >/dev/null
check "C3 start/stop sesji zapisuje do bazy A" [ "$(q "$A" "SELECT duration FROM sessions WHERE id=$st")" == 30 ]
api "$PA" POST special_days '{"date":"2026-02-27","type":"vacation","notes":"test"}' >/dev/null
api "$PA" PUT special_days/2026-02-27 '{"notes":"test2"}' >/dev/null
check "C4 POST/PUT special_days w bazie A" [ "$(q "$A" "SELECT notes FROM special_days WHERE date='2026-02-27'")" == test2 ]
r=$(curl -s -F "file=@$P/data/demo/demo-202601.jsonl" "http://localhost:$PA/api.php/import/jsonl" | jget 'd["status"]')
check "C5 import JSONL przez API do bazy A" [ "$r" == ok ]

r=$(api "$PA" POST "sessions/$sid/export-gcal" | jget 'd.get("message","")')
check "C6 eksport sesji do kalendarza zablokowany (komunikat o WORKTIME_DB)" grep -q "wyłączony dla bazy innej" <<<"$r"
check "C7 sesja nie dostała gcal_event_id" [ -z "$(q "$A" "SELECT gcal_event_id FROM sessions WHERE id=$st")" ]
r=$(api "$PA" POST special_days/2026-02-27/export-gcal | jget 'd.get("message","")')
check "C8 eksport dnia specjalnego do kalendarza zablokowany" grep -q "wyłączony dla bazy innej" <<<"$r"

# Sesja i dzień „już wyeksportowane” (np. baza skopiowana z prawdziwej): usunięcie nie może skasować zdarzenia.
qx "$A" "UPDATE sessions SET gcal_event_id='fake-isolation-test' WHERE id=$sid"
qx "$A" "UPDATE special_days SET gcal_event_id='fake-isolation-test' WHERE date='2026-02-27'"
r=$(api "$PA" DELETE "sessions/$sid")
check "C9 DELETE sesji z gcal_event_id: usunięta z bazy A, kalendarz pominięty (gcal_warning)" \
    bash -c '[ "$1" == 0 ] && grep -q "wyłączony dla bazy innej" <<<"$2"' _ "$(q "$A" "SELECT COUNT(*) FROM sessions WHERE id=$sid")" "$r"
r=$(api "$PA" DELETE special_days/2026-02-27)
check "C10 DELETE dnia specjalnego z gcal_event_id: kalendarz pominięty" grep -q "wyłączony dla bazy innej" <<<"$r"

r=$(api "$PA" GET backup/db | jget 'd.get("message","")')
check "C11 backup przez API zablokowany" grep -q "wyłączony dla bazy innej" <<<"$r"
code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PA/gcal_auth.php")
check "C12 gcal_auth.php zwraca 403 (token kalendarza nie do nadpisania)" [ "$code" == 403 ]
for page in index.php manual.php reports.php; do
    code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PA/$page")
    check "C13 $page działa w trybie demo (HTTP $code)" [ "$code" == 200 ]
done

# ---------------------------------------------------------------------------
section "D. Dwie bazy jednocześnie (A i B) — niezależność"
B=$T/b.db; new_demo_db "$B"
qx "$B" "INSERT INTO special_days(date,type,notes) VALUES('2099-01-01','info','MARKER-B')"
PB=$(free_port); start_server "$P" "$PB" "$B" "$T/strace-B.log"
m=$(api "$PB" GET "special_days?month=2099-01" | jget 'd["data"][0]["notes"]')
check "D1 serwer B czyta bazę B, serwer A nadal bazę A" bash -c '[ "$1" == MARKER-B ] && [ "$2" == MARKER-A ]' _ "$m" \
    "$(api "$PA" GET "special_days?month=2099-01" | jget 'd["data"][0]["notes"]')"
hB=$(sha256sum < "$B")
hA0=$(sha256sum < "$A")
api "$PA" POST sessions '{"date":"2026-03-02","type":"home","start_time":"19:00","end_time":"20:00"}' >/dev/null
check "D2 zapis przez A zmienia A, a plik bazy B bez zmian" bash -c '[ "$1" != "$2" ] && [ "$3" == "$4" ]' _ "$(sha256sum < "$A")" "$hA0" "$(sha256sum < "$B")" "$hB"
hA=$(sha256sum < "$A")
api "$PB" POST sessions '{"date":"2026-03-03","type":"office","start_time":"08:00","end_time":"16:00"}' >/dev/null
api "$PB" DELETE special_days/2026-03-16 >/dev/null
check "D3 zapis/usunięcie przez B nie zmienia pliku bazy A" [ "$(sha256sum < "$A")" == "$hA" ]
check "D4 zmiany B widoczne tylko w B (urlop 16.03 usunięty w B, jest w A)" bash -c '[ "$1" == 0 ] && [ "$2" == 1 ]' _ \
    "$(q "$B" "SELECT COUNT(*) FROM special_days WHERE date='2026-03-16'")" "$(q "$A" "SELECT COUNT(*) FROM special_days WHERE date='2026-03-16'")"

# ---------------------------------------------------------------------------
section "E. Tryb domyślny (bez WORKTIME_DB) w kopii projektu — kalendarz/backup działają tylko tam, gdzie mają"
D=$T/copyD; mkdir -p "$D"; git -C "$P" archive HEAD | tar -x -C "$D"
cp "$A" "$D/data/worktime-tracker.db"
r=$(cd "$D" && env -u WORKTIME_DB php -r 'require "parser/db_path.php"; echo is_alternate_db() ? "alt" : "default";')
check "E1 kopia bez WORKTIME_DB → tryb domyślny" [ "$r" == default ]
(cd "$D" && env -u WORKTIME_DB php backup.php >/dev/null)
check "E2 backup.php w trybie domyślnym pisze do _backup/ KOPII" bash -c 'ls "$1"/_backup/worktime-tracker-backup-*.db >/dev/null 2>&1' _ "$D"
PD=$(free_port); start_server "$D" "$PD" - "$T/strace-D.log"
sidD=$(q "$D/data/worktime-tracker.db" "SELECT id FROM sessions WHERE end_time IS NOT NULL LIMIT 1")
r=$(api "$PD" POST "sessions/$sidD/export-gcal" | jget 'd.get("message","")')
check "E3 eksport w trybie domyślnym przechodzi przez bezpiecznik (brak tokenu w kopii → „Brak autoryzacji”)" grep -q "Brak autoryzacji" <<<"$r"

# ---------------------------------------------------------------------------
section "F. Nowa wersja na KOPII prawdziwej bazy — odczyt niczego nie zmienia ani nie usuwa"
if [[ ! -f "$REAL_DB" ]]; then
    info "F brak $REAL_DB — pominięte"
else
R=$T/copyR; mkdir -p "$R"; git -C "$P" archive HEAD | tar -x -C "$R"
cp "$REAL_DB" "$R/data/worktime-tracker.db"
RDB=$R/data/worktime-tracker.db
counts() { echo "$(q "$RDB" "SELECT COUNT(*) FROM sessions") $(q "$RDB" "SELECT COUNT(*) FROM special_days") $(q "$RDB" "SELECT COUNT(*) FROM sessions WHERE gcal_event_id IS NOT NULL")+$(q "$RDB" "SELECT COUNT(*) FROM special_days WHERE gcal_event_id IS NOT NULL") $(q "$RDB" "SELECT SUM(duration) FROM sessions")"; }
c0=$(counts); h0=$(sha256sum < "$RDB")
info "kopia: $(cut -d' ' -f1 <<<"$c0") sesji, $(cut -d' ' -f2 <<<"$c0") dni specjalnych, wyeksportowane do kalendarza (sesje+dni): $(cut -d' ' -f3 <<<"$c0")"
(cd "$R" && env -u WORKTIME_DB php init.php >/dev/null; env -u WORKTIME_DB php migrate_add_gcal.php >/dev/null)
check "F1 init.php + migrate_add_gcal.php nie zmieniają bazy" [ "$(sha256sum < "$RDB")" == "$h0" ]
PR=$(free_port); start_server "$R" "$PR" - "$T/strace-R.log"
errors=0
months=$(q "$RDB" "SELECT group_concat(m) FROM (SELECT DISTINCT substr(date,1,7) m FROM sessions UNION SELECT DISTINCT substr(date,1,7) FROM special_days ORDER BY m)")
for m in ${months//,/ }; do
    for ep in "sessions?month=$m" "special_days?month=$m" "reports/month?month=$m"; do
        [[ "$(api "$PR" GET "$ep" | jget 'd["status"]')" == ok ]] || { errors=$((errors+1)); echo "    błąd: $ep"; }
    done
    for fmt in txt csv jsonl; do
        code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PR/api.php/export/$fmt?month=$m")
        [[ $code == 200 ]] || { errors=$((errors+1)); echo "    błąd: export/$fmt $m ($code)"; }
    done
done
for ep in reports/stats reports/balance "reports/week?week=$(date +%G-W%V)" "sessions?date=$(date +%F)"; do
    [[ "$(api "$PR" GET "$ep" | jget 'd["status"]')" == ok ]] || { errors=$((errors+1)); echo "    błąd: $ep"; }
done
check "F2 wszystkie odczyty API dla miesięcy ${months%%,*}…${months##*,} bez błędów" [ $errors -eq 0 ]
check "F3 po odczytach plik bazy identyczny (sha256)" [ "$(sha256sum < "$RDB")" == "$h0" ]
check "F4 liczby wierszy, suma minut i powiązania z kalendarzem bez zmian" [ "$(counts)" == "$c0" ]
fi

# ---------------------------------------------------------------------------
section "G. Sieć: żaden serwer testowy nie łączył się z Google"
sleep 0.3
strace -f -qq -e trace=connect -o "$T/strace-control.log" php -r '@stream_socket_client("tcp://192.0.2.1:443", $e, $s, 0.2);'
check "G0 kontrola: wykrywanie działa (próba połączenia z 192.0.2.1 jest widoczna)" [ -n "$(external_connects "$T/strace-control.log")" ]
for s in A B D R; do
    [[ -f "$T/strace-$s.log" ]] || continue
    ext=$(external_connects "$T/strace-$s.log"); dns=$(dns_queries "$T/strace-$s.log")
    check "G-$s brak połączeń poza localhost i brak zapytań DNS (serwer $s)" [ -z "$ext$dns" ]
done

# ---------------------------------------------------------------------------
section "H. Prawdziwe pliki po wszystkich testach"
stop_servers; sleep 0.3
snapshot > "$T/snap-after.txt"
if diff -q "$T/snap-before.txt" "$T/snap-after.txt" >/dev/null; then
    ok "H1 prawdziwa baza, token/sekret kalendarza i _backup/ — bez zmian ($(wc -l < "$T/snap-after.txt") plików)"
else
    bad "H1 zmiana w prawdziwych plikach (może to być Twoja praca w aplikacji 7530 w trakcie testów):"
    diff "$T/snap-before.txt" "$T/snap-after.txt" | sed 's/^/    /'
fi

printf '\n\e[1mWynik: %d PASS, %d FAIL\e[0m   (pliki testowe: %s)\n' "$PASS" "$FAIL" "$T"
[[ $FAIL -eq 0 ]]
