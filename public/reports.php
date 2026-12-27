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
require __DIR__ . '/../src/header.php';
?>

<div class="card">
    <h2>Visitor Reports</h2>

    <form method="get" action="">
        <label>From Date:</label><br>
        <input type="date" name="from_date" value="<?php echo htmlspecialchars($from_date); ?>"><br><br>

        <label>To Date:</label><br>
        <input type="date" name="to_date" value="<?php echo htmlspecialchars($to_date); ?>"><br><br>

        <input class="btn btn-primary" type="submit" value="Filter">
        <a class="btn btn-secondary" href="reports.php">Clear</a>

        <!-- Export to Excel (CSV) -->
        <a class="btn btn-primary" 
           href="export_csv.php?from_date=<?php echo urlencode($from_date); ?>&to_date=<?php echo urlencode($to_date); ?>">
           Export to Excel (CSV)
        </a>

        <!-- Print / Save as PDF -->
        <a class="btn" href="#" onclick="window.print();return false;">Print / Save as PDF</a>

        <!-- View Charts -->
        <a class="btn btn-secondary" 
           href="report_charts.php?from_date=<?php echo urlencode($from_date); ?>&to_date=<?php echo urlencode($to_date); ?>">
           View Charts
        </a>
    </form>
</div>

<div class="card">
    <h3>Visitor List (Filtered)</h3>

    <table>
        <tr>
            <th>ID</th>
            <th>Name</th>
            <th>Mobile</th>
            <th>Purpose</th>
            <th>Person to Meet</th>
            <th>Department</th>
            <th>In Time</th>
            <th>Out Time</th>
            <th>Status</th>
        </tr>
        <?php
        if (mysqli_num_rows($result) > 0) {
            while($row = mysqli_fetch_assoc($result)) {
                echo "<tr>";
                echo "<td>".htmlspecialchars((string)$row['id'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['name'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['mobile'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['purpose'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['person_to_meet'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['department'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['in_time'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['out_time'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "<td>".htmlspecialchars((string)$row['status'], ENT_QUOTES, 'UTF-8')."</td>";
                echo "</tr>";
            }
        } else {
            echo "<tr><td colspan='9'>No visitors found for selected range.</td></tr>";
        }
        ?>
    </table>
</div>

</div>
</body>
</html>
