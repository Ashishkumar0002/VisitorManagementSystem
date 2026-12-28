<?php
require_once __DIR__ . '/report_filters.php';

class VmsPreRegistrationException extends RuntimeException {}

function vms_require_transactional_pre_registration($conn) {
    $result = $conn->query("SELECT COUNT(*) AS total FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME IN ('visitors', 'pre_registrations') AND ENGINE = 'InnoDB'");
    if (!$result || (int)$result->fetch_assoc()['total'] !== 2) {
        throw new RuntimeException('Pre-registration storage must be transactional.');
    }
    $result = $conn->query("SELECT INDEX_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visitors'
        GROUP BY INDEX_NAME HAVING MIN(NON_UNIQUE)=0 AND COUNT(*)=1
            AND MAX(COLUMN_NAME)='pre_registration_id'");
    if (!$result || $result->num_rows === 0) {
        throw new RuntimeException('The unique registration link migration is required.');
    }
}

function vms_pre_registration_action($conn, $id, $action) {
    if (!in_array($action, ['approve', 'checkin'], true)) {
        throw new VmsPreRegistrationException('Invalid action.', 400);
    }
    vms_require_transactional_pre_registration($conn);
    if (!$conn->begin_transaction()) throw new RuntimeException('Unable to start transaction.');
    try {
        // Serializing all actions on this registration prevents simultaneous check-ins.
        $stmt = $conn->prepare('SELECT status, approved_at, visit_date, CURDATE() AS today
            FROM pre_registrations WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) throw new RuntimeException('Unable to load registration.');
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) throw new VmsPreRegistrationException('Registration not found.', 404);

        try { $day = vms_report_date($row['visit_date']); }
        catch (InvalidArgumentException $e) { throw new VmsPreRegistrationException('Invalid visit date.', 409); }
        if ($day === '' || $day < $row['today']) {
            throw new VmsPreRegistrationException('Visit date has passed or is invalid.', 409);
        }

        if ($action === 'approve') {
            if ($row['status'] !== 'PENDING' || $row['approved_at'] !== null) {
                throw new VmsPreRegistrationException('Registration is no longer pending.', 409);
            }
            $stmt = $conn->prepare("UPDATE pre_registrations SET status='APPROVED', approved_at=NOW()
                WHERE id=? AND status='PENDING' AND approved_at IS NULL");
            $stmt->bind_param('i', $id);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Unable to approve.');
            $stmt->close();
        } else {
            // Legacy APPROVED rows may already have been auto-checked-in by the old workflow.
            if ($row['status'] !== 'APPROVED' || $row['approved_at'] === null) {
                throw new VmsPreRegistrationException('Registration needs a new approval or legacy reconciliation.', 409);
            }
            if ($day !== $row['today']) throw new VmsPreRegistrationException('Check-in is allowed on the visit date only.', 409);

            $stmt = $conn->prepare('SELECT id FROM visitors WHERE pre_registration_id = ? LIMIT 1');
            $stmt->bind_param('i', $id);
            if (!$stmt->execute()) throw new RuntimeException('Unable to check existing visit.');
            $already = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($already) throw new VmsPreRegistrationException('Registration already used for check-in.', 409);

            // Match the normal registration's blacklist enforcement at actual arrival.
            $stmt = $conn->prepare("SELECT 1 FROM pre_registrations p
                JOIN blacklist b ON b.mobile=p.mobile AND b.is_active=1
                WHERE p.id=? AND p.mobile<>'' LIMIT 1");
            $stmt->bind_param('i', $id);
            if (!$stmt->execute()) throw new RuntimeException('Unable to check access.');
            $blocked = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($blocked) throw new VmsPreRegistrationException('This visitor is blacklisted.', 403);

            // Copy database fields, never interpolate user-supplied content into SQL.
            // A nullable UNIQUE pre_registration_id is the database-level duplicate barrier.
            $stmt = $conn->prepare("INSERT INTO visitors
                (name, mobile, email, address, purpose, person_to_meet, department,
                 in_time, status, pre_registered, pre_registration_id)
                SELECT name, mobile, email, address, purpose, person_to_meet, department,
                    NOW(), 'IN', 1, id FROM pre_registrations
                WHERE id=? AND status='APPROVED' AND approved_at IS NOT NULL
                    AND visit_date=CURDATE()");
            $stmt->bind_param('i', $id);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Unable to check in.');
            $stmt->close();
        }
        if (!$conn->commit()) throw new RuntimeException('Unable to commit.');
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
