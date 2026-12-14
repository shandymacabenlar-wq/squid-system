<?php
require_once 'db.php';
require_once 'includes/auth.php';

$currentMonth = valid_month($_GET['month'] ?? null);
$monthStart = $currentMonth . '-01';

/* ---------- Monthly KPIs ---------- */
$kpiStmt = $conn->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN total_amount ELSE 0 END), 0) AS in_value,
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN total_amount ELSE 0 END), 0) AS out_value,
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN qty ELSE -qty END), 0) AS net_qty,
        COUNT(*) AS movements
    FROM stock_movements
    WHERE DATE_FORMAT(created_at, '%Y-%m') = ?
");
$kpiStmt->bind_param('s', $currentMonth);
$kpiStmt->execute();
$kpi = $kpiStmt->get_result()->fetch_assoc();
$kpiStmt->close();

$stockIn    = (float) $kpi['in_value'];
$stockOut   = (float) $kpi['out_value'];
$netBalance = $stockOut - $stockIn;
$netQty     = (float) $kpi['net_qty'];
$movements  = (int) $kpi['movements'];

/* ---------- Menu orders for the month ---------- */
$orderStmt = $conn->prepare("
    SELECT COALESCE(SUM(total_amount), 0) AS revenue,
           COALESCE(SUM(qty_served), 0)  AS dishes,
           COUNT(*)                      AS tickets
    FROM order_logs
    WHERE DATE_FORMAT(served_at, '%Y-%m') = ?
");
$orderStmt->bind_param('s', $currentMonth);
$orderStmt->execute();
$orders = $orderStmt->get_result()->fetch_assoc();
$orderStmt->close();

/* ---------- Inventory snapshot ---------- */
$inv = $conn->query("
    SELECT
        COUNT(*) AS items,
        COALESCE(SUM(stock * unit_price), 0) AS value,
        SUM(CASE WHEN stock <= reorder_level AND stock > 0 THEN 1 ELSE 0 END) AS low,
        SUM(CASE WHEN stock <= 0 THEN 1 ELSE 0 END) AS `out`
    FROM inventory
")->fetch_assoc();

/* ---------- Recent movements ---------- */
$recentStmt = $conn->prepare("
    SELECT id, item_name, movement_type, qty, unit_price, total_amount, note, created_at
    FROM stock_movements
    WHERE DATE_FORMAT(created_at, '%Y-%m') = ?
    ORDER BY created_at DESC, id DESC
    LIMIT 8
");
$recentStmt->bind_param('s', $currentMonth);
$recentStmt->execute();
$recentRows = $recentStmt->get_result();

/* ---------- Low stock alerts ---------- */
$lowRows = $conn->query("
    SELECT item_name, stock, unit, reorder_level
    FROM inventory
    WHERE stock <= reorder_level
    ORDER BY (stock / NULLIF(reorder_level, 0)) ASC, stock ASC
    LIMIT 5
");

/* ---------- Top dishes ---------- */
$topStmt = $conn->prepare("
    SELECT dish_name, SUM(qty_served) AS qty, SUM(total_amount) AS revenue
    FROM order_logs
    WHERE DATE_FORMAT(served_at, '%Y-%m') = ?
    GROUP BY dish_name
    ORDER BY qty DESC
    LIMIT 5
");
$topStmt->bind_param('s', $currentMonth);
$topStmt->execute();
$topDishes = $topStmt->get_result();

/* ---------- Last 6 months cash flow ---------- */
$chartMonths = [];
$maxChart = 1;
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime($monthStart . ' -' . $i . ' months'));
    $chartMonths[$m] = ['label' => date('M', strtotime($m . '-01')), 'in' => 0.0, 'out' => 0.0];
}
$chartStmt = $conn->prepare("
    SELECT DATE_FORMAT(created_at, '%Y-%m') AS m,
           COALESCE(SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN total_amount ELSE 0 END), 0) AS in_value,
           COALESCE(SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN total_amount ELSE 0 END), 0) AS out_value
    FROM stock_movements
    WHERE created_at >= ?
    GROUP BY m
");
$chartFrom = array_key_first($chartMonths) . '-01';
$chartStmt->bind_param('s', $chartFrom);
$chartStmt->execute();
$chartRes = $chartStmt->get_result();
while ($r = $chartRes->fetch_assoc()) {
    if (isset($chartMonths[$r['m']])) {
        $chartMonths[$r['m']]['in']  = (float) $r['in_value'];
        $chartMonths[$r['m']]['out'] = (float) $r['out_value'];
    }
}
$chartStmt->close();
foreach ($chartMonths as $c) {
    $maxChart = max($maxChart, $c['in'], $c['out']);
}

$topActions = '
<form method="GET" class="filter-bar" style="margin:0">
    <input type="month" name="month" value="' . e($currentMonth) . '" class="input" onchange="this.form.submit()" title="Select month">
</form>
<a href="stock_in.php" class="btn btn-sm"><i class="fa-solid fa-arrow-down"></i> Stock-In</a>
<a href="stock_out.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-arrow-up"></i> Stock-Out</a>';

$monthParam = urlencode($currentMonth);
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim($currentUser['name']))[0] ?: 'there';

$pageTitle    = 'Operations Dashboard';
$pageSubtitle = 'Performance overview for ' . e(month_label($currentMonth));
$active       = 'dashboard';
$pageIcon     = 'fa-gauge-high';
require 'includes/header.php';
?>

<section class="hero-banner">
    <i class="fa-solid fa-fish-fins hero-watermark" aria-hidden="true"></i>
    <div class="hero-content">
        <span class="hero-kicker"><i class="fa-solid fa-fish"></i> Isle Catch Eatery · <?= e(month_label($currentMonth)) ?></span>
        <h2><?= e($greeting) ?>, <span><?= e($firstName) ?></span> 👋</h2>
        <p>Here is your catch summary for the month — stock value, sales and kitchen orders at a glance.</p>
        <div class="hero-chips">
            <span class="hero-chip"><i class="fa-solid fa-arrow-trend-up"></i> Sales <?= peso($stockOut) ?></span>
            <span class="hero-chip"><i class="fa-solid fa-sack-dollar"></i> Net <?= ($netBalance < 0 ? '−' : '') . peso(abs($netBalance)) ?></span>
            <span class="hero-chip <?= (int) $inv['low'] > 0 ? 'warn' : '' ?>"><i class="fa-solid fa-triangle-exclamation"></i> <?= (int) $inv['low'] ?> low stock</span>
            <span class="hero-chip"><i class="fa-solid fa-receipt"></i> <?= (int) $orders['tickets'] ?> order<?= (int) $orders['tickets'] === 1 ? '' : 's' ?></span>
        </div>
    </div>
    <div class="hero-actions">
        <a href="stock_in.php" class="btn"><i class="fa-solid fa-arrow-down"></i> Record Stock-In</a>
        <a href="menu.php" class="btn btn-primary"><i class="fa-solid fa-bell-concierge"></i> Serve an Order</a>
    </div>
</section>

<div class="grid grid-4 mb-4">
    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Monthly Purchases</span>
            <span class="stat-icon"><i class="fa-solid fa-arrow-down-to-line"></i></span>
        </div>
        <div class="stat-value"><?= peso($stockIn) ?></div>
        <div class="stat-sub"><i class="fa-solid fa-box-archive"></i> Stock-in value · <?= $movements ?> movement<?= $movements === 1 ? '' : 's' ?></div>
    </div>

    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Monthly Sales</span>
            <span class="stat-icon emerald"><i class="fa-solid fa-arrow-up-from-bracket"></i></span>
        </div>
        <div class="stat-value text-emerald"><?= peso($stockOut) ?></div>
        <div class="stat-sub"><i class="fa-solid fa-scale-balanced"></i> Stock-out income</div>
    </div>

    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Net Balance</span>
            <span class="stat-icon <?= $netBalance >= 0 ? 'emerald' : 'rose' ?>"><i class="fa-solid fa-sack-dollar"></i></span>
        </div>
        <div class="stat-value <?= $netBalance >= 0 ? 'text-emerald' : 'text-rose' ?>">
            <?= ($netBalance < 0 ? '−' : '') . peso(abs($netBalance)) ?>
        </div>
        <div class="stat-sub">
            <i class="fa-solid <?= $netBalance >= 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down' ?>"></i>
            <?= $netBalance >= 0 ? 'Positive margin this month' : 'Deficit this month' ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Menu Orders</span>
            <span class="stat-icon violet"><i class="fa-solid fa-utensils"></i></span>
        </div>
        <div class="stat-value"><?= peso($orders['revenue']) ?></div>
        <div class="stat-sub"><i class="fa-solid fa-receipt"></i> <?= (int) $orders['tickets'] ?> ticket<?= (int) $orders['tickets'] === 1 ? '' : 's' ?> · <?= qty($orders['dishes']) ?> dish<?= (float) $orders['dishes'] == 1 ? '' : 'es' ?></div>
    </div>
</div>

<div class="grid grid-main-side mb-4">
    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-chart-column"></i> Cash Flow</h2>
                <div class="sub">Last 6 months of stock-in vs stock-out value</div>
            </div>
            <div class="spacer"></div>
            <div class="chart-legend" style="padding:0">
                <span class="legend-item"><span class="legend-dot in"></span> Purchases</span>
                <span class="legend-item"><span class="legend-dot out"></span> Sales</span>
            </div>
        </div>
        <div class="card-pad">
            <div class="chart">
                <?php foreach ($chartMonths as $m => $c): ?>
                    <div class="chart-col" title="<?= e(month_label($m)) ?>">
                        <div class="chart-bars">
                            <div class="chart-bar in" style="height:<?= $c['in'] > 0 ? max(3, round($c['in'] / $maxChart * 100)) : 0 ?>%"
                                 title="Purchases: <?= peso($c['in']) ?>"></div>
                            <div class="chart-bar out" style="height:<?= $c['out'] > 0 ? max(3, round($c['out'] / $maxChart * 100)) : 0 ?>%"
                                 title="Sales: <?= peso($c['out']) ?>"></div>
                        </div>
                        <span class="chart-label"><?= e($c['label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-triangle-exclamation"></i> Low Stock Alerts</h2>
                <div class="sub">At or below reorder level</div>
            </div>
            <div class="spacer"></div>
            <a href="inventory.php?filter=low" class="btn btn-sm">View all</a>
        </div>
        <div class="card-pad" style="padding-top:8px;padding-bottom:10px">
            <?php if ($lowRows->num_rows > 0): ?>
                <?php while ($l = $lowRows->fetch_assoc()):
                    $ratio = (float) $l['reorder_level'] > 0 ? min(100, ((float) $l['stock'] / (float) $l['reorder_level']) * 100) : 0;
                    $critical = (float) $l['stock'] <= 0;
                ?>
                    <div style="padding:10px 0;border-bottom:1px solid rgba(56,189,248,.08)">
                        <div class="flex justify-between items-center gap-2" style="margin-bottom:6px">
                            <span class="strong" style="font-size:12.5px;color:#fff"><?= e($l['item_name']) ?></span>
                            <span class="badge <?= $critical ? 'badge-rose' : 'badge-amber' ?>">
                                <?= $critical ? 'Out of stock' : qty($l['stock']) . ' ' . e($l['unit']) . ' left' ?>
                            </span>
                        </div>
                        <div class="meter <?= $critical ? 'low' : '' ?>"><span style="width:<?= $ratio ?>%"></span></div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="empty-state" style="padding:26px 10px">
                    <i class="fa-solid fa-circle-check" style="color:var(--emerald)"></i>
                    <p>All items are above their reorder level.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<div class="grid grid-main-side">
    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-clock-rotate-left"></i> Recent Transactions</h2>
                <div class="sub">Latest stock movements for <?= e(month_label($currentMonth)) ?></div>
            </div>
            <div class="spacer"></div>
            <a href="reports.php?month=<?= urlencode($currentMonth) ?>" class="btn btn-sm">Full report <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Item</th>
                        <th>Type</th>
                        <th class="right">Qty</th>
                        <th class="right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($recentRows->num_rows > 0): ?>
                    <?php while ($row = $recentRows->fetch_assoc()): ?>
                        <tr>
                            <td class="nowrap muted"><?= e(date('M j, g:i A', strtotime($row['created_at']))) ?></td>
                            <td class="strong"><?= e($row['item_name']) ?></td>
                            <td><?= movement_badge($row['movement_type']) ?></td>
                            <td class="right"><?= qty($row['qty']) ?></td>
                            <td class="right strong"><?= peso($row['total_amount']) ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="5">
                        <div class="empty-state">
                            <i class="fa-solid fa-inbox"></i>
                            <p>No stock movements recorded for this month yet.</p>
                            <p class="small">Use Stock-In or Stock-Out to record your first movement.</p>
                        </div>
                    </td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid" style="gap:18px">
        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-boxes-stacked"></i> Inventory Snapshot</h2>
                    <div class="sub">Live totals across all items</div>
                </div>
            </div>
            <div class="card-pad grid grid-2" style="gap:12px">
                <div>
                    <div class="stat-label">Items tracked</div>
                    <div style="font-size:20px;font-weight:800;margin-top:5px"><?= (int) $inv['items'] ?></div>
                </div>
                <div>
                    <div class="stat-label">Stock value</div>
                    <div style="font-size:20px;font-weight:800;margin-top:5px"><?= peso($inv['value']) ?></div>
                </div>
                <div>
                    <div class="stat-label">Low stock</div>
                    <div style="font-size:20px;font-weight:800;margin-top:5px" class="<?= (int) $inv['low'] > 0 ? 'text-amber' : 'text-emerald' ?>"><?= (int) $inv['low'] ?></div>
                </div>
                <div>
                    <div class="stat-label">Out of stock</div>
                    <div style="font-size:20px;font-weight:800;margin-top:5px" class="<?= (int) $inv['out'] > 0 ? 'text-rose' : 'text-emerald' ?>"><?= (int) $inv['out'] ?></div>
                </div>
            </div>
        </section>

        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-trophy"></i> Top Dishes</h2>
                    <div class="sub">Best sellers this month</div>
                </div>
            </div>
            <div class="card-pad" style="padding-top:8px;padding-bottom:10px">
                <?php if ($topDishes->num_rows > 0): ?>
                    <?php $rank = 1; while ($d = $topDishes->fetch_assoc()): ?>
                        <div class="flex justify-between items-center gap-3" style="padding:9px 0;border-bottom:1px solid rgba(56,189,248,.08)">
                            <div class="flex items-center gap-2" style="min-width:0">
                                <span class="badge <?= $rank === 1 ? 'badge-amber' : 'badge-slate' ?>"><?= $rank ?></span>
                                <span style="font-size:12px;color:#fff;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($d['dish_name']) ?></span>
                            </div>
                            <span class="nowrap text-emerald" style="font-size:11.5px;font-weight:800"><?= qty($d['qty']) ?> · <?= peso($d['revenue']) ?></span>
                        </div>
                    <?php $rank++; endwhile; ?>
                <?php else: ?>
                    <div class="empty-state" style="padding:24px 10px">
                        <i class="fa-solid fa-utensils"></i>
                        <p>No orders served yet this month.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<?php require 'includes/footer.php'; ?>
