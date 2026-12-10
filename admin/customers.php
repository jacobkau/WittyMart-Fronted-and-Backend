<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$message     = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $id = trim($_POST['id'] ?? '');
    try {
        if ($id !== '') {
            $res = $db->selectCollection('users')->deleteOne([
                '_id'  => new MongoDB\BSON\ObjectId($id),
                'role' => 'user',
            ]);

            if ($res->getDeletedCount() > 0) {
                logActivity('delete_customer', 'Customer deleted: ' . $id);
                $message     = 'Customer deleted successfully!';
                $messageType = 'success';
            } else {
                $message     = 'Customer not found or cannot be deleted.';
                $messageType = 'error';
            }
        }
    } catch (Exception $e) {
        error_log('Delete customer error: ' . $e->getMessage());
        $message     = 'Database error: ' . $e->getMessage();
        $messageType = 'error';
    }
}

$customers = [];
try {
    $usersColl  = $db->selectCollection('users');
    $ordersColl = $db->selectCollection('orders');

    $cursor = $usersColl->find(['role' => 'user'], ['sort' => ['created_at' => -1]]);
    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];
        $arr['order_count'] = $ordersColl->countDocuments(['user_id' => $arr['id']]);

        if (isset($doc['created_at']) && $doc['created_at'] instanceof MongoDB\BSON\UTCDateTime) {
            $arr['created_at_fmt'] = $doc['created_at']->toDateTime()->format('M d, Y');
        } elseif (!empty($arr['created_at'])) {
            $t = strtotime((string)$arr['created_at']);
            $arr['created_at_fmt'] = $t ? date('M d, Y', $t) : '—';
        } else {
            $arr['created_at_fmt'] = '—';
        }

        $customers[] = $arr;
    }
} catch (Exception $e) {
    error_log('Get customers error: ' . $e->getMessage());
}

$page_title = 'Customers';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers - WittyMart Admin</title>
    <link rel="stylesheet" href="admin.css">
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header" style="margin-bottom:20px;">
                <span class="badge badge-info">Total: <?php echo count($customers); ?></span>
            </header>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?> alert-persistent">
                    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <div class="admin-card" style="padding:14px">
                <div class="card-body" style="padding:14px">
                    <div class="table-toolbar">
                        <div class="search-box">
                            <i class="fas fa-search"></i>
                            <input type="text" id="searchCustomers" placeholder="Search customers..." onkeyup="filterTable('searchCustomers', 'customersTable')">
                        </div>
                    </div>

                    <?php if (count($customers) > 0): ?>
                        <table class="admin-table" id="customersTable">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Joined</th>
                                    <th>Orders</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customers as $customer): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($customer['name'] ?? ''); ?></td>
                                        <td><?php echo htmlspecialchars($customer['email'] ?? ''); ?></td>
                                        <td><?php echo htmlspecialchars($customer['phone'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($customer['created_at_fmt']); ?></td>
                                        <td>
                                            <span class="badge badge-info"><?php echo (int)$customer['order_count']; ?></span>
                                        </td>
                                        <td>
                                            <button class="btn-sm btn-edit" onclick="viewCustomer('<?php echo htmlspecialchars($customer['id'], ENT_QUOTES); ?>')">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                            <form method="POST" style="display:inline;">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo htmlspecialchars($customer['id']); ?>">
                                                <button type="submit" class="btn-sm btn-delete" onclick="return confirm('Are you sure you want to delete this customer?')">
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
                            <i class="fas fa-users" style="font-size: 48px; display: block; margin-bottom: 10px; opacity: 0.5;"></i>
                            No customers registered yet
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <div id="viewCustomerModal" class="modal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header">
                <h2><i class="fas fa-user-circle"></i> Customer Details</h2>
                <span class="close" onclick="closeModal('viewCustomerModal')">&times;</span>
            </div>
            <div id="customerDetails">
                <p class="text-muted"><i class="fas fa-spinner fa-spin"></i> Loading customer details...</p>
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
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal').forEach(modal => {
                    modal.style.display = 'none';
                });
                document.body.style.overflow = 'auto';
            }
        });

        function viewCustomer(id) {
            openModal('viewCustomerModal');
            document.getElementById('customerDetails').innerHTML = '<p class="text-muted"><i class="fas fa-spinner fa-spin"></i> Loading customer details...</p>';

            fetch('includes/ajax.php?action=get_customer&id=' + encodeURIComponent(id))
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const c = data.customer;
                        let html = `
                            <div class="customer-details">
                                <div style="text-align: center; margin-bottom: 20px;">
                                    <i class="fas fa-user-circle" style="font-size: 64px; color: #05573c;"></i>
                                </div>
                                <p><strong><i class="fas fa-user"></i> Name:</strong> ${escapeHtml(c.name || 'N/A')}</p>
                                <p><strong><i class="fas fa-envelope"></i> Email:</strong> ${escapeHtml(c.email || 'N/A')}</p>
                                <p><strong><i class="fas fa-phone"></i> Phone:</strong> ${escapeHtml(c.phone || 'N/A')}</p>
                                <p><strong><i class="fas fa-calendar"></i> Joined:</strong> ${escapeHtml(String(c.created_at || 'N/A'))}</p>
                                <p><strong><i class="fas fa-shopping-cart"></i> Total Orders:</strong> ${c.order_count ?? 0}</p>
                                <p><strong><i class="fas fa-money-bill-wave"></i> Total Spent:</strong> Ksh ${parseFloat(c.total_spent || 0).toLocaleString()}</p>
                                ${c.recent_orders && c.recent_orders.length > 0 ? `
                                    <hr>
                                    <h4>Recent Orders</h4>
                                    <ul style="list-style: none; padding: 0;">
                                        ${c.recent_orders.map(order => `
                                            <li style="padding: 5px 0; border-bottom: 1px solid #eee;">
                                                #${escapeHtml(String(order.order_number || order.id))} - Ksh ${parseFloat(order.total || 0).toLocaleString()} - ${escapeHtml(String(order.status || ''))}
                                            </li>
                                        `).join('')}
                                    </ul>
                                ` : ''}
                            </div>
                        `;
                        document.getElementById('customerDetails').innerHTML = html;
                    } else {
                        document.getElementById('customerDetails').innerHTML = '<p class="text-danger">Failed to load customer details.</p>';
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('customerDetails').innerHTML = '<p class="text-danger">Error loading customer details.</p>';
                });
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

        function filterTable(inputId, tableId) {
            const input = document.getElementById(inputId);
            const table = document.getElementById(tableId);
            if (!input || !table) return;

            const filter = input.value.toLowerCase();
            table.querySelectorAll('tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
            });
        }
    </script>
</body>
</html>
