<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/password_auth.php';
vms_start_session();
header('Cache-Control: no-store');

if (vms_is_authenticated()) {
    header('Location: dashboard.php');
    exit();
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    vms_check_csrf();
    $username = vms_post_text('username');
    $password = $_POST['password'] ?? '';
    $error = 'Invalid username or password';

    if ($username !== '' && is_string($password) && $password !== ''
        && strlen($password) <= 72 && strpos($password, chr(0)) === false) {
        try {
            require __DIR__ . '/../config/config.php';
            $stmt = $conn->prepare('SELECT username, role, password FROM users WHERE username = ? LIMIT 1');
            $stmt->bind_param('s', $username);
            if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
            $stmt->bind_result($account, $role, $storedPassword);
            $found = $stmt->fetch();
            $stmt->close();

            if ($found && in_array($role, ['admin', 'office_admin', 'gate_admin', 'hod'], true)) {
                $check = vms_verify_password($storedPassword, $password);
                if ($check['verified']) {
                    if ($check['upgrade']) {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        // Require a conditional, successful migration before sign-in.
                        $conn->begin_transaction();
                        try {
                            $update = $conn->prepare('UPDATE users SET password = ? WHERE username = ? AND BINARY password = ?');
                            $update->bind_param('sss', $hash, $account, $storedPassword);
                            if (!$update->execute()) throw new RuntimeException('Password upgrade failed.');
                            $changed = $update->affected_rows;
                            $update->close();
                            $verify = $conn->prepare('SELECT password FROM users WHERE username = ? LIMIT 1');
                            $verify->bind_param('s', $account);
                            if (!$verify->execute()) throw new RuntimeException('Password verification failed.');
                            $verify->bind_result($storedHash);
                            $persisted = $verify->fetch() && hash_equals($hash, (string)$storedHash);
                            $verify->close();
                            if ($changed !== 1 || !$persisted) throw new RuntimeException('Password upgrade failed.');
                            $conn->commit();
                        } catch (Throwable $e) {
                            $conn->rollback();
                            throw $e;
                        }
                    }
                    $_SESSION = [];
                    if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
                    $_SESSION['username'] = $account;
                    $_SESSION['role'] = $role;
                    $_SESSION['vms_authenticated'] = true;
                    vms_csrf_token();
                    header('Location: dashboard.php');
                    exit();
                }
            } else {
                // Comparable hash work for unknown accounts; no account disclosure.
                password_verify($password, '$2y$10$E0NRJdyGc7G3.r1LhRC0LuGfVn8YnRzFCm1YQlKm1JOSm6D3qxR9G');
            }
        } catch (Throwable $e) {
            error_log('VMS login could not complete.');
            $error = 'Unable to sign in. Contact your administrator.';
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>VMS Login</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<div class="login-container">
    

    <h2>Visitor Management System</h2>
    <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?php echo vms_csrf_token(); ?>">
        <label>Username:</label>
        <input type="text" name="username" required>

        <label>Password:</label>
        <input type="password" name="password" maxlength="72" autocomplete="current-password" required>

        <input type="submit" value="Login">
    </form>
<div class="login-logo-left">
    <img src="assets/logo/logo.jpeg" alt="University Logo">
</div>


    <div style="margin-top:10px; text-align:right; font-size:13px;">
        <a href="forgot_password.php">Forgot Password?</a>
    </div>

    <?php if ($error != "") { echo "<p class='error'>$error</p>"; } ?>
</div>
</body>
</html>
