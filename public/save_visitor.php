<?php
require_once __DIR__ . '/../src/auth.php';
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

    // 2. Photo, ID image & document ke path variables
    $photo_path     = null;
    $id_image_path  = null;
    $document_path  = null;

    // 3. Upload folders ensure karna
    if (!is_dir('uploads')) {
        mkdir('uploads', 0777, true);
    }
    if (!is_dir('uploads/photos')) {
        mkdir('uploads/photos', 0777, true);
    }
    if (!is_dir('uploads/id')) {
        mkdir('uploads/id', 0777, true);
    }
    if (!is_dir('uploads/docs')) {
        mkdir('uploads/docs', 0777, true);
    }

    // 4. Visitor photo upload
    if (!empty($_FILES['photo']['name'])) {
        $photo_name = time() . "_" . basename($_FILES['photo']['name']);
        $target_photo = "uploads/photos/" . $photo_name;

        if (move_uploaded_file($_FILES['photo']['tmp_name'], $target_photo)) {
            $photo_path = $target_photo;
        }
    }

    // 5. ID proof image upload
    if (!empty($_FILES['id_image']['name'])) {
        $id_name = time() . "_" . basename($_FILES['id_image']['name']);
        $target_id = "uploads/id/" . $id_name;

        if (move_uploaded_file($_FILES['id_image']['tmp_name'], $target_id)) {
            $id_image_path = $target_id;
        }
    }

    // 6. Visitor document upload (PDF / image / letter)
    if (!empty($_FILES['visitor_doc']['name'])) {
        $doc_name = time() . "_" . basename($_FILES['visitor_doc']['name']);
        $target_doc = "uploads/docs/" . $doc_name;

        if (move_uploaded_file($_FILES['visitor_doc']['tmp_name'], $target_doc)) {
            $document_path = $target_doc;
        }
    }

    $stmt = $conn->prepare("INSERT INTO visitors
        (name, mobile, email, address, id_proof_type, id_proof_number,
         purpose, person_to_meet, department, in_time, status,
         photo_path, id_image_path, document_path)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'IN', ?, ?, ?)");
    $stmt->bind_param('ssssssssssss', $name, $mobile, $email, $address,
        $id_proof_type, $id_proof_number, $purpose, $person_to_meet,
        $department, $photo_path, $id_image_path, $document_path);
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $stmt->close();
} catch (Throwable $e) {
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
