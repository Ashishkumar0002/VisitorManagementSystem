<?php
// Opt-in legacy migration is for a separately reviewed maintenance window.
function vms_verify_password($stored, $submitted) {
    if (!is_string($stored) || !is_string($submitted) || $submitted === ''
        || strlen($submitted) > 72 || strpos($submitted, chr(0)) !== false) {
        return ['verified' => false, 'upgrade' => false];
    }
    $info = password_get_info($stored);
    if ($info['algoName'] !== 'unknown') {
        $valid = password_verify($submitted, $stored);
        return ['verified' => $valid, 'upgrade' => $valid && password_needs_rehash($stored, PASSWORD_DEFAULT)];
    }
    // Refuse recognisable encoded hash shapes; no pass-the-hash fallback.
    if (getenv('VMS_ALLOW_LEGACY_PASSWORDS') !== '1' || $stored === '' || $stored[0] === '$'
        || preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{40}|[a-f0-9]{64})$/i', $stored)) {
        return ['verified' => false, 'upgrade' => false];
    }
    $valid = hash_equals($stored, $submitted);
    return ['verified' => $valid, 'upgrade' => $valid];
}
