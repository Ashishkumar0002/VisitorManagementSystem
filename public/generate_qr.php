<?php
require_once __DIR__ . '/../src/auth.php';
vms_require_post(['admin', 'gate_admin']);
$id = vms_positive_id($_POST['id'] ?? null);
// Despite the legacy column name, the value is a text pass ID, never an image URL.
$qr_text = 'VMS-' . $id . '-' . date('Ymd');
try {
    require __DIR__ . '/../config/config.php';
    $stmt = $conn->prepare("UPDATE visitors SET qr_code_path = ? WHERE id = ? AND (qr_code_path IS NULL OR qr_code_path = '')");
    $stmt->bind_param('si', $qr_text, $id);
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) vms_abort(409, 'Visitor not found or pass ID already recorded.');
} catch (Throwable $e) {
    vms_abort(500, 'Unable to generate the pass ID.');
}
header('Location: visitors_history.php', true, 303);
exit();
