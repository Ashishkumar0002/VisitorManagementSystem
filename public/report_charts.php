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
    $result = vms_report_result($conn, $from_date, $to_date, true);
} catch (Throwable $e) {
    vms_abort(500, 'Unable to load the report.');
}
$dates = [];
$counts = [];
while ($row = $result->fetch_assoc()) {
    $dates[] = $row['visit_date'];
    $counts[] = (int)$row['total'];
}
require __DIR__ . '/../src/header.php';
?>

<div class="card">
    <h2>Visitors Chart (Per Day)</h2>
    <p>
        <?php
        if (!empty($from_date) || !empty($to_date)) {
            echo "Filtered by date range: ";
            echo !empty($from_date) ? "From <strong>$from_date</strong> " : "";
            echo !empty($to_date) ? "To <strong>$to_date</strong> " : "";
        } else {
            echo "Showing all available data.";
        }
        ?>
    </p>
    <br>

    <canvas id="visitorsChart" style="max-width: 800px; max-height: 400px;"></canvas>

    <br>
    <a class="btn btn-secondary" href="reports.php?from_date=<?php echo urlencode($from_date); ?>&to_date=<?php echo urlencode($to_date); ?>">Back to Reports</a>
</div>

<!-- Chart.js CDN -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// PHP arrays ko JS me convert kar rahe
const labels = <?php echo json_encode($dates); ?>;
const dataValues = <?php echo json_encode($counts); ?>;

const ctx = document.getElementById('visitorsChart').getContext('2d');

const chart = new Chart(ctx, {
    type: 'bar',
    data: {
        labels: labels,
        datasets: [{
            label: 'Number of Visitors',
            data: dataValues
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: {
                beginAtZero: true,
                precision: 0
            }
        }
    }
});
</script>

</div>
</body>
</html>
