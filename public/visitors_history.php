<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/qr_pass.php';
require_once __DIR__ . '/../src/private_uploads.php';
require_role(['admin', 'office_admin', 'gate_admin', 'hod']);
header('Cache-Control: no-store');
include '../config/config.php';
include '../src/header.php';

function vms_history_escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function vms_history_upload_link($row, $column, $type, $label) {
    if (!in_array($_SESSION['role'], ['admin', 'gate_admin'], true)) return 'N/A';
    if (vms_private_upload_name($row[$column] ?? null) === null) {
        return empty($row[$column]) ? 'N/A' : 'Legacy file unavailable pending migration';
    }
    return '<a href="download_visitor_file.php?id=' . (int)$row['id'] .
        '&amp;type=' . $type . '">' . $label . '</a>';
}
$search = "";
$where = "1=1";

if (isset($_GET['search']) && $_GET['search'] != "") {
    $search = mysqli_real_escape_string($conn, $_GET['search']);
    $where = "(name LIKE '%$search%' OR mobile LIKE '%$search%' OR person_to_meet LIKE '%$search%')";
}
?>

<div class="card">
    <h2>All Visitors (History)</h2>

    <form method="get" action="">
        <label>Search (Name / Mobile / Person to Meet):</label><br>
        <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>">
        <input class="btn btn-primary" type="submit" value="Search">
        <a class="btn btn-secondary" href="visitors_history.php">Clear</a>
        <a class="btn" href="#" onclick="window.print();return false;">Print</a>
    </form>
    <br>

    <table>
        <tr>
            <th>ID</th>
            <th>Name</th>
            <th>Mobile</th>
            <th>Photo</th>
            <th>ID Proof</th>
            <th>Purpose</th>
            <th>Person to Meet</th>
            <th>Department</th>
            <th>In Time</th>
            <th>Out Time</th>
            <th>Status</th>
            <th>Document</th>
            <th>Pass ID / QR</th>

        </tr>
        <?php
        $sql = "SELECT * FROM visitors WHERE $where ORDER BY in_time DESC";
        $result = mysqli_query($conn, $sql);

        if (mysqli_num_rows($result) > 0) {
            while($row = mysqli_fetch_assoc($result)) {
                echo "<tr>";
                echo "<td>".vms_history_escape($row['id'])."</td>";
                echo "<td>".vms_history_escape($row['name'])."</td>";
                echo "<td>".vms_history_escape($row['mobile'])."</td>";
                echo '<td>' . vms_history_upload_link($row, 'photo_path', 'photo', 'Download photo') . '</td>';
                echo '<td>' . vms_history_upload_link($row, 'id_image_path', 'id', 'Download ID') . '</td>';
                echo "<td>".vms_history_escape($row['purpose'])."</td>";
                echo "<td>".vms_history_escape($row['person_to_meet'])."</td>";
                echo "<td>".vms_history_escape($row['department'])."</td>";
                echo "<td>".vms_history_escape($row['in_time'])."</td>";
                echo "<td>".vms_history_escape($row['out_time'])."</td>";
                echo "<td>".vms_history_escape($row['status'])."</td>";
                echo '<td>' . vms_history_upload_link($row, 'document_path', 'document', 'Download document') . '</td>';

                // Pass ID column
              echo "<td>";
if (!empty($row['qr_code_path'])) {
    echo vms_qr_pass_markup($row);
} else {
    if (in_array($_SESSION['role'], ['admin', 'gate_admin'], true)) {
        echo "<form method='post' action='generate_qr.php'>
            <input type='hidden' name='id' value='".(int)$row['id']."'>
            <input type='hidden' name='csrf_token' value='".vms_csrf_token()."'>
            <button class='btn btn-primary' type='submit'>Generate Pass ID &amp; QR</button></form>";
    } else {
        echo "N/A";
    }
}
echo "</td></tr>";
            }
        } else {
            echo "<tr><td colspan='13'>No visitors found</td></tr>";
        }
        ?>
    </table>
</div>

</div>
</body>
</html>
