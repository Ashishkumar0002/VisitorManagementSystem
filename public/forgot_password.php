<?php
// No verified recovery channel: public password mutation is unavailable.
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Forgot Password - VMS</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<div class="login-container">
    <h2>Forgot Password</h2>
    <p style="font-size:13px; margin-bottom:10px;">
        Online password reset is not available. Contact your authorized VMS
        administrator to verify your identity and request account recovery.
        Do not send your password by email or message.
    </p>
    <div style="margin-top:10px; font-size:13px;">
        <a href="login.php">Back to Login</a>
    </div>
</div>
</body>
</html>
