<?php
require_once 'includes/config.php';

$category_id = trim($_GET['id'] ?? '');
$category_slug = trim($_GET['slug'] ?? '');

$category = null;
try {
    $categoriesColl = $db->selectCollection('categories');
    if ($category_id !== '' && strlen($category_id) === 24) {
        $category = $categoriesColl->findOne(['_id' => new MongoDB\BSON\ObjectId($category_id)]);
    }
    if (!$category && $category_slug !== '') {
        $category = $categoriesColl->findOne(['slug' => $category_slug]);
    }
} catch (Exception $e) {
    error_log('Category lookup error: ' . $e->getMessage());
}

if (!$category) {
    http_response_code(404);
    $page_title = 'Category Not Found';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Category Not Found - WittyMart</title>
        <link rel="stylesheet" href="style.css">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    </head>
    <body>
        <?php include "header.php"; ?>
        <?php include "sidebar.php"; ?>
        <main style="text-align:center; padding:80px 20px;">
            <i class="fas fa-folder-open" style="font-size:64px; color:#ccc; margin-bottom:20px;"></i>
            <h1>Category Not Found</h1>
            <p style="color:#666; margin:10px 0 20px;">The category you are looking for does not exist or has been removed.</p>
            <a href="index.php" style="display:inline-block; padding:10px 25px; background:#05573c; color:#fff; border-radius:6px; text-decoration:none; font-weight:600;">Back to Home</a>
        </main>
        <?php include "footer.php"; ?>
    </body>
    </html>
    <?php
    exit();
}

$category_name = $category['name'] ?? 'Category';
$category_id_str = (string)$category['_id'];

$search = trim($_GET['q'] ?? '');
$sort   = $_GET['sort'] ?? 'newest';
$page   = max(1, intval($_GET['page'] ?? 1));
$per_page = 12;
$offset = ($page - 1) * $per_page;

switch ($sort) {
    case 'oldest':     $sortSpec = ['created_at' => 1];  break;
    case 'name':       $sortSpec = ['name' => 1];        break;
    case 'price_low':  $sortSpec = ['price' => 1];       break;
    case 'price_high': $sortSpec = ['price' => -1];      break;
    case 'stock_low':  $sortSpec = ['stock' => 1];       break;
    case 'newest':
    default:           $sortSpec = ['created_at' => -1]; break;
}

$and = [
    ['category_id' => $category_id_str],
    ['$or' => [['status' => 'active'], ['status' => null]]],
];

if ($search !== '') {
    $regex = new MongoDB\BSON\Regex(preg_quote($search, '/'), 'i');
    $and[] = ['$or' => [
        ['name'        => $regex],
        ['description' => $regex],
        ['sku'         => $regex],
        ['supplier'    => $regex],
    ]];
}

$filter = ['$and' => $and];

$productsColl = $db->selectCollection('products');
$total_products = $productsColl->countDocuments($filter);
$total_pages    = max(1, (int)ceil($total_products / $per_page));
if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $per_page; }

$products = [];
try {
    $cursor = $productsColl->find($filter, ['sort' => $sortSpec, 'skip' => $offset, 'limit' => $per_page]);
    foreach ($cursor as $p) {
        $arr = (array)$p;
        $arr['id'] = (string)$p['_id'];
        $arr['price'] = ($arr['price'] instanceof MongoDB\BSON\Decimal128)
            ? (float)$arr['price']->__toString()
            : (float)($arr['price'] ?? 0);
        $arr['category_name'] = $category_name;
        $products[] = $arr;
    }
} catch (Exception $e) {
    error_log('Category products error: ' . $e->getMessage());
    $products = [];
}

$isLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);

$wishlistIds = [];
if ($isLoggedIn) {
    try {
        $cursor = $db->selectCollection('wishlist')->find(['user_id' => $_SESSION['user_id']]);
        foreach ($cursor as $w) {
            if (!empty($w['product_id'])) $wishlistIds[] = (string)$w['product_id'];
        }
    } catch (Exception $e) {
        error_log('Wishlist error: ' . $e->getMessage());
    }
}

$cartQuantities = [];
if ($isLoggedIn) {
    try {
        $cursor = $db->selectCollection('cart')->find(['user_id' => $_SESSION['user_id']]);
        foreach ($cursor as $row) {
            $pid = (string)($row['product_id'] ?? '');
            if ($pid !== '') $cartQuantities[$pid] = intval($row['quantity'] ?? 0);
        }
    } catch (Exception $e) {
        error_log('Cart quantities error: ' . $e->getMessage());
    }
}

function renderCategoryProductCard($product, $wishlistIds, $cartQuantities) {
    $pid = $product['id'];
    $in_wishlist = in_array($pid, $wishlistIds);
    $cart_qty = intval($cartQuantities[$pid] ?? 0);
    $in_cart = $cart_qty > 0;
    $stock_val = intval($product['stock'] ?? 0);
    $is_cloudinary = !empty($product['image_url']) && strpos($product['image_url'], 'cloudinary.com') !== false;
    ?>
    <div class="product" data-product-id="<?php echo htmlspecialchars($pid); ?>">
        <div class="product-image-container">
            <button class="wishlist-btn <?php echo $in_wishlist ? 'active' : ''; ?>"
                    data-product-id="<?php echo htmlspecialchars($pid); ?>"
                    data-product-name="<?php echo htmlspecialchars($product['name']); ?>"
                    title="<?php echo $in_wishlist ? 'Remove from wishlist' : 'Add to wishlist'; ?>"
                    aria-label="Toggle wishlist">
                <i class="<?php echo $in_wishlist ? 'fas' : 'far'; ?> fa-heart"></i>
            </button>

            <a href="product.php?id=<?php echo urlencode($pid); ?>" class="product-link">
                <img src="<?php echo htmlspecialchars(getProductImage($product['image'] ?? null, $product['image_url'] ?? null)); ?>"
                     alt="<?php echo htmlspecialchars($product['name']); ?>"
                     onerror="this.src='uploads/products/no-image.png'">
            </a>

            <?php if ($is_cloudinary): ?>
                <span class="cloudinary-badge"><i class="fas fa-cloud"></i> Cloud</span>
            <?php endif; ?>
        </div>

        <a href="product.php?id=<?php echo urlencode($pid); ?>" class="product-link">
            <h3><?php echo htmlspecialchars($product['name']); ?></h3>
        </a>
        <p><?php echo htmlspecialchars(substr($product['description'] ?? '', 0, 60)); ?>...</p>
        <span class="price">Ksh <?php echo number_format($product['price'], 0); ?></span>
        <span class="stock-badge <?php echo $stock_val > 0 ? 'in-stock' : 'out-of-stock'; ?>">
            <?php echo $stock_val > 0 ? 'In Stock' : 'Out of Stock'; ?>
        </span>

        <div class="product-actions" data-product-id="<?php echo htmlspecialchars($pid); ?>">
            <?php if ($stock_val <= 0): ?>
                <button class="add-to-cart" disabled>
                    <i class="fas fa-times-circle"></i> Out of Stock
                </button>
            <?php elseif ($in_cart): ?>
                <span class="in-cart-pill" title="Item is in your cart">
                    <i class="fas fa-check-circle"></i>
                    In Cart
                    <span class="qty-badge"><?php echo $cart_qty; ?></span>
                </span>

                <button type="button"
                        class="add-more-btn"
                        data-product-id="<?php echo htmlspecialchars($pid); ?>"
                        data-product-name="<?php echo htmlspecialchars($product['name']); ?>"
                        title="Add one more to cart">
                    <i class="fas fa-plus"></i>
                </button>
            <?php else: ?>
                <button class="add-to-cart"
                        data-product-id="<?php echo htmlspecialchars($pid); ?>"
                        data-product-name="<?php echo htmlspecialchars($product['name']); ?>">
                    <i class="fas fa-shopping-cart"></i> Add to Cart
                </button>
            <?php endif; ?>

            <button class="add-to-wishlist-inline <?php echo $in_wishlist ? 'active' : ''; ?>"
                    data-product-id="<?php echo htmlspecialchars($pid); ?>"
                    data-product-name="<?php echo htmlspecialchars($product['name']); ?>"
                    title="<?php echo $in_wishlist ? 'Remove from wishlist' : 'Add to wishlist'; ?>"
                    aria-label="Toggle wishlist">
                <i class="<?php echo $in_wishlist ? 'fas' : 'far'; ?> fa-heart"></i>
            </button>
        </div>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($category_name); ?> - WittyMart</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .category-header {
            background: linear-gradient(135deg, #05573c, #0a7a54);
            color: #fff;
            padding: 30px 20px;
            border-radius: 12px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .category-header h1 {
            margin: 0;
            font-size: 26px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .category-header .breadcrumbs {
            font-size: 13px;
            opacity: 0.9;
            margin-top: 6px;
        }
        .category-header .breadcrumbs a {
            color: #fff;
            text-decoration: underline;
        }
        .category-toolbar {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
            margin-bottom: 20px;
            background: #fff;
            padding: 14px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }
        .category-toolbar input[type="text"] {
            flex: 1 1 240px;
            padding: 9px 14px;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
        }
        .category-toolbar select {
            padding: 9px 12px;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
            background: #fff;
        }
        .category-toolbar button {
            padding: 9px 16px;
            background: #05573c;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
        }
        .category-toolbar button:hover {
            background: #03402c;
        }
        .products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 25px;
            margin-bottom: 20px;
        }
        .product {
            background: #fff;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            overflow: hidden;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            padding: 15px;
            text-align: center;
            display: flex;
            flex-direction: column;
        }
        .product:hover {
            transform: translateY(-5px);
            box-shadow: 0 5px 20px rgba(0,0,0,0.15);
        }
        .product-image-container {
            position: relative;
            width: 100%;
            height: 200px;
            overflow: hidden;
            border-radius: 8px;
            background: #f5f5f5;
        }
        .product-image-container img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.3s ease;
        }
        .product:hover .product-image-container img {
            transform: scale(1.05);
        }
        .product .product-link {
            text-decoration: none;
            color: inherit;
            display: block;
        }
        .product h3 {
            font-size: 16px;
            margin: 10px 0 5px;
            color: #333;
        }
        .product h3:hover {
            color: #05573c;
        }
        .product p {
            font-size: 13px;
            color: #666;
            margin: 5px 0;
        }
        .product .price {
            font-size: 18px;
            font-weight: 700;
            color: #05573c;
            display: block;
            margin: 8px 0;
        }
        .product-actions {
            display: flex;
            gap: 8px;
            margin-top: auto;
            align-items: stretch;
            width: 100%;
        }
        .product .add-to-cart {
            background: #05573c;
            color: #fff;
            border: none;
            padding: 10px 12px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            flex: 1;
            font-size: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .product .add-to-cart:hover:not(:disabled) {
            background: #03402c;
        }
        .product .add-to-cart:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }
        .product .add-to-cart.added {
            background: #28a745;
        }
        .product .in-cart-pill {
            background: #e8f5f0;
            color: #05573c;
            border: 1.5px solid #05573c;
            padding: 10px 12px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .product .in-cart-pill .qty-badge {
            background: #05573c;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            padding: 1px 7px;
            border-radius: 10px;
            min-width: 20px;
            text-align: center;
        }
        .product .add-more-btn {
            background: #05573c;
            color: #fff;
            border: none;
            width: 42px;
            height: 42px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .product .add-more-btn:hover:not(:disabled) {
            background: #03402c;
        }
        .product .add-to-wishlist-inline {
            background: #fff;
            color: #e91e63;
            border: 1.5px solid #e91e63;
            border-radius: 6px;
            cursor: pointer;
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
        }
        .product .add-to-wishlist-inline.active {
            background: #e91e63;
            color: #fff;
        }
        .product .stock-badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            margin: 5px auto 8px;
        }
        .stock-badge.in-stock {
            background: #d4edda;
            color: #155724;
        }
        .stock-badge.out-of-stock {
            background: #f8d7da;
            color: #721c24;
        }
        .wishlist-btn {
            position: absolute;
            top: 8px;
            left: 8px;
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: rgba(255,255,255,0.95);
            border: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #999;
            font-size: 15px;
            z-index: 3;
        }
        .wishlist-btn.active {
            color: #e91e63;
        }
        .cloudinary-badge {
            position: absolute;
            top: 8px;
            right: 8px;
            background: rgba(52, 72, 197, 0.9);
            color: #fff;
            font-size: 9px;
            padding: 2px 8px;
            border-radius: 10px;
            font-weight: 600;
            z-index: 2;
        }
        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #888;
            background: #fff;
            border-radius: 10px;
        }
        .empty-state i {
            font-size: 56px;
            display: block;
            margin-bottom: 16px;
            opacity: 0.3;
        }
        .pagination {
            display: flex;
            justify-content: center;
            gap: 6px;
            margin: 20px 0;
            flex-wrap: wrap;
        }
        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            border-radius: 6px;
            background: #fff;
            border: 1px solid #ddd;
            color: #555;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }
        .page-link.active {
            background: #05573c;
            border-color: #05573c;
            color: #fff;
        }
        .page-link.disabled {
            opacity: 0.4;
            pointer-events: none;
        }
        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            padding: 15px 25px;
            border-radius: 8px;
            color: #fff;
            font-weight: 600;
            z-index: 9999;
            transform: translateY(100px);
            opacity: 0;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
        }
        .toast.show { transform: translateY(0); opacity: 1; }
        .toast.success { background: #28a745; }
        .toast.error   { background: #dc3545; }
        .toast.info    { background: #17a2b8; }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <div id="toast" class="toast"></div>

    <main>
        <div class="category-header">
            <div>
                <h1><i class="fas fa-tag"></i> <?php echo htmlspecialchars($category_name); ?></h1>
                <div class="breadcrumbs">
                    <a href="index.php">Home</a> &raquo;
                    <a href="breadcrumbs.php#<?php echo urlencode($category_slug); ?>">Categories</a> &raquo;
                    <?php echo htmlspecialchars($category_name); ?>
                </div>
            </div>
            <div>
                <strong><?php echo $total_products; ?></strong> product<?php echo $total_products === 1 ? '' : 's'; ?> found
            </div>
        </div>

        <form method="GET" action="category.php" class="category-toolbar">
            <input type="hidden" name="slug" value="<?php echo htmlspecialchars($category_slug); ?>">
            <input type="hidden" name="id" value="<?php echo htmlspecialchars($category_id_str); ?>">

            <input type="text" name="q" placeholder="Search in <?php echo htmlspecialchars($category_name); ?>..." value="<?php echo htmlspecialchars($search); ?>">

            <select name="sort">
                <option value="newest"     <?php echo $sort === 'newest'     ? 'selected' : ''; ?>>Newest First</option>
                <option value="oldest"     <?php echo $sort === 'oldest'     ? 'selected' : ''; ?>>Oldest First</option>
                <option value="name"       <?php echo $sort === 'name'       ? 'selected' : ''; ?>>Name (A–Z)</option>
                <option value="price_low"  <?php echo $sort === 'price_low'  ? 'selected' : ''; ?>>Price (Low → High)</option>
                <option value="price_high" <?php echo $sort === 'price_high' ? 'selected' : ''; ?>>Price (High → Low)</option>
                <option value="stock_low"  <?php echo $sort === 'stock_low'  ? 'selected' : ''; ?>>Lowest Stock</option>
            </select>

            <button type="submit"><i class="fas fa-filter"></i> Apply</button>
            <?php if ($search !== '' || $sort !== 'newest'): ?>
                <a href="category.php?slug=<?php echo urlencode($category_slug); ?>&id=<?php echo urlencode($category_id_str); ?>" 
                   style="padding:9px 14px; background:#f0f0f0; color:#555; border-radius:8px; text-decoration:none; font-weight:600; font-size:13px;">
                    Reset
                </a>
            <?php endif; ?>
        </form>

        <?php if (!empty($products)): ?>
            <div class="products-grid">
                <?php foreach ($products as $product): ?>
                    <?php renderCategoryProductCard($product, $wishlistIds, $cartQuantities); ?>
                <?php endforeach; ?>
            </div>

            <?php if ($total_pages > 1): ?>
                <div class="pagination">
                    <?php
                    $baseParams = [
                        'slug' => $category_slug,
                        'id'   => $category_id_str,
                        'q'    => $search,
                        'sort' => $sort,
                    ];
                    $baseParams = array_filter($baseParams, fn($v) => $v !== '');
                    ?>
                    <a class="page-link <?php echo $page <= 1 ? 'disabled' : ''; ?>"
                       href="?<?php echo http_build_query(array_merge($baseParams, ['page' => $page - 1])); ?>">
                        <i class="fas fa-chevron-left"></i>
                    </a>
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <a class="page-link <?php echo $i === $page ? 'active' : ''; ?>"
                           href="?<?php echo http_build_query(array_merge($baseParams, ['page' => $i])); ?>">
                            <?php echo $i; ?>
                        </a>
                    <?php endfor; ?>
                    <a class="page-link <?php echo $page >= $total_pages ? 'disabled' : ''; ?>"
                       href="?<?php echo http_build_query(array_merge($baseParams, ['page' => $page + 1])); ?>">
                        <i class="fas fa-chevron-right"></i>
                    </a>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-box-open"></i>
                <h3>No Products Found</h3>
                <p>
                    <?php if ($search !== ''): ?>
                        No products match "<strong><?php echo htmlspecialchars($search); ?></strong>" in <?php echo htmlspecialchars($category_name); ?>.
                    <?php else: ?>
                        No products are available in <?php echo htmlspecialchars($category_name); ?> yet. Check back soon!
                    <?php endif; ?>
                </p>
                <div style="margin-top:16px;">
                    <a href="index.php" style="padding:10px 22px; background:#05573c; color:#fff; border-radius:6px; text-decoration:none; font-weight:600;">Browse All Categories</a>
                </div>
            </div>
        <?php endif; ?>
    </main>

    <?php include "footer.php"; ?>

    <script>
        const isLoggedIn = <?php echo $isLoggedIn ? 'true' : 'false'; ?>;

        function showToast(message, type = 'success') {
            const toast = document.getElementById('toast');
            toast.textContent = message;
            toast.className = 'toast ' + type;
            void toast.offsetWidth;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 3000);
        }

        function updateCartBadge(count) {
            if (count === undefined) return;
            const badge = document.querySelector('.cart-badge-sm, .cart-badge');
            if (badge) badge.textContent = count;
        }

        function switchCardToInCart(actionsRow, qty) {
            const productId = actionsRow.dataset.productId;
            const productName = actionsRow.querySelector('.add-to-cart')?.dataset.productName || '';
            const wishlistBtn = actionsRow.querySelector('.add-to-wishlist-inline');
            const addBtn = actionsRow.querySelector('.add-to-cart');
            if (addBtn) addBtn.remove();

            const html = `
                <span class="in-cart-pill" title="Item is in your cart">
                    <i class="fas fa-check-circle"></i> In Cart <span class="qty-badge">${qty}</span>
                </span>
                <button type="button" class="add-more-btn" data-product-id="${productId}" data-product-name="${productName.replace(/"/g, '&quot;')}" title="Add one more to cart">
                    <i class="fas fa-plus"></i>
                </button>
            `;
            if (wishlistBtn) wishlistBtn.insertAdjacentHTML('beforebegin', html);
            else actionsRow.insertAdjacentHTML('afterbegin', html);
            attachAddMoreHandler(actionsRow.querySelector('.add-more-btn'));
        }

        document.querySelectorAll('.product-actions .add-to-cart').forEach(button => {
            button.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                if (this.disabled) return;
                if (!isLoggedIn) { showToast('Please login to add items to your cart', 'info'); setTimeout(() => window.location.href = 'home.php', 1500); return; }
                const productId = this.dataset.productId;
                const productName = this.dataset.productName;
                const actionsRow = this.closest('.product-actions');
                const originalText = this.innerHTML;
                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding...';

                const fd = new FormData();
                fd.append('ajax_action', 'add_to_cart');
                fd.append('product_id', productId);
                fd.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: fd })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            this.innerHTML = '<i class="fas fa-check"></i> Added!';
                            this.classList.add('added');
                            showToast(productName + ' added to cart!', 'success');
                            updateCartBadge(data.cart_count);
                            setTimeout(() => switchCardToInCart(actionsRow, 1), 700);
                        } else {
                            this.innerHTML = originalText;
                            this.disabled = false;
                            showToast(data.message || 'Failed to add to cart', 'error');
                        }
                    })
                    .catch(() => {
                        this.innerHTML = originalText;
                        this.disabled = false;
                        showToast('An error occurred. Please try again.', 'error');
                    });
            });
        });

        function attachAddMoreHandler(btn) {
            if (!btn) return;
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                if (this.disabled) return;
                if (!isLoggedIn) { showToast('Please login to add items to your cart', 'info'); setTimeout(() => window.location.href = 'home.php', 1500); return; }
                const productId = this.dataset.productId;
                const productName = this.dataset.productName;
                const actionsRow = this.closest('.product-actions');
                const originalHTML = this.innerHTML;
                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

                const fd = new FormData();
                fd.append('ajax_action', 'add_to_cart');
                fd.append('product_id', productId);
                fd.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: fd })
                    .then(r => r.json())
                    .then(data => {
                        this.disabled = false;
                        this.innerHTML = originalHTML;
                        if (data.success) {
                            const pill = actionsRow.querySelector('.in-cart-pill .qty-badge');
                            if (pill) {
                                const current = parseInt(pill.textContent) || 0;
                                pill.textContent = current + 1;
                            }
                            updateCartBadge(data.cart_count);
                            showToast('1 more ' + productName + ' added to cart', 'success');
                        } else {
                            showToast(data.message || 'Could not add more', 'error');
                        }
                    })
                    .catch(() => {
                        this.disabled = false;
                        this.innerHTML = originalHTML;
                        showToast('An error occurred. Please try again.', 'error');
                    });
            });
        }

        document.querySelectorAll('.product-actions .add-more-btn').forEach(attachAddMoreHandler);

        function toggleWishlist(btn) {
            const productId = btn.dataset.productId;
            const productName = btn.dataset.productName;
            const wrapper = btn.closest('.product');
            if (!wrapper) return;
            if (!isLoggedIn) { showToast('Please login to use your wishlist', 'info'); setTimeout(() => window.location.href = 'home.php', 1500); return; }

            const heartBtn = wrapper.querySelector('.wishlist-btn');
            const inlineBtn = wrapper.querySelector('.add-to-wishlist-inline');
            if (heartBtn) heartBtn.classList.add('loading');
            if (inlineBtn) inlineBtn.disabled = true;

            const fd = new FormData();
            fd.append('ajax_action', 'toggle_wishlist');
            fd.append('product_id', productId);

            fetch('wishlist.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        const added = data.added;
                        if (heartBtn) {
                            heartBtn.classList.toggle('active', added);
                            heartBtn.querySelector('i').className = added ? 'fas fa-heart' : 'far fa-heart';
                            heartBtn.title = added ? 'Remove from wishlist' : 'Add to wishlist';
                        }
                        if (inlineBtn) {
                            inlineBtn.classList.toggle('active', added);
                            inlineBtn.querySelector('i').className = added ? 'fas fa-heart' : 'far fa-heart';
                            inlineBtn.title = added ? 'Remove from wishlist' : 'Add to wishlist';
                        }
                        showToast(added ? productName + ' added to wishlist' : productName + ' removed from wishlist', added ? 'success' : 'info');
                        if (data.wishlist_count !== undefined) {
                            const badge = document.querySelector('.wishlist-badge, .wishlist-count');
                            if (badge) badge.textContent = data.wishlist_count;
                        }
                    } else {
                        showToast(data.message || 'Could not update wishlist', 'error');
                    }
                })
                .catch(() => showToast('An error occurred. Please try again.', 'error'))
                .finally(() => {
                    if (heartBtn) heartBtn.classList.remove('loading');
                    if (inlineBtn) inlineBtn.disabled = false;
                });
        }

        document.querySelectorAll('.wishlist-btn, .add-to-wishlist-inline').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                toggleWishlist(this);
            });
        });
    </script>
</body>
</html>
