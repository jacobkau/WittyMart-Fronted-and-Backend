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

$autoload_loaded = false;
foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $autoload_loaded = true;
        break;
    }
}

if (!$autoload_loaded) {
    error_log('Composer autoloader not found. Please run: composer install');
}

// ============================================
// SESSION CONFIGURATION
// ============================================
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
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
    error_log('Database connected successfully to MongoDB');
} catch (Exception $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    die('Database connection error: ' . $e->getMessage());
}

// ============================================
// APPLICATION CONFIGURATION
// ============================================
$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
$host_url = $_SERVER['HTTP_HOST'] ?? 'localhost';
define('SITE_URL', $protocol . $host_url);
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
            error_log('Cloudinary initialization error: ' . $e->getMessage());
            $cloudinary = null;
        }
    }
}

// ============================================
// SITE CONFIGURATION
// ============================================
define('BASE_URL', 'https://wittymart.onrender.com/'); 
define('BASE_PATH', $_SERVER['DOCUMENT_ROOT'] . '/');
define('UPLOAD_DIR', BASE_PATH . 'uploads/products/');
define('UPLOAD_URL', BASE_URL . 'uploads/products/');

if (!file_exists(UPLOAD_DIR)) {
    @mkdir(UPLOAD_DIR, 0777, true);
}

$no_image_path = UPLOAD_DIR . 'no-image.png';
if (!file_exists($no_image_path)) {
    if (function_exists('imagecreate')) {
        $image = imagecreate(50, 50);
        $bg = imagecolorallocate($image, 5, 87, 60);
        $text_color = imagecolorallocate($image, 255, 255, 255);
        imagestring($image, 5, 20, 15, '?', $text_color);
        imagepng($image, $no_image_path);
        imagedestroy($image);
    }
}

// ============================================
// AUTHENTICATION FUNCTIONS
// ============================================
function isLoggedIn() {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

function isAdmin() {
    return isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
}

function hasRole($role) {
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === $role;
}

function requireLogin() {
    if (!isLoggedIn()) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        header('Location: home.php');
        exit();
    }
}

function requireAdmin() {
    if (!isLoggedIn()) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        header('Location: home.php');
        exit();
    }
    
    if (!isAdmin()) {
        header('Location: welcome.php');
        exit();
    }
}

function getCurrentUser() {
    global $db;
    
    if (!isLoggedIn()) {
        return null;
    }
    
    try {
        $collection = $db->selectCollection('users');
        $user = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($_SESSION['user_id'])]);
        
        if ($user) {
            $user['id'] = (string)$user['_id'];
            return $user;
        }
        return null;
    } catch (Exception $e) {
        error_log('Get current user error: ' . $e->getMessage());
        return null;
    }
}

function logoutUser() {
    $_SESSION = array();
    
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    
    session_destroy();
}

function redirectAfterLogin() {
    if (isset($_SESSION['redirect_after_login'])) {
        $redirect = $_SESSION['redirect_after_login'];
        unset($_SESSION['redirect_after_login']);
        header('Location: ' . $redirect);
    } else {
        header('Location: welcome.php');
    }
    exit();
}

// ============================================
// HELPER FUNCTIONS
// ============================================
function logActivity($action, $details, $userId = null, $userName = null) {
    global $db;
    
    try {
        $collection = $db->selectCollection('activity_log');
        $result = $collection->insertOne([
            'user_id' => $userId ?? ($_SESSION['user_id'] ?? null),
            'user_name' => $userName ?? ($_SESSION['user_name'] ?? 'System'),
            'action' => $action,
            'details' => $details,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Log activity error: ' . $e->getMessage());
        return false;
    }
}

function getBaseUrl() {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'];
    $script_dir = dirname($_SERVER['SCRIPT_NAME']);
    $base_dir = str_replace('/admin', '', $script_dir);
    return $protocol . $host . $base_dir . '/';
}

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

// ============================================
// PRODUCT IMAGE HELPER
// ============================================
function getProductImage($image = null, $image_url = null) {
    if (!empty($image_url)) {
        return $image_url;
    }
    
    if (!empty($image)) {
        if (filter_var($image, FILTER_VALIDATE_URL)) {
            return $image;
        }
        return UPLOAD_URL . $image;
    }
    
    return UPLOAD_URL . 'no-image.png';
}

// ============================================
// SMART PICKS FUNCTIONS
// ============================================
function getSmartPicks($limit = 8) {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        $cursor = $collection->find(
            ['$or' => [['status' => 'active'], ['status' => null]]],
            [
                'limit' => $limit,
                'sort' => ['created_at' => -1, '_id' => -1]
            ]
        );
        
        $products = $cursor->toArray();
        foreach ($products as &$product) {
            $product['id'] = (string)$product['_id'];
        }
        return $products;
    } catch (Exception $e) {
        error_log('Get smart picks error: ' . $e->getMessage());
        return [];
    }
}

function getProductById($product_id) {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        $product = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($product_id)]);
        
        if ($product) {
            $product['id'] = (string)$product['_id'];
            return $product;
        }
        return null;
    } catch (Exception $e) {
        error_log('Get product by ID error: ' . $e->getMessage());
        return null;
    }
}

// ============================================
// CART FUNCTIONS
// ============================================
function getCartItems() {
    global $db;
    
    if (!isset($_SESSION['user_id'])) {
        return [];
    }
    
    try {
        $cartCollection = $db->selectCollection('cart');
        $productsCollection = $db->selectCollection('products');
        
        $cursor = $cartCollection->find(['user_id' => $_SESSION['user_id']]);
        $cartItems = [];
        
        foreach ($cursor as $cartItem) {
            try {
                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($cartItem['product_id'])]);
            } catch (Exception $e) {
                continue;
            }
            
            if ($product) {
                $cartItems[] = [
                    'id' => (string)$cartItem['_id'],
                    'product_id' => $cartItem['product_id'],
                    'quantity' => $cartItem['quantity'],
                    'name' => $product['name'],
                    'price' => $product['price'] instanceof MongoDB\BSON\Decimal128 ? (float)$product['price']->__toString() : (float)$product['price'],
                    'image' => $product['image'] ?? null,
                    'image_url' => $product['image_url'] ?? null
                ];
            }
        }
        return $cartItems;
    } catch (Exception $e) {
        error_log('Get cart items error: ' . $e->getMessage());
        return [];
    }
}

function addToCart($product_id, $quantity = 1) {
    global $db;
    
    if (!isset($_SESSION['user_id'])) {
        return false;
    }
    
    try {
        $collection = $db->selectCollection('cart');
        
        $existing = $collection->findOne([
            'user_id' => $_SESSION['user_id'],
            'product_id' => $product_id
        ]);
        
        if ($existing) {
            $collection->updateOne(
                ['_id' => $existing['_id']],
                ['$inc' => ['quantity' => $quantity]]
            );
            return true;
        } else {
            $result = $collection->insertOne([
                'user_id' => $_SESSION['user_id'],
                'product_id' => $product_id,
                'quantity' => $quantity
            ]);
            return $result->getInsertedCount() > 0;
        }
    } catch (Exception $e) {
        error_log('Add to cart error: ' . $e->getMessage());
        return false;
    }
}

// ============================================
// NEWSLETTER FUNCTIONS
// ============================================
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

// ============================================
// ADMIN PRODUCT FUNCTIONS
// ============================================
function insertProduct($name, $description, $price, $category_id, $image = null, $status = 'active') {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        $result = $collection->insertOne([
            'name' => $name,
            'description' => $description,
            'price' => (float)$price,
            'category_id' => $category_id,
            'image' => $image,
            'status' => $status,
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ]);
        return $result->getInsertedCount() > 0;
    } catch (Exception $e) {
        error_log('Insert product error: ' . $e->getMessage());
        return false;
    }
}

function updateProduct($id, $name, $description, $price, $category_id, $image = null, $status = 'active') {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        
        $updateData = [
            'name' => $name,
            'description' => $description,
            'price' => (float)$price,
            'category_id' => $category_id,
            'status' => $status,
            'updated_at' => new MongoDB\BSON\UTCDateTime()
        ];
        
        if ($image) {
            $updateData['image'] = $image;
        }
        
        $result = $collection->updateOne(
            ['_id' => new MongoDB\BSON\ObjectId($id)],
            ['$set' => $updateData]
        );
        return $result->getModifiedCount() > 0 || $result->getMatchedCount() > 0;
    } catch (Exception $e) {
        error_log('Update product error: ' . $e->getMessage());
        return false;
    }
}

function deleteProduct($id) {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        $result = $collection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
        return $result->getDeletedCount() > 0;
    } catch (Exception $e) {
        error_log('Delete product error: ' . $e->getMessage());
        return false;
    }
}

function getAllProducts($page = 1, $per_page = 20) {
    global $db;
    
    try {
        $offset = ($page - 1) * $per_page;
        $collection = $db->selectCollection('products');
        
        $cursor = $collection->find(
            [],
            [
                'limit' => $per_page,
                'skip' => $offset,
                'sort' => ['created_at' => -1]
            ]
        );
        
        $products = $cursor->toArray();
        foreach ($products as &$product) {
            $product['id'] = (string)$product['_id'];
        }
        return $products;
    } catch (Exception $e) {
        error_log('Get all products error: ' . $e->getMessage());
        return [];
    }
}

function getProductCount() {
    global $db;
    
    try {
        $collection = $db->selectCollection('products');
        return $collection->countDocuments();
    } catch (Exception $e) {
        error_log('Get product count error: ' . $e->getMessage());
        return 0;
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
?>
