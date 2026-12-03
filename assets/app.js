const API_BASE = 'api.php';

const TYPE_LABELS = { office: 'Office', home: 'Home' };

// Etykiety i kolory dni specjalnych — kopia z assets/reports.js / assets/charts.js
// (charts.js nie jest tu ładowany, żeby nie ciągnąć za sobą zależności od Chart.js).
const SPECIAL_LABELS = {
    vacation: 'Vacation', L4: 'Sick leave', holiday: 'Holiday', day_off: 'Day off',
    overtime_taken: 'Overtime taken', info: 'Info',
};
const SPECIAL_DAY_BADGE_COLORS = {
    vacation:       'rgba(76, 175, 80, 0.55)',
    L4:             'rgba(244, 67, 54, 0.55)',
    holiday:        'rgba(255, 193, 7, 0.65)',
    day_off:        'rgba(33, 150, 243, 0.55)',
    overtime_taken: 'rgba(156, 39, 176, 0.55)',
    info:           'rgba(158, 158, 158, 0.50)',
};

function todayStr() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function nowHHMM() {
    const d = new Date();
    return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

// Bieżąca godzina zaokrąglona do najbliższych 5 minut (np. 14:32 -> 14:30, 14:33 -> 14:35).
function nowHHMMRounded5() {
    const d = new Date();
    const rounded = Math.round((d.getHours() * 60 + d.getMinutes()) / 5) * 5;
    const h = Math.floor(rounded / 60) % 24;
    const m = rounded % 60;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

function formatMinutes(min) {
    if (min === null || min === undefined) return '—';
    const h = Math.floor(min / 60);
    const m = min % 60;
    return h > 0 ? `${h}h ${m}min` : `${m}min`;
}

// Wersja ze znakiem dla sald (formatMinutes nie obsługuje wartości ujemnych).
function formatSignedMinutes(min) {
    const sign = min > 0 ? '+' : (min < 0 ? '-' : '');
    return sign + formatMinutes(Math.abs(min));
}

// Klawisze Up/Down oraz scroll kółkiem myszy na natywnym <input type="time"> domyślnie
// zmieniają wybrany segment (godzina/minuta) o 1, ignorując atrybut step — inaczej niż klik
// na natywne strzałki spinnera, które step respektują. `preventDefault()` na keydown NIE
// blokuje tego natywnego kroku w Chrome (w przeciwieństwie do <input type="number">), więc
// zamiast z nim walczyć: zapamiętujemy wartość sprzed strzałki/scrolla, dajemy przeglądarce
// zmienić ją natywnie o 1 min, a w zdarzeniu 'input' korygujemy do pełnego kroku 5 min w tym
// samym kierunku. Ręczne wpisywanie cyfr nie przechodzi przez ten kod (brak poprzedzającego
// keydown/wheel), więc wpisanie dokładnej minuty nadal działa bez ingerencji.
function enforceTimeStep(input) {
    let before = null;
    const captureBefore = () => { before = input.value; };

    input.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') captureBefore();
    });
    input.addEventListener('wheel', captureBefore, { passive: true });

    input.addEventListener('input', () => {
        if (before === null) return;
        const prev = before;
        before = null;
        if (!prev || !input.value) return;
        const [oh, om] = prev.split(':').map(Number);
        const [nh, nm] = input.value.split(':').map(Number);
        if (nm === om && nh !== oh) return;  // strzałka zmieniła segment godziny — zostaw bez korekty
        let diff = (nh * 60 + nm) - (oh * 60 + om);
        if (diff > 720) diff -= 1440;   // zawinięcie przez północ w jedną stronę
        if (diff < -720) diff += 1440;  // ...i w drugą
        if (diff === 0) return;
        const total = oh * 60 + om;
        // Zaokrąglenie do pełnej wielokrotności 5 min (siatka zegara), nie "total ± 5" —
        // inaczej wartość startowa spoza siatki (np. 17 min) nigdy by na nią nie trafiła.
        const rawStepped = diff > 0
            ? Math.floor(total / 5) * 5 + 5
            : Math.ceil(total / 5) * 5 - 5;
        const stepped = ((rawStepped % 1440) + 1440) % 1440;
        const h = String(Math.floor(stepped / 60)).padStart(2, '0');
        const m = String(stepped % 60).padStart(2, '0');
        input.value = `${h}:${m}`;
    });
}

function showAlert(message, variant = 'danger') {
    const box = document.getElementById('alert-box');
    box.textContent = message;
    box.className = `alert alert-${variant}`;
}

function hideAlert() {
    const box = document.getElementById('alert-box');
    box.className = 'alert d-none';
}

async function apiFetch(path, options = {}) {
    const res = await fetch(`${API_BASE}/${path}`, {
        headers: { 'Content-Type': 'application/json' },
        ...options,
    });
    const body = await res.json();
    if (body.status !== 'ok') {
        throw new Error(body.message || 'Unknown API error');
    }
    return body.data;
}

let currentOpenSession = null;

// Minuty od start_time (HH:MM) do teraz. Zakłada sesję w obrębie tego samego dnia.
function elapsedMinutesSince(startTime) {
    const [sh, sm] = startTime.split(':').map(Number);
    const now = new Date();
    const startMinutes = sh * 60 + sm;
    const nowMinutes = now.getHours() * 60 + now.getMinutes();
    return Math.max(0, nowMinutes - startMinutes);
}

function renderStatusBadge() {
    const badge = document.getElementById('status-badge');

    if (currentOpenSession) {
        const elapsed = formatMinutes(elapsedMinutesSince(currentOpenSession.start_time));
        badge.textContent = `Working since ${currentOpenSession.start_time} (${elapsed})`;
        badge.className = 'badge bg-success';
    } else {
        badge.textContent = 'No open session';
        badge.className = 'badge bg-secondary';
    }
}

// Domyślna lokalizacja wg dnia i godziny (gdy nie ma jeszcze otwartej sesji): dni robocze
// 07:00-17:59 -> Office, poza tymi godzinami (też wieczorem/nocą) -> Home; weekendy -> Home.
function defaultLocationForNow() {
    const now = new Date();
    const isWeekend = now.getDay() === 0 || now.getDay() === 6; // 0=Niedz, 6=Sob
    if (isWeekend) {
        return 'home';
    }
    const hour = now.getHours();
    return (hour >= 7 && hour < 18) ? 'office' : 'home';
}

function setLocationRadio(type) {
    document.getElementById(type === 'home' ? 'loc-home' : 'loc-office').checked = true;
}

function updateStatusBadge(openSession) {
    currentOpenSession = openSession;
    renderStatusBadge();
    setStartFormLocked(openSession !== null);
    // Gdy sesja jest już otwarta, pokaż jej rzeczywistą lokalizację (pole jest zablokowane);
    // inaczej zaproponuj domyślną lokalizację na podstawie aktualnego dnia/godziny.
    setLocationRadio(openSession ? openSession.type : defaultLocationForNow());
}

// Blokuje Office/Home, godzinę wejścia i przycisk Clock In, gdy sesja jest już otwarta —
// żeby nie nadpisać zapamiętanej godziny/lokalizacji startu, zanim sesja zostanie zamknięta.
function setStartFormLocked(locked) {
    document.getElementById('loc-office').disabled = locked;
    document.getElementById('loc-home').disabled = locked;
    document.getElementById('start-time-input').disabled = locked;
    document.getElementById('start-time-now-btn').disabled = locked;
    document.getElementById('start-btn').disabled = locked;
}

// Sesja bez ustawionego gcal_event_id -> przycisk eksportu; już wyeksportowana -> odznaka,
// żeby nie dało się kliknąć drugi raz (faktyczne zabezpieczenie jest też po stronie API).
function gcalButtonHtml(s) {
    if (s.gcal_event_id) {
        return '<span class="badge bg-success me-1" title="Already exported to Google Calendar">Exported ✓</span>';
    }
    if (!s.start_time || !s.end_time) {
        return '';
    }
    return `<button class="btn btn-sm btn-outline-primary me-1" data-export-id="${s.id}">Calendar</button>`;
}

async function exportSessionToGcal(id, btn) {
    btn.disabled = true;
    try {
        await apiFetch(`sessions/${id}/export-gcal`, { method: 'POST' });
        await loadToday();
        hideAlert();
    } catch (err) {
        btn.disabled = false;
        showAlert(err.message);
    }
}

// Usuwanie jest nieodwracalne, więc Delete wymaga dwóch kliknięć: pierwsze "uzbraja" przycisk
// (zmienia się na "Confirm?" na kilka sekund), drugie faktycznie wywołuje akcję — a ta wciąż
// pyta przez natywne confirm() jak dotychczas. Przypadkowe pierwsze kliknięcie nic nie usuwa.
function attachTwoStepDelete(btn, onConfirmed) {
    let timer = null;
    const reset = () => {
        timer = null;
        btn.textContent = 'Delete';
        btn.classList.replace('btn-danger', 'btn-outline-danger');
    };
    btn.addEventListener('click', () => {
        if (timer === null) {
            btn.textContent = 'Confirm?';
            btn.classList.replace('btn-outline-danger', 'btn-danger');
            timer = setTimeout(reset, 3000);
            return;
        }
        clearTimeout(timer);
        reset();
        onConfirmed();
    });
}

function renderSessionsTable(sessions) {
    const body = document.getElementById('sessions-body');
    const totalCell = document.getElementById('sessions-total');

    if (sessions.length === 0) {
        body.innerHTML = '<tr><td colspan="5" class="text-muted">No sessions today.</td></tr>';
        totalCell.textContent = formatMinutes(0);
        return;
    }

    body.innerHTML = sessions.map((s) => `
        <tr>
            <td>${TYPE_LABELS[s.type] ?? s.type}</td>
            <td>${s.start_time ?? '—'}</td>
            <td>${s.end_time ?? '—'}</td>
            <td class="text-end">${formatMinutes(s.duration)}</td>
            <td class="text-end">
                ${gcalButtonHtml(s)}
                <button class="btn btn-sm btn-outline-danger" data-id="${s.id}">Delete</button>
            </td>
        </tr>
    `).join('');

    body.querySelectorAll('button[data-id]').forEach((btn) => {
        attachTwoStepDelete(btn, () => deleteSession(Number(btn.dataset.id)));
    });
    body.querySelectorAll('button[data-export-id]').forEach((btn) => {
        btn.addEventListener('click', () => exportSessionToGcal(Number(btn.dataset.exportId), btn));
    });

    const total = sessions.reduce((sum, s) => sum + (s.duration ?? 0), 0);
    totalCell.textContent = formatMinutes(total);
}

async function deleteSession(id) {
    if (!confirm(`Delete session id=${id}?`)) {
        return;
    }
    try {
        const result = await apiFetch(`sessions/${id}`, { method: 'DELETE' });
        await loadToday();
        if (result.gcal_warning) {
            showAlert(result.gcal_warning, 'warning');
        } else {
            hideAlert();
        }
    } catch (err) {
        showAlert(err.message);
    }
}

async function loadToday() {
    try {
        const sessions = await apiFetch(`sessions?date=${todayStr()}`);
        renderSessionsTable(sessions);
        const openSession = sessions.find((s) => s.end_time === null) ?? null;
        updateStatusBadge(openSession);
        // Gdy sesja jest otwarta, pole ma pokazywać godzinę, którą faktycznie użyto do startu
        // (ważne też po odświeżeniu strony, gdy pole nigdy wcześniej nie zostało ustawione w tej
        // karcie). Resetuj do bieżącej godziny tylko gdy nie ma otwartej sesji (przygotuj pole na
        // następne "Wchodzę").
        document.getElementById('start-time-input').value = openSession
            ? openSession.start_time
            : nowHHMM();
        document.getElementById('end-time-input').value = nowHHMM();
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
    loadBalance();
}

// --- Saldo miesiąca do wczoraj + pula nadgodzin (GET reports/balance) ---

let currentBalance = null;

function balanceValueHtml(min) {
    const cls = min >= 0 ? 'text-success' : 'text-danger';
    return `<span class="fw-semibold ${cls}">${formatSignedMinutes(min)}</span>`;
}

function renderBalance() {
    const area = document.getElementById('balance-area');
    const b = currentBalance;
    if (!b) {
        area.innerHTML = '';
        return;
    }
    const asOf = b.as_of ? `through ${b.as_of}` : 'no completed days yet';
    area.innerHTML = `
        <span title="Worked time minus effective norm for completed days of this month (up to yesterday). Today is not included.">Month balance (${asOf}): ${balanceValueHtml(b.balance_to_date)}</span>
        <span class="mx-1">·</span>
        <span title="Total overtime: previous months (Statistics → Cumulative) + this month up to yesterday.">Overtime bank: ${balanceValueHtml(b.overtime_bank)}</span>
    `;
}

async function loadBalance() {
    try {
        currentBalance = await apiFetch('reports/balance');
    } catch (err) {
        currentBalance = null;
    }
    renderBalance();
}

// --- Dzień specjalny dla dzisiejszej daty (zintegrowane ze status-badge) ---

let todaySpecialDay = null;

// "info" nie ma odpowiednika w Calendar (czysta adnotacja, bez bloku czasowego) — bez ikonki
// eksportu. Odzwierciedla specialDayGcalControlHtml() z assets/reports.js.
function specialDayGcalControlHtml(special) {
    if (special.type === 'info') {
        return '';
    }
    if (special.gcal_event_id) {
        return '<span class="badge bg-success ms-1" title="Already exported to Google Calendar">✓</span>';
    }
    return '<button type="button" class="btn btn-sm btn-outline-secondary ms-1 py-0 px-1" id="special-day-gcal-btn" title="Export to Google Calendar">📅</button>';
}

async function exportTodaySpecialDayToGcal(btn) {
    btn.disabled = true;
    try {
        await apiFetch(`special_days/${todayStr()}/export-gcal`, { method: 'POST' });
        await loadTodaySpecialDay();
        hideAlert();
    } catch (err) {
        btn.disabled = false;
        showAlert(err.message);
    }
}

function renderSpecialDayArea() {
    const area = document.getElementById('special-day-area');

    if (todaySpecialDay) {
        const label = SPECIAL_LABELS[todaySpecialDay.type] ?? todaySpecialDay.type;
        const color = SPECIAL_DAY_BADGE_COLORS[todaySpecialDay.type];
        const colorStyle = color ? ` style="background-color: ${color};"` : '';
        area.innerHTML = `
            <span class="badge text-dark"${colorStyle}>${label}</span>
            ${specialDayGcalControlHtml(todaySpecialDay)}
            <button type="button" class="btn btn-sm btn-outline-danger ms-1" id="special-day-delete-btn">Delete</button>
        `;
        attachTwoStepDelete(document.getElementById('special-day-delete-btn'), deleteTodaySpecialDay);
        const gcalBtn = document.getElementById('special-day-gcal-btn');
        if (gcalBtn) {
            gcalBtn.addEventListener('click', () => exportTodaySpecialDayToGcal(gcalBtn));
        }
        return;
    }

    const options = Object.entries(SPECIAL_LABELS)
        .map(([type, label]) => `<option value="${type}">${label}</option>`)
        .join('');
    area.innerHTML = `
        <select class="form-select form-select-sm d-inline-block" id="special-day-select" style="width: auto; max-width: 150px;">
            <option value="">Special day…</option>
            ${options}
        </select>
        <button type="button" class="btn btn-sm btn-outline-primary" id="special-day-save-btn">Save</button>
    `;
    document.getElementById('special-day-save-btn').addEventListener('click', saveTodaySpecialDay);
}

async function loadTodaySpecialDay() {
    try {
        const month = todayStr().slice(0, 7);
        const days = await apiFetch(`special_days?month=${month}`);
        todaySpecialDay = days.find((d) => d.date === todayStr()) ?? null;
        renderSpecialDayArea();
    } catch (err) {
        showAlert(err.message);
    }
}

async function saveTodaySpecialDay() {
    const type = document.getElementById('special-day-select').value;
    if (!type) {
        showAlert('Choose a special day type first.');
        return;
    }
    try {
        await apiFetch('special_days', {
            method: 'POST',
            body: JSON.stringify({ date: todayStr(), type }),
        });
        await loadTodaySpecialDay();
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
}

async function deleteTodaySpecialDay() {
    try {
        const result = await apiFetch(`special_days/${todayStr()}`, { method: 'DELETE' });
        await loadTodaySpecialDay();
        if (result.gcal_warning) {
            showAlert(result.gcal_warning, 'warning');
        } else {
            hideAlert();
        }
    } catch (err) {
        showAlert(err.message);
    }
}

async function startSession() {
    const location = document.querySelector('input[name="location"]:checked').value;
    const start_time = document.getElementById('start-time-input').value;
    if (!start_time) {
        showAlert('Enter the start time.');
        return;
    }
    try {
        await apiFetch('sessions/start', {
            method: 'POST',
            body: JSON.stringify({ type: location, start_time }),
        });
        await loadToday();
    } catch (err) {
        showAlert(err.message);
    }
}

async function stopSession() {
    if (!currentOpenSession) {
        showAlert('No open session to close.');
        return;
    }
    const end_time = document.getElementById('end-time-input').value;
    if (!end_time) {
        showAlert('Enter the end time.');
        return;
    }
    if (end_time <= currentOpenSession.start_time) {
        showAlert('End time must be after start time.');
        return;
    }
    try {
        await apiFetch('sessions/stop', {
            method: 'POST',
            body: JSON.stringify({ id: currentOpenSession.id, end_time }),
        });
        await loadToday();
    } catch (err) {
        showAlert(err.message);
    }
}

document.getElementById('today-label').textContent = todayStr();
document.getElementById('reports-btn').style.width = document.getElementById('start-btn').offsetWidth + 'px';
document.getElementById('refresh-btn').addEventListener('click', () => location.reload());
document.getElementById('start-btn').addEventListener('click', startSession);
document.getElementById('stop-btn').addEventListener('click', stopSession);
document.getElementById('start-time-now-btn').addEventListener('click', () => {
    document.getElementById('start-time-input').value = nowHHMMRounded5();
});
document.getElementById('end-time-now-btn').addEventListener('click', () => {
    document.getElementById('end-time-input').value = nowHHMMRounded5();
});
enforceTimeStep(document.getElementById('start-time-input'));
enforceTimeStep(document.getElementById('end-time-input'));
loadToday();
loadTodaySpecialDay();
setInterval(renderStatusBadge, 60000);
