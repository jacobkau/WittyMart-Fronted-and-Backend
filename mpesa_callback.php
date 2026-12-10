<?php
require_once 'includes/config.php';

$rawPayload = file_get_contents('php://input');
error_log('=== MPESA CALLBACK HIT === IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
error_log('RAW: ' . $rawPayload);

header('Content-Type: application/json');

$payload = json_decode($rawPayload, true);

if (!$payload || !isset($payload['Body']['stkCallback'])) {
    error_log('M-Pesa Callback: malformed payload');
    http_response_code(200);
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    exit();
}

$callback          = $payload['Body']['stkCallback'];
$checkoutRequestId = $callback['CheckoutRequestID'] ?? '';
$resultCode        = $callback['ResultCode'] ?? -1;
$resultDesc        = $callback['ResultDesc'] ?? '';

error_log("M-Pesa Callback: CRI={$checkoutRequestId} ResultCode={$resultCode} Desc={$resultDesc}");

if ($checkoutRequestId === '') {
    error_log('M-Pesa Callback: missing CheckoutRequestID');
    http_response_code(200);
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    exit();
}

try {
    $ordersColl = $db->selectCollection('orders');

    $order = $ordersColl->findOne([
        '$or' => [
            ['mpesa_checkout_id'  => $checkoutRequestId],
            ['payment_reference'  => $checkoutRequestId],
        ],
    ]);

    if (!$order) {
        error_log("M-Pesa Callback: NO ORDER for CheckoutRequestID {$checkoutRequestId}");

        try {
            $recent = [];
            foreach ($ordersColl->find([], ['limit' => 5, 'sort' => ['_id' => -1]]) as $r) {
                $recent[] = [
                    'id'                => (string)$r['_id'],
                    'order_number'      => $r['order_number'] ?? null,
                    'mpesa_checkout_id' => $r['mpesa_checkout_id'] ?? null,
                    'payment_status'    => $r['payment_status'] ?? null,
                ];
            }
            error_log('M-Pesa Callback: recent orders = ' . json_encode($recent));
        } catch (Exception $e) {
        }

        http_response_code(200);
        echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        exit();
    }

    $orderIdStr = (string)$order['_id'];
    $orderNum   = $order['order_number'] ?? '';
    error_log("M-Pesa Callback: matched order id={$orderIdStr} number={$orderNum}");

    if (($order['payment_status'] ?? '') === 'paid') {
        error_log("M-Pesa Callback: order {$orderNum} already paid — skipping");
        http_response_code(200);
        echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        exit();
    }

    if ((int)$resultCode === 0) {
        $metadata = $callback['CallbackMetadata']['Item'] ?? [];
        $receipt  = '';

        foreach ($metadata as $item) {
            if (($item['Name'] ?? '') === 'MpesaReceiptNumber') {
                $receipt = $item['Value'] ?? '';
                break;
            }
        }

        if ($receipt === '') {
            $receipt = $checkoutRequestId;
            error_log("M-Pesa Callback: no receipt in metadata for {$checkoutRequestId}, using CRI");
        }

        $res = $ordersColl->updateOne(
            ['_id' => $order['_id']],
            ['$set' => [
                'payment_status'    => 'paid',
                'payment_reference' => $receipt,
                'mpesa_receipt'     => $receipt,
                'paid_at'           => new MongoDB\BSON\UTCDateTime(),
                'status'            => 'processing',
                'updated_at'        => new MongoDB\BSON\UTCDateTime(),
            ]]
        );

        error_log("M-Pesa Callback: PAID. modified={$res->getModifiedCount()} receipt={$receipt} for order {$orderNum}");
    } else {
        $res = $ordersColl->updateOne(
            ['_id' => $order['_id']],
            ['$set' => [
                'payment_status'         => 'failed',
                'payment_failure_reason' => substr($resultDesc, 0, 255),
                'updated_at'             => new MongoDB\BSON\UTCDateTime(),
            ]]
        );

        error_log("M-Pesa Callback: FAILED. modified={$res->getModifiedCount()} Code={$resultCode} Desc={$resultDesc} for order {$orderNum}");
    }

    http_response_code(200);
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    exit();

} catch (Exception $e) {
    error_log('M-Pesa Callback DB ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Database error']);
    exit();
}
