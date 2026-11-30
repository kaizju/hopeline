<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/security_logs.php';

requireRole('admin');

$userCounts = $pdo->query("SELECT role, COUNT(*) AS total FROM users GROUP BY role")->fetchAll(PDO::FETCH_KEY_PAIR);
$unitCounts = $pdo->query("SELECT status, COUNT(*) AS total FROM ptv_units GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$totalIncidents = $pdo->query("SELECT COUNT(*) FROM clip_reports")->fetchColumn();
$todayIncidents = $pdo->query("SELECT COUNT(*) FROM clip_reports WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$activeIncidents = $pdo->query("SELECT COUNT(*) FROM clip_reports WHERE status NOT IN ('resolved','cancelled')")->fetchColumn();
$avgResponse = $pdo->query("
    SELECT AVG(TIMESTAMPDIFF(SECOND, c.created_at, d.arrived_at))
    FROM clip_reports c
    JOIN dispatch d ON d.id = (SELECT MAX(d2.id) FROM dispatch d2
                               WHERE d2.clip_report_id = c.id AND d2.arrived_at IS NOT NULL)
")->fetchColumn();

$recentAudit = $pdo->query("SELECT * FROM user_activity_logs ORDER BY created_at DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);

$totalUsers = array_sum($userCounts);
$totalUnits = array_sum($unitCounts);
$unreadAlerts = 0;

function fmtAvgResponse($seconds) {
    if (!$seconds) return '—';
    $m = floor($seconds / 60);
    return $m . ' min';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Admin Dashboard — HopeLine</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/app.css">

</head>
<body>

<?php require_once __DIR__ . '/../../assets/layouts/admin/admin_sidebar.php'; ?>

<main class="main">
    <div class="page-head">
        <h1>Admin Dashboard</h1>
        <p>System-wide overview — <?php echo date('l, F j, Y'); ?></p>
    </div>

    <div class="stats-grid">
        <div class="stat-card"><div class="stat-value"><?php echo $totalUsers; ?></div><div class="stat-label">Total Users</div></div>
        <div class="stat-card"><div class="stat-value"><?php echo $totalUnits; ?></div><div class="stat-label">PTV Units</div></div>
        <div class="stat-card"><div class="stat-value"><?php echo $activeIncidents; ?></div><div class="stat-label">Active Incidents</div></div>
        <div class="stat-card"><div class="stat-value"><?php echo fmtAvgResponse($avgResponse); ?></div><div class="stat-label">Avg. Response Time</div></div>
    </div>

    <div class="dash-layout">
    <div>
        <?php renderSecurityLogCard($pdo, 'admin', (int)$_SESSION['user_id'], BASE_URL . '/app/admin/security-logs.php'); ?>
        <div class="card">
                <div class="card-header"><h2>Incident Volume</h2><a href="<?php echo BASE_URL; ?>/app/admin/incidents.php">View records →</a></div>
                <div class="breakdown-row"><div class="breakdown-label"><span>Total incidents logged (all time)</span><span class="n"><?php echo $totalIncidents; ?></span></div></div>
                <div class="breakdown-row"><div class="breakdown-label"><span>Reported today</span><span class="n"><?php echo $todayIncidents; ?></span></div></div>
                <div class="breakdown-row"><div class="breakdown-label"><span>Currently active</span><span class="n"><?php echo $activeIncidents; ?></span></div></div>
            </div>

            <div class="card">
                <div class="card-header"><h2>Recent System Activity</h2><a href="<?php echo BASE_URL; ?>/app/admin/audit-trail.php">View full trail →</a></div>
                <?php if (empty($recentAudit)): ?>
                    <div class="empty-mini">No activity logged yet.</div>
                <?php else: foreach ($recentAudit as $a): ?>
                <div class="audit-row">
                    <div>
                        <div class="audit-action"><?php echo htmlspecialchars(ucwords(str_replace('_',' ', $a['action']))); ?></div>
                        <div class="audit-meta"><?php echo htmlspecialchars($a['email'] ?? 'unknown'); ?> · <?php echo date('M j, H:i', strtotime($a['created_at'])); ?></div>
                    </div>
                    <span class="audit-status status-<?php echo $a['status']; ?>"><?php echo $a['status']; ?></span>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <div>
            <div class="card">
                <div class="card-header"><h2>Users by Role</h2><a href="<?php echo BASE_URL; ?>/app/admin/users.php">Manage →</a></div>
                <?php
                $roleMeta = ['admin' => ['label' => 'Admin', 'color' => '#b02029'], 'manager' => ['label' => 'Manager', 'color' => '#d9752b'], 'user' => ['label' => 'Responder', 'color' => '#3f7a5c']];
                foreach ($roleMeta as $role => $meta):
                    $n = $userCounts[$role] ?? 0;
                    $pct = $totalUsers > 0 ? round(($n / $totalUsers) * 100) : 0;
                ?>
                <div class="breakdown-row">
                    <div class="breakdown-label"><span><?php echo $meta['label']; ?></span><span class="n"><?php echo $n; ?></span></div>
                    <div class="bar-track"><div class="bar-fill" style="width:<?php echo $pct; ?>%; background:<?php echo $meta['color']; ?>"></div></div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="card">
                <div class="card-header"><h2>PTV Unit Status</h2><a href="<?php echo BASE_URL; ?>/app/admin/units.php">Manage →</a></div>
                <?php
                $statusMeta = ['Available' => '#3f7a5c', 'En Route' => '#d9752b', 'On Site' => '#b02029', 'Returning' => '#739ab9', 'Offline' => '#4a5c6b'];
                foreach ($statusMeta as $label => $color):
                    $n = $unitCounts[$label] ?? 0;
                    $pct = $totalUnits > 0 ? round(($n / $totalUnits) * 100) : 0;
                    if ($n === 0 && !isset($unitCounts[$label])) continue;
                ?>
                <div class="breakdown-row">
                    <div class="breakdown-label"><span><?php echo $label; ?></span><span class="n"><?php echo $n; ?></span></div>
                    <div class="bar-track"><div class="bar-fill" style="width:<?php echo $pct; ?>%; background:<?php echo $color; ?>"></div></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</main>

</body>
</html>
