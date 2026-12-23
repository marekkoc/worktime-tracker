<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Entries — Time Tracking</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width: 1100px;">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Edit Entries</h1>
        <div class="d-flex align-items-center gap-3">
            <a href="index.php" class="link-secondary">&larr; today</a>
            <a href="reports.php" class="link-secondary">Reports</a>
        </div>
    </div>

    <div id="alert-box" class="alert d-none" role="alert"></div>

    <div class="card mb-3">
        <div class="card-header">Import TXT / CSV / JSONL</div>
        <div class="card-body">
            <form id="import-form" class="row g-3 align-items-end">
                <div class="col-auto">
                    <label for="import-filter" class="form-label">Format</label>
                    <select class="form-select" id="import-filter">
                        <option value=".txt,.csv,.jsonl">All supported (.txt, .csv, .jsonl)</option>
                        <option value=".txt">TXT only (.txt)</option>
                        <option value=".csv">CSV only (.csv)</option>
                        <option value=".jsonl">JSONL only (.jsonl)</option>
                        <option value="">All files</option>
                    </select>
                </div>
                <div class="col-auto">
                    <label for="import-file" class="form-label">File</label>
                    <input type="file" class="form-control" id="import-file" accept=".txt,.csv,.jsonl" required>
                </div>
                <div class="col-auto">
                    <label for="import-year-month" class="form-label">Year and month <span class="text-muted">(TXT/CSV only)</span></label>
                    <input type="month" class="form-control" id="import-year-month">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">Import</button>
                </div>
            </form>
            <div id="import-result" class="mt-3"></div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">Export to TXT/CSV/JSONL</div>
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-auto">
                    <label for="export-month" class="form-label">Month</label>
                    <input type="month" class="form-control" id="export-month">
                </div>
                <div class="col-auto">
                    <button type="button" class="btn btn-outline-primary" id="export-txt-btn">Download TXT</button>
                </div>
                <div class="col-auto">
                    <button type="button" class="btn btn-outline-primary" id="export-csv-btn">Download CSV</button>
                </div>
                <div class="col-auto">
                    <button type="button" class="btn btn-outline-primary" id="export-jsonl-btn">Download JSONL</button>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">Backup</div>
        <div class="card-body">
            <button type="button" class="btn btn-outline-secondary" id="backup-db-btn">Save database backup</button>
        </div>
    </div>

    <div class="mb-3">
        <button class="btn btn-success" id="add-toggle-btn">Add entry</button>
    </div>

    <div class="card mb-3 d-none" id="add-form-card">
        <div class="card-body">
            <form id="add-form" class="row g-3">
                <div class="col-auto">
                    <label for="add-date" class="form-label">Date <span class="text-muted">(special day: first and last day)</span></label>
                    <input type="date" class="form-control" id="add-date" required>
                </div>
                <div class="col-auto">
                    <label class="form-label d-block">Type</label>
                    <div class="btn-group" role="group">
                        <input type="radio" class="btn-check" name="add-type" id="add-type-office" value="office" checked>
                        <label class="btn btn-outline-primary" for="add-type-office">Office [B]</label>

                        <input type="radio" class="btn-check" name="add-type" id="add-type-home" value="home">
                        <label class="btn btn-outline-primary" for="add-type-home">Home [D]</label>
                    </div>
                </div>
                <div class="col-auto">
                    <label for="add-special" class="form-label">Special day</label>
                    <select class="form-select" id="add-special">
                        <option value="">—</option>
                        <option value="vacation">Vacation</option>
                        <option value="L4">Sick leave</option>
                        <option value="holiday">Holiday (public/religious holiday)</option>
                        <option value="day_off">Day off</option>
                        <option value="overtime_taken">Overtime taken</option>
                        <option value="info">Info</option>
                    </select>
                </div>
                <div class="col-auto">
                    <label for="add-start" class="form-label">Start time</label>
                    <input type="time" class="form-control" id="add-start" step="300">
                </div>
                <div class="col-auto">
                    <label for="add-end" class="form-label">End time</label>
                    <input type="time" class="form-control" id="add-end" step="300">
                </div>
                <div class="col-auto">
                    <label for="add-duration" class="form-label">Duration (min), if no times</label>
                    <input type="number" min="1" class="form-control" id="add-duration" style="max-width: 140px">
                </div>
                <div class="col-12">
                    <label for="add-notes" class="form-label">Note</label>
                    <input type="text" class="form-control" id="add-notes">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-success" id="add-form-submit-btn">Save</button>
                    <button type="button" class="btn btn-link" id="add-cancel-btn">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div class="mb-3">
        <label for="month-input" class="form-label">Month</label>
        <input type="month" class="form-control" id="month-input" style="max-width: 200px">
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0" style="table-layout: fixed;">
                <colgroup>
                    <col style="width: 18%;">
                    <col style="width: 13%;">
                    <col style="width: 10%;">
                    <col style="width: 10%;">
                    <col style="width: 15%;">
                    <col style="width: 10%;">
                    <col style="width: 24%;">
                </colgroup>
                <thead>
                    <tr>
                        <th class="text-center text-nowrap">Date</th>
                        <th class="text-center text-nowrap">Type</th>
                        <th class="text-center text-nowrap">Start</th>
                        <th class="text-center text-nowrap">End</th>
                        <th class="text-center text-nowrap">Duration</th>
                        <th class="text-center text-nowrap">Source</th>
                        <th class="text-center text-nowrap">Actions</th>
                    </tr>
                </thead>
                <tbody id="sessions-body">
                    <tr><td colspan="7" class="text-muted">Loading…</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
<script src="assets/manual.js"></script>
</body>
</html>
