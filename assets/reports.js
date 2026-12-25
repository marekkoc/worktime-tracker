const API_BASE = 'api.php';

const SPECIAL_LABELS = {
    L4: 'Sick leave', holiday: 'Holiday', day_off: 'Day off', vacation: 'Vacation', overtime_taken: 'Overtime taken', info: 'Info',
};

// Tylko legenda dostaje dopisek w nawiasie — w badge'ach/tooltipach w tabeli i na wykresie
// zostaje krótkie "Holiday" (powtarzałoby się przy każdym dniu świątecznym).
const SPECIAL_LABELS_LEGEND = {
    ...SPECIAL_LABELS,
    holiday: 'Holiday (public/religious holiday)',
};

const SPECIAL_MARKERS = {
    L4: '[L4]', holiday: '[S]', day_off: '[W]', vacation: '[U]', overtime_taken: '[OD]', info: 'none (UI/API only)',
};

const SPECIAL_NORM_EFFECT = {
    L4: '-450 min from effective norm.',
    holiday: '-450 min from effective norm.',
    day_off: 'Any other day off — a company-granted day (e.g. a bridge day), an informal/unscheduled day off, or any other reason that isn\'t vacation, a public holiday, sick leave, or overtime taken. -450 min from effective norm.',
    vacation: '-450 min from effective norm.',
    overtime_taken: '-450 min from the effective norm (so the day isn\'t a deficit) and -450 min spent from the overtime bank — net: spends one banked day.',
    info: 'None — annotation only.',
};

// Legenda kolorów/znaczników (reports.php) — kolory pobrane z assets/charts.js
// (SPECIAL_DAY_BADGE_COLORS/WEEKEND_COLORS), żeby nie się rozjeżdżać z wykresem.
function legendSwatchRow(color, label, desc) {
    const swatch = color
        ? `<span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:${color};margin-top:2px;flex-shrink:0;"></span>`
        : '<span style="display:inline-block;width:14px;height:14px;flex-shrink:0;"></span>';
    return `<li class="d-flex align-items-start gap-2 mb-1">${swatch}<span>${label} — ${desc}</span></li>`;
}

function renderLegend() {
    const body = document.getElementById('legend-body');
    if (!body) return;

    let html = '<h6>Session types</h6><ul class="list-unstyled mb-3">';
    html += legendSwatchRow('#0d6efd', '<strong>Office</strong> ([B] in TXT)', 'counted in the "Office" column.');
    html += legendSwatchRow('#6f42c1', '<strong>Home</strong> ([D] in TXT)', 'counted in the "Home" column.');
    html += legendSwatchRow(null, '<strong>Conference</strong> ([K] in TXT)', 'not a separate type — stored as Office with a "Conference" note.');
    html += '</ul>';

    html += '<h6>Special days</h6><ul class="list-unstyled mb-3">';
    for (const [type, label] of Object.entries(SPECIAL_LABELS_LEGEND)) {
        const color = SPECIAL_DAY_BADGE_COLORS[type];
        const marker = SPECIAL_MARKERS[type];
        const effect = SPECIAL_NORM_EFFECT[type];
        html += legendSwatchRow(color, `<strong>${label}</strong> (${marker})`, effect);
    }
    html += '</ul>';

    html += '<h6 class="mb-2">Weekend shading</h6><ul class="list-unstyled mb-0">';
    html += legendSwatchRow(WEEKEND_COLORS.Sat, '<strong>Saturday</strong>', 'no effect on norm; any work still counts toward total.');
    html += legendSwatchRow(WEEKEND_COLORS.Sun, '<strong>Sunday</strong>', 'no effect on norm; any work still counts toward total.');
    html += '</ul><div class="form-text mt-2">A special-day color takes priority over weekend shading when both apply to the same date.</div>';

    body.innerHTML = html;
}

function currentMonthStr() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function currentIsoWeekStr() {
    const d = new Date();
    const tmp = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const dow = (tmp.getDay() + 6) % 7; // 0=Pon..6=Niedz
    tmp.setDate(tmp.getDate() - dow + 3); // czwartek tego tygodnia -> wyznacza rok ISO
    const isoYear = tmp.getFullYear();
    const jan4 = new Date(isoYear, 0, 4);
    const week = 1 + Math.round(((tmp - jan4) / 86400000 - 3 + ((jan4.getDay() + 6) % 7)) / 7);
    return `${isoYear}-W${String(week).padStart(2, '0')}`;
}

function formatMinutes(min) {
    if (min === null || min === undefined) return '—';
    const sign = min < 0 ? '-' : '';
    const abs = Math.abs(min);
    const h = Math.floor(abs / 60);
    const m = abs % 60;
    return `${sign}${h}h ${m}min`;
}

function showAlert(message, variant = 'danger') {
    const box = document.getElementById('alert-box');
    box.textContent = message;
    box.className = `alert alert-${variant}`;
}

function hideAlert() {
    document.getElementById('alert-box').className = 'alert d-none';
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

const CARD_TOOLTIPS = {
    'Full norm': 'Number of working days (Mon-Fri) in this period × 450 min. Theoretical work time, not accounting for holidays, vacation and sick leave.',
    'Effective norm': 'Full norm minus days you didn\'t have to work (sick leave, holiday, day off, vacation, overtime taken). Total worked time is compared against this value.',
    'Office': 'Total minutes worked in the office.',
    'Home': 'Total minutes worked remotely (from home).',
    'Total': 'Total of all minutes worked (office + home), regardless of special days.',
    'Overtime (month)': 'Total minutes worked minus the effective norm. Positive value = overtime, negative = under-worked.',
    'Period': 'Date range of the week (Monday - Sunday).',
    'Balance to date': 'Worked time minus effective norm for completed days only (up to yesterday). Today is shown separately, so this value does not change during the day. Positive = overtime, negative = under-worked.',
    'Today': 'Time worked today (including a running session) vs today\'s norm. 0 norm on weekends and norm-reducing special days.',
    'Left to work': 'Effective norm for the whole month minus time worked so far (including today and a running session), plus the average needed per remaining working day (today included).',
    'Overtime bank': 'Your total overtime balance: "Cumulative" from Statistics for all previous months + this month\'s balance up to yesterday, minus overtime-taken days spent so far this month. (The Statistics row for the current month uses the whole-month norm, so it differs until the month ends.)',
};

function summaryCard(label, value, variant = 'light', sub = '') {
    const tooltip = CARD_TOOLTIPS[label] ?? '';
    const titleAttr = tooltip ? ` title="${escapeHtml(tooltip)}"` : '';
    const subHtml = sub ? `<div class="small opacity-75">${sub}</div>` : '';
    return `
        <div class="col-auto">
            <div class="card bg-${variant} ${variant === 'light' ? '' : 'text-white'}" style="min-width: 160px; cursor: ${tooltip ? 'help' : 'default'};"${titleAttr}>
                <div class="card-body py-2">
                    <div class="small">${label}</div>
                    <div class="h5 mb-0">${value}</div>
                    ${subHtml}
                </div>
            </div>
        </div>
    `;
}

// Minuty od start_time (HH:MM) do teraz — dla otwartej sesji dzisiaj (kopia z assets/app.js).
function elapsedMinutesSince(startTime) {
    const [sh, sm] = startTime.split(':').map(Number);
    const now = new Date();
    return Math.max(0, now.getHours() * 60 + now.getMinutes() - (sh * 60 + sm));
}

function formatSignedMinutes(min) {
    return (min > 0 ? '+' : '') + formatMinutes(min);
}

// Dzisiejsza praca z progress (zamknięte sesje + upływający czas otwartej sesji).
function progressTodayWorked(p) {
    return p.today_worked + (p.today_open_start_time ? elapsedMinutesSince(p.today_open_start_time) : 0);
}

// Karty "Balance to date" i "Today" — wspólne dla raportu miesięcznego i tygodniowego.
function progressCards(p) {
    const asOfSub = p.as_of ? `through ${p.as_of}` : 'no completed days yet';
    const worked = progressTodayWorked(p);
    const running = p.today_open_start_time ? ' (running)' : '';
    const todayValue = p.today_norm > 0
        ? `${formatMinutes(worked)} / ${formatMinutes(p.today_norm)}`
        : formatMinutes(worked);
    const todaySub = p.today_norm > 0 ? `${p.today}${running}` : `${p.today} — no norm${running}`;
    return [
        summaryCard('Balance to date', formatSignedMinutes(p.balance_to_date),
            p.balance_to_date >= 0 ? 'success' : 'danger', asOfSub),
        summaryCard('Today', todayValue,
            p.today_norm > 0 && worked >= p.today_norm ? 'success' : 'light', todaySub),
    ];
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// "info" nie ma odpowiednika w Calendar (czysta adnotacja, bez bloku czasowego) — nie
// eksportujemy go, więc nie pokazujemy też kontrolki eksportu przy takim badge'u.
// Zwierciadło gcalButtonHtml() z assets/app.js/manual.js, ale dla dnia specjalnego (po dacie,
// nie po id sesji) i z krótszą odznaką "✓" (badge dnia specjalnego już zajmuje miejsce).
function specialDayGcalControlHtml(special, date) {
    if (!special || special.type === 'info') {
        return '';
    }
    if (special.gcal_event_id) {
        return '<span class="badge bg-success ms-1" title="Already exported to Google Calendar">✓</span>';
    }
    return `<button class="btn btn-sm btn-outline-secondary ms-1 py-0 px-1" data-special-export-date="${date}" title="Export to Google Calendar">📅</button>`;
}

async function exportSpecialDayToGcal(date, btn, reloadFn) {
    btn.disabled = true;
    try {
        await apiFetch(`special_days/${date}/export-gcal`, { method: 'POST' });
        await reloadFn();
        hideAlert();
    } catch (err) {
        btn.disabled = false;
        showAlert(err.message);
    }
}

async function deleteSpecialDay(date, btn, reloadFn) {
    if (!confirm(`Delete special day ${date}?`)) {
        return;
    }
    btn.disabled = true;
    try {
        const result = await apiFetch(`special_days/${date}`, { method: 'DELETE' });
        await reloadFn();
        if (result.gcal_warning) {
            showAlert(result.gcal_warning, 'warning');
        } else {
            hideAlert();
        }
    } catch (err) {
        btn.disabled = false;
        showAlert(err.message);
    }
}

function renderDayRow(d, withWeekColumn) {
    let specialBadge = '';
    let rowStyleAttr = '';
    if (d.special) {
        const label = SPECIAL_LABELS[d.special.type] ?? d.special.type;
        const notes = d.special.notes ?? '';
        const titleAttr = notes ? ` title="${escapeHtml(notes)}"` : '';
        const badgeColor = SPECIAL_DAY_BADGE_COLORS[d.special.type];
        const badgeColorStyle = badgeColor ? ` background-color: ${badgeColor};` : '';
        specialBadge = `<span class="badge text-dark" role="button" style="cursor: pointer;${badgeColorStyle}"`
            + ` data-date="${d.date}" data-notes="${escapeHtml(notes)}"${titleAttr}>${escapeHtml(label)}</span>`;
        specialBadge += specialDayGcalControlHtml(d.special, d.date);
        specialBadge += `<button class="btn btn-sm btn-outline-danger ms-1 py-0 px-1" data-special-delete-date="${d.date}" title="Delete special day">🗑</button>`;
        const rowColor = SPECIAL_DAY_COLORS[d.special.type];
        if (rowColor) {
            rowStyleAttr = ` style="background-color: ${rowColor};"`;
        }
    }
    const weekCol = withWeekColumn ? `<td>${d.week}</td>` : '';
    return `
        <tr${rowStyleAttr}>
            <td class="text-nowrap">${d.date}</td>
            <td>${d.weekday}</td>
            ${weekCol}
            <td class="text-end">${formatMinutes(d.sums.office)}</td>
            <td class="text-end">${formatMinutes(d.sums.home)}</td>
            <td class="text-end fw-semibold">${formatMinutes(d.sums.total)}</td>
            <td>${specialBadge}</td>
        </tr>
    `;
}

// --- Edycja notatki dnia specjalnego (klik na badge) ---

function attachSpecialBadgeHandlers(tbodyId, reloadFn) {
    document.getElementById(tbodyId).querySelectorAll('span.badge[data-date]').forEach((badge) => {
        badge.addEventListener('click', () => startEditNote(badge, reloadFn));
    });
    document.getElementById(tbodyId).querySelectorAll('button[data-special-export-date]').forEach((btn) => {
        btn.addEventListener('click', () => exportSpecialDayToGcal(btn.dataset.specialExportDate, btn, reloadFn));
    });
    document.getElementById(tbodyId).querySelectorAll('button[data-special-delete-date]').forEach((btn) => {
        btn.addEventListener('click', () => deleteSpecialDay(btn.dataset.specialDeleteDate, btn, reloadFn));
    });
}

function startEditNote(badge, reloadFn) {
    const date = badge.dataset.date;
    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'form-control form-control-sm';
    input.style.minWidth = '180px';
    input.placeholder = 'Note (e.g. holiday name)';
    input.value = badge.dataset.notes || '';
    badge.replaceWith(input);
    input.focus();
    input.select();

    let settled = false;
    const finish = async (save) => {
        if (settled) return;
        settled = true;
        // Komunikat pokazujemy po reloadFn(), bo przeładowanie raportu chowa alerty.
        let alertArgs = null;
        if (save) {
            try {
                const result = await apiFetch(`special_days/${date}`, {
                    method: 'PUT',
                    body: JSON.stringify({ notes: input.value || null }),
                });
                if (result.gcal_warning) {
                    alertArgs = [result.gcal_warning, 'warning'];
                }
            } catch (err) {
                alertArgs = [err.message];
            }
        }
        await reloadFn();
        if (alertArgs) {
            showAlert(...alertArgs);
        }
    };

    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            finish(true);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            finish(false);
        }
    });
    input.addEventListener('blur', () => finish(true));
}

// --- Raport miesięczny ---

async function loadMonthReport() {
    const month = document.getElementById('month-input').value;
    if (!month) return;
    try {
        const data = await apiFetch(`reports/month?month=${month}`);
        renderMonthSummary(data);
        renderMonthTable(data.daily);
        renderMonthChart(data.daily);
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
}

function renderMonthSummary(data) {
    const cards = document.getElementById('month-summary-cards');
    const showEfektywna = data.norma_efektywna !== data.norma_pelna;

    let html = '';
    html += summaryCard('Full norm', formatMinutes(data.norma_pelna));
    if (showEfektywna) {
        html += summaryCard('Effective norm', formatMinutes(data.norma_efektywna), 'warning');
    }
    html += summaryCard('Office', formatMinutes(data.totals.office), 'primary');
    html += summaryCard('Home', formatMinutes(data.totals.home), 'secondary');
    html += summaryCard('Total', formatMinutes(data.totals.total), 'dark');
    const p = data.progress;
    if (p) {
        // Bieżący miesiąc: zamiast mylącego ujemnego "Overtime (month)" (norma całego miesiąca
        // vs praca do dziś) — ile zostało do przepracowania; po przekroczeniu normy — nadgodziny.
        const left = p.norma_efektywna_period - p.total_to_date - progressTodayWorked(p);
        if (left > 0) {
            const perDay = p.work_days_left > 0
                ? `${p.work_days_left} days, ~${formatMinutes(Math.ceil(left / p.work_days_left))}/day`
                : 'no working days left';
            html += summaryCard('Left to work', formatMinutes(left), 'info', perDay);
        } else {
            html += summaryCard('Overtime (month)', formatMinutes(-left), 'success');
        }
        html += progressCards(p).join('');
        html += summaryCard('Overtime bank', formatSignedMinutes(p.overtime_bank),
            p.overtime_bank >= 0 ? 'success' : 'danger', p.as_of ? `through ${p.as_of}` : 'previous months');
    } else {
        html += summaryCard(
            'Overtime (month)',
            formatMinutes(data.overtime_month),
            data.overtime_month >= 0 ? 'success' : 'danger'
        );
    }
    cards.innerHTML = html;

    const badges = document.getElementById('month-special-badges');
    const parts = [];
    for (const [type, count] of Object.entries(data.special_days)) {
        if (count > 0) {
            const badgeColor = SPECIAL_DAY_BADGE_COLORS[type];
            const style = badgeColor ? ` style="background-color: ${badgeColor};"` : '';
            parts.push(`<span class="badge text-dark border me-2"${style}>${SPECIAL_LABELS[type] ?? type}: ${count}</span>`);
        }
    }
    badges.innerHTML = parts.join('');
}

function renderMonthTable(daily) {
    const body = document.getElementById('month-table-body');
    body.innerHTML = daily.map((d) => renderDayRow(d, true)).join('');
    attachSpecialBadgeHandlers('month-table-body', loadMonthReport);
}

// --- Raport tygodniowy ---

async function loadWeekReport() {
    const week = document.getElementById('week-input').value;
    if (!week) return;
    try {
        const data = await apiFetch(`reports/week?week=${week}`);
        renderWeekSummary(data);
        renderWeekTable(data.daily);
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
}

function renderWeekSummary(data) {
    const cards = document.getElementById('week-summary-cards');
    const showEfektywna = data.norma_efektywna !== data.norma_pelna;

    const parts = [summaryCard('Period', `${data.monday} – ${data.sunday}`)];
    parts.push(summaryCard('Full norm', formatMinutes(data.norma_pelna)));
    if (showEfektywna) {
        parts.push(summaryCard('Effective norm', formatMinutes(data.norma_efektywna), 'warning'));
    }
    parts.push(summaryCard('Office', formatMinutes(data.totals.office), 'primary'));
    parts.push(summaryCard('Home', formatMinutes(data.totals.home), 'secondary'));
    parts.push(summaryCard('Total', formatMinutes(data.totals.total), 'dark'));
    if (data.progress) {
        parts.push(...progressCards(data.progress));
    }
    cards.innerHTML = parts.join('');
}

function renderWeekTable(daily) {
    const body = document.getElementById('week-table-body');
    body.innerHTML = daily.map((d) => renderDayRow(d, false)).join('');
    attachSpecialBadgeHandlers('week-table-body', loadWeekReport);
}

// --- Statystyki overtime narastające ---

async function loadStats() {
    try {
        const rows = await apiFetch('reports/stats');
        renderStatsTable(rows);
        renderStatsChart(rows);
        hideAlert();
    } catch (err) {
        showAlert(err.message);
    }
}

// Tekst chmurki (title) nad miesiącem w zakładce Statistics — ile dni każdego typu
// specjalnego wystąpiło w tym konkretnym miesiącu (r.special_days z action_report_stats()).
function specialDayBreakdownTooltip(counts) {
    return Object.entries(SPECIAL_LABELS)
        .map(([type, label]) => `${label}: ${counts[type] ?? 0}`)
        .join(' · ');
}

function renderStatsTable(rows) {
    const body = document.getElementById('stats-table-body');
    if (rows.length === 0) {
        body.innerHTML = '<tr><td colspan="8" class="text-muted">No data.</td></tr>';
        return;
    }
    body.innerHTML = rows.map((r) => `
        <tr>
            <td style="cursor: help;" title="${specialDayBreakdownTooltip(r.special_days)}">${r.month}</td>
            <td class="text-end">${formatMinutes(r.norma_pelna)}</td>
            <td class="text-end">${formatMinutes(r.norma_efektywna)}</td>
            <td class="text-end">${formatMinutes(r.total)}</td>
            <td class="text-end">${formatMinutes(r.overtime_month)}</td>
            <td class="text-end">${formatMinutes(-r.overtime_taken_minutes)}</td>
            <td class="text-end">${formatMinutes(r.month_balance)}</td>
            <td class="text-end fw-semibold">${formatMinutes(r.cumulative_overtime)}</td>
        </tr>
    `).join('');
}

// --- Inicjalizacja ---

renderLegend();

document.getElementById('month-input').value = currentMonthStr();
document.getElementById('month-input').addEventListener('change', loadMonthReport);
loadMonthReport();

document.getElementById('week-input').value = currentIsoWeekStr();
document.getElementById('week-input').addEventListener('change', loadWeekReport);

document.getElementById('tab-week-btn').addEventListener('shown.bs.tab', loadWeekReport, { once: true });
document.getElementById('tab-stats-btn').addEventListener('shown.bs.tab', loadStats, { once: true });

// "How is this calculated?" toggle only makes sense on the Statistics tab — show/hide it
// alongside the legend toggle as the active tab changes.
const statsHelpToggle = document.getElementById('stats-help-toggle');
document.getElementById('tab-stats-btn').addEventListener('shown.bs.tab', () => statsHelpToggle.classList.remove('d-none'));
document.getElementById('tab-month-btn').addEventListener('shown.bs.tab', () => statsHelpToggle.classList.add('d-none'));
document.getElementById('tab-week-btn').addEventListener('shown.bs.tab', () => statsHelpToggle.classList.add('d-none'));
