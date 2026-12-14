<?php
require_once 'db.php';
require_once 'includes/auth.php';

$currentMonth = valid_month($_GET['month'] ?? null);
$typeFilter   = in_array($_GET['type'] ?? '', ['STOCK_IN', 'STOCK_OUT'], true) ? $_GET['type'] : '';

/* ---------------- Add a new dish (auto-appears in this report) ---------------- */
if (is_post()) {
    verify_csrf();

    $dishName    = trim($_POST['dish_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price       = max(0, (float) ($_POST['price'] ?? 0));
    $postMonth   = valid_month($_POST['month'] ?? null);

    if ($dishName === '') {
        flash('error', 'Please enter a dish name.');
    } else {
        $dupe = $conn->prepare("SELECT id FROM menu_items WHERE LOWER(dish_name) = LOWER(?) LIMIT 1");
        $dupe->bind_param('s', $dishName);
        $dupe->execute();
        $already = $dupe->get_result()->fetch_assoc();
        $dupe->close();

        if ($already) {
            flash('error', "'{$dishName}' is already on the menu.");
        } else {
            $ins = $conn->prepare("INSERT INTO menu_items (dish_name, description, price, is_available) VALUES (?, ?, ?, 1)");
            $ins->bind_param('ssd', $dishName, $description, $price);
            if ($ins->execute()) {
                activity_log($conn, 'MENU', "Added dish '{$dishName}' (" . peso($price) . ") from Reports");
                flash('success', "'{$dishName}' was added and now appears in the dish report.");
            } else {
                flash('error', 'Could not add that dish.');
            }
            $ins->close();
        }
    }
    redirect('reports.php?month=' . urlencode($postMonth) . '#dish-report');
}

/* ---------------- Monthly summary ---------------- */
$sumStmt = $conn->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN total_amount ELSE 0 END), 0) AS in_value,
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN total_amount ELSE 0 END), 0) AS out_value,
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN qty ELSE 0 END), 0) AS in_qty,
        COALESCE(SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN qty ELSE 0 END), 0) AS out_qty,
        COUNT(*) AS movements
    FROM stock_movements
    WHERE DATE_FORMAT(created_at, '%Y-%m') = ?
");
$sumStmt->bind_param('s', $currentMonth);
$sumStmt->execute();
$sum = $sumStmt->get_result()->fetch_assoc();
$sumStmt->close();

$income    = (float) $sum['out_value'];
$purchases = (float) $sum['in_value'];
$net       = $income - $purchases;

/* ---------------- Menu orders ---------------- */
$ordStmt = $conn->prepare("
    SELECT COALESCE(SUM(total_amount), 0) AS revenue,
           COALESCE(SUM(qty_served), 0)  AS dishes,
           COUNT(*)                      AS tickets
    FROM order_logs
    WHERE DATE_FORMAT(served_at, '%Y-%m') = ?
");
$ordStmt->bind_param('s', $currentMonth);
$ordStmt->execute();
$menu = $ordStmt->get_result()->fetch_assoc();
$ordStmt->close();

$topStmt = $conn->prepare("
    SELECT dish_name, SUM(qty_served) AS qty, SUM(total_amount) AS revenue
    FROM order_logs
    WHERE DATE_FORMAT(served_at, '%Y-%m') = ?
    GROUP BY dish_name ORDER BY qty DESC LIMIT 6
");
$topStmt->bind_param('s', $currentMonth);
$topStmt->execute();
$topDishes = $topStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$topStmt->close();

/* ---------------- Dish sales report (lists every dish, even with zero sales) ---------------- */
$dishStmt = $conn->prepare("
    SELECT mi.id, mi.dish_name, mi.description, mi.price, mi.is_available,
           COALESCE(SUM(ol.qty_served), 0)   AS sold,
           COALESCE(SUM(ol.total_amount), 0) AS revenue,
           COUNT(ol.id)                      AS tickets
    FROM menu_items mi
    LEFT JOIN order_logs ol
           ON ol.dish_name = mi.dish_name
          AND DATE_FORMAT(ol.served_at, '%Y-%m') = ?
    GROUP BY mi.id, mi.dish_name, mi.description, mi.price, mi.is_available
    ORDER BY sold DESC, revenue DESC, mi.dish_name ASC
");
$dishStmt->bind_param('s', $currentMonth);
$dishStmt->execute();
$dishReport = $dishStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$dishStmt->close();

$dishRevenue = 0.0;
foreach ($dishReport as $row) {
    $dishRevenue += (float) $row['revenue'];
}
foreach ($dishReport as &$row) {
    $row['share'] = $dishRevenue > 0 ? ((float) $row['revenue'] / $dishRevenue) * 100 : 0.0;
}
unset($row);

$bestDish = null;
foreach ($dishReport as $row) {
    if ((float) $row['sold'] > 0) {
        $bestDish = $row;
        break;
    }
}

/* ---------------- Per-inventory report (each item + month totals) ---------------- */
$invStmt = $conn->prepare("
    SELECT
        i.id,
        i.item_name,
        i.category,
        i.stock,
        i.unit,
        i.unit_price,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_IN'  THEN sm.qty ELSE 0 END), 0) AS in_qty,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_OUT' THEN sm.qty ELSE 0 END), 0) AS out_qty,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_IN'  THEN sm.total_amount ELSE 0 END), 0) AS expense,
        COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_OUT' THEN sm.total_amount ELSE 0 END), 0) AS income
    FROM inventory i
    LEFT JOIN stock_movements sm
           ON sm.inventory_id = i.id
          AND DATE_FORMAT(sm.created_at, '%Y-%m') = ?
    GROUP BY i.id, i.item_name, i.category, i.stock, i.unit, i.unit_price
    ORDER BY (COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_IN' THEN sm.total_amount ELSE 0 END), 0)
            + COALESCE(SUM(CASE WHEN sm.movement_type = 'STOCK_OUT' THEN sm.total_amount ELSE 0 END), 0)) DESC,
             i.item_name ASC
");
$invStmt->bind_param('s', $currentMonth);
$invStmt->execute();
$inventoryReport = $invStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$invStmt->close();

$inventoryExpenseTotal = 0.0;
$inventoryIncomeTotal  = 0.0;
$inventoryStockValue   = 0.0;
foreach ($inventoryReport as $ir) {
    $inventoryExpenseTotal += (float) $ir['expense'];
    $inventoryIncomeTotal  += (float) $ir['income'];
    $inventoryStockValue   += (float) $ir['stock'] * (float) $ir['unit_price'];
}

/* ---------------- Item breakdown ---------------- */
$breakStmt = $conn->prepare("
    SELECT item_name,
           SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN qty ELSE 0 END) AS in_qty,
           SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN qty ELSE 0 END) AS out_qty,
           SUM(CASE WHEN movement_type = 'STOCK_IN'  THEN total_amount ELSE 0 END) AS in_value,
           SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN total_amount ELSE 0 END) AS out_value,
           COUNT(*) AS entries
    FROM stock_movements
    WHERE DATE_FORMAT(created_at, '%Y-%m') = ?
    GROUP BY item_name
    ORDER BY (SUM(CASE WHEN movement_type = 'STOCK_IN' THEN total_amount ELSE 0 END)
            + SUM(CASE WHEN movement_type = 'STOCK_OUT' THEN total_amount ELSE 0 END)) DESC
");
$breakStmt->bind_param('s', $currentMonth);
$breakStmt->execute();
$breakdown = $breakStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$breakStmt->close();
/* ---------------- Full movement list ---------------- */
$moveStmt = $conn->prepare("
    SELECT sm.*, i.unit
    FROM stock_movements sm
    LEFT JOIN inventory i ON i.id = sm.inventory_id
    WHERE DATE_FORMAT(sm.created_at, '%Y-%m') = ?
      AND (? = '' OR sm.movement_type = ?)
    ORDER BY sm.created_at DESC, sm.id DESC
    LIMIT 300
");
$moveStmt->bind_param('sss', $currentMonth, $typeFilter, $typeFilter);
$moveStmt->execute();
$movements = $moveStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$moveStmt->close();

/* ---------------- CSV export ---------------- */
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="squid-report-' . $currentMonth . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Item', 'Type', 'Quantity', 'Unit', 'Unit Price', 'Total Amount', 'Note']);
    foreach ($movements as $m) {
        fputcsv($out, [
            $m['created_at'],
            $m['item_name'],
            $m['movement_type'] === 'STOCK_IN' ? 'Stock-In' : 'Stock-Out',
            $m['qty'],
            $m['unit'] ?? '',
            $m['unit_price'],
            $m['total_amount'],
            $m['note'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

if (($_GET['export'] ?? '') === 'dishes') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="squid-dishes-' . $currentMonth . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Rank', 'Dish', 'Price', 'Sold', 'Orders', 'Revenue', 'Share %', 'Best Seller']);
    $rank = 1;
    foreach ($dishReport as $row) {
        fputcsv($out, [
            $rank++,
            $row['dish_name'],
            $row['price'],
            $row['sold'],
            $row['tickets'],
            $row['revenue'],
            number_format((float) $row['share'], 1),
            ($bestDish && (int) $row['id'] === (int) $bestDish['id']) ? 'Yes' : 'No',
        ]);
    }
    fclose($out);
    exit;
}

if (($_GET['export'] ?? '') === 'inventory') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="squid-inventory-report-' . $currentMonth . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Item', 'Category', 'Current Stock', 'Unit', 'Qty In (month)', 'Qty Out (month)', 'Total Expenses', 'Total Income', 'Net']);
    foreach ($inventoryReport as $ir) {
        fputcsv($out, [
            $ir['item_name'],
            $ir['category'],
            $ir['stock'],
            $ir['unit'],
            $ir['in_qty'],
            $ir['out_qty'],
            $ir['expense'],
            $ir['income'],
            (float) $ir['income'] - (float) $ir['expense'],
        ]);
    }
    fputcsv($out, []);
    fputcsv($out, ['TOTAL', '', '', '', '', '', $inventoryExpenseTotal, $inventoryIncomeTotal, $inventoryIncomeTotal - $inventoryExpenseTotal]);
    fclose($out);
    exit;
}

$monthParam = urlencode($currentMonth);
$typeLabel  = $typeFilter === 'STOCK_IN' ? 'stock-in' : ($typeFilter === 'STOCK_OUT' ? 'stock-out' : 'all movements');

$pageTitle    = 'Reports';
$pageSubtitle = 'Monthly stock movement and income report · ' . month_label($currentMonth);
$active       = 'reports';
$pageIcon     = 'fa-chart-column';
$topActions   = '
<form method="GET" class="filter-bar" style="margin:0">
    <input type="month" name="month" value="' . e($currentMonth) . '" class="input" onchange="this.form.submit()">
</form>
<a href="reports.php?month=' . $monthParam . '&type=' . urlencode($typeFilter) . '&export=csv" class="btn btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
<button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>';
require 'includes/header.php';
?>

<div class="print-header print-only">
    <div class="print-brand">
        <div class="print-brand-name">ISLE CATCH EATERY</div>
        <div class="print-brand-sub">Squid System</div>
    </div>
    <div class="print-report-title">Inventory, Expenses &amp; Income Report</div>
    <div class="print-report-meta">
        <span>Period: <strong><?= e(month_label($currentMonth)) ?></strong></span>
        <span>Generated: <strong><?= e(date('M j, Y g:i A')) ?></strong></span>
    </div>
</div>

<section class="card mb-4 report-hero no-print-card">
    <div class="card-pad" style="padding:18px 22px;display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap">
        <div>
            <div class="section-title" style="margin-bottom:6px"><i class="fa-solid fa-chart-column" style="color:var(--cyan)"></i> Monthly Report</div>
            <h2 style="font-size:24px;font-weight:800;color:#fff;letter-spacing:-.01em">Inventory, Expenses &amp; Income Report</h2>
            <p class="muted" style="margin-top:6px;font-size:12px">Summary for <?= e(month_label($currentMonth)) ?> — each inventory item, total expenses, total income, and dish sales.</p>
        </div>
        <div class="badge badge-cyan" style="font-size:11px;padding:8px 12px"><i class="fa-regular fa-calendar"></i> <?= e(month_label($currentMonth)) ?></div>
    </div>
</section>
<div class="grid grid-4 mb-4">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Expenses</span><span class="stat-icon rose"><i class="fa-solid fa-arrow-down-to-line"></i></span></div>
        <div class="stat-value text-rose"><?= peso($inventoryExpenseTotal) ?></div>
        <div class="stat-sub"><?= qty($sum['in_qty']) ?> units purchased (stock-in)</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Total Income</span><span class="stat-icon emerald"><i class="fa-solid fa-arrow-up-from-bracket"></i></span></div>
        <div class="stat-value text-emerald"><?= peso($inventoryIncomeTotal) ?></div>
        <div class="stat-sub"><?= qty($sum['out_qty']) ?> units sold/released</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Net (Income − Expenses)</span><span class="stat-icon <?= ($inventoryIncomeTotal - $inventoryExpenseTotal) >= 0 ? 'emerald' : 'rose' ?>"><i class="fa-solid fa-scale-balanced"></i></span></div>
        <div class="stat-value <?= ($inventoryIncomeTotal - $inventoryExpenseTotal) >= 0 ? 'text-emerald' : 'text-rose' ?>"><?= (($inventoryIncomeTotal - $inventoryExpenseTotal) < 0 ? '−' : '') . peso(abs($inventoryIncomeTotal - $inventoryExpenseTotal)) ?></div>
        <div class="stat-sub">For <?= e(month_label($currentMonth)) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Inventory Stock Value</span><span class="stat-icon violet"><i class="fa-solid fa-boxes-stacked"></i></span></div>
        <div class="stat-value"><?= peso($inventoryStockValue) ?></div>
        <div class="stat-sub"><?= count($inventoryReport) ?> inventory item<?= count($inventoryReport) === 1 ? '' : 's' ?> on hand</div>
    </div>
</div>

<section class="card mb-4" id="inventory-report">
    <div class="card-head">
        <div>
            <h2><i class="fa-solid fa-boxes-stacked"></i> Inventory Report</h2>
            <div class="sub">Each inventory item with total expenses and total income · <?= e(month_label($currentMonth)) ?></div>
        </div>
        <div class="spacer"></div>
        <a href="reports.php?month=<?= $monthParam ?>&export=inventory" class="btn btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    </div>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Inventory Item</th>
                    <th>Category</th>
                    <th class="right">Stock Now</th>
                    <th class="right">Qty In</th>
                    <th class="right">Qty Out</th>
                    <th class="right">Total Expenses</th>
                    <th class="right">Total Income</th>
                    <th class="right">Net</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($inventoryReport): foreach ($inventoryReport as $ir):
                $rowNet = (float) $ir['income'] - (float) $ir['expense'];
            ?>
                <tr>
                    <td class="strong"><?= e($ir['item_name']) ?></td>
                    <td><span class="badge badge-slate"><?= e($ir['category']) ?></span></td>
                    <td class="right nowrap"><?= qty($ir['stock']) ?> <span class="muted"><?= e($ir['unit']) ?></span></td>
                    <td class="right nowrap"><?= qty($ir['in_qty']) ?></td>
                    <td class="right nowrap"><?= qty($ir['out_qty']) ?></td>
                    <td class="right nowrap text-rose"><?= peso($ir['expense']) ?></td>
                    <td class="right nowrap text-emerald"><?= peso($ir['income']) ?></td>
                    <td class="right nowrap strong <?= $rowNet >= 0 ? 'text-emerald' : 'text-rose' ?>"><?= ($rowNet < 0 ? '−' : '') . peso(abs($rowNet)) ?></td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="8">
                    <div class="empty-state" style="padding:28px 12px">
                        <i class="fa-solid fa-boxes-stacked"></i>
                        <p>No inventory items yet.</p>
                    </div>
                </td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($inventoryReport): ?>
            <tfoot>
                <tr>
                    <th colspan="5" class="right">TOTAL</th>
                    <th class="right text-rose"><?= peso($inventoryExpenseTotal) ?></th>
                    <th class="right text-emerald"><?= peso($inventoryIncomeTotal) ?></th>
                    <th class="right <?= ($inventoryIncomeTotal - $inventoryExpenseTotal) >= 0 ? 'text-emerald' : 'text-rose' ?>"><?= (($inventoryIncomeTotal - $inventoryExpenseTotal) < 0 ? '−' : '') . peso(abs($inventoryIncomeTotal - $inventoryExpenseTotal)) ?></th>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</section>

<div class="grid grid-2 mb-4">
    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-crown"></i> Best Seller Spotlight</h2>
                <div class="sub">Highest sales for <?= e(month_label($currentMonth)) ?></div>
            </div>
        </div>
        <div class="card-pad" style="padding-top:14px;padding-bottom:10px">
            <?php if ($bestDish): ?>
                <div class="best-seller">
                    <div class="best-icon"><i class="fa-solid fa-trophy"></i></div>
                    <div class="best-info">
                        <div class="best-label">MOST SOLD DISH</div>
                        <div class="best-name"><?= e($bestDish['dish_name']) ?></div>
                        <div class="best-meta"><?= !empty($bestDish['description']) ? e($bestDish['description']) : 'Top pick of the month' ?></div>
                    </div>
                    <div class="best-stats">
                        <div><strong><?= qty($bestDish['sold']) ?>×</strong><span>sold</span></div>
                        <div><strong><?= peso($bestDish['revenue']) ?></strong><span>revenue</span></div>
                    </div>
                </div>
            <?php else: ?>
                <div class="empty-state" style="padding:22px 12px">
                    <i class="fa-solid fa-crown"></i>
                    <p>No dish has sold yet this month.</p>
                </div>
            <?php endif; ?>

            <?php if ($topDishes): ?>
                <div class="section-title" style="margin:16px 0 6px">Top dishes this month</div>
                <?php $rank = 1; foreach (array_slice($topDishes, 0, 5) as $d): ?>
                    <div class="flex justify-between items-center gap-3" style="padding:8px 0;border-bottom:1px solid rgba(56,189,248,.08)">
                        <div class="flex items-center gap-2" style="min-width:0">
                            <span class="badge <?= $rank === 1 ? 'badge-amber' : 'badge-slate' ?>">#<?= $rank ?></span>
                            <span style="font-size:12px;color:#fff;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($d['dish_name']) ?></span>
                        </div>
                        <span class="nowrap" style="font-size:11px">
                            <strong class="text-cyan"><?= qty($d['qty']) ?>x</strong>
                            <span class="muted">·</span>
                            <strong class="text-emerald"><?= peso($d['revenue']) ?></strong>
                        </span>
                    </div>
                <?php $rank++; endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-table-list"></i> Movement Breakdown</h2>
                <div class="sub">Items with movement activity for <?= e(month_label($currentMonth)) ?></div>
            </div>
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th class="right">In</th>
                        <th class="right">Out</th>
                        <th class="right">Net Value</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($breakdown): foreach ($breakdown as $b):
                    $itemNet = (float) $b['out_value'] - (float) $b['in_value'];
                ?>
                    <tr>
                        <td class="strong"><?= e($b['item_name']) ?></td>
                        <td class="right nowrap"><?= qty($b['in_qty']) ?></td>
                        <td class="right nowrap"><?= qty($b['out_qty']) ?></td>
                        <td class="right nowrap strong <?= $itemNet >= 0 ? 'text-emerald' : 'text-rose' ?>"><?= ($itemNet < 0 ? '−' : '') . peso(abs($itemNet)) ?></td>
                    </tr>
                <?php endforeach; else: ?>
                    <tr><td colspan="4">
                        <div class="empty-state" style="padding:28px 12px">
                            <i class="fa-solid fa-inbox"></i>
                            <p>No movements for this month.</p>
                        </div>
                    </td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<section class="card mb-4" id="dish-report">
    <div class="card-head">
        <div>
            <h2><i class="fa-solid fa-bowl-food"></i> Dish Sales Report</h2>
            <div class="sub">All menu dishes · <?= e(month_label($currentMonth)) ?> · <?= count($dishReport) ?> dish<?= count($dishReport) === 1 ? '' : 'es' ?></div>
        </div>
        <div class="spacer"></div>
        <a href="reports.php?month=<?= $monthParam ?>&export=dishes" class="btn btn-sm"><i class="fa-solid fa-file-csv"></i> Dish CSV</a>
        <details class="add-dish-panel">
            <summary class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Add New Dish</summary>
            <form method="POST" class="add-dish-form">
                <?= csrf_field() ?>
                <input type="hidden" name="month" value="<?= e($currentMonth) ?>">
                <div class="field">
                    <label for="new_dish_name">Dish name</label>
                    <input class="input" type="text" id="new_dish_name" name="dish_name" required placeholder="e.g. Spicy Squid Surprise">
                </div>
                <div class="field">
                    <label for="new_dish_description">Description <span class="muted">(optional)</span></label>
                    <input class="input" type="text" id="new_dish_description" name="description" placeholder="e.g. Calamari in spicy batter">
                </div>
                <div class="field">
                    <label for="new_dish_price">Selling price (₱)</label>
                    <input class="input" type="number" id="new_dish_price" name="price" min="0" step="0.01" value="0.00" required>
                </div>
                <button type="submit" class="btn btn-emerald btn-block"><i class="fa-solid fa-plus"></i> Add to Menu &amp; Report</button>
            </form>
        </details>
    </div>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th class="right">#</th>
                    <th>Dish</th>
                    <th class="right">Price</th>
                    <th class="right">Sold</th>
                    <th class="right">Orders</th>
                    <th class="right">Revenue</th>
                    <th>Share of Sales</th>
                    <th>Highlight</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($dishReport): $rank = 1; foreach ($dishReport as $d):
                $isBest = $bestDish && (int) $d['id'] === (int) $bestDish['id'];
            ?>
                <tr class="<?= $isBest ? 'row-best' : '' ?>">
                    <td class="right muted"><?= $rank ?></td>
                    <td>
                        <div class="strong"><?= e($d['dish_name']) ?></div>
                        <?php if (!empty($d['description'])): ?><div class="small muted"><?= e($d['description']) ?></div><?php endif; ?>
                    </td>
                    <td class="right nowrap"><?= peso($d['price']) ?></td>
                    <td class="right nowrap"><strong class="text-cyan"><?= qty($d['sold']) ?>×</strong></td>
                    <td class="right nowrap muted"><?= (int) $d['tickets'] ?></td>
                    <td class="right nowrap strong text-emerald"><?= peso($d['revenue']) ?></td>
                    <td>
                        <div class="flex items-center gap-2">
                            <div class="meter" style="flex:1"><span style="width:<?= min(100, max(0, (float) $d['share'])) ?>%"></span></div>
                            <span class="nowrap muted" style="font-size:10.5px"><?= number_format((float) $d['share'], 1) ?>%</span>
                        </div>
                    </td>
                    <td class="nowrap">
                        <?php if ($isBest): ?>
                            <span class="badge badge-amber"><i class="fa-solid fa-trophy"></i> Best Seller</span>
                        <?php elseif ((float) $d['sold'] > 0): ?>
                            <span class="badge badge-emerald"><i class="fa-solid fa-circle-check"></i> Selling</span>
                        <?php elseif ((int) $d['is_available'] === 1): ?>
                            <span class="badge badge-slate">No sales yet</span>
                        <?php else: ?>
                            <span class="badge badge-rose">Unavailable</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php $rank++; endforeach; else: ?>
                <tr><td colspan="8">
                    <div class="empty-state">
                        <i class="fa-solid fa-bowl-food"></i>
                        <p>No dishes yet.</p>
                        <p class="small">Use <strong>Add New Dish</strong> above — new dishes appear here right away.</p>
                    </div>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card">
    <div class="card-head">
        <div>
            <h2><i class="fa-solid fa-receipt"></i> Stock Movements</h2>
            <div class="sub">Showing <?= count($movements) ?> of <?= (int) $sum['movements'] ?> entries (<?= e($typeLabel) ?>)</div>
        </div>
        <div class="spacer"></div>
        <div class="filter-bar">
            <a href="reports.php?month=<?= $monthParam ?>" class="btn btn-sm <?= $typeFilter === '' ? 'btn-primary' : '' ?>">All</a>
            <a href="reports.php?month=<?= $monthParam ?>&type=STOCK_IN" class="btn btn-sm <?= $typeFilter === 'STOCK_IN' ? 'btn-primary' : '' ?>"><i class="fa-solid fa-arrow-down"></i> Stock-In</a>
            <a href="reports.php?month=<?= $monthParam ?>&type=STOCK_OUT" class="btn btn-sm <?= $typeFilter === 'STOCK_OUT' ? 'btn-primary' : '' ?>"><i class="fa-solid fa-arrow-up"></i> Stock-Out</a>
        </div>
    </div>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Item</th>
                    <th>Type</th>
                    <th class="right">Qty</th>
                    <th class="right">Unit Price</th>
                    <th class="right">Total</th>
                    <th>Note</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($movements): foreach ($movements as $m): ?>
                <tr>
                    <td class="nowrap muted"><?= e(date('M j, Y g:i A', strtotime($m['created_at']))) ?></td>
                    <td class="strong"><?= e($m['item_name']) ?></td>
                    <td><?= movement_badge($m['movement_type']) ?></td>
                    <td class="right nowrap"><?= qty($m['qty']) ?> <span class="muted"><?= e($m['unit'] ?? '') ?></span></td>
                    <td class="right nowrap"><?= peso($m['unit_price']) ?></td>
                    <td class="right nowrap strong <?= $m['movement_type'] === 'STOCK_OUT' ? 'text-emerald' : '' ?>"><?= peso($m['total_amount']) ?></td>
                    <td class="muted"><?= e($m['note'] ?? '—') ?></td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="7">
                    <div class="empty-state">
                        <i class="fa-solid fa-inbox"></i>
                        <p>No stock movements match this filter.</p>
                    </div>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require 'includes/footer.php'; ?>
