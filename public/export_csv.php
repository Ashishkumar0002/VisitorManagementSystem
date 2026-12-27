<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/report_filters.php';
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
        $row['id'],
        $row['name'],
        $row['mobile'],
        $row['purpose'],
        $row['person_to_meet'],
        $row['department'],
        $row['in_time'],
        $row['out_time'],
        $row['status']
    ], ',', '"', '');
}

fclose($output);
exit;
?>
