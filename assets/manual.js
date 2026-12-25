const API_BASE = 'api.php';

const TYPE_LABELS = { office: 'Office', home: 'Home' };

let currentSessions = [];
let editingSessionId = null;

function currentMonthStr() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function formatMinutes(min) {
    if (min === null || min === undefined) return '—';
    const h = Math.floor(min / 60);
    const m = min % 60;
    return h > 0 ? `${h}h ${m}min` : `${m}min`;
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
        const err = new Error(body.message || 'Unknown API error');
        err.status = res.status;
        throw err;
    }
    return body.data;
}

// Upload multipart (FormData) — bez nagłówka Content-Type, ustawia go sama przeglądarka (z boundary).
async function apiUpload(path, formData) {
    const res = await fetch(`${API_BASE}/${path}`, { method: 'POST', body: formData });
    const body = await res.json();
    if (body.status !== 'ok') {
        throw new Error(body.message || 'Unknown API error');
    }
    return body.data;
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// Sesja bez gcal_event_id, ale zamknięta (ma start i koniec) -> przycisk eksportu;
// już wyeksportowana -> odznaka. Zwierciadło gcalButtonHtml() z assets/app.js.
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
        await loadMonth();
        hideAlert();
    } catch (err) {
        btn.disabled = false;
        showAlert(err.message);
    }
}

// Usuwanie jest nieodwracalne, więc Delete wymaga dwóch kliknięć: pierwsze "uzbraja" przycisk
// (zmienia się na "Confirm?" na kilka sekund), drugie faktycznie wywołuje akcję — a ta wciąż
// pyta przez natywne confirm() jak dotychczas. Przypadkowe pierwsze kliknięcie nic nie usuwa.
// Zwierciadło attachTwoStepDelete() z assets/app.js.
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

    if (sessions.length === 0) {
        body.innerHTML = '<tr><td colspan="7" class="text-muted">No sessions this month.</td></tr>';
        return;
    }

    body.innerHTML = sessions.map((s) => {
        const noteAttr = s.notes ? ` title="${escapeHtml(s.notes)}" style="cursor: help;"` : '';
        return `
        <tr>
            <td class="text-center text-nowrap">${s.date}</td>
            <td class="text-center text-nowrap"${noteAttr}>${TYPE_LABELS[s.type] ?? s.type}${s.notes ? ' 💬' : ''}</td>
            <td class="text-center text-nowrap">${s.start_time ?? '—'}</td>
            <td class="text-center text-nowrap">${s.end_time ?? '—'}</td>
            <td class="text-center text-nowrap">${formatMinutes(s.duration)}</td>
            <td class="text-center text-nowrap">${s.source}</td>
            <td class="text-center text-nowrap">
                ${gcalButtonHtml(s)}
                <div class="btn-group btn-group-sm">
                    <button class="btn btn-outline-secondary" data-edit-id="${s.id}">Edit</button>
                    <button class="btn btn-outline-danger" data-id="${s.id}">Delete</button>
                </div>
            </td>
        </tr>
        `;
    }).join('');

    body.querySelectorAll('button[data-id]').forEach((btn) => {
        attachTwoStepDelete(btn, () => deleteSession(Number(btn.dataset.id)));
    });
    body.querySelectorAll('button[data-edit-id]').forEach((btn) => {
        btn.addEventListener('click', () => startEditSession(Number(btn.dataset.editId)));
    });
    body.querySelectorAll('button[data-export-id]').forEach((btn) => {
        btn.addEventListener('click', () => exportSessionToGcal(Number(btn.dataset.exportId), btn));
    });
}

async function loadMonth() {
    const month = document.getElementById('month-input').value;
    try {
        currentSessions = await apiFetch(`sessions?month=${month}`);
        renderSessionsTable(currentSessions);
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
}

async function deleteSession(id) {
    if (!confirm(`Delete session id=${id}?`)) {
        return;
    }
    try {
        const result = await apiFetch(`sessions/${id}`, { method: 'DELETE' });
        await loadMonth();
        if (result.gcal_warning) {
            showAlert(result.gcal_warning, 'warning');
        } else {
            hideAlert();
        }
    } catch (err) {
        showAlert(err.message);
    }
}

// --- Import pliku TXT/CSV ---

document.getElementById('import-filter').addEventListener('change', (e) => {
    document.getElementById('import-file').accept = e.target.value;
});

document.getElementById('import-form').addEventListener('submit', async (e) => {
    e.preventDefault();

    const fileInput = document.getElementById('import-file');
    const file = fileInput.files[0];
    if (!file) {
        return;
    }

    const ext = file.name.split('.').pop().toLowerCase();
    const endpointMap = { csv: 'import/csv', jsonl: 'import/jsonl' };
    const endpoint = endpointMap[ext] ?? 'import/txt';

    const formData = new FormData();
    formData.append('file', file);
    const yearMonth = document.getElementById('import-year-month').value;
    if (yearMonth) {
        formData.append('year_month', yearMonth);
    }

    const resultBox = document.getElementById('import-result');
    resultBox.innerHTML = '<span class="text-muted">Importing…</span>';

    try {
        const data = await apiUpload(endpoint, formData);
        const lines = [
            `Imported ${data.sessions} sessions ` +
            `(office: ${data.by_type.office}, home: ${data.by_type.home}), ` +
            `special days: ${data.special}.`,
        ];
        if (data.full_days && data.full_days.length > 0) {
            lines.push(`[K] without times — assumed full day for: ${data.full_days.join(', ')}.`);
        }
        if (data.checks && data.checks.length > 0) {
            lines.push(`Discrepancies to check: ${data.checks.join('; ')}.`);
        }
        if (data.parse_errors && data.parse_errors.length > 0) {
            lines.push(`Parse errors: ${data.parse_errors.join('; ')}.`);
        }
        resultBox.innerHTML = `<div class="alert alert-success mb-0">${lines.join('<br>')}</div>`;
        fileInput.value = '';
        await loadMonth();
    } catch (err) {
        resultBox.innerHTML = `<div class="alert alert-danger mb-0">${err.message}</div>`;
    }
});

// --- Pole daty (flatpickr): dd/mm/yyyy, jeden dzień albo zakres ---

// Bez flatpickr (np. brak internetu, CDN niedostępny) zostaje natywne pole z jedną datą.
const addDatePicker = typeof flatpickr === 'undefined' ? null : flatpickr('#add-date', {
    mode: 'range',
    altInput: true,
    altFormat: 'd/m/Y',
    altInputClass: 'form-control',
    dateFormat: 'Y-m-d',
    locale: { firstDayOfWeek: 1, rangeSeparator: ' – ' },
    // Zamknięcie po jednym kliknięciu = jeden dzień (domyślnie flatpickr czyści niepełny zakres).
    onClose: (selected, _str, picker) => {
        if (selected.length === 1) picker.setDate([selected[0], selected[0]]);
    },
});
if (addDatePicker) {
    addDatePicker.altInput.id = 'add-date-visible';
    addDatePicker.altInput.style.minWidth = '230px';
    document.querySelector('label[for="add-date"]').htmlFor = 'add-date-visible';
}

function toDateStr(d) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function formatDateDmy(dateStr) {
    return dateStr.split('-').reverse().join('/');
}

function setAddDate(dateStr) {
    if (addDatePicker) {
        addDatePicker.setDate([dateStr, dateStr]);
    } else {
        document.getElementById('add-date').value = dateStr;
    }
}

// Wszystkie wybrane dni (YYYY-MM-DD), rosnąco; pusta tablica, gdy nic nie wybrano.
function getAddDates() {
    if (!addDatePicker) {
        const value = document.getElementById('add-date').value;
        return value ? [value] : [];
    }
    const [first, last = first] = addDatePicker.selectedDates;
    const dates = [];
    if (first) {
        for (const d = new Date(first); d <= last; d.setDate(d.getDate() + 1)) {
            dates.push(toDateStr(d));
        }
    }
    return dates;
}

function isWeekend(dateStr) {
    const day = new Date(`${dateStr}T12:00:00`).getDay();
    return day === 0 || day === 6;
}

// Dodaje dzień specjalny dla każdego dnia roboczego zakresu. Istniejących nie nadpisuje.
async function createSpecialDays(dates, type, notes) {
    const added = [];
    const skipped = [];
    for (const date of dates.filter((d) => !isWeekend(d))) {
        try {
            await apiFetch('special_days', { method: 'POST', body: JSON.stringify({ date, type, notes }) });
            added.push(date);
        } catch (err) {
            if (err.status !== 409) {
                throw new Error(`${formatDateDmy(date)}: ${err.message} (days added before the error: ${added.length})`);
            }
            skipped.push(date);
        }
    }
    return { added, skipped };
}

// --- Dodaj / edytuj wpis ---

function resetAddForm() {
    editingSessionId = null;
    document.getElementById('add-form').reset();
    addDatePicker?.clear();
    document.getElementById('add-form-submit-btn').textContent = 'Save';
}

document.getElementById('add-toggle-btn').addEventListener('click', () => {
    const card = document.getElementById('add-form-card');
    card.classList.toggle('d-none');
    if (!card.classList.contains('d-none')) {
        resetAddForm();
        const month = document.getElementById('month-input').value;
        setAddDate(`${month}-01`);
    }
});

function startEditSession(id) {
    const session = currentSessions.find((s) => s.id === id);
    if (!session) {
        return;
    }

    editingSessionId = id;
    setAddDate(session.date);
    document.querySelector(`input[name="add-type"][value="${session.type}"]`).checked = true;
    document.getElementById('add-start').value = session.start_time ?? '';
    document.getElementById('add-end').value = session.end_time ?? '';
    document.getElementById('add-duration').value = (!session.start_time || !session.end_time)
        ? (session.duration ?? '')
        : '';
    document.getElementById('add-notes').value = session.notes ?? '';
    document.getElementById('add-special').value = '';

    document.getElementById('add-form-card').classList.remove('d-none');
    document.getElementById('add-form-submit-btn').textContent = 'Save changes';
}

document.getElementById('add-cancel-btn').addEventListener('click', () => {
    document.getElementById('add-form-card').classList.add('d-none');
    resetAddForm();
});

document.getElementById('add-form').addEventListener('submit', async (e) => {
    e.preventDefault();

    const dates = getAddDates();
    const date = dates[0];
    const type = document.querySelector('input[name="add-type"]:checked').value;
    const start_time = document.getElementById('add-start').value || null;
    const end_time = document.getElementById('add-end').value || null;
    const durationRaw = document.getElementById('add-duration').value;
    const notes = document.getElementById('add-notes').value || null;
    const specialType = document.getElementById('add-special').value || null;

    if (dates.length === 0) {
        showAlert('Choose a date.');
        return;
    }
    const hasWorkEntry = Boolean((start_time && end_time) || durationRaw);
    if (dates.length > 1 && (hasWorkEntry || editingSessionId !== null)) {
        showAlert('A range of days works only for special days. For working hours choose a single day.');
        return;
    }
    if (!hasWorkEntry && !specialType) {
        showAlert('Enter start and end times, or duration in minutes, or choose a special day.');
        return;
    }
    if (start_time && end_time && end_time <= start_time) {
        showAlert('End time must be after start time.');
        return;
    }

    try {
        let gcalWarning = null;
        if (dates.length > 1) {
            const { added, skipped } = await createSpecialDays(dates, specialType, notes);
            document.getElementById('add-form-card').classList.add('d-none');
            resetAddForm();
            const skippedInfo = skipped.length > 0
                ? ` Skipped (already a special day): ${skipped.map(formatDateDmy).join(', ')}.`
                : '';
            showAlert(`Special days added: ${added.length} (weekends omitted).${skippedInfo}`,
                added.length > 0 ? 'success' : 'warning');
            return;
        }

        if (hasWorkEntry) {
            const payload = { date, type, start_time, end_time, notes };
            if (durationRaw) {
                payload.duration = Number(durationRaw);
            }
            if (editingSessionId !== null) {
                const result = await apiFetch(`sessions/${editingSessionId}`, { method: 'PUT', body: JSON.stringify(payload) });
                gcalWarning = result.gcal_warning ?? null;
            } else {
                await apiFetch('sessions', { method: 'POST', body: JSON.stringify(payload) });
            }
        }

        if (specialType) {
            try {
                await apiFetch('special_days', {
                    method: 'POST',
                    body: JSON.stringify({ date, type: specialType, notes }),
                });
            } catch (err) {
                if (err.status !== 409) {
                    throw err;
                }
                // Dzień specjalny dla tej daty już istnieje — zaktualizuj go.
                const result = await apiFetch(`special_days/${date}`, {
                    method: 'PUT',
                    body: JSON.stringify({ type: specialType, notes }),
                });
                // Ostrzeżenie może już być ustawione przez edycję sesji w tym samym zapisie.
                gcalWarning = [gcalWarning, result.gcal_warning].filter(Boolean).join(' ') || null;
            }
        }

        document.getElementById('add-form-card').classList.add('d-none');
        resetAddForm();
        await loadMonth();
        if (gcalWarning) {
            showAlert(gcalWarning, 'warning');
        } else {
            hideAlert();
        }
    } catch (err) {
        showAlert(err.message);
    }
});

enforceTimeStep(document.getElementById('add-start'));
enforceTimeStep(document.getElementById('add-end'));

document.getElementById('month-input').value = currentMonthStr();
document.getElementById('month-input').addEventListener('change', loadMonth);
loadMonth();

// --- Eksport do TXT/CSV ---

document.getElementById('export-month').value = currentMonthStr();

function downloadExport(format) {
    const month = document.getElementById('export-month').value;
    if (!month) {
        showAlert('Choose a month to export.');
        return;
    }
    window.location.href = `${API_BASE}/export/${format}?month=${month}`;
}

document.getElementById('export-txt-btn').addEventListener('click', () => downloadExport('txt'));
document.getElementById('export-csv-btn').addEventListener('click', () => downloadExport('csv'));
document.getElementById('export-jsonl-btn').addEventListener('click', () => downloadExport('jsonl'));

// --- Backup bazy danych ---

document.getElementById('backup-db-btn').addEventListener('click', async () => {
    try {
        const data = await apiFetch('backup/db');
        showAlert(`Backup saved: ${data.path}`, 'success');
    } catch (err) {
        showAlert(err.message);
    }
});
