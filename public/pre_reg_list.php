<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/pre_registration.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'POST') {
    $action = $_POST['action'] ?? '';
    // Authorization is server-side even when a button is not rendered for a role.
    if ($action === 'approve') {
        vms_require_post(['admin', 'office_admin']);
    } elseif ($action === 'checkin') {
        vms_require_post(['admin', 'gate_admin']);
    } else {
        vms_require_post(['admin', 'office_admin', 'gate_admin']);
        vms_abort(400, 'Invalid action.');
    }
    $id = vms_positive_id($_POST['id'] ?? null);
    try {
        require __DIR__ . '/../config/config.php';
        vms_pre_registration_action($conn, $id, $action);
    } catch (VmsPreRegistrationException $e) {
        vms_abort($e->getCode(), $e->getMessage());
    } catch (Throwable $e) {
        vms_abort(500, 'Unable to process registration. Contact an administrator.');
    }
    header('Location: pre_reg_list.php', true, 303);
    exit();
}
require_role(['admin', 'office_admin', 'gate_admin']);
if ($method !== 'GET' || isset($_GET['approve_id']) || isset($_GET['checkin_id'])) {
    header('Allow: GET, POST');
    vms_abort(405, 'Use the authorized form to change a registration.');
}
header('Cache-Control: no-store');
try {
    require __DIR__ . '/../config/config.php';
    $result = $conn->query("SELECT p.id, p.name, p.mobile, p.purpose, p.visit_date,
        p.status, p.approved_at, v.id AS visitor_id, CURDATE() AS today
        FROM pre_registrations p LEFT JOIN visitors v ON v.pre_registration_id=p.id
        WHERE p.status IN ('PENDING','APPROVED') AND v.id IS NULL ORDER BY p.visit_date ASC, p.id ASC");
    if (!$result) throw new RuntimeException('Unable to list registrations.');
} catch (Throwable $e) {
    vms_abort(500, 'Pre-registration workflow requires the documented database migration.');
}
function vms_pre_escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
require __DIR__ . '/../src/header.php';
?>
<div class="card">
    <h2>Pre-Registrations</h2>
    <p>Approval authorizes a future visit. Check in only after the visitor arrives on the scheduled date.</p>
    <table>
        <tr><th>ID</th><th>Name</th><th>Mobile</th><th>Purpose</th><th>Visit Date</th><th>Status</th><th>Action</th></tr>
        <?php while ($row = $result->fetch_assoc()): ?>
            <?php
            $action = '';
            $label = '';
            if ($row['status'] === 'APPROVED' && $row['approved_at'] === null) {
                $status = 'Legacy approval: reconcile before check-in';
            } elseif ($row['visit_date'] < $row['today']) {
                $status = 'Expired';
            } else {
                $status = $row['status'];
                if ($row['status'] === 'PENDING' && in_array($_SESSION['role'], ['admin','office_admin'], true)) {
                    $action = 'approve';
                    $label = 'Approve';
                } elseif ($row['status'] === 'APPROVED' && $row['visit_date'] === $row['today']
                    && in_array($_SESSION['role'], ['admin','gate_admin'], true)) {
                    $action = 'checkin';
                    $label = 'Check in now';
                }
            }
            ?>
            <tr>
                <td><?= (int)$row['id'] ?></td>
                <td><?= vms_pre_escape($row['name']) ?></td>
                <td><?= vms_pre_escape($row['mobile']) ?></td>
                <td><?= vms_pre_escape($row['purpose']) ?></td>
                <td><?= vms_pre_escape($row['visit_date']) ?></td>
                <td><?= vms_pre_escape($status) ?></td>
                <td>
                    <?php if ($action !== ''): ?>
                    <form method="post" action="pre_reg_list.php">
                        <input type="hidden" name="csrf_token" value="<?= vms_csrf_token() ?>">
                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                        <input type="hidden" name="action" value="<?= $action ?>">
                        <button class="btn btn-primary" type="submit"><?= $label ?></button>
                    </form>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
        <?php endwhile; ?>
        <?php if ($result->num_rows === 0): ?><tr><td colspan="7">No outstanding pre-registrations</td></tr><?php endif; ?>
    </table>
</div>
</div>
</body>
</html>
