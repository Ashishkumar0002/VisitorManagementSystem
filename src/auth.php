<?php
// Shared session, authorization and CSRF helpers.
function vms_start_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}
function vms_is_authenticated() {
    return ($_SESSION['vms_authenticated'] ?? false) === true
        && isset($_SESSION['username'], $_SESSION['role'])
        && is_string($_SESSION['username'])
        && in_array($_SESSION['role'], ['admin', 'office_admin', 'gate_admin', 'hod'], true);
}
function vms_abort($status, $message) {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit();
}
function require_role($allowed_roles = []) {
    vms_start_session();
    if (!vms_is_authenticated()) {
        header('Location: login.php');
        exit();
    }
    if (!in_array($_SESSION['role'], $allowed_roles, true)) vms_abort(403, 'Access denied.');
}
function vms_csrf_token() {
    vms_start_session();
    if (empty($_SESSION['vms_csrf_token'])) $_SESSION['vms_csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['vms_csrf_token'];
}
function vms_check_csrf() {
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(vms_csrf_token(), $submitted)) {
        vms_abort(403, 'Invalid security token. Reload the page and try again.');
    }
}
function vms_require_post($allowed_roles) {
    vms_start_session();
    if (!vms_is_authenticated()) vms_abort(401, 'Please sign in.');
    if (!in_array($_SESSION['role'], $allowed_roles, true)) vms_abort(403, 'Access denied.');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        vms_abort(405, 'POST required.');
    }
    vms_check_csrf();
}
function vms_positive_id($value) {
    if (!is_string($value) && !is_int($value)) vms_abort(400, 'Invalid visitor ID.');
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) vms_abort(400, 'Invalid visitor ID.');
    return $id;
}
function vms_post_text($key) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) vms_abort(400, 'Invalid form data.');
    return trim($value);
}
