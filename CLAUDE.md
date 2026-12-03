# CLAUDE.md — Projekt: worktime-tracker
> Instrukcja dla Claude Code (czytana automatycznie na starcie sesji): opis projektu,
> architektura, zasady biznesowe i formaty plików. Opis dla ludzi: `README.md`.

---

## Opis projektu

Aplikacja webowa do ewidencji czasu pracy.
Jeden użytkownik (lokalnie, Linux). PHP + Bootstrap 5 + SQLite.
Bez Dockera. Uruchamiana jako serwer `php -S localhost:7530` (zwykle usługa `systemd --user`,
autostart po zalogowaniu — patrz `README.md`).

> 🔑 **Port 7530 — mnemonik:** to "7h30min" (7:30) bez separatora — dzienna norma czasu
> pracy = 450 min = 7h30min (patrz "Zasady biznesowe" → "Norma czasu pracy"). Stąd port.
> Demo na fikcyjnych danych: port **7531** (patrz "Uruchomienie").

Główne moduły:
1. **Import** — wczytywanie danych z plików TXT, CSV i JSONL
2. **Rejestracja** — bieżące śledzenie (wchodzę/wychodzę, biuro/dom)
3. **Raporty** — miesięczny, tygodniowy, statystyki nadgodzin, saldo bieżącego miesiąca
4. **Google Calendar** (opcjonalnie) — jednostronny eksport sesji: aplikacja jest głównym
   źródłem prawdy o czasie pracy, kalendarz jest tylko jej odbiciem

---

## Stack techniczny

- **PHP 8.x** — backend, bez Composera, bez frameworków
- **SQLite** — baza danych (plik: `data/worktime-tracker.db`, inny przez `WORKTIME_DB`)
- **Bootstrap 5** — UI (przez CDN)
- **Chart.js** — wykresy w raportach (przez CDN)
- **Vanilla JS + fetch API** — komunikacja frontend ↔ backend
- **Python** — pomocniczo (skrypt zrzutów ekranu, Playwright)

---

## Struktura katalogów i rola plików

```
worktime-tracker/
├── CLAUDE.md              ← ten plik: instrukcja dla Claude Code
├── README.md, LICENSE     ← opis dla ludzi, licencja MIT
├── index.php              ← strona główna: dzisiejsze sesje + przyciski start/stop + saldo
├── manual.php             ← ręczne dodawanie i edycja wpisów; import i eksport plików; backup
├── reports.php            ← raporty: miesięczny (tabela + wykres), tygodniowy, statystyki
├── api.php                ← REST API: cała logika zapisu/odczytu, zwraca JSON
├── gcal_auth.php          ← jednorazowa autoryzacja OAuth Google Calendar
├── init.php               ← CLI: tworzy pustą bazę ze schematu data/init.sql
├── backup.php             ← CLI: backup dzienny (rotacja) + miesięczny do _backup/
├── migrate_add_gcal.php   ← CLI: jednorazowa migracja (kolumny gcal_event_id)
├── import_txt.php         ← CLI: import pliku TXT (php import_txt.php plik.txt)
├── import_csv.php         ← CLI: import pliku CSV (php import_csv.php plik.csv)
├── import_jsonl.php       ← CLI: import pliku JSONL (php import_jsonl.php plik.jsonl)
├── parser/
│   ├── db_path.php        ← ścieżka do bazy (WORKTIME_DB), wykrywanie bazy innej niż domyślna
│   ├── txt_parser.php     ← algorytm parsowania plików TXT → struktury danych
│   ├── jsonl_parser.php   ← algorytm parsowania plików JSONL → struktury danych
│   ├── csv_parser.php     ← algorytm parsowania plików CSV → struktury danych
│   ├── import_helpers.php ← wspólna logika zapisu sparsowanych dni do bazy
│   ├── export_helpers.php ← eksport danych z bazy do TXT/CSV/JSONL
│   ├── report_helpers.php ← obliczenia raportów (normy, overtime, tygodnie)
│   └── gcal_helpers.php   ← integracja z Google Calendar API
├── tools/
│   ├── generate_demo_data.php ← generator fikcyjnych danych demo (stałe ziarno)
│   └── make_screenshots.py    ← zrzuty ekranu do README z bazy demo (Playwright)
├── data/
│   ├── init.sql           ← schemat bazy
│   ├── worktime-tracker.db ← baza SQLite (gitignored)
│   └── demo/              ← fikcyjne dane demo (2026-01..03) w TXT/CSV/JSONL
├── screenshots/           ← zrzuty ekranu do README (z danych demo)
└── assets/
    ├── app.js             ← logika JS: fetch API, interakcje UI (index.php)
    ├── manual.js          ← logika JS dla manual.php
    ├── reports.js         ← logika JS dla reports.php
    └── charts.js          ← wykresy Chart.js, kolory typów dni
```

> **Skrypty CLI** (`import_*.php`) robią dokładnie to samo co import przez UI (`manual.php`) —
> przydatne, gdy serwer nie działa albo przy imporcie skryptem/cronem.

### Dlaczego taka struktura?

- **api.php jako centrum** — cały zapis i odczyt danych idzie przez API (JSON).
  Dzięki temu index.php, manual.php i reports.php są "głupie" — tylko wyświetlają,
  nie dotykają bazy bezpośrednio. Łatwo testować i rozbudowywać.
- **parser/ osobno** — algorytm parsowania TXT jest skomplikowany (wiele formatów,
  wyjątki, weryfikacja arytmetyki). Osobny katalog = można testować niezależnie.
- **data/ osobno** — baza i pliki danych oddzielone od kodu. Łatwy backup.
- **assets/ osobno** — pliki statyczne (JS) oddzielone od PHP. Standardowy układ webowy.

---

## Baza danych SQLite

Schemat: `data/init.sql`.

```sql
-- Sesje pracy (każdy blok godzin = jeden wiersz)
CREATE TABLE sessions (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    date          TEXT NOT NULL,           -- YYYY-MM-DD
    type          TEXT NOT NULL,           -- 'office' | 'home'
    start_time    TEXT,                    -- HH:MM (NULL jeśli czas nieznany, np. "2h")
    end_time      TEXT,                    -- HH:MM (NULL jeśli sesja jeszcze otwarta)
    duration      INTEGER,                 -- minuty
    notes         TEXT,
    source        TEXT DEFAULT 'manual',   -- 'manual' | 'import_txt' | 'import_csv' | 'import_jsonl'
    created_at    TEXT DEFAULT (datetime('now')),
    gcal_event_id TEXT                     -- ID zdarzenia w Google Calendar, NULL = nie wyeksportowano
);

-- Dni specjalne (nie są sesjami, ale wpływają na raporty)
CREATE TABLE special_days (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    date          TEXT NOT NULL UNIQUE,    -- YYYY-MM-DD
    type          TEXT NOT NULL,           -- 'L4' | 'overtime_taken' | 'holiday' | 'day_off' | 'vacation' | 'info'
    notes         TEXT,
    gcal_event_id TEXT
);
```

---

## Zasady biznesowe

"Zasady biznesowe" to reguły dziedziny problemu — nie techniczne, ale merytoryczne.
Mówią systemowi JAK interpretować dane i liczyć wyniki. Poniżej kompletna lista:

### Norma czasu pracy

- 1 dzień roboczy = **450 minut = 7h30min**
- **Norma miesięczna** = liczba dni roboczych (Pon-Pt) w miesiącu × 450 min
- **Norma efektywna** = norma miesięczna − (liczba dni L4 + dzień wolny `[W]` + święto `[S]` + urlop `[U]`
  + odbiór nadgodzin `[OD]`) × 450 min — odbiór nadgodzin to inna forma urlopu (dzień już
  "zapłacony" z banku nadgodzin), więc liczy się tak samo jak urlop/L4 w kwestii normy
- Raport pokazuje obie wartości, gdy wystąpił którykolwiek z powyższych

Przykład — luty 2026 z danych demo (L4: 9-13.02, 5 dni):
```
Norma pełna:      20 dni × 450 = 9000 min
Norma efektywna:  15 dni × 450 = 6750 min  (20 − 5 = 15)
```

### Co idzie do TOTAL (suma przepracowanych minut)

**Wszystko** — bez wyjątków:
- praca w biurze (Pon-Pt)
- praca w domu (Pon-Pt)
- praca w weekend (Sob, Niedz)
- praca wykonana w dniu L4 (byłeś chory ale coś zrobiłeś)

### Konferencja

- Nie jest osobnym typem sesji w bazie — zdarza się bardzo rzadko i nie zasługuje na osobną
  kategorię. Zapisywana jako `type='office'` z notatką `notes='Conference'` (widoczna jako
  chmurka/tooltip nad wpisem w manual.php)
- Parser TXT rozpoznaje znacznik `[K]`, ale mapuje go na biuro + notatkę, nie na osobny typ

### L4 — zwolnienie lekarskie

- Dni L4 **nie wliczają się do normy** (bo formalnie nie pracujesz)
- Praca wykonana mimo L4 **wlicza się do TOTAL**
- Kolumna `week` w CSV dla dni L4: wpisujemy `L4` zamiast W1/W2/W3/W4
- Jeśli cały tydzień był L4 → cały tydzień ma etykietę `L4`

### Dzień wolny `[W]`, święto `[S]`, urlop `[U]`

- Działają tak samo jak L4 w kwestii normy: każdy taki dzień **odejmuje 450 min od normy efektywnej**
- Praca wykonana mimo to (rzadkość, ale możliwa) **wlicza się do TOTAL**, tak jak przy L4
- To trzy osobne etykiety/typy w `special_days` (`day_off`, `holiday`, `vacation`) — rozróżniane w raportach, ale identyczne w wpływie na normę

### Odbiór nadgodzin (`overtime_taken`)

- Zaznaczasz konkretny dzień jako "odbiór nadgodzin" — to inna forma urlopu: dzień, w którym
  nie jest oczekiwana praca, bo jest już "zapłacony" z banku nadgodzin
- **Odejmuje 450 min od normy efektywnej** (tak jak L4/urlop/święto/dzień wolny) — inaczej dzień
  ten liczyłby się jako deficyt w normie ORAZ byłby odjęty z puli nadgodzin, czyli podwójne
  obciążenie tego samego dnia
- System dodatkowo odejmuje **450 min** z (narastającej) puli nadgodzin za ten dzień —
  to jest to jedyne miejsce, gdzie faktycznie "wydajesz" zgromadzone nadgodziny
- Bez zaznaczenia = normalny dzień wolny (np. weekend) — nic nie odejmuje

### Tygodnie w miesiącu (kolumna `week`)

- W1 = pierwszy tydzień roboczy miesiąca (nie musi zaczynać się od 1. dnia)
- W2, W3, W4 = kolejne tygodnie
- L4 = zamiast Wx, gdy dzień był dniem zwolnienia lekarskiego
- To tylko **etykieta w tabeli** ułatwiająca czytanie raportów

---

## Spis etykiet — typy, znaczniki, kolory

Jedno miejsce odniesienia zbierające wszystkie typy używane w aplikacji, ich znaczniki w
plikach TXT i kolory w raportach (`reports.php`) — żeby nie szukać po kodzie. Kolory w UI są
generowane z `SPECIAL_DAY_COLORS`/`SPECIAL_DAY_BADGE_COLORS`/`WEEKEND_COLORS` w `assets/charts.js`
(jedno źródło prawdy) — jeśli te wartości się zmienią, zaktualizuj też tę tabelę.

### Typy sesji (`sessions.type`)

| Typ | Etykieta w UI | Znacznik TXT | Kolor na wykresie |
|---|---|---|---|
| `office` | Office | `[B]` (też: brak znacznika) | niebieski `#0d6efd` |
| `home` | Home | `[D]` | fioletowy `#6f42c1` |

Konferencja **nie jest** osobnym typem — to `office` z `notes='Conference'`, znacznik TXT `[K]`
(patrz sekcja "Konferencja" wyżej).

### Typy dni specjalnych (`special_days.type`)

| Typ | Etykieta w UI | Znacznik TXT | Kolor (badge/wykres) | Wpływ na normę / nadgodziny |
|---|---|---|---|---|
| `vacation` | Vacation | `[U]` | zielony `rgba(76,175,80)` | -450 min normy efektywnej |
| `L4` | Sick leave | `[L4]` | czerwony `rgba(244,67,54)` | -450 min normy efektywnej |
| `holiday` | Holiday (w legendzie z dopiskiem "public/religious holiday" — w badge'ach/tooltipach krótkie "Holiday") | `[S]` | złoty `rgba(255,193,7)` | -450 min normy efektywnej |
| `day_off` | Day off | `[W]` | niebieski `rgba(33,150,243)` | -450 min normy efektywnej |
| `overtime_taken` | Overtime taken | `[OD]` | fioletowy `rgba(156,39,176)` | -450 min normy efektywnej **oraz** -450 min z puli nadgodzin |
| `info` | Info | brak znacznika (tylko przez UI/API/JSONL) | szary `rgba(158,158,158)` | brak — czysta adnotacja |

**Holiday vs Vacation:** `holiday` = święto ustawowe/państwowe lub religijne, ta sama data dla
wszystkich (np. Wielkanoc, Konstytucja 3 Maja) — nie "bierzesz" go z urlopu. `vacation` = urlop,
dni które wybierasz i zgłaszasz pracodawcy, z limitowanego rocznego budżetu. Etykieta "Holiday"
w samej legendzie (`reports.php` → "Show/hide legend") ma dopisek "(public/religious holiday)",
żeby nie kojarzyło się z angielskim "holiday" = wakacje; w kompaktowych badge'ach/tooltipach
(tabela, wykres) zostaje krótkie "Holiday".

**`day_off`:** kategoria "wszystko inne" dla dnia wolnego, który nie jest urlopem, świętem, L4
ani odbiorem nadgodzin — np. dzień wolny ogłoszony przez pracodawcę poza świętem ustawowym
(dzień mostkowy między świętem a weekendem), nieformalny dzień wolny bez formalnego zgłoszenia
urlopu, albo jakikolwiek inny powód. Wpływ na normę identyczny jak inne typy redukujące normę
(-450 min).

### Weekend (tło na wykresie — nie jest typem w bazie)

| Dzień | Kolor |
|---|---|
| Sobota | niebiesko-szary `rgba(144,164,174)` |
| Niedziela | szary `rgba(176,190,197)` |

Kolor dnia specjalnego ma priorytet nad kolorem weekendu, gdy się nakładają (np. urlop wzięty
w sobotę pokazuje się jako zielony, nie szary).

---

## Format pliku TXT (wejście do parsera)

Parser musi rozpoznawać i obsługiwać **dwa formaty** — wykrywa który na podstawie
wzorca linii nagłówkowej dnia (patrz "Wykrywanie formatu" poniżej).

### Format historyczny
```
HH:MM - HH:MM -> HH:MM (XXX minut)
Dzień tygodnia, DD miesiąc
```
```
[B] HH:MM - HH:MM (XXX min)      ← biuro
[D] HH:MM - HH:MM (XXX min)      ← dom, z godzinami
[D] 2h                            ← dom, bez godzin (tylko czas trwania)
[OD] wolne-Odbiór nadgodzin       ← odbiór nadgodzin
```

Zasady parsera (format historyczny):
- Strzałki (`->`, `--->`, `-->>`) ignoruj — bez znaczenia
- Wartość w nawiasach (minuty) = źródło prawdy. Różnica > 1 min vs obliczona → flaguj CHECK
- Brak znacznika `[B]/[D]` = domyślnie biuro (wsteczna kompatybilność)
- Brak minut → oblicz z godzin, oznacz CALCULATED

Przykłady parsowania:
```
09:00 - 18:45 --->> 09:45 (585 minut)
→ office 9:00-18:45, 585 min, OK

2h + 8:50 - 18:30 --> 09:40 (580 minut) +2h
→ office 8:50-18:30 (580 min) + home bez godzin (120 min) + home bez godzin (120 min)

3h 6:00-9:00 + 9:05-18:30 --> 09:25 (565 minut)
→ home 6:00-9:00 (180 min) + office 9:05-18:30 (565 min)

wolne-Odbiór nadgodzin
→ special_day: overtime_taken, odejmuje 450 min z puli
```

### Nowy format (bieżący)

Nagłówek to **sama data** w formacie `YYYY.MM.DD` lub `YYYY-MM-DD` (bez dnia tygodnia — parser
wylicza dzień tygodnia programowo z daty). Pod nagłówkiem następuje jedna lub
więcej linii sesji, należących do tej daty, aż do napotkania kolejnego nagłówka.

```
2026.06.01
[B] HH:MM - HH:MM        ← biuro
[D] HH:MM - HH:MM        ← dom, z podanymi godzinami
[D] 2h                     ← dom, bez godzin → wartość domyślna 2h (120 min)
[K] HH:MM - HH:MM        ← konferencja, z podanymi godzinami (zapisywana jako biuro + notatka)
[K]                       ← konferencja, bez godzin → cały dzień pracy (450 min), biuro + notatka
HH:MM - HH:MM             ← brak etykiety = domyślnie biuro
[W]                       ← dzień wolny (special_day: day_off, odejmuje 450 min od normy)
[S]                       ← święto (special_day: holiday, odejmuje 450 min od normy)
[U]                       ← urlop (special_day: vacation, odejmuje 450 min od normy)
```

Zasady parsera (nowy format):
- **Brak minut w nawiasie** — czas trwania liczony zawsze z różnicy
  `HH:MM - HH:MM` (koniec − początek), nie wpisujemy go do pliku.
- `[D]` (dom) ma dwa warianty zapisu:
  - z godzinami `[D] HH:MM - HH:MM` → minuty liczone z różnicy godzin
  - bez godzin `[D] 2h` → wartość domyślna **2h (120 min)**, gdy faktyczne godziny nie są podane
- `[K]` (konferencja) nie jest osobnym typem — zapisz jako `type='office'`, `notes='Conference'`.
  Bez podanych godzin = przyjmij cały dzień pracy, czyli **450 min (7h30min)**.
  Z podanymi godzinami = minuty liczone normalnie z różnicy godzin.
- Brak znacznika `[B]/[D]/[K]` = domyślnie biuro (jak w formacie historycznym).
- `[OD]` (odbiór nadgodzin) działa tak jak w formacie historycznym.
- `[W]`/`[S]`/`[U]` (dzień wolny/święto/urlop) — każdy odejmuje 450 min od normy efektywnej,
  tak jak L4. Sama linia z etykietą wystarczy, bez godzin.

Wykrywanie formatu: linia nagłówkowa w postaci czystej daty → nowy format. Linia w postaci
`Dzień tygodnia, DD miesiąc` → format historyczny. Parser obsługuje plik mieszający oba formaty,
traktując każdy blok dnia niezależnie wg jego własnego nagłówka.

---

## Format pliku JSONL (wejście/wyjście)

Każda niepusta linia pliku to jeden obiekt JSON opisujący jeden dzień. Plik ma rozszerzenie `.jsonl`.

```jsonl
{"date": "2026-06-02", "sessions": [{"type": "office", "start": "08:50", "end": "17:20"}]}
{"date": "2026-06-03", "sessions": [{"type": "home", "hours": 2}, {"type": "office", "start": "08:50", "end": "18:30"}, {"type": "home", "minutes": 120}]}
{"date": "2026-06-04", "sessions": [{"type": "conference", "start": "09:00", "end": "17:30"}]}
{"date": "2026-06-05", "special": "overtime_taken"}
{"date": "2026-06-06", "special": "L4"}
{"date": "2026-06-07", "special": "L4", "sessions": [{"type": "office", "start": "10:00", "end": "12:00"}]}
{"date": "2026-06-08", "special": "vacation"}
{"date": "2026-06-09", "special": "holiday", "note": "Wielkanoc"}
{"date": "2026-06-10", "special": "info", "note": "Wyjazd"}
```

**Reguły sesji** — dwa warianty, nie można mieszać:
- z godzinami: `"start"` + `"end"` (oba wymagane, format `"HH:MM"`)
- bez godzin: `"minutes"` (liczba całkowita) **lub** `"hours"` (liczba, np. `2` lub `2.5`)
- eksport zawsze używa `"minutes"` (spójnie z bazą); import akceptuje oba

**Typy sesji:** `"office"`, `"home"`, `"conference"` — `conference` mapuje na
`type='office'` + `notes='Conference'` w bazie, odwracalne przy eksporcie.

**Typy dni specjalnych** (`"special"`): `"L4"`, `"overtime_taken"`, `"holiday"`,
`"day_off"`, `"vacation"`, `"info"` — identyczne z wartościami `special_days.type` w bazie.

**`"note"`** dozwolone przy każdym typie `"special"`. W odróżnieniu od formatu TXT,
notatki dni specjalnych są w pełni eksportowane i importowane.

**Dzień z `"special"` + `"sessions"`** — oba pola jednocześnie = praca wykonana mimo L4/urlopu.

---

## Format CSV (wejście/wyjście)

```
date,week,day,office:start,office:end,office:h:min,office:min,
remote:start,remote:end,remote:h:min,remote:min,total:min
```

Separator: przecinek. Puste pola: puste (nie zero, nie myślnik).

---

## Dane demo (`data/demo/`)

Fikcyjne dane 2026-01..2026-03 w trzech formatach (`demo-YYYYMM.txt|csv|jsonl`), generowane
deterministycznie (stałe ziarno) przez `php tools/generate_demo_data.php` funkcjami eksportu
aplikacji. Pokrywają wszystkie typy sesji i dni specjalnych oraz przypadki brzegowe
(konferencja z/bez godzin, praca w L4, praca w weekend, sesja domowa bez godzin).

| Miesiąc | Dni robocze | Dni specjalne | Overtime (miesiąc) |
|---|---|---|---|
| 2026-01 | 22 | 2× S, 1× W | +1255 min |
| 2026-02 | 20 | 5× L4, 1× info | +1050 min |
| 2026-03 | 22 | 5× U, 2× OD | +705 min (saldo −195 min po odjęciu 2× OD) |

Zrzuty ekranu do README: `python3 tools/make_screenshots.py` (buduje `data/demo.db`).

---

## API endpoints

```
GET    /api.php/sessions?date=YYYY-MM-DD   → sesje z dnia
GET    /api.php/sessions?month=YYYY-MM     → sesje z miesiąca
POST   /api.php/sessions/start             → {"type":"office"|"home","start_time":"HH:MM"}
POST   /api.php/sessions/stop              → {"id":N,"end_time":"HH:MM"}
POST   /api.php/sessions                   → ręczne dodanie wpisu
PUT    /api.php/sessions/{id}              → edycja
DELETE /api.php/sessions/{id}              → usunięcie
POST   /api.php/sessions/{id}/export-gcal  → eksport sesji do Google Calendar

GET    /api.php/special_days?month=YYYY-MM → dni specjalne
POST   /api.php/special_days               → dodanie dnia specjalnego
PUT    /api.php/special_days/{date}        → edycja
DELETE /api.php/special_days/{date}        → usunięcie
POST   /api.php/special_days/{date}/export-gcal → eksport do Google Calendar

GET    /api.php/reports/month?month=YYYY-MM  → raport miesięczny
GET    /api.php/reports/week?week=YYYY-WNN   → raport tygodniowy
GET    /api.php/reports/stats                → statystyki overtime narastające
GET    /api.php/reports/balance              → saldo bieżącego miesiąca do wczoraj + dziś + pula nadgodzin

POST   /api.php/import/txt|csv|jsonl         → wczytaj plik
GET    /api.php/export/txt|csv|jsonl?month=YYYY-MM → eksport miesiąca (plik do pobrania)
GET    /api.php/backup/db                    → kopia bazy do _backup/
```

Każdy endpoint zwraca JSON: `{"status":"ok","data":{...}}` lub `{"status":"error","message":"..."}`,
poza `export/*`, które zwracają plik (`Content-Disposition: attachment`).

### Eksport — ograniczenia formatu

- **TXT** używa nowego formatu z nawiasami (`[B]/[D]/[K]/[W]/[S]/[U]/[OD]`). Sesja typu
  `office` z `notes='Conference'` eksportuje się jako `[K]`. Inne notatki sesji są dopisywane
  jako czytelny komentarz (`-- tekst`), ale **nie wracają przy ponownym imporcie** — parser
  nie ma składni do ich odczytania, tylko `[K]`/`Conference` jest w pełni odwracalne.
- Dni specjalne typu `info` **nie mają znacznika** w formacie TXT (parser go nie rozpoznaje) —
  dzień bez sesji i z samym `info` jest pomijany przy eksporcie.
- Notatki dni specjalnych (`special_days.notes`) **nie są eksportowane do TXT** — import TXT
  zawsze zapisuje `notes=null` dla dni specjalnych. Pełną wierność daje JSONL.
- **CSV** rozpoznaje tylko `L4` w kolumnie `week`. Inne typy dni specjalnych (urlop/święto/dzień
  wolny/odbiór nadgodzin/info) **nie mają reprezentacji w CSV** i są tracone przy eksporcie do
  tego formatu — do pełnej wierności użyj JSONL.

---

### Google Calendar — ważne
- Eksport jednostronny: baza → kalendarz „Work Time” (`parser/gcal_helpers.php`, bez Composera).
- Błąd „Token has been expired or revoked” (co ~7 dni): ponownie autoryzuj na
  `http://localhost:7530/gcal_auth.php`; trwale: OAuth consent screen → „In production”.
- Nie zmieniać `calendar_id` ręcznie i nie usuwać kalendarza „Work Time”.
- Sekrety (w `.gitignore`): `data/gcal_client_secret.json`, `data/gcal_token.json`.
- Wyłączone dla bazy innej niż domyślna (`WORKTIME_DB`) — demo nie pisze do kalendarza.

### ⚠️ Przywracanie backupu — tylko ręcznie (świadoma decyzja)
- NIE dodawać importu/przywracania bazy przez UI ani API (ryzyko nadpisania danych),
  chyba że użytkownik wyraźnie o to poprosi.
- Przywracanie: zatrzymaj serwer →
  `cp _backup/worktime-tracker-backup-<data>.db data/worktime-tracker.db` → uruchom serwer.

---

- ⚠️ Testy NIGDY na prawdziwej bazie `data/worktime-tracker.db` — używaj osobnej bazy przez
  `WORKTIME_DB` (np. `data/demo.db`) albo bazy w pamięci.

---

## Zasady kodowania

- Kod i nazwy zmiennych po **angielsku**, komentarze po **polsku**
- Bez Composera, bez frameworków PHP
- Bootstrap 5 i Chart.js przez CDN
- Każda funkcja robi jedną rzecz
- Commit po każdym działającym kroku

---

## Uruchomienie

- Port **7530** (= norma 7h30): `php -S localhost:7530` w katalogu projektu; w praktyce usługa
  `systemd --user` (przykładowy plik usługi w `README.md`). Zmiany PHP/JS nie wymagają restartu.
- Demo: `WORKTIME_DB=data/demo.db php -S localhost:7531` (kroki w `README.md` → "Try the demo").
  Dla bazy innej niż domyślna backup i Google Calendar są wyłączone (`parser/db_path.php`).
- Nowa maszyna: `php8.x-sqlite3`; `date.timezone = Europe/Warsaw` w `php.ini` CLI
  (inaczej złe daty sesji po północy); `php init.php`.
- Backup: `backup.php` → `_backup/` (dzienny, rotacja 10 + miesięczny archiwalny), uruchamiany
  cronem albo timerem `systemd --user` o 03:00. Pomija backup, jeśli dzisiejszy już istnieje.
