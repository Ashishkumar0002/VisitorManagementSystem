<?php
require_once __DIR__ . '/../src/qr_pass.php';
if (isset($row) && !empty($row['qr_code_path'])) echo vms_qr_pass_markup($row);
