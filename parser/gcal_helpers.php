<?php
// Integracja z Google Calendar API — eksport pojedynczych sesji jako zdarzeń.
// Bez Composera/google-api-php-client: OAuth2 i wywołania REST robione ręcznie przez cURL.
// Używane przez gcal_auth.php (jednorazowa autoryzacja) i api.php (POST sessions/{id}/export-gcal).

require_once __DIR__ . '/db_path.php';

const GCAL_TIMEZONE = 'Europe/Warsaw';
const GCAL_SCOPE = 'https://www.googleapis.com/auth/calendar';
const GCAL_API_BASE = 'https://www.googleapis.com/calendar/v3';

// Google Calendar ma stałą paletę kolorów zdarzeń (colorId 1-11, nazwy z UI Google Calendar).
// Mapowanie na kolory już ustalone w projekcie dla Office/Home (patrz CLAUDE.md "Spis
// etykiet" i SPECIAL_DAY_COLORS w assets/charts.js) — najbliższe odpowiedniki z palety Calendar.
const GCAL_TYPE_COLORS = ['office' => '7', 'home' => '3']; // 7=Peacock (niebieski), 3=Grape (fioletowy)

// To samo dla dni specjalnych (kolory z reports.php/assets/charts.js, SPECIAL_DAY_COLORS).
// 'overtime_taken' dostaje Lavender, nie najbliższy Grape — żeby nie dzielić koloru z Home
// (decyzja użytkownika, 2026-06-21: odróżnienie ważniejsze niż wierność dokładnemu odcieniowi).
// 'info' nie ma wpisu — nie jest eksportowane (czysta adnotacja, bez bloku czasowego).
const GCAL_SPECIAL_DAY_COLORS = [
    'vacation'       => '2',  // Sage (zielony) ~ rgba(76,175,80)
    'L4'             => '11', // Tomato (czerwony) ~ rgba(244,67,54)
    'holiday'        => '5',  // Banana (złoty) ~ rgba(255,193,7)
    'day_off'        => '9',  // Blueberry (niebieski, inny odcień niż Office/Peacock) ~ rgba(33,150,243)
    'overtime_taken' => '1',  // Lavender (fioletowy, odrębny od Home/Grape)
];

function gcal_client_secret_path(): string
{
    return __DIR__ . '/../data/gcal_client_secret.json';
}

function gcal_token_path(): string
{
    return __DIR__ . '/../data/gcal_token.json';
}

// Wczytuje dane klienta OAuth (client_id/secret/auth_uri/token_uri) z pliku pobranego
// z Google Cloud Console. Klient jest typu "Web application", stąd klucz najwyższego
// poziomu "web" (patrz CLAUDE.md — sekcja o eksporcie do Google Calendar).
function gcal_client_config(): array
{
    $path = gcal_client_secret_path();
    if (!file_exists($path)) {
        throw new RuntimeException('Brak pliku data/gcal_client_secret.json — pobierz dane OAuth z Google Cloud Console.');
    }
    $json = json_decode(file_get_contents($path), true);
    if (!is_array($json) || !isset($json['web'])) {
        throw new RuntimeException('Nieprawidłowa zawartość data/gcal_client_secret.json (oczekiwano klucza "web").');
    }
    return $json['web'];
}

function gcal_load_token(): ?array
{
    $path = gcal_token_path();
    if (!file_exists($path)) {
        return null;
    }
    $json = json_decode(file_get_contents($path), true);
    return is_array($json) ? $json : null;
}

function gcal_save_token(array $token): void
{
    file_put_contents(gcal_token_path(), json_encode($token, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// Generyczne wywołanie POST (albo PATCH) przez cURL — używane zarówno do endpointu tokenu
// (form-urlencoded), jak i do wywołań Calendar API (JSON). Rzuca RuntimeException
// przy błędzie połączenia albo odpowiedzi != 2xx.
function gcal_http_request(string $url, array $headers, string $body, string $method = 'POST'): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_POSTFIELDS     => $body,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Błąd połączenia z Google API: $error");
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode($response, true);
    if ($status < 200 || $status >= 300) {
        $message = $data['error_description'] ?? $data['error']['message'] ?? $response;
        // Endpoint tokenu zwraca maszynowy kod w polu "error" (string, np. "invalid_grant") —
        // dołóż go do komunikatu, bo error_description bywa zmienne ("Bad Request" vs
        // "Token has been expired or revoked."), a kod jest stabilnym sygnałem do wykrycia
        // wygasłej autoryzacji w gcal_access_token(). (Calendar API ma tu obiekt, nie string.)
        $errorCode = is_string($data['error'] ?? null) ? $data['error'] : null;
        if ($errorCode !== null && stripos($message, $errorCode) === false) {
            $message = "$errorCode: $message";
        }
        throw new RuntimeException("Google API zwróciło błąd ($status): $message");
    }
    return is_array($data) ? $data : [];
}

function gcal_token_request(string $tokenUri, array $fields): array
{
    return gcal_http_request(
        $tokenUri,
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query($fields)
    );
}

// Wywołania Calendar API z treścią JSON: POST (utworzenie kalendarza/zdarzenia)
// albo PATCH (aktualizacja zdarzenia).
function gcal_api_request(string $url, array $jsonBody, string $accessToken, string $method = 'POST'): array
{
    return gcal_http_request(
        $url,
        ["Authorization: Bearer $accessToken", 'Content-Type: application/json'],
        json_encode($jsonBody, JSON_UNESCAPED_UNICODE),
        $method
    );
}

// Wymienia kod autoryzacyjny (z redirectu Google) na pierwszy access_token + refresh_token.
// Wywoływane wyłącznie przez gcal_auth.php podczas jednorazowego flow autoryzacji.
function gcal_exchange_code(string $code, string $redirectUri): array
{
    $config = gcal_client_config();
    $response = gcal_token_request($config['token_uri'], [
        'code'          => $code,
        'client_id'     => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'redirect_uri'  => $redirectUri,
        'grant_type'    => 'authorization_code',
    ]);

    // Zachowaj calendar_id z poprzedniej autoryzacji — każda ponowna autoryzacja (np. co 7
    // dni przy ekranie zgody w statusie "Testing") inaczej zerowała ID i gcal_ensure_calendar()
    // tworzył kolejny kalendarz "Work Time".
    $previous = gcal_load_token();
    $token = [
        'access_token'  => $response['access_token'],
        'refresh_token' => $response['refresh_token'] ?? null,
        'expires_at'    => time() + (int) ($response['expires_in'] ?? 3600),
        'calendar_id'   => $previous['calendar_id'] ?? null,
    ];
    if ($token['refresh_token'] === null) {
        throw new RuntimeException('Google nie zwróciło refresh_token — w konsoli OAuth consent screen ustaw prompt=consent i spróbuj ponownie (np. usuń wcześniejszy dostęp aplikacji na myaccount.google.com/permissions).');
    }
    gcal_save_token($token);
    return $token;
}

// Zwraca aktualny access_token, odświeżając go przez refresh_token, gdy wygasł.
// To jest punkt wejścia używany przez api.php przed każdym wywołaniem Calendar API.
function gcal_access_token(): string
{
    // Demo/testowa baza nie może pisać do prawdziwego kalendarza "Work Time".
    if (is_alternate_db()) {
        throw new RuntimeException('Google Calendar jest wyłączony dla bazy innej niż domyślna (WORKTIME_DB).');
    }

    $token = gcal_load_token();
    if ($token === null) {
        throw new RuntimeException('Brak autoryzacji Google Calendar — otwórz http://localhost:7530/gcal_auth.php w przeglądarce.');
    }

    if (($token['expires_at'] ?? 0) > time() + 60) {
        return $token['access_token'];
    }

    $config = gcal_client_config();
    try {
        $response = gcal_token_request($config['token_uri'], [
            'client_id'     => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'refresh_token' => $token['refresh_token'],
            'grant_type'    => 'refresh_token',
        ]);
    } catch (RuntimeException $e) {
        // Google odrzuciło refresh_token (invalid_grant / "Token has been expired or
        // revoked"). Najczęstsza przyczyna: ekran zgody OAuth w statusie "Testing" —
        // wtedy Google unieważnia refresh_token po 7 dniach (patrz README.md → Troubleshooting).
        // Zamień surowy komunikat Google na czytelną, wykonalną instrukcję.
        if (stripos($e->getMessage(), 'expired or revoked') !== false
            || stripos($e->getMessage(), 'invalid_grant') !== false) {
            throw new RuntimeException(
                'Autoryzacja Google Calendar wygasła — otwórz http://localhost:7530/gcal_auth.php '
                . 'i autoryzuj ponownie. Żeby nie wygasała co 7 dni, opublikuj ekran zgody OAuth '
                . '("In production") w Google Cloud Console (szczegóły w README.md → Troubleshooting).'
            );
        }
        throw $e;
    }

    $token['access_token'] = $response['access_token'];
    $token['expires_at']   = time() + (int) ($response['expires_in'] ?? 3600);
    gcal_save_token($token);

    return $token['access_token'];
}

// Szuka kalendarza o danej nazwie na liście kalendarzy użytkownika (tylko własne, owner).
function gcal_find_calendar_id(string $summary, string $accessToken): ?string
{
    $ch = curl_init(GCAL_API_BASE . '/users/me/calendarList?minAccessRole=owner');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer $accessToken"],
    ]);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($response === false || $status < 200 || $status >= 300) {
        throw new RuntimeException("Google API zwróciło błąd ($status) przy pobieraniu listy kalendarzy.");
    }
    foreach (json_decode($response, true)['items'] ?? [] as $calendar) {
        if (($calendar['summary'] ?? '') === $summary) {
            return $calendar['id'];
        }
    }
    return null;
}

// Tworzy dedykowany kalendarz "Work Time" przy pierwszym użyciu (nie główny kalendarz
// użytkownika) i zapamiętuje jego ID w pliku tokenu — kolejne wywołania tylko je odczytują.
function gcal_ensure_calendar(string $accessToken): string
{
    $token = gcal_load_token();
    if (!empty($token['calendar_id'])) {
        return $token['calendar_id'];
    }

    // Brak zapamiętanego ID (np. utracony plik tokenu) — najpierw poszukaj istniejącego
    // kalendarza "Work Time" na koncie, zamiast tworzyć kolejny.
    $existingId = gcal_find_calendar_id('Work Time', $accessToken);
    if ($existingId !== null) {
        $token['calendar_id'] = $existingId;
        gcal_save_token($token);
        return $existingId;
    }

    $created = gcal_api_request(GCAL_API_BASE . '/calendars', [
        'summary'  => 'Work Time',
        'timeZone' => GCAL_TIMEZONE,
    ], $accessToken);

    $token['calendar_id'] = $created['id'];
    gcal_save_token($token);

    return $created['id'];
}

// Koniec sesji jako dateTime. "24:00" (sesja do północy) nie jest dla Google poprawną godziną
// — zamieniamy je na 00:00 następnego dnia.
function gcal_end_datetime(string $date, string $endTime): string
{
    if ($endTime === '24:00') {
        return (new DateTime($date))->modify('+1 day')->format('Y-m-d') . 'T00:00:00';
    }
    return $date . 'T' . $endTime . ':00';
}

// Buduje treść zdarzenia Calendar dla jednej sesji (sessions.* wiersz z bazy).
// Wymaga, by sesja miała ustawione oba pola start_time i end_time (sprawdzane w api.php).
function gcal_session_event_body(array $session): array
{
    $typeLabels = ['office' => 'Office', 'home' => 'Home'];
    $summary = $typeLabels[$session['type']] ?? $session['type'];
    if (($session['notes'] ?? null) === 'Conference') {
        $summary .= ' (Conference)';
    }

    $event = [
        'summary' => $summary,
        'start'   => ['dateTime' => $session['date'] . 'T' . $session['start_time'] . ':00', 'timeZone' => GCAL_TIMEZONE],
        'end'     => ['dateTime' => gcal_end_datetime($session['date'], $session['end_time']), 'timeZone' => GCAL_TIMEZONE],
    ];
    if (isset(GCAL_TYPE_COLORS[$session['type']])) {
        $event['colorId'] = GCAL_TYPE_COLORS[$session['type']];
    }
    if (!empty($session['notes']) && $session['notes'] !== 'Conference') {
        $event['description'] = $session['notes'];
    }

    return $event;
}

// Tworzy zdarzenie Calendar dla sesji, zwraca jego ID.
function gcal_create_session_event(array $session, string $calendarId, string $accessToken): string
{
    $url = GCAL_API_BASE . '/calendars/' . rawurlencode($calendarId) . '/events';
    $created = gcal_api_request($url, gcal_session_event_body($session), $accessToken);

    return $created['id'];
}

// Aktualizuje istniejące zdarzenie sesji po jej edycji (tytuł, kolor, godziny, opis).
function gcal_update_session_event(array $session, string $calendarId, string $accessToken): void
{
    // PATCH zostawia pominięte pola bez zmian — pusty opis czyści usuniętą notatkę.
    $event = gcal_session_event_body($session) + ['description' => ''];
    $url = GCAL_API_BASE . '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($session['gcal_event_id']);
    gcal_api_request($url, $event, $accessToken, 'PATCH');
}

// Buduje treść całodniowego zdarzenia Calendar dla dnia specjalnego (special_days.* wiersz).
// Google Calendar wymaga dla zdarzeń całodniowych, by 'end.date' był dniem PO (wykluczająco)
// — to samo 'date' co start dałoby zdarzenie zerowej długości. Nie wywoływać dla type='info'
// (sprawdzane w api.php) — to czysta adnotacja, bez sensownego odpowiednika w Calendar.
function gcal_special_day_event_body(array $specialDay): array
{
    $labels = [
        'vacation'       => 'Vacation',
        'L4'             => 'Sick leave',
        'holiday'        => 'Holiday',
        'day_off'        => 'Day off',
        'overtime_taken' => 'Overtime taken',
    ];
    $nextDay = (new DateTime($specialDay['date']))->modify('+1 day')->format('Y-m-d');

    $event = [
        'summary' => $labels[$specialDay['type']] ?? $specialDay['type'],
        'start'   => ['date' => $specialDay['date']],
        'end'     => ['date' => $nextDay],
    ];
    if (isset(GCAL_SPECIAL_DAY_COLORS[$specialDay['type']])) {
        $event['colorId'] = GCAL_SPECIAL_DAY_COLORS[$specialDay['type']];
    }
    if (!empty($specialDay['notes'])) {
        $event['description'] = $specialDay['notes'];
    }

    return $event;
}

// Tworzy zdarzenie Calendar dla dnia specjalnego, zwraca jego ID.
function gcal_create_special_day_event(array $specialDay, string $calendarId, string $accessToken): string
{
    $url = GCAL_API_BASE . '/calendars/' . rawurlencode($calendarId) . '/events';
    $created = gcal_api_request($url, gcal_special_day_event_body($specialDay), $accessToken);

    return $created['id'];
}

// Aktualizuje istniejące zdarzenie dnia specjalnego po jego edycji (tytuł, kolor, opis).
function gcal_update_special_day_event(array $specialDay, string $calendarId, string $accessToken): void
{
    // Pusty opis czyści usuniętą notatkę (jak w gcal_update_session_event()).
    $event = gcal_special_day_event_body($specialDay) + ['description' => ''];
    $url = GCAL_API_BASE . '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($specialDay['gcal_event_id']);
    gcal_api_request($url, $event, $accessToken, 'PATCH');
}

// Usuwa zdarzenie z Google Calendar — wywoływane przy usunięciu sesji albo dnia specjalnego,
// który był wcześniej wyeksportowany (oba mają gcal_event_id, więc ta funkcja jest wspólna).
// 404/410 (zdarzenie już nie istnieje, np. usunięte ręcznie w Calendar) liczy się jako sukces
// — nie ma już nic do usunięcia.
function gcal_delete_event(string $calendarId, string $eventId, string $accessToken): void
{
    $url = GCAL_API_BASE . '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($eventId);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => 'DELETE',
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer $accessToken"],
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Błąd połączenia z Google API: $error");
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (($status < 200 || $status >= 300) && $status !== 404 && $status !== 410) {
        throw new RuntimeException("Google API zwróciło błąd ($status) przy usuwaniu zdarzenia.");
    }
}
