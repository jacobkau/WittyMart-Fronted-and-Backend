<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

function env_get($key, $default = '') {
    $v = getenv($key);
    if ($v !== false && $v !== '') return $v;
    if (!empty($_ENV[$key]))    return $_ENV[$key];
    if (!empty($_SERVER[$key])) return $_SERVER[$key];
    return $default;
}

$message     = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'], $_POST['id']) && $_POST['action'] === 'update_status') {
        $id     = trim($_POST['id']);
        $status = sanitize($_POST['status'] ?? '');

        if ($status !== '' && $id !== '') {
            try {
                $orderBefore = $db->selectCollection('orders')->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
                $oldStatus   = $orderBefore['status'] ?? '';

                $res = $db->selectCollection('orders')->updateOne(
                    ['_id' => new MongoDB\BSON\ObjectId($id)],
                    ['$set' => ['status' => $status, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
                );
                if ($res->getMatchedCount() > 0) {
                    logActivity('update_order', 'Updated order #' . $id . ' status to: ' . $status, $_SESSION['user_id'], $_SESSION['user_name']);
                    $message     = 'Order status updated successfully!';
                    $messageType = 'success';

                    // ---- Notify customer + admin when status actually changed ----
                    if ($orderBefore && $oldStatus !== $status) {
                        try {
                            require_once __DIR__ . '/../includes/emailjs.php';

                            $orderNumber = $orderBefore['order_number'] ?? ('#' . substr($id, -6));

                            // Resolve customer email
                            $customerEmail = '';
                            $customerName  = $orderBefore['delivery_recipient'] ?? 'Customer';
                            if (!empty($orderBefore['user_id'])) {
                                try {
                                    $u = $db->selectCollection('users')->findOne(
                                        ['_id' => new MongoDB\BSON\ObjectId($orderBefore['user_id'])],
                                        ['projection' => ['name' => 1, 'email' => 1]]
                                    );
                                    if ($u) {
                                        $customerEmail = $u['email'] ?? '';
                                        $customerName  = $u['name'] ?? $customerName;
                                    }
                                } catch (Exception $e) {}
                            }
                            if ($customerEmail === '' && !empty($orderBefore['customer_email'])) {
                                $customerEmail = $orderBefore['customer_email'];
                            }
                            if ($customerEmail === '' && !empty($orderBefore['email'])) {
                                $customerEmail = $orderBefore['email'];
                            }

                            $adminEmail = env_get('ADMIN_EMAIL', 'wittyhighbrowtechnologies@gmail.com');
                            $statusLabel = ucwords(str_replace('_', ' ', $status));

                            $plain = [];
                            $plain[] = "Hi " . $customerName . ",";
                            $plain[] = "";
                            $plain[] = "Your WittyMart order #" . $orderNumber . " has been updated.";
                            $plain[] = "";
                            $plain[] = "New Status : " . $statusLabel;
                            $plain[] = "Previous   : " . ucwords(str_replace('_', ' ', $oldStatus ?: 'pending'));
                            $plain[] = "";
                            $plain[] = "You can track your order here:";
                            $plain[] = "https://wittymart.onrender.com/track_order.php?order=" . urlencode($orderNumber);
                            $plain[] = "";
                            $plain[] = "Thank you for shopping with WittyMart!";
                            $plain[] = "Witty Highbrow Technologies";
                            $plainText = implode("\n", $plain);

                            $mailer = new EmailJsMailer();

                            // Customer notification
                            if ($customerEmail !== '') {
                                $mailer->send([
                                    'to_email'  => $customerEmail,
                                    'from_name' => 'WittyMart',
                                    'subject'   => 'Order #' . $orderNumber . ' update: ' . $statusLabel,
                                    'message'   => $plainText,
                                    'to_name'   => $customerName,
                                    'email'     => $customerEmail,
                                    'name'      => $customerName,
                                    'body'      => $plainText,
                                ]);
                            }

                            // Admin notification
                            if ($adminEmail !== '') {
                                $adminText = "[ADMIN NOTICE] Order #{$orderNumber} status changed from '{$oldStatus}' to '{$status}' by {$_SESSION['user_name']}.\n\nCustomer: {$customerName} ({$customerEmail})\nOrder ID: {$id}\n\nView orders: https://wittymart.onrender.com/admin/orders.php?view=" . urlencode($id);

                                $mailer->send([
                                    'to_email'  => $adminEmail,
                                    'from_name' => 'WittyMart Admin',
                                    'subject'   => '[WittyMart Admin] Order #' . $orderNumber . ' → ' . $statusLabel,
                                    'message'   => $adminText,
                                    'to_name'   => 'WittyMart Admin',
                                    'email'     => $adminEmail,
                                    'name'      => 'WittyMart Admin',
                                    'body'      => $adminText,
                                ]);
                            }
                        } catch (Throwable $e) {
                            error_log('Status update email error: ' . $e->getMessage());
                        }
                    }
                } else {
                    $message     = 'Failed to update order status.';
                    $messageType = 'error';
                }
            } catch (Exception $e) {
                error_log('Update order status error: ' . $e->getMessage());
                $message     = 'Database error: ' . $e->getMessage();
                $messageType = 'error';
            }
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $id = trim($_POST['id'] ?? '');
        if ($id !== '') {
            try {
                $oid = new MongoDB\BSON\ObjectId($id);

                $db->selectCollection('order_items')->deleteMany(['order_id' => (string)$id]);
                $res = $db->selectCollection('orders')->deleteOne(['_id' => $oid]);

                if ($res->getDeletedCount() > 0) {
                    logActivity('delete_order', 'Deleted order #' . $id, $_SESSION['user_id'], $_SESSION['user_name']);
                    $message     = 'Order deleted successfully!';
                    $messageType = 'success';
                } else {
                    $message     = 'Failed to delete order.';
                    $messageType = 'error';
                }
            } catch (Exception $e) {
                error_log('Delete order error: ' . $e->getMessage());
                $message     = 'Database error: ' . $e->getMessage();
                $messageType = 'error';
            }
        }
    }
}

function formatOrderDate($ts) {
    if ($ts instanceof MongoDB\BSON\UTCDateTime) return $ts->toDateTime()->format('M d, Y H:i');
    if ($ts) { $t = strtotime((string)$ts); return $t ? date('M d, Y H:i', $t) : '—'; }
    return '—';
}

$orders = [];
try {
    $usersColl  = $db->selectCollection('users');
    $userCache  = [];
    $cursor = $db->selectCollection('orders')->find([], ['sort' => ['created_at' => -1]]);

    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];

        if (isset($arr['total']) && $arr['total'] instanceof MongoDB\BSON\Decimal128) {
            $arr['total'] = (float)$arr['total']->__toString();
        } else {
            $arr['total'] = (float)($arr['total'] ?? 0);
        }

        $uid = (string)($arr['user_id'] ?? '');
        if ($uid !== '' && !array_key_exists($uid, $userCache)) {
            try {
                $u = $usersColl->findOne(['_id' => new MongoDB\BSON\ObjectId($uid)], ['projection' => ['name' => 1]]);
                $userCache[$uid] = $u['name'] ?? 'Guest';
            } catch (Exception $e) {
                $userCache[$uid] = 'Guest';
            }
        }
        $arr['customer_name'] = $userCache[$uid] ?? 'Guest';
        $orders[] = $arr;
    }
} catch (Exception $e) {
    error_log('Get orders error: ' . $e->getMessage());
}

$page_title = 'Orders';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders - WittyMart Admin</title>
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .table-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; padding: 10px 0; margin-bottom: 15px; }
        .search-box { display: flex; align-items: center; gap: 8px; background: #f8f9fa; padding: 5px 12px; border-radius: 6px; border: 1px solid #dee2e6; }
        .search-box input { border: none; background: transparent; padding: 6px 0; outline: none; width: 200px; }
        .filter-box select { padding: 6px 12px; border-radius: 6px; border: 1px solid #dee2e6; background: #f8f9fa; }
        .status-select { padding: 4px 8px; border-radius: 4px; border: 1px solid #dee2e6; background: #fff; cursor: pointer; }
        .badge { padding: 3px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .badge-warning { background: #ffc107; color: #333; }
        .badge-info { background: #17a2b8; color: #fff; }
        .badge-primary { background: #007bff; color: #fff; }
        .badge-success { background: #28a745; color: #fff; }
        .badge-danger { background: #dc3545; color: #fff; }
        .badge-secondary { background: #6c757d; color: #fff; }
        .btn-sm { padding: 5px 10px; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; }
        .btn-edit { background: #28a745; color: #fff; }
        .btn-delete { background: #dc3545; color: #fff; }
        .btn-edit:hover, .btn-delete:hover { opacity: 0.8; }
        .order-details { padding: 10px 0; }
        .order-details p { margin: 5px 0; }
        .order-details hr { margin: 15px 0; border: none; border-top: 1px solid #dee2e6; }
        .item-thumb { width: 44px; height: 44px; object-fit: cover; border-radius: 6px; background: #f5f5f5; border: 1px solid #eee; display: block; }
        .mpesa-code { display: inline-flex; align-items: center; gap: 5px; background: #e8f5e9; color: #1b5e20; border: 1px solid #a5d6a7; padding: 3px 10px; border-radius: 6px; font-family: 'Courier New', monospace; font-size: 12px; font-weight: 700; letter-spacing: 0.5px; cursor: pointer; transition: all 0.2s; }
        .mpesa-code:hover { background: #c8e6c9; }
        .mpesa-code i { font-size: 10px; opacity: 0.7; }
        .payment-pill { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px; }
        .payment-pill.mpesa { background: #d1f2eb; color: #0e6251; }
        .payment-pill.paybill { background: #d6eaf8; color: #1a5276; }
        .payment-pill.cash { background: #fef9e7; color: #7d6608; }
        .payment-pill.pay_on_delivery { background: #fef9e7; color: #7d6608; }
        .payment-pill.card { background: #ebdef0; color: #4a235a; }
        .payment-status-pill { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; text-transform: uppercase; margin-left: 4px; }
        .payment-status-pill.paid { background: #d4edda; color: #155724; }
        .payment-status-pill.awaiting { background: #fff3cd; color: #856404; }
        .payment-status-pill.pending { background: #f8d7da; color: #721c24; }
        .payment-status-pill.failed { background: #f8d7da; color: #721c24; }
        .copy-toast { position: fixed; bottom: 30px; left: 50%; transform: translateX(-50%) translateY(100px); background: #333; color: #fff; padding: 10px 20px; border-radius: 6px; font-size: 13px; opacity: 0; transition: all 0.3s ease; z-index: 10000; }
        .copy-toast.show { transform: translateX(-50%) translateY(0); opacity: 1; }
        .alert { padding: 12px 20px; border-radius: 4px; margin-bottom: 15px; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .text-muted { color: #6c757d; }
        .text-danger { color: #dc3545; }
        .text-center { text-align: center; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow: auto; }
        .modal-content { background-color: #fff; margin: 5% auto; padding: 30px; border-radius: 8px; max-width: 600px; width: 90%; max-height: 80vh; overflow-y: auto; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 10px; border-bottom: 1px solid #dee2e6; }
        .modal-header h2 { margin: 0; }
        .close { font-size: 28px; font-weight: 700; cursor: pointer; color: #aaa; }
        .close:hover { color: #333; }
        .admin-wrapper { display: flex; }
        .admin-main { flex: 1; padding: 20px; }
        .admin-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .admin-card { background: #fff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); overflow: hidden; }
        .card-body { padding: 20px; overflow-x: auto; }
        .admin-table { width: 100%; border-collapse: collapse; }
        .admin-table th { background: #f8f9fa; padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6; font-weight: 600; }
        .admin-table td { padding: 10px; border-bottom: 1px solid #dee2e6; vertical-align: middle; }
        .admin-table tr:hover { background: #f8f9fa; }
        @media (max-width: 768px) {
            .table-toolbar { flex-direction: column; align-items: stretch; }
            .search-box input { width: 100%; }
            .admin-table { font-size: 13px; }
            .admin-table th, .admin-table td { padding: 6px 8px; }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header">
                <span class="badge badge-info">Total: <?php echo count($orders); ?> orders</span>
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
                            <input type="text" id="searchOrders" placeholder="Search by order #, customer, or M-Pesa code..." onkeyup="filterTable('searchOrders', 'ordersTable')">
                        </div>
                        <div class="filter-box">
                            <select id="statusFilter" onchange="filterOrders()">
                                <option value="">All Status</option>
                                <option value="pending">Pending</option>
                                <option value="processing">Processing</option>
                                <option value="shipped">Shipped</option>
                                <option value="delivered">Delivered</option>
                                <option value="cancelled">Cancelled</option>
                            </select>
                        </div>
                    </div>

                    <?php if (count($orders) > 0): ?>
                        <table class="admin-table" id="ordersTable">
                            <thead>
                                <tr>
                                    <th>Order #</th>
                                    <th>Customer</th>
                                    <th>Total</th>
                                    <th>Status</th>
                                    <th>Payment</th>
                                    <th>M-Pesa Code</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($orders as $order): ?>
                                    <?php
                                    $payMethod = $order['payment_method'] ?? '';
                                    $payStatus = $order['payment_status'] ?? '';
                                    $receipt   = $order['payment_reference'] ?? '';
                                    $isMpesaOrder = in_array($payMethod, ['mpesa', 'paybill'], true);
                                    $hasReceipt   = $isMpesaOrder && $payStatus === 'paid' && !empty($receipt);

                                    $orderNum = $order['order_number'] ?? ('#' . substr($order['id'], -6));
                                    $oid = htmlspecialchars($order['id'], ENT_QUOTES);
                                    ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($orderNum); ?></strong></td>
                                        <td><?php echo htmlspecialchars($order['customer_name'] ?? 'Guest'); ?></td>
                                        <td><?php echo formatPrice($order['total']); ?></td>
                                        <td>
                                            <form method="POST" style="display:inline;">
                                                <input type="hidden" name="action" value="update_status">
                                                <input type="hidden" name="id" value="<?php echo $oid; ?>">
                                                <select name="status" onchange="this.form.submit()" class="status-select">
                                                    <?php foreach (['pending','processing','shipped','delivered','cancelled'] as $status): ?>
                                                        <option value="<?php echo $status; ?>" <?php echo ($order['status'] ?? '') === $status ? 'selected' : ''; ?>>
                                                            <?php echo ucfirst($status); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </form>
                                        </td>
                                        <td>
                                            <span class="payment-pill <?php echo htmlspecialchars($payMethod); ?>">
                                                <?php echo htmlspecialchars(str_replace('_', ' ', $payMethod ?: 'N/A')); ?>
                                            </span>
                                            <?php if ($payStatus): ?>
                                                <span class="payment-status-pill <?php echo $payStatus === 'paid' ? 'paid' : ($payStatus === 'awaiting_payment' ? 'awaiting' : 'pending'); ?>">
                                                    <?php echo htmlspecialchars(str_replace('_', ' ', $payStatus)); ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($hasReceipt): ?>
                                                <span class="mpesa-code" onclick="copyToClipboard('<?php echo htmlspecialchars(addslashes($receipt)); ?>')" title="Click to copy">
                                                    <i class="fas fa-copy"></i>
                                                    <?php echo htmlspecialchars($receipt); ?>
                                                </span>
                                            <?php elseif ($isMpesaOrder && $payStatus === 'awaiting_payment'): ?>
                                                <span class="text-muted" style="font-size: 12px;">
                                                    <i class="fas fa-clock"></i> Awaiting payment
                                                </span>
                                            <?php elseif ($isMpesaOrder && $payStatus === 'failed'): ?>
                                                <span class="text-danger" style="font-size: 12px;">
                                                    <i class="fas fa-times-circle"></i> Failed
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo formatOrderDate($order['created_at'] ?? null); ?></td>
                                        <td>
                                            <button class="btn-sm btn-edit" onclick="viewOrder('<?php echo $oid; ?>')">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                            <form method="POST" style="display:inline;">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $oid; ?>">
                                                <button type="submit" class="btn-sm btn-delete" onclick="return confirm('Are you sure you want to delete this order?')">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="text-muted text-center" style="padding: 40px 0;">
                            <i class="fas fa-inbox" style="font-size: 48px; display: block; margin-bottom: 10px; opacity: 0.5;"></i>
                            No orders found
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <div id="copyToast" class="copy-toast">Copied to clipboard!</div>

    <div id="viewOrderModal" class="modal">
        <div class="modal-content" style="max-width: 650px;">
            <div class="modal-header">
                <h2><i class="fas fa-eye"></i> Order Details</h2>
                <span class="close" onclick="closeModal('viewOrderModal')">&times;</span>
            </div>
            <div id="orderDetails">
                <p class="text-muted">Loading order details...</p>
            </div>
        </div>
    </div>

    <script>
        function openModal(id) {
            document.getElementById(id).style.display = 'block';
            document.body.style.overflow = 'hidden';
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = 'none';
                document.body.style.overflow = 'auto';
            }
        };

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal').forEach(modal => {
                    modal.style.display = 'none';
                });
                document.body.style.overflow = 'auto';
            }
        });

        function copyToClipboard(text) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    showCopyToast('M-Pesa code copied: ' + text);
                }).catch(() => {
                    fallbackCopy(text);
                });
            } else {
                fallbackCopy(text);
            }
        }

        function fallbackCopy(text) {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
                showCopyToast('M-Pesa code copied: ' + text);
            } catch (e) {
                showCopyToast('Copy failed. Code: ' + text);
            }
            document.body.removeChild(ta);
        }

        function showCopyToast(message) {
            const toast = document.getElementById('copyToast');
            toast.textContent = message;
            toast.classList.add('show');
            clearTimeout(toast._timer);
            toast._timer = setTimeout(() => {
                toast.classList.remove('show');
            }, 2000);
        }

        function viewOrder(id) {
            openModal('viewOrderModal');
            document.getElementById('orderDetails').innerHTML = '<p class="text-muted"><i class="fas fa-spinner fa-spin"></i> Loading order details...</p>';

            fetch('includes/ajax.php?action=get_order&id=' + encodeURIComponent(id))
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const order = data.order;
                        const items = data.items || [];
                        const payMethod = order.payment_method || '';
                        const payStatus = order.payment_status || '';
                        const receipt   = order.payment_reference || '';
                        const isMpesa   = ['mpesa', 'paybill'].includes(payMethod);
                        const hasReceipt = isMpesa && payStatus === 'paid' && receipt;

                        let html = `
                            <div class="order-details">
                                <p><strong>Order #:</strong> ${escapeHtml(order.order_number || String(order.id).slice(-6))}</p>
                                <p><strong>Customer:</strong> ${escapeHtml(order.customer_name || 'Guest')}</p>
                                <p><strong>Total:</strong> ${formatPrice(order.total)}</p>
                                <p><strong>Status:</strong> <span class="badge ${getStatusBadge(order.status)}">${escapeHtml(order.status || '')}</span></p>
                                <p><strong>Date:</strong> ${escapeHtml(String(order.created_at || ''))}</p>
                                <p><strong>Payment Method:</strong>
                                    <span class="payment-pill ${escapeHtml(payMethod)}">${escapeHtml((payMethod || 'N/A').replace('_', ' '))}</span>
                                    ${payStatus ? `<span class="payment-status-pill ${payStatus === 'paid' ? 'paid' : (payStatus === 'awaiting_payment' ? 'awaiting' : 'pending')}">${escapeHtml(payStatus.replace('_', ' '))}</span>` : ''}
                                </p>
                        `;

                        if (hasReceipt) {
                            html += `
                                <p><strong>M-Pesa Receipt:</strong>
                                    <span class="mpesa-code" onclick="copyToClipboard('${receipt.replace(/'/g, "\\'")}')" title="Click to copy">
                                        <i class="fas fa-copy"></i>
                                        ${escapeHtml(receipt)}
                                    </span>
                                </p>
                            `;
                        } else if (isMpesa && payStatus === 'awaiting_payment') {
                            html += `<p><strong>M-Pesa Receipt:</strong> <span class="text-muted">Awaiting payment confirmation</span></p>`;
                        } else if (isMpesa && payStatus === 'failed') {
                            html += `<p><strong>M-Pesa Receipt:</strong> <span class="text-danger">Payment failed</span></p>`;
                        }

                        if (order.mpesa_phone) {
                            html += `<p><strong>M-Pesa Phone:</strong> ${escapeHtml(order.mpesa_phone)}</p>`;
                        }

                        html += `
                                <p><strong>Shipping Address:</strong> ${escapeHtml(order.shipping_address || 'N/A')}</p>
                                <hr>
                                <h3>Order Items</h3>
                                <table class="admin-table">
                                    <thead>
                                        <tr>
                                            <th>Image</th>
                                            <th>Product</th>
                                            <th>Quantity</th>
                                            <th>Price</th>
                                            <th>Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                        `;
                        if (items.length > 0) {
                            items.forEach(item => {
                                const imgSrc = item.display_image
                                    || item.image_url
                                    || (item.image ? '../uploads/products/' + item.image : '../uploads/products/no-image.png');

                                html += `
                                    <tr>
                                        <td>
                                            <img src="${escapeHtml(imgSrc)}"
                                                 alt="${escapeHtml(item.product_name || '')}"
                                                 class="item-thumb"
                                                 onerror="this.onerror=null;this.src='../uploads/products/no-image.png';">
                                        </td>
                                        <td>${escapeHtml(item.product_name || '')}</td>
                                        <td>${item.quantity}</td>
                                        <td>${formatPrice(item.price)}</td>
                                        <td>${formatPrice(item.total != null ? item.total : (item.quantity * item.price))}</td>
                                    </tr>
                                `;
                            });
                        } else {
                            html += `<tr><td colspan="5" style="text-align:center; color:#888; padding:15px;"><i class="fas fa-box-open"></i> No items found</td></tr>`;
                        }
                        html += `
                                    </tbody>
                                </table>
                                <div style="text-align: right; margin-top: 15px; font-size: 18px; font-weight: 700; color: #05573c;">
                                    Grand Total: ${formatPrice(order.total)}
                                </div>
                            </div>
                        `;
                        document.getElementById('orderDetails').innerHTML = html;
                    } else {
                        document.getElementById('orderDetails').innerHTML = '<p class="text-danger">Failed to load order details: ' + escapeHtml(data.message || 'Unknown error') + '</p>';
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('orderDetails').innerHTML = '<p class="text-danger">Error loading order details. Please try again.</p>';
                });
        }

        function filterOrders() {
            const filter = document.getElementById('statusFilter').value;
            const rows = document.querySelectorAll('#ordersTable tbody tr');
            rows.forEach(row => {
                if (row.cells.length > 0) {
                    const statusCell = row.cells[3];
                    if (statusCell) {
                        const statusSelect = statusCell.querySelector('select');
                        if (statusSelect) {
                            const status = statusSelect.value.toLowerCase();
                            row.style.display = !filter || status === filter ? '' : 'none';
                        }
                    }
                }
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

        function formatPrice(price) {
            return 'Ksh ' + parseFloat(price || 0).toFixed(2);
        }

        function getStatusBadge(status) {
            const badges = {
                'pending': 'badge-warning',
                'processing': 'badge-info',
                'shipped': 'badge-primary',
                'delivered': 'badge-success',
                'cancelled': 'badge-danger'
            };
            return badges[status] || 'badge-secondary';
        }

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        setTimeout(function() {
            document.querySelectorAll('.alert-persistent').forEach(function(alert) {
                alert.style.transition = 'opacity 0.5s ease';
                setTimeout(function() {
                    alert.style.opacity = '0';
                    setTimeout(function() { alert.style.display = 'none'; }, 500);
                }, 5000);
            });
        }, 1000);

        (function () {
            const params = new URLSearchParams(window.location.search);
            const viewId = params.get('view') || '';
            if (viewId) {
                window.addEventListener('load', function () {
                    if (typeof viewOrder === 'function') {
                        viewOrder(viewId);
                    }
                });
            }
        })();
    </script>
</body>
</html>
