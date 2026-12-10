<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$message     = '';
$messageType = '';

function getColorClass($color) {
    $colors = [
        'primary' => '#3498db',
        'info'    => '#17a2b8',
        'success' => '#28a745',
        'warning' => '#ffc107',
        'danger'  => '#dc3545',
    ];
    return $colors[$color] ?? '#6c757d';
}

function timeAgo($ts) {
    if ($ts instanceof MongoDB\BSON\UTCDateTime) {
        $time = $ts->toDateTime()->getTimestamp();
    } elseif ($ts) {
        $time = strtotime((string)$ts) ?: 0;
    } else {
        return '—';
    }
    if ($time === 0) return '—';
    $diff = time() - $time;
    if ($diff < 0) $diff = 0;

    if ($diff < 60)     return $diff . 's ago';
    if ($diff < 3600)   return floor($diff / 60) . 'm ago';
    if ($diff < 86400)  return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M d, Y', $time);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $id     = trim($_POST['id'] ?? '');
    $type   = sanitize($_POST['type'] ?? '');

    if ($action === 'mark_read') {
        try {
            $rows = 0;
            if ($id !== '') {
                $oid = new MongoDB\BSON\ObjectId($id);
                switch ($type) {
                    case 'contact':
                        $rows = $db->selectCollection('contact_us')->updateOne(['_id' => $oid], ['$set' => ['status' => 'read']])->getModifiedCount();
                        break;
                    case 'newsletter':
                        $rows = $db->selectCollection('newsletter_subscribers')->updateOne(['_id' => $oid], ['$set' => ['status' => 'active']])->getModifiedCount();
                        break;
                    case 'agent':
                        $rows = $db->selectCollection('agent_chat_requests')->updateOne(['_id' => $oid], ['$set' => ['status' => 'resolved']])->getModifiedCount();
                        break;
                    case 'order':
                        $rows = $db->selectCollection('orders')->updateOne(['_id' => $oid], ['$set' => ['status' => 'processing']])->getModifiedCount();
                        break;
                    case 'login':
                        try {
                            $rows = $db->selectCollection('activity_logs')->updateOne(['_id' => $oid], ['$set' => ['read_at' => new MongoDB\BSON\UTCDateTime()]])->getModifiedCount();
                        } catch (Exception $e) {
                            $rows = 1;
                        }
                        break;
                    default:
                        throw new Exception('Invalid notification type');
                }
            }

            if ($rows > 0) {
                $message     = 'Notification marked as read!';
                $messageType = 'success';
            } else {
                $message     = 'Nothing was updated — the notification may already be read, or the record was not found.';
                $messageType = 'error';
            }
        } catch (Exception $e) {
            error_log('Mark read error: ' . $e->getMessage());
            $message     = 'Error: ' . $e->getMessage();
            $messageType = 'error';
        }
    }

    if ($action === 'mark_all_read') {
        try {
            $total = 0;
            $total += $db->selectCollection('contact_us')->updateMany(['status' => 'unread'], ['$set' => ['status' => 'read']])->getModifiedCount();
            $total += $db->selectCollection('newsletter_subscribers')->updateMany(['status' => 'pending'], ['$set' => ['status' => 'active']])->getModifiedCount();
            $total += $db->selectCollection('agent_chat_requests')->updateMany(['status' => 'pending'], ['$set' => ['status' => 'resolved']])->getModifiedCount();
            $total += $db->selectCollection('orders')->updateMany(['status' => 'pending'], ['$set' => ['status' => 'processing']])->getModifiedCount();

            try {
                $total += $db->selectCollection('activity_logs')->updateMany(
                    ['action' => 'failed_login', 'read_at' => null],
                    ['$set' => ['read_at' => new MongoDB\BSON\UTCDateTime()]]
                )->getModifiedCount();
            } catch (Exception $e) {
            }

            $message     = "Marked $total notification(s) as read.";
            $messageType = 'success';
        } catch (Exception $e) {
            error_log('Mark all read error: ' . $e->getMessage());
            $message     = 'Database error: ' . $e->getMessage();
            $messageType = 'error';
        }
    }

    if ($action === 'delete') {
        try {
            $table = sanitize($_POST['table'] ?? '');
            $allowed = ['contact_us', 'newsletter_subscribers', 'agent_chat_requests', 'orders', 'activity_logs'];

            if (!in_array($table, $allowed, true)) {
                throw new Exception('Invalid table name');
            }
            if ($id === '') {
                throw new Exception('Invalid ID');
            }

            $res = $db->selectCollection($table)->deleteOne(['_id' => new MongoDB\BSON\ObjectId($id)]);

            if ($res->getDeletedCount() > 0) {
                $message     = 'Notification deleted successfully!';
                $messageType = 'success';
            } else {
                $message     = 'Nothing was deleted.';
                $messageType = 'error';
            }
        } catch (Exception $e) {
            $message     = $e->getMessage();
            $messageType = 'error';
        }
    }
}

$notifications = [];

try {
    try {
        $cursor = $db->selectCollection('contact_us')->find(
            [],
            ['sort' => ['status' => 1, 'created_at' => -1], 'limit' => 50]
        );
        foreach ($cursor as $doc) {
            $isUnread = ($doc['status'] ?? 'unread') === 'unread';
            $msgText  = (string)($doc['message'] ?? '');
            $notifications[] = [
                'id'          => (string)$doc['_id'],
                'type'        => 'contact',
                'type_label'  => 'Contact Message',
                'icon'        => 'fa-envelope',
                'color'       => 'info',
                'title'       => 'Message from ' . htmlspecialchars($doc['name'] ?? ''),
                'description' => substr(htmlspecialchars($msgText), 0, 100) . (strlen($msgText) > 100 ? '...' : ''),
                'user'        => htmlspecialchars($doc['name'] ?? ''),
                'email'       => htmlspecialchars($doc['email'] ?? ''),
                'status'      => $isUnread ? 'unread' : 'read',
                'created_at'  => $doc['created_at'] ?? null,
                'link'        => 'contact_messages.php?id=' . (string)$doc['_id'],
            ];
        }
    } catch (Exception $e) {
        error_log('Notifications: contact_us query failed — ' . $e->getMessage());
    }

    try {
        $cursor = $db->selectCollection('newsletter_subscribers')->find(
            [],
            ['sort' => ['created_at' => -1], 'limit' => 50]
        );
        foreach ($cursor as $doc) {
            $status = $doc['status'] ?? 'active';
            $notifications[] = [
                'id'          => (string)$doc['_id'],
                'type'        => 'newsletter',
                'type_label'  => 'Newsletter Subscriber',
                'icon'        => 'fa-newspaper',
                'color'       => 'success',
                'title'       => 'Newsletter subscriber',
                'description' => 'Email: ' . htmlspecialchars($doc['email'] ?? ''),
                'user'        => htmlspecialchars($doc['email'] ?? ''),
                'email'       => htmlspecialchars($doc['email'] ?? ''),
                'status'      => $status,
                'created_at'  => $doc['created_at'] ?? null,
                'link'        => 'newsletter.php?id=' . (string)$doc['_id'],
            ];
        }
    } catch (Exception $e) {
        error_log('Notifications: newsletter query failed — ' . $e->getMessage());
    }

    try {
        $cursor = $db->selectCollection('agent_chat_requests')->find(
            ['status' => 'pending'],
            ['sort' => ['created_at' => -1]]
        );
        $usersColl = $db->selectCollection('users');
        $userCache = [];
        foreach ($cursor as $doc) {
            $uid = (string)($doc['user_id'] ?? '');
            if ($uid !== '' && !array_key_exists($uid, $userCache)) {
                try {
                    $u = $usersColl->findOne(['_id' => new MongoDB\BSON\ObjectId($uid)], ['projection' => ['name' => 1, 'email' => 1]]);
                    $userCache[$uid] = ['name' => $u['name'] ?? '', 'email' => $u['email'] ?? ''];
                } catch (Exception $e) {
                    $userCache[$uid] = ['name' => '', 'email' => ''];
                }
            }
            $un = $userCache[$uid]['name'] ?? 'Guest';
            $ue = $userCache[$uid]['email'] ?? '';
            $msg = (string)($doc['message'] ?? '');

            $notifications[] = [
                'id'          => (string)$doc['_id'],
                'type'        => 'agent',
                'type_label'  => 'Agent Request',
                'icon'        => 'fa-headset',
                'color'       => 'warning',
                'title'       => 'New agent chat request from ' . htmlspecialchars($un),
                'description' => substr(htmlspecialchars($msg ?: 'No message'), 0, 100) . (strlen($msg) > 100 ? '...' : ''),
                'user'        => htmlspecialchars($un),
                'email'       => htmlspecialchars($ue),
                'status'      => $doc['status'] ?? 'pending',
                'created_at'  => $doc['created_at'] ?? null,
                'link'        => 'agent_requests.php?id=' . (string)$doc['_id'],
            ];
        }
    } catch (Exception $e) {
        error_log('Notifications: agent_chat_requests query failed — ' . $e->getMessage());
    }

    try {
        $since = new MongoDB\BSON\UTCDateTime((time() - 86400) * 1000);
        $cursor = $db->selectCollection('activity_logs')->find(
            ['action' => 'failed_login', 'created_at' => ['$gt' => $since]],
            ['sort' => ['created_at' => -1]]
        );
        foreach ($cursor as $doc) {
            $notifications[] = [
                'id'          => (string)$doc['_id'],
                'type'        => 'login',
                'type_label'  => 'Failed Login Attempt',
                'icon'        => 'fa-shield-alt',
                'color'       => 'danger',
                'title'       => 'Failed admin login attempt',
                'description' => 'IP: ' . htmlspecialchars($doc['ip_address'] ?? '') . ' - ' . htmlspecialchars($doc['description'] ?? ''),
                'user'        => htmlspecialchars($doc['user_name'] ?? 'Unknown'),
                'email'       => '',
                'status'      => 'unread',
                'created_at'  => $doc['created_at'] ?? null,
                'link'        => 'activity_logs.php?id=' . (string)$doc['_id'],
            ];
        }
    } catch (Exception $e) {
        error_log('Notifications: activity_logs query failed — ' . $e->getMessage());
    }

    try {
        $cursor = $db->selectCollection('orders')->find(
            ['status' => 'pending'],
            ['sort' => ['created_at' => -1]]
        );
        $usersColl = $db->selectCollection('users');
        $userCache = [];
        foreach ($cursor as $doc) {
            $uid = (string)($doc['user_id'] ?? '');
            if ($uid !== '' && !array_key_exists($uid, $userCache)) {
                try {
                    $u = $usersColl->findOne(['_id' => new MongoDB\BSON\ObjectId($uid)], ['projection' => ['name' => 1, 'email' => 1]]);
                    $userCache[$uid] = ['name' => $u['name'] ?? '', 'email' => $u['email'] ?? ''];
                } catch (Exception $e) {
                    $userCache[$uid] = ['name' => '', 'email' => ''];
                }
            }
            $un = $userCache[$uid]['name'] ?? 'Guest';
            $ue = $userCache[$uid]['email'] ?? '';

            $total = (float)($doc['total'] ?? 0);
            if ($total instanceof MongoDB\BSON\Decimal128) $total = (float)$total->__toString();

            $notifications[] = [
                'id'          => (string)$doc['_id'],
                'type'        => 'order',
                'type_label'  => 'Pending Order',
                'icon'        => 'fa-truck',
                'color'       => 'primary',
                'title'       => 'New pending order #' . htmlspecialchars($doc['order_number'] ?? ''),
                'description' => 'Total: Ksh ' . number_format($total, 2) . ' - ' . htmlspecialchars($un),
                'user'        => htmlspecialchars($un),
                'email'       => htmlspecialchars($ue),
                'status'      => $doc['status'] ?? 'pending',
                'created_at'  => $doc['created_at'] ?? null,
                'link'        => 'orders.php?id=' . (string)$doc['_id'],
            ];
        }
    } catch (Exception $e) {
        error_log('Notifications: orders query failed — ' . $e->getMessage());
    }

    usort($notifications, function ($a, $b) {
        $ta = ($a['created_at'] instanceof MongoDB\BSON\UTCDateTime) ? $a['created_at']->toDateTime()->getTimestamp() : (strtotime((string)$a['created_at']) ?: 0);
        $tb = ($b['created_at'] instanceof MongoDB\BSON\UTCDateTime) ? $b['created_at']->toDateTime()->getTimestamp() : (strtotime((string)$b['created_at']) ?: 0);
        return $tb - $ta;
    });

} catch (Exception $e) {
    error_log('Get notifications error: ' . $e->getMessage());
    $notifications = [];
}

$totalNotifications = count($notifications);
$unreadCount = 0;
foreach ($notifications as $n) {
    if (in_array($n['status'], ['unread', 'pending'], true)) $unreadCount++;
}

function getTableName($type) {
    $tables = [
        'contact'    => 'contact_us',
        'newsletter' => 'newsletter_subscribers',
        'agent'      => 'agent_chat_requests',
        'login'      => 'activity_logs',
        'order'      => 'orders',
    ];
    return $tables[$type] ?? '';
}

$page_title = 'Notifications';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - WittyMart Admin</title>
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header" style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <span class="badge badge-info" style="padding:8px 16px; background:#e8f5f0; color:#05573c; border-radius:20px; font-weight:600;">
                    <i class="fas fa-bell"></i> <?php echo $unreadCount; ?> unread / <?php echo $totalNotifications; ?> total
                </span>
            </header>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?> alert-persistent">
                    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <div class="admin-card">
                <div class="card-body">
                    <div class="table-toolbar">
                        <div class="search-box">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchNotifications" placeholder="Search notifications..." onkeyup="filterTable('searchNotifications', 'notificationsTable')">
                        </div>
                        <div class="filter-box">
                            <select id="typeFilter" onchange="filterNotifications()">
                                <option value="">All Types</option>
                                <option value="contact">Contact Messages</option>
                                <option value="newsletter">Newsletter Subscriptions</option>
                                <option value="agent">Agent Requests</option>
                                <option value="login">Failed Logins</option>
                                <option value="order">Pending Orders</option>
                            </select>
                        </div>
                        <div class="filter-box">
                            <select id="statusFilter" onchange="filterNotifications()">
                                <option value="">All Statuses</option>
                                <option value="unread">Unread / Pending only</option>
                                <option value="read">Read / Done only</option>
                            </select>
                        </div>
                        <?php if ($unreadCount > 0): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="mark_all_read">
                                <button type="submit" class="btn btn-primary" onclick="return confirm('Mark all notifications as read?')">
                                    <i class="fas fa-check-double"></i> Mark All as Read
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if ($totalNotifications > 0): ?>
                        <table class="admin-table" id="notificationsTable">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Notification</th>
                                    <th>User</th>
                                    <th>Time</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($notifications as $notif): ?>
                                    <?php
                                        $isUnread   = in_array($notif['status'], ['unread', 'pending'], true);
                                        $dataStatus = $isUnread ? 'unread' : 'read';
                                    ?>
                                    <tr class="notification-<?php echo $notif['type']; ?>"
                                        data-type="<?php echo htmlspecialchars($notif['type']); ?>"
                                        data-status="<?php echo $dataStatus; ?>">
                                        <td>
                                            <span class="notification-icon" style="background: <?php echo getColorClass($notif['color']); ?>;">
                                                <i class="fas <?php echo $notif['icon']; ?>"></i>
                                            </span>
                                            <span class="notification-type-label"><?php echo $notif['type_label']; ?></span>
                                        </td>
                                        <td>
                                            <div class="notification-content">
                                                <strong><?php echo $notif['title']; ?></strong>
                                                <div class="notification-desc"><?php echo $notif['description']; ?></div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="notification-user">
                                                <?php if ($notif['user']): ?>
                                                    <i class="fas fa-user"></i> <?php echo $notif['user']; ?>
                                                <?php endif; ?>
                                                <?php if ($notif['email']): ?>
                                                    <br><small><i class="fas fa-envelope"></i> <?php echo $notif['email']; ?></small>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <span title="<?php echo timeAgo($notif['created_at']); ?>">
                                                <?php echo timeAgo($notif['created_at']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge <?php echo $isUnread ? 'badge-warning' : 'badge-success'; ?>">
                                                <?php echo ucfirst($notif['status'] ?? 'unread'); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <a href="<?php echo $notif['link']; ?>" class="btn-sm btn-edit" title="View details">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <?php if ($isUnread): ?>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="action" value="mark_read">
                                                    <input type="hidden" name="id" value="<?php echo htmlspecialchars($notif['id']); ?>">
                                                    <input type="hidden" name="type" value="<?php echo $notif['type']; ?>">
                                                    <button type="submit" class="btn-sm btn-success" title="Mark as read">
                                                        <i class="fas fa-check"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="POST" style="display:inline;">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo htmlspecialchars($notif['id']); ?>">
                                                <input type="hidden" name="table" value="<?php echo getTableName($notif['type']); ?>">
                                                <button type="submit" class="btn-sm btn-delete" onclick="return confirm('Are you sure you want to delete this notification?')">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-check-circle"></i>
                            <h3>All caught up!</h3>
                            <p>No new notifications to display.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <script>
        function filterNotifications() {
            const type   = document.getElementById('typeFilter').value;
            const status = document.getElementById('statusFilter').value;

            document.querySelectorAll('#notificationsTable tbody tr').forEach(row => {
                const rowType   = row.dataset.type || '';
                const rowStatus = row.dataset.status || '';
                let show = true;
                if (type && rowType !== type) show = false;
                if (status && rowStatus !== status) show = false;
                row.style.display = show ? '' : 'none';
            });
        }

        function filterTable(inputId, tableId) {
            const input = document.getElementById(inputId);
            const table = document.getElementById(tableId);
            if (!input || !table) return;

            const filter = input.value.toLowerCase();
            table.querySelectorAll('tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
            });
        }

        setTimeout(function () {
            document.querySelectorAll('.alert-persistent').forEach(function (alert) {
                alert.style.transition = 'opacity 0.5s ease';
                setTimeout(function () {
                    alert.style.opacity = '0';
                    setTimeout(function () { alert.remove(); }, 500);
                }, 5000);
            });
        }, 1000);
    </script>

    <style>
        .notification-icon { display: inline-flex; align-items: center; justify-content: center; width: 35px; height: 35px; border-radius: 50%; color: white; margin-right: 8px; }
        .notification-icon i { font-size: 14px; }
        .notification-type-label { font-size: 12px; font-weight: 500; color: #6c757d; }
        .notification-content { padding: 2px 0; }
        .notification-content strong { display: block; font-size: 14px; color: #1a2332; }
        .notification-desc { font-size: 13px; color: #6c757d; margin-top: 2px; }
        .notification-user { font-size: 13px; color: #495057; }
        .notification-user small { font-size: 11px; color: #6c757d; }
        .empty-state { text-align: center; padding: 60px 20px; }
        .empty-state i { font-size: 60px; color: #28a745; display: block; margin-bottom: 15px; }
        .empty-state h3 { font-size: 22px; color: #1a2332; margin-bottom: 8px; }
        .empty-state p { color: #6c757d; font-size: 16px; }
        .btn-sm.btn-success { background: #28a745; color: white; border: none; padding: 5px 10px; border-radius: 4px; cursor: pointer; transition: all 0.3s ease; }
        .btn-sm.btn-success:hover { background: #218838; }
    </style>
</body>
</html>
