<?php
require_once 'db.php';
require_once 'includes/auth.php';

$categories = ['Fresh Catch', 'Kitchen Ingredients', 'Condiments', 'Beverages', 'Takeout & Packaging', 'Cooking Supplies'];

/* ---------------- POST actions ---------------- */
if (is_post()) {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_item' || $action === 'update_item') {
        $id          = (int) ($_POST['id'] ?? 0);
        $item_name   = trim($_POST['item_name'] ?? '');
        $category    = $_POST['category'] ?? '';
        $unit        = trim($_POST['unit'] ?? '');
        $unit_price  = max(0, (float) ($_POST['unit_price'] ?? 0));
        $reorder     = max(0, (float) ($_POST['reorder_level'] ?? 0));
        $stock       = max(0, (float) ($_POST['stock'] ?? 0));

        if ($item_name === '' || $unit === '') {
            flash('error', 'Item name and unit are required.');
        } elseif (!in_array($category, $categories, true)) {
            flash('error', 'Please choose a valid category.');
        } elseif ($action === 'add_item') {
            $stmt = $conn->prepare("
                INSERT INTO inventory (item_name, category, stock, unit, unit_price, reorder_level)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('ssdsdd', $item_name, $category, $stock, $unit, $unit_price, $reorder);
            if ($stmt->execute()) {
                $newId = (int) $conn->insert_id;
                if ($stock > 0) {
                    $movement = $conn->prepare("
                        INSERT INTO stock_movements (inventory_id, item_name, movement_type, qty, unit_price, total_amount, note)
                        VALUES (?, ?, 'STOCK_IN', ?, ?, ?, 'Opening stock')
                    ");
                    $total = $stock * $unit_price;
                    $movement->bind_param('isddd', $newId, $item_name, $stock, $unit_price, $total);
                    $movement->execute();
                    $movement->close();
                }
                activity_log($conn, 'ADDED', "Added '{$item_name}' ({$stock} {$unit} @ " . peso($unit_price) . ")");
                flash('success', "'{$item_name}' was added to inventory.");
            } else {
                flash('error', 'Could not save the item. Please try again.');
            }
            $stmt->close();
        } else {
            $stmt = $conn->prepare("
                UPDATE inventory
                SET item_name = ?, category = ?, unit = ?, unit_price = ?, reorder_level = ?
                WHERE id = ?
            ");
            $stmt->bind_param('sssddi', $item_name, $category, $unit, $unit_price, $reorder, $id);
            if ($stmt->execute()) {
                activity_log($conn, 'UPDATED', "Updated item '{$item_name}'");
                flash('success', "'{$item_name}' was updated.");
            } else {
                flash('error', 'Could not update the item.');
            }
            $stmt->close();
            redirect('inventory.php');
        }
        redirect('inventory.php');

    } elseif ($action === 'adjust_stock') {
        $id     = (int) ($_POST['id'] ?? 0);
        $change = (float) ($_POST['change'] ?? 0);
        $note   = trim($_POST['note'] ?? '');

        $stmt = $conn->prepare("SELECT item_name, stock FROM inventory WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $item = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$item) {
            flash('error', 'Item not found.');
        } elseif ($change == 0.0) {
            flash('error', 'Enter a non-zero quantity to adjust.');
        } else {
            $newStock = max(0, (float) $item['stock'] + $change);
            $upd = $conn->prepare("UPDATE inventory SET stock = ? WHERE id = ?");
            $upd->bind_param('di', $newStock, $id);
            $upd->execute();
            $upd->close();

            activity_log($conn, 'ADJUSTED', "Adjusted '{$item['item_name']}' by " . ($change > 0 ? '+' : '') . qty($change) . " (new total: " . qty($newStock) . ")" . ($note ? " — {$note}" : ''));
            flash('success', "'{$item['item_name']}' stock adjusted to " . qty($newStock) . '.');
        }
        redirect('inventory.php');

    } elseif ($action === 'delete_item') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $conn->prepare("
            SELECT i.item_name,
                   (SELECT COUNT(*) FROM menu_ingredients mi WHERE mi.inventory_id = i.id) AS used
            FROM inventory i WHERE i.id = ? LIMIT 1
        ");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $item = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$item) {
            flash('error', 'Item not found.');
        } else {
            $del = $conn->prepare("DELETE FROM inventory WHERE id = ?");
            $del->bind_param('i', $id);
            $del->execute();
            $del->close();

            $extra = (int) $item['used'] > 0 ? ' (also removed from ' . (int) $item['used'] . ' recipe link(s))' : '';
            activity_log($conn, 'DELETED', "Removed '{$item['item_name']}' from inventory{$extra}");
            flash('success', "'{$item['item_name']}' was removed from inventory.");
        }
        redirect('inventory.php');
    }

    redirect('inventory.php');
}

/* ---------------- Filters ---------------- */
$q          = trim($_GET['q'] ?? '');
$category   = $_GET['category'] ?? '';
$lowOnly    = ($_GET['filter'] ?? '') === 'low';

$where  = [];
$params = [];
$types  = '';

if ($q !== '') {
    $where[]  = 'item_name LIKE ?';
    $params[] = '%' . $q . '%';
    $types   .= 's';
}
if (in_array($category, $categories, true)) {
    $where[]  = 'category = ?';
    $params[] = $category;
    $types   .= 's';
} else {
    $category = '';
}
if ($lowOnly) {
    $where[] = 'stock <= reorder_level';
}

$sql = "SELECT * FROM inventory";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY CASE WHEN stock <= reorder_level THEN 0 ELSE 1 END, item_name ASC";

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stats = $conn->query("
    SELECT
        COUNT(*) AS items,
        COALESCE(SUM(stock * unit_price), 0) AS value,
        SUM(CASE WHEN stock <= reorder_level AND stock > 0 THEN 1 ELSE 0 END) AS low,
        SUM(CASE WHEN stock <= 0 THEN 1 ELSE 0 END) AS `out`
    FROM inventory
")->fetch_assoc();

/* ---------------- Edit target ---------------- */
$editItem = null;
if (isset($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM inventory WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $editId);
    $stmt->execute();
    $editItem = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$pageTitle    = 'Inventory';
$pageSubtitle = 'Manage all ingredients, packaging and fresh catch';
$active       = 'inventory';
$pageIcon     = 'fa-boxes-stacked';
$topActions   = '<a href="stock_in.php" class="btn btn-sm"><i class="fa-solid fa-arrow-down"></i> Stock-In</a>
                 <a href="stock_out.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-arrow-up"></i> Stock-Out</a>';
require 'includes/header.php';
?>

<div class="grid grid-4 mb-4">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Items Tracked</span><span class="stat-icon"><i class="fa-solid fa-boxes-stacked"></i></span></div>
        <div class="stat-value"><?= (int) $stats['items'] ?></div>
        <div class="stat-sub">Across all categories</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Stock Value</span><span class="stat-icon emerald"><i class="fa-solid fa-coins"></i></span></div>
        <div class="stat-value"><?= peso($stats['value']) ?></div>
        <div class="stat-sub">Stock on hand × unit price</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Low Stock</span><span class="stat-icon amber"><i class="fa-solid fa-triangle-exclamation"></i></span></div>
        <div class="stat-value <?= (int) $stats['low'] > 0 ? 'text-amber' : '' ?>"><?= (int) $stats['low'] ?></div>
        <div class="stat-sub">At or below reorder level</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Out of Stock</span><span class="stat-icon rose"><i class="fa-solid fa-ban"></i></span></div>
        <div class="stat-value <?= (int) $stats['out'] > 0 ? 'text-rose' : '' ?>"><?= (int) $stats['out'] ?></div>
        <div class="stat-sub">Needs restocking soon</div>
    </div>
</div>

<div class="grid grid-side-main">
    <!-- Left: add / edit -->
    <div class="grid" style="gap:18px">
        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid <?= $editItem ? 'fa-pen-to-square' : 'fa-plus' ?>"></i> <?= $editItem ? 'Edit Item' : 'Add New Item' ?></h2>
                    <div class="sub"><?= $editItem ? 'Update details for this inventory item' : 'Create a new inventory item' ?></div>
                </div>
            </div>
            <form method="POST" class="card-pad">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editItem ? 'update_item' : 'add_item' ?>">
                <?php if ($editItem): ?>
                    <input type="hidden" name="id" value="<?= (int) $editItem['id'] ?>">
                <?php endif; ?>

                <div class="field mb-3">
                    <label for="item_name">Item name</label>
                    <input class="input" type="text" id="item_name" name="item_name" required
                           value="<?= e($editItem['item_name'] ?? '') ?>" placeholder="e.g. Fresh Bigfin Reef Squid">
                </div>

                <div class="field mb-3">
                    <label for="category">Category</label>
                    <select class="select" id="category" name="category" required>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= e($c) ?>" <?= ($editItem['category'] ?? '') === $c ? 'selected' : '' ?>><?= e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid mb-3">
                    <div class="field">
                        <label for="unit">Unit</label>
                        <input class="input" type="text" id="unit" name="unit" required
                               value="<?= e($editItem['unit'] ?? '') ?>" placeholder="kg / pcs / sachet">
                    </div>
                    <div class="field">
                        <label for="unit_price">Unit price (₱)</label>
                        <input class="input" type="number" step="0.01" min="0" id="unit_price" name="unit_price"
                               value="<?= e($editItem['unit_price'] ?? '0.00') ?>" placeholder="0.00">
                    </div>
                    <div class="field">
                        <label for="reorder_level">Reorder level</label>
                        <input class="input" type="number" step="0.01" min="0" id="reorder_level" name="reorder_level"
                               value="<?= e($editItem['reorder_level'] ?? '5.00') ?>">
                    </div>
                    <?php if (!$editItem): ?>
                        <div class="field">
                            <label for="stock">Opening stock</label>
                            <input class="input" type="number" step="0.01" min="0" id="stock" name="stock" value="0">
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($editItem): ?>
                    <p class="hint small muted" style="margin-bottom:12px">
                        <i class="fa-solid fa-circle-info"></i>
                        Current stock: <strong><?= qty($editItem['stock']) ?> <?= e($editItem['unit']) ?></strong>.
                        Stock is changed via Stock-In, Stock-Out or the adjustment tool.
                    </p>
                <?php endif; ?>

                <div class="form-actions" style="margin-top:0">
                    <button type="submit" class="btn btn-primary btn-block">
                        <i class="fa-solid <?= $editItem ? 'fa-floppy-disk' : 'fa-plus' ?>"></i>
                        <?= $editItem ? 'Save Changes' : 'Add Item' ?>
                    </button>
                </div>
                <?php if ($editItem): ?>
                    <a href="inventory.php" class="btn btn-ghost btn-block" style="margin-top:9px">Cancel editing</a>
                <?php endif; ?>
            </form>
        </section>

        <?php if ($editItem): ?>
            <section class="card">
                <div class="card-head">
                    <div>
                        <h2><i class="fa-solid fa-sliders"></i> Adjust Stock</h2>
                        <div class="sub">For corrections &amp; stock counts</div>
                    </div>
                </div>
                <form method="POST" class="card-pad">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="adjust_stock">
                    <input type="hidden" name="id" value="<?= (int) $editItem['id'] ?>">
                    <div class="field mb-3">
                        <label for="change">Change (use − for decrease)</label>
                        <input class="input" type="number" step="0.01" id="change" name="change" required
                               placeholder="e.g. 5 or -2">
                        <span class="hint">New stock cannot go below zero.</span>
                    </div>
                    <div class="field mb-3">
                        <label for="note">Reason (optional)</label>
                        <input class="input" type="text" id="note" name="note" placeholder="e.g. Spoilage write-off">
                    </div>
                    <button type="submit" class="btn btn-block"><i class="fa-solid fa-wrench"></i> Apply Adjustment</button>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <!-- Right: table -->
    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-list-check"></i> Inventory Items</h2>
                <div class="sub"><?= count($items) ?> item<?= count($items) === 1 ? '' : 's' ?> shown</div>
            </div>
            <div class="spacer"></div>
            <form method="GET" class="filter-bar">
                <div class="search-field">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input class="input" type="text" name="q" value="<?= e($q) ?>" placeholder="Search items…">
                </div>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= e($c) ?>" <?= $category === $c ? 'selected' : '' ?>><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="btn btn-sm" style="cursor:pointer;gap:7px">
                    <input type="checkbox" name="filter" value="low" <?= $lowOnly ? 'checked' : '' ?> onchange="this.form.submit()" style="accent-color:#22d3ee">
                    Low only
                </label>
                <button type="submit" class="btn btn-sm"><i class="fa-solid fa-filter"></i></button>
            </form>
        </div>

        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Category</th>
                        <th>Stock</th>
                        <th class="right">Unit Price</th>
                        <th class="right">Value</th>
                        <th class="right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($items): ?>
                    <?php foreach ($items as $item):
                        $stock = (float) $item['stock'];
                        $reorder = (float) $item['reorder_level'];
                        $isOut = $stock <= 0;
                        $isLow = !$isOut && $stock <= $reorder;
                        $ratio = $reorder > 0 ? min(100, ($stock / max($reorder, 0.01)) * 100) : ($stock > 0 ? 100 : 0);
                    ?>
                        <tr>
                            <td>
                                <div class="strong"><?= e($item['item_name']) ?></div>
                                <?php if ($isOut): ?>
                                    <span class="badge badge-rose" style="margin-top:4px">Out of stock</span>
                                <?php elseif ($isLow): ?>
                                    <span class="badge badge-amber" style="margin-top:4px">Low stock</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-slate"><?= e($item['category']) ?></span></td>
                            <td style="min-width:130px">
                                <div class="flex justify-between items-center gap-2" style="margin-bottom:5px">
                                    <span class="strong"><?= qty($stock) ?> <span class="muted" style="font-weight:400"><?= e($item['unit']) ?></span></span>
                                </div>
                                <div class="meter <?= $isOut || $isLow ? 'low' : '' ?>"><span style="width:<?= max(2, $ratio) ?>%"></span></div>
                            </td>
                            <td class="right nowrap"><?= peso($item['unit_price']) ?></td>
                            <td class="right nowrap strong"><?= peso($stock * (float) $item['unit_price']) ?></td>
                            <td class="right nowrap">
                                <div class="flex gap-2" style="justify-content:flex-end">
                                    <a href="inventory.php?edit=<?= (int) $item['id'] ?>" class="btn btn-sm btn-icon" title="Edit item">
                                        <i class="fa-solid fa-pen"></i>
                                    </a>
                                    <form method="POST" data-confirm="Delete '<?= e($item['item_name']) ?>'? This also removes its stock history and recipe links." style="margin:0">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_item">
                                        <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-icon btn-danger" title="Delete item">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6">
                        <div class="empty-state">
                            <i class="fa-solid fa-box-open"></i>
                            <p>No items match your filters.</p>
                            <p class="small">Try clearing the search or add a new inventory item.</p>
                        </div>
                    </td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php require 'includes/footer.php'; ?>
