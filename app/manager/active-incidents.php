<?php
if (session_status() === PHP_SESSION_NONE) session_start();
function parseNeeds($s) {
    $out = [];
    foreach (explode(',', (string)$s) as $part) {
        if (preg_match('/^\s*(.+?)\s+x(\d+)\s*$/i', $part, $m)) $out[$m[1]] = (int)$m[2];
    }
    return $out;
}
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/closeout.php';
require_once __DIR__ . '/../../config/alerts.php';
requireLogin();
if (($_SESSION['role'] ?? '') === 'user') redirect('/app/responder/dashboard.php');
requireRole(['admin', 'manager']);
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');

// Show + clear flash from the previous request
$flash = consumeFlash();
$flashType = consumeFlashType();
$postFlashType = 'success';
function outcomeStage($i) {
    if ($i['dispatch_status'] !== 'on_site') return null;
    if (empty($i['incident_photo'])) return ['Waiting for site photo', 'warn'];
    if (empty($i['site_outcome'])) return ['Assessing patient — outcome pending', 'warn'];
    if ($i['site_outcome'] === 'minor') return ['Minor case — treated on site', 'ok'];
    if (empty($i['hospital_arrived_at'])) return ['En route to ' . $i['hospital_name'], 'info'];
    if (empty($i['hospital_accepted_at'])) return ['At ' . $i['hospital_name'] . ' — awaiting acceptance', 'warn'];
    return ['Accepted by ' . $i['hospital_name'], 'ok'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAdmin) { http_response_code(403); exit('Read-only for admin.'); }
    $action = $_POST['action'] ?? '';
    $msg = '';
  
    try {
        if ($action === 'save_closeout') { $msg = saveCloseout($pdo, (int)($_POST['dispatch_id'] ?? 0)); }
         if ($action === 'dispatch') {
    $clipId = (int)($_POST['clip_report_id'] ?? 0);
    $teamId = (int)($_POST['team_id'] ?? 0);

    $pdo->beginTransaction();

    $t = $pdo->prepare("SELECT name, leader_id FROM teams WHERE id = ? AND archived_at IS NULL FOR UPDATE");
$t->execute([$teamId]); $team = $t->fetch(PDO::FETCH_ASSOC);
$teamName = $team['name'] ?? ''; $leaderId = (int)($team['leader_id'] ?? 0);
// vehicle query
    $c = $pdo->prepare("SELECT problem_resources FROM clip_reports WHERE id = ? AND status NOT IN ('resolved','cancelled') FOR UPDATE");
    $c->execute([$clipId]);
    $needs = parseNeeds($c->fetchColumn());

    $busy = $pdo->prepare("SELECT COUNT(*) FROM dispatch WHERE team_id = ? AND status IN ('assigned','en_route','on_site','returning') FOR UPDATE");
    $busy->execute([$teamId]);
    $already = $pdo->prepare("SELECT COUNT(*) FROM dispatch WHERE clip_report_id = ? AND status IN ('assigned','en_route','on_site','returning') FOR UPDATE");
    $already->execute([$clipId]);
    if (!$teamName) {
        $pdo->rollBack();
        $postFlashType = 'error';
        $msg = 'Team not found.';
        } elseif ($already->fetchColumn() > 0) {
        $pdo->rollBack();
        $postFlashType = 'error';
        $msg = 'This incident is already assigned to a team.';
    } elseif ($busy->fetchColumn() > 0) {
        $pdo->rollBack();
        $postFlashType = 'error';
        $msg = $teamName . ' is already on another dispatch.';
    } else {
        $picked = []; $missing = []; $createdDispatchIds = [];
        foreach ($needs as $type => $qty) {
            $q = $pdo->prepare("SELECT id FROM ptv_units
                                WHERE vehicle_type = ? AND status = 'Available' AND archived_at IS NULL
                                ORDER BY (responder_id <=> ?) DESC, unit_name LIMIT " . (int)$qty . " FOR UPDATE");
$q->execute([$type, $leaderId]);
            $ids = $q->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) $picked[] = (int)$id;
            if (count($ids) < $qty) $missing[] = $type . ' x' . ($qty - count($ids));
        }

        if (!$picked) {
            $pdo->rollBack();
            $postFlashType = 'error';
            $msg = 'No available vehicle for the types this incident needs.';
        } else {
            $ins = $pdo->prepare("INSERT INTO dispatch (clip_report_id, unit_id, team_id, dispatched_by, status, predicted_eta_minutes)
                                  SELECT ?, ?, ?, ?, 'assigned', predicted_eta_minutes FROM clip_reports WHERE id = ?");
            $upd = $pdo->prepare("UPDATE ptv_units SET status='Assigned' WHERE id=?");
            foreach ($picked as $uid) {
                $ins->execute([$clipId, $uid, $teamId, currentUserId(), $clipId]);
                $createdDispatchIds[] = (int)$pdo->lastInsertId();
                $upd->execute([$uid]);
            }
            $pdo->prepare("UPDATE clip_reports SET status='dispatched' WHERE id=?")->execute([$clipId]);
            foreach ($createdDispatchIds as $createdDispatchId) {
                recordIncidentAlert($pdo, $clipId, $createdDispatchId, 'unit_dispatched', 'Response unit dispatched', $teamName . ' dispatched to the incident.', (int)currentUserId());
            }
            $pdo->commit();

            if (function_exists('logActivity')) {
                logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'dispatch_assigned', 'success');
            }
            $msg = $teamName . ' dispatched with ' . count($picked) . ' vehicle(s).'
                 . ($missing ? ' Not available: ' . implode(', ', $missing) . '.' : '');
        }
    }
}

        if ($action === 'resolve') {
            $clipId = (int)($_POST['clip_report_id'] ?? 0);
            $pdo->beginTransaction();

            $find = $pdo->prepare("SELECT id, unit_id FROM dispatch
                       WHERE clip_report_id = ? AND status = 'on_site'
                       FOR UPDATE");
            $find->execute([$clipId]);
            $active = $find->fetchAll(PDO::FETCH_ASSOC);

            if (!$active) {
                $pdo->rollBack();
                $postFlashType = 'error';
                $msg = 'Can\'t complete yet — the PTV hasn\'t arrived on site.';
            } else {
                $pdo->prepare("UPDATE clip_reports SET status='resolved' WHERE id=?")->execute([$clipId]);
                foreach ($active as $d) {
                    $pdo->prepare("UPDATE dispatch SET status='returning', resolved_at=NOW() WHERE id=?")->execute([$d['id']]);
                    $pdo->prepare("UPDATE ptv_units SET status='Returning' WHERE id=?")->execute([$d['unit_id']]);
                    recordIncidentAlert($pdo, $clipId, (int)$d['id'], 'incident_completed', 'Incident marked completed', 'The unit is returning to the command center.', (int)currentUserId());
                }
                $pdo->commit();
                $msg = 'Incident marked as completed. Unit is now returning to command center.';
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HopeLine dispatch action failed: ' . $e->getMessage());
        $postFlashType = 'error';
        $msg = 'Action failed. Refresh the page and try again.';
    }
        if ($action === 'cancel_incident') {
            $clipId = (int)($_POST['clip_report_id'] ?? 0);
            try {
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT status FROM clip_reports WHERE id = ? FOR UPDATE");
            $st->execute([$clipId]);
            $cur = $st->fetchColumn();
            if ($cur === false || in_array($cur, ['resolved', 'cancelled'], true)) {
                $pdo->rollBack();
                $postFlashType = 'error';
                $msg = 'Only pending or dispatched incidents can be cancelled.';
            } else {
                $act = "('assigned','en_route','on_site','returning')";
                $dispatchQuery = $pdo->prepare("SELECT id FROM dispatch WHERE clip_report_id = ? AND status IN $act FOR UPDATE");
                $dispatchQuery->execute([$clipId]);
                $cancelledDispatchIds = array_map('intval', $dispatchQuery->fetchAll(PDO::FETCH_COLUMN));
                // release vehicles BEFORE the dispatch rows stop counting as active
                $pdo->prepare("UPDATE ptv_units u JOIN dispatch d ON d.unit_id = u.id
                               SET u.status = 'Available', u.current_lat = ?, u.current_lng = ?
                               WHERE d.clip_report_id = ? AND d.status IN $act")
                    ->execute([PTV_BASE_LAT, PTV_BASE_LNG, $clipId]);
                $pdo->prepare("UPDATE dispatch SET status = 'cancelled' WHERE clip_report_id = ? AND status IN $act")->execute([$clipId]);
                $pdo->prepare("UPDATE clip_reports SET status = 'cancelled' WHERE id = ?")->execute([$clipId]);
                if ($cancelledDispatchIds) {
                    foreach ($cancelledDispatchIds as $cancelledDispatchId) {
                        recordIncidentAlert($pdo, $clipId, $cancelledDispatchId, 'incident_cancelled', 'Incident cancelled', 'The incident was cancelled and its assigned vehicle was released.', (int)currentUserId());
                    }
                } else {
                    recordIncidentAlert($pdo, $clipId, null, 'incident_cancelled', 'Incident cancelled', 'The incident was cancelled.', (int)currentUserId());
                }
                $pdo->commit();
                if (function_exists('logActivity')) logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'incident_cancelled', 'success');
                $msg = 'Incident cancelled and its vehicles released.';
            }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('HopeLine incident cancellation failed: ' . $e->getMessage());
                $postFlashType = 'error';
                $msg = 'Incident cancellation failed. Refresh the page and try again.';
            }
        }
    // Post/Redirect/Get: this is what stops reload from re-submitting
    redirectAfterPost('active-incidents.php', $msg ?: 'No incident action was completed.', $postFlashType);
}
$incidents = []; $teams = []; $busyTeams = []; $loadError = '';
// ---- Fetch data ----
try {
        $incidents = $pdo->query("
    SELECT c.*, d.id AS dispatch_id, d.status AS dispatch_status, d.unit_id, u.unit_name,
   t.name AS team_name,
   d.incident_photo, d.incident_details, d.photo_lat, d.photo_lng, d.photo_location,
   d.photo_taken_at, d.photo_gps_source, d.site_outcome, d.hospital_name,d.hospital_arrived_at, d.hospital_accepted_at, d.declined_hospitals,
   d.arrived_at, d.patient_name, d.patient_age_group, d.patient_sex, d.victim_count, d.vital_signs, d.alcohol_breath, d.closeout_remarks,
           (SELECT dl.reason FROM delay_logs dl WHERE dl.dispatch_id=d.id AND dl.resolved_at IS NULL ORDER BY dl.started_at DESC LIMIT 1) AS active_delay_reason,
           (SELECT dl.started_at FROM delay_logs dl WHERE dl.dispatch_id=d.id AND dl.resolved_at IS NULL ORDER BY dl.started_at DESC LIMIT 1) AS active_delay_started_at,
           (SELECT dl.notes FROM delay_logs dl WHERE dl.dispatch_id=d.id AND dl.resolved_at IS NULL ORDER BY dl.started_at DESC LIMIT 1) AS active_delay_notes,
           (SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE, dl.started_at, COALESCE(dl.resolved_at,NOW()))),0) FROM delay_logs dl WHERE dl.dispatch_id=d.id) AS total_delay_minutes,
           (SELECT COUNT(*) FROM delay_logs dl WHERE dl.dispatch_id=d.id) AS delay_count,
           (SELECT GROUP_CONCAT(u3.unit_name ORDER BY u3.unit_name SEPARATOR ', ')
              FROM dispatch d3 JOIN ptv_units u3 ON u3.id = d3.unit_id
              WHERE d3.clip_report_id = c.id AND d3.status IN ('assigned','en_route','on_site')) AS vehicles
    FROM clip_reports c
    LEFT JOIN dispatch d ON d.id = (
        SELECT MAX(d2.id) FROM dispatch d2
        WHERE d2.clip_report_id = c.id
          AND d2.status IN ('assigned','en_route','on_site')
    )
    LEFT JOIN ptv_units u ON u.id = d.unit_id
    LEFT JOIN teams t ON t.id = d.team_id
    WHERE c.status NOT IN ('resolved','cancelled')
    ORDER BY FIELD(c.severity,'Critical','High','Moderate','Low'), c.created_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

     $teams = $pdo->query("SELECT t.id, t.name FROM teams t WHERE t.archived_at IS NULL ORDER BY t.name")->fetchAll(PDO::FETCH_ASSOC);
    $busyTeams = array_map('intval', $pdo->query("SELECT DISTINCT team_id FROM dispatch WHERE team_id IS NOT NULL AND status IN ('assigned','en_route','on_site','returning')")->fetchAll(PDO::FETCH_COLUMN));
} catch (PDOException $e) {
    error_log('HopeLine active incidents could not be loaded: ' . $e->getMessage());
    $loadError = 'Active incidents could not be loaded. Refresh the page or contact an administrator.';
}


?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Active Incidents — HopeLine</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/app.css">
</head>
<body>

<?php
$unreadAlerts = 0;
if ($isAdmin) require_once __DIR__ . '/../../assets/layouts/admin/admin_sidebar.php';
else require_once __DIR__ . '/../../assets/layouts/manager/manager_sidebar.php';
?>

<main class="main">
    <?php if ($loadError): ?><div class="alert-banner alert-error"><?php echo htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <div class="page-head">
        <h1>Active Incidents</h1>
        <p>All pending and in-progress incidents, sorted by severity.</p>
    </div>

    <?php if ($flash): ?><div class="<?php echo $flashType === 'error' ? 'alert-banner alert-error' : 'flash'; ?>"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>

    <div class="toolbar">
        <input type="text" id="searchBox" placeholder="Search CLIP ref, caller, barangay...">
        <select id="severityFilter">
            <option value="all">All Severities</option>
            <option value="Critical">Critical</option>
            <option value="High">High</option>
            <option value="Moderate">Moderate</option>
            <option value="Low">Low</option>
        </select>
        <select id="statusFilter">
            <option value="all">All Statuses</option>
            <option value="pending">Pending</option>
            <option value="dispatched">Dispatched / En Route</option>
        </select>
    </div>

    <div id="incidentList">
        <?php if (empty($incidents)): ?>
            <div class="empty-state">No active incidents. All clear.</div>
        <?php else: ?>
            <?php foreach ($incidents as $inc):
                $mins = round((time() - strtotime($inc['created_at'])) / 60);
                $statusClass = 'status-' . ($inc['dispatch_status'] ?? $inc['status']);
                $statusLabel = $inc['dispatch_status'] ? ucfirst(str_replace('_',' ', $inc['dispatch_status'])) : 'Pending';
            ?>
            <div class="incident-card"
                 data-severity="<?php echo htmlspecialchars($inc['severity']); ?>"
                 data-status="<?php echo $inc['dispatch_id'] ? 'dispatched' : 'pending'; ?>"
                 data-search="<?php echo htmlspecialchars(strtolower($inc['clip_ref'].' '.$inc['caller_name'].' '.$inc['barangay'])); ?>">
                 <?php if ($os = outcomeStage($inc)): ?><div class="outcome-pill os-<?php echo $os[1]; ?>"><?php echo htmlspecialchars($os[0]); ?></div><?php endif; ?>
                <div class="incident-top">
                    <div class="incident-title-wrap">
                        <span class="sev-badge sev-<?php echo $inc['severity']; ?>"><?php echo $inc['severity']; ?></span>
                        <div>
                            <div class="incident-title"><?php echo htmlspecialchars($inc['incident_type']); ?> — <?php echo htmlspecialchars($inc['barangay']); ?></div>
                            <div class="clip-ref"><?php echo htmlspecialchars($inc['clip_ref']); ?> · <?php echo $mins; ?>m ago</div>
                        </div>
                    </div>
                    <span class="status-pill <?php echo $statusClass; ?>"><?php echo $statusLabel; ?></span>
                </div>

                <div class="incident-body">
                    <div class="info-block"><div class="label">Patients</div><div class="value"><?php echo (int)$inc['patient_count']; ?></div></div>
                    <div class="info-block"><div class="label">Caller</div><div class="value"><?php echo htmlspecialchars($inc['caller_name']); ?></div></div>
                    <div class="info-block"><div class="label">Received via</div><div class="value"><?php echo htmlspecialchars($inc['report_source'] ?: '—'); ?></div></div>
                    <div class="info-block"><div class="label">Resources Needed</div><div class="value"><?php echo htmlspecialchars($inc['problem_resources']); ?></div></div>
                    <div class="info-block"><div class="label">Reported</div><div class="value"><?php echo date('H:i', strtotime($inc['created_at'])); ?></div></div>
                </div>
<?php if ($inc['active_delay_reason']): $activeDelayMins = max(0, round((time() - strtotime($inc['active_delay_started_at'])) / 60)); ?>
                <div class="active-delay-banner" style="margin:12px 0;padding:12px 14px;border-left:4px solid var(--high);background:rgba(217,117,43,.12);border-radius:8px;">
                    <strong>Delay: <?php echo htmlspecialchars($inc['active_delay_reason']); ?></strong>
                    <span> +<?php echo $activeDelayMins; ?>m ongoing</span>
                    <?php if ($inc['active_delay_notes']): ?><div><?php echo htmlspecialchars($inc['active_delay_notes']); ?></div><?php endif; ?>
                    <?php if ($inc['predicted_eta_minutes'] !== null): ?><div>Adjusted ETA: <?php echo round((float)$inc['predicted_eta_minutes']) + (int)$inc['total_delay_minutes']; ?> min</div><?php endif; ?>
                </div>
<?php elseif ((int)$inc['delay_count'] > 0): ?>
                <div class="delay-summary" style="margin:10px 0;color:var(--high);">Total delay: +<?php echo (int)$inc['total_delay_minutes']; ?>m (<?php echo (int)$inc['delay_count']; ?> events)</div>
<?php endif; ?>
<?php if (!empty($inc['incident_photo'])): ?>
<div style="display:flex;gap:12px;align-items:flex-start;margin:12px 0;">
    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($inc['incident_photo']); ?>" target="_blank">
        <img src="<?php echo BASE_URL . '/' . htmlspecialchars($inc['incident_photo']); ?>" style="width:130px;height:96px;object-fit:cover;border-radius:8px;">
    </a>
    <div class="info-block">
        <div class="label">Site photo<?php echo $inc['photo_taken_at'] ? ' · ' . date('H:i', strtotime($inc['photo_taken_at'])) : ''; ?></div>
<?php if ($inc['photo_lat']): ?>
    <div class="value">Incident coordinates (<?php echo htmlspecialchars(strtoupper($inc['photo_gps_source'])); ?>)</div>
    <div class="value"><a href="https://www.openstreetmap.org/?mlat=<?php echo $inc['photo_lat']; ?>&mlon=<?php echo $inc['photo_lng']; ?>#map=18/<?php echo $inc['photo_lat']; ?>/<?php echo $inc['photo_lng']; ?>" target="_blank"><?php echo round($inc['photo_lat'], 6) . ', ' . round($inc['photo_lng'], 6); ?></a></div>
    <div class="value"><?php echo htmlspecialchars($inc['photo_location'] ?: ''); ?></div>
<?php else: ?><div class="value" style="color:var(--high)">No GPS found in photo</div><?php endif; ?>
<?php if ($inc['site_outcome'] === 'hospital'): ?>
    <div class="value">Hospital: <?php echo htmlspecialchars($inc['hospital_name'] ?: '—'); ?></div>
    <?php if ($inc['hospital_arrived_at']): ?><div class="value">Arrived <?php echo date('H:i', strtotime($inc['hospital_arrived_at'])); ?></div><?php endif; ?>
    <?php if ($inc['hospital_accepted_at']): ?><div class="value">Accepted <?php echo date('H:i', strtotime($inc['hospital_accepted_at'])); ?></div><?php endif; ?>
    <?php if ($d = json_decode($inc['declined_hospitals'] ?: '[]', true)): ?><div class="value">Declined: <?php echo htmlspecialchars(implode(', ', $d)); ?></div><?php endif; ?>
<?php elseif ($inc['site_outcome'] === 'minor'): ?><div class="value">Minor (bandage only)</div><?php endif; ?>
    </div>
</div>
<?php endif; ?>
                <div class="incident-actions">
    <?php if ($inc['team_name']): ?>
        <div class="responder-tag" style="font-weight:600;">
            Assigned to <?php echo htmlspecialchars($inc['team_name']); ?><?php echo $inc['vehicles'] ? ' · ' . htmlspecialchars($inc['vehicles']) : ''; ?>
        </div>

    <?php endif; ?>

    <?php if (!$isAdmin && canEditCloseout($inc)) closeoutButton($inc); ?>
    <?php if ($inc['dispatch_status'] === 'on_site'): ?>
        <form method="POST" style="margin-left:auto;">
            <input type="hidden" name="action" value="resolve">
            <input type="hidden" name="clip_report_id" value="<?php echo $inc['id']; ?>">
            <button type="submit" class="btn btn-resolve">Mark Completed</button>
        </form>
    <?php else: ?>
        <button type="button" class="btn btn-resolve" disabled style="margin-left:auto;opacity:.4;cursor:not-allowed;" title="Unlocks when the team arrives on site">Awaiting arrival</button>

        <?php if (!$inc['dispatch_id']): ?>
        <form method="POST" class="dispatch-form">
            <input type="hidden" name="action" value="dispatch">
            <input type="hidden" name="clip_report_id" value="<?php echo $inc['id']; ?>">
            <select name="team_id" required>
                <option value="">Assign a team...</option>
                <?php foreach ($teams as $t): $isBusy = in_array((int)$t['id'], $busyTeams, true); ?>
                    <option value="<?php echo $t['id']; ?>" <?php echo $isBusy ? 'disabled' : ''; ?>>
                        <?php echo htmlspecialchars($t['name']); ?><?php echo $isBusy ? ' (on dispatch)' : ''; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-dispatch">Dispatch</button>
        </form>
                <?php endif; ?>
    <?php endif; ?>
    <form method="POST" onsubmit="return confirm('Cancel this incident? Assigned vehicles will be released and the team stood down.');">
        <input type="hidden" name="action" value="cancel_incident">
        <input type="hidden" name="clip_report_id" value="<?php echo $inc['id']; ?>">
        <button type="submit" class="btn-cancel-inc">Cancel incident</button>
    </form>
</div>
<!-- /.incident-actions -->
            </div><!-- /.incident-card -->
            <?php endforeach; ?>
        <?php endif; ?>
    </div><!-- /#incidentList -->: <?php foreach ($incidents as $inc) if (!$isAdmin && canEditCloseout($inc)) closeoutModal($inc); ?>
</main>

<script>
    setInterval(async function () {
    if (document.hidden) return;
    var a = document.activeElement;
    if (a && a.closest('#incidentList') && /SELECT|INPUT|TEXTAREA/.test(a.tagName)) return;
    if ([].some.call(document.querySelectorAll('.dispatch-form select'), function (s) { return s.value; })) return;
    try {
       // active-incidents.php auto-refresh
       if (document.querySelector('.modal-overlay.show')) return;
var r = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store',
                                     headers: { 'X-Requested-With': 'fetch' } });
        var doc = new DOMParser().parseFromString(await r.text(), 'text/html');
        var fresh = doc.getElementById('incidentList');
        if (fresh) { document.getElementById('incidentList').innerHTML = fresh.innerHTML; applyFilters(); }
    } catch (e) { console.warn('Could not refresh active incidents.', e); }
}, 5000);
    const searchBox = document.getElementById('searchBox');
    const sevFilter = document.getElementById('severityFilter');
    const statusFilter = document.getElementById('statusFilter');
    

    function applyFilters() {
        const term = searchBox.value.toLowerCase();
        const sev = sevFilter.value;
        const stat = statusFilter.value;
        document.querySelectorAll('.incident-card').forEach(card => {
            const matchesSearch = card.dataset.search.includes(term);
            const matchesSev = sev === 'all' || card.dataset.severity === sev;
            const matchesStatus = stat === 'all' || card.dataset.status === stat;
            card.style.display = (matchesSearch && matchesSev && matchesStatus) ? '' : 'none';
        });
    }
    searchBox.addEventListener('input', applyFilters);
    sevFilter.addEventListener('change', applyFilters);
    statusFilter.addEventListener('change', applyFilters);
</script>

</body>
</html>
