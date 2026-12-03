<?php
// Jednorazowa (i powtarzalna w razie potrzeby) autoryzacja Google Calendar.
// Otwórz w przeglądarce: http://localhost:7530/gcal_auth.php
//
// Ten URL musi być dokładnie zarejestrowany jako "Authorized redirect URI" w Google Cloud
// Console (OAuth client typu "Web application") — Google przekierowuje tu z powrotem po
// zgodzie użytkownika, z parametrem ?code=... w query string.

declare(strict_types=1);

require_once __DIR__ . '/parser/gcal_helpers.php';

const GCAL_REDIRECT_URI = 'http://localhost:7530/gcal_auth.php';

// Demo/testowa baza: autoryzacja nadpisałaby prawdziwy token data/gcal_token.json.
if (is_alternate_db()) {
    http_response_code(403);
    exit('Google Calendar is disabled for a non-default database (WORKTIME_DB is set).');
}

function render_page(string $title, string $bodyHtml): never
{
    echo "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">"
        . "<link href=\"https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css\" rel=\"stylesheet\">"
        . "<title>$title — Time Tracking</title></head><body class=\"bg-light\">"
        . "<div class=\"container py-4\" style=\"max-width: 640px;\"><h1 class=\"h4 mb-3\">$title</h1>$bodyHtml</div>"
        . "</body></html>";
    exit;
}

if (isset($_GET['error'])) {
    render_page('Google Calendar authorization', '<div class="alert alert-danger">Authorization denied or failed: '
        . htmlspecialchars($_GET['error']) . '</div><a href="gcal_auth.php" class="btn btn-primary">Try again</a>');
}

if (isset($_GET['code'])) {
    try {
        $token = gcal_exchange_code($_GET['code'], GCAL_REDIRECT_URI);
        $calendarId = gcal_ensure_calendar($token['access_token']);
        render_page('Google Calendar authorization', '<div class="alert alert-success">Authorized successfully. '
            . 'Dedicated calendar ready: <code>' . htmlspecialchars($calendarId) . '</code></div>'
            . '<p>You can close this page and use the Calendar export button on session rows in '
            . '<a href="index.php">Time Tracking</a>.</p>');
    } catch (Throwable $e) {
        render_page('Google Calendar authorization', '<div class="alert alert-danger">'
            . htmlspecialchars($e->getMessage()) . '</div><a href="gcal_auth.php" class="btn btn-primary">Try again</a>');
    }
}

try {
    $config = gcal_client_config();
} catch (Throwable $e) {
    render_page('Google Calendar authorization', '<div class="alert alert-danger">'
        . htmlspecialchars($e->getMessage()) . '</div>');
}

$authUrl = $config['auth_uri'] . '?' . http_build_query([
    'client_id'     => $config['client_id'],
    'redirect_uri'  => GCAL_REDIRECT_URI,
    'response_type' => 'code',
    'scope'         => GCAL_SCOPE,
    'access_type'   => 'offline',
    // "select_account" wymusza wybór konta Google (nie pomija ekranu, nawet gdy przeglądarka
    // ma już zalogowane inne, domyślne konto) — istotne, gdy konto-tester różni się od
    // domyślnego. "consent" wymusza zwrócenie refresh_token przy każdej autoryzacji.
    'prompt'        => 'select_account consent',
]);

render_page('Google Calendar authorization', '<p>Click below to authorize this app to create events on a dedicated '
    . '"Work Time" calendar in your Google account.</p>'
    . '<a href="' . htmlspecialchars($authUrl) . '" class="btn btn-primary">Authorize with Google</a>');
