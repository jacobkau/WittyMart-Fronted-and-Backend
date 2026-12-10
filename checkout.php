<?php
require_once 'includes/config.php';
require_once 'includes/cloudinary_helper.php';

if (!isset($_SESSION['user_id'])) {
    $_SESSION['redirect_after_login'] = 'checkout.php';
    header('Location: home.php');
    exit();
}

$user_id   = $_SESSION['user_id'];
$user_name = $_SESSION['user_name'] ?? '';
$user      = getCurrentUser();

$cartItems = [];
$total     = 0;
$error     = '';
$order_error = '';

$PAYBILL_NUMBER = '247247';

function mongoPrice($v) {
    if ($v instanceof MongoDB\BSON\Decimal128) return (float)$v->__toString();
    return (float)($v ?? 0);
}

// ============================================
// LOAD CART
// ============================================
try {
    $cartCursor   = $db->selectCollection('cart')->find(
        ['user_id' => $user_id],
        ['sort' => ['created_at' => -1]]
    );
    $productsColl = $db->selectCollection('products');
    foreach ($cartCursor as $c) {
        try {
            $p = $productsColl->findOne(['_id' => new MongoDB\BSON\ObjectId($c['product_id'])]);
        } catch (Exception $e) { continue; }
        if (!$p) continue;

        $price = mongoPrice($p['price'] ?? 0);
        $qty   = (int)$c['quantity'];

        $cartItems[] = [
            'cart_id'    => (string)$c['_id'],
            'product_id' => $c['product_id'],
            'quantity'   => $qty,
            'name'       => $p['name'] ?? '',
            'price'      => $price,
            'image'      => $p['image'] ?? null,
            'image_url'  => $p['image_url'] ?? null,
            'stock'      => (int)($p['stock'] ?? 0),
        ];
        $total += $price * $qty;
    }
} catch (Exception $e) {
    error_log('Cart error: ' . $e->getMessage());
    $error = 'Could not load cart items.';
}

if (empty($cartItems)) {
    header('Location: cart.php');
    exit();
}

// ============================================
// LOAD ADDRESSES
// ============================================
$userAddresses = [];
try {
    $addrCursor = $db->selectCollection('user_addresses')->find(
        ['user_id' => $user_id],
        ['sort' => ['is_default' => -1, 'created_at' => -1]]
    );
    foreach ($addrCursor as $a) {
        $a['id'] = (string)$a['_id'];
        $a['is_default'] = (bool)($a['is_default'] ?? false);
        $userAddresses[] = $a;
    }
} catch (Exception $e) {
    error_log('Addresses load: ' . $e->getMessage());
}

$selectedAddressId = $_SESSION['selected_address_id'] ?? '';
$selectedAddress   = null;
$isPickup          = ($selectedAddressId === 'pickup');

if (!$isPickup && $selectedAddressId) {
    foreach ($userAddresses as $a) {
        if ($a['id'] === $selectedAddressId) { $selectedAddress = $a; break; }
    }
}
if (!$isPickup && !$selectedAddress && !empty($userAddresses)) {
    foreach ($userAddresses as $a) if ($a['is_default']) { $selectedAddress = $a; break; }
    if (!$selectedAddress) $selectedAddress = $userAddresses[0];
    $selectedAddressId = $selectedAddress['id'];
    $_SESSION['selected_address_id'] = $selectedAddressId;
}

if (!$isPickup && !$selectedAddress) {
    $_SESSION['flash_error'] = 'Please add a delivery address before checkout.';
    header('Location: cart.php');
    exit();
}

// ============================================
// COUPON
// ============================================
$couponCode = '';
$discount   = 0;
if (!empty($_SESSION['coupon'])) {
    $couponCode = $_SESSION['coupon']['code'];
    $discount   = floatval($_SESSION['coupon']['discount']);
}
$totalAfterDiscount = max(0, $total - $discount);

// ============================================
// TRANSPORT FEE
// ============================================
function countyTransportFee($county) {
    if ($county === '__PICKUP__') return 0;
    $nearby = ['Nairobi','Kiambu','Machakos','Kajiado',"Murang'a",'Nyeri','Kirinyaga','Embu','Nakuru'];
    $mid    = ['Mombasa','Kisumu','Uasin Gishu','Kakamega','Meru','Laikipia','Bungoma','Kisii','Nyamira','Kericho','Bomet','Narok'];
    if (in_array($county, $nearby, true)) return 100;
    if (in_array($county, $mid, true))    return 150;
    return 200;
}

$transportFee = $isPickup ? 0 : countyTransportFee($selectedAddress['county']);
$grandTotal   = $totalAfterDiscount + $transportFee;

// ============================================
// HANDLE ORDER SUBMISSION
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    try {
        $payment_method  = sanitize($_POST['payment_method'] ?? '');
        $post_address_id = $_POST['address_id'] ?? '';
        $mpesa_phone     = sanitize($_POST['mpesa_phone'] ?? '');

        $isPickupPost = ($post_address_id === 'pickup');
        $validAddress = null;

        if (!$isPickupPost) {
            foreach ($userAddresses as $a) {
                if ($a['id'] === $post_address_id) { $validAddress = $a; break; }
            }
        }

        if (!$isPickupPost && !$validAddress) {
            $order_error = 'Please select a valid delivery address.';
        } elseif (empty($payment_method)) {
            $order_error = 'Please select a payment method.';
        } elseif ($payment_method === 'mpesa' && empty($mpesa_phone)) {
            $order_error = 'Please enter the M-Pesa phone number.';
        } else {
            if ($payment_method === 'mpesa' || $payment_method === 'paybill') {
                $payment_status = 'awaiting_payment';
            } else {
                $payment_status = 'pending';
            }

            // Optimistic stock check
            $stock_error = false;
            foreach ($cartItems as $item) {
                $p = $productsColl->findOne(['_id' => new MongoDB\BSON\ObjectId($item['product_id'])]);
                if (!$p || (int)($p['stock'] ?? 0) < $item['quantity']) {
                    $name = $p['name'] ?? $item['name'];
                    $order_error = "Product '{$name}' has insufficient stock.";
                    $stock_error = true;
                    break;
                }
            }

            if ($stock_error) {
                // nothing to roll back
            } else {
                if ($isPickupPost) {
                    $shipping_fee          = 0;
                    $shipping_address      = 'WittyMart Headquarters, Nairobi CBD (Office Pickup)';
                    $shipping_city         = 'Nairobi';
                    $delivery_county       = '__PICKUP__';
                    $delivery_phone        = $user['phone'] ?? '';
                    $delivery_recipient    = $user_name ?: 'Customer';
                    $address_id            = null;
                    $delivery_instructions = 'Office Pickup — customer will collect at WittyMart HQ, Nairobi CBD.';
                } else {
                    $transportFee      = countyTransportFee($validAddress['county']);
                    $shipping_fee      = $transportFee;
                    $shipping_address  = trim(
                        $validAddress['address_line'] . ', ' .
                        $validAddress['county'] .
                        (!empty($validAddress['city']) ? ', ' . $validAddress['city'] : '')
                    );
                    $shipping_city     = $validAddress['city'] ?? '';
                    $delivery_county   = $validAddress['county'];
                    $delivery_phone    = $validAddress['phone'];
                    $delivery_recipient = $validAddress['recipient_name'];
                    $address_id        = $validAddress['id'];
                    $delivery_instructions = $validAddress['delivery_instructions'] ?? '';
                }

                $order_total = $totalAfterDiscount + $shipping_fee;

                // Unique order number
                $ordersColl = $db->selectCollection('orders');
                $order_number = null;
                for ($i = 0; $i < 5; $i++) {
                    $candidate = 'ORD-' . date('Ymd') . '-' . str_pad(random_int(1, 99999), 5, '0', STR_PAD_LEFT);
                    if (!$ordersColl->findOne(['order_number' => $candidate])) {
                        $order_number = $candidate; break;
                    }
                }
                if (!$order_number) throw new Exception('Order number generation failed.');

                $paybill_number  = null;
                $paybill_account = null;
                if ($payment_method === 'paybill') {
                    $paybill_number  = $PAYBILL_NUMBER;
                    $paybill_account = $order_number;
                }

                $result = $ordersColl->insertOne([
                    'user_id'               => $user_id,
                    'order_number'          => $order_number,
                    'total'                 => (float)$order_total,
                    'shipping_fee'          => (float)$shipping_fee,
                    'status'                => 'pending',
                    'payment_method'        => $payment_method,
                    'payment_status'        => $payment_status,
                    'shipping_address'      => $shipping_address,
                    'shipping_city'         => $shipping_city,
                    'delivery_instructions' => $delivery_instructions,
                    'delivery_county'       => $delivery_county,
                    'delivery_phone'        => $delivery_phone,
                    'delivery_recipient'    => $delivery_recipient,
                    'address_id'            => $address_id,
                    'mpesa_phone'           => $mpesa_phone ?: null,
                    'coupon_code'           => $couponCode ?: null,
                    'coupon_discount'       => $discount > 0 ? (float)$discount : null,
                    'paybill_number'        => $paybill_number,
                    'paybill_account'       => $paybill_account,
                    'created_at'            => new MongoDB\BSON\UTCDateTime(),
                ]);
                $order_id = (string)$result->getInsertedId();

                // Order items + decrement stock
                $itemsColl = $db->selectCollection('order_items');
                $orderItemsBatch = [];
                foreach ($cartItems as $item) {
                    $item_total = $item['price'] * $item['quantity'];
                    $orderItemsBatch[] = [
                        'order_id'     => $order_id,
                        'product_id'   => $item['product_id'],
                        'product_name' => $item['name'],
                        'quantity'     => (int)$item['quantity'],
                        'price'        => (float)$item['price'],
                        'total'        => (float)$item_total,
                    ];

                    // Conditional decrement — only succeeds if stock is still sufficient
                    $decr = $productsColl->updateOne(
                        [
                            '_id'   => new MongoDB\BSON\ObjectId($item['product_id']),
                            'stock' => ['$gte' => (int)$item['quantity']],
                        ],
                        ['$inc' => ['stock' => -(int)$item['quantity']]]
                    );
                    if ($decr->getModifiedCount() === 0) {
                        throw new Exception("Stock changed for '{$item['name']}'.");
                    }
                }
                if (!empty($orderItemsBatch)) {
                    $itemsColl->insertMany($orderItemsBatch);
                }

                // Coupon usage
                if (!empty($_SESSION['coupon']['id'])) {
                    $couponId    = $_SESSION['coupon']['id'];
                    $discountAmt = (float)($_SESSION['coupon']['discount'] ?? 0);

                    try {
                        $db->selectCollection('coupons')->updateOne(
                            ['_id' => new MongoDB\BSON\ObjectId($couponId)],
                            ['$inc' => ['used_count' => 1]]
                        );
                    } catch (Exception $e) {
                        error_log('Coupon increment failed: ' . $e->getMessage());
                    }

                    try {
                        $db->selectCollection('coupon_usages')->insertOne([
                            'coupon_id'       => $couponId,
                            'user_id'         => $user_id,
                            'order_id'        => $order_id,
                            'discount_amount' => $discountAmt,
                            'used_at'         => new MongoDB\BSON\UTCDateTime(),
                        ]);
                    } catch (Exception $e) {
                        error_log('Coupon usage log failed: ' . $e->getMessage());
                    }
                }

                // Clear cart
                $db->selectCollection('cart')->deleteMany(['user_id' => $user_id]);

                logActivity('order_placed', 'Order #' . $order_number, $user_id, $user_name);

                $stk_needed = ($payment_method === 'mpesa') && !empty($mpesa_phone);

                $_SESSION['order_success'] = true;
                $_SESSION['order_number']  = $order_number;
                $_SESSION['order_id']      = $order_id;
                $_SESSION['stk_needed']    = $stk_needed;
                $_SESSION['stk_phone']     = $mpesa_phone;
                $_SESSION['stk_amount']    = $order_total;
                $_SESSION['stk_reference'] = 'ORD' . $order_id;

                unset($_SESSION['selected_address_id'], $_SESSION['coupon'], $_SESSION['delivery']);

                header('Location: order_confirmation.php');
                exit();
            }
        }
    } catch (Exception $e) {
        error_log('Checkout error: ' . $e->getMessage());
        $order_error = 'An error occurred while processing your order. Please try again.';
    }
}

$page_title = 'Checkout';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - WittyMart</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .checkout-container { display: grid; grid-template-columns: 3fr 2fr; gap: 30px; margin: 20px 0; }
        .checkout-form, .order-summary { background: #fff; padding: 30px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); }
        .order-summary { position: sticky; top: 20px; align-self: start; }
        .checkout-form h2, .order-summary h2 { margin-top: 0; margin-bottom: 20px; color: #333; display: flex; align-items: center; gap: 8px; }
        .order-summary h2 { border-bottom: 2px solid #f0f0f0; padding-bottom: 15px; }

        .checkout-address { background: #f0faf5; border: 2px solid #05573c; border-radius: 10px; padding: 16px 18px; margin-bottom: 20px; position: relative; }
        .checkout-address.pickup { background: #d4edda; border-color: #28a745; }
        .checkout-address .addr-label { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 10px; background: #05573c; color: #fff; margin-bottom: 8px; text-transform: uppercase; }
        .checkout-address.pickup .addr-label { background: #28a745; }
        .checkout-address .addr-recipient { font-weight: 700; color: #222; font-size: 15px; margin-bottom: 4px; }
        .checkout-address .addr-line { color: #444; font-size: 14px; line-height: 1.6; }
        .checkout-address .addr-phone { color: #666; font-size: 13px; margin-top: 4px; }
        .checkout-address .addr-instructions { font-size: 13px; color: #666; font-style: italic; margin-top: 8px; padding-top: 8px; border-top: 1px dashed #cfe6dd; }
        .checkout-address .change-addr-link { position: absolute; top: 14px; right: 16px; font-size: 13px; font-weight: 600; color: #05573c; text-decoration: none; }
        .checkout-address.pickup .change-addr-link { color: #155724; }

        .payment-methods { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin-top: 8px; }
        .payment-methods label { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 14px 16px; border: 2px solid #e0e0e0; border-radius: 10px; cursor: pointer; transition: all 0.2s; text-align: center; }
        .payment-methods label:hover { border-color: #05573c; }
        .payment-methods label.selected { border-color: #05573c; background: #f0faf5; }
        .payment-methods input[type=radio] { display: none; }
        .payment-methods i { font-size: 22px; }
        .payment-methods .pm-label { font-size: 13px; font-weight: 700; color: #333; }
        .payment-methods .pm-sub { font-size: 11px; color: #888; }

        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: #555; font-size: 14px; }
        .form-group input[type=text], .form-group input[type=tel] { width: 100%; padding: 12px 14px; border: 2px solid #e0e0e0; border-radius: 8px; font-size: 14px; transition: all 0.2s; }
        .form-group input:focus { outline: none; border-color: #05573c; box-shadow: 0 0 0 3px rgba(5,87,60,0.1); }

        .btn-place-order { width: 100%; padding: 15px; background: #05573c; color: #fff; border: none; border-radius: 8px; font-size: 17px; font-weight: 700; cursor: pointer; margin-top: 10px; display: flex; align-items: center; justify-content: center; gap: 10px; transition: all 0.2s; }
        .btn-place-order:hover:not(:disabled) { background: #03402c; }
        .btn-place-order:disabled { opacity: 0.7; cursor: not-allowed; }

        .order-item { display: flex; gap: 15px; padding: 10px 0; border-bottom: 1px solid #f0f0f0; }
        .order-item:last-child { border-bottom: none; }
        .order-item img { width: 60px; height: 60px; object-fit: cover; border-radius: 6px; background: #f5f5f5; }
        .order-item-details { flex: 1; min-width: 0; }
        .order-item-details h4 { margin: 0 0 3px; font-size: 14px; color: #333; }
        .order-item-details .item-price { font-size: 13px; color: #05573c; font-weight: 600; }
        .order-item-details .item-quantity { font-size: 12px; color: #888; }

        .order-totals { margin-top: 20px; padding-top: 15px; border-top: 2px solid #f0f0f0; }
        .order-totals .total-row { display: flex; justify-content: space-between; padding: 8px 0; font-size: 15px; color: #555; }
        .order-totals .total-row.discount { color: #28a745; font-weight: 600; }
        .order-totals .total-row.pickup-row { color: #28a745; font-weight: 700; }
        .order-totals .total-row.grand-total { font-size: 20px; font-weight: 700; color: #05573c; border-top: 2px solid #05573c; padding-top: 15px; margin-top: 5px; }

        .alert-error { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

        .mpesa-info { background: #d1ecf1; color: #0c5460; padding: 12px 14px; border-radius: 8px; font-size: 13px; margin-top: 8px; display: flex; gap: 8px; align-items: flex-start; }
        .mpesa-info.paybill { background: #fff3cd; color: #856404; border-left: 4px solid #ffc107; }
        .paybill-details { margin-top: 10px; padding: 12px 14px; background: #fff; border-radius: 8px; font-family: 'SF Mono', 'Courier New', monospace; font-size: 13px; line-height: 1.8; }
        .paybill-details strong { color: #333; }

        @media (max-width: 992px) {
            .checkout-container { grid-template-columns: 1fr; }
            .order-summary { position: static; }
        }
        @media (max-width: 768px) {
            .checkout-form, .order-summary { padding: 20px; }
            .payment-methods { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <?php include "header.php"; ?>
    <?php include "sidebar.php"; ?>

    <main>
        <section class="checkout">
            <h1>Checkout</h1>

            <?php if (!empty($order_error)): ?>
                <div class="alert-error">
                    <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($order_error); ?>
                </div>
            <?php endif; ?>

            <div class="checkout-container">
                <div class="checkout-form">
                    <h2><i class="fas fa-map-marker-alt"></i> <?php echo $isPickup ? 'Pickup Details' : 'Delivery Details'; ?></h2>

                    <?php if ($isPickup): ?>
                        <div class="checkout-address pickup">
                            <span class="addr-label">Pickup</span>
                            <a href="cart.php" class="change-addr-link"><i class="fas fa-exchange-alt"></i> Change</a>
                            <div class="addr-recipient"><i class="fas fa-store"></i> WittyMart Office Pickup</div>
                            <div class="addr-line">
                                WittyMart Headquarters<br>
                                Nairobi CBD, Kenya
                            </div>
                            <div class="addr-phone"><i class="fas fa-phone"></i> +254 700 000 000</div>
                            <div class="addr-instructions">
                                <i class="fas fa-info-circle"></i> Collect your order at our offices. Transport fee is FREE.
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="checkout-address">
                            <span class="addr-label"><?php echo htmlspecialchars($selectedAddress['label']); ?></span>
                            <a href="cart.php" class="change-addr-link"><i class="fas fa-exchange-alt"></i> Change</a>
                            <div class="addr-recipient"><?php echo htmlspecialchars($selectedAddress['recipient_name']); ?></div>
                            <div class="addr-line">
                                <?php echo htmlspecialchars($selectedAddress['address_line']); ?><br>
                                <?php echo htmlspecialchars($selectedAddress['county']); ?>
                                <?php if (!empty($selectedAddress['city'])): ?>, <?php echo htmlspecialchars($selectedAddress['city']); ?><?php endif; ?>
                            </div>
                            <div class="addr-phone"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($selectedAddress['phone']); ?></div>
                            <?php if (!empty($selectedAddress['delivery_instructions'])): ?>
                                <div class="addr-instructions"><i class="fas fa-comment-dots"></i> <?php echo htmlspecialchars($selectedAddress['delivery_instructions']); ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" id="checkoutForm">
                        <input type="hidden" name="place_order" value="1">
                        <input type="hidden" name="address_id" value="<?php echo $isPickup ? 'pickup' : htmlspecialchars($selectedAddress['id']); ?>">

                        <div class="form-group">
                            <label>Payment Method <span style="color:#dc3545;">*</span></label>
                            <div class="payment-methods">
                                <label class="selected" onclick="selectPay(this)">
                                    <input type="radio" name="payment_method" value="pay_on_delivery" checked onchange="toggleMpesa()">
                                    <i class="fas fa-money-bill-wave" style="color:#28a745;"></i>
                                    <span class="pm-label">Pay on Delivery</span>
                                    <span class="pm-sub">Cash when delivered</span>
                                </label>
                                <label onclick="selectPay(this)">
                                    <input type="radio" name="payment_method" value="mpesa" onchange="toggleMpesa()">
                                    <i class="fas fa-mobile-alt" style="color:#25A349;"></i>
                                    <span class="pm-label">M-Pesa</span>
                                    <span class="pm-sub">STK push to phone</span>
                                </label>
                                <label onclick="selectPay(this)">
                                    <input type="radio" name="payment_method" value="paybill" onchange="toggleMpesa()">
                                    <i class="fas fa-receipt" style="color:#0056b3;"></i>
                                    <span class="pm-label">Paybill</span>
                                    <span class="pm-sub">Manual payment</span>
                                </label>
                            </div>
                        </div>

                        <div class="form-group" id="mpesaFields" style="display:none;">
                            <label>M-Pesa Phone Number <span style="color:#dc3545;">*</span></label>
                            <input type="tel" name="mpesa_phone" id="mpesaPhone" placeholder="07XX XXX XXX or +254 7XX XXX XXX">
                            <div class="mpesa-info">
                                <i class="fas fa-info-circle"></i>
                                <div>
                                    A payment prompt will be sent to this number. Enter your M-Pesa PIN to complete payment of
                                    <strong>Ksh <?php echo number_format($grandTotal, 0); ?></strong>.
                                </div>
                            </div>
                        </div>

                        <div class="form-group" id="paybillFields" style="display:none;">
                            <label>Paybill Payment Instructions</label>
                            <div class="mpesa-info paybill">
                                <i class="fas fa-info-circle"></i>
                                <div>
                                    <strong>Manual payment required.</strong> After placing your order, use your M-Pesa app to pay via Paybill. Your order will be marked as paid once we confirm the payment.
                                    <div class="paybill-details">
                                        <div><strong>Business Number:</strong> <?php echo htmlspecialchars($PAYBILL_NUMBER); ?></div>
                                        <div><strong>Account Number:</strong> Your order number (shown after placing the order)</div>
                                        <div><strong>Amount:</strong> Ksh <?php echo number_format($grandTotal, 0); ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn-place-order" id="placeOrderBtn">
                            <i class="fas fa-check-circle"></i> Place Order — Ksh <?php echo number_format($grandTotal, 0); ?>
                        </button>
                    </form>
                </div>

                <div class="order-summary">
                    <h2><i class="fas fa-receipt"></i> Order Summary</h2>

                    <?php foreach ($cartItems as $item): ?>
                        <div class="order-item">
                            <img src="<?php echo htmlspecialchars(getProductImage($item['image'] ?? null, $item['image_url'] ?? null)); ?>"
                                 alt="" onerror="this.src='uploads/products/no-image.png'">
                            <div class="order-item-details">
                                <h4><?php echo htmlspecialchars($item['name']); ?></h4>
                                <div class="item-price">Ksh <?php echo number_format($item['price'], 0); ?></div>
                                <div class="item-quantity">Qty: <?php echo $item['quantity']; ?></div>
                            </div>
                            <div style="font-weight:700; color:#05573c;">
                                Ksh <?php echo number_format($item['price'] * $item['quantity'], 0); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <div class="order-totals">
                        <div class="total-row">
                            <span>Subtotal</span>
                            <span>Ksh <?php echo number_format($total, 0); ?></span>
                        </div>
                        <?php if ($discount > 0): ?>
                            <div class="total-row discount">
                                <span><i class="fas fa-tag"></i> Discount (<?php echo htmlspecialchars($couponCode); ?>)</span>
                                <span>-Ksh <?php echo number_format($discount, 0); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if ($isPickup): ?>
                            <div class="total-row pickup-row">
                                <span><i class="fas fa-store"></i> Office Pickup (Nairobi CBD)</span>
                                <span>FREE</span>
                            </div>
                        <?php else: ?>
                            <div class="total-row">
                                <span>Transport (<?php echo htmlspecialchars($selectedAddress['county']); ?>)</span>
                                <span>Ksh <?php echo number_format($transportFee, 0); ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="total-row grand-total">
                            <span>Total</span>
                            <span>Ksh <?php echo number_format($grandTotal, 0); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php include "footer.php"; ?>

    <script>
        function selectPay(el) {
            document.querySelectorAll('.payment-methods label').forEach(l => l.classList.remove('selected'));
            el.classList.add('selected');
            const radio = el.querySelector('input[type=radio]');
            if (radio) {
                radio.checked = true;
                toggleMpesa();
            }
        }

        function toggleMpesa() {
            const checked = document.querySelector('input[name="payment_method"]:checked');
            const m = checked ? checked.value : 'pay_on_delivery';
            const mpesaFields = document.getElementById('mpesaFields');
            const paybillFields = document.getElementById('paybillFields');
            const phone = document.getElementById('mpesaPhone');

            mpesaFields.style.display = 'none';
            paybillFields.style.display = 'none';
            if (phone) phone.removeAttribute('required');

            if (m === 'mpesa') {
                mpesaFields.style.display = 'block';
                if (phone) phone.setAttribute('required', 'required');
            } else if (m === 'paybill') {
                paybillFields.style.display = 'block';
            }
        }

        document.getElementById('checkoutForm').addEventListener('submit', function(e) {
            const btn = document.getElementById('placeOrderBtn');
            const checked = document.querySelector('input[name="payment_method"]:checked');
            const method = checked ? checked.value : 'pay_on_delivery';

            let loadingText = 'Placing order…';
            if (method === 'mpesa') {
                loadingText = 'Sending M-Pesa prompt…';
            } else if (method === 'paybill') {
                loadingText = 'Placing order…';
            }

            setTimeout(function() {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + loadingText;
            }, 0);
        });

        toggleMpesa();
    </script>
</body>
</html>
