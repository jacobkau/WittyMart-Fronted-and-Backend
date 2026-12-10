<?php
require_once 'includes/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$raw   = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

$email = trim($input['email'] ?? '');

if ($email === '') {
    echo json_encode(['success' => false, 'message' => 'Please enter your email address.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address.']);
    exit;
}

$source = trim($input['source'] ?? 'footer_newsletter');
$page   = trim($input['page']   ?? '');
$ip     = $_SERVER['REMOTE_ADDR'] ?? null;
$ua     = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);

$savedId = null;
$isNew   = false;

try {
    $coll = $db->selectCollection('newsletter_subscribers');

    $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
    $existing = $coll->findOne(['email' => $emailRegex]);

    if ($existing) {
        $coll->updateOne(
            ['_id' => $existing['_id']],
            ['$set' => [
                'status'          => 'active',
                'subscribed_at'   => $existing['subscribed_at'] ?? new MongoDB\BSON\UTCDateTime(),
                'last_updated_at' => new MongoDB\BSON\UTCDateTime(),
            ]]
        );

        $savedId = (string)$existing['_id'];
        $isNew   = false;
    } else {
        $result = $coll->insertOne([
            'email'         => $email,
            'status'        => 'active',
            'ip_address'    => $ip,
            'user_agent'    => $ua,
            'source'        => $source,
            'page'          => $page,
            'subscribed_at' => new MongoDB\BSON\UTCDateTime(),
            'created_at'    => new MongoDB\BSON\UTCDateTime(),
        ]);
        $savedId = (string)$result->getInsertedId();
        $isNew   = true;
    }

    if (function_exists('logActivity') && !empty($_SESSION['user_id'])) {
        logActivity('newsletter_subscribe', "Newsletter subscription: {$email}", $_SESSION['user_id'], $_SESSION['user_name'] ?? '');
    }

} catch (Exception $e) {
    error_log('Newsletter subscribe DB error: ' . $e->getMessage());

    try {
        $coll = $db->selectCollection('newsletter_subscribers');
        $emailRegex = new MongoDB\BSON\Regex('^' . preg_quote($email, '/') . '$', 'i');
        if (!$coll->findOne(['email' => $emailRegex])) {
            $coll->insertOne([
                'email'      => $email,
                'status'     => 'active',
                'created_at' => new MongoDB\BSON\UTCDateTime(),
            ]);
        }
        $isNew = true;
    } catch (Exception $e2) {
        error_log('Newsletter subscribe fallback failed: ' . $e2->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not save subscription. Please try again.']);
        exit;
    }
}

$formspreeId = getenv('FORMSPREE_FORM_ID') ?: '';
if ($formspreeId !== '') {
    try {
        $payload = [
            'email'    => $email,
            'source'   => $source,
            'page'     => $page,
            '_subject' => 'New WittyMart newsletter subscriber',
        ];

        $ch = curl_init('https://formspree.io/f/' . $formspreeId);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($err) {
            error_log('Formspree forward cURL error: ' . $err);
        } elseif ($code < 200 || $code >= 300) {
            error_log("Formspree forward failed: HTTP {$code} — {$resp}");
        }
    } catch (Throwable $e) {
        error_log('Formspree forward exception: ' . $e->getMessage());
    }
}

echo json_encode([
    'success' => true,
    'message' => $isNew
        ? 'Thank you for subscribing!'
        : 'You are already subscribed. Thanks!',
    'id'      => $savedId ?? null,
]);
exit;
