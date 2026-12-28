<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/report_filters.php';
require_once __DIR__ . '/../src/csv_safety.php';
require_role(['admin', 'office_admin']);
header('Cache-Control: no-store');
try {
    [$from_date, $to_date] = vms_report_range($_GET);
} catch (InvalidArgumentException $e) {
    vms_abort(400, $e->getMessage());
}
try {
    require __DIR__ . '/../config/config.php';
    $result = vms_report_result($conn, $from_date, $to_date);
} catch (Throwable $e) {
    vms_abort(500, 'Unable to load the report.');
}

// Browser ko bol rahe: ye CSV file download karo
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=visitors_report.csv');

// CSV output stream
$output = fopen('php://output', 'w');

// Header row
fputcsv($output, ['ID', 'Name', 'Mobile', 'Purpose', 'Person to Meet', 'Department', 'In Time', 'Out Time', 'Status'], ',', '"', '');

while ($row = mysqli_fetch_assoc($result)) {
    fputcsv($output, [
        (int)$row['id'],
        vms_csv_cell($row['name']),
        vms_csv_cell($row['mobile']),
        vms_csv_cell($row['purpose']),
        vms_csv_cell($row['person_to_meet']),
        vms_csv_cell($row['department']),
        vms_csv_cell($row['in_time']),
        vms_csv_cell($row['out_time']),
        vms_csv_cell($row['status'])
    ], ',', '"', '');
}

fclose($output);
exit;
?>
