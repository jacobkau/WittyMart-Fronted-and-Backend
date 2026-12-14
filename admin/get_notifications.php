<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin(); 

header('Content-Type: application/json');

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

echo json_encode(getNotificationCounts($db));
