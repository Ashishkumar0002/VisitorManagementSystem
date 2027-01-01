<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/qr_pass.php';
require_role(['admin', 'office_admin', 'gate_admin', 'hod']);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    vms_abort(405, 'GET required.');
}
$id = vms_positive_id($_GET['id'] ?? null);
try {
    require __DIR__ . '/../config/config.php';
    $stmt = $conn->prepare('SELECT qr_code_path FROM visitors WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $e) {
    vms_abort(500, 'Unable to load the pass.');
}
$pass = vms_qr_pass_id($id, $row['qr_code_path'] ?? null);
if ($pass === null) vms_abort(404, 'No QR pass available.');
if (!extension_loaded('gd')) vms_abort(503, 'QR image generation is unavailable.');
// Encode only the bounded synthetic identifier locally. No user details, URL,
// path, cache write or third-party request is involved.
$initialBufferLevel = ob_get_level();
ob_start();
try {
    require_once __DIR__ . '/../phpqrcode/qrlib.php';
    QRcode::png($pass, false, QR_ECLEVEL_M, 5, 4);
    $png = ob_get_clean();
    if (!is_string($png) || !str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
        throw new RuntimeException('Invalid QR PNG.');
    }
} catch (Throwable $e) {
    while (ob_get_level() > $initialBufferLevel) ob_end_clean();
    vms_abort(500, 'Unable to render the QR pass.');
}
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
echo $png;
