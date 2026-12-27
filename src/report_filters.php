<?php
// Strict ISO dates and fixed SQL clauses: request values are bound.
function vms_report_date($value) {
    if (!is_string($value)) throw new InvalidArgumentException('Invalid report date.');
    if ($value === '') return '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        throw new InvalidArgumentException('Use dates in YYYY-MM-DD format.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || (int)substr($value, 0, 4) < 1000) {
        throw new InvalidArgumentException('Invalid calendar date.');
    }
    return $value;
}
function vms_report_range($query) {
    $from = vms_report_date($query['from_date'] ?? '');
    $to = vms_report_date($query['to_date'] ?? '');
    if ($from !== '' && $to !== '' && $from > $to) {
        throw new InvalidArgumentException('From Date cannot be after To Date.');
    }
    return [$from, $to];
}
function vms_report_result($conn, $from, $to, $chart = false) {
    $where = '1=1';
    if ($from !== '' && $to !== '') {
        $where = 'DATE(in_time) BETWEEN ? AND ?';
    } elseif ($from !== '') {
        $where = 'DATE(in_time) >= ?';
    } elseif ($to !== '') {
        $where = 'DATE(in_time) <= ?';
    }
    $sql = $chart
        ? "SELECT DATE(in_time) AS visit_date, COUNT(*) AS total FROM visitors WHERE $where GROUP BY DATE(in_time) ORDER BY visit_date"
        : "SELECT id, name, mobile, purpose, person_to_meet, department, in_time, out_time, status FROM visitors WHERE $where ORDER BY in_time DESC";
    $stmt = $conn->prepare($sql);
    if ($from !== '' && $to !== '') {
        $stmt->bind_param('ss', $from, $to);
    } elseif ($from !== '') {
        $stmt->bind_param('s', $from);
    } elseif ($to !== '') {
        $stmt->bind_param('s', $to);
    }
    if (!$stmt->execute()) throw new RuntimeException('Database operation failed.');
    $result = $stmt->get_result();
    if (!$result) throw new RuntimeException('Unable to load result.');
    $stmt->close();
    return $result;
}
