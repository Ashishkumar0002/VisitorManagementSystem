<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/private_uploads.php';
vms_require_post(['admin', 'gate_admin']);

$name = vms_post_text('name');
$mobile = vms_post_text('mobile');
$email = vms_post_text('email');
$address = vms_post_text('address');
$id_proof_type = vms_post_text('id_proof_type');
$id_proof_number = vms_post_text('id_proof_number');
$purpose = vms_post_text('purpose');
$person_to_meet = vms_post_text('person_to_meet');
$department = vms_post_text('department');
if ($name === '' || $purpose === '' || $person_to_meet === ''
    || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
    vms_abort(400, 'Complete the required visitor fields with valid values.');
}

$created = [];
try {
    require __DIR__ . '/../config/config.php';
    if ($mobile !== '') {
        $stmt = $conn->prepare('SELECT 1 FROM blacklist WHERE mobile = ? AND is_active = 1 LIMIT 1');
        $stmt->bind_param('s', $mobile);
        if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
        $blocked = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($blocked) vms_abort(403, 'This visitor is blacklisted.');
    }

    // Validate actual contents and store only in an isolated, owner-only directory.
    $photo_path = vms_store_upload('photo', $_FILES['photo'] ?? null, $created);
    $id_image_path = vms_store_upload('id_image', $_FILES['id_image'] ?? null, $created);
    $document_path = vms_store_upload('visitor_doc', $_FILES['visitor_doc'] ?? null, $created);

    $stmt = $conn->prepare("INSERT INTO visitors
        (name, mobile, email, address, id_proof_type, id_proof_number,
         purpose, person_to_meet, department, in_time, status,
         photo_path, id_image_path, document_path)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'IN', ?, ?, ?)");
    $stmt->bind_param('ssssssssssss', $name, $mobile, $email, $address,
        $id_proof_type, $id_proof_number, $purpose, $person_to_meet,
        $department, $photo_path, $id_image_path, $document_path);
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $created = []; // The committed visitor now owns these files.
    $stmt->close();
} catch (VmsUploadException $e) {
    foreach ($created as $file) @unlink($file); // Only files created by this failed request.
    vms_abort(400, $e->getMessage());
} catch (Throwable $e) {
    foreach ($created as $file) @unlink($file);
    vms_abort(500, 'Unable to save the visitor.');
}

// Existing email notification is retained for an operator-configured local mail
// transport. The demo SMS provider is disabled; no visitor details should be sent
// to placeholder URLs.
if ($email !== '') {
    $subject = 'Your Visit is Registered - Visitor Management System';
    $message = "Dear $name,\n\nYour visit has been registered successfully.\n"
        . "Thank you.\nVisitor Management System";
    @mail($email, $subject, $message, 'From: vms@university.com');
}

header('Location: dashboard.php', true, 303);
exit();
