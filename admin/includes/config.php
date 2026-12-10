<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

// ============================================
// COMPOSER AUTOLOADER
// ============================================
$autoload_paths = [
    __DIR__ . '/vendor/autoload.php',
    __DIR__ . '/../vendor/autoload.php',
    $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php',
];

foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        break;
    }
}

// ============================================
// SESSION CONFIGURATION
// ============================================
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.cookie_path', '/');
    ini_set('session.cookie_samesite', 'Lax');

    $is_https = (
        (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
        (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') ||
        (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
    );

    if ($is_https) {
        ini_set('session.cookie_secure', 1);
    }

    if (is_writable('/tmp')) {
        session_save_path('/tmp');
    }

    session_start();
}

// ============================================
// DATABASE CONNECTION (MONGODB)
// ============================================
$mongo_uri = getenv('MONGODB_URI');

if (!$mongo_uri && isset($_ENV['MONGODB_URI'])) {
    $mongo_uri = $_ENV['MONGODB_URI'];
}

if (!$mongo_uri) {
    die('MONGODB_URI environment variable is not set');
}

try {
    $client = new MongoDB\Client($mongo_uri);
    $db = $client->selectDatabase('wittymart');
} catch (Exception $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    die('Database connection error. Please try again later.');
}

// ============================================
// APPLICATION CONSTANTS
// ============================================
$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
$host     = $_SERVER['HTTP_HOST'] ?? 'localhost';

define('SITE_URL', $protocol . $host);
define('ADMIN_URL', SITE_URL . '/admin');
define('SESSION_TIMEOUT', 1800);
define('PASSWORD_BCRYPT_COST', 12);

// ============================================
// CLOUDINARY
// ============================================
define('CLOUDINARY_CLOUD_NAME', getenv('CLOUDINARY_CLOUD_NAME') ?: '');
define('CLOUDINARY_API_KEY',    getenv('CLOUDINARY_API_KEY') ?: '');
define('CLOUDINARY_API_SECRET', getenv('CLOUDINARY_API_SECRET') ?: '');

$cloudinary = null;

if (class_exists('Cloudinary\Cloudinary')) {
    if (!empty(CLOUDINARY_CLOUD_NAME) && !empty(CLOUDINARY_API_KEY) && !empty(CLOUDINARY_API_SECRET)) {
        try {
            $cloudinary = new Cloudinary\Cloudinary([
                'cloud' => [
                    'cloud_name' => CLOUDINARY_CLOUD_NAME,
                    'api_key'    => CLOUDINARY_API_KEY,
                    'api_secret' => CLOUDINARY_API_SECRET,
                ],
                'url' => ['secure' => true],
            ]);
        } catch (Exception $e) {
            error_log('Cloudinary initialization error: ' . $e->getMessage());
            $cloudinary = null;
        }
    }
}

// ============================================
// SITE PATHS
// ============================================
define('BASE_URL', 'https://wittymart.onrender.com/');
define('BASE_PATH', $_SERVER['DOCUMENT_ROOT'] . '/');
define('UPLOAD_DIR', BASE_PATH . 'uploads/products/');
define('UPLOAD_URL', BASE_URL . 'uploads/products/');

if (!file_exists(UPLOAD_DIR)) {
    @mkdir(UPLOAD_DIR, 0777, true);
}

$no_image_path = UPLOAD_DIR . 'no-image.png';
if (!file_exists($no_image_path) && function_exists('imagecreate')) {
    $image      = imagecreate(50, 50);
    $bg         = imagecolorallocate($image, 5, 87, 60);
    $text_color = imagecolorallocate($image, 255, 255, 255);
    imagestring($image, 5, 20, 15, '?', $text_color);
    imagepng($image, $no_image_path);
    imagedestroy($image);
}

// ============================================
// SESSION / REDIRECT HELPERS
// ============================================
function redirect($url) {
    header('Location: ' . $url);
    exit;
}

function startSession() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

// ============================================
// AUTHENTICATION
// ============================================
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

    if (isset($_SESSION['login_time']) && (time() - $_SESSION['login_time'] > SESSION_TIMEOUT)) {
        logout();
        return false;
    }

    return true;
}

function isAdmin() {
    if (!isLoggedIn()) return false;

    if (isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true) return true;
    if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin') return true;

    return false;
}

function hasRole($role) {
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === $role;
}

function requireLogin() {
    if (!isLoggedIn()) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? null;
        redirect('login.php');
    }
}

function requireAdmin() {
    if (!isLoggedIn()) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? null;
        redirect('login.php');
    }
    if (!isAdmin()) {
        redirect('welcome.php');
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

// Aliases kept for backwards compatibility
function logoutUser() {
    logout();
}

function redirectAfterLogin() {
    if (isset($_SESSION['redirect_after_login'])) {
        $redirect = $_SESSION['redirect_after_login'];
        unset($_SESSION['redirect_after_login']);
        redirect($redirect);
    }
    redirect('welcome.php');
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;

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

// ============================================
// ACTIVITY LOG
// ============================================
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
            'user_id'     => $user_id,
            'user_name'   => $user_name,
            'action'      => $action,
            'description' => $description,
            'ip_address'  => $ip_address,
            'user_agent'  => $user_agent,
            'created_at'  => new MongoDB\BSON\UTCDateTime(),
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Log activity error: ' . $e->getMessage());
        return false;
    }
}

function logAdminAction($action, $description = '') {
    if (isset($_SESSION['user_id'])) {
        logActivity($action, $description, $_SESSION['user_id'], $_SESSION['user_name'] ?? null);
    }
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
        if (stripos($action, $key) !== false) return $badge;
    }
    return 'system';
}

function getRecentActivities($limit = 10) {
    global $db;

    try {
        $cursor = $db->selectCollection('activity_logs')->find(
            [],
            ['sort' => ['created_at' => -1], 'limit' => (int)$limit]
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
        $coll   = $db->selectCollection('activity_logs');
        $total  = $coll->countDocuments();
        $cursor = $coll->find([], ['sort' => ['created_at' => -1], 'skip' => $offset, 'limit' => $perPage]);
        $logs   = iterator_to_array($cursor);

        return [
            'logs'       => $logs,
            'total'      => $total,
            'page'       => $page,
            'perPage'    => $perPage,
            'totalPages' => (int)ceil($total / $perPage),
        ];
    } catch (Exception $e) {
        error_log('Get activity logs error: ' . $e->getMessage());
        return ['logs' => [], 'total' => 0, 'page' => $page, 'perPage' => $perPage, 'totalPages' => 0];
    }
}

function clearActivityLogs($days = 30) {
    global $db;

    try {
        $cutoff = new MongoDB\BSON\UTCDateTime((time() - ($days * 86400)) * 1000);
        $res = $db->selectCollection('activity_logs')->deleteMany(['created_at' => ['$lt' => $cutoff]]);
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
            ['sort' => ['created_at' => -1], 'limit' => (int)$limit]
        );
        return iterator_to_array($cursor);
    } catch (Exception $e) {
        error_log('Get user activities error: ' . $e->getMessage());
        return [];
    }
}

// ============================================
// GENERAL HELPERS
// ============================================
function sanitize($data) {
    if (is_array($data)) return array_map('sanitize', $data);
    return htmlspecialchars(trim((string)$data), ENT_QUOTES, 'UTF-8');
}

function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

$csrf_token = generateCSRFToken();

function formatPrice($price) {
    if ($price instanceof MongoDB\BSON\Decimal128) {
        $price = (float)$price->__toString();
    }
    return 'Ksh ' . number_format((float)$price, 2);
}

function getStatusBadge($status) {
    $badges = [
        'pending'    => 'badge-warning',
        'processing' => 'badge-info',
        'shipped'    => 'badge-primary',
        'delivered'  => 'badge-success',
        'cancelled'  => 'badge-danger',
    ];
    return $badges[$status] ?? 'badge-secondary';
}

function generateSlug($string) {
    $string = strtolower($string);
    $string = preg_replace('/[^a-z0-9-]/', '-', $string);
    $string = preg_replace('/-+/', '-', $string);
    return trim($string, '-');
}

function renderStars($rating) {
    $html = '';
    for ($i = 1; $i <= 5; $i++) {
        if ($i <= $rating) {
            $html .= '<i class="fas fa-star" style="color: #ffc107;"></i>';
        } else {
            $html .= '<i class="far fa-star" style="color: #ddd;"></i>';
        }
    }
    return $html;
}

function getProductImage($image = null, $image_url = null) {
    if (!empty($image_url)) return $image_url;

    if (!empty($image)) {
        if (filter_var($image, FILTER_VALIDATE_URL)) return $image;
        return UPLOAD_URL . $image;
    }

    return UPLOAD_URL . 'no-image.png';
}

// ============================================
// MONGO PRICE HELPER
// ============================================
function mongoPrice($v) {
    if ($v instanceof MongoDB\BSON\Decimal128) return (float)$v->__toString();
    return (float)($v ?? 0);
}

// ============================================
// DB QUERY HELPERS
// ============================================
function getStats() {
    global $db;

    try {
        $stats = [];

        $stats['products'] = $db->selectCollection('products')->countDocuments();
        $stats['orders']   = $db->selectCollection('orders')->countDocuments();
        $stats['customers']= $db->selectCollection('users')->countDocuments(['role' => 'user']);

        $revenue = 0.0;
        $cursor  = $db->selectCollection('orders')->aggregate([
            ['$match' => ['status' => ['$ne' => 'cancelled']]],
            ['$group' => ['_id' => null, 'total' => ['$sum' => '$total']]],
        ]);
        foreach ($cursor as $r) {
            $v = $r['total'] ?? 0;
            if ($v instanceof MongoDB\BSON\Decimal128) $v = (float)$v->__toString();
            $revenue = (float)$v;
        }
        $stats['revenue'] = $revenue;

        $stats['pending_orders'] = $db->selectCollection('orders')->countDocuments(['status' => 'pending']);

        return $stats;
    } catch (Exception $e) {
        error_log('Get stats error: ' . $e->getMessage());
        return ['products' => 0, 'orders' => 0, 'revenue' => 0, 'customers' => 0, 'pending_orders' => 0];
    }
}

function getOrders() {
    global $db;

    try {
        $ordersCollection = $db->selectCollection('orders');
        $usersCollection  = $db->selectCollection('users');

        $cursor = $ordersCollection->find([], ['sort' => ['created_at' => -1]]);
        $orders = $cursor->toArray();

        foreach ($orders as &$order) {
            if (isset($order['user_id'])) {
                try {
                    $user = $usersCollection->findOne(
                        ['_id' => new MongoDB\BSON\ObjectId($order['user_id'])],
                        ['projection' => ['name' => 1]]
                    );
                    $order['customer_name'] = $user['name'] ?? 'Unknown';
                } catch (Exception $e) {
                    $order['customer_name'] = 'Unknown';
                }
            } else {
                $order['customer_name'] = 'Guest';
            }
            $order['id'] = (string)$order['_id'];
        }

        return $orders;
    } catch (Exception $e) {
        error_log('Get orders error: ' . $e->getMessage());
        return [];
    }
}

function getOrder($id) {
    global $db;

    try {
        $order = $db->selectCollection('orders')->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
        if (!$order) return null;

        if (isset($order['user_id'])) {
            try {
                $user = $db->selectCollection('users')->findOne(
                    ['_id' => new MongoDB\BSON\ObjectId($order['user_id'])],
                    ['projection' => ['name' => 1]]
                );
                $order['customer_name'] = $user['name'] ?? 'Unknown';
            } catch (Exception $e) {
                $order['customer_name'] = 'Unknown';
            }
        } else {
            $order['customer_name'] = 'Guest';
        }

        $order['id'] = (string)$order['_id'];
        return $order;
    } catch (Exception $e) {
        return null;
    }
}

function updateOrderStatus($id, $status) {
    global $db;

    try {
        $res = $db->selectCollection('orders')->updateOne(
            ['_id' => new MongoDB\BSON\ObjectId($id)],
            ['$set' => ['status' => $status, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
        );
        return $res->getMatchedCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function getProducts($limit = null) {
    global $db;

    try {
        $productsCollection   = $db->selectCollection('products');
        $categoriesCollection = $db->selectCollection('categories');

        $options = ['sort' => ['created_at' => -1]];
        if ($limit) $options['limit'] = (int)$limit;

        $cursor   = $productsCollection->find([], $options);
        $products = $cursor->toArray();

        $catCache = [];
        foreach ($products as &$product) {
            if (isset($product['category_id'])) {
                $cid = (string)$product['category_id'];
                if (!isset($catCache[$cid])) {
                    try {
                        $category = $categoriesCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($cid)]);
                        $catCache[$cid] = $category['name'] ?? 'Uncategorized';
                    } catch (Exception $e) {
                        $catCache[$cid] = 'Uncategorized';
                    }
                }
                $product['category_name'] = $catCache[$cid];
            } else {
                $product['category_name'] = 'Uncategorized';
            }
            $product['id'] = (string)$product['_id'];
        }

        return $products;
    } catch (Exception $e) {
        error_log('Get products error: ' . $e->getMessage());
        return [];
    }
}

function getProduct($id) {
    global $db;

    try {
        $product = $db->selectCollection('products')->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
        if (!$product) return null;

        $product['id'] = (string)$product['_id'];

        if (isset($product['category_id'])) {
            try {
                $cat = $db->selectCollection('categories')->findOne(
                    ['_id' => new MongoDB\BSON\ObjectId($product['category_id'])]
                );
                $product['category_name'] = $cat['name'] ?? 'Uncategorized';
            } catch (Exception $e) {
                $product['category_name'] = 'Uncategorized';
            }
        }

        return $product;
    } catch (Exception $e) {
        return null;
    }
}

function getCustomers() {
    global $db;

    try {
        $cursor = $db->selectCollection('users')->find(['role' => 'user'], ['sort' => ['created_at' => -1]]);
        $customers = $cursor->toArray();
        foreach ($customers as &$c) $c['id'] = (string)$c['_id'];
        return $customers;
    } catch (Exception $e) {
        error_log('Get customers error: ' . $e->getMessage());
        return [];
    }
}

function getUsers() {
    return getCustomers();
}

function getCategories() {
    global $db;

    try {
        $cursor = $db->selectCollection('categories')->find([], ['sort' => ['name' => 1]]);
        $categories = $cursor->toArray();
        foreach ($categories as &$cat) $cat['id'] = (string)$cat['_id'];
        return $categories;
    } catch (Exception $e) {
        error_log('Get categories error: ' . $e->getMessage());
        return [];
    }
}

function getFeaturedProducts($limit = 8) {
    global $db;

    try {
        $featuredCollection   = $db->selectCollection('featured_products');
        $productsCollection   = $db->selectCollection('products');
        $categoriesCollection = $db->selectCollection('categories');

        $cursor = $featuredCollection->find([], ['sort' => ['display_order' => 1], 'limit' => (int)$limit]);
        $featured = $cursor->toArray();

        $products = [];
        $catCache = [];

        foreach ($featured as $fp) {
            if (empty($fp['product_id'])) continue;

            try {
                $product = $productsCollection->findOne([
                    '_id'    => new MongoDB\BSON\ObjectId($fp['product_id']),
                    'status' => ['$in' => ['active', null]],
                ]);
            } catch (Exception $e) { continue; }

            if (!$product) continue;

            if (isset($product['category_id'])) {
                $cid = (string)$product['category_id'];
                if (!isset($catCache[$cid])) {
                    try {
                        $cat = $categoriesCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($cid)]);
                        $catCache[$cid] = $cat['name'] ?? 'Uncategorized';
                    } catch (Exception $e) {
                        $catCache[$cid] = 'Uncategorized';
                    }
                }
                $product['category_name'] = $catCache[$cid];
            }

            $product['id'] = (string)$product['_id'];
            $products[] = $product;
        }

        return $products;
    } catch (Exception $e) {
        error_log('Get featured products error: ' . $e->getMessage());
        return [];
    }
}

function getTestimonials($limit = 10) {
    global $db;

    try {
        $cursor = $db->selectCollection('testimonials')->find(
            ['status' => 'active'],
            ['limit' => (int)$limit, 'sort' => ['display_order' => 1, 'created_at' => -1]]
        );
        return $cursor->toArray();
    } catch (Exception $e) {
        error_log('Get testimonials error: ' . $e->getMessage());
        return [];
    }
}

// ============================================
// CART HELPERS
// ============================================
function getCartItems($user_id = null) {
    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }

    try {
        $cartCollection     = $db->selectCollection($user_id ? 'cart' : 'cart_items');
        $productsCollection = $db->selectCollection('products');

        $filter = $user_id ? ['user_id' => $user_id] : ['session_id' => session_id()];
        $cursor = $cartCollection->find($filter);

        $cartItems = [];
        foreach ($cursor as $item) {
            try {
                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($item['product_id'])]);
                if ($product) {
                    $cartItems[] = [
                        'id'         => (string)$item['_id'],
                        'product_id' => $item['product_id'],
                        'quantity'   => $item['quantity'],
                        'name'       => $product['name'],
                        'price'      => mongoPrice($product['price'] ?? 0),
                        'image'      => $product['image'] ?? null,
                        'image_url'  => $product['image_url'] ?? null,
                        'stock'      => $product['stock'] ?? 0,
                    ];
                }
            } catch (Exception $e) { continue; }
        }
        return $cartItems;
    } catch (Exception $e) {
        error_log('Get cart items error: ' . $e->getMessage());
        return [];
    }
}

function getCartCount() {
    global $db;

    if (!isset($_SESSION['user_id'])) return 0;

    try {
        $cursor = $db->selectCollection('cart')->find(['user_id' => $_SESSION['user_id']]);
        $count = 0;
        foreach ($cursor as $i) $count += (int)($i['quantity'] ?? 0);
        return $count;
    } catch (Exception $e) {
        return 0;
    }
}

function addToCart($product_id, $quantity = 1, $user_id = null) {
    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }

    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');

        $filter = $user_id
            ? ['user_id' => $user_id, 'product_id' => (string)$product_id]
            : ['session_id' => session_id(), 'product_id' => (string)$product_id];

        $existing = $cartCollection->findOne($filter);

        if ($existing) {
            $cartCollection->updateOne(
                ['_id' => $existing['_id']],
                ['$inc' => ['quantity' => (int)$quantity]]
            );
            return true;
        }

        $doc = $filter;
        $doc['quantity']   = (int)$quantity;
        $doc['created_at'] = new MongoDB\BSON\UTCDateTime();
        $result = $cartCollection->insertOne($doc);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Add to cart error: ' . $e->getMessage());
        return false;
    }
}

function removeFromCart($item_id, $user_id = null) {
    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }

    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');

        $filter = ['_id' => new MongoDB\BSON\ObjectId($item_id)];
        $filter[$user_id ? 'user_id' : 'session_id'] = $user_id ?: session_id();

        $result = $cartCollection->deleteOne($filter);
        return $result->getDeletedCount() > 0;
    } catch (Exception $e) {
        error_log('Remove from cart error: ' . $e->getMessage());
        return false;
    }
}

function updateCartQuantity($item_id, $quantity, $user_id = null) {
    if ($quantity <= 0) return removeFromCart($item_id, $user_id);

    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }

    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');

        $filter = ['_id' => new MongoDB\BSON\ObjectId($item_id)];
        $filter[$user_id ? 'user_id' : 'session_id'] = $user_id ?: session_id();

        $result = $cartCollection->updateOne($filter, ['$set' => ['quantity' => (int)$quantity]]);
        return $result->getMatchedCount() > 0;
    } catch (Exception $e) {
        error_log('Update cart quantity error: ' . $e->getMessage());
        return false;
    }
}

function getCartTotal($user_id = null) {
    $items = getCartItems($user_id);
    $total = 0.0;
    foreach ($items as $item) {
        $total += ((float)$item['price']) * ((int)$item['quantity']);
    }
    return $total;
}

function clearCart($user_id = null) {
    global $db;

    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }

    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');
        $filter = $user_id ? ['user_id' => $user_id] : ['session_id' => session_id()];
        $result = $cartCollection->deleteMany($filter);
        return $result->getDeletedCount() > 0;
    } catch (Exception $e) {
        error_log('Clear cart error: ' . $e->getMessage());
        return false;
    }
}

function mergeGuestCart($user_id) {
    global $db;

    $session_id = session_id();

    try {
        $cartItemsCollection = $db->selectCollection('cart_items');
        $cartCollection      = $db->selectCollection('cart');

        $guest_items = $cartItemsCollection->find(['session_id' => $session_id])->toArray();

        foreach ($guest_items as $item) {
            $existing = $cartCollection->findOne([
                'user_id'    => $user_id,
                'product_id' => $item['product_id'],
            ]);

            if ($existing) {
                $cartCollection->updateOne(
                    ['_id' => $existing['_id']],
                    ['$inc' => ['quantity' => (int)$item['quantity']]]
                );
            } else {
                $cartCollection->insertOne([
                    'user_id'    => $user_id,
                    'product_id' => $item['product_id'],
                    'quantity'   => (int)$item['quantity'],
                    'created_at' => new MongoDB\BSON\UTCDateTime(),
                ]);
            }
        }

        $cartItemsCollection->deleteMany(['session_id' => $session_id]);
        return true;
    } catch (Exception $e) {
        error_log('Merge cart error: ' . $e->getMessage());
        return false;
    }
}

// ============================================
// NEWSLETTER
// ============================================
function subscribeNewsletter($email) {
    global $db;

    try {
        $collection = $db->selectCollection('newsletter_subscribers');

        $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
        $existing   = $collection->findOne(['email' => $emailRegex]);

        if ($existing) {
            return ['success' => false, 'message' => 'Email already subscribed'];
        }

        $result = $collection->insertOne([
            'email'      => $email,
            'status'     => 'pending',
            'created_at' => new MongoDB\BSON\UTCDateTime(),
        ]);

        if ($result->getInsertedCount() > 0) {
            return ['success' => true, 'message' => 'Subscription successful!'];
        }
        return ['success' => false, 'message' => 'Subscription failed'];
    } catch (Exception $e) {
        error_log('Subscribe newsletter error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Database error'];
    }
}

// ============================================
// BACKWARDS-COMPAT DB WRAPPER (was Database::getInstance())
// ============================================
class Database {
    private static $instance = null;
    private $db;

    private function __construct() {
        global $db;
        $this->db = $db;
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getDB() {
        return $this->db;
    }

    public function getProducts($limit = null) { return getProducts($limit); }
    public function getProduct($id)             { return getProduct($id); }
    public function getOrders()                 { return getOrders(); }
    public function getOrder($id)               { return getOrder($id); }
    public function updateOrderStatus($id, $s)  { return updateOrderStatus($id, $s); }
    public function getUsers()                  { return getUsers(); }
    public function getStats()                  { return getStats(); }

    public function authenticateUser($email, $password) {
        global $db;
        try {
            $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
            $user = $db->selectCollection('users')->findOne(['email' => $emailRegex]);

            if ($user && password_verify($password, $user['password'] ?? '')) {
                $user['id'] = (string)$user['_id'];
                return $user;
            }
            return false;
        } catch (Exception $e) {
            return false;
        }
    }

    public function addProduct($data) {
        global $db;
        try {
            $r = $db->selectCollection('products')->insertOne([
                'name'        => $data['name'] ?? '',
                'description' => $data['description'] ?? '',
                'price'       => (float)($data['price'] ?? 0),
                'image'       => $data['image'] ?? '',
                'category_id' => (string)($data['category_id'] ?? ''),
                'stock'       => (int)($data['stock'] ?? 0),
                'created_at'  => new MongoDB\BSON\UTCDateTime(),
            ]);
            return $r->getInsertedCount() > 0;
        } catch (Exception $e) { return false; }
    }

    public function updateProduct($id, $data) {
        global $db;
        try {
            $r = $db->selectCollection('products')->updateOne(
                ['_id' => new MongoDB\BSON\ObjectId($id)],
                ['$set' => [
                    'name'        => $data['name'] ?? '',
                    'description' => $data['description'] ?? '',
                    'price'       => (float)($data['price'] ?? 0),
                    'image'       => $data['image'] ?? '',
                    'category_id' => (string)($data['category_id'] ?? ''),
                    'stock'       => (int)($data['stock'] ?? 0),
                    'updated_at'  => new MongoDB\BSON\UTCDateTime(),
                ]]
            );
            return $r->getMatchedCount() > 0;
        } catch (Exception $e) { return false; }
    }

    public function deleteProduct($id) {
        global $db;
        try {
            $r = $db->selectCollection('products')->deleteOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
            return $r->getDeletedCount() > 0;
        } catch (Exception $e) { return false; }
    }

    public function getPDO() {
        // Legacy alias — returns the MongoDB database object
        return $this->db;
    }
}
