<?php
require_once 'config.php';

function redirect($url) {
    header('Location: ' . $url);
    exit;
}

function startSession() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function login($email, $password) {
    global $db;

    try {
        $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
        $user = $db->selectCollection('users')->findOne(['email' => $emailRegex]);

        error_log('Login attempt for email: ' . $email . ' - User found: ' . ($user ? 'Yes' : 'No'));

        if ($user && password_verify($password, $user['password'] ?? '')) {
            startSession();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }

            $userId   = (string)$user['_id'];
            $userRole = $user['role'] ?? (($user['is_admin'] ?? false) ? 'admin' : 'user');

            $_SESSION['user_id']    = $userId;
            $_SESSION['user_name']  = $user['name'] ?? '';
            $_SESSION['user_email'] = $user['email'] ?? '';
            $_SESSION['user_role']  = $userRole;
            $_SESSION['is_admin']   = ($userRole === 'admin' || ($user['is_admin'] ?? false) === true);
            $_SESSION['logged_in']  = true;
            $_SESSION['login_time'] = time();

            $db->selectCollection('users')->updateOne(
                ['_id' => $user['_id']],
                ['$set' => ['last_login' => new MongoDB\BSON\UTCDateTime()]]
            );

            logActivity('login', 'User logged in successfully', $userId, $user['name'] ?? '');
            error_log('Login successful for: ' . $email);
            return true;
        }

        logActivity('failed_login', 'Failed login attempt for email: ' . $email, null, null);
        error_log('Login failed for: ' . $email . ' - Invalid credentials');
        return false;

    } catch (Exception $e) {
        error_log('Login error: ' . $e->getMessage());
        return false;
    }
}

function isLoggedIn() {
    startSession();

    if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
        return false;
    }

    if (isset($_SESSION['login_time'])) {
        if (time() - $_SESSION['login_time'] > SESSION_TIMEOUT) {
            logout();
            return false;
        }
    }

    return true;
}

function isAdmin() {
    return isLoggedIn() && isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
}

function requireAdmin() {
    if (!isAdmin()) {
        redirect('login.php');
        exit;
    }
}

function requireLogin() {
    if (!isLoggedIn()) {
        redirect('login.php');
        exit;
    }
}

function logout() {
    startSession();
    if (isset($_SESSION['user_id'])) {
        logActivity('logout', 'User logged out', $_SESSION['user_id'], $_SESSION['user_name'] ?? null);
    }

    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    session_destroy();
}

function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }

    global $db;

    try {
        $user = $db->selectCollection('users')->findOne(
            ['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])],
            ['projection' => ['name' => 1, 'email' => 1, 'role' => 1, 'is_admin' => 1, 'phone' => 1, 'created_at' => 1, 'last_login' => 1]]
        );

        if (!$user) return null;

        $arr = (array)$user;
        $arr['id'] = (string)$user['_id'];
        return $arr;
    } catch (Exception $e) {
        error_log('Get user error: ' . $e->getMessage());
        return null;
    }
}

function emailExists($email, $excludeId = null) {
    global $db;

    try {
        $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');

        $filter = ['email' => $emailRegex];
        if ($excludeId) {
            try {
                $filter['_id'] = ['$ne' => new MongoDB\BSON\ObjectId($excludeId)];
            } catch (Exception $e) {
                return false;
            }
        }

        return $db->selectCollection('users')->countDocuments($filter, ['limit' => 1]) > 0;

    } catch (Exception $e) {
        error_log('Email check error: ' . $e->getMessage());
        return false;
    }
}

function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => PASSWORD_BCRYPT_COST]);
}

function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

function needsRehash($hash) {
    return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => PASSWORD_BCRYPT_COST]);
}

function createUser($name, $email, $password, $role = 'user') {
    global $db;

    if (emailExists($email)) {
        return false;
    }

    try {
        $result = $db->selectCollection('users')->insertOne([
            'name'       => $name,
            'email'      => $email,
            'password'   => hashPassword($password),
            'role'       => $role,
            'is_admin'   => ($role === 'admin'),
            'status'     => 'active',
            'created_at' => new MongoDB\BSON\UTCDateTime(),
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Create user error: ' . $e->getMessage());
        return false;
    }
}

function updatePassword($userId, $newPassword) {
    global $db;

    try {
        $res = $db->selectCollection('users')->updateOne(
            ['_id' => new MongoDB\BSON\ObjectId($userId)],
            ['$set' => [
                'password'   => hashPassword($newPassword),
                'updated_at' => new MongoDB\BSON\UTCDateTime(),
            ]]
        );
        return $res->getMatchedCount() > 0;
    } catch (Exception $e) {
        error_log('Update password error: ' . $e->getMessage());
        return false;
    }
}

function logLoginAttempt($email, $success) {
    error_log(sprintf(
        'Login attempt - Email: %s, Success: %s, IP: %s, Time: %s',
        $email,
        $success ? 'Yes' : 'No',
        $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
        date('Y-m-d H:i:s')
    ));
}

function hasPermission($permission) {
    if (!isLoggedIn()) return false;

    $permissions = [
        'admin' => ['all'],
        'user'  => ['view_products', 'view_orders', 'create_orders'],
    ];

    $role = $_SESSION['user_role'] ?? 'user';

    return isset($permissions[$role]) &&
           (in_array('all', $permissions[$role]) || in_array($permission, $permissions[$role]));
}

function getActivityBadge($action) {
    $badges = [
        'login'  => 'login',
        'logout' => 'logout',
        'create' => 'create',
        'update' => 'update',
        'delete' => 'delete',
        'view'   => 'view',
        'system' => 'system',
        'add'    => 'create',
        'edit'   => 'update',
        'remove' => 'delete',
    ];

    foreach ($badges as $key => $badge) {
        if (stripos($action, $key) !== false) {
            return $badge;
        }
    }
    return 'system';
}

function logAdminAction($action, $description = '') {
    if (isset($_SESSION['user_id'])) {
        logActivity($action, $description, $_SESSION['user_id'], $_SESSION['user_name'] ?? null);
    }
}

function logActivity($action, $description = '', $user_id = null, $user_name = null) {
    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id   = $_SESSION['user_id'];
        $user_name = $_SESSION['user_name'] ?? null;
    }

    $ip_address = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

    try {
        $result = $db->selectCollection('activity_logs')->insertOne([
            'user_id'    => $user_id,
            'user_name'  => $user_name,
            'action'     => $action,
            'description'=> $description,
            'ip_address' => $ip_address,
            'user_agent' => $user_agent,
            'created_at' => new MongoDB\BSON\UTCDateTime(),
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Log activity error: ' . $e->getMessage());
        return false;
    }
}

function getRecentActivities($limit = 10) {
    global $db;

    try {
        $cursor = $db->selectCollection('activity_logs')->find(
            [],
            ['sort' => ['created_at' => -1], 'limit' => $limit]
        );
        return iterator_to_array($cursor);
    } catch (Exception $e) {
        error_log('Get activities error: ' . $e->getMessage());
        return [];
    }
}

function getActivityLogs($page = 1, $perPage = 20) {
    global $db;

    $offset = ($page - 1) * $perPage;

    try {
        $coll  = $db->selectCollection('activity_logs');
        $total = $coll->countDocuments();
        $cursor = $coll->find([], ['sort' => ['created_at' => -1], 'skip' => $offset, 'limit' => $perPage]);
        $logs = iterator_to_array($cursor);

        return [
            'logs'       => $logs,
            'total'      => $total,
            'page'       => $page,
            'perPage'    => $perPage,
            'totalPages' => (int)ceil($total / $perPage),
        ];
    } catch (Exception $e) {
        error_log('Get activity logs error: ' . $e->getMessage());
        return ['logs' => [], 'total' => 0, 'totalPages' => 0];
    }
}

function clearActivityLogs($days = 30) {
    global $db;

    try {
        $cutoff = new MongoDB\BSON\UTCDateTime((time() - ($days * 86400)) * 1000);
        $res = $db->selectCollection('activity_logs')->deleteMany([
            'created_at' => ['$lt' => $cutoff],
        ]);
        return $res->getDeletedCount();
    } catch (Exception $e) {
        error_log('Clear activity logs error: ' . $e->getMessage());
        return false;
    }
}

function getUserActivities($user_id, $limit = 10) {
    global $db;

    try {
        $cursor = $db->selectCollection('activity_logs')->find(
            ['user_id' => $user_id],
            ['sort' => ['created_at' => -1], 'limit' => $limit]
        );
        return iterator_to_array($cursor);
    } catch (Exception $e) {
        error_log('Get user activities error: ' . $e->getMessage());
        return [];
    }
}
