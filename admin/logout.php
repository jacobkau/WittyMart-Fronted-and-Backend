<?php
require_once __DIR__ . '/../includes/config.php';

logout();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="refresh" content="1;url=login.php">
    <title>Logging Out…</title>
    <style>
        body { font-family: Arial, sans-serif; display: flex; justify-content: center; align-items: center; height: 100vh; background: #f5f5f5; margin: 0; }
        .logout-box { text-align: center; background: #fff; padding: 40px; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); }
        .logout-box h1 { color: #05573c; margin: 0 0 10px; }
        .logout-box .spinner { width: 40px; height: 40px; border: 4px solid #f3f3f3; border-top: 4px solid #05573c; border-radius: 50%; animation: spin 1s linear infinite; margin: 20px auto; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        .logout-box p { color: #666; }
        .logout-box a { color: #05573c; text-decoration: none; }
    </style>
</head>
<body>
    <div class="logout-box">
        <h1>👋 Goodbye!</h1>
        <div class="spinner"></div>
        <p>You have been logged out successfully.</p>
        <p><a href="login.php">Login Again</a> | <a href="../index.php">Return to Homepage</a></p>
    </div>
    <script>
        setTimeout(function () { window.location.replace('login.php'); }, 800);
    </script>
</body>
</html>
