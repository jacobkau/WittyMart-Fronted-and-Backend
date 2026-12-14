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

    $total_pages = (int)max(1, ceil($total_products / $per_page));
    $page        = (int)max(1, min((int)$page, $total_pages));
    $offset      = (int)(($page - 1) * $per_page);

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

function wmShopUrl($pageNum) {
    $params = $_GET;
    $params['page'] = (int)$pageNum;
    return '?' . http_build_query($params);
}

$total_products = (int)$total_products;
$total_pages    = (int)$total_pages;
$page           = (int)$page;
$offset         = (int)$offset;
$per_page       = (int)$per_page;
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
        html, body {
            margin: 0 !important;
            padding: 0 !important;
            box-sizing: border-box;
        }
        *, *::before, *::after { box-sizing: border-box; }

        body {
            background: #f7f8fa !important;
            color: #1a1a1a !important;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif !important;
            min-height: 100vh !important;
            display: flex !important;
            flex-direction: column !important;
            overflow-x: hidden !important;
        }

        body > header {
            flex: 0 0 auto !important;
            position: relative;
            z-index: 1000;
        }

        body > main, body > .wm-main {
            flex: 1 0 auto !important;
            width: 100% !important;
            max-width: 1280px !important;
            margin: 0 auto !important;
            padding: 24px 20px 60px !important;
            box-sizing: border-box !important;
            display: block !important;
            height: auto !important;
            min-height: 0 !important;
            overflow: visible !important;
            position: relative;
            z-index: 1;
        }

        body > footer {
            flex: 0 0 auto !important;
            position: relative !important;
            z-index: 1 !important;
            margin-top: 0 !important;
            clear: both !important;
            width: 100%;
        }

        .wm-shop-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }
        .wm-shop-header h2 {
            font-size: 28px;
            font-weight: 800;
            margin: 0;
            letter-spacing: -0.02em;
            color: #1a1a1a;
        }
        .wm-shop-header h2 span { color: #05573c; }
        .wm-shop-header p {
            margin: 4px 0 0;
            color: #6b7280;
            font-size: 14px;
        }

        .wm-count-pill {
            background: #fff;
            border: 1px solid #e5e7eb;
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 600;
            color: #6b7280;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        .wm-count-pill strong { color: #05573c; }

        .wm-toolbar {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 24px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }

        .wm-search {
            flex: 1 1 280px;
            position: relative;
            min-width: 220px;
        }
        .wm-search i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 14px;
            pointer-events: none;
        }
        .wm-search input {
            width: 100%;
            padding: 10px 14px 10px 38px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            background: #fafafa;
            font-size: 14px;
            color: #1a1a1a;
            transition: all 0.2s ease;
        }
        .wm-search input:focus {
            outline: none;
            border-color: #05573c;
            background: #fff;
            box-shadow: 0 0 0 3px rgba(5, 87, 60, 0.12);
        }

        .wm-select {
            padding: 10px 34px 10px 14px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            background-color: #fff;
            background-image: url("data:image/svg+xml;charset=US-ASCII,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20292.4%20292.4%22%3E%3Cpath%20fill%3D%22%236b7280%22%20d%3D%22M287%2069.4a17.6%2017.6%200%200%200-13-5.4H18.4c-5%200-9.3%201.8-12.9%205.4A17.6%2017.6%200%200%200%200%2082.2c0%205%201.8%209.3%205.4%2012.9l128%20127.9c3.6%203.6%207.8%205.4%2012.8%205.4s9.2-1.8%2012.8-5.4L287%2095c3.5-3.5%205.4-7.8%205.4-12.8%200-5-1.9-9.2-5.5-12.8z%22%2F%3E%3C%2Fsvg%3E");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 10px;
            font-size: 13px;
            font-weight: 500;
            color: #1a1a1a;
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            min-width: 140px;
        }
        .wm-select:focus { outline: none; border-color: #05573c; }

        .wm-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 10px 14px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            background: #fff;
            font-size: 13px;
            font-weight: 600;
            color: #6b7280;
            cursor: pointer;
            user-select: none;
        }
        .wm-toggle:hover { border-color: #05573c; color: #05573c; }
        .wm-toggle input { accent-color: #05573c; cursor: pointer; }

        .wm-btn {
            padding: 10px 14px;
            border: none;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            transition: all 0.2s ease;
        }
        .wm-btn-primary { background: #05573c; color: #fff; }
        .wm-btn-primary:hover { background: #03402c; }
        .wm-btn-ghost { background: #f3f4f6; color: #6b7280; }
        .wm-btn-ghost:hover { background: #e5e7eb; color: #1a1a1a; }

        .wm-grid {
            display: grid !important;
            grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)) !important;
            gap: 20px !important;
            margin-bottom: 28px !important;
        }

        .wm-card {
            background: #fff;
            border-radius: 12px;
            border: 1px solid #e5e7eb;
            overflow: hidden;
            transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
            display: flex;
            flex-direction: column;
            position: relative;
        }
        .wm-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.08);
            border-color: #d1d5db;
        }

        .wm-img-wrap {
            position: relative;
            width: 100%;
            height: 210px;
            overflow: hidden;
            background: #f3f4f6;
        }
        .wm-img-wrap img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.4s ease;
        }
        .wm-card:hover .wm-img-wrap img { transform: scale(1.06); }

        .wm-cloud {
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

        .wm-heart-top {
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
        .wm-heart-top:hover { transform: scale(1.1); color: #e91e63; }
        .wm-heart-top.active { color: #e91e63; }
        .wm-heart-top.loading { pointer-events: none; opacity: 0.7; }

        .wm-body {
            padding: 14px 16px 16px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .wm-cat {
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #6b7280;
            font-weight: 700;
            margin-bottom: 4px;
        }

        .wm-card a.wm-link { text-decoration: none; color: inherit; display: block; }
        .wm-card h3 {
            font-size: 15px;
            font-weight: 700;
            margin: 0 0 4px;
            color: #1a1a1a;
            line-height: 1.3;
            transition: color 0.2s ease;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            min-height: 39px;
        }
        .wm-card h3:hover { color: #05573c; }

        .wm-card p.wm-desc {
            font-size: 12.5px;
            color: #6b7280;
            margin: 4px 0 10px;
            line-height: 1.5;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .wm-price-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 10px;
            gap: 8px;
        }
        .wm-price {
            font-size: 18px;
            font-weight: 800;
            color: #05573c;
            letter-spacing: -0.01em;
        }

        .wm-stock {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .wm-stock.in { background: #dcfce7; color: #166534; }
        .wm-stock.low { background: #fef3c7; color: #92400e; }
        .wm-stock.out { background: #fee2e2; color: #991b1b; }

        .wm-actions {
            display: flex;
            gap: 8px;
            margin-top: auto;
            align-items: stretch;
            width: 100%;
        }

        .wm-cart-btn {
            background: #05573c;
            color: #fff;
            border: none;
            padding: 10px 12px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            transition: all 0.2s ease;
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
        .wm-cart-btn:hover:not(:disabled) { background: #03402c; }
        .wm-cart-btn:disabled { opacity: 0.65; cursor: not-allowed; background: #9ca3af; }
        .wm-cart-btn.added { background: #16a34a; }
        .wm-cart-btn.error { background: #dc2626; }

        .wm-in-cart {
            background: #e8f5f0;
            color: #05573c;
            border: 1.5px solid #05573c;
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
        .wm-in-cart .wm-qty {
            background: #05573c;
            color: #fff;
            font-size: 10.5px;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: 999px;
            min-width: 18px;
            text-align: center;
        }

        .wm-plus-btn {
            background: #05573c;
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
            transition: all 0.2s ease;
            flex-shrink: 0;
        }
        .wm-plus-btn:hover:not(:disabled) { background: #03402c; transform: scale(1.05); }
        .wm-plus-btn:disabled { opacity: 0.7; cursor: not-allowed; }

        .wm-heart-inline {
            background: #fff;
            color: #e91e63;
            border: 1.5px solid #fecdd3;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.2s ease;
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
        .wm-heart-inline:hover:not(:disabled) {
            background: #e91e63;
            color: #fff;
            border-color: #e91e63;
            transform: scale(1.05);
        }
        .wm-heart-inline.active {
            background: #e91e63;
            color: #fff;
            border-color: #e91e63;
        }
        .wm-heart-inline.active i { animation: wmHeartPop 0.4s ease; }
        .wm-heart-inline:disabled { opacity: 0.7; cursor: not-allowed; }

        @keyframes wmHeartPop {
            0% { transform: scale(1); }
            50% { transform: scale(1.4); }
            100% { transform: scale(1); }
        }

        .wm-pagination {
            display: flex !important;
            justify-content: space-between !important;
            align-items: center !important;
            flex-wrap: wrap !important;
            gap: 12px !important;
            padding: 16px 20px !important;
            background: #fff !important;
            border: 1px solid #e5e7eb !important;
            border-radius: 12px !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06) !important;
            margin: 0 0 24px 0 !important;
            visibility: visible !important;
            opacity: 1 !important;
            height: auto !important;
            max-height: none !important;
            overflow: visible !important;
            position: relative !important;
            z-index: 2 !important;
        }

        .wm-page-info {
            font-size: 13px !important;
            color: #6b7280 !important;
            display: inline-block !important;
            visibility: visible !important;
            opacity: 1 !important;
        }
        .wm-page-info strong { color: #05573c !important; }

        .wm-page-links {
            display: flex !important;
            gap: 4px !important;
            flex-wrap: wrap !important;
            align-items: center !important;
            visibility: visible !important;
            opacity: 1 !important;
            height: auto !important;
            max-height: none !important;
            overflow: visible !important;
        }

        a.wm-page-link, span.wm-page-link {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            min-width: 36px !important;
            height: 36px !important;
            padding: 0 10px !important;
            border-radius: 8px !important;
            background: #fff !important;
            border: 1px solid #e5e7eb !important;
            color: #6b7280 !important;
            text-decoration: none !important;
            font-size: 13px !important;
            font-weight: 600 !important;
            visibility: visible !important;
            opacity: 1 !important;
            box-sizing: border-box !important;
            line-height: 1 !important;
            transition: all 0.2s ease !important;
        }
        a.wm-page-link:hover {
            border-color: #05573c !important;
            color: #05573c !important;
            background: #e8f5f0 !important;
        }
        a.wm-page-link.wm-active,
        span.wm-page-link.wm-active {
            background: #05573c !important;
            border-color: #05573c !important;
            color: #fff !important;
            box-shadow: 0 2px 8px rgba(5, 87, 60, 0.25) !important;
        }
        a.wm-page-link.wm-disabled,
        span.wm-page-link.wm-disabled {
            opacity: 0.4 !important;
            pointer-events: none !important;
            cursor: not-allowed !important;
        }
        span.wm-page-ellipsis {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            min-width: 36px !important;
            height: 36px !important;
            color: #9ca3af !important;
            font-weight: 700 !important;
        }

        .wm-empty {
            text-align: center;
            padding: 80px 20px;
            color: #6b7280;
            background: #fff;
            border: 1px dashed #e5e7eb;
            border-radius: 12px;
        }
        .wm-empty i { font-size: 56px; display: block; margin-bottom: 16px; opacity: 0.3; }
        .wm-empty h3 { font-size: 20px; margin: 0 0 8px; color: #1a1a1a; font-weight: 700; }
        .wm-empty p { margin: 0; font-size: 14px; }

        .wm-toast {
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
        .wm-toast.show { transform: translateY(0); opacity: 1; }
        .wm-toast.success { background: #16a34a; }
        .wm-toast.error   { background: #dc2626; }
        .wm-toast.info    { background: #2563eb; }

        @media (max-width: 768px) {
            body > main, body > .wm-main { padding: 16px 14px 40px !important; }
            .wm-shop-header h2 { font-size: 22px; }
            .wm-grid {
                grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)) !important;
                gap: 14px !important;
            }
            .wm-img-wrap { height: 150px; }
            .wm-body { padding: 12px; }
            .wm-card h3 { font-size: 13.5px; min-height: 36px; }
            .wm-card p.wm-desc { display: none; }
            .wm-price { font-size: 15px; }
            .wm-cart-btn, .wm-in-cart { font-size: 12px; padding: 8px 8px; }
            .wm-heart-inline, .wm-plus-btn { width: 36px; min-width: 36px; height: 36px; font-size: 13px; }
            .wm-select, .wm-search input, .wm-toggle { font-size: 13px; padding: 9px 12px; }
            .wm-select { padding-right: 30px; min-width: 120px; }
            .wm-pagination { padding: 12px 14px !important; }
            a.wm-page-link, span.wm-page-link {
                min-width: 32px !important;
                height: 32px !important;
                padding: 0 8px !important;
                font-size: 12px !important;
            }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <div id="wmToast" class="wm-toast"></div>

    <main class="wm-main">
        <section class="products-section">
            <div class="wm-shop-header">
                <div>
                    <h2>Our <span>Smart Picks</span></h2>
                    <p>Curated products across electronics, fashion, home &amp; more.</p>
                </div>
                <div class="wm-count-pill">
                    <i class="fas fa-box"></i> <strong><?php echo $total_products; ?></strong> products available
                </div>
            </div>

            <form method="GET" action="<?php echo htmlspecialchars($self); ?>" class="wm-toolbar" id="shopFilterForm">
                <div class="wm-search">
                    <i class="fas fa-search"></i>
                    <input type="text" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search products by name, description, SKU..." autocomplete="off">
                </div>

                <select name="category" class="wm-select" aria-label="Filter by category">
                    <option value="">All Categories</option>
                    <?php foreach ($allCategories as $cat): ?>
                        <option value="<?php echo htmlspecialchars($cat['id']); ?>" <?php echo $filter_cat === $cat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="sort" class="wm-select" aria-label="Sort products">
                    <option value="default"    <?php echo $sort === 'default'    ? 'selected' : ''; ?>>Sort: Featured</option>
                    <option value="price_low"  <?php echo $sort === 'price_low'  ? 'selected' : ''; ?>>Price: Low → High</option>
                    <option value="price_high" <?php echo $sort === 'price_high' ? 'selected' : ''; ?>>Price: High → Low</option>
                    <option value="name_asc"   <?php echo $sort === 'name_asc'   ? 'selected' : ''; ?>>Name: A → Z</option>
                </select>

                <label class="wm-toggle" title="Show only in-stock items">
                    <input type="checkbox" name="in_stock" value="1" <?php echo $stock_only ? 'checked' : ''; ?> onchange="this.form.submit()">
                    In Stock Only
                </label>

                <button type="submit" class="wm-btn wm-btn-primary">
                    <i class="fas fa-search"></i> Apply
                </button>

                <?php if ($search || $filter_cat || $stock_only || $sort !== 'default'): ?>
                    <a href="<?php echo htmlspecialchars($self); ?>" class="wm-btn wm-btn-ghost">
                        <i class="fas fa-times"></i> Reset
                    </a>
                <?php endif; ?>
            </form>

            <?php if (!empty($products)): ?>
                <div class="wm-grid" id="wmProductsGrid">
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
                            $stock_class = 'out';
                            $stock_text  = 'Out of Stock';
                        } elseif ($stock_val <= 5) {
                            $stock_class = 'low';
                            $stock_text  = 'Only ' . $stock_val . ' left';
                        } else {
                            $stock_class = 'in';
                            $stock_text  = 'In Stock';
                        }
                        ?>
                        <div class="wm-card" data-product-id="<?php echo htmlspecialchars($pid); ?>">
                            <div class="wm-img-wrap">
                                <button class="wm-heart-top <?php echo $in_wishlist ? 'active' : ''; ?>"
                                        data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                        data-product-name="<?php echo htmlspecialchars($clean_name); ?>"
                                        title="<?php echo $in_wishlist ? 'Remove from wishlist' : 'Add to wishlist'; ?>"
                                        aria-label="Toggle wishlist">
                                    <i class="<?php echo $in_wishlist ? 'fas' : 'far'; ?> fa-heart"></i>
                                </button>

                                <a href="product.php?id=<?php echo urlencode($pid); ?>" class="wm-link">
                                    <img src="<?php echo htmlspecialchars(getProductImage($product['image'] ?? null, $product['image_url'] ?? null)); ?>"
                                         alt="<?php echo htmlspecialchars($clean_name); ?>"
                                         loading="lazy"
                                         onerror="this.onerror=null; this.src='uploads/products/no-image.png';">
                                </a>

                                <?php if ($is_cloudinary): ?>
                                    <span class="wm-cloud"><i class="fas fa-cloud"></i> Cloud</span>
                                <?php endif; ?>
                            </div>

                            <div class="wm-body">
                                <div class="wm-cat"><?php echo htmlspecialchars($clean_cat); ?></div>

                                <a href="product.php?id=<?php echo urlencode($pid); ?>" class="wm-link">
                                    <h3><?php echo htmlspecialchars($clean_name); ?></h3>
                                </a>

                                <p class="wm-desc"><?php echo htmlspecialchars(substr($clean_desc, 0, 70)); ?><?php echo strlen($clean_desc) > 70 ? '…' : ''; ?></p>

                                <div class="wm-price-row">
                                    <span class="wm-price">Ksh <?php echo number_format($product['price'], 0); ?></span>
                                    <span class="wm-stock <?php echo $stock_class; ?>">
                                        <i class="fas fa-<?php echo $stock_val > 0 ? 'check-circle' : 'times-circle'; ?>"></i>
                                        <?php echo $stock_text; ?>
                                    </span>
                                </div>

                                <div class="wm-actions" data-product-id="<?php echo htmlspecialchars($pid); ?>">
                                    <?php if ($stock_val <= 0): ?>
                                        <button class="wm-cart-btn" disabled>
                                            <i class="fas fa-ban"></i> Out of Stock
                                        </button>
                                    <?php elseif ($in_cart): ?>
                                        <span class="wm-in-cart" title="Item is in your cart">
                                            <i class="fas fa-check-circle"></i>
                                            In Cart
                                            <span class="wm-qty"><?php echo $cart_qty; ?></span>
                                        </span>

                                        <button type="button"
                                                class="wm-plus-btn"
                                                data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                                data-product-name="<?php echo htmlspecialchars($clean_name); ?>"
                                                title="Add one more to cart">
                                            <i class="fas fa-plus"></i>
                                        </button>
                                    <?php else: ?>
                                        <button class="wm-cart-btn"
                                                data-product-id="<?php echo htmlspecialchars($pid); ?>"
                                                data-product-name="<?php echo htmlspecialchars($clean_name); ?>">
                                            <i class="fas fa-shopping-cart"></i> Add to Cart
                                        </button>
                                    <?php endif; ?>

                                    <button class="wm-heart-inline <?php echo $in_wishlist ? 'active' : ''; ?>"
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

                <?php
                $startP = (int)max(1, $page - 2);
                $endP   = (int)min($total_pages, $page + 2);
                $rangeStart = (int)min($offset + 1, $total_products);
                $rangeEnd   = (int)min($offset + $per_page, $total_products);
                ?>
                <div class="wm-pagination">
                    <div class="wm-page-info">
                        Showing <strong><?php echo $rangeStart; ?></strong>–<strong><?php echo $rangeEnd; ?></strong> of <strong><?php echo $total_products; ?></strong> products
                    </div>
                    <div class="wm-page-links">
                        <?php if ($page > 1): ?>
                            <a href="<?php echo htmlspecialchars(wmShopUrl((int)($page - 1))); ?>" class="wm-page-link" aria-label="Previous page"><i class="fas fa-chevron-left"></i></a>
                        <?php else: ?>
                            <span class="wm-page-link wm-disabled" aria-label="Previous page"><i class="fas fa-chevron-left"></i></span>
                        <?php endif; ?>

                        <?php if ($startP > 1): ?>
                            <a href="<?php echo htmlspecialchars(wmShopUrl(1)); ?>" class="wm-page-link">1</a>
                            <?php if ($startP > 2): ?><span class="wm-page-ellipsis">…</span><?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = (int)$startP; $i <= (int)$endP; $i++): ?>
                            <?php if ($i === (int)$page): ?>
                                <span class="wm-page-link wm-active"><?php echo (int)$i; ?></span>
                            <?php else: ?>
                                <a href="<?php echo htmlspecialchars(wmShopUrl((int)$i)); ?>" class="wm-page-link"><?php echo (int)$i; ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($endP < $total_pages): ?>
                            <?php if ($endP < ((int)$total_pages - 1)): ?><span class="wm-page-ellipsis">…</span><?php endif; ?>
                            <a href="<?php echo htmlspecialchars(wmShopUrl((int)$total_pages)); ?>" class="wm-page-link"><?php echo (int)$total_pages; ?></a>
                        <?php endif; ?>

                        <?php if ($page < $total_pages): ?>
                            <a href="<?php echo htmlspecialchars(wmShopUrl((int)($page + 1))); ?>" class="wm-page-link" aria-label="Next page"><i class="fas fa-chevron-right"></i></a>
                        <?php else: ?>
                            <span class="wm-page-link wm-disabled" aria-label="Next page"><i class="fas fa-chevron-right"></i></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="wm-empty">
                    <i class="fas fa-box-open"></i>
                    <h3>No Products Found</h3>
                    <p>Try adjusting your search or filters<?php echo ($search || $filter_cat || $stock_only) ? ', or <a href="' . htmlspecialchars($self) . '" style="color:#05573c;font-weight:600;">reset all filters</a>' : ''; ?>.</p>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php include "footer.php"; ?>

    <script>
        var isLoggedIn = <?php echo $isLoggedIn ? 'true' : 'false'; ?>;

        function showToast(message, type) {
            type = type || 'success';
            const toast = document.getElementById('wmToast');
            if (!toast) return;
            const icons = { success: 'fa-check-circle', error: 'fa-exclamation-circle', info: 'fa-info-circle' };
            toast.innerHTML = '<i class="fas ' + (icons[type] || icons.success) + '"></i><span>' + message + '</span>';
            toast.className = 'wm-toast ' + type;
            void toast.offsetWidth;
            toast.classList.add('show');
            setTimeout(function() { toast.classList.remove('show'); }, 3000);
        }

        function updateCartBadge(count) {
            if (count === undefined) return;
            document.querySelectorAll('.cart-count, .cart-badge, .cart-badge-sm').forEach(function(b) { b.textContent = count; });
        }

        function switchCardToInCart(actionsRow, qty) {
            const productId = actionsRow.dataset.productId;
            const addBtn = actionsRow.querySelector('.wm-cart-btn');
            const productName = addBtn ? (addBtn.dataset.productName || '') : '';
            const heartBtn = actionsRow.querySelector('.wm-heart-inline');

            if (addBtn) addBtn.remove();

            const html =
                '<span class="wm-in-cart" title="Item is in your cart">' +
                    '<i class="fas fa-check-circle"></i> In Cart ' +
                    '<span class="wm-qty">' + qty + '</span>' +
                '</span>' +
                '<button type="button" class="wm-plus-btn" data-product-id="' + productId + '" data-product-name="' + productName.replace(/"/g, '&quot;') + '" title="Add one more to cart"><i class="fas fa-plus"></i></button>';

            if (heartBtn) heartBtn.insertAdjacentHTML('beforebegin', html);
            else actionsRow.insertAdjacentHTML('afterbegin', html);

            attachAddMoreHandler(actionsRow.querySelector('.wm-plus-btn'));
        }

        function attachCartHandler(button) {
            if (!button) return;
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
                const actionsRow = this.closest('.wm-actions');
                const originalText = this.innerHTML;

                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding...';

                const formData = new FormData();
                formData.append('ajax_action', 'add_to_cart');
                formData.append('product_id', productId);
                formData.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: formData })
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    if (data.success) {
                        button.innerHTML = '<i class="fas fa-check"></i> Added!';
                        button.classList.add('added');
                        showToast(productName + ' added to cart!', 'success');
                        updateCartBadge(data.cart_count);
                        setTimeout(function() { switchCardToInCart(actionsRow, 1); }, 600);
                    } else {
                        button.innerHTML = originalText;
                        button.disabled = false;
                        showToast(data.message || 'Failed to add to cart', 'error');
                    }
                })
                .catch(function(error) {
                    console.error('Error:', error);
                    button.innerHTML = originalText;
                    button.disabled = false;
                    showToast('An error occurred. Please try again.', 'error');
                });
            });
        }

        function attachAddMoreHandler(btn) {
            if (!btn) return;
            btn.addEventListener('click', function(e) {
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
                const actionsRow = this.closest('.wm-actions');
                const originalHTML = this.innerHTML;

                this.disabled = true;
                this.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

                const formData = new FormData();
                formData.append('ajax_action', 'add_to_cart');
                formData.append('product_id', productId);
                formData.append('quantity', 1);

                fetch('cart.php', { method: 'POST', body: formData })
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    btn.disabled = false;
                    btn.innerHTML = originalHTML;

                    if (data.success) {
                        const pill = actionsRow.querySelector('.wm-in-cart .wm-qty');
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
                .catch(function(error) {
                    console.error('Error:', error);
                    btn.disabled = false;
                    btn.innerHTML = originalHTML;
                    showToast('An error occurred. Please try again.', 'error');
                });
            });
        }

        function toggleWishlist(btn) {
            const productId = btn.dataset.productId;
            const productName = btn.dataset.productName;
            const wrapper = btn.closest('.wm-card');

            if (!isLoggedIn) {
                showToast('Please login to use your wishlist', 'info');
                setTimeout(function() { window.location.href = 'home.php'; }, 1500);
                return;
            }

            const heartTop = wrapper.querySelector('.wm-heart-top');
            const heartInline = wrapper.querySelector('.wm-heart-inline');

            if (heartTop) heartTop.classList.add('loading');
            if (heartInline) heartInline.disabled = true;

            const formData = new FormData();
            formData.append('ajax_action', 'toggle_wishlist');
            formData.append('product_id', productId);

            fetch('wishlist.php', { method: 'POST', body: formData })
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    if (data.success) {
                        const added = data.added;
                        [heartTop, heartInline].forEach(function(el) {
                            if (!el) return;
                            el.classList.toggle('active', added);
                            const icon = el.querySelector('i');
                            if (icon) icon.className = (added ? 'fas' : 'far') + ' fa-heart';
                            el.title = added ? 'Remove from wishlist' : 'Add to wishlist';
                        });
                        showToast(productName + (added ? ' added to wishlist' : ' removed from wishlist'), added ? 'success' : 'info');

                        if (data.wishlist_count !== undefined) {
                            document.querySelectorAll('.wishlist-badge, .wishlist-count').forEach(function(b) { b.textContent = data.wishlist_count; });
                        }
                    } else {
                        showToast(data.message || 'Could not update wishlist', 'error');
                    }
                })
                .catch(function() {
                    showToast('An error occurred. Please try again.', 'error');
                })
                .finally(function() {
                    if (heartTop) heartTop.classList.remove('loading');
                    if (heartInline) heartInline.disabled = false;
                });
        }

        document.querySelectorAll('.wm-cart-btn').forEach(attachCartHandler);
        document.querySelectorAll('.wm-plus-btn').forEach(attachAddMoreHandler);

        document.querySelectorAll('.wm-heart-top, .wm-heart-inline').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                toggleWishlist(this);
            });
        });
    </script>
</body>
</html>
