<?php
require_once __DIR__ . '/../includes/config.php';
requireAdmin();

$message     = '';
$messageType = '';
$user        = getCurrentUser();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    switch ($action) {

        case 'update_profile':
            $name  = sanitize($_POST['name'] ?? '');
            $email = sanitize($_POST['email'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');

            if (empty($name) || empty($email)) {
                $message     = 'Name and email are required.';
                $messageType = 'error';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $message     = 'Please enter a valid email address.';
                $messageType = 'error';
            } else {
                try {
                    $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
                    $existing = $db->selectCollection('users')->findOne([
                        'email' => $emailRegex,
                        '_id'   => ['$ne' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
                    ]);

                    if ($existing) {
                        $message     = 'Email already in use by another account.';
                        $messageType = 'error';
                    } else {
                        $res = $db->selectCollection('users')->updateOne(
                            ['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
                            ['$set' => [
                                'name'       => $name,
                                'email'      => $email,
                                'phone'      => $phone,
                                'updated_at' => new MongoDB\BSON\UTCDateTime(),
                            ]]
                        );

                        if ($res->getMatchedCount() > 0) {
                            $_SESSION['user_name']  = $name;
                            $_SESSION['user_email'] = $email;

                            logActivity('profile_update', 'Updated profile information');
                            $message     = 'Profile updated successfully!';
                            $messageType = 'success';
                            $user = getCurrentUser();
                        } else {
                            $message     = 'Failed to update profile.';
                            $messageType = 'error';
                        }
                    }
                } catch (Exception $e) {
                    error_log('Profile update error: ' . $e->getMessage());
                    $message     = 'Database error occurred.';
                    $messageType = 'error';
                }
            }
            break;

        case 'change_password':
            $current_password = $_POST['current_password'] ?? '';
            $new_password     = $_POST['new_password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';

            if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
                $message     = 'All password fields are required.';
                $messageType = 'error';
            } elseif ($new_password !== $confirm_password) {
                $message     = 'New passwords do not match.';
                $messageType = 'error';
            } elseif (strlen($new_password) < 6) {
                $message     = 'Password must be at least 6 characters.';
                $messageType = 'error';
            } else {
                try {
                    $doc = $db->selectCollection('users')->findOne(
                        ['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
                        ['projection' => ['password' => 1]]
                    );

                    if (!$doc || !password_verify($current_password, $doc['password'] ?? '')) {
                        $message     = 'Current password is incorrect.';
                        $messageType = 'error';
                    } else {
                        $res = $db->selectCollection('users')->updateOne(
                            ['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
                            ['$set' => [
                                'password'   => password_hash($new_password, PASSWORD_BCRYPT, ['cost' => PASSWORD_BCRYPT_COST]),
                                'updated_at' => new MongoDB\BSON\UTCDateTime(),
                            ]]
                        );

                        if ($res->getMatchedCount() > 0) {
                            logActivity('password_change', 'Changed account password');
                            $message     = 'Password changed successfully!';
                            $messageType = 'success';
                        } else {
                            $message     = 'Failed to change password.';
                            $messageType = 'error';
                        }
                    }
                } catch (Exception $e) {
                    error_log('Password change error: ' . $e->getMessage());
                    $message     = 'Database error occurred.';
                    $messageType = 'error';
                }
            }
            break;

        case 'update_notifications':
            $email_notifications = isset($_POST['email_notifications']) ? 1 : 0;
            $order_updates       = isset($_POST['order_updates']) ? 1 : 0;

            $_SESSION['email_notifications'] = $email_notifications;
            $_SESSION['order_updates']       = $order_updates;

            logActivity('notification_update', 'Updated notification preferences');

            $message     = 'Notification preferences updated successfully!';
            $messageType = 'success';
            break;

        case 'update_profile_picture':
            if (isset($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] === UPLOAD_ERR_OK) {
                $file          = $_FILES['profile_picture'];
                $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
                $max_file_size = 5 * 1024 * 1024;

                if (!in_array($file['type'], $allowed_types)) {
                    $message     = 'Invalid file type. Please upload JPG, PNG, GIF, or WEBP.';
                    $messageType = 'error';
                } elseif ($file['size'] > $max_file_size) {
                    $message     = 'File too large. Maximum size is 5MB.';
                    $messageType = 'error';
                } else {
                    try {
                        $upload_dir = __DIR__ . '/uploads/profile_pictures/';
                        if (!file_exists($upload_dir)) mkdir($upload_dir, 0777, true);

                        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
                        $filename  = 'profile_' . $_SESSION['user_id'] . '_' . time() . '.' . $extension;
                        $filepath  = $upload_dir . $filename;
                        $relpath   = 'uploads/profile_pictures/' . $filename;

                        if (move_uploaded_file($file['tmp_name'], $filepath)) {
                            if (!empty($user['profile_picture']) && file_exists(__DIR__ . '/' . $user['profile_picture'])) {
                                @unlink(__DIR__ . '/' . $user['profile_picture']);
                            }

                            $res = $db->selectCollection('users')->updateOne(
                                ['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
                                ['$set' => ['profile_picture' => $relpath, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
                            );

                            if ($res->getMatchedCount() > 0) {
                                logActivity('profile_picture_update', 'Updated profile picture');
                                $message     = 'Profile picture updated successfully!';
                                $messageType = 'success';
                                $user = getCurrentUser();
                            } else {
                                $message     = 'Failed to update database.';
                                $messageType = 'error';
                            }
                        } else {
                            $message     = 'Failed to upload file.';
                            $messageType = 'error';
                        }
                    } catch (Exception $e) {
                        error_log('Profile picture upload error: ' . $e->getMessage());
                        $message     = 'An error occurred during upload.';
                        $messageType = 'error';
                    }
                }
            } else {
                $message     = 'Please select a file to upload.';
                $messageType = 'error';
            }
            break;
    }
}

function timeAgoProfile($ts) {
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

function getActivityIcon($action) {
    $icons = [
        'login'                  => 'sign-in-alt',
        'logout'                 => 'sign-out-alt',
        'profile_update'         => 'user-edit',
        'password_change'        => 'key',
        'profile_picture_update' => 'camera',
        'notification_update'    => 'bell',
        'profile_view'           => 'eye',
        'add_product'            => 'plus',
        'update_product'         => 'edit',
        'delete_product'         => 'trash',
        'update_order'           => 'truck',
    ];
    return $icons[$action] ?? 'circle';
}

$activities = getUserActivities($_SESSION['user_id'], 10);
if (empty($activities)) {
    logActivity('profile_view', 'Viewed profile page');
    $activities = getUserActivities($_SESSION['user_id'], 10);
}

function formatProfileDate($ts) {
    if ($ts instanceof MongoDB\BSON\UTCDateTime) return $ts->toDateTime()->format('F d, Y');
    if ($ts) { $t = strtotime((string)$ts); return $t ? date('F d, Y', $t) : '—'; }
    return '—';
}

$page_title = 'Profile Settings';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile - WittyMart Admin</title>
    <link rel="stylesheet" href="admin.css">
    <link rel="shortcut icon" href="images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: #05573c; --primary-dark: #04402c; --bg: #f8f9fa; --border: #e9ecef; --text: #212529; --text-muted: #6c757d; }
        .profile-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 25px; padding: 20px; }
        .admin-card { background: white; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); overflow: hidden; }
        .card-header { padding: 18px 24px; border-bottom: 1px solid var(--border); background: var(--bg); }
        .card-header h2 { margin: 0; font-size: 18px; color: var(--text); display: flex; align-items: center; gap: 10px; }
        .card-header h2 i { color: var(--primary); }
        .card-body { padding: 24px; }
        .profile-avatar-section { display: flex; align-items: center; gap: 25px; padding: 20px; background: var(--bg); border-radius: 10px; margin-bottom: 25px; }
        .profile-avatar { width: 100px; height: 100px; border-radius: 50%; overflow: hidden; flex-shrink: 0; border: 4px solid var(--primary); }
        .profile-avatar .profile-img { width: 100%; height: 100%; object-fit: cover; }
        .avatar-circle { width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; font-size: 60px; }
        .avatar-upload { flex: 1; }
        .btn-upload { display: inline-block; padding: 8px 20px; background: var(--primary); color: white; border-radius: 6px; cursor: pointer; transition: 0.3s; font-size: 14px; border: none; }
        .btn-upload:hover { background: var(--primary-dark); transform: translateY(-2px); }
        .btn-upload-submit { display: inline-block; padding: 8px 20px; background: #28a745; color: white; border: none; border-radius: 6px; cursor: pointer; transition: 0.3s; font-size: 14px; margin-left: 10px; }
        .btn-upload-submit:hover { background: #218838; }
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 500; color: var(--text); font-size: 14px; }
        .form-group label i { color: var(--primary); margin-right: 6px; }
        .form-group input { width: 100%; padding: 10px 14px; border: 1px solid var(--border); border-radius: 6px; font-size: 14px; transition: 0.2s; }
        .form-group input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(5, 87, 60, 0.1); }
        .form-group input:disabled { background: var(--bg); cursor: not-allowed; }
        .password-wrapper { display: flex; position: relative; }
        .password-wrapper input { flex: 1; padding-right: 45px; }
        .password-wrapper .toggle-password { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 5px 10px; font-size: 14px; }
        .password-wrapper .toggle-password:hover { color: var(--primary); }
        .btn-primary { display: inline-flex; align-items: center; gap: 8px; padding: 10px 24px; background: var(--primary); color: white; border: none; border-radius: 6px; font-size: 14px; font-weight: 500; cursor: pointer; transition: 0.3s; }
        .btn-primary:hover { background: var(--primary-dark); transform: translateY(-2px); }
        .activity-list { max-height: 300px; overflow-y: auto; }
        .activity-item { display: flex; align-items: flex-start; gap: 15px; padding: 12px 0; border-bottom: 1px solid var(--border); }
        .activity-item:last-child { border-bottom: none; }
        .activity-icon { width: 35px; height: 35px; border-radius: 50%; background: rgba(5, 87, 60, 0.1); display: flex; align-items: center; justify-content: center; color: var(--primary); flex-shrink: 0; }
        .activity-content { flex: 1; }
        .activity-content p { margin: 0; font-size: 14px; color: var(--text); }
        .activity-time { font-size: 12px; color: var(--text-muted); }
        .notification-option { display: flex; justify-content: space-between; align-items: center; padding: 15px 0; border-bottom: 1px solid var(--border); }
        .notification-option:last-child { border-bottom: none; }
        .notification-option h4 { margin: 0; font-size: 14px; color: var(--text); }
        .notification-option h4 i { color: var(--primary); margin-right: 8px; }
        .notification-option p { margin: 5px 0 0; font-size: 12px; color: var(--text-muted); }
        .switch { position: relative; display: inline-block; width: 50px; height: 28px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background: #ccc; transition: 0.3s; border-radius: 34px; }
        .slider:before { position: absolute; content: ""; height: 20px; width: 20px; left: 4px; bottom: 4px; background: #fff; transition: 0.3s; border-radius: 50%; }
        .switch input:checked + .slider { background: var(--primary); }
        .switch input:checked + .slider:before { transform: translateX(22px); }
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .alert-persistent { animation: slideDown 0.3s ease; }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        .text-muted { color: var(--text-muted); }
        .text-center { text-align: center; }
        .small { font-size: 12px; }
        @media (max-width: 992px) { .profile-grid { grid-template-columns: 1fr; } }
        @media (max-width: 480px) {
            .profile-avatar-section { flex-direction: column; text-align: center; }
            .notification-option { flex-direction: column; text-align: center; gap: 10px; }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <div class="admin-wrapper">
        <?php include "sidebar.php"; ?>

        <main class="admin-main">
            <div style="padding: 20px;">
                <?php if ($message): ?>
                    <div class="alert alert-<?php echo $messageType; ?> alert-persistent">
                        <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                        <?php echo htmlspecialchars($message); ?>
                    </div>
                <?php endif; ?>

                <div class="profile-grid">
                    <div class="admin-card">
                        <div class="card-header">
                            <h2><i class="fas fa-user-circle"></i> Profile Information</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST" enctype="multipart/form-data" id="profilePictureForm">
                                <input type="hidden" name="action" value="update_profile_picture">
                                <div class="profile-avatar-section">
                                    <div class="profile-avatar">
                                        <?php if (!empty($user['profile_picture']) && file_exists(__DIR__ . '/' . $user['profile_picture'])): ?>
                                            <img src="<?php echo htmlspecialchars($user['profile_picture']); ?>" alt="Profile Picture" class="profile-img">
                                        <?php else: ?>
                                            <div class="avatar-circle">
                                                <i class="fas fa-user-circle"></i>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="avatar-upload">
                                        <label for="profile_picture" class="btn-upload">
                                            <i class="fas fa-camera"></i> Change Photo
                                        </label>
                                        <input type="file" name="profile_picture" id="profile_picture" accept="image/*" style="display: none;">
                                        <button type="submit" class="btn-upload-submit" style="display: none;" id="uploadBtn">
                                            <i class="fas fa-upload"></i> Upload
                                        </button>
                                        <p class="text-muted small" style="margin-top: 8px;">Max size: 5MB. Supported: JPG, PNG, GIF, WEBP</p>
                                    </div>
                                </div>
                            </form>

                            <form method="POST">
                                <input type="hidden" name="action" value="update_profile">

                                <div class="form-group">
                                    <label><i class="fas fa-user"></i> Full Name</label>
                                    <input type="text" name="name" value="<?php echo htmlspecialchars($user['name'] ?? ''); ?>" required>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-envelope"></i> Email Address</label>
                                    <input type="email" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" required>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-phone"></i> Phone Number</label>
                                    <input type="tel" name="phone" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>" placeholder="Enter phone number">
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-calendar-alt"></i> Joined</label>
                                    <input type="text" value="<?php echo formatProfileDate($user['created_at'] ?? null); ?>" disabled>
                                </div>

                                <button type="submit" class="btn-primary">
                                    <i class="fas fa-save"></i> Update Profile
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="admin-card">
                        <div class="card-header">
                            <h2><i class="fas fa-lock"></i> Change Password</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST">
                                <input type="hidden" name="action" value="change_password">

                                <div class="form-group">
                                    <label><i class="fas fa-key"></i> Current Password</label>
                                    <div class="password-wrapper">
                                        <input type="password" name="current_password" id="current_password" required placeholder="Enter current password">
                                        <button type="button" class="toggle-password" onclick="togglePasswordVisibility('current_password')">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-lock"></i> New Password</label>
                                    <div class="password-wrapper">
                                        <input type="password" name="new_password" id="new_password" required placeholder="Enter new password">
                                        <button type="button" class="toggle-password" onclick="togglePasswordVisibility('new_password')">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-check-circle"></i> Confirm New Password</label>
                                    <div class="password-wrapper">
                                        <input type="password" name="confirm_password" id="confirm_password" required placeholder="Confirm new password">
                                        <button type="button" class="toggle-password" onclick="togglePasswordVisibility('confirm_password')">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    </div>
                                </div>

                                <button type="submit" class="btn-primary">
                                    <i class="fas fa-key"></i> Change Password
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="admin-card">
                        <div class="card-header">
                            <h2><i class="fas fa-clock"></i> Recent Activity</h2>
                        </div>
                        <div class="card-body">
                            <?php if (count($activities) > 0): ?>
                                <div class="activity-list">
                                    <?php foreach ($activities as $activity): ?>
                                        <?php
                                            $actArr = (array)$activity;
                                            $actName = $actArr['action'] ?? 'view';
                                            $actDesc = $actArr['description'] ?? $actName;
                                            $actTime = $actArr['created_at'] ?? null;
                                        ?>
                                        <div class="activity-item">
                                            <div class="activity-icon">
                                                <i class="fas fa-<?php echo getActivityIcon($actName); ?>"></i>
                                            </div>
                                            <div class="activity-content">
                                                <p><?php echo htmlspecialchars($actDesc); ?></p>
                                                <span class="activity-time">
                                                    <i class="fas fa-clock"></i>
                                                    <?php echo timeAgoProfile($actTime); ?>
                                                </span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="text-muted text-center" style="padding: 20px 0;">
                                    <i class="fas fa-inbox" style="font-size: 24px; display: block; margin-bottom: 10px; opacity: 0.5;"></i>
                                    No recent activity
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="admin-card">
                        <div class="card-header">
                            <h2><i class="fas fa-bell"></i> Notification Preferences</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST">
                                <input type="hidden" name="action" value="update_notifications">

                                <div class="notification-option">
                                    <div>
                                        <h4><i class="fas fa-envelope"></i> Email Notifications</h4>
                                        <p class="text-muted">Receive email notifications about system updates</p>
                                    </div>
                                    <label class="switch">
                                        <input type="checkbox" name="email_notifications" <?php echo (!isset($_SESSION['email_notifications']) || $_SESSION['email_notifications']) ? 'checked' : ''; ?>>
                                        <span class="slider"></span>
                                    </label>
                                </div>

                                <div class="notification-option">
                                    <div>
                                        <h4><i class="fas fa-shopping-cart"></i> Order Updates</h4>
                                        <p class="text-muted">Get notified about new orders and status changes</p>
                                    </div>
                                    <label class="switch">
                                        <input type="checkbox" name="order_updates" <?php echo (!isset($_SESSION['order_updates']) || $_SESSION['order_updates']) ? 'checked' : ''; ?>>
                                        <span class="slider"></span>
                                    </label>
                                </div>

                                <button type="submit" class="btn-primary" style="margin-top: 10px;">
                                    <i class="fas fa-save"></i> Save Preferences
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script>
        function togglePasswordVisibility(id) {
            const input  = document.getElementById(id);
            const button = input.parentElement.querySelector('.toggle-password');
            const icon   = button.querySelector('i');

            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fas fa-eye-slash';
            } else {
                input.type = 'password';
                icon.className = 'fas fa-eye';
            }
        }

        document.getElementById('profile_picture')?.addEventListener('change', function() {
            const uploadBtn = document.getElementById('uploadBtn');
            if (this.files.length > 0) {
                uploadBtn.style.display = 'inline-block';
                setTimeout(() => {
                    document.getElementById('profilePictureForm').submit();
                }, 500);
            } else {
                uploadBtn.style.display = 'none';
            }
        });

        setTimeout(() => {
            document.querySelectorAll('.alert-persistent').forEach(alert => {
                alert.style.transition = 'opacity 0.5s ease';
                setTimeout(() => {
                    alert.style.opacity = '0';
                    setTimeout(() => alert.remove(), 500);
                }, 5000);
            });
        }, 1000);
    </script>
</body>
</html>
