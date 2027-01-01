<?php
// qr_code_path is a legacy field name; only a generated, matching pass ID may
// be encoded as a QR image. Never use stored values as URLs or filesystem paths.
function vms_qr_pass_id($id, $value) {
    if ((!is_int($id) && !is_string($id)) || !is_string($value)) return null;
    $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || !preg_match('/\AVMS-' . $id . '-[0-9]{8}\z/', $value)) return null;
    return $value;
}
function vms_qr_pass_markup($row) {
    $value = $row['qr_code_path'] ?? '';
    if (!is_string($value) || $value === '') return 'N/A';
    $markup = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $id = $row['id'] ?? null;
    if (vms_qr_pass_id($id, $value) !== null) {
        $markup .= '<br><img src="visitor_qr_image.php?id=' . (int)$id .
            '" alt="QR code for the pass ID" width="100" height="100" loading="lazy">';
    }
    return $markup;
}
