// Wykresy Chart.js dla reports.php. Funkcje wywoływane z assets/reports.js.

let monthChart = null;
let statsChart = null;

// Rysuje subtelne tło za kolumną dnia, pod słupkami/linią: kolor dnia specjalnego ma
// priorytet nad kolorem weekendu (gdy się nakładają, np. urlop wzięty w sobotę).
// Odcienie weekendu są neutralne (szaro-niebieskie), żeby nie kolidować z kolorami dni specjalnych.
const WEEKEND_COLORS = { Sat: 'rgba(144, 164, 174, 0.22)', Sun: 'rgba(176, 190, 197, 0.22)' };

const SPECIAL_DAY_COLORS = {
    vacation:       'rgba(76, 175, 80, 0.25)',   // urlop — zielony
    L4:             'rgba(244, 67, 54, 0.25)',   // L4 — czerwony
    holiday:        'rgba(255, 193, 7, 0.30)',   // święto — żółty/złoty
    day_off:        'rgba(33, 150, 243, 0.25)',  // dzień wolny — niebieski
    overtime_taken: 'rgba(156, 39, 176, 0.25)',  // odbiór nadgodzin — fioletowy
    info:           'rgba(158, 158, 158, 0.20)', // info — neutralny szary (nie wpływa na normę)
};

// Te same kolory, ale mocniejsze nasycenie — do badge'y (legenda nad wykresem, kolumna Notes).
const SPECIAL_DAY_BADGE_COLORS = {
    vacation:       'rgba(76, 175, 80, 0.55)',
    L4:             'rgba(244, 67, 54, 0.55)',
    holiday:        'rgba(255, 193, 7, 0.65)',
    day_off:        'rgba(33, 150, 243, 0.55)',
    overtime_taken: 'rgba(156, 39, 176, 0.55)',
    info:           'rgba(158, 158, 158, 0.50)',
};

function dayShadingPlugin(daily) {
    return {
        id: 'dayShading',
        beforeDatasetsDraw(chart) {
            const { ctx, chartArea, scales: { x } } = chart;
            if (!chartArea || daily.length === 0) {
                return;
            }
            const step = daily.length > 1 ? (x.getPixelForValue(1) - x.getPixelForValue(0)) : (chartArea.right - chartArea.left);
            daily.forEach((d, i) => {
                const color = (d.special && SPECIAL_DAY_COLORS[d.special.type]) || WEEKEND_COLORS[d.weekday];
                if (!color) {
                    return;
                }
                const center = x.getPixelForValue(i);
                ctx.save();
                ctx.fillStyle = color;
                ctx.fillRect(center - step / 2, chartArea.top, step, chartArea.bottom - chartArea.top);
                ctx.restore();
            });
        },
    };
}

// daily: tablica wierszy z /reports/month (date, weekday, special, sums.office/home)
function renderMonthChart(daily) {
    const labels = daily.map((d) => d.date.slice(8, 10));
    const officeData = daily.map((d) => d.sums.office / 60);
    const homeData = daily.map((d) => d.sums.home / 60);
    // Norma dzienna: 450 min w dni robocze bez special_day, 0 w pozostałe.
    const normData = daily.map((d) => {
        const dow = new Date(d.date).getUTCDay(); // 0=Niedz..6=Sob
        const isWeekday = dow >= 1 && dow <= 5;
        return isWeekday && !d.special ? 450 / 60 : 0;
    });

    const ctx = document.getElementById('month-chart');
    if (monthChart) {
        monthChart.destroy();
    }
    monthChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels,
            datasets: [
                { label: 'Office (h)', data: officeData, backgroundColor: '#0d6efd', stack: 'work' },
                { label: 'Home (h)', data: homeData, backgroundColor: '#6f42c1', stack: 'work' },
                {
                    label: 'Daily norm (h)', data: normData, type: 'line',
                    borderColor: '#dc3545', borderDash: [5, 4], pointRadius: 0, fill: false,
                },
            ],
        },
        plugins: [dayShadingPlugin(daily)],
        options: {
            responsive: true,
            // intersect: false — pokaż chmurkę dla całej kolumny dnia, nawet gdy słupek
            // ma wysokość 0 (typowo sobota/niedziela bez pracy), nie tylko po trafieniu w słupek.
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { title: { display: true, text: 'Day of month' } },
                y: { title: { display: true, text: 'Hours' }, beginAtZero: true },
            },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: (items) => {
                            const d = daily[items[0].dataIndex];
                            const special = d.special ? ` — ${SPECIAL_LABELS[d.special.type] ?? d.special.type}` : '';
                            return `${items[0].label} (${d.weekday})${special}`;
                        },
                    },
                },
            },
        },
    });
}

const MONTH_NAMES = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];

// rows: tablica z /reports/stats (month, month_balance, cumulative_overtime)
function renderStatsChart(rows) {
    const labels = rows.map((r) => r.month);
    const monthly = rows.map((r) => r.month_balance / 60);
    const cumulative = rows.map((r) => r.cumulative_overtime / 60);

    const ctx = document.getElementById('stats-chart');
    if (statsChart) {
        statsChart.destroy();
    }
    statsChart = new Chart(ctx, {
        data: {
            labels,
            datasets: [
                { type: 'bar', label: 'Net per month (h)', data: monthly, backgroundColor: '#198754' },
                {
                    type: 'line', label: 'Cumulative (h)', data: cumulative,
                    borderColor: '#0d6efd', backgroundColor: '#0d6efd', pointRadius: 3, fill: false,
                },
            ],
        },
        options: {
            responsive: true,
            scales: { y: { title: { display: true, text: 'Hours' } } },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: (items) => {
                            const [year, month] = items[0].label.split('-');
                            return `${items[0].label} (${MONTH_NAMES[Number(month) - 1]} ${year})`;
                        },
                    },
                },
            },
        },
    });
}
