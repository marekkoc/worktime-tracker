<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Time Tracking — Today</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width: 720px;">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Time Tracking</h1>
        <div class="d-flex align-items-center gap-3">
            <a href="reports.php" class="link-secondary">Reports</a>
            <a href="manual.php" class="link-secondary">Edit Entries</a>
        </div>
    </div>

    <div id="alert-box" class="alert d-none" role="alert"></div>

    <div class="card mb-4 position-relative">
        <button type="button" id="refresh-btn" class="btn btn-sm btn-outline-secondary position-absolute top-0 end-0 m-2" title="Reload date and today's sessions">Refresh</button>
        <div class="card-body">
            <div class="mb-3 d-flex align-items-center gap-2 flex-wrap">
                <span class="badge bg-secondary" id="status-badge">Loading…</span>
                <span id="special-day-area" class="mx-auto"></span>
            </div>

            <div class="small text-muted mb-3" id="balance-area"></div>

            <div class="btn-group mb-3" role="group" id="location-group">
                <input type="radio" class="btn-check" name="location" id="loc-office" value="office" checked>
                <label class="btn btn-outline-primary" for="loc-office">Office</label>

                <input type="radio" class="btn-check" name="location" id="loc-home" value="home">
                <label class="btn btn-outline-primary" for="loc-home">Home</label>
            </div>

            <div class="row g-3 align-items-center">
                <div class="col-auto">
                    <label for="start-time-input" class="form-label">Start time</label>
                    <div class="input-group mb-2">
                        <input type="time" class="form-control" id="start-time-input" step="300">
                        <button class="btn btn-outline-secondary" type="button" id="start-time-now-btn" title="Set to current time (rounded to 5 min)">Now</button>
                    </div>
                    <button class="btn btn-success w-100" id="start-btn">Clock In</button>
                </div>
                <div class="col-auto">
                    <label for="end-time-input" class="form-label">End time</label>
                    <div class="input-group mb-2">
                        <input type="time" class="form-control" id="end-time-input" step="300">
                        <button class="btn btn-outline-secondary" type="button" id="end-time-now-btn" title="Set to current time (rounded to 5 min)">Now</button>
                    </div>
                    <button class="btn btn-danger w-100" id="stop-btn">Clock Out</button>
                </div>
                <div class="col d-flex flex-column align-items-end justify-content-between align-self-stretch" style="margin-top: -6px;">
                    <div class="display-6 text-secondary mb-0 text-nowrap" id="today-label"></div>
                    <a href="reports.php" class="btn btn-primary" id="reports-btn">Reports</a>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">Today's sessions</div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Start</th>
                        <th>End</th>
                        <th class="text-end">Duration</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="sessions-body">
                    <tr><td colspan="5" class="text-muted">Loading…</td></tr>
                </tbody>
                <tfoot>
                    <tr class="table-light fw-bold">
                        <td colspan="3">Total</td>
                        <td class="text-end" id="sessions-total">—</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>

<script src="assets/app.js"></script>
</body>
</html>
