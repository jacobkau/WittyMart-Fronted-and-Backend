<?php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

if (ob_get_level()) ob_clean();
ob_start();

header('Content-Type: application/json');

try {
    require_once __DIR__ . '/../../includes/config.php';
} catch (Exception $e) {
    ob_clean();
    echo json_encode(['success' => false, 'message' => 'Configuration error: ' . $e->getMessage()]);
    exit;
}

$cloudinary_helper_paths = [
    __DIR__ . '/cloudinary_helper.php',
    __DIR__ . '/../includes/cloudinary_helper.php',
    __DIR__ . '/../../includes/cloudinary_helper.php',
];
foreach ($cloudinary_helper_paths as $path) {
    if (file_exists($path)) { require_once $path; break; }
}

$action   = $_GET['action'] ?? '';
$response = ['success' => false, 'message' => 'Invalid action'];

if (!isset($_SESSION['user_id'])) {
    ob_clean();
    echo json_encode(['success' => false, 'message' => 'Unauthorized - Please login']);
    exit;
}

$admin_actions = [
    'get_product', 'add_product', 'update_product', 'delete_product',
    'get_order', 'update_order_status', 'delete_order',
    'get_customer', 'delete_customer',
    'get_category', 'add_category', 'update_category', 'delete_category',
    'get_stats', 'search_orders', 'get_admin',
    'get_product_images', 'delete_product_image',
    'admin_search_products',
];

if (in_array($action, $admin_actions, true) && !isAdmin()) {
    ob_clean();
    echo json_encode(['success' => false, 'message' => 'Admin access required']);
    exit;
}

function ajaxSafeObjectId($id) {
    try {
        if (empty($id)) return null;
        return new MongoDB\BSON\ObjectId($id);
    } catch (Exception $e) {
        return null;
    }
}

function ajaxReadInput() {
    if (!empty($_POST)) return $_POST;
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function ajaxProductToArray($product) {
    $arr = (array)$product;
    $arr['id'] = (string)$product['_id'];

    if (isset($arr['price']) && $arr['price'] instanceof MongoDB\BSON\Decimal128) {
        $arr['price'] = (float)$arr['price']->__toString();
    }

    $arr['category_name'] = 'Uncategorized';
    if (!empty($arr['category_id'])) {
        global $db;
        try {
            $cat = $db->selectCollection('categories')->findOne(
                ['_id' => new MongoDB\BSON\ObjectId($arr['category_id'])],
                ['projection' => ['name' => 1]]
            );
            if ($cat && !empty($cat['name'])) {
                $arr['category_name'] = $cat['name'];
            }
        } catch (Exception $e) {}
    }

    $arr['supplier_display_name'] = null;
    if (!empty($arr['supplier_id'])) {
        global $db;
        try {
            $sup = $db->selectCollection('suppliers')->findOne(
                ['_id' => new MongoDB\BSON\ObjectId($arr['supplier_id'])],
                ['projection' => ['name' => 1]]
            );
            if ($sup && !empty($sup['name'])) {
                $arr['supplier_display_name'] = $sup['name'];
            }
        } catch (Exception $e) {}
    }

    return $arr;
}

try {
    switch ($action) {

        case 'get_product':
            $id = trim($_GET['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid product ID']; break; }

            try {
                $product = $db->selectCollection('products')->findOne(['_id' => $objectId]);
                $response = $product
                    ? ['success' => true, 'product' => ajaxProductToArray($product)]
                    : ['success' => false, 'message' => 'Product not found'];
            } catch (Exception $e) {
                error_log('Get product error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_product_images':
            $id = trim($_GET['id'] ?? '');

            if (strlen($id) !== 24) {
                $response = ['success' => true, 'images' => []];
                break;
            }

            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) {
                $response = ['success' => true, 'images' => []];
                break;
            }

            try {
                $images = [];
                $imagesColl = $db->selectCollection('product_images');
                $productsColl = $db->selectCollection('products');

                $cursor = $imagesColl->find(
                    ['product_id' => (string)$id],
                    ['sort' => ['is_primary' => -1, 'display_order' => 1, '_id' => 1]]
                );

                foreach ($cursor as $img) {
                    $imgArr = (array)$img;
                    $imgArr['id'] = (string)$img['_id'];
                    $images[] = $imgArr;
                }

                if (empty($images)) {
                    $p = $productsColl->findOne(['_id' => $objectId]);
                    if ($p) {
                        $url = null;
                        if (!empty($p['image_url'])) {
                            $url = $p['image_url'];
                        } elseif (!empty($p['image'])) {
                            $url = (defined('UPLOAD_URL') ? UPLOAD_URL : '../uploads/products/') . $p['image'];
                        }

                        if ($url) {
                            $images[] = [
                                'id'              => '0',
                                'image_url'       => $url,
                                'image_public_id' => $p['image_public_id'] ?? null,
                                'display_order'   => 0,
                                'is_primary'      => true,
                            ];
                        }
                    }
                }

                $response = ['success' => true, 'images' => $images];
            } catch (Exception $e) {
                error_log('Get product images error: ' . $e->getMessage());
                $response = ['success' => true, 'images' => []];
            }
            break;

        case 'delete_product_image':
            $input    = ajaxReadInput();
            $image_id = trim($input['image_id'] ?? $_GET['image_id'] ?? '');
            $objectId = ajaxSafeObjectId($image_id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid image ID']; break; }

            try {
                $img = $db->selectCollection('product_images')->findOne(['_id' => $objectId]);
                if (!$img) { $response = ['success' => false, 'message' => 'Image not found']; break; }

                if (!empty($img['image_public_id']) && function_exists('deleteFromCloudinary')) {
                    deleteFromCloudinary($img['image_public_id']);
                }

                $db->selectCollection('product_images')->deleteOne(['_id' => $img['_id']]);

                if (!empty($img['is_primary']) && !empty($img['product_id'])) {
                    $next = $db->selectCollection('product_images')->findOne(
                        ['product_id' => (string)$img['product_id']],
                        ['sort' => ['display_order' => 1, '_id' => 1]]
                    );
                    if ($next) {
                        $db->selectCollection('product_images')->updateOne(
                            ['_id' => $next['_id']],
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

        case 'admin_search_products':
            $search        = trim($_GET['q'] ?? '');
            $filter_cat    = trim($_GET['category'] ?? '');
            if ($filter_cat === '0') $filter_cat = '';
            $filter_status = trim($_GET['status'] ?? '');
            $filter_stock  = trim($_GET['stock'] ?? '');
            $sort          = $_GET['sort'] ?? 'newest';
            $page          = max(1, (int)($_GET['page'] ?? 1));
            $per_page      = 12;
            $offset        = ($page - 1) * $per_page;

            switch ($sort) {
                case 'oldest':     $sortSpec = ['created_at' => 1, '_id' => 1]; break;
                case 'name':       $sortSpec = ['name' => 1, '_id' => 1]; break;
                case 'price_low':  $sortSpec = ['price' => 1, '_id' => 1]; break;
                case 'price_high': $sortSpec = ['price' => -1, '_id' => 1]; break;
                case 'stock_low':  $sortSpec = ['stock' => 1, '_id' => 1]; break;
                case 'newest':
                default:           $sortSpec = ['created_at' => -1, '_id' => -1]; break;
            }

            $and = [];
            if ($search !== '') {
                $regex = new MongoDB\BSON\Regex(preg_quote($search, '/'), 'i');
                $and[] = ['$or' => [
                    ['name'        => $regex],
                    ['description' => $regex],
                    ['sku'         => $regex],
                    ['supplier'    => $regex],
                ]];
            }
            if ($filter_cat !== '') $and[] = ['category_id' => (string)$filter_cat];
            if ($filter_status !== '') $and[] = ['status' => $filter_status];
            if ($filter_stock === 'in') $and[] = ['stock' => ['$gt' => 5]];
            elseif ($filter_stock === 'low') $and[] = ['stock' => ['$gt' => 0, '$lte' => 5]];
            elseif ($filter_stock === 'out') $and[] = ['$or' => [['stock' => null], ['stock' => ['$lte' => 0]]]];

            $filter = empty($and) ? [] : ['$and' => $and];

            try {
                $coll  = $db->selectCollection('products');
                $total = $coll->countDocuments($filter);

                $total_pages = max(1, (int)ceil($total / $per_page));
                if ($page > $total_pages) {
                    $page   = $total_pages;
                    $offset = ($page - 1) * $per_page;
                }

                $cursor = $coll->find($filter, ['sort' => $sortSpec, 'skip' => $offset, 'limit' => $per_page]);
                $rows   = iterator_to_array($cursor);

                $catNames = [];
                $supNames = [];
                $catsColl = $db->selectCollection('categories');
                $suppliersColl = $db->selectCollection('suppliers');

                $html = '';
                foreach ($rows as $product) {
                    $pArr = ajaxProductToArray($product);

                    $cid = (string)($pArr['category_id'] ?? '');
                    if ($cid !== '' && !isset($catNames[$cid])) {
                        try {
                            $cat = $catsColl->findOne(['_id' => new MongoDB\BSON\ObjectId($cid)]);
                            $catNames[$cid] = $cat['name'] ?? 'Uncategorized';
                        } catch (Exception $e) {
                            $catNames[$cid] = 'Uncategorized';
                        }
                    }
                    if ($cid !== '') $pArr['category_name'] = $catNames[$cid] ?? 'Uncategorized';

                    $sid = (string)($pArr['supplier_id'] ?? '');
                    if ($sid !== '' && !isset($supNames[$sid])) {
                        try {
                            $sup = $suppliersColl->findOne(['_id' => new MongoDB\BSON\ObjectId($sid)]);
                            $supNames[$sid] = $sup['name'] ?? null;
                        } catch (Exception $e) {
                            $supNames[$sid] = null;
                        }
                    }
                    $supplier_display = $supNames[$sid] ?? null;
                    $supplier_display = $supplier_display ?: ($pArr['supplier'] ?? '');

                    $img_src    = getProductImage($pArr['image'] ?? null, $pArr['image_url'] ?? null);
                    $is_cloud   = !empty($pArr['image_url']) && strpos($pArr['image_url'], 'cloudinary.com') !== false;
                    $stock_val  = (int)($pArr['stock'] ?? 0);
                    $status_val = $pArr['status'] ?? 'active';

                    if ($stock_val <= 0) {
                        $stock_badge = '<span class="status-badge status-inactive">0</span>';
                    } elseif ($stock_val <= 5) {
                        $stock_badge = '<span class="status-badge status-draft">' . $stock_val . '</span>';
                    } else {
                        $stock_badge = '<span class="status-badge status-active">' . $stock_val . '</span>';
                    }

                    $pid = htmlspecialchars($pArr['id'], ENT_QUOTES);
                    $html .= '<tr>'
                        . '<td>'
                        .   '<img src="' . htmlspecialchars($img_src) . '" alt="' . htmlspecialchars($pArr['name']) . '" class="product-image-thumb" onerror="this.src=\'../uploads/products/no-image.png\'">'
                        .   ($is_cloud ? '<br><span class="cloudinary-badge">Cloud</span>' : '')
                        . '</td>'
                        . '<td><strong>' . htmlspecialchars($pArr['name']) . '</strong></td>'
                        . '<td><code>' . htmlspecialchars($pArr['sku'] ?? 'N/A') . '</code></td>'
                        . '<td>Ksh ' . number_format((float)$pArr['price'], 0) . '</td>'
                        . '<td>' . $stock_badge . '</td>'
                        . '<td>' . ($supplier_display ? htmlspecialchars($supplier_display) : 'N/A') . '</td>'
                        . '<td>' . htmlspecialchars($pArr['category_name']) . '</td>'
                        . '<td><span class="status-badge status-' . htmlspecialchars($status_val) . '">' . htmlspecialchars($status_val) . '</span></td>'
                        . '<td><div class="action-buttons">'
                        .   '<button class="btn-view" onclick="viewProduct(\'' . $pid . '\')" title="View details"><i class="fas fa-eye"></i></button>'
                        .   '<button class="btn-edit" onclick="editProduct(\'' . $pid . '\')" title="Edit"><i class="fas fa-edit"></i></button>'
                        .   '<form method="POST" onsubmit="return confirm(\'Are you sure you want to delete this product?\')" style="display:inline;">'
                        .     '<input type="hidden" name="action" value="delete">'
                        .     '<input type="hidden" name="id" value="' . $pid . '">'
                        .     '<button type="submit" class="btn-delete" title="Delete"><i class="fas fa-trash"></i></button>'
                        .   '</form>'
                        . '</div></td>'
                        . '</tr>';
                }

                $response = [
                    'success'     => true,
                    'html'        => $html,
                    'total'       => $total,
                    'shown'       => count($rows),
                    'total_pages' => $total_pages,
                    'page'        => $page,
                ];
            } catch (Exception $e) {
                error_log('Admin search error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_admin':
            $id = trim($_GET['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid admin ID']; break; }

            try {
                $admin = $db->selectCollection('users')->findOne(
                    ['_id' => $objectId],
                    ['projection' => ['name' => 1, 'email' => 1, 'phone' => 1, 'role' => 1, 'status' => 1, 'created_at' => 1]]
                );

                if ($admin) {
                    $arr = (array)$admin;
                    $arr['id'] = (string)$admin['_id'];
                    $response = ['success' => true, 'admin' => $arr];
                } else {
                    $response = ['success' => false, 'message' => 'Admin not found'];
                }
            } catch (Exception $e) {
                error_log('Get admin error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'add_product':
            $input = ajaxReadInput();

            try {
                $result = $db->selectCollection('products')->insertOne([
                    'name'        => sanitize($input['name'] ?? ''),
                    'description' => sanitize($input['description'] ?? ''),
                    'price'       => floatval($input['price'] ?? 0),
                    'image'       => sanitize($input['image'] ?? ''),
                    'category_id' => (string)($input['category_id'] ?? ''),
                    'stock'       => intval($input['stock'] ?? 0),
                    'status'      => 'active',
                    'created_at'  => new MongoDB\BSON\UTCDateTime(),
                ]);

                if ($result->getInsertedCount() > 0) {
                    logActivity('add_product', 'Product added: ' . ($input['name'] ?? ''));
                    $response = [
                        'success' => true,
                        'message' => 'Product added successfully',
                        'id'      => (string)$result->getInsertedId(),
                    ];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to add product'];
                }
            } catch (Exception $e) {
                error_log('Add product error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'update_product':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid product ID']; break; }

            try {
                $res = $db->selectCollection('products')->updateOne(
                    ['_id' => $objectId],
                    ['$set' => [
                        'name'        => sanitize($input['name'] ?? ''),
                        'description' => sanitize($input['description'] ?? ''),
                        'price'       => floatval($input['price'] ?? 0),
                        'image'       => sanitize($input['image'] ?? ''),
                        'category_id' => (string)($input['category_id'] ?? ''),
                        'stock'       => intval($input['stock'] ?? 0),
                        'updated_at'  => new MongoDB\BSON\UTCDateTime(),
                    ]]
                );
                if ($res->getMatchedCount() > 0) {
                    logActivity('update_product', 'Product updated: ' . ($input['name'] ?? ''));
                }
                $response = ($res->getMatchedCount() > 0)
                    ? ['success' => true, 'message' => 'Product updated successfully']
                    : ['success' => false, 'message' => 'Failed to update product'];
            } catch (Exception $e) {
                error_log('Update product error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'delete_product':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid product ID']; break; }

            try {
                $res = $db->selectCollection('products')->deleteOne(['_id' => $objectId]);
                if ($res->getDeletedCount() > 0) {
                    logActivity('delete_product', 'Product deleted: ' . $id);
                    $response = ['success' => true, 'message' => 'Product deleted successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Product not found'];
                }
            } catch (Exception $e) {
                error_log('Delete product error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        /* ============================================================
           get_order — now includes product image + image_url per item
           ============================================================ */
        case 'get_order':
            $id = trim($_GET['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid order ID']; break; }

            try {
                $order = $db->selectCollection('orders')->findOne(['_id' => $objectId]);
                if ($order) {
                    $orderArr = (array)$order;
                    $orderArr['id'] = (string)$order['_id'];

                    if (isset($orderArr['total']) && $orderArr['total'] instanceof MongoDB\BSON\Decimal128) {
                        $orderArr['total'] = (float)$orderArr['total']->__toString();
                    }

                    $orderArr['customer_name'] = '';
                    if (!empty($order['user_id'])) {
                        try {
                            $customer = $db->selectCollection('users')->findOne(
                                ['_id' => new MongoDB\BSON\ObjectId($order['user_id'])],
                                ['projection' => ['name' => 1, 'email' => 1]]
                            );
                            if ($customer) {
                                $orderArr['customer_name']  = $customer['name'] ?? '';
                                $orderArr['customer_email'] = $customer['email'] ?? '';
                            }
                        } catch (Exception $e) {}
                    }

                    $items = [];
                    $productsColl = $db->selectCollection('products');
                    $cursor = $db->selectCollection('order_items')->find(['order_id' => (string)$order['_id']]);
                    foreach ($cursor as $it) {
                        $itArr = (array)$it;
                        $itArr['id'] = (string)$it['_id'];

                        if (isset($itArr['price']) && $itArr['price'] instanceof MongoDB\BSON\Decimal128) {
                            $itArr['price'] = (float)$itArr['price']->__toString();
                        }
                        if (isset($itArr['total']) && $itArr['total'] instanceof MongoDB\BSON\Decimal128) {
                            $itArr['total'] = (float)$itArr['total']->__toString();
                        }

                        // Enrich with product image
                        $itArr['image']     = null;
                        $itArr['image_url'] = null;
                        if (!empty($it['product_id'])) {
                            try {
                                $p = $productsColl->findOne(
                                    ['_id' => new MongoDB\BSON\ObjectId($it['product_id'])],
                                    ['projection' => ['image' => 1, 'image_url' => 1, 'name' => 1]]
                                );
                                if ($p) {
                                    $itArr['image']     = $p['image'] ?? null;
                                    $itArr['image_url'] = $p['image_url'] ?? null;
                                    if (empty($itArr['product_name'])) {
                                        $itArr['product_name'] = $p['name'] ?? '';
                                    }
                                }
                            } catch (Exception $e) {}
                        }

                        // Compute a displayable URL for the browser
                        if (!empty($itArr['image_url'])) {
                            $itArr['display_image'] = $itArr['image_url'];
                        } elseif (!empty($itArr['image'])) {
                            $itArr['display_image'] = '../uploads/products/' . ltrim($itArr['image'], '/');
                        } else {
                            $itArr['display_image'] = '../uploads/products/no-image.png';
                        }

                        $items[] = $itArr;
                    }

                    $response = ['success' => true, 'order' => $orderArr, 'items' => $items];
                } else {
                    $response = ['success' => false, 'message' => 'Order not found'];
                }
            } catch (Exception $e) {
                error_log('Get order error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'update_order_status':
            $input  = ajaxReadInput();
            $id     = trim($input['id'] ?? '');
            $status = sanitize($input['status'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId || !$status) { $response = ['success' => false, 'message' => 'Invalid data']; break; }

            try {
                $res = $db->selectCollection('orders')->updateOne(
                    ['_id' => $objectId],
                    ['$set' => ['status' => $status, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
                );
                if ($res->getMatchedCount() > 0) {
                    logActivity('update_order', 'Order status set to ' . $status . ' for ' . $id);
                }
                $response = ($res->getMatchedCount() > 0)
                    ? ['success' => true, 'message' => 'Order status updated successfully']
                    : ['success' => false, 'message' => 'Failed to update order status'];
            } catch (Exception $e) {
                error_log('Update order status error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'delete_order':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid order ID']; break; }

            try {
                $db->selectCollection('order_items')->deleteMany(['order_id' => (string)$id]);
                $res = $db->selectCollection('orders')->deleteOne(['_id' => $objectId]);

                if ($res->getDeletedCount() > 0) {
                    logActivity('delete_order', 'Order deleted: ' . $id);
                    $response = ['success' => true, 'message' => 'Order deleted successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to delete order'];
                }
            } catch (Exception $e) {
                error_log('Delete order error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_customer':
            $id = trim($_GET['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid customer ID']; break; }

            try {
                $customer = $db->selectCollection('users')->findOne([
                    '_id'  => $objectId,
                    'role' => 'user',
                ]);

                if ($customer) {
                    $arr = (array)$customer;
                    $arr['id'] = (string)$customer['_id'];
                    unset($arr['password']);
                    $response = ['success' => true, 'customer' => $arr];
                } else {
                    $response = ['success' => false, 'message' => 'Customer not found'];
                }
            } catch (Exception $e) {
                error_log('Get customer error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'delete_customer':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid customer ID']; break; }

            try {
                $res = $db->selectCollection('users')->deleteOne([
                    '_id'  => $objectId,
                    'role' => 'user',
                ]);
                if ($res->getDeletedCount() > 0) {
                    logActivity('delete_customer', 'Customer deleted: ' . $id);
                    $response = ['success' => true, 'message' => 'Customer deleted successfully'];
                } else {
                    $response = ['success' => false, 'message' => 'Customer not found or cannot be deleted'];
                }
            } catch (Exception $e) {
                error_log('Delete customer error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_category':
            $id = trim($_GET['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid category ID']; break; }

            try {
                $category = $db->selectCollection('categories')->findOne(['_id' => $objectId]);
                if ($category) {
                    $arr = (array)$category;
                    $arr['id'] = (string)$category['_id'];
                    $response = ['success' => true, 'category' => $arr];
                } else {
                    $response = ['success' => false, 'message' => 'Category not found'];
                }
            } catch (Exception $e) {
                error_log('Get category error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'add_category':
            $input = ajaxReadInput();
            $name  = sanitize($input['name'] ?? '');
            if (!$name) { $response = ['success' => false, 'message' => 'Category name is required']; break; }

            try {
                $slug   = generateSlug($name);
                $result = $db->selectCollection('categories')->insertOne([
                    'name'       => $name,
                    'slug'       => $slug,
                    'created_at' => new MongoDB\BSON\UTCDateTime(),
                ]);

                if ($result->getInsertedCount() > 0) {
                    logActivity('add_category', 'Category added: ' . $name);
                    $response = [
                        'success' => true,
                        'message' => 'Category added successfully',
                        'id'      => (string)$result->getInsertedId(),
                    ];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to add category'];
                }
            } catch (Exception $e) {
                error_log('Add category error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'update_category':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $name  = sanitize($input['name'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId || !$name) { $response = ['success' => false, 'message' => 'Invalid data']; break; }

            try {
                $slug = generateSlug($name);
                $res  = $db->selectCollection('categories')->updateOne(
                    ['_id' => $objectId],
                    ['$set' => ['name' => $name, 'slug' => $slug, 'updated_at' => new MongoDB\BSON\UTCDateTime()]]
                );
                $response = ($res->getMatchedCount() > 0)
                    ? ['success' => true, 'message' => 'Category updated successfully']
                    : ['success' => false, 'message' => 'Failed to update category'];
            } catch (Exception $e) {
                error_log('Update category error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'delete_category':
            $input = ajaxReadInput();
            $id    = trim($input['id'] ?? '');
            $objectId = ajaxSafeObjectId($id);
            if (!$objectId) { $response = ['success' => false, 'message' => 'Invalid category ID']; break; }

            try {
                $count = $db->selectCollection('products')->countDocuments(['category_id' => (string)$id]);
                if ($count > 0) {
                    $response = ['success' => false, 'message' => 'Cannot delete category with products. Move products first.'];
                    break;
                }

                $res = $db->selectCollection('categories')->deleteOne(['_id' => $objectId]);
                $response = ($res->getDeletedCount() > 0)
                    ? ['success' => true, 'message' => 'Category deleted successfully']
                    : ['success' => false, 'message' => 'Failed to delete category'];
            } catch (Exception $e) {
                error_log('Delete category error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'get_stats':
            try {
                $stats = [
                    'products'       => $db->selectCollection('products')->countDocuments(),
                    'orders'         => $db->selectCollection('orders')->countDocuments(),
                    'customers'      => $db->selectCollection('users')->countDocuments(['role' => 'user']),
                    'pending_orders' => $db->selectCollection('orders')->countDocuments(['status' => 'pending']),
                ];

                $revenue = 0.0;
                $cursor = $db->selectCollection('orders')->aggregate([
                    ['$match' => ['status' => ['$ne' => 'cancelled']]],
                    ['$group' => ['_id' => null, 'sum' => ['$sum' => '$total']]],
                ]);
                foreach ($cursor as $r) {
                    $v = $r['sum'] ?? 0;
                    if ($v instanceof MongoDB\BSON\Decimal128) $v = (float)$v->__toString();
                    $revenue = (float)$v;
                }
                $stats['revenue'] = $revenue;

                $response = ['success' => true, 'stats' => $stats];
            } catch (Exception $e) {
                error_log('Get stats error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
            }
            break;

        case 'search_products':
            $query = sanitize($_GET['q'] ?? '');

            if (strlen($query) < 2) {
                $response = ['success' => true, 'products' => []];
                break;
            }

            try {
                $regex  = new MongoDB\BSON\Regex(preg_quote($query, '/'), 'i');
                $cursor = $db->selectCollection('products')->find(
                    ['$or' => [['name' => $regex], ['description' => $regex]]],
                    ['limit' => 10]
                );

                $products = [];
                foreach ($cursor as $p) {
                    $arr = (array)$p;
                    $arr['id'] = (string)$p['_id'];
                    if (isset($arr['price']) && $arr['price'] instanceof MongoDB\BSON\Decimal128) {
                        $arr['price'] = (float)$arr['price']->__toString();
                    }
                    $products[] = $arr;
                }

                $response = ['success' => true, 'products' => $products];
            } catch (Exception $e) {
                error_log('Search products error: ' . $e->getMessage());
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
                $regex = new MongoDB\BSON\Regex(preg_quote($query, '/'), 'i');

                $matchingUserIds = [];
                $ucursor = $db->selectCollection('users')->find(
                    ['name' => $regex],
                    ['projection' => ['_id' => 1], 'limit' => 20]
                );
                foreach ($ucursor as $u) { $matchingUserIds[] = (string)$u['_id']; }

                $or = [
                    ['order_number' => $regex],
                    ['status'       => $regex],
                ];
                if (!empty($matchingUserIds)) {
                    $or[] = ['user_id' => ['$in' => $matchingUserIds]];
                }

                $cursor = $db->selectCollection('orders')->find(['$or' => $or], ['limit' => 10]);

                $orders = [];
                foreach ($cursor as $o) {
                    $oArr = (array)$o;
                    $oArr['id'] = (string)$o['_id'];

                    $oArr['customer_name'] = '';
                    if (!empty($o['user_id'])) {
                        try {
                            $customer = $db->selectCollection('users')->findOne(
                                ['_id' => new MongoDB\BSON\ObjectId($o['user_id'])],
                                ['projection' => ['name' => 1]]
                            );
                            if ($customer) $oArr['customer_name'] = $customer['name'] ?? '';
                        } catch (Exception $e) {}
                    }
                    $orders[] = $oArr;
                }

                $response = ['success' => true, 'orders' => $orders];
            } catch (Exception $e) {
                error_log('Search orders error: ' . $e->getMessage());
                $response = ['success' => false, 'message' => 'Database error'];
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
