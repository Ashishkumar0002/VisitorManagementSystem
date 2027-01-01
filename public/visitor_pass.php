<?php


if (!empty($row['qr_code_path'])) {
    echo htmlspecialchars((string)$row['qr_code_path'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?>