<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

// ============================================
// COMPOSER AUTOLOADER
// ============================================
$autoload_paths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/vendor/autoload.php',
    $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php',
];

$autoload_loaded = false;
foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $autoload_loaded = true;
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
    
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        ini_set('session.cookie_secure', 1);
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
// APPLICATION CONFIGURATION
// ============================================
$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
define('SITE_URL', $protocol . $host);
define('ADMIN_URL', SITE_URL . '/admin');
define('SESSION_TIMEOUT', 1800);
define('PASSWORD_BCRYPT_COST', 12);

// ============================================
// CLOUDINARY CONFIGURATION
// ============================================
define('CLOUDINARY_CLOUD_NAME', getenv('CLOUDINARY_CLOUD_NAME') ?: '');
define('CLOUDINARY_API_KEY', getenv('CLOUDINARY_API_KEY') ?: '');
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
                'url' => ['secure' => true]
            ]);
        } catch (Exception $e) {
            $cloudinary = null;
        }
    }
}

// Site paths
define('BASE_URL', 'https://wittymart.onrender.com/');
define('BASE_PATH', $_SERVER['DOCUMENT_ROOT'] . '/');
define('UPLOAD_DIR', BASE_PATH . 'uploads/products/');
define('UPLOAD_URL', BASE_URL . 'uploads/products/');

if (!file_exists(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0777, true);
}

$no_image_path = UPLOAD_DIR . 'no-image.png';
if (!file_exists($no_image_path) && function_exists('imagecreate')) {
    $image = imagecreate(50, 50);
    $bg = imagecolorallocate($image, 5, 87, 60);
    $text_color = imagecolorallocate($image, 255, 255, 255);
    imagestring($image, 5, 20, 15, '?', $text_color);
    imagepng($image, $no_image_path);
    imagedestroy($image);
}

// ============================================
// AUTHENTICATION FUNCTIONS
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

function login($email, $password) {
    global $db;
    
    try {
        $collection = $db->selectCollection('users');
        $user = $collection->findOne(['email' => new MongoDB\BSON\Regex('^' . preg_quote($email) . '$', 'i')]);
        
        if ($user && password_verify($password, $user['password'])) {
            startSession();
            
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            
            $_SESSION['user_id'] = (string)$user['_id'];
            $_SESSION['user_name'] = $user['name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['logged_in'] = true;
            $_SESSION['login_time'] = time();
            
            $collection->updateOne(
                ['_id' => $user['_id']],
                ['$set' => ['last_login' => new MongoDB\BSON\UTCDateTime()]]
            );
            
            logActivity('login', 'User logged in successfully', (string)$user['_id'], $user['name']);
            return true;
        }
        
        logActivity('failed_login', 'Failed login attempt for email: ' . $email);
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
        setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    
    session_destroy();
}

function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    
    global $db;
    
    try {
        $collection = $db->selectCollection('users');
        $user = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])]);
        if ($user) {
            $user['id'] = (string)$user['_id'];
            return $user;
        }
        return null;
    } catch (Exception $e) {
        error_log('Get user error: ' . $e->getMessage());
        return null;
    }
}

function emailExists($email, $excludeId = null) {
    global $db;
    
    try {
        $collection = $db->selectCollection('users');
        $filter = ['email' => new MongoDB\BSON\Regex('^' . preg_quote($email) . '$', 'i')];
        
        if ($excludeId) {
            $filter['_id'] = ['$ne' => new MongoDB\BSON\ObjectId($excludeId)];
        }
        
        $user = $collection->findOne($filter);
        return $user !== null;
        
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
        $collection = $db->selectCollection('users');
        $hashedPassword = hashPassword($password);
        $result = $collection->insertOne([
            'name' => $name,
            'email' => $email,
            'password' => $hashedPassword,
            'role' => $role,
            'created_at' => new MongoDB\BSON\UTCDateTime()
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
        $collection = $db->selectCollection('users');
        $hashedPassword = hashPassword($newPassword);
        $result = $collection->updateOne(
            ['_id' => new MongoDB\BSON\ObjectId($userId)],
            ['$set' => ['password' => $hashedPassword]]
        );
        return $result->getModifiedCount() > 0;
    } catch (Exception $e) {
        error_log('Update password error: ' . $e->getMessage());
        return false;
    }
}

function hasPermission($permission) {
    if (!isLoggedIn()) {
        return false;
    }
    
    $permissions = [
        'admin' => ['all'],
        'user' => ['view_products', 'view_orders', 'create_orders'],
    ];
    
    $role = $_SESSION['user_role'] ?? 'user';
    
    return isset($permissions[$role]) && 
           (in_array('all', $permissions[$role]) || in_array($permission, $permissions[$role]));
}

// ============================================
// ACTIVITY LOG FUNCTIONS
// ============================================
function logActivity($action, $description = '', $user_id = null, $user_name = null) {
    global $db;
    
    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
        $user_name = $_SESSION['user_name'] ?? null;
    }
    
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    
    try {
        $collection = $db->selectCollection('activity_logs');
        $result = $collection->insertOne([
            'user_id' => $user_id,
            'user_name' => $user_name,
            'action' => $action,
            'description' => $description,
            'ip_address' => $ip_address,
            'user_agent' => $user_agent,
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Log activity error: ' . $e->getMessage());
        return false;
    }
}

function getActivityBadge($action) {
    $badges = [
        'login' => 'login',
        'logout' => 'logout',
        'create' => 'create',
        'update' => 'update',
        'delete' => 'delete',
        'view' => 'view',
        'system' => 'system',
        'add' => 'create',
        'edit' => 'update',
        'remove' => 'delete'
    ];
    
    foreach ($badges as $key => $badge) {
        if (stripos($action, $key) !== false) {
            return $badge;
        }
    }
    return 'system';
}

function getRecentActivities($limit = 10) {
    global $db;
    
    try {
        $collection = $db->selectCollection('activity_logs');
        $cursor = $collection->find([], ['limit' => $limit, 'sort' => ['created_at' => -1]]);
        return $cursor->toArray();
    } catch (Exception $e) {
        error_log('Get activities error: ' . $e->getMessage());
        return [];
    }
}

function getActivityLogs($page = 1, $perPage = 20) {
    global $db;
    
    $offset = ($page - 1) * $perPage;
    
    try {
        $collection = $db->selectCollection('activity_logs');
        $total = $collection->countDocuments();
        
        $cursor = $collection->find([], [
            'limit' => $perPage,
            'skip' => $offset,
            'sort' => ['created_at' => -1]
        ]);
        $logs = $cursor->toArray();
        
        return [
            'logs' => $logs,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => ceil($total / $perPage)
        ];
    } catch (Exception $e) {
        error_log('Get activity logs error: ' . $e->getMessage());
        return ['logs' => [], 'total' => 0, 'totalPages' => 0];
    }
}

function clearActivityLogs($days = 30) {
    global $db;
    
    try {
        $collection = $db->selectCollection('activity_logs');
        $date = new MongoDB\BSON\UTCDateTime((time() - ($days * 86400)) * 1000);
        $result = $collection->deleteMany(['created_at' => ['$lt' => $date]]);
        return $result->getDeletedCount() > 0;
    } catch (Exception $e) {
        error_log('Clear activity logs error: ' . $e->getMessage());
        return false;
    }
}

function getUserActivities($user_id, $limit = 10) {
    global $db;
    
    try {
        $collection = $db->selectCollection('activity_logs');
        $cursor = $collection->find(
            ['user_id' => $user_id],
            ['limit' => $limit, 'sort' => ['created_at' => -1]]
        );
        return $cursor->toArray();
    } catch (Exception $e) {
        error_log('Get user activities error: ' . $e->getMessage());
        return [];
    }
}

// ============================================
// GENERAL HELPER FUNCTIONS
// ============================================
function sanitize($data) {
    if (is_array($data)) {
        return array_map('sanitize', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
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
        'pending' => 'badge-warning',
        'processing' => 'badge-info',
        'shipped' => 'badge-primary',
        'delivered' => 'badge-success',
        'cancelled' => 'badge-danger'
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

// ============================================
// DATABASE QUERY FUNCTIONS
// ============================================
function getStats() {
    global $db;
    
    try {
        $stats = [];
        
        $productsCollection = $db->selectCollection('products');
        $stats['products'] = $productsCollection->countDocuments();
        
        $ordersCollection = $db->selectCollection('orders');
        $stats['orders'] = $ordersCollection->countDocuments();
        
        $revenuePipeline = [
            ['$match' => ['status' => ['$ne' => 'cancelled']]],
            ['$group' => ['_id' => null, 'total' => ['$sum' => '$total']]]
        ];
        $revenueResult = $ordersCollection->aggregate($revenuePipeline)->toArray();
        $stats['revenue'] = isset($revenueResult[0]) ? $revenueResult[0]['total'] : 0;
        
        $usersCollection = $db->selectCollection('users');
        $stats['customers'] = $usersCollection->countDocuments(['role' => 'user']);
        
        return $stats;
    } catch (Exception $e) {
        error_log('Get stats error: ' . $e->getMessage());
        return ['products' => 0, 'orders' => 0, 'revenue' => 0, 'customers' => 0];
    }
}

function getOrders() {
    global $db;
    
    try {
        $ordersCollection = $db->selectCollection('orders');
        $usersCollection = $db->selectCollection('users');
        
        $cursor = $ordersCollection->find([], ['sort' => ['created_at' => -1]]);
        $orders = $cursor->toArray();
        
        foreach ($orders as &$order) {
            if (isset($order['user_id'])) {
                try {
                    $user = $usersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($order['user_id'])]);
                    $order['customer_name'] = $user ? $user['name'] : 'Unknown';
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

function getProducts() {
    global $db;
    
    try {
        $productsCollection = $db->selectCollection('products');
        $categoriesCollection = $db->selectCollection('categories');
        
        $cursor = $productsCollection->find([], ['sort' => ['created_at' => -1]]);
        $products = $cursor->toArray();
        
        foreach ($products as &$product) {
            if (isset($product['category_id'])) {
                try {
                    $category = $categoriesCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($product['category_id'])]);
                    $product['category_name'] = $category ? $category['name'] : 'Uncategorized';
                } catch (Exception $e) {
                    $product['category_name'] = 'Uncategorized';
                }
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

function getCustomers() {
    global $db;
    
    try {
        $collection = $db->selectCollection('users');
        $cursor = $collection->find(['role' => 'user'], ['sort' => ['created_at' => -1]]);
        $customers = $cursor->toArray();
        
        foreach ($customers as &$customer) {
            $customer['id'] = (string)$customer['_id'];
        }
        
        return $customers;
    } catch (Exception $e) {
        error_log('Get customers error: ' . $e->getMessage());
        return [];
    }
}

function getCategories() {
    global $db;
    
    try {
        $collection = $db->selectCollection('categories');
        $cursor = $collection->find([], ['sort' => ['name' => 1]]);
        $categories = $cursor->toArray();
        
        foreach ($categories as &$cat) {
            $cat['id'] = (string)$cat['_id'];
        }
        
        return $categories;
    } catch (Exception $e) {
        error_log('Get categories error: ' . $e->getMessage());
        return [];
    }
}

function getFeaturedProducts($limit = 8) {
    global $db;
    
    try {
        $featuredCollection = $db->selectCollection('featured_products');
        $productsCollection = $db->selectCollection('products');
        $categoriesCollection = $db->selectCollection('categories');
        
        $cursor = $featuredCollection->find([], ['sort' => ['display_order' => 1], 'limit' => $limit]);
        $featured = $cursor->toArray();
        
        $products = [];
        foreach ($featured as $fp) {
            try {
                $product = $productsCollection->findOne([
                    '_id' => new MongoDB\BSON\ObjectId($fp['product_id']),
                    'status' => ['$in' => ['active', null]]
                ]);
                
                if ($product) {
                    if (isset($product['category_id'])) {
                        try {
                            $category = $categoriesCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($product['category_id'])]);
                            $product['category_name'] = $category ? $category['name'] : 'Uncategorized';
                        } catch (Exception $e) {
                            $product['category_name'] = 'Uncategorized';
                        }
                    }
                    $product['id'] = (string)$product['_id'];
                    $products[] = $product;
                }
            } catch (Exception $e) {
                continue;
            }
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
        $collection = $db->selectCollection('testimonials');
        $cursor = $collection->find(
            ['status' => 'active'],
            ['limit' => $limit, 'sort' => ['display_order' => 1, 'created_at' => -1]]
        );
        return $cursor->toArray();
    } catch (Exception $e) {
        error_log('Get testimonials error: ' . $e->getMessage());
        return [];
    }
}

function getCartItems($user_id = null) {
    global $db;
    
    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }
    
    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');
        $productsCollection = $db->selectCollection('products');
        
        $filter = $user_id ? ['user_id' => $user_id] : ['session_id' => session_id()];
        $cursor = $cartCollection->find($filter);
        $cartItems = [];
        
        foreach ($cursor as $item) {
            try {
                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($item['product_id'])]);
                if ($product) {
                    $cartItems[] = [
                        'id' => (string)$item['_id'],
                        'product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        'name' => $product['name'],
                        'price' => $product['price'] instanceof MongoDB\BSON\Decimal128 ? (float)$product['price']->__toString() : (float)$product['price'],
                        'image' => $product['image'] ?? null,
                        'stock' => $product['stock'] ?? 0
                    ];
                }
            } catch (Exception $e) {
                continue;
            }
        }
        return $cartItems;
    } catch (Exception $e) {
        error_log('Get cart items error: ' . $e->getMessage());
        return [];
    }
}

function addToCart($product_id, $quantity = 1, $user_id = null) {
    global $db;
    
    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }
    
    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');
        
        if ($user_id) {
            $filter = ['user_id' => $user_id, 'product_id' => $product_id];
        } else {
            $filter = ['session_id' => session_id(), 'product_id' => $product_id];
        }
        
        $existing = $cartCollection->findOne($filter);
        
        if ($existing) {
            $cartCollection->updateOne(
                ['_id' => $existing['_id']],
                ['$inc' => ['quantity' => $quantity]]
            );
            return true;
        } else {
            $doc = $filter;
            $doc['quantity'] = $quantity;
            $doc['created_at'] = new MongoDB\BSON\UTCDateTime();
            $result = $cartCollection->insertOne($doc);
            return $result->getInsertedCount() > 0;
        }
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
        
        if ($user_id) {
            $result = $cartCollection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($item_id), 'user_id' => $user_id]);
        } else {
            $result = $cartCollection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($item_id), 'session_id' => session_id()]);
        }
        return $result->getDeletedCount() > 0;
    } catch (Exception $e) {
        error_log('Remove from cart error: ' . $e->getMessage());
        return false;
    }
}

function updateCartQuantity($item_id, $quantity, $user_id = null) {
    global $db;
    
    if ($user_id === null && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }
    
    if ($quantity <= 0) {
        return removeFromCart($item_id, $user_id);
    }
    
    try {
        $cartCollection = $db->selectCollection($user_id ? 'cart' : 'cart_items');
        $filter = ['_id' => new MongoDB\BSON\ObjectId($item_id)];
        
        if ($user_id) {
            $filter['user_id'] = $user_id;
        } else {
            $filter['session_id'] = session_id();
        }
        
        $result = $cartCollection->updateOne($filter, ['$set' => ['quantity' => $quantity]]);
        return $result->getModifiedCount() > 0;
    } catch (Exception $e) {
        error_log('Update cart quantity error: ' . $e->getMessage());
        return false;
    }
}

function getCartTotal($user_id = null) {
    $items = getCartItems($user_id);
    $total = 0;
    foreach ($items as $item) {
        $total += $item['price'] * $item['quantity'];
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
        $cartCollection = $db->selectCollection('cart');
        
        $guest_items = $cartItemsCollection->find(['session_id' => $session_id])->toArray();
        
        foreach ($guest_items as $item) {
            $existing = $cartCollection->findOne(['user_id' => $user_id, 'product_id' => $item['product_id']]);
            
            if ($existing) {
                $cartCollection->updateOne(
                    ['_id' => $existing['_id']],
                    ['$inc' => ['quantity' => $item['quantity']]]
                );
            } else {
                $cartCollection->insertOne([
                    'user_id' => $user_id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'created_at' => new MongoDB\BSON\UTCDateTime()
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

function subscribeNewsletter($email) {
    global $db;
    
    try {
        $collection = $db->selectCollection('newsletter_subscribers');
        $existing = $collection->findOne(['email' => $email]);
        
        if ($existing) {
            return ['success' => false, 'message' => 'Email already subscribed'];
        }
        
        $result = $collection->insertOne([
            'email' => $email,
            'status' => 'pending',
            'created_at' => new MongoDB\BSON\UTCDateTime()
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
?>
