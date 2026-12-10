<?php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

if (ob_get_level()) {
    ob_clean();
}
ob_start();

header('Content-Type: application/json');

try {
    require_once 'config.php';
} catch (Exception $e) {
    ob_clean();
    echo json_encode(['success' => false, 'message' => 'Configuration error: ' . $e->getMessage()]);
    exit;
}

if (file_exists(__DIR__ . '/cloudinary_helper.php')) {
    require_once __DIR__ . '/cloudinary_helper.php';
} elseif (file_exists(__DIR__ . '/../includes/cloudinary_helper.php')) {
    require_once __DIR__ . '/../includes/cloudinary_helper.php';
}

$action = $_GET['action'] ?? '';
$response = ['success' => false, 'message' => 'Invalid action'];

$admin_actions = [
    'get_order', 'get_customer', 'update_status',
    'get_product', 'get_stats', 'search_orders',
    'get_product_images', 'delete_product_image',
];

if (in_array($action, $admin_actions)) {
    if (!isAdmin()) {
        ob_clean();
        echo json_encode(['success' => false, 'message' => 'Unauthorized - Admin access required']);
        exit;
    }
}

try {
    switch ($action) {

        case 'search_products':
            $query = sanitize($_GET['q'] ?? '');
            if (strlen($query) < 2) {
                $response = ['success' => true, 'products' => []];
                break;
            }
            
            try {
                $productsCollection = $db->selectCollection('products');
                $regex = new MongoDB\BSON\Regex($query, 'i');
                
                $cursor = $productsCollection->find(
                    [
                        '$or' => [
                            ['name' => $regex],
                            ['description' => $regex]
                        ],
                        '$or' => [
                            ['status' => 'active'],
                            ['status' => null]
                        ]
                    ],
                    ['limit' => 10]
                );
                
                $products = $cursor->toArray();
                foreach ($products as &$product) {
                    $product['id'] = (string)$product['_id'];
                }
                
                $response = ['success' => true, 'products' => $products];
            } catch (Exception $e) {
                error_log('Search products error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_product':
            $id = $_GET['id'] ?? '';
            if (!$id) {
                $response = ['success' => false, 'message' => 'Invalid product ID'];
                break;
            }
            try {
                $productsCollection = $db->selectCollection('products');
                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
                
                if ($product) {
                    $product['id'] = (string)$product['_id'];
                    $response = ['success' => true, 'product' => $product];
                } else {
                    $response = ['success' => false, 'message' => 'Product not found'];
                }
            } catch (Exception $e) {
                error_log('Get product error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_product_images':
            $id = $_GET['id'] ?? '';
            if (!$id) {
                $response = ['success' => false, 'message' => 'Invalid product ID'];
                break;
            }
            try {
                $imagesCollection = $db->selectCollection('product_images');
                
                $cursor = $imagesCollection->find(
                    ['product_id' => $id],
                    ['sort' => ['is_primary' => -1, 'display_order' => 1, '_id' => 1]]
                );
                
                $images = $cursor->toArray();
                foreach ($images as &$image) {
                    $image['id'] = (string)$image['_id'];
                }
                
                $response = ['success' => true, 'images' => $images];
            } catch (Exception $e) {
                error_log('Get product images error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'delete_product_image':
            $image_id = $_POST['image_id'] ?? $_GET['image_id'] ?? '';
            if (!$image_id) {
                $response = ['success' => false, 'message' => 'Invalid image ID'];
                break;
            }
            try {
                $imagesCollection = $db->selectCollection('product_images');
                
                $img = $imagesCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($image_id)]);
                
                if (!$img) {
                    $response = ['success' => false, 'message' => 'Image not found'];
                    break;
                }
                
                if (!empty($img['image_public_id']) && function_exists('deleteFromCloudinary')) {
                    deleteFromCloudinary($img['image_public_id']);
                }
                
                $imagesCollection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($image_id)]);
                
                if (!empty($img['is_primary'])) {
                    $nextImage = $imagesCollection->findOne(
                        ['product_id' => $img['product_id']],
                        ['sort' => ['display_order' => 1, '_id' => 1]]
                    );
                    
                    if ($nextImage) {
                        $imagesCollection->updateOne(
                            ['_id' => $nextImage['_id']],
                            ['$set' => ['is_primary' => true]]
                        );
                    }
                }
                
                $response = ['success' => true, 'message' => 'Image deleted'];
            } catch (Exception $e) {
                error_log('Delete product image error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_order':
            $id = $_GET['id'] ?? '';
            if (!$id) {
                $response = ['success' => false, 'message' => 'Invalid order ID'];
                break;
            }
            try {
                $ordersCollection = $db->selectCollection('orders');
                $usersCollection = $db->selectCollection('users');
                $orderItemsCollection = $db->selectCollection('order_items');
                $productsCollection = $db->selectCollection('products');
                
                $order = $ordersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
                
                if ($order) {
                    $order['id'] = (string)$order['_id'];
                    
                    if (isset($order['user_id'])) {
                        try {
                            $user = $usersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($order['user_id'])]);
                            $order['customer_name'] = $user ? $user['name'] : 'Unknown';
                            $order['customer_email'] = $user ? $user['email'] : '';
                        } catch (Exception $e) {
                            $order['customer_name'] = 'Unknown';
                            $order['customer_email'] = '';
                        }
                    }
                    
                    $itemsCursor = $orderItemsCollection->find(['order_id' => (string)$order['_id']]);
                    $items = $itemsCursor->toArray();
                    
                    foreach ($items as &$item) {
                        $item['id'] = (string)$item['_id'];
                        if (isset($item['product_id'])) {
                            try {
                                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($item['product_id'])]);
                                $item['product_name'] = $product ? $product['name'] : 'Unknown Product';
                            } catch (Exception $e) {
                                $item['product_name'] = 'Unknown Product';
                            }
                        }
                    }
                    
                    $response = ['success' => true, 'order' => $order, 'items' => $items];
                } else {
                    $response = ['success' => false, 'message' => 'Order not found'];
                }
            } catch (Exception $e) {
                error_log('Get order error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_customer':
            $id = $_GET['id'] ?? '';
            if (!$id) {
                $response = ['success' => false, 'message' => 'Invalid customer ID'];
                break;
            }
            try {
                $usersCollection = $db->selectCollection('users');
                $ordersCollection = $db->selectCollection('orders');
                
                $customer = $usersCollection->findOne([
                    '_id' => new MongoDB\BSON\ObjectId($id),
                    'role' => 'user'
                ]);
                
                if ($customer) {
                    $customer['id'] = (string)$customer['_id'];
                    
                    $pipeline = [
                        ['$match' => ['user_id' => $id]],
                        ['$group' => [
                            '_id' => null,
                            'order_count' => ['$sum' => 1],
                            'total_spent' => ['$sum' => '$total']
                        ]]
                    ];
                    
                    $statsResult = $ordersCollection->aggregate($pipeline)->toArray();
                    $stats = isset($statsResult[0]) ? $statsResult[0] : ['order_count' => 0, 'total_spent' => 0];
                    
                    $response = [
                        'success'      => true,
                        'customer'     => $customer,
                        'order_count'  => $stats['order_count'],
                        'total_spent'  => $stats['total_spent'],
                    ];
                } else {
                    $response = ['success' => false, 'message' => 'Customer not found'];
                }
            } catch (Exception $e) {
                error_log('Get customer error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'update_status':
            $input  = json_decode(file_get_contents('php://input'), true);
            $id     = $input['id'] ?? '';
            $status = sanitize($input['status'] ?? '');
            
            if (!$id || !$status) {
                $response = ['success' => false, 'message' => 'Invalid data'];
                break;
            }
            try {
                $ordersCollection = $db->selectCollection('orders');
                
                $result = $ordersCollection->updateOne(
                    ['_id' => new MongoDB\BSON\ObjectId($id)],
                    ['$set' => ['status' => $status, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
                );
                
                if ($result->getModifiedCount() > 0 || $result->getMatchedCount() > 0) {
                    logActivity('update_order_status',
                        'Updated order #' . $id . ' status to: ' . $status,
                        $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null);
                    $response = ['success' => true, 'message' => 'Order status updated'];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to update status'];
                }
            } catch (Exception $e) {
                error_log('Update status error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'search_orders':
            $query = sanitize($_GET['q'] ?? '');
            if (strlen($query) < 2) {
                $response = ['success' => true, 'orders' => []];
                break;
            }
            try {
                $ordersCollection = $db->selectCollection('orders');
                $usersCollection = $db->selectCollection('users');
                $regex = new MongoDB\BSON\Regex($query, 'i');
                
                $cursor = $ordersCollection->find(
                    [
                        '$or' => [
                            ['order_number' => $regex],
                            ['status' => $regex]
                        ]
                    ],
                    ['limit' => 10]
                );
                
                $orders = $cursor->toArray();
                
                foreach ($orders as &$order) {
                    $order['id'] = (string)$order['_id'];
                    if (isset($order['user_id'])) {
                        try {
                            $user = $usersCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($order['user_id'])]);
                            $order['customer_name'] = $user ? $user['name'] : 'Unknown';
                        } catch (Exception $e) {
                            $order['customer_name'] = 'Unknown';
                        }
                    }
                }
                
                $response = ['success' => true, 'orders' => $orders];
            } catch (Exception $e) {
                error_log('Search orders error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_stats':
            try {
                $stats = [];
                $productsCollection = $db->selectCollection('products');
                $ordersCollection = $db->selectCollection('orders');
                $usersCollection = $db->selectCollection('users');
                
                $stats['products'] = $productsCollection->countDocuments();
                $stats['orders'] = $ordersCollection->countDocuments();
                
                $revenuePipeline = [
                    ['$match' => ['status' => ['$ne' => 'cancelled']]],
                    ['$group' => ['_id' => null, 'total' => ['$sum' => '$total']]]
                ];
                $revenueResult = $ordersCollection->aggregate($revenuePipeline)->toArray();
                $stats['revenue'] = isset($revenueResult[0]) ? $revenueResult[0]['total'] : 0;
                
                $stats['customers'] = $usersCollection->countDocuments(['role' => 'user']);
                $stats['pending_orders'] = $ordersCollection->countDocuments(['status' => 'pending']);
                
                $response = ['success' => true, 'stats' => $stats];
            } catch (Exception $e) {
                error_log('Get stats error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'add_to_cart':
            if (!isLoggedIn()) {
                $response = ['success' => false, 'message' => 'Please login first'];
                break;
            }
            
            $input = null;
            if (empty($_POST)) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            } else {
                $input = $_POST;
            }
            
            $product_id = $input['product_id'] ?? '';
            $quantity   = intval($input['quantity'] ?? 1);
            
            if (!$product_id || $quantity <= 0) {
                $response = ['success' => false, 'message' => 'Invalid product data'];
                break;
            }
            
            try {
                $productsCollection = $db->selectCollection('products');
                $cartCollection = $db->selectCollection('cart');
                
                $product = $productsCollection->findOne(['_id' => new MongoDB\BSON\ObjectId($product_id)]);
                
                if (!$product) {
                    $response = ['success' => false, 'message' => 'Product not found'];
                    break;
                }
                
                $stock = isset($product['stock']) ? intval($product['stock']) : 0;
                if ($stock < $quantity) {
                    $response = ['success' => false, 'message' => 'Not enough stock available'];
                    break;
                }
                
                $user_id = $_SESSION['user_id'];
                
                $existing = $cartCollection->findOne([
                    'user_id' => $user_id,
                    'product_id' => $product_id
                ]);
                
                if ($existing) {
                    $cartCollection->updateOne(
                        ['_id' => $existing['_id']],
                        ['$inc' => ['quantity' => $quantity]]
                    );
                } else {
                    $cartCollection->insertOne([
                        'user_id' => $user_id,
                        'product_id' => $product_id,
                        'quantity' => $quantity,
                        'created_at' => new MongoDB\BSON\UTCDateTime()
                    ]);
                }
                
                $cartCountPipeline = [
                    ['$match' => ['user_id' => $user_id]],
                    ['$group' => ['_id' => null, 'total' => ['$sum' => '$quantity']]]
                ];
                $cartResult = $cartCollection->aggregate($cartCountPipeline)->toArray();
                $cart_count = isset($cartResult[0]) ? (int)$cartResult[0]['total'] : 0;
                
                $response = [
                    'success'    => true,
                    'message'    => 'Product added to cart',
                    'cart_count' => $cart_count,
                ];
            } catch (Exception $e) {
                error_log('Add to cart error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_cart_count':
            if (!isLoggedIn()) {
                $response = ['success' => true, 'count' => 0];
                break;
            }
            try {
                $cartCollection = $db->selectCollection('cart');
                $user_id = $_SESSION['user_id'];
                
                $pipeline = [
                    ['$match' => ['user_id' => $user_id]],
                    ['$group' => ['_id' => null, 'total' => ['$sum' => '$quantity']]]
                ];
                
                $result = $cartCollection->aggregate($pipeline)->toArray();
                $count = isset($result[0]) ? (int)$result[0]['total'] : 0;
                
                $response = ['success' => true, 'count' => $count];
            } catch (Exception $e) {
                error_log('Get cart count error: ' . $e->getMessage());
                $response = ['success' => true, 'count' => 0];
            }
            break;

        default:
            $response = ['success' => false, 'message' => 'Action not found'];
    }
} catch (Exception $e) {
    error_log('AJAX Error: ' . $e->getMessage());
    $response = ['success' => false, 'message' => 'Server error: ' . $e->getMessage()];
}

ob_clean();
echo json_encode($response);
exit;
