<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/alerts.php';

requireRole('admin');

$flash = consumeFlash();
$flashType = consumeFlashType();
$postFlashType = 'success';
$defaultTypes = ['Ambulance','Patient Transport Vehicle (PTV)','Water Tanker','Fire Truck','Pick Up'];
$dbTypes = $pdo->query("SELECT DISTINCT vehicle_type FROM ptv_units WHERE vehicle_type IS NOT NULL AND vehicle_type <> ''")->fetchAll(PDO::FETCH_COLUMN);
$vehicleTypes = array_values(array_unique(array_merge($defaultTypes, $dbTypes)));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
                if ($action === 'create_unit') {
            $unitName = trim($_POST['unit_name'] ?? '');
            $plateNo = trim($_POST['plate_no'] ?? '');
            $responderId = $_POST['responder_id'] !== '' ? (int)$_POST['responder_id'] : null;

            $vehicleType = $_POST['vehicle_type'] ?? '';
            if ($vehicleType === '__new__') {
                $vehicleType = mb_substr(trim(preg_replace('/[,"\'<>\[\]\s]+/', ' ', $_POST['new_vehicle_type'] ?? '')), 0, 50);
                foreach ($vehicleTypes as $vt) { // reuse the existing spelling if the type already exists
                    if (mb_strtolower($vt) === mb_strtolower($vehicleType)) { $vehicleType = $vt; break; }
                }
            } elseif (!in_array($vehicleType, $vehicleTypes, true)) {
                $vehicleType = '';
            }

            if ($unitName === '') {
                $postFlashType = 'error';
                $flash = 'Unit name is required.';
            } elseif ($vehicleType === '') {
                $postFlashType = 'error';
                $flash = 'Choose a vehicle type or enter a new one.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO ptv_units (unit_name, plate_no, vehicle_type, responder_id, status, current_lat, current_lng) VALUES (?, ?, ?, ?, 'Available', ?, ?)");
                $stmt->execute([$unitName, $plateNo, $vehicleType, $responderId, 8.371714652741774, 124.85717564826615]);
                $flash = "Unit \"$unitName\" added as $vehicleType.";
            }
        }

        if ($action === 'assign_responder') {
                $unitId = (int)($_POST['unit_id'] ?? 0);
                $responderId = $_POST['responder_id'] !== '' ? (int)$_POST['responder_id'] : null;
                $pdo->prepare("UPDATE ptv_units SET responder_id = ? WHERE id = ?")->execute([$responderId, $unitId]);
            $flash = 'Responder assignment updated.';
        }

        if ($action === 'set_status') {
    $unitId = (int)($_POST['unit_id'] ?? 0);
    $status = $_POST['status'] ?? '';
    $allowed = ['Available', 'Assigned', 'En Route', 'On Site', 'Returning', 'Offline'];
    if (!is_string($status) || !in_array($status, $allowed, true)) {
        $postFlashType = 'error';
        $flash = 'Invalid status.';
    } else {
        $act = "('assigned','en_route','on_site','returning')";
        $pdo->beginTransaction();
        $open = $pdo->prepare("SELECT id, clip_report_id FROM dispatch WHERE unit_id = ? AND status IN $act FOR UPDATE");
        $open->execute([$unitId]);
        $activeDispatches = $open->fetchAll(PDO::FETCH_ASSOC);
        $pdo->prepare("UPDATE ptv_units SET status = ? WHERE id = ?")->execute([$status, $unitId]);

        if (in_array($status, ['Available', 'Offline'], true)) {
            $clipIds = array_values(array_unique(array_column($activeDispatches, 'clip_report_id')));

            if ($status === 'Available') {
                // Available means the unit has returned and completed its dispatch.
                $pdo->prepare("UPDATE dispatch SET status = 'resolved',
                                   resolved_at = COALESCE(resolved_at, NOW()), returned_at = COALESCE(returned_at, NOW())
                               WHERE unit_id = ? AND status IN $act")->execute([$unitId]);
            } else {
                // Offline means the unit can no longer respond; cancel its assignment
                // instead of recording the incident as successfully completed.
                $pdo->prepare("UPDATE dispatch SET status = 'cancelled'
                               WHERE unit_id = ? AND status IN $act")->execute([$unitId]);
            }

            // Only update an incident when no other vehicle is still assigned to it.
            $left = $pdo->prepare("SELECT COUNT(*) FROM dispatch WHERE clip_report_id = ? AND status IN $act");
            $done = $pdo->prepare("UPDATE clip_reports SET status = 'resolved' WHERE id = ? AND status NOT IN ('resolved','cancelled')");
            $reopen = $pdo->prepare("UPDATE clip_reports SET status = 'pending' WHERE id = ? AND status = 'dispatched'");
            foreach ($clipIds as $cid) {
                $left->execute([$cid]);
                if ((int)$left->fetchColumn() === 0) {
                    if ($status === 'Available') $done->execute([$cid]);
                    else $reopen->execute([$cid]);
                }
            }

            if ($status === 'Available') {
                $pdo->prepare("UPDATE ptv_units SET current_lat = ?, current_lng = ? WHERE id = ?")
                    ->execute([PTV_BASE_LAT, PTV_BASE_LNG, $unitId]);
            }
        }
        foreach ($activeDispatches as $activeDispatch) {
            $isOffline = $status === 'Offline';
            $isAvailable = $status === 'Available';
            recordIncidentAlert(
                $pdo,
                (int)$activeDispatch['clip_report_id'],
                (int)$activeDispatch['id'],
                $isOffline ? 'unit_taken_offline' : ($isAvailable ? 'unit_returned' : 'unit_status_changed'),
                $isOffline ? 'Vehicle taken offline' : ($isAvailable ? 'Vehicle marked available' : 'Vehicle status updated'),
                'An administrator changed the vehicle status to ' . $status . '.',
                (int)$_SESSION['user_id']
            );
        }
        $pdo->commit();
        $flash = 'Unit status updated.';
    }
}

        // ---- Archive (replaces Delete) ----
        if ($action === 'archive_unit') {
    $unitId = (int)($_POST['unit_id'] ?? 0);
    $pdo->beginTransaction();
    $active = $pdo->prepare("SELECT COUNT(*) FROM dispatch WHERE unit_id = ? AND status IN ('assigned','en_route','on_site','returning') FOR UPDATE");
    $active->execute([$unitId]);
    if ($active->fetchColumn() > 0) {
        $pdo->rollBack();
        $postFlashType = 'error';
        $flash = "Can't archive — this unit has an active dispatch. Complete or reassign it first.";
    } else {
        $pdo->prepare("UPDATE ptv_units SET archived_at = NOW(), responder_id = NULL, status = 'Offline' WHERE id = ?")->execute([$unitId]);
        $pdo->commit();
        if (function_exists('logActivity')) logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'unit_archived', 'success');
        $flash = 'Unit archived.';
    }
}

        if ($action === 'restore_unit') {
            $unitId = (int)($_POST['unit_id'] ?? 0);
            $pdo->prepare("UPDATE ptv_units SET archived_at = NULL, status = 'Available' WHERE id = ?")->execute([$unitId]);
            if (function_exists('logActivity')) {
                logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'unit_restored', 'success');
            }
            $flash = 'Unit restored. Its status is set to Available — reassign a responder as needed.';
        }
       } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HopeLine unit management error: ' . $e->getMessage());
        $postFlashType = 'error';
        $flash = 'Unit action failed. Check the selected unit and try again.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    redirectAfterPost('units.php', $flash ?: 'No unit action was completed.', $postFlashType);
}

$view = ($_GET['view'] ?? '') === 'archived' ? 'archived' : 'active';
$where = $view === 'archived' ? "WHERE u.archived_at IS NOT NULL" : "WHERE u.archived_at IS NULL";

$units = $pdo->query("
    SELECT u.*, usr.name AS responder_name, usr.email AS responder_email, t.name AS team_name,
           dt.name AS dispatched_team, dt.leader_id AS dispatched_leader
    FROM ptv_units u
    LEFT JOIN users usr ON usr.id = u.responder_id
    LEFT JOIN teams t ON t.id = usr.team_id AND t.archived_at IS NULL
    LEFT JOIN dispatch d ON d.id = (
        SELECT MAX(d2.id) FROM dispatch d2
        WHERE d2.unit_id = u.id AND d2.status IN ('assigned','en_route','on_site','returning')
    )
    LEFT JOIN teams dt ON dt.id = d.team_id
    $where
    ORDER BY u.unit_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$archivedCount = $pdo->query("SELECT COUNT(*) FROM ptv_units WHERE archived_at IS NOT NULL")->fetchColumn();

// Responders not yet assigned to a unit (only relevant for the active view)
$allResponders = $pdo->query("
    SELECT u.id, u.name, u.email, t.name AS team_name
    FROM users u
    LEFT JOIN teams t ON t.id = u.team_id AND t.archived_at IS NULL
    WHERE u.role = 'user' AND u.is_verified = 1 AND u.archived_at IS NULL
    ORDER BY t.name IS NULL, t.name, u.name
")->fetchAll(PDO::FETCH_ASSOC);
$assignedIds = array_filter(array_column($units, 'responder_id'));

$unreadAlerts = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>PTV / Unit Management — HopeLine</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/app.css">
</head>
<body>

<?php require_once __DIR__ . '/../../assets/layouts/admin/admin_sidebar.php'; ?>

<main class="main">
    <div class="page-head page-head--flex">
    <div><h1>Unit Management</h1><p><?php echo count($units); ?> unit(s)</p></div>
        <?php if ($view === 'active'): ?>
        <button class="btn-primary" onclick="document.getElementById('addUnitModal').classList.add('show')">+ Add Unit</button>
        <?php endif; ?>
    </div>

    <?php if ($flash): ?><div class="<?php echo $flashType === 'error' ? 'alert-banner alert-error' : 'flash'; ?>"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>

    <div class="tabs">
        <a href="?view=active" class="tab <?php echo $view === 'active' ? 'active' : ''; ?>" style="text-decoration:none;">Active</a>
        <a href="?view=archived" class="tab <?php echo $view === 'archived' ? 'active' : ''; ?>" style="text-decoration:none;">Archived (<?php echo $archivedCount; ?>)</a>
    </div>

    <?php if (empty($units)): ?>
        <div class="empty-state"><?php echo $view === 'archived' ? 'No archived units.' : 'No units registered yet.'; ?></div>
    <?php else: ?>
    <div class="unit-grid">
        <?php foreach ($units as $u): $statusClass = 'st-' . str_replace(' ', '', $u['status']); ?>
        <div class="ptv-unit-card">
            <div class="ptv-unit-top">
                <div>
                    <div class="ptv-unit-name"><?php echo htmlspecialchars($u['unit_name']); ?></div>
                  <div class="unit-plate"><?php echo htmlspecialchars(($u['vehicle_type'] ?? '') . ' · ' . ($u['plate_no'] ?: 'No plate on file')); ?></div>
                </div>
                <?php if ($view === 'active'): ?>
                <form method="POST">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="unit_id" value="<?php echo $u['id']; ?>">
                    <select name="status" class="status-select <?php echo $statusClass; ?>" onchange="this.form.submit()">
                        <option value="Assigned" <?php echo $u['status']==='Assigned'?'selected':''; ?>>Assigned</option>
                        <option value="Available" <?php echo $u['status']==='Available'?'selected':''; ?>>Available</option>
                        <option value="En Route" <?php echo $u['status']==='En Route'?'selected':''; ?>>En Route</option>
                        <option value="On Site" <?php echo $u['status']==='On Site'?'selected':''; ?>>On Site</option>
                        <option value="Returning" <?php echo $u['status']==='Returning'?'selected':''; ?>>Returning</option>
                        <option value="Offline" <?php echo $u['status']==='Offline'?'selected':''; ?>>Offline / Maintenance</option>
                    </select>
                </form>
                <?php else: ?>
                    <span class="status-select st-Offline">Archived</span>
                <?php endif; ?>
            </div>

            <?php if ($view === 'active'): ?>
            <div class="unit-field">
    <div class="label">Assigned Team</div>
    <form method="POST">
        <input type="hidden" name="action" value="assign_responder">
        <input type="hidden" name="unit_id" value="<?php echo $u['id']; ?>">
        <select name="responder_id" onchange="this.form.submit()" <?php echo $u['dispatched_team'] ? 'disabled' : ''; ?>>
            <option value="">— Unassigned —</option>
            <?php $selectedId = $u['dispatched_leader'] ?: $u['responder_id'];
            foreach ($allResponders as $r): ?>
                <option value="<?php echo $r['id']; ?>" <?php echo $selectedId == $r['id'] ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($r['team_name'] ?: ($r['name'] . ' (no team)')); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>
</div>


            <?php if ($u['dispatched_team']): ?>
    <div class="responder-tag">★ Dispatched to <?php echo htmlspecialchars($u['dispatched_team']); ?></div>
<?php elseif ($u['responder_id']): ?>
    <div class="responder-tag">★ Leader: <?php echo htmlspecialchars($u['responder_name']); ?></div>
<?php else: ?>
    <div class="no-responder">No team linked yet</div>
<?php endif; ?>

            <div style="margin-top:14px; padding-top:12px; border-top:1px dashed rgba(var(--border-rgb),0.2);">
                <form method="POST" onsubmit="return confirm('Archive this unit? It will be unassigned and hidden from active dispatch.');">
                    <input type="hidden" name="action" value="archive_unit">
                    <input type="hidden" name="unit_id" value="<?php echo $u['id']; ?>">
                    <button type="submit" class="btn-mini btn-deactivate" style="width:100%;">Archive Unit</button>
                </form>
            </div>
            <?php else: ?>
            <div class="no-responder">Archived <?php echo date('M j, Y', strtotime($u['archived_at'])); ?></div>
            <div style="margin-top:14px; padding-top:12px; border-top:1px dashed rgba(var(--border-rgb),0.2);">
                <form method="POST">
                    <input type="hidden" name="action" value="restore_unit">
                    <input type="hidden" name="unit_id" value="<?php echo $u['id']; ?>">
                    <button type="submit" class="btn-mini btn-activate" style="width:100%;">Restore Unit</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</main>

<div class="modal-overlay" id="addUnitModal">
    <div class="modal">
        <h3>Add New Unit</h3>
        <form method="POST">
            <input type="hidden" name="action" value="create_unit">
            <div class="field"><label>Unit Name</label><input type="text" name="unit_name" placeholder="e.g. PTV Foxtrot" required></div>
            <div class="field"><label>Plate Number</label><input type="text" name="plate_no" placeholder="e.g. LGU-106"></div>
                      <div class="field">
                <label>Vehicle Type</label>
                <select name="vehicle_type" onchange="document.getElementById('newTypeInput').style.display = this.value === '__new__' ? 'block' : 'none';">
                    <?php foreach ($vehicleTypes as $vt): ?><option><?php echo htmlspecialchars($vt); ?></option><?php endforeach; ?>
                    <option value="__new__">＋ New vehicle type…</option>
                </select>
                <input type="text" name="new_vehicle_type" id="newTypeInput" placeholder="e.g. Rescue Boat" maxlength="50" style="display:none; margin-top:8px;">
            </div>
            <div class="field">
                <label>Assign Responder (optional)</label>
                <select name="responder_id">
                    <option value="">— Unassigned —</option>
                    <?php foreach ($allResponders as $r): ?>
<option value="<?php echo $r['id']; ?>"><?php echo htmlspecialchars($r['team_name'] ?: ($r['name'] . ' (no team)')); ?></option>     
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="document.getElementById('addUnitModal').classList.remove('show')">Cancel</button>
                <button type="submit" class="btn-primary">Add Unit</button>
            </div>
        </form>
    </div>
</div>

</body>
</html>
