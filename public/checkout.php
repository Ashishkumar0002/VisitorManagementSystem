<?php
require_once __DIR__ . '/../src/auth.php';
vms_require_post(['admin', 'gate_admin']);
$id = vms_positive_id($_POST['id'] ?? null);
try {
    require __DIR__ . '/../config/config.php';
    $stmt = $conn->prepare("UPDATE visitors SET out_time = NOW(), status = 'OUT' WHERE id = ? AND status = 'IN'");
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) vms_abort(409, 'Visitor not found or already checked out.');
} catch (Throwable $e) {
    vms_abort(500, 'Unable to check out the visitor.');
}
header('Location: current_visitors.php', true, 303);
exit();
