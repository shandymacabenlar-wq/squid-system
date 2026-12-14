<?php
require_once 'db.php';
require_once 'includes/auth.php';

$type = trim($_GET['type'] ?? '');

$types = $conn->query("SELECT DISTINCT action_type FROM activity_logs ORDER BY action_type")->fetch_all(MYSQLI_ASSOC);

if ($type !== '') {
    $stmt = $conn->prepare("SELECT * FROM activity_logs WHERE action_type = ? ORDER BY logged_at DESC, id DESC LIMIT 300");
    $stmt->bind_param('s', $type);
    $stmt->execute();
    $logs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $logs = $conn->query("SELECT * FROM activity_logs ORDER BY logged_at DESC, id DESC LIMIT 300")->fetch_all(MYSQLI_ASSOC);
}

$stats = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN DATE(logged_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
        SUM(CASE WHEN logged_at >= (NOW() - INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS week,
        COUNT(DISTINCT username) AS users
    FROM activity_logs
")->fetch_assoc();

$badgeClass = function (string $t): string {
    return match (true) {
        str_contains($t, 'DELETE') => 'badge-rose',
        str_contains($t, 'STOCK_OUT'), str_contains($t, 'ORDER') => 'badge-emerald',
        str_contains($t, 'STOCK_IN'), str_contains($t, 'ADD') => 'badge-cyan',
        str_contains($t, 'ADJUST'), str_contains($t, 'UPDATE') => 'badge-amber',
        default => 'badge-slate',
    };
};

$pageTitle    = 'Activity Log';
$pageSubtitle = 'Audit trail of inventory, menu and order actions';
$active       = 'activity';
$pageIcon     = 'fa-clock-rotate-left';
require 'includes/header.php';
?>

<div class="grid grid-4 mb-4">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Entries</span><span class="stat-icon"><i class="fa-solid fa-list-check"></i></span></div>
        <div class="stat-value"><?= (int) $stats['total'] ?></div>
        <div class="stat-sub">All recorded actions</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Today</span><span class="stat-icon emerald"><i class="fa-solid fa-calendar-day"></i></span></div>
        <div class="stat-value text-emerald"><?= (int) $stats['today'] ?></div>
        <div class="stat-sub">Actions logged today</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Last 7 Days</span><span class="stat-icon violet"><i class="fa-solid fa-calendar-week"></i></span></div>
        <div class="stat-value"><?= (int) $stats['week'] ?></div>
        <div class="stat-sub">Weekly activity volume</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Active Users</span><span class="stat-icon amber"><i class="fa-solid fa-users"></i></span></div>
        <div class="stat-value text-amber"><?= (int) $stats['users'] ?></div>
        <div class="stat-sub">Distinct accounts</div>
    </div>
</div>

<section class="card">
    <div class="card-head">
        <div>
            <h2><i class="fa-solid fa-clock-rotate-left"></i> Activity Timeline</h2>
            <div class="sub">Showing <?= count($logs) ?> entr<?= count($logs) === 1 ? 'y' : 'ies' ?><?= $type ? ' · ' . e($type) : '' ?></div>
        </div>
        <div class="spacer"></div>
        <form method="GET" class="filter-bar">
            <div class="search-field">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input class="input" type="text" data-table-filter="#activityTable" placeholder="Search activity…">
            </div>
            <select class="select" name="type" onchange="this.form.submit()">
                <option value="">All action types</option>
                <?php foreach ($types as $t): ?>
                    <option value="<?= e($t['action_type']) ?>" <?= $type === $t['action_type'] ? 'selected' : '' ?>><?= e($t['action_type']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($type): ?><a href="activity.php" class="btn btn-sm">Clear</a><?php endif; ?>
        </form>
    </div>
    <div class="table-wrap">
        <table class="data" id="activityTable">
            <thead>
                <tr>
                    <th>When</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($logs): foreach ($logs as $log): ?>
                <tr data-row>
                    <td class="nowrap muted"><?= e(date('M j, Y g:i A', strtotime($log['logged_at']))) ?></td>
                    <td class="nowrap">
                        <div class="flex items-center gap-2">
                            <span class="avatar" style="width:26px;height:26px;font-size:10px;border-radius:8px"><?= e(initials($log['username'])) ?></span>
                            <span class="strong"><?= e($log['username']) ?></span>
                        </div>
                    </td>
                    <td><span class="badge <?= $badgeClass($log['action_type']) ?>"><?= e($log['action_type']) ?></span></td>
                    <td><?= e($log['description']) ?></td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="4">
                    <div class="empty-state">
                        <i class="fa-solid fa-clock-rotate-left"></i>
                        <p>No activity recorded<?= $type ? ' for this action type' : ' yet' ?>.</p>
                    </div>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require 'includes/footer.php'; ?>
