<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$message     = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'add':
            case 'edit':
                $id             = trim($_POST['id'] ?? '');
                $user_id        = trim($_POST['user_id'] ?? '');
                $label          = sanitize($_POST['label'] ?? 'Home');
                $recipient_name = sanitize($_POST['recipient_name'] ?? '');
                $phone          = sanitize($_POST['phone'] ?? '');
                $county         = sanitize($_POST['county'] ?? '');
                $city           = sanitize($_POST['city'] ?? '');
                $address_line   = sanitize($_POST['address_line'] ?? '');
                $instructions   = sanitize($_POST['delivery_instructions'] ?? '');
                $is_default     = !empty($_POST['is_default']);

                if (!$user_id || $recipient_name === '' || $phone === '' || $county === '' || $address_line === '') {
                    $message = 'All required fields must be filled.';
                    $messageType = 'error';
                    break;
                }

                $addressesColl = $db->selectCollection('user_addresses');

                if ($is_default) {
                    $addressesColl->updateMany(
                        ['user_id' => $user_id],
                        ['$set' => ['is_default' => false]]
                    );
                }

                if ($id !== '' && $id !== '0') {
                    $res = $addressesColl->updateOne(
                        ['_id' => new MongoDB\BSON\ObjectId($id)],
                        ['$set' => [
                            'user_id'               => $user_id,
                            'label'                 => $label,
                            'recipient_name'        => $recipient_name,
                            'phone'                 => $phone,
                            'county'                => $county,
                            'city'                  => $city,
                            'address_line'          => $address_line,
                            'delivery_instructions' => $instructions,
                            'is_default'            => $is_default,
                            'updated_at'            => new MongoDB\BSON\UTCDateTime(),
                        ]]
                    );
                } else {
                    $addressesColl->insertOne([
                        'user_id'               => $user_id,
                        'label'                 => $label,
                        'recipient_name'        => $recipient_name,
                        'phone'                 => $phone,
                        'county'                => $county,
                        'city'                  => $city,
                        'address_line'          => $address_line,
                        'delivery_instructions' => $instructions,
                        'is_default'            => $is_default,
                        'created_at'            => new MongoDB\BSON\UTCDateTime(),
                    ]);
                }

                $message = 'Address saved successfully!';
                $messageType = 'success';
                break;

            case 'delete':
                $id = trim($_POST['id'] ?? '');
                if ($id !== '') {
                    try {
                        $db->selectCollection('user_addresses')->deleteOne([
                            '_id' => new MongoDB\BSON\ObjectId($id),
                        ]);
                        $message = 'Address deleted.';
                        $messageType = 'success';
                    } catch (Exception $e) {
                        $message = 'Invalid address ID.';
                        $messageType = 'error';
                    }
                }
                break;

            case 'set_default':
                $id      = trim($_POST['id'] ?? '');
                $user_id = trim($_POST['user_id'] ?? '');
                if ($id !== '' && $user_id !== '') {
                    $addressesColl = $db->selectCollection('user_addresses');
                    $addressesColl->updateMany(
                        ['user_id' => $user_id],
                        ['$set' => ['is_default' => false]]
                    );
                    $addressesColl->updateOne(
                        ['_id' => new MongoDB\BSON\ObjectId($id)],
                        ['$set' => ['is_default' => true]]
                    );
                    $message = 'Default address updated.';
                    $messageType = 'success';
                }
                break;
        }
    } catch (Exception $e) {
        error_log('Admin address error: ' . $e->getMessage());
        $message = 'Database error: ' . $e->getMessage();
        $messageType = 'error';
    }
}

$search        = trim($_GET['q'] ?? '');
$filter_county = trim($_GET['county'] ?? '');

$addresses = [];
try {
    $addressesColl = $db->selectCollection('user_addresses');
    $usersColl     = $db->selectCollection('users');

    $and = [];
    if ($filter_county !== '') {
        $and[] = ['county' => $filter_county];
    }
    $filter = empty($and) ? [] : ['$and' => $and];

    $searchRegex = null;
    if ($search !== '') {
        $searchRegex = new MongoDB\BSON\Regex(preg_quote($search, '/'), 'i');
    }

    $userCache = [];
    $cursor = $addressesColl->find($filter, [
        'sort' => ['is_default' => -1, 'created_at' => -1],
    ]);

    foreach ($cursor as $doc) {
        $arr = (array)$doc;
        $arr['id'] = (string)$doc['_id'];

        $uid = (string)($doc['user_id'] ?? '');
        if ($uid !== '' && !array_key_exists($uid, $userCache)) {
            try {
                $u = $usersColl->findOne(
                    ['_id' => new MongoDB\BSON\ObjectId($uid)],
                    ['projection' => ['name' => 1, 'email' => 1]]
                );
                $userCache[$uid] = $u
                    ? ['name' => $u['name'] ?? '', 'email' => $u['email'] ?? '']
                    : ['name' => 'Unknown', 'email' => ''];
            } catch (Exception $e) {
                $userCache[$uid] = ['name' => 'Unknown', 'email' => ''];
            }
        }
        $arr['user_name']  = $userCache[$uid]['name']  ?? '';
        $arr['user_email'] = $userCache[$uid]['email'] ?? '';

        if ($searchRegex !== null) {
            $haystack = implode(' ', [
                $arr['recipient_name'] ?? '',
                $arr['phone'] ?? '',
                $arr['address_line'] ?? '',
                $arr['user_name'],
                $arr['user_email'],
            ]);
            if (!preg_match($searchRegex->getPattern(), $haystack)) {
                continue;
            }
        }

        $addresses[] = $arr;
    }
} catch (Exception $e) {
    error_log('Load addresses: ' . $e->getMessage());
}

$allUsers = [];
try {
    $cursor = $db->selectCollection('users')->find(
        ['role' => 'user'],
        ['sort' => ['name' => 1], 'projection' => ['name' => 1, 'email' => 1]]
    );
    foreach ($cursor as $u) {
        $allUsers[] = [
            'id'    => (string)$u['_id'],
            'name'  => $u['name'] ?? '',
            'email' => $u['email'] ?? '',
        ];
    }
} catch (Exception $e) {
}

$kenya_counties = [
    'Baringo','Bomet','Bungoma','Busia','Elgeyo-Marakwet','Embu','Garissa',
    'Homa Bay','Isiolo','Kajiado','Kakamega','Kericho','Kiambu','Kilifi',
    'Kirinyaga','Kisii','Kisumu','Kitui','Kwale','Laikipia','Lamu','Machakos',
    'Makueni','Mandera','Marsabit','Meru','Migori','Mombasa',"Murang'a",
    'Nairobi','Nakuru','Nandi','Narok','Nyamira','Nyandarua','Nyeri','Samburu',
    'Siaya','Taita-Taveta','Tana River','Tharaka-Nithi','Trans Nzoia','Turkana',
    'Uasin Gishu','Vihiga','Wajir','West Pokot'
];

$page_title = 'Manage Addresses';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Addresses - Admin</title>
    <link rel="stylesheet" href="admin.css">
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .addr-default-badge {
            display:inline-block; padding:2px 8px; border-radius:10px;
            background:#ffc107; color:#333; font-size:10px; font-weight:700;
            margin-left:6px; text-transform:uppercase;
        }
        .btn-edit { background:#28a745; color:#fff; border:none; padding:5px 10px; border-radius:4px; cursor:pointer; }
        .btn-delete { background:#dc3545; color:#fff; border:none; padding:5px 10px; border-radius:4px; cursor:pointer; }
        .btn-default { background:#ffc107; color:#333; border:none; padding:5px 10px; border-radius:4px; cursor:pointer; }
        .action-buttons { display:flex; gap:5px; }
        .form-row { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        .toolbar { display:flex; gap:10px; margin-bottom:16px; flex-wrap:wrap; align-items:center; }
        .toolbar input, .toolbar select {
            padding:9px 14px; border:1px solid #ddd; border-radius:8px;
            font-size:14px; background:#fff;
        }
        .toolbar input { flex:1; min-width:220px; }
        .toolbar button {
            padding:9px 18px; background:#05573c; color:#fff; border:none;
            border-radius:8px; cursor:pointer; font-weight:600;
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <header class="admin-header" style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <h1 style="margin:0; font-size:22px;"><i class="fas fa-map-marked-alt"></i> Manage Addresses</h1>
                    <p style="margin:4px 0 0; color:#888; font-size:13px;">View, edit and delete customer delivery addresses.</p>
                </div>
                <button class="btn-primary" onclick="openAddressModal(null)">
                    <i class="fas fa-plus"></i> Add Address
                </button>
            </header>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?> alert-persistent">
                    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form class="toolbar" method="GET">
                <input type="text" name="q" placeholder="Search by recipient, phone, user, address…" value="<?php echo htmlspecialchars($search); ?>">
                <select name="county">
                    <option value="">All Counties</option>
                    <?php foreach ($kenya_counties as $c): ?>
                        <option value="<?php echo htmlspecialchars($c); ?>" <?php echo $filter_county === $c ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($c); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit"><i class="fas fa-filter"></i> Filter</button>
                <?php if ($search || $filter_county): ?>
                    <a href="addresses.php" style="padding:9px 18px; background:#e0e0e0; color:#333; border-radius:8px; text-decoration:none; font-weight:600;">Reset</a>
                <?php endif; ?>
            </form>

            <div class="admin-card" style="padding:14px;">
                <?php if (count($addresses) > 0): ?>
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Recipient</th>
                                <th>Phone</th>
                                <th>Address</th>
                                <th>County</th>
                                <th>Label</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($addresses as $a): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($a['user_name']); ?></strong><br>
                                        <small style="color:#888;"><?php echo htmlspecialchars($a['user_email']); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($a['recipient_name']); ?></td>
                                    <td><?php echo htmlspecialchars($a['phone']); ?></td>
                                    <td><?php echo htmlspecialchars($a['address_line']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($a['county']); ?>
                                        <?php if (!empty($a['is_default'])): ?>
                                            <span class="addr-default-badge">Default</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($a['label']); ?></td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn-edit"
                                                    onclick='openAddressModal(<?php echo json_encode($a, JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'
                                                    title="Edit">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <?php if (empty($a['is_default'])): ?>
                                                <form method="POST" style="display:inline;">
                                                    <input type="hidden" name="action" value="set_default">
                                                    <input type="hidden" name="id" value="<?php echo htmlspecialchars($a['id']); ?>">
                                                    <input type="hidden" name="user_id" value="<?php echo htmlspecialchars($a['user_id']); ?>">
                                                    <button type="submit" class="btn-default" title="Set as default">
                                                        <i class="fas fa-star"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this address?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo htmlspecialchars($a['id']); ?>">
                                                <button type="submit" class="btn-delete" title="Delete">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p style="text-align:center; padding:40px; color:#888;">No addresses found.</p>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <div id="addressModal" class="modal">
        <div class="modal-content" style="max-width: 620px;">
            <div class="modal-header">
                <h2 id="addrModalTitle"><i class="fas fa-map-marker-alt"></i> Add Address</h2>
                <span class="close" onclick="closeModal('addressModal')">&times;</span>
            </div>
            <form method="POST" id="addrForm">
                <input type="hidden" name="action" value="add" id="formAction">
                <input type="hidden" name="id" id="addrId" value="0">

                <div class="form-group">
                    <label><i class="fas fa-user"></i> Customer *</label>
                    <select name="user_id" id="addrUser" required>
                        <option value="">— Select User —</option>
                        <?php foreach ($allUsers as $u): ?>
                            <option value="<?php echo htmlspecialchars($u['id']); ?>"><?php echo htmlspecialchars($u['name'] . ' (' . $u['email'] . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Label</label>
                        <select name="label" id="addrLabel">
                            <option value="Home">Home</option>
                            <option value="Work">Work</option>
                            <option value="Office">Office</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Recipient Name *</label>
                        <input type="text" name="recipient_name" id="addrRecipient" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Phone *</label>
                        <input type="text" name="phone" id="addrPhone" required>
                    </div>
                    <div class="form-group">
                        <label>County *</label>
                        <select name="county" id="addrCounty" required>
                            <option value="">— Select County —</option>
                            <?php foreach ($kenya_counties as $c): ?>
                                <option value="<?php echo htmlspecialchars($c); ?>"><?php echo htmlspecialchars($c); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>City / Town</label>
                    <input type="text" name="city" id="addrCity">
                </div>

                <div class="form-group">
                    <label>Address Line *</label>
                    <textarea name="address_line" id="addrLine" required rows="2"></textarea>
                </div>

                <div class="form-group">
                    <label>Delivery Instructions</label>
                    <textarea name="delivery_instructions" id="addrInstructions" rows="2"></textarea>
                </div>

                <div class="form-group">
                    <label style="display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" name="is_default" id="addrDefault" value="1">
                        Set as default for this user
                    </label>
                </div>

                <button type="submit" class="btn-primary" style="width:100%; margin-top:10px;">
                    <i class="fas fa-save"></i> Save Address
                </button>
            </form>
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

        function openAddressModal(data) {
            const form = document.getElementById('addrForm');
            form.reset();
            const isEdit = data && data.id && data.id !== '0';
            document.getElementById('formAction').value = isEdit ? 'edit' : 'add';
            document.getElementById('addrId').value = isEdit ? data.id : '0';
            document.getElementById('addrModalTitle').innerHTML = isEdit
                ? '<i class="fas fa-edit"></i> Edit Address'
                : '<i class="fas fa-map-marker-alt"></i> Add Address';

            if (isEdit) {
                document.getElementById('addrUser').value         = data.user_id;
                document.getElementById('addrLabel').value        = data.label;
                document.getElementById('addrRecipient').value    = data.recipient_name;
                document.getElementById('addrPhone').value        = data.phone;
                document.getElementById('addrCounty').value       = data.county;
                document.getElementById('addrCity').value         = data.city || '';
                document.getElementById('addrLine').value         = data.address_line;
                document.getElementById('addrInstructions').value = data.delivery_instructions || '';
                document.getElementById('addrDefault').checked    = data.is_default === true || data.is_default == 1;
            }

            openModal('addressModal');
        }

        window.onclick = function(e) {
            if (e.target.classList.contains('modal')) {
                e.target.style.display = 'none';
                document.body.style.overflow = 'auto';
            }
        }
    </script>
</body>
</html>
