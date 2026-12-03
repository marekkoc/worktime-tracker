<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reports — Time Tracking</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width: 960px;">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Reports</h1>
        <div class="d-flex align-items-center gap-3">
            <a href="index.php" class="link-secondary">&larr; today</a>
            <a href="manual.php" class="link-secondary">Edit Entries</a>
        </div>
    </div>

    <div id="alert-box" class="alert d-none" role="alert"></div>

    <div class="mb-3 d-flex gap-3">
        <button class="btn btn-link p-0" type="button" data-bs-toggle="collapse" data-bs-target="#legend-section">
            Show/hide legend
        </button>
        <button class="btn btn-link p-0 d-none" type="button" id="stats-help-toggle" data-bs-toggle="collapse" data-bs-target="#stats-help-section">
            How is this calculated?
        </button>
    </div>
    <div class="collapse" id="legend-section">
        <div class="card card-body mt-2 mb-3" id="legend-body"></div>
    </div>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-month-btn" data-bs-toggle="tab" data-bs-target="#tab-month" type="button">Monthly</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-week-btn" data-bs-toggle="tab" data-bs-target="#tab-week" type="button">Weekly</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-stats-btn" data-bs-toggle="tab" data-bs-target="#tab-stats" type="button">Statistics</button>
        </li>
    </ul>

    <div class="tab-content">

        <!-- ===== Monthly report ===== -->
        <div class="tab-pane fade show active" id="tab-month" role="tabpanel">
            <div class="mb-3">
                <label for="month-input" class="form-label">Month</label>
                <input type="month" class="form-control" id="month-input" style="max-width: 200px">
            </div>

            <div class="row g-3 mb-3" id="month-summary-cards"></div>

            <div id="month-special-badges" class="mb-3"></div>

            <div class="card mb-3">
                <div class="card-body">
                    <canvas id="month-chart" height="100"></canvas>
                </div>
            </div>

            <div class="card">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Day</th>
                                <th>Week</th>
                                <th class="text-end" style="cursor: help;" title="Total minutes worked in the office.">Office</th>
                                <th class="text-end" style="cursor: help;" title="Total minutes worked remotely (from home).">Home</th>
                                <th class="text-end" style="cursor: help;" title="Total of all minutes worked (office + home), regardless of special days.">Total</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody id="month-table-body">
                            <tr><td colspan="7" class="text-muted">Loading…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- ===== Weekly report ===== -->
        <div class="tab-pane fade" id="tab-week" role="tabpanel">
            <div class="mb-3">
                <label for="week-input" class="form-label">Week</label>
                <input type="week" class="form-control" id="week-input" style="max-width: 220px">
            </div>

            <div class="row g-3 mb-3" id="week-summary-cards"></div>

            <div class="card">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Day</th>
                                <th class="text-end" style="cursor: help;" title="Total minutes worked in the office.">Office</th>
                                <th class="text-end" style="cursor: help;" title="Total minutes worked remotely (from home).">Home</th>
                                <th class="text-end" style="cursor: help;" title="Total of all minutes worked (office + home), regardless of special days.">Total</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody id="week-table-body">
                            <tr><td colspan="6" class="text-muted">Loading…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- ===== Cumulative overtime statistics ===== -->
        <div class="tab-pane fade" id="tab-stats" role="tabpanel">
            <div class="collapse mb-3" id="stats-help-section">
                <div class="card card-body">
                    <ul class="mb-3">
                        <li><strong>Full norm</strong> = working days (Mon&ndash;Fri) &times; 7h30.</li>
                        <li><strong>Eff. norm</strong> = full norm &minus; days you didn't have to work (sick leave, holiday, day off, vacation, overtime taken) &times; 7h30.</li>
                        <li><strong>Overtime</strong> = total worked &minus; effective norm.</li>
                        <li><strong>Taken</strong> = 7h30 per overtime-taken day, spent from your overtime bank (shown negative).</li>
                        <li><strong>Net this month</strong> = Overtime + Taken &mdash; what actually changes your running total this month.</li>
                        <li><strong>Cumulative</strong> = running sum of "Net this month", starting from the first month with data.</li>
                    </ul>
                    <p class="mb-1"><strong>Worked example:</strong> a month with 22 working days (full norm 165:00) including 3 overtime-taken days (eff. norm 142:30) and 195:20 actually worked:</p>
                    <ul class="mb-1">
                        <li>Overtime = 195:20 &minus; 142:30 = <strong>52:50</strong> (inflated by the 3 days no longer counted in the norm)</li>
                        <li>Taken = 3 &times; 7h30 = <strong>&minus;22:30</strong></li>
                        <li>Net this month = 52:50 &minus; 22:30 = <strong>30:20</strong> &mdash; same as if those 3 days had simply been normal days off, not overtime-taken</li>
                    </ul>
                    <p class="mb-0 text-muted">Taking a banked overtime day never inflates your balance — it costs 7h30 compared to actually working that day, same as it would for any other day off. The "Overtime" and "Taken" columns only look large in months with overtime-taken days; "Net this month" and "Cumulative" tell you what actually changed.</p>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-body">
                    <canvas id="stats-chart" height="100"></canvas>
                </div>
            </div>

            <div class="card">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th style="cursor: help;" title="Hover a month in the table below to see how many days of each special type occurred that month.">Month</th>
                                <th class="text-end" style="cursor: help;" title="Number of working days (Mon-Fri) in the month × 450 min. Theoretical work time, not accounting for holidays, vacation and sick leave.">Full norm</th>
                                <th class="text-end" style="cursor: help;" title="Full norm minus days you didn't have to work (sick leave, holiday, day off, vacation, overtime taken).">Eff. norm</th>
                                <th class="text-end" style="cursor: help;" title="Total of all minutes worked (office + home) in that month.">Total</th>
                                <th class="text-end" style="cursor: help;" title="Total minutes minus effective norm. Positive = overtime, negative = under-worked.">Overtime</th>
                                <th class="text-end" style="cursor: help;" title="Overtime taken: 7h30 per overtime-taken day, spent from your overtime bank (shown negative).">Taken</th>
                                <th class="text-end" style="cursor: help;" title="Overtime plus Taken — how much the cumulative changes this month.">Net this month</th>
                                <th class="text-end" style="cursor: help;" title="Running sum of &quot;Net this month&quot;, starting from the first month with data.">Cumulative</th>
                            </tr>
                        </thead>
                        <tbody id="stats-table-body">
                            <tr><td colspan="8" class="text-muted">Loading…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script src="assets/charts.js"></script>
<script src="assets/reports.js"></script>
</body>
</html>
