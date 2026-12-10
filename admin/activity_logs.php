<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$filterAction = trim($_GET['filter_action'] ?? '');
$filterUser   = trim($_GET['filter_user']   ?? '');
$filterFrom   = trim($_GET['filter_from']   ?? '');
$filterTo     = trim($_GET['filter_to']     ?? '');
$filterSource = trim($_GET['filter_source'] ?? '');

$page    = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$perPage = 20;
$offset  = ($page - 1) * $perPage;

function buildActivityFilter($filterAction, $filterUser, $filterFrom, $filterTo) {
    $and = [];

    if ($filterAction !== '') {
        $and[] = ['action' => $filterAction];
    }
    if ($filterUser !== '') {
        $and[] = ['user_name' => new MongoDB\BSON\Regex(preg_quote($filterUser, '/'), 'i')];
    }
    if ($filterFrom !== '') {
        $from = strtotime($filterFrom . ' 00:00:00');
        if ($from !== false) {
            $and[] = ['created_at' => ['$gte' => new MongoDB\BSON\UTCDateTime($from * 1000)]];
        }
    }
    if ($filterTo !== '') {
        $to = strtotime($filterTo . ' 23:59:59');
        if ($to !== false) {
            $and[] = ['created_at' => ['$lte' => new MongoDB\BSON\UTCDateTime($to * 1000)]];
        }
    }

    return empty($and) ? [] : ['$and' => $and];
}

$filter = buildActivityFilter($filterAction, $filterUser, $filterFrom, $filterTo);

function formatLogDate($ts) {
    if ($ts instanceof MongoDB\BSON\UTCDateTime) {
        return $ts->toDateTime()->format('M d, Y H:i');
    }
    if ($ts) {
        $s = (string)$ts;
        $t = strtotime($s);
        return $t ? date('M d, Y H:i', $t) : $s;
    }
    return '—';
}

$logsColl = $db->selectCollection('activity_logs');

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    try {
        $cursor = $logsColl->find($filter, ['sort' => ['created_at' => -1]]);

        $filename = 'activity_logs_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'User ID', 'User', 'Action', 'Description', 'IP Address', 'User Agent', 'Date']);
        foreach ($cursor as $r) {
            fputcsv($out, [
                (string)$r['_id'],
                $r['user_id'] ?? '',
                $r['user_name'] ?? 'System',
                $r['action'] ?? '',
                $r['description'] ?? '',
                $r['ip_address'] ?? '',
                $r['user_agent'] ?? '',
                formatLogDate($r['created_at'] ?? null),
            ]);
        }
        fclose($out);
        exit;
    } catch (Exception $e) {
        error_log('Activity logs CSV export error: ' . $e->getMessage());
    }
}

$logs       = [];
$total      = 0;
$totalPages = 1;

try {
    $total = $logsColl->countDocuments($filter);
    $totalPages = max(1, (int)ceil($total / $perPage));

    if ($page > $totalPages) {
        $page   = $totalPages;
        $offset = ($page - 1) * $perPage;
    }

    $cursor = $logsColl->find($filter, [
        'sort'  => ['created_at' => -1],
        'skip'  => $offset,
        'limit' => $perPage,
    ]);

    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];
        $logs[] = $arr;
    }
} catch (Exception $e) {
    error_log('Activity logs fetch error: ' . $e->getMessage());
}

$printLogs = [];
try {
    $cursor = $logsColl->find($filter, ['sort' => ['created_at' => -1]]);
    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];
        $printLogs[] = $arr;
    }
} catch (Exception $e) {
    error_log('Activity logs print fetch error: ' . $e->getMessage());
    $printLogs = $logs;
}

$message      = '';
$messageType  = '';
$clearDetails = [];

if (isset($_GET['clear']) && $_GET['clear'] === 'true') {
    $days = isset($_GET['days']) ? intval($_GET['days']) : 30;

    if ($days < 0) {
        $message = 'Please enter a valid number of days (0 or greater).';
        $messageType = 'error';
    } else {
        try {
            $cutoff = new MongoDB\BSON\UTCDateTime((time() - ($days * 86400)) * 1000);

            $totalInTable = $logsColl->countDocuments();
            $toDelete     = $logsColl->countDocuments(['created_at' => ['$lt' => $cutoff]]);

            if ($toDelete === 0) {
                $clearDetails[] = "ℹ 0 log(s) older than {$days} day(s) (collection has {$totalInTable} total).";
                $message     = "Nothing to delete — no logs older than {$days} day(s).";
                $messageType = 'error';
            } else {
                $result     = $logsColl->deleteMany(['created_at' => ['$lt' => $cutoff]]);
                $deleted    = $result->getDeletedCount();
                $remaining  = $totalInTable - $deleted;

                $dayLabel = $days === 1 ? '1 day' : "{$days} days";
                $clearDetails[] = "✓ Deleted {$deleted} log(s), {$remaining} remaining.";
                $message     = "Cleared {$deleted} log(s) older than {$dayLabel}.";
                $messageType = 'success';

                if (function_exists('logActivity')) {
                    logActivity(
                        'clear_logs',
                        "Cleared {$deleted} log(s) (older than {$dayLabel})",
                        $_SESSION['user_id'] ?? null,
                        $_SESSION['user_name'] ?? 'Admin'
                    );
                }
            }
        } catch (Exception $e) {
            error_log('Clear activity logs error: ' . $e->getMessage());
            $message     = 'Failed to clear logs: ' . $e->getMessage();
            $messageType = 'error';
        }
    }
}

$actionsList = [];
try {
    $actionsList = $logsColl->distinct('action', ['action' => ['$nin' => [null, '']]]);
    sort($actionsList);
} catch (Exception $e) {
    error_log('Fetch distinct actions error: ' . $e->getMessage());
}

function buildQueryString($overrides = []) {
    $params = array_merge([
        'filter_action' => $_GET['filter_action'] ?? '',
        'filter_user'   => $_GET['filter_user']   ?? '',
        'filter_from'   => $_GET['filter_from']   ?? '',
        'filter_to'     => $_GET['filter_to']     ?? '',
        'filter_source' => $_GET['filter_source'] ?? '',
        'page'          => $_GET['page']          ?? 1,
    ], $overrides);
    $params = array_filter($params, function ($v) { return $v !== '' && $v !== null; });
    return '?' . http_build_query($params);
}

$hasFilters = $filterAction || $filterUser || $filterFrom || $filterTo;

$page_title = 'Activity Logs';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activity Logs - WittyMart Admin</title>
    <link rel="stylesheet" href="admin.css">
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header" style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <span class="badge badge-info" style="padding:8px 16px; background:#e8f5f0; color:#05573c; border-radius:20px; font-weight:600;">
                    <i class="fas fa-history"></i>
                    Total: <?php echo $total; ?> logs
                    <?php if ($hasFilters): ?>
                        <span style="color:#888;">(filtered)</span>
                    <?php endif; ?>
                </span>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn-sm btn-primary" onclick="window.print()">
                        <i class="fas fa-print"></i> Print
                    </button>
                    <a href="<?php echo htmlspecialchars(buildQueryString(['export' => 'csv', 'page' => null])); ?>"
                       class="btn-sm btn-success">
                        <i class="fas fa-file-csv"></i> Download CSV
                    </a>
                    <button type="button" class="btn-sm btn-danger" onclick="clearLogs()">
                        <i class="fas fa-trash"></i> Clear Old Logs
                    </button>
                </div>
            </header>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message); ?>

                    <?php if (!empty($clearDetails)): ?>
                        <ul style="margin:10px 0 0 20px; font-size:13px;">
                            <?php foreach ($clearDetails as $line): ?>
                                <li><?php echo $line; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="admin-card">
                <div class="card-body">

                    <form method="GET" class="logs-filter" style="padding:14px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; border-bottom:1px solid #eee;">
                        <div class="search-box" style="flex:1; min-width:220px;">
                            <i class="fas fa-search"></i>
                            <input type="text" name="filter_user"
                                   value="<?php echo htmlspecialchars($filterUser); ?>"
                                   placeholder="Filter by user name...">
                        </div>

                        <select name="filter_action" class="filter-select">
                            <option value="">All Actions</option>
                            <?php foreach ($actionsList as $a): ?>
                                <option value="<?php echo htmlspecialchars($a); ?>"
                                    <?php echo $filterAction === $a ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($a); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <input type="date" name="filter_from" class="filter-select"
                               value="<?php echo htmlspecialchars($filterFrom); ?>"
                               title="From date">

                        <input type="date" name="filter_to" class="filter-select"
                               value="<?php echo htmlspecialchars($filterTo); ?>"
                               title="To date">

                        <button type="submit" class="btn-sm btn-primary">
                            <i class="fas fa-filter"></i> Apply
                        </button>

                        <?php if ($hasFilters): ?>
                            <a href="activity_logs.php" class="btn-sm" style="background:#f0f0f0; color:#333; text-decoration:none; padding:8px 14px; border-radius:4px; font-size:12px; font-weight:600;">
                                <i class="fas fa-times"></i> Clear
                            </a>
                        <?php endif; ?>
                    </form>

                    <div class="table-toolbar" style="padding:14px;">
                        <div class="search-box">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchLogs"
                                   placeholder="Quick search on this page..."
                                   onkeyup="filterTable('searchLogs', 'logsTable')">
                        </div>
                    </div>

                    <?php if (count($logs) > 0): ?>
                        <table class="admin-table" id="logsTable">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>User</th>
                                    <th>Action</th>
                                    <th>Description</th>
                                    <th>IP Address</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td>#<?php echo htmlspecialchars(substr($log['id'] ?? '', -6)); ?></td>
                                        <td><?php echo htmlspecialchars($log['user_name'] ?? 'System'); ?></td>
                                        <td>
                                            <span class="badge badge-<?php echo getActivityBadge($log['action'] ?? ''); ?>">
                                                <?php echo ucfirst(htmlspecialchars($log['action'] ?? '')); ?>
                                            </span>
                                        </td>
                                        <td><?php echo htmlspecialchars($log['description'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                                        <td><?php echo formatLogDate($log['created_at'] ?? null); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <?php if ($totalPages > 1): ?>
                            <div class="pagination no-print">
                                <?php if ($page > 1): ?>
                                    <a href="<?php echo htmlspecialchars(buildQueryString(['page' => $page - 1])); ?>" class="page-link">
                                        <i class="fas fa-chevron-left"></i> Prev
                                    </a>
                                <?php endif; ?>

                                <?php
                                    $start = max(1, $page - 2);
                                    $end   = min($totalPages, $page + 2);
                                    if ($start > 1) echo '<span class="page-link" style="pointer-events:none;">…</span>';
                                    for ($i = $start; $i <= $end; $i++):
                                ?>
                                    <a href="<?php echo htmlspecialchars(buildQueryString(['page' => $i])); ?>"
                                       class="page-link <?php echo $i === $page ? 'active' : ''; ?>">
                                        <?php echo $i; ?>
                                    </a>
                                <?php
                                    endfor;
                                    if ($end < $totalPages) echo '<span class="page-link" style="pointer-events:none;">…</span>';
                                ?>

                                <?php if ($page < $totalPages): ?>
                                    <a href="<?php echo htmlspecialchars(buildQueryString(['page' => $page + 1])); ?>" class="page-link">
                                        Next <i class="fas fa-chevron-right"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="text-muted text-center" style="padding: 40px 0;">
                            <i class="fas fa-inbox" style="font-size: 48px; display: block; margin-bottom: 10px; opacity: 0.5;"></i>
                            No activity logs found
                            <?php if ($hasFilters): ?>
                                <br><small style="color:#999;">(Filters are applied — try clearing them)</small>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <div class="print-only-table">
        <div class="print-header">
            <h1>WittyMart — Activity Logs</h1>
            <div class="print-meta">
                <?php if ($hasFilters): ?>
                    <span class="print-filter">
                        Filtered:
                        <?php if ($filterAction): ?> action = <strong><?php echo htmlspecialchars($filterAction); ?></strong><?php endif; ?>
                        <?php if ($filterUser): ?> user contains <strong><?php echo htmlspecialchars($filterUser); ?></strong><?php endif; ?>
                        <?php if ($filterFrom): ?> from <strong><?php echo htmlspecialchars($filterFrom); ?></strong><?php endif; ?>
                        <?php if ($filterTo): ?> to <strong><?php echo htmlspecialchars($filterTo); ?></strong><?php endif; ?>
                    </span>
                <?php else: ?>
                    <span class="print-filter">All activity logs</span>
                <?php endif; ?>
                <span class="print-count">Total: <strong><?php echo count($printLogs); ?></strong> log(s)</span>
                <span class="print-date">Printed on <?php echo date('d M Y, H:i'); ?></span>
            </div>
        </div>

        <?php if (count($printLogs) > 0): ?>
            <table class="print-table">
                <thead>
                    <tr>
                        <th style="width:60px;">ID</th>
                        <th style="width:120px;">User</th>
                        <th style="width:100px;">Action</th>
                        <th>Description</th>
                        <th style="width:110px;">IP Address</th>
                        <th style="width:130px;">Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($printLogs as $log): ?>
                        <tr>
                            <td>#<?php echo htmlspecialchars(substr($log['id'] ?? '', -6)); ?></td>
                            <td><?php echo htmlspecialchars($log['user_name'] ?? 'System'); ?></td>
                            <td><?php echo ucfirst(htmlspecialchars($log['action'] ?? '')); ?></td>
                            <td><?php echo htmlspecialchars($log['description'] ?? 'N/A'); ?></td>
                            <td><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                            <td><?php echo formatLogDate($log['created_at'] ?? null); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p style="text-align:center; color:#666; padding:20px;">No activity logs found.</p>
        <?php endif; ?>
    </div>

    <script>
        function filterTable(inputId, tableId) {
            const input = document.getElementById(inputId);
            const table = document.getElementById(tableId);
            if (!input || !table) return;

            const filter = input.value.toLowerCase();
            table.querySelectorAll('tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
            });
        }

        function clearLogs() {
            const input = prompt(
                'Delete activity logs older than how many days?\n\n' +
                'Examples: 1 = older than 1 day, 7 = older than 1 week, 30 = older than 1 month, 0 = delete ALL logs',
                '30'
            );

            if (input === null) return;

            const days = parseInt(input, 10);

            if (isNaN(days) || days < 0) {
                alert('Please enter a valid number of days (0 or greater).');
                return;
            }

            let confirmMsg;
            if (days === 0) {
                confirmMsg = '⚠️ This will DELETE ALL activity logs. Are you sure?';
            } else {
                confirmMsg = `Delete all logs older than ${days} day(s)?`;
            }

            if (confirm(confirmMsg)) {
                window.location.href = '?clear=true&days=' + days;
            }
        }
    </script>

    <style>
        .badge-login   { background: #17a2b8; color: #fff; }
        .badge-logout  { background: #dc3545; color: #fff; }
        .badge-create  { background: #28a745; color: #fff; }
        .badge-update  { background: #ffc107; color: #333; }
        .badge-delete  { background: #dc3545; color: #fff; }
        .badge-view    { background: #007bff; color: #fff; }
        .badge-system  { background: #6c757d; color: #fff; }

        .pagination { display:flex; justify-content:center; gap:5px; margin-top:15px; flex-wrap:wrap; align-items:center; }
        .page-link { display:inline-block; padding:6px 12px; background:var(--bg); color:var(--text); text-decoration:none; border-radius:4px; border:1px solid var(--border); transition:all 0.3s ease; font-size:13px; }
        .page-link:hover { background:var(--primary); color:#fff; }
        .page-link.active { background:var(--primary); color:#fff; border-color:var(--primary); }

        .filter-select { padding:8px 12px; border-radius:6px; border:1px solid #ddd; background:#fff; font-size:13px; font-family:inherit; cursor:pointer; }
        .filter-select:focus { outline:none; border-color:#05573c; box-shadow:0 0 0 3px rgba(5,87,60,0.1); }

        .search-box { display:flex; align-items:center; gap:10px; background:#fff; padding:6px 14px; border-radius:8px; border:1px solid #ddd; }
        .search-box input { border:none; background:transparent; padding:6px 0; outline:none; width:100%; font-size:13px; }

        .btn-sm.btn-primary { background:#05573c; color:#fff; border:none; padding:8px 16px; border-radius:4px; cursor:pointer; font-size:12px; font-weight:600; font-family:inherit; }
        .btn-sm.btn-primary:hover { background:#03402c; }
        .btn-sm.btn-danger { background:#dc3545; color:#fff; border:none; padding:8px 14px; border-radius:4px; cursor:pointer; font-size:12px; font-weight:600; font-family:inherit; }
        .btn-sm.btn-danger:hover { background:#c82333; }
        .btn-sm.btn-success { background:#28a745; color:#fff; text-decoration:none; padding:8px 14px; border-radius:4px; font-size:12px; font-weight:600; display:inline-flex; align-items:center; gap:6px; }
        .btn-sm.btn-success:hover { background:#218838; }

        @media screen { .print-only-table { display:none; } }

        @media print {
            @page { margin:12mm 10mm; size:A4 portrait; }
            body > * { display:none !important; }
            body > .print-only-table { display:block !important; }
            header, .header, nav, .sidebar, .admin-sidebar, .admin-header,
            .table-toolbar, .logs-filter, .pagination, .alert, .btn-sm, form,
            .admin-main, .admin-card, .admin-wrapper { display:none !important; }

            .print-only-table { display:block !important; color:#000 !important; background:#fff !important; font-family:-apple-system,'Segoe UI',Roboto,Arial,sans-serif; font-size:9.5pt; line-height:1.4; }
            .print-only-table .print-header { border-bottom:3px solid #05573c; padding-bottom:10px; margin-bottom:14px; }
            .print-only-table .print-header h1 { font-size:18pt; font-weight:800; color:#05573c; margin:0 0 6px; letter-spacing:0.3px; }
            .print-only-table .print-meta { font-size:9pt; color:#444; display:flex; flex-wrap:wrap; gap:6px 18px; align-items:center; }
            .print-only-table .print-meta strong { color:#000; }
            .print-only-table .print-filter { background:#f0faf5; border-left:3px solid #05573c; padding:3px 10px; border-radius:4px; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .print-only-table .print-count { background:#eef; padding:3px 10px; border-radius:4px; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .print-only-table .print-date { margin-left:auto; font-style:italic; color:#666; }
            .print-only-table .print-table { width:100%; border-collapse:collapse; }
            .print-only-table .print-table thead { display:table-header-group; }
            .print-only-table .print-table th { background:#05573c !important; color:#fff !important; text-align:left; font-weight:700; padding:7px 8px; border:1px solid #03402c; font-size:9pt; text-transform:uppercase; letter-spacing:0.4px; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .print-only-table .print-table td { padding:6px 8px; border:1px solid #bbb; color:#000; font-size:9pt; vertical-align:top; word-break:break-word; }
            .print-only-table .print-table tbody tr:nth-child(even) td { background:#f7f9f8 !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .print-only-table .print-table tbody tr { page-break-inside:avoid; }
        }
    </style>
</body>
</html>
