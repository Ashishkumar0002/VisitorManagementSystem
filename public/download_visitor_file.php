<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/private_uploads.php';
require_role(['admin', 'gate_admin']);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    vms_abort(405, 'GET required.');
}
$id = vms_positive_id($_GET['id'] ?? null);
$type = $_GET['type'] ?? '';
$columns = ['photo' => 'photo_path', 'id' => 'id_image_path', 'document' => 'document_path'];
if (!is_string($type) || !array_key_exists($type, $columns)) vms_abort(400, 'Invalid file type.');
try {
    require __DIR__ . '/../config/config.php';
    // The column is chosen exclusively from a fixed allowlist, never request SQL.
    $stmt = $conn->prepare('SELECT ' . $columns[$type] . ' AS storage_token FROM visitors WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException('Unable to retrieve file.');
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $path = $row ? vms_private_upload_path($row['storage_token']) : null;
    if (!$path) vms_abort(404, 'File unavailable.');
    $handle = fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('Unable to read file.');
    $size = fstat($handle)['size'];
    $extension = pathinfo($path, PATHINFO_EXTENSION);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="visitor-' . $id . '-' . $type . '.' . $extension . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox");
    header('Content-Length: ' . $size);
    fpassthru($handle);
    fclose($handle);
} catch (Throwable $e) {
    vms_abort(500, 'Unable to retrieve file.');
}
exit();
