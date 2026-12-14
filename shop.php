<?php
require_once 'includes/config.php';

$self          = basename($_SERVER['PHP_SELF']);
$search        = trim($_GET['q'] ?? '');
$filter_cat    = trim($_GET['category'] ?? '');
$sort          = $_GET['sort'] ?? 'default';
$stock_only    = isset($_GET['in_stock']) && $_GET['in_stock'] === '1';
$page          = max(1, intval($_GET['page'] ?? 1));
$per_page      = 12;
$offset        = ($page - 1) * $per_page;

$products       = [];
$total_products = 0;
$total_pages    = 1;

try {
    $productsColl  = $db->selectCollection('products');
    $catsColl      = $db->selectCollection('categories');
    $suppliersColl = $db->selectCollection('suppliers');

    $and = [['$or' => [['status' => 'active'], ['status' => null]]]];

    if ($search !== '') {
        $regex = new MongoDB\BSON\Regex(preg_quote($search, '/'), 'i');
        $and[] = ['$or' => [
            ['name'        => $regex],
            ['description' => $regex],
            ['sku'         => $regex],
        ]];
    }

    if ($filter_cat !== '') {
        $and[] = ['category_id' => (string)$filter_cat];
    }

    if ($stock_only) {
        $and[] = ['stock' => ['$gt' => 0]];
    }

    $filter = ['$and' => $and];

    switch ($sort) {
        case 'price_low':  $sortSpec = ['price' => 1, '_id' => 1]; break;
        case 'price_high': $sortSpec = ['price' => -1, '_id' => 1]; break;
        case 'name_asc':   $sortSpec = ['name' => 1, '_id' => 1]; break;
        default:           $sortSpec = ['created_at' => -1, '_id' => -1]; break;
    }

    $total_products = (int)$productsColl->countDocuments($filter);
    if ($total_products < 1) {
        $total_products = (int)$productsColl->countDocuments();
        $filter = ['$or' => [['status' => 'active'], ['status' => null]]];
    }

    $total_pages = max(1, (int)ceil($total_products / $per_page));
    if ($page > $total_pages) {
        $page   = $total_pages;
        $offset = ($page - 1) * $per_page;
    }

    $cursor = $productsColl->find($filter, [
        'sort'  => $sortSpec,
        'skip'  => $offset,
        'limit' => $per_page,
    ]);

    $catNames = [];
    $supNames = [];

    foreach ($cursor as $p) {
        $arr = (array)$p;
        $arr['id'] = (string)$p['_id'];
        if (isset($arr['price']) && $arr['price'] instanceof MongoDB\BSON\Decimal128) {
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

        $sid = (string)($p['supplier_id'] ?? '');
        if ($sid !== '' && !isset($supNames[$sid])) {
            try {
                $sup = $suppliersColl->findOne(['_id' => new MongoDB\BSON\ObjectId($sid)]);
                $supNames[$sid] = $sup['name'] ?? '';
            } catch (Exception $e) {
                $supNames[$sid] = '';
            }
        }
        $arr['supplier_name'] = $supNames[$sid] ?? ($p['supplier'] ?? '');

        $products[] = $arr;
    }
} catch (Exception $e) {
    error_log('Get products error: ' . $e->getMessage());
    $products = [];
}

$allCategories = [];
try {
    $cursor = $db->selectCollection('categories')->find([], ['sort' => ['name' => 1]]);
    foreach ($cursor as $c) {
        $allCategories[] = ['id' => (string)$c['_id'], 'name' => $c['name'] ?? ''];
    }
} catch (Exception $e) {}

$isLoggedIn = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);

$wishlistIds = [];
if ($isLoggedIn) {
    try {
        $cursor = $db->selectCollection('wishlist')->find(['user_id' => $_SESSION['user_id']]);
        foreach ($cursor as $w) {
            if (!empty($w['product_id'])) $wishlistIds[] = (string)$w['product_id'];
        }
    } catch (Exception $e) {
        $wishlistIds = [];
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
        $cartQuantities = [];
    }
}

function buildShopQuery($overrides = []) {
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') unset($params[$k]);
        else $params[$k] = $v;
    }
    return http_build_query($params);
}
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
        :root {
            --brand: #05573c;
            --brand-dark: #03402c;
            --brand-light: #e8f5f0;
            --accent: #e91e63;
            --ink: #1a1a1a;
            --muted: #6b7280;
            --line: #e5e7eb;
            --bg: #f7f8fa;
            --card: #ffffff;
            --radius: 12px;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.06);
            --shadow-md: 0 6px 20px rgba(0,0,0,0.08);
        }

        * { box-sizing: border-box; }

        html, body {
            min-height: 100%;
            margin: 0;
            padding: 0;
        }

        body {
            background: var(--bg);
            color: var(--ink);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            overflow-x: hidden;
        }

        main {
            flex: 1 0 auto;
            width: 100%;
            max-width: 1280px;
            margin: 0 auto;
            padding: 24px 20px 50px;
        }

        footer {
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }

        .shop-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }
        .shop-header h2 {
            font-size: 28px;
            font-weight: 800;
            margin: 0;
            letter-spacing: -0.02em;
            color: var(--ink);
        }
        .shop-header h2 span { color: var(--brand); }
        .shop-header p {
            margin: 4px 0 0;
            color: var(--muted);
            font-size: 14px;
        }
        .shop-count-pill {
            background: var(--card);
            border: 1px solid var(--line);
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 600;
            color: var(--muted);
            box-shadow: var(--shadow-sm);
        }
        .shop-count-pill strong { color: var(--brand); }

        .shop-toolbar {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: var(--radius);
            padding: 14px 16px;
            margin-bottom: 24px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            box-shadow: var(--shadow-sm);
        }
        .search-box {
            flex: 1 1 280px;
            position: relative;
            min-width: 220px;
        }
        .search-box i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 14px;
            pointer-events: none;
        }
        .search-box input {
            width: 100%;
            padding: 10px 38px 10px 38px;
            border: 1px solid var(--line);
            border-radius: 10px;
            background: #fafafa;
            font-size: 14px;
            color: var(--ink);
            transition: all 0.2s ease;
        }
        .search-box input:focus {
            outline: none;
            border-color: var(--brand);
            background: #fff;
            box-shadow: 0 0 0 3px rgba(5, 87, 60, 0.12);
        }

        .filter-select {
            padding: 10px 34px 10px 14px;
            border: 1px solid var(--line);
            border-radius: 10px;
            background-color: #fff;
            background-image: url("data:image/svg+xml;charset=US-ASCII,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20292.4%20292.4%22%3E%3Cpath%20fill%3D%22%236b7280%22%20d%3D%22M287%2069.4a17.6%2017.6%200%200%200-13-5.4H18.4c-5%200-9.3%201.8-12.9%205.4A17.6%2017.6%200%200%200%200%2082.2c0%205%201.8%209.3%205.4%2012.9l128%20127.9c3.6%203.6%207.8%205.4%2012.8%205.4s9.2-1.8%2012.8-5.4L287%2095c3.5-3.5%205.4-7.8%205.4-12.8%200-5-1.9-9.2-5.5-12.8z%22%2F%3E%3C%2Fsvg%3E");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 10px;
            font-size: 13px;
            font-weight: 500;
            color: var(--ink);
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            min-width: 140px;
        }
        .filter-select:focus { outline: none; border-color: var(--brand); }

        .filter-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 10px 14px;
            border: 1px solid var(--line);
            border-radius: 10px;
            background: #fff;
            font-size: 13px;
            font-weight: 600;
            color: var(--muted);
            cursor: pointer;
            user-select: none;
        }
        .filter-toggle:hover { border-color: var(--brand); color: var(--brand); }
        .filter-toggle input { accent-color: var(--brand); cursor: pointer; }

        .reset-btn {
            padding: 10px 14px;
            border: none;
            border-radius: 10px;
            background: #f3f4f6;
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
        }
        .reset-btn:hover { background: #e5e7eb; color: var(--ink); }

        .products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 28px;
        }

        .product {
            background: var(--card);
            border-radius: var(--radius);
            border: 1px solid var(--line);
            overflow: hidden;
            transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
            display: flex;
            flex-direction: column;
            position: relative;
        }
        .product:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-md);
            border-color: #d1d5db;
        }

        .product-image-container {
            position: relative;
            width: 100%;
            height: 210px;
            overflow: hidden;
            background: #f3f4f6;
        }
        .product-image-container img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.4s ease;
        }
        .product:hover .product-image-container img { transform: scale(1.06); }

        .cloudinary-badge {
            position: absolute;
            top: 10px;
            right: 10px;
            background: rgba(52, 72, 197, 0.92);
            color: #fff;
            font-size: 9px;
            padding: 3px 8px;
            border-radius: 999px;
            font-weight: 700;
            letter-spacing: 0.4px;
            z-index: 2;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .wishlist-btn {
            position: absolute;
            top: 10px;
            left: 10px;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: rgba(255,255,255,0.95);
            border: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #9ca3af;
            font-size: 15px;
            transition: all 0.25s ease;
            z-index: 3;
            box-shadow: 0 2px 8px rgba(0,0,0,0.12);
        }
        .wishlist-btn:hover { transform: scale(1.1); color: var(--accent); background: #fff; }
        .wishlist-btn.active { color: var(--accent); background: #fff; }
        .wishlist-btn.loading { pointer-events: none; opacity: 0.7; }

        .product-body {
            padding: 14px 16px 16px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .product-category {
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--muted);
            font-weight: 700;
            margin-bottom: 4px;
        }

        .product-link { text-decoration: none; color: inherit; display: block; }
        .product h3 {
            font-size: 15px;
            font-weight: 700;
            margin: 0 0 4px;
            color: var(--ink);
            line-height: 1.3;
            transition: color 0.2s ease;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            min-height: 39px;
        }
        .product h3:hover { color: var(--brand); }

        .product p.desc {
            font-size: 12.5px;
            color: var(--muted);
            margin: 4px 0 10px;
            line-height: 1.5;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .price-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 10px;
            gap: 8px;
        }
        .product .price {
            font-size: 18px;
            font-weight: 800;
            color: var(--brand);
            letter-spacing: -0.01em;
        }

        .stock-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .stock-badge.in-stock { background: #dcfce7; color: #166534; }
        .stock-badge.low-stock { background: #fef3c7; color: #92400e; }
        .stock-badge.out-of-stock { background: #fee2e2; color: #991b1b; }

        .product-actions {
            display: flex;
            gap: 8px;
            margin-top: auto;
            align-items: stretch;
            width: 100%;
        }

        .add-to-cart {
            background: var(--brand);
            color: #fff;
            border: none;
            padding: 10px 12px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            flex: 1;
            min-width: 0;
            font-size: 13px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .add-to-cart:hover:not(:disabled) { background: var(--brand-dark); }
        .add-to-cart:disabled { opacity: 0.65; cursor: not-allowed; background: #9ca3af; }
        .add-to-cart.added { background: #16a34a; }
        .add-to-cart.error { background: #dc2626; }

        .in-cart-pill {
            background: var(--brand-light);
            color: var(--brand);
            border: 1.5px solid var(--brand);
            padding: 10px 10px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 700;
            flex: 1;
            min-width: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            white-space: nowrap;
        }
        .in-cart-pill .qty-badge {
            background: var(--brand);
            color: #fff;
            font-size: 10.5px;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: 999px;
            min-width: 18px;
            text-align: center;
        }

        .add-more-btn {
            background: var(--brand);
            color: #fff;
            border: none;
            width: 40px;
            min-width: 40px;
            height: 40px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .add-more-btn:hover:not(:disabled) { background: var(--brand-dark); transform: scale(1.05); }
        .add-more-btn:disabled { opacity: 0.7; cursor: not-allowed; }

        .add-to-wishlist-inline {
            background: #fff;
            color: var(--accent);
            border: 1.5px solid #fecdd3;
            border-radius: 8px;
            cursor: pointer;
            width: 40px;
            min-width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            font-size: 15px;
            flex-shrink: 0;
        }
        .add-to-wishlist-inline:hover:not(:disabled) {
            background: var(--accent);
            color: #fff;
            border-color: var(--accent);
            transform: scale(1.05);
        }
        .add-to-wishlist-inline.active {
            background: var(--accent);
            color: #fff;
            border-color: var(--accent);
        }
        .add-to-wishlist-inline:disabled { opacity: 0.7; cursor: not-allowed; }

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            padding: 16px 20px;
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: var(--radius);
            box-shadow: var(--shadow-sm);
            margin-bottom: 20px;
        }
        .pagination-info {
            font-size: 13px;
            color: var(--muted);
        }
        .pagination-info strong { color: var(--brand); }
        .pagination-links {
            display: flex;
            gap: 4px;
            flex-wrap: wrap;
            align-items: center;
        }
        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 36px;
            height: 36px;
            padding: 0 10px;
            border-radius: 8px;
            background: #fff;
            border: 1px solid var(--line);
            color: var(--muted);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            transition: all 0.2s ease;
        }
        .page-link:hover:not(.active):not(.disabled) {
            border-color: var(--brand);
            color: var(--brand);
            background: var(--brand-light);
        }
        .page-link.active {
            background: var(--brand);
            border-color: var(--brand);
            color: #fff;
            box-shadow: 0 2px 8px rgba(5, 87, 60, 0.25);
        }
        .page-link.disabled {
            opacity: 0.4;
            pointer-events: none;
            cursor: not-allowed;
        }
        .page-ellipsis {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 36px;
            height: 36px;
            color: #9ca3af;
            font-weight: 700;
        }

        .no-products {
            text-align: center;
            padding: 80px 20px;
            color: var(--muted);
            background: var(--card);
            border: 1px dashed var(--line);
            border-radius: var(--radius);
        }
        .no-products i { font-size: 56px; display: block; margin-bottom: 16px; opacity: 0.3; }
        .no-products h3 { font-size: 20px; margin: 0 0 8px; color: var(--ink); font-weight: 700; }
        .no-products p { margin: 0; font-size: 14px; }

        .toast {
            position: fixed;
            bottom: 24px;
            right: 24px;
            padding: 14px 20px;
            border-radius: 10px;
            color: #fff;
            font-weight: 600;
            font-size: 14px;
            z-index: 9999;
            transform: translateY(100px);
            opacity: 0;
            transition: all 0.3s ease;
            box-shadow: 0 8px 24px rgba(0,0,0,0.18);
            display: flex;
            align-items: center;
            gap: 8px;
            max-width: 90vw;
        }
        .toast.show { transform: translateY(0); opacity: 1; }
        .toast.success { background: #16a34a; }
        .toast.error   { background: #dc2626; }
        .toast.info    { background: #2563eb; }

        @media (max-width: 768px) {
            main { padding: 16px 14px 40px; }
            .shop-header h2 { font-size: 22px; }
            .products-grid { grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 14px; }
            .product-image-container { height: 150px; }
            .product-body { padding: 12px; }
            .product h3 { font-size: 13.5px; min-height: 36px; }
            .product p.desc { display: none; }
            .product .price { font-size: 15px; }
            .add-to-cart, .in-cart-pill { font-size: 12px; padding: 8px 8px; }
            .add-to-wishlist-inline, .add-more-btn { width: 36px; min-width: 36px; height: 36px; font-size: 13px; }
            .filter-select, .search-box input, .filter-toggle { font-size: 13px; padding: 9px 12px; }
            .filter-select { padding-right: 30px; min-width: 120px; }
            .pagination { padding: 12px 14px; }
            .page-link { min-width: 32px; height: 32px; padding: 0 8px; font-size: 12px; }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <div id="toast" class="toast"></div>

    <main>
        <section class="products-section">
            <div class="shop-header">
                <div>
                    <h2>Our <span>Smart Picks</span></h2>
                    <p>Curated products across electronics, fashion, home &amp; more.</p>
                </div>
                <div class="shop-count-pill">
                    <i class="fas fa-box"></i> <strong><?php echo $total_products; ?></strong> products available
                </div>
            </div>

            <form method="GET" action="<?php echo htmlspecialchars($self); ?>" class="shop-toolbar" id="shopFilterForm">
                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search products by name, description, SKU..." autocomplete="off">
                </div>

                <select name="category" class="filter-select" aria-label="Filter by category">
                    <option value="">All Categories</option>
                    <?php foreach ($allCategories as $cat): ?>
                        <option value="<?php echo htmlspecialchars($cat['id']); ?>" <?php echo $filter_cat === $cat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="sort" class="filter-select" aria-label="Sort products">
                    <option value="default"    <?php echo $sort === 'default'    ? 'selected' : ''; ?>>Sort: Featured</option>
                    <option value="price_low"  <?php echo $sort === 'price_low'  ? 'selected' : ''; ?>>Price: Low → High</option>
                    <option value="price_high" <?php echo $sort === 'price_high' ? 'selected' : ''; ?>>Price: High → Low</option>
                    <option value="name_asc"   <?php echo $sort === 'name_asc'   ? 'selected' : ''; ?>>Name: A → Z</option>
                </select>

                <label class="filter-toggle" title="Show only in-stock items">
                    <input type="checkbox" name="in_stock" value="1" <?php echo $stock_only ? 'checked' : ''; ?> onchange="this.form.submit()">
                    In Stock Only
                </label>

                <button type="submit" class="reset-btn" style="background:var(--brand); color:#fff;">
                    <i class="fas fa-search"></i> Apply
                </button>

                <?php if ($search || $filter_cat || $stock_only || $sort !== 'default'): ?>
                    <a href="<?php echo htmlspecialchars($self); ?>" class="reset-btn">
                        <i class="fas fa-times"></i> Reset
                    </a>
                <?php endif; ?>
            </form>

            <?php if (!empty($products)): ?>
                <div class="products-grid" id="productsGrid">
                    <?php foreach ($products as $product): ?>
                        <?php
                        $pid = $product['id'];
                        $in_wishlist = in_array($pid, $wishlistIds);
                        $cart_qty = intval($cartQuantities[$pid] ?? 0);
                        $in_cart = $cart_qty > 0;
                        $stock_val = intval($product['stock'] ?? 0);
                        $is_cloudinary = !empty($product['image_url']) && strpos($product['image_url'], 'cloudinary.com') !== false;

                        $clean_name = html_entity_decode($product['name'] ?? '', ENT_QUOTES, 'UTF-8');
                        $clean_desc = html_entity_decode($product['description'] ?? '', ENT_QUOTES, 'UTF-8');
                        $clean_cat  = $product['category_name'] ?? 'Uncategorized';

                        if ($stock_val <= 0) {
                            $stock_class = 'out-of-stock';
                            $stock_text  = 'Out of Stock';
                        } elseif ($stock_val <= 5) {
                            $stock_class = 'low-stock';
                            $stock_text  = 'Only ' . $stock_val . ' left';
                        } else {
                            $stock_class = 'in-stock';
                            $stock_text  = 'In Stock';
                        }
                        ?>
                        <div class="product" data-product-id="<?php echo htmlspecialchars($pid); ?>">
                            <div class="product-image-container">
                                <button class="wishlist-btn <?php echo $in_wishlist ? 'active' : ''; ?>"
                                        data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                        data-product-name="<?php echo htmlspecialchars($clean_name); ?>"
                                        title="<?php echo $in_wishlist ? 'Remove from wishlist' : 'Add to wishlist'; ?>"
                                        aria-label="Toggle wishlist">
                                    <i class="<?php echo $in_wishlist ? 'fas' : 'far'; ?> fa-heart"></i>
                                </button>

                                <a href="product.php?id=<?php echo urlencode($pid); ?>" class="product-link">
                                    <img src="<?php echo htmlspecialchars(getProductImage($product['image'] ?? null, $product['image_url'] ?? null)); ?>"
                                         alt="<?php echo htmlspecialchars($clean_name); ?>"
                                         loading="lazy"
                                         onerror="this.onerror=null; this.src='uploads/products/no-image.png';">
                                </a>

                                <?php if ($is_cloudinary): ?>
                                    <span class="cloudinary-badge"><i class="fas fa-cloud"></i> Cloud</span>
                                <?php endif; ?>
                            </div>

                            <div class="product-body">
                                <div class="product-category"><?php echo htmlspecialchars($clean_cat); ?></div>

                                <a href="product.php?id=<?php echo urlencode($pid); ?>" class="product-link">
                                    <h3><?php echo htmlspecialchars($clean_name); ?></h3>
                                </a>

                                <p class="desc"><?php echo htmlspecialchars(substr($clean_desc, 0, 70)); ?><?php echo strlen($clean_desc) > 70 ? '…' : ''; ?></p>

                                <div class="price-row">
                                    <span class="price">Ksh <?php echo number_format($product['price'], 0); ?></span>
                                    <span class="stock-badge <?php echo $stock_class; ?>">
                                        <i class="fas fa-<?php echo $stock_val > 0 ? 'check-circle' : 'times-circle'; ?>"></i>
                                        <?php echo $stock_text; ?>
                                    </span>
                                </div>

                                <div class="product-actions" data-product-id="<?php echo htmlspecialchars($pid); ?>">
                                    <?php if ($stock_val <= 0): ?>
                                        <button class="add-to-cart" disabled>
                                            <i class="fas fa-ban"></i> Out of Stock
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
                                                data-product-name="<?php echo htmlspecialchars($clean_name); ?>"
                                                title="Add one more to cart">
                                            <i class="fas fa-plus"></i>
                                        </button>
                                    <?php else: ?>
                                        <button class="add-to-cart"
                                                data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                                data-product-name="<?php echo htmlspecialchars($clean_name); ?>">
                                            <i class="fas fa-shopping-cart"></i> Add to Cart
                                        </button>
                                    <?php endif; ?>

                                    <button class="add-to-wishlist-inline <?php echo $in_wishlist ? 'active' : ''; ?>"
                                            data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                            data-product-name="<?php echo htmlspecialchars($clean_name); ?>"
                                            title="<?php echo $in_wishlist ? 'Remove from wishlist' : 'Add to wishlist'; ?>"
                                            aria-label="Toggle wishlist">
                                        <i class="<?php echo $in_wishlist ? 'fas' : 'far'; ?> fa-heart"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="pagination">
                    <div class="pagination-info">
                        Showing <strong><?php echo $offset + 1; ?></strong>–<strong><?php echo min($offset + $per_page, $total_products); ?></strong> of <strong><?php echo $total_products; ?></strong> products
                    </div>
                    <div class="pagination-links">
                        <a href="?<?php echo buildShopQuery(['page' => max(1, $page - 1)]); ?>"
                           class="page-link <?php echo $page <= 1 ? 'disabled' : ''; ?>"
                           aria-label="Previous page">
                            <i class="fas fa-chevron-left"></i>
                        </a>

                        <?php
                        $startP = max(1, $page - 2);
                        $endP   = min($total_pages, $page + 2);

                        if ($startP > 1) {
                            echo '<a href="?' . buildShopQuery(['page' => 1]) . '" class="page-link">1</a>';
                            if ($startP > 2) echo '<span class="page-ellipsis">…</span>';
                        }

                        for ($i = $startP; $i <= $endP; $i++):
                        ?>
                            <a href="?<?php echo buildShopQuery(['page' => $i]); ?>"
                               class="page-link <?php echo $i === $page ? 'active' : ''; ?>">
                                <?php echo $i; ?>
                            </a>
                        <?php endfor; ?>

                        <?php if ($endP < $total_pages): ?>
                            <?php if ($endP < $total_pages - 1) echo '<span class="page-ellipsis">…</span>'; ?>
                            <a href="?<?php echo buildShopQuery(['page' => $total_pages]); ?>" class="page-link"><?php echo $total_pages; ?></a>
                        <?php endif; ?>

                        <a href="?<?php echo buildShopQuery(['page' => min($total_pages, $page + 1)]); ?>"
                           class="page-link <?php echo $page >= $total_pages ? 'disabled' : ''; ?>"
                           aria-label="Next page">
                            <i class="fas fa-chevron-right"></i>
                        </a>
                    </div>
                </div>

            <?php else: ?>
                <div class="no-products">
                    <i class="fas fa-box-open"></i>
                    <h3>No Products Found</h3>
                    <p>Try adjusting your search or filters<?php echo ($search || $filter_cat || $stock_only) ? ', or <a href="' . htmlspecialchars($self) . '" style="color:var(--brand);font-weight:600;">reset all filters</a>' : ''; ?>.</p>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php include "footer.php"; ?>

    <script>
        var isLoggedIn = <?php echo $isLoggedIn ? 'true' : 'false'; ?>;

        function showToast(message, type = 'success') {
            const toast = document.getElementById('toast');
            if (!toast) return;
            const icons = { success: 'fa-check-circle', error: 'fa-exclamation-circle', info: 'fa-info-circle' };
            toast.innerHTML = '<i class="fas ' + (icons[type] || icons.success) + '"></i><span>' + message + '</span>';
            toast.className = 'toast ' + type;
            void toast.offsetWidth;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 3000);
        }

        function updateCartBadge(count) {
            if (count === undefined) return;
            document.querySelectorAll('.cart-count, .cart-badge, .cart-badge-sm').forEach(b => b.textContent = count);
        }

        function switchCardToInCart(actionsRow, qty) {
            const productId = actionsRow.dataset.productId;
            const addBtn = actionsRow.querySelector('.add-to-cart');
            const productName = addBtn?.dataset.productName || '';
            const wishlistBtn = actionsRow.querySelector('.add-to-wishlist-inline');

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
                    setTimeout(() => { window.location.href = 'home.php'; }, 1500);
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
                        [heartBtn, inlineBtn].forEach(el => {
                            if (!el) return;
                            el.classList.toggle('active', added);
                            const icon = el.querySelector('i');
                            if (icon) icon.className = (added ? 'fas' : 'far') + ' fa-heart';
                            el.title = added ? 'Remove from wishlist' : 'Add to wishlist';
                        });
                        showToast(productName + (added ? ' added to wishlist' : ' removed from wishlist'), added ? 'success' : 'info');

                        if (data.wishlist_count !== undefined) {
                            document.querySelectorAll('.wishlist-badge, .wishlist-count').forEach(b => b.textContent = data.wishlist_count);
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
