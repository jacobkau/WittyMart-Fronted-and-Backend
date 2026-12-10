<?php
require_once 'includes/config.php';
require_once 'includes/invoice_pdf.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: home.php');
    exit();
}

$user_id = $_SESSION['user_id'];

if (isset($_GET['invoice'])) {
    $invoice_id = trim($_GET['invoice']);
    $order = null;

    try {
        $order = $db->selectCollection('orders')->findOne([
            '_id'     => new MongoDB\BSON\ObjectId($invoice_id),
            'user_id' => $user_id,
        ]);
    } catch (Exception $e) {
        error_log('Invoice lookup: ' . $e->getMessage());
    }

    if ($order) {
        $items = [];
        $cursor = $db->selectCollection('order_items')->find(['order_id' => (string)$order['_id']]);
        foreach ($cursor as $it) { $items[] = (array)$it; }

        $pdf = generateInvoicePDF($order, $items, getCurrentUser());

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="invoice-' . ($order['order_number'] ?? 'order') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit();
    }

    header('Location: orders.php');
    exit();
}

$orders = [];
try {
    $cursor = $db->selectCollection('orders')->find(
        ['user_id' => $user_id],
        ['sort' => ['created_at' => -1]]
    );

    $itemsColl = $db->selectCollection('order_items');
    foreach ($cursor as $o) {
        $orderArr = (array)$o;
        $orderArr['id'] = (string)$o['_id'];
        $orderArr['item_count'] = $itemsColl->countDocuments(['order_id' => (string)$o['_id']]);
        $orders[] = $orderArr;
    }
} catch (Exception $e) {
    error_log('Orders load: ' . $e->getMessage());
}

function formatOrderDate($ts) {
    if ($ts instanceof MongoDB\BSON\UTCDateTime) return $ts->toDateTime()->format('M d, Y · H:i');
    if ($ts) return date('M d, Y · H:i', strtotime((string)$ts));
    return '';
}

$page_title = 'My Orders';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Orders - WittyMart</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .orders-wrap { max-width:1000px; margin:30px auto; padding:0 20px; }
        .orders-wrap h1 { color:#05573c; margin-bottom:20px; }
        .order-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.08); padding:20px; margin-bottom:16px; display:flex; flex-wrap:wrap; gap:16px; align-items:center; }
        .order-card .info { flex:1; min-width:240px; }
        .order-card .num { font-weight:700; font-size:16px; color:#222; }
        .order-card .meta { color:#888; font-size:13px; margin-top:4px; }
        .order-card .total { font-size:18px; font-weight:700; color:#05573c; }
        .status-pill { display:inline-block; padding:4px 12px; border-radius:12px; font-size:12px; font-weight:700; text-transform:uppercase; }
        .st-pending { background:#fff3cd; color:#856404; }
        .st-processing { background:#cce5ff; color:#004085; }
        .st-shipped { background:#d1ecf1; color:#0c5460; }
        .st-delivered { background:#d4edda; color:#155724; }
        .st-cancelled { background:#f8d7da; color:#721c24; }
        .status-badge { padding:4px 12px; border-radius:12px; font-size:11px; font-weight:700; text-transform:uppercase; }
        .pay-awaiting { background:#fff3cd; color:#856404; }
        .pay-paid { background:#d4edda; color:#155724; }
        .pay-pending { background:#f8d7da; color:#721c24; }
        .order-actions { display:flex; gap:8px; flex-wrap:wrap; }
        .order-actions a { padding:8px 16px; border-radius:6px; text-decoration:none; font-weight:600; font-size:13px; }
        .btn-track { background:#05573c; color:#fff; }
        .btn-invoice { background:#f0f0f0; color:#333; }
        .btn-invoice:hover { background:#e0e0e0; }
        .empty-orders { text-align:center; padding:80px 20px; }
        .empty-orders i { font-size:64px; color:#ddd; margin-bottom:16px; display:block; }
        .empty-orders h3 { color:#555; margin:0 0 8px; }
        .empty-orders a { display:inline-block; margin-top:16px; padding:12px 28px; background:#05573c; color:#fff; border-radius:6px; text-decoration:none; font-weight:600; }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <main>
        <div class="orders-wrap">
            <h1><i class="fas fa-box"></i> My Orders</h1>

            <?php if (empty($orders)): ?>
                <div class="empty-orders">
                    <i class="fas fa-box-open"></i>
                    <h3>No orders yet</h3>
                    <p style="color:#888;">Start shopping to see your orders here.</p>
                    <a href="shop.php"><i class="fas fa-store"></i> Start Shopping</a>
                </div>
            <?php else: ?>
                <?php foreach ($orders as $o): ?>
                    <div class="order-card">
                        <div class="info">
                            <div class="num">#<?php echo htmlspecialchars($o['order_number'] ?? ''); ?></div>
                            <div class="meta">
                                Placed <?php echo formatOrderDate($o['created_at'] ?? null); ?>
                                · <?php echo (int)($o['item_count'] ?? 0); ?> item<?php echo ($o['item_count'] ?? 0) == 1 ? '' : 's'; ?>
                            </div>
                            <div style="margin-top:10px; display:flex; gap:8px; flex-wrap:wrap;">
                                <span class="status-pill st-<?php echo htmlspecialchars($o['status'] ?? 'pending'); ?>">
                                    <?php echo htmlspecialchars($o['status'] ?? 'pending'); ?>
                                </span>
                                <?php if (!empty($o['payment_status'])): ?>
                                    <span class="status-badge pay-<?php echo $o['payment_status'] === 'paid' ? 'paid' : ($o['payment_status'] === 'awaiting_payment' ? 'awaiting' : 'pending'); ?>">
                                        <?php echo str_replace('_', ' ', htmlspecialchars($o['payment_status'])); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="total">Ksh <?php echo number_format((float)($o['total'] ?? 0), 0); ?></div>
                        <div class="order-actions">
                            <a href="track_order.php?order=<?php echo urlencode($o['order_number'] ?? ''); ?>" class="btn-track">
                                <i class="fas fa-map-marker-alt"></i> Track
                            </a>
                            <a href="orders.php?invoice=<?php echo urlencode($o['id']); ?>" class="btn-invoice">
                                <i class="fas fa-file-pdf"></i> Invoice
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </main>

    <?php include "footer.php"; ?>
</body>
</html>
