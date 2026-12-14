<?php
require_once __DIR__ . '/../includes/config.php';

function getNotificationCounts($db) {
    $notifications = [];
    $total = 0;

    try {
        $count = $db->selectCollection('orders')->countDocuments(['status' => 'pending']);
        $notifications['orders'] = ['count' => $count, 'icon' => 'fa-truck', 'color' => 'primary', 'label' => 'Pending Orders', 'link' => 'orders.php?status=pending', 'description' => 'Orders awaiting delivery'];
        $total += $count;

        $count = $db->selectCollection('contact_us')->countDocuments(['status' => 'unread']);
        $notifications['contact'] = ['count' => $count, 'icon' => 'fa-envelope', 'color' => 'info', 'label' => 'Contact Messages', 'link' => 'contact_messages.php?status=unread', 'description' => 'Unread contact form submissions'];
        $total += $count;

        $count = $db->selectCollection('newsletter_subscribers')->countDocuments(['status' => 'pending']);
        $notifications['newsletter'] = ['count' => $count, 'icon' => 'fa-newspaper', 'color' => 'success', 'label' => 'Newsletter Subscribers', 'link' => 'newsletter.php?status=pending', 'description' => 'Pending subscription confirmations'];
        $total += $count;

        $count = $db->selectCollection('agent_chat_requests')->countDocuments(['status' => 'pending']);
        $notifications['agents'] = ['count' => $count, 'icon' => 'fa-headset', 'color' => 'warning', 'label' => 'Agent Requests', 'link' => 'agent_requests.php?status=pending', 'description' => 'Chat requests from customers'];
        $total += $count;

        $since = new MongoDB\BSON\UTCDateTime((time() - 86400) * 1000);
        $count = $db->selectCollection('activity_logs')->countDocuments([
            'action'     => 'failed_login',
            'created_at' => ['$gt' => $since],
            'user_name'  => 'admin',
        ]);
        $notifications['login_attempts'] = ['count' => $count, 'icon' => 'fa-shield-alt', 'color' => 'danger', 'label' => 'Failed Logins', 'link' => 'activity_logs.php?action=failed_login', 'description' => 'Suspicious admin login attempts'];
        $total += $count;
    } catch (Exception $e) {
        error_log('Notification error: ' . $e->getMessage());
    }

    return ['total' => $total, 'items' => $notifications];
}

$notifData  = getNotificationCounts($db);
$user_name  = $_SESSION['user_name'] ?? 'Administrator';
$user_role  = $_SESSION['user_role'] ?? 'admin';
$user_avatar = $_SESSION['user_avatar'] ?? 'default.jpg';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
<div class="nh-admin-header">
    <div class="nh-header-left">
        <h1 class="nh-page-title">
            <i class="fas fa-tachometer-alt nh-title-icon"></i>
            <?= htmlspecialchars($page_title ?? 'Dashboard') ?>
        </h1>
    </div>

    <div class="nh-header-right">
        <div class="nh-notif-dropdown">
            <button class="nh-notif-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fas fa-bell nh-notif-icon"></i>
                <span class="nh-notif-badge" id="global-notif-badge" style="<?= $notifData['total'] > 0 ? '' : 'display:none;' ?>">
                    <?= $notifData['total'] ?>
                </span>
            </button>

            <ul class="dropdown-menu nh-notif-menu dropdown-menu-end" id="global-notif-menu">
                <li class="nh-notif-header">
                    <span class="nh-notif-title"><i class="fas fa-bell"></i> Notifications</span>
                    <a href="notifications.php" class="nh-notif-view-all">
                        View All <i class="fas fa-arrow-right"></i>
                    </a>
                </li>

                <li><hr class="dropdown-divider"></li>

                <?php
                $hasNotifications = false;
                foreach ($notifData['items'] as $key => $item):
                    if ($item['count'] > 0):
                        $hasNotifications = true;
                ?>
                    <li>
                        <a class="dropdown-item nh-notif-item" href="<?= $item['link'] ?>">
                            <div class="nh-notif-icon-wrapper bg-<?= $item['color'] ?>">
                                <i class="fas <?= $item['icon'] ?>"></i>
                            </div>
                            <div class="nh-notif-content">
                                <span class="nh-notif-label"><?= $item['label'] ?></span>
                                <span class="nh-notif-desc"><?= $item['description'] ?></span>
                                <span class="nh-notif-count">
                                    <span class="badge bg-<?= $item['color'] ?>"><?= $item['count'] ?> new</span>
                                </span>
                            </div>
                            <span class="nh-notif-arrow"><i class="fas fa-chevron-right"></i></span>
                        </a>
                    </li>
                <?php
                    endif;
                endforeach;
                ?>

                <?php if (!$hasNotifications): ?>
                    <li class="nh-notif-empty">
                        <i class="fas fa-check-circle"></i>
                        <span>All caught up!</span>
                        <small>No new notifications</small>
                    </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="nh-user-dropdown">
            <a href="#" class="nh-user-profile" data-bs-toggle="dropdown" aria-expanded="false">
                <div class="nh-user-avatar">
                    <img src="images/<?= htmlspecialchars($user_avatar) ?>" alt="Profile" onerror="this.src='images/default.jpg'">
                    <span class="nh-user-status online"></span>
                </div>
                <div class="nh-user-info">
                    <span class="nh-user-name"><?= htmlspecialchars($user_name) ?></span>
                    <span class="nh-user-role">
                        <i class="fas fa-user-shield"></i> <?= ucfirst(htmlspecialchars($user_role)) ?>
                    </span>
                </div>
                <i class="fas fa-chevron-down nh-user-chevron"></i>
            </a>

            <ul class="dropdown-menu nh-user-menu dropdown-menu-end">
                <li><a class="dropdown-item" href="profile.php"><i class="fas fa-user"></i> My Profile</a></li>
                <li><a class="dropdown-item" href="slider.php"><i class="fa-solid fa-sliders"></i> Slider</a></li>
                <li><a class="dropdown-item" href="settings.php"><i class="fas fa-cog"></i> Settings</a></li>
                <li>
                    <a class="dropdown-item" href="notifications.php">
                        <i class="fas fa-bell"></i> Notifications
                        <?php if ($notifData['total'] > 0): ?>
                            <span class="badge bg-danger ms-2" id="user-menu-notif-badge"><?= $notifData['total'] ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item text-danger" href="logout.php"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
            </ul>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    setInterval(function() {
        fetch('get_notifications.php')
            .then(response => response.json())
            .then(data => {
                const badge = document.getElementById('global-notif-badge');
                const userMenuBadge = document.getElementById('user-menu-notif-badge');
                const menu = document.getElementById('global-notif-menu');

                if (data.total > 0) {
                    badge.textContent = data.total;
                    badge.style.display = 'inline-block';
                } else {
                    badge.style.display = 'none';
                }

                let menuHtml = `
                    <li class="nh-notif-header">
                        <span class="nh-notif-title"><i class="fas fa-bell"></i> Notifications</span>
                        <a href="notifications.php" class="nh-notif-view-all">View All <i class="fas fa-arrow-right"></i></a>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                `;

                let hasItems = false;
                for (const key in data.items) {
                    const item = data.items[key];
                    if (item.count > 0) {
                        hasItems = true;
                        menuHtml += `
                            <li>
                                <a class="dropdown-item nh-notif-item" href="${item.link}">
                                    <div class="nh-notif-icon-wrapper bg-${item.color}">
                                        <i class="fas ${item.icon}"></i>
                                    </div>
                                    <div class="nh-notif-content">
                                        <span class="nh-notif-label">${item.label}</span>
                                        <span class="nh-notif-desc">${item.description}</span>
                                        <span class="nh-notif-count">
                                            <span class="badge bg-${item.color}">${item.count} new</span>
                                        </span>
                                    </div>
                                    <span class="nh-notif-arrow"><i class="fas fa-chevron-right"></i></span>
                                </a>
                            </li>
                        `;
                    }
                }

                if (!hasItems) {
                    menuHtml += `
                        <li class="nh-notif-empty">
                            <i class="fas fa-check-circle"></i>
                            <span>All caught up!</span>
                            <small>No new notifications</small>
                        </li>
                    `;
                }

                if (menu.innerHTML !== menuHtml) {
                    menu.innerHTML = menuHtml;
                }

                if (userMenuBadge) {
                    if (data.total > 0) {
                        userMenuBadge.textContent = data.total;
                    } else {
                        userMenuBadge.remove();
                    }
                }
            })
            .catch(error => console.error('Error fetching notifications:', error));
    }, 5000); 
});
</script>
