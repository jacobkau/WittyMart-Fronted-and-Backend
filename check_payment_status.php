<?php
require_once 'includes/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'unknown', 'error' => 'Not logged in']);
    exit();
}

$order_id = $_GET['order_id'] ?? '';

if (!$order_id) {
    echo json_encode(['status' => 'unknown', 'error' => 'Invalid order']);
    exit();
}

try {
    $order = $db->selectCollection('orders')->findOne([
        '_id'     => new MongoDB\BSON\ObjectId($order_id),
        'user_id' => $_SESSION['user_id'],
    ]);

    if (!$order) {
        echo json_encode(['status' => 'unknown', 'error' => 'Order not found']);
        exit();
    }

    $ps = $order['payment_status'] ?? 'pending';

    if ($ps === 'paid') {
        echo json_encode(['status' => 'paid', 'receipt' => $order['payment_reference'] ?? null]);
    } elseif ($ps === 'failed') {
        echo json_encode(['status' => 'failed']);
    } else {
        echo json_encode(['status' => 'pending']);
    }
} catch (Exception $e) {
    error_log('Payment poll error: ' . $e->getMessage());
    echo json_encode(['status' => 'unknown', 'error' => 'Database error']);
}
