<?php
require_once 'includes/config.php';

$DEBUG = true;

function debug($label, $value) {
    global $DEBUG;
    if (!$DEBUG) return;
    echo '<div style="background:#fffbe6;border:1px solid #fc0;padding:6px 10px;margin:2px 0;font:12px/1.4 monospace;color:#333;position:relative;z-index:99999">'
       . '<strong>' . htmlspecialchars($label) . ':</strong> '
       . htmlspecialchars(is_scalar($value) ? (string)$value : print_r($value, true))
       . '</div>';
}

function debugError($label, $value) {
    global $DEBUG;
    if (!$DEBUG) return;
    echo '<div style="background:#ffe6e6;border:1px solid #d00;padding:6px 10px;margin:2px 0;font:12px/1.4 monospace;color:#900;position:relative;z-index:99999">'
       . '<strong>❌ ' . htmlspecialchars($label) . ':</strong> '
       . htmlspecialchars(is_scalar($value) ? (string)$value : print_r($value, true))
       . '</div>';
}

debug('STEP 1: config loaded', 'OK');
debug('db isset', isset($db) ? 'YES (' . get_class($db) . ')' : 'NO');

$isLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
debug('isLoggedIn', $isLoggedIn ? 'YES' : 'NO');

$perPage = 12;
$page    = max(1, intval($_GET['page'] ?? 1));
$skip    = ($page - 1) * $perPage;

debug('STEP 2: pagination inputs', "perPage=$perPage, page=$page, skip=$skip, GET_page=" . var_export($_GET['page'] ?? null, true));

$products   = [];
$total      = 0;
$totalPages = 1;

try {
    debug('STEP 3: selecting products collection', '...');
    $productsColl = $db->selectCollection('products');
    debug('collection class', get_class($productsColl));
    debug('has countDocuments', method_exists($productsColl, 'countDocuments') ? 'YES' : 'NO');
    debug('has count', method_exists($productsColl, 'count') ? 'YES' : 'NO');

    $filter = ['$or' => [['status' => 'active'], ['status' => null]]];

    debug('STEP 4: running countDocuments', '...');
    $total      = (int)$productsColl->countDocuments($filter);
    $totalPages = max(1, (int)ceil($total / $perPage));

    debug('total', $total);
    debug('totalPages', $totalPages);

    if ($page > $totalPages) {
        $page = $totalPages;
        $skip = ($page - 1) * $perPage;
        debug('page adjusted', "page=$page, skip=$skip");
    }

    debug('STEP 5: running find()', "skip=$skip, limit=$perPage");
    $cursor = $productsColl->find($filter, [
        'sort'  => ['created_at' => -1],
        'skip'  => $skip,
        'limit' => $perPage,
    ]);

    $catNames = [];
    $catsColl = $db->selectCollection('categories');
    $rowCount = 0;

    foreach ($cursor as $p) {
        $rowCount++;
        $arr = (array)$p;
        $arr['id'] = (string)$p['_id'];

        if ($arr['price'] instanceof MongoDB\BSON\Decimal128) {
            $arr['price'] = (float)$arr['price']->__toString();
        } else {
            $arr['price'] = (float)($arr['price'] ?? 0);
        }

        $cid = (string)($p['category_id'] ?? '');
        if ($cid !== '' && !isset($catNames[$cid])) {
            try {
                $cat = $catsColl->findOne(['_id' => new MongoDB\BSON\ObjectId($cid)]);
                $catNames[$cid] = $cat['name'] ?? 'Uncategorized';
            } catch (Exception $e) {
                $catNames[$cid] = 'Uncategorized';
            }
        }
        $arr['category_name'] = $catNames[$cid] ?? 'Uncategorized';
        $products[] = $arr;
    }

    debug('STEP 6: cursor rows processed', $rowCount);
    debug('products array count', count($products));

    if ($rowCount === 0) {
        debugError('CURSOR RETURNED 0 ROWS', "total says $total but find() returned nothing. Check skip=$skip, limit=$perPage, filter=" . print_r($filter, true));
    }

} catch (Throwable $e) {
    debugError('PRODUCTS EXCEPTION', $e->getMessage() . "\n" . $e->getTraceAsString());
    error_log('Get products error: ' . $e->getMessage());
    $products   = [];
    $total      = 0;
    $totalPages = 1;
    $page       = 1;
}

debug('STEP 7: after try/catch', "total=$total, totalPages=$totalPages, page=$page, products=" . count($products));

$wishlistIds = [];
if ($isLoggedIn) {
    try {
        $cursor = $db->selectCollection('wishlist')->find(['user_id' => $_SESSION['user_id']]);
        foreach ($cursor as $w) {
            if (!empty($w['product_id'])) $wishlistIds[] = (string)$w['product_id'];
        }
    } catch (Exception $e) {
        error_log('Get wishlist error: ' . $e->getMessage());
        $wishlistIds = [];
    }
}
debug('wishlistIds count', count($wishlistIds));

$cartQuantities = [];
if ($isLoggedIn) {
    try {
        $cursor = $db->selectCollection('cart')->find(['user_id' => $_SESSION['user_id']]);
        foreach ($cursor as $row) {
            $pid = (string)($row['product_id'] ?? '');
            if ($pid !== '') $cartQuantities[$pid] = intval($row['quantity'] ?? 0);
        }
    } catch (Exception $e) {
        error_log('Get cart quantities error: ' . $e->getMessage());
        $cartQuantities = [];
    }
}
debug('cartQuantities count', count($cartQuantities));

debug('SCRIPT_NAME', $_SERVER['SCRIPT_NAME'] ?? '');
debug('REQUEST_URI', $_SERVER['REQUEST_URI'] ?? '');
debug('__FILE__', __FILE__);
debug('would show pagination', ($totalPages > 1) ? 'YES' : 'NO');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Shop - WittyMart</title>
    <link rel="stylesheet" href="style.css">
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .product-image-container { position: relative; width: 100%; height: 200px; overflow: hidden; border-radius: 8px; background: #f5f5f5; margin-bottom: 10px; }
        .product-image-container img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.3s ease; }
        .product:hover .product-image-container img { transform: scale(1.05); }
        .cloudinary-badge { position: absolute; top: 8px; right: 8px; background: rgba(52, 72, 197, 0.9); color: white; font-size: 9px; padding: 2px 8px; border-radius: 10px; font-weight: 600; letter-spacing: 0.5px; z-index: 2; }
        .wishlist-btn { position: absolute; top: 8px; left: 8px; width: 34px; height: 34px; border-radius: 50%; background: rgba(255, 255, 255, 0.95); border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; color: #999; font-size: 15px; transition: all 0.25s ease; z-index: 3; box-shadow: 0 2px 8px rgba(0,0,0,0.12); }
        .wishlist-btn:hover { transform: scale(1.1); color: #e91e63; background: #fff; }
        .wishlist-btn.active { color: #e91e63; background: #fff; }
        .wishlist-btn.loading { pointer-events: none; opacity: 0.7; }
        .product { background: #fff; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); overflow: hidden; transition: transform 0.3s ease, box-shadow 0.3s ease; padding: 15px; text-align: center; display: flex; flex-direction: column; }
        .product:hover { transform: translateY(-5px); box-shadow: 0 5px 20px rgba(0,0,0,0.15); }
        .product .product-link { text-decoration: none; color: inherit; display: block; }
        .product h3 { font-size: 16px; margin: 10px 0 5px; color: #333; transition: color 0.3s ease; }
        .product h3:hover { color: #05573c; }
        .product p { font-size: 13px; color: #666; margin: 5px 0; }
        .product .price { font-size: 18px; font-weight: 700; color: #05573c; display: block; margin: 8px 0; }
        .product-actions { display: flex; gap: 8px; margin-top: auto; align-items: stretch; width: 100%; }
        .product .add-to-cart { background: #05573c; color: #fff; border: none; padding: 10px 12px; border-radius: 6px; cursor: pointer; font-weight: 600; transition: all 0.3s ease; flex: 1; min-width: 0; font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; justify-content: center; gap: 6px; }
        .product .add-to-cart:hover:not(:disabled) { background: #03402c; }
        .product .add-to-cart:disabled { opacity: 0.7; cursor: not-allowed; }
        .product .add-to-cart.added { background: #28a745; }
        .product .add-to-cart.error { background: #dc3545; }
        .product .in-cart-pill { background: #e8f5f0; color: #05573c; border: 1.5px solid #05573c; padding: 10px 12px; border-radius: 6px; font-size: 13px; font-weight: 600; flex: 1; min-width: 0; display: flex; align-items: center; justify-content: center; gap: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .product .in-cart-pill i { color: #05573c; }
        .product .in-cart-pill .qty-badge { background: #05573c; color: #fff; font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: 10px; min-width: 20px; text-align: center; }
        .product .add-more-btn { background: #05573c; color: #fff; border: none; width: 42px; min-width: 42px; height: 42px; border-radius: 6px; cursor: pointer; font-size: 16px; font-weight: 700; display: flex; align-items: center; justify-content: center; transition: all 0.25s ease; flex-shrink: 0; box-shadow: 0 2px 6px rgba(5, 87, 60, 0.25); }
        .product .add-more-btn:hover:not(:disabled) { background: #03402c; transform: scale(1.06); }
        .product .add-more-btn:active:not(:disabled) { transform: scale(0.96); }
        .product .add-more-btn:disabled { opacity: 0.7; cursor: not-allowed; }
        .product .add-to-wishlist-inline { background: #fff; color: #e91e63; border: 1.5px solid #e91e63; border-radius: 6px; cursor: pointer; font-weight: 600; transition: all 0.25s ease; width: 42px; min-width: 42px; height: 42px; display: flex; align-items: center; justify-content: center; padding: 0; font-size: 16px; flex-shrink: 0; }
        .product .add-to-wishlist-inline:hover:not(:disabled) { background: #e91e63; color: #fff; transform: scale(1.05); }
        .product .add-to-wishlist-inline.active { background: #e91e63; color: #fff; }
        .product .add-to-wishlist-inline.active i { animation: heartPop 0.4s ease; }
        .product .add-to-wishlist-inline:disabled { opacity: 0.7; cursor: not-allowed; }
        @keyframes heartPop { 0% { transform: scale(1); } 50% { transform: scale(1.4); } 100% { transform: scale(1); } }
        .product .stock-badge { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; margin-top: 5px; margin-bottom: 8px; align-self: center; }
        .stock-badge.in-stock { background: #d4edda; color: #155724; }
        .stock-badge.out-of-stock { background: #f8d7da; color: #721c24; }
        .products-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 25px; margin-bottom: 20px; }
        .no-products { text-align: center; padding: 60px 20px; color: #888; }
        .no-products i { font-size: 60px; display: block; margin-bottom: 20px; opacity: 0.3; }
        .no-products h3 { font-size: 24px; margin-bottom: 10px; color: #555; }

        .cat-pagination { display: flex; justify-content: center; align-items: center; gap: 8px; margin: 30px 0 40px; flex-wrap: wrap; }
        .cat-page-link { display: inline-flex; align-items: center; justify-content: center; min-width: 40px; height: 40px; padding: 0 14px; border-radius: 8px; background: #fff; border: 1px solid #ddd; color: #333; text-decoration: none; font-size: 14px; font-weight: 600; transition: all 0.2s ease; }
        .cat-page-link:hover:not(.disabled):not(.active) { border-color: #05573c; color: #05573c; }
        .cat-page-link.active { background: #05573c; border-color: #05573c; color: #fff; }
        .cat-page-link.disabled { opacity: 0.4; pointer-events: none; }
        .cat-page-info { font-size: 13px; color: #666; margin: 0 10px; }

        .toast { position: fixed; bottom: 20px; right: 20px; padding: 15px 25px; border-radius: 8px; color: #fff; font-weight: 600; z-index: 9999; transform: translateY(100px); opacity: 0; transition: all 0.3s ease; box-shadow: 0 4px 15px rgba(0,0,0,0.2); }
        .toast.show { transform: translateY(0); opacity: 1; }
        .toast.success { background: #28a745; }
        .toast.error   { background: #dc3545; }
        .toast.info    { background: #17a2b8; }
        @media (max-width: 768px) {
            .products-grid { grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 15px; }
            .product-image-container { height: 150px; }
            .product-actions { flex-direction: row; gap: 6px; }
            .product .add-to-cart,
            .product .in-cart-pill { font-size: 12px; padding: 8px 8px; }
            .product .add-to-wishlist-inline,
            .product .add-more-btn { width: 38px; min-width: 38px; height: 38px; font-size: 14px; }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <div id="toast" class="toast"></div>

    <main>
        <section class="products-section">
            <h2>Our <span>Smart Picks</span></h2>

            <?php debug('RENDERING: products count', count($products)); ?>
            <?php debug('RENDERING: total', $total); ?>
            <?php debug('RENDERING: totalPages', $totalPages); ?>
            <?php debug('RENDERING: page', $page); ?>
            <?php debug('RENDERING: condition totalPages > 1', ($totalPages > 1) ? 'TRUE → nav will render' : 'FALSE → nav will NOT render'); ?>

            <?php if (!empty($products)): ?>
                <div class="products-grid">
                    <?php foreach ($products as $product): ?>
                        <?php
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
                                         onerror="this.onerror=null; this.src='uploads/products/no-image.png';">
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
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="cat-pagination" aria-label="Product pages">
                        <a href="?page=<?php echo max(1, $page - 1); ?>"
                           class="cat-page-link <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                            <i class="fas fa-chevron-left"></i> Prev
                        </a>

                        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                            <a href="?page=<?php echo $p; ?>"
                               class="cat-page-link <?php echo $p === $page ? 'active' : ''; ?>">
                                <?php echo $p; ?>
                            </a>
                        <?php endfor; ?>

                        <a href="?page=<?php echo min($totalPages, $page + 1); ?>"
                           class="cat-page-link <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
                            Next <i class="fas fa-chevron-right"></i>
                        </a>

                        <span class="cat-page-info">
                            Page <?php echo $page; ?> of <?php echo $totalPages; ?>
                        </span>
                    </nav>
                <?php else: ?>
                    <div style="background:#ffe6e6;border:1px solid #d00;padding:10px;margin:20px 0;font:13px monospace;color:#900">
                        ❌ PAGINATION NOT RENDERED: totalPages=<?php echo $totalPages; ?> (need &gt; 1). total=<?php echo $total; ?>, perPage=<?php echo $perPage; ?>.
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <div class="no-products">
                    <i class="fas fa-box-open"></i>
                    <h3>No Products Available</h3>
                    <p>Products will appear here soon. Please check back later.</p>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php
    debug('STEP 8: about to include footer', 'total=' . $total . ', totalPages=' . $totalPages . ', page=' . $page);
    include "footer.php";
    debug('STEP 9: footer included', 'OK');
    ?>

    <script>
        var isLoggedIn = <?php echo $isLoggedIn ? 'true' : 'false'; ?>;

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
            const badge = document.querySelector('.cart-count, .cart-badge, .cart-badge-sm');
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
                    <i class="fas fa-check-circle"></i>
                    In Cart
                    <span class="qty-badge">${qty}</span>
                </span>
                <button type="button"
                        class="add-more-btn"
                        data-product-id="${productId}"
                        data-product-name="${productName.replace(/"/g, '&quot;')}"
                        title="Add one more to cart">
                    <i class="fas fa-plus"></i>
                </button>
            `;

            if (wishlistBtn) {
                wishlistBtn.insertAdjacentHTML('beforebegin', html);
            } else {
                actionsRow.insertAdjacentHTML('afterbegin', html);
            }

            attachAddMoreHandler(actionsRow.querySelector('.add-more-btn'));
        }

        document.querySelectorAll('.product-actions .add-to-cart').forEach(button => {
            button.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();

                if (this.disabled) return;

                if (!isLoggedIn) {
                    showToast('Please login to add items to your cart', 'info');
                    setTimeout(function() { window.location.href = 'home.php'; }, 1500);
                    return;
                }

                const productId = this.dataset.productId;
                const productName = this.dataset.productName;
                const actionsRow = this.closest('.product-actions');
                const originalText = this.innerHTML;

                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding...';

                const formData = new FormData();
                formData.append('ajax_action', 'add_to_cart');
                formData.append('product_id', productId);
                formData.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: formData })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        this.innerHTML = '<i class="fas fa-check"></i> Added!';
                        this.classList.add('added');
                        showToast(productName + ' added to cart!', 'success');
                        updateCartBadge(data.cart_count);
                        setTimeout(() => { switchCardToInCart(actionsRow, 1); }, 700);
                    } else {
                        this.innerHTML = originalText;
                        this.disabled = false;
                        showToast(data.message || 'Failed to add to cart', 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    this.innerHTML = originalText;
                    this.disabled = false;
                    showToast('An error occurred. Please try again.', 'error');
                });
            });
        });

        function attachAddMoreHandler(btn) {
            if (!btn) return;

            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();

                if (this.disabled) return;

                if (!isLoggedIn) {
                    showToast('Please login to add items to your cart', 'info');
                    setTimeout(() => window.location.href = 'home.php', 1500);
                    return;
                }

                const productId = this.dataset.productId;
                const productName = this.dataset.productName;
                const actionsRow = this.closest('.product-actions');
                const originalHTML = this.innerHTML;

                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

                const formData = new FormData();
                formData.append('ajax_action', 'add_to_cart');
                formData.append('product_id', productId);
                formData.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: formData })
                .then(response => response.json())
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
                .catch(error => {
                    console.error('Error:', error);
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

            if (!isLoggedIn) {
                showToast('Please login to use your wishlist', 'info');
                setTimeout(() => window.location.href = 'home.php', 1500);
                return;
            }

            const heartBtn = wrapper.querySelector('.wishlist-btn');
            const inlineBtn = wrapper.querySelector('.add-to-wishlist-inline');

            heartBtn.classList.add('loading');
            inlineBtn.disabled = true;

            const formData = new FormData();
            formData.append('ajax_action', 'toggle_wishlist');
            formData.append('product_id', productId);

            fetch('wishlist.php', { method: 'POST', body: formData })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const added = data.added;

                        if (added) {
                            heartBtn.classList.add('active');
                            heartBtn.querySelector('i').className = 'fas fa-heart';
                            heartBtn.title = 'Remove from wishlist';

                            inlineBtn.classList.add('active');
                            inlineBtn.querySelector('i').className = 'fas fa-heart';
                            inlineBtn.title = 'Remove from wishlist';

                            showToast(productName + ' added to wishlist', 'success');
                        } else {
                            heartBtn.classList.remove('active');
                            heartBtn.querySelector('i').className = 'far fa-heart';
                            heartBtn.title = 'Add to wishlist';

                            inlineBtn.classList.remove('active');
                            inlineBtn.querySelector('i').className = 'far fa-heart';
                            inlineBtn.title = 'Add to wishlist';

                            showToast(productName + ' removed from wishlist', 'info');
                        }

                        if (data.wishlist_count !== undefined) {
                            const badge = document.querySelector('.wishlist-badge, .wishlist-count');
                            if (badge) badge.textContent = data.wishlist_count;
                        }
                    } else {
                        showToast(data.message || 'Could not update wishlist', 'error');
                    }
                })
                .catch(() => {
                    showToast('An error occurred. Please try again.', 'error');
                })
                .finally(() => {
                    heartBtn.classList.remove('loading');
                    inlineBtn.disabled = false;
                });
        }

        document.querySelectorAll('.wishlist-btn, .add-to-wishlist-inline').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                toggleWishlist(this);
            });
        });
    </script>
</body>
</html>
