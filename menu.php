<?php
require_once 'db.php';
require_once 'includes/auth.php';

/* ---------------- Actions ---------------- */
if (is_post()) {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_dish' || $action === 'update_dish') {
        $id          = (int) ($_POST['id'] ?? 0);
        $dish_name   = trim($_POST['dish_name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $price       = max(0, (float) ($_POST['price'] ?? 0));

        if ($dish_name === '') {
            flash('error', 'Please enter a dish name.');
        } elseif ($action === 'add_dish') {
            $stmt = $conn->prepare("INSERT INTO menu_items (dish_name, description, price, is_available) VALUES (?, ?, ?, 1)");
            $stmt->bind_param('ssd', $dish_name, $description, $price);
            if ($stmt->execute()) {
                activity_log($conn, 'MENU', "Added dish '{$dish_name}' (" . peso($price) . ")");
                flash('success', "'{$dish_name}' was added to the menu.");
            } else {
                flash('error', 'Could not add the dish.');
            }
            $stmt->close();
        } else {
            $is_available = isset($_POST['is_available']) ? 1 : 0;
            $stmt = $conn->prepare("UPDATE menu_items SET dish_name = ?, description = ?, price = ?, is_available = ? WHERE id = ?");
            $stmt->bind_param('ssdii', $dish_name, $description, $price, $is_available, $id);
            if ($stmt->execute()) {
                activity_log($conn, 'MENU', "Updated dish '{$dish_name}'");
                flash('success', "'{$dish_name}' was updated.");
            } else {
                flash('error', 'Could not update the dish.');
            }
            $stmt->close();
        }
        redirect('menu.php');

    } elseif ($action === 'toggle_dish') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $conn->prepare("UPDATE menu_items SET is_available = 1 - is_available WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        flash('success', 'Dish availability updated.');
        redirect('menu.php');

    } elseif ($action === 'add_recipe') {
        $menu_id      = (int) ($_POST['menu_id'] ?? 0);
        $inventory_id = (int) ($_POST['inventory_id'] ?? 0);
        $qty_needed   = (float) ($_POST['qty_needed'] ?? 0);

        if ($menu_id <= 0 || $inventory_id <= 0 || $qty_needed <= 0) {
            flash('error', 'Choose a dish, an ingredient, and a quantity greater than zero.');
            redirect('menu.php');
        }

        $check = $conn->prepare("SELECT id FROM menu_ingredients WHERE menu_id = ? AND inventory_id = ? LIMIT 1");
        $check->bind_param('ii', $menu_id, $inventory_id);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();

        if ($existing) {
            $upd = $conn->prepare("UPDATE menu_ingredients SET qty_needed = ? WHERE id = ?");
            $upd->bind_param('di', $qty_needed, $existing['id']);
            $upd->execute();
            $upd->close();
            flash('success', 'Recipe ingredient updated. It will now be deducted automatically when this dish is served.');
        } else {
            $ins = $conn->prepare("INSERT INTO menu_ingredients (menu_id, inventory_id, qty_needed) VALUES (?, ?, ?)");
            $ins->bind_param('iid', $menu_id, $inventory_id, $qty_needed);
            if ($ins->execute()) {
                flash('success', 'Ingredient linked. It will be deducted automatically when this dish is served.');
            } else {
                flash('error', 'Could not link that ingredient.');
            }
            $ins->close();
        }
        redirect('menu.php');

    } elseif ($action === 'remove_recipe') {
        $recipe_id = (int) ($_POST['recipe_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM menu_ingredients WHERE id = ?");
        $stmt->bind_param('i', $recipe_id);
        $stmt->execute();
        $stmt->close();
        flash('success', 'Ingredient removed from the recipe.');
        redirect('menu.php');

    } elseif ($action === 'delete_dish') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $conn->prepare("SELECT dish_name FROM menu_items WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $dish = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($dish) {
            $del = $conn->prepare("DELETE FROM menu_items WHERE id = ?");
            $del->bind_param('i', $id);
            $del->execute();
            $del->close();
            activity_log($conn, 'MENU', "Deleted dish '{$dish['dish_name']}'");
            flash('success', "'{$dish['dish_name']}' was removed from the menu.");
        }
        redirect('menu.php');

    } elseif ($action === 'serve_order') {
        $menu_id    = (int) ($_POST['menu_id'] ?? 0);
        $qty_served = max(1, (int) ($_POST['qty_served'] ?? 1));
        $note       = trim($_POST['note'] ?? '');

        $conn->begin_transaction();
        try {
            $dStmt = $conn->prepare("SELECT * FROM menu_items WHERE id = ? FOR UPDATE");
            $dStmt->bind_param('i', $menu_id);
            $dStmt->execute();
            $dish = $dStmt->get_result()->fetch_assoc();
            $dStmt->close();

            if (!$dish) {
                throw new RuntimeException('That dish no longer exists.');
            }
            if ((int) $dish['is_available'] !== 1) {
                throw new RuntimeException("'{$dish['dish_name']}' is currently marked unavailable.");
            }

            $iStmt = $conn->prepare("
                SELECT mi.inventory_id, mi.qty_needed, i.item_name, i.stock, i.unit
                FROM menu_ingredients mi
                JOIN inventory i ON i.id = mi.inventory_id
                WHERE mi.menu_id = ?
                FOR UPDATE
            ");
            $iStmt->bind_param('i', $menu_id);
            $iStmt->execute();
            $ingredients = $iStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $iStmt->close();

            if (!$ingredients) {
                throw new RuntimeException("Cannot serve '{$dish['dish_name']}': no ingredients are linked yet.");
            }

            $shortages = [];
            foreach ($ingredients as $ing) {
                $required = (float) $ing['qty_needed'] * $qty_served;
                if ((float) $ing['stock'] + 0.00001 < $required) {
                    $shortages[] = "{$ing['item_name']} (need " . qty($required) . " {$ing['unit']}, " . qty($ing['stock']) . " left)";
                }
            }
            if ($shortages) {
                throw new RuntimeException('Insufficient stock: ' . implode(', ', $shortages));
            }

            $deduct = $conn->prepare("UPDATE inventory SET stock = stock - ? WHERE id = ?");
            foreach ($ingredients as $ing) {
                $amount = (float) $ing['qty_needed'] * $qty_served;
                $invId  = (int) $ing['inventory_id'];
                $deduct->bind_param('di', $amount, $invId);
                $deduct->execute();
            }
            $deduct->close();

            $total = (float) $dish['price'] * $qty_served;
            $who   = $currentUser['username'];
            $ord = $conn->prepare("INSERT INTO order_logs (dish_name, qty_served, total_amount, served_by, note) VALUES (?, ?, ?, ?, ?)");
            $ord->bind_param('sidss', $dish['dish_name'], $qty_served, $total, $who, $note);
            $ord->execute();
            $ord->close();

            $orderId = (int) $conn->insert_id;
            $conn->commit();

            activity_log($conn, 'ORDER', "Served {$qty_served}x '{$dish['dish_name']}' (" . peso($total) . ") & auto-deducted ingredients");
            flash('success', "Served {$qty_served}× {$dish['dish_name']}! Ingredients were deducted automatically.");
            redirect('menu.php?receipt=' . $orderId);
        } catch (Throwable $ex) {
            $conn->rollback();
            flash('error', $ex->getMessage() ?: 'Could not serve that order.');
        }
        redirect('menu.php');
    }

    redirect('menu.php');
}

/* ---------------- Data ---------------- */
$dishes = $conn->query("SELECT * FROM menu_items ORDER BY dish_name ASC")->fetch_all(MYSQLI_ASSOC);
$inventoryList = $conn->query("SELECT id, item_name, stock, unit FROM inventory ORDER BY item_name ASC")->fetch_all(MYSQLI_ASSOC);

$recipesRaw = $conn->query("
    SELECT mi.id AS recipe_id, mi.menu_id, mi.qty_needed, i.item_name, i.unit, i.stock
    FROM menu_ingredients mi
    JOIN inventory i ON mi.inventory_id = i.id
    ORDER BY i.item_name
")->fetch_all(MYSQLI_ASSOC);

$recipesByDish = [];
foreach ($recipesRaw as $r) {
    $recipesByDish[(int) $r['menu_id']][] = $r;
}

$recentOrders = $conn->query("
    SELECT * FROM order_logs ORDER BY served_at DESC, id DESC LIMIT 10
")->fetch_all(MYSQLI_ASSOC);

$today = $conn->query("
    SELECT COUNT(*) AS tickets, COALESCE(SUM(total_amount), 0) AS revenue, COALESCE(SUM(qty_served), 0) AS dishes
    FROM order_logs WHERE DATE(served_at) = CURDATE()
")->fetch_assoc();

$editDish = null;
if (isset($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM menu_items WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $editId);
    $stmt->execute();
    $editDish = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$receipt = null;
if (isset($_GET['receipt'])) {
    $rid = (int) $_GET['receipt'];
    $rstmt = $conn->prepare("SELECT * FROM order_logs WHERE id = ? LIMIT 1");
    $rstmt->bind_param('i', $rid);
    $rstmt->execute();
    $receipt = $rstmt->get_result()->fetch_assoc();
    $rstmt->close();
}

$availableCount = 0;
foreach ($dishes as $d) {
    if ((int) $d['is_available'] === 1) $availableCount++;
}

$pageTitle    = 'Menu & Orders';
$pageSubtitle = 'Serve dishes and auto-deduct recipe ingredients from inventory';
$active       = 'menu';
$pageIcon     = 'fa-utensils';
$topActions   = '<a href="reports.php" class="btn btn-sm"><i class="fa-solid fa-chart-column"></i> View sales report</a>';
require 'includes/header.php';
?>

<?php if ($receipt): ?>
<section class="card receipt-card mb-4" id="receipt">
    <div class="card-head">
        <div>
            <h2><i class="fa-solid fa-receipt"></i> Order Receipt</h2>
            <div class="sub">Receipt #<?= (int) $receipt['id'] ?> · <?= e(date('M j, Y g:i A', strtotime($receipt['served_at']))) ?></div>
        </div>
        <div class="spacer"></div>
        <button type="button" class="btn btn-primary btn-sm" onclick="document.body.classList.add('print-receipt');window.print();setTimeout(()=>document.body.classList.remove('print-receipt'),300)"><i class="fa-solid fa-print"></i> Print Receipt</button>
        <a href="menu.php" class="btn btn-sm">Close</a>
    </div>
    <div class="card-pad">
        <div class="receipt-paper">
            <div class="receipt-brand">
                <div class="receipt-logo"><i class="fa-solid fa-fish-fins"></i></div>
                <div>
                    <div class="receipt-title">ISLE CATCH EATERY</div>
                    <div class="receipt-sub">Squid System · Order Receipt</div>
                </div>
            </div>
            <div class="receipt-meta">
                <div><span>Receipt No.</span><strong>#<?= str_pad((string) (int) $receipt['id'], 5, '0', STR_PAD_LEFT) ?></strong></div>
                <div><span>Date / Time</span><strong><?= e(date('M j, Y g:i A', strtotime($receipt['served_at']))) ?></strong></div>
                <div><span>Served by</span><strong><?= e($receipt['served_by'] ?? '—') ?></strong></div>
                <?php if (!empty($receipt['note'])): ?>
                    <div><span>Note / Table</span><strong><?= e($receipt['note']) ?></strong></div>
                <?php endif; ?>
            </div>
            <div class="receipt-divider"></div>
            <div class="receipt-line receipt-line-head">
                <span>Item</span><span>Qty</span><span class="right">Amount</span>
            </div>
            <div class="receipt-line">
                <span class="strong"><?= e($receipt['dish_name']) ?></span>
                <span><?= (int) $receipt['qty_served'] ?></span>
                <span class="right strong"><?= peso($receipt['total_amount']) ?></span>
            </div>
            <div class="receipt-divider"></div>
            <div class="receipt-total">
                <span>TOTAL</span>
                <span><?= peso($receipt['total_amount']) ?></span>
            </div>
            <p class="receipt-foot">Thank you for dining at Isle Catch Eatery!<br><span class="muted">Ingredients were automatically deducted from inventory.</span></p>
        </div>
    </div>
</section>
<?php endif; ?>

<div class="grid grid-4 mb-4">
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Menu Dishes</span><span class="stat-icon"><i class="fa-solid fa-bowl-food"></i></span></div>
        <div class="stat-value"><?= count($dishes) ?></div>
        <div class="stat-sub">Total dishes on the menu</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Available Now</span><span class="stat-icon emerald"><i class="fa-solid fa-circle-check"></i></span></div>
        <div class="stat-value text-emerald"><?= $availableCount ?></div>
        <div class="stat-sub">Marked as available</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Orders Today</span><span class="stat-icon violet"><i class="fa-solid fa-receipt"></i></span></div>
        <div class="stat-value"><?= (int) $today['tickets'] ?></div>
        <div class="stat-sub"><?= qty($today['dishes']) ?> dish<?= (float) $today['dishes'] == 1 ? '' : 'es' ?> served</div>
    </div>
    <div class="stat-card">
        <div class="stat-top"><span class="stat-label">Today's Revenue</span><span class="stat-icon amber"><i class="fa-solid fa-peso-sign"></i></span></div>
        <div class="stat-value text-amber"><?= peso($today['revenue']) ?></div>
        <div class="stat-sub">From menu orders today</div>
    </div>
</div>

<div class="grid grid-side-main">
    <!-- Left: dish form + recipe linker -->
    <div class="grid" style="gap:18px">
        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid <?= $editDish ? 'fa-pen-to-square' : 'fa-bowl-food' ?>"></i> <?= $editDish ? 'Edit Dish' : 'Create Dish' ?></h2>
                    <div class="sub"><?= $editDish ? 'Update this menu item' : 'Add a new dish to the menu' ?></div>
                </div>
            </div>
            <form method="POST" class="card-pad">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editDish ? 'update_dish' : 'add_dish' ?>">
                <?php if ($editDish): ?><input type="hidden" name="id" value="<?= (int) $editDish['id'] ?>"><?php endif; ?>

                <div class="field mb-3">
                    <label for="dish_name">Dish name</label>
                    <input class="input" type="text" id="dish_name" name="dish_name" required
                           value="<?= e($editDish['dish_name'] ?? '') ?>" placeholder="e.g. Adobong Pusit Solo">
                </div>
                <div class="field mb-3">
                    <label for="description">Short description</label>
                    <input class="input" type="text" id="description" name="description"
                           value="<?= e($editDish['description'] ?? '') ?>" placeholder="e.g. Squid in soy-vinegar sauce with rice">
                </div>
                <div class="field mb-3">
                    <label for="price">Selling price (₱)</label>
                    <input class="input" type="number" step="0.01" min="0" id="price" name="price" required
                           value="<?= e($editDish['price'] ?? '') ?>" placeholder="120.00">
                </div>

                <?php if ($editDish): ?>
                    <label class="flex items-center gap-2" style="font-size:12px;color:var(--text-soft);margin-bottom:14px;cursor:pointer">
                        <input type="checkbox" name="is_available" value="1" <?= (int) $editDish['is_available'] === 1 ? 'checked' : '' ?> style="accent-color:#22d3ee;width:15px;height:15px">
                        Available for ordering
                    </label>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary btn-block">
                    <i class="fa-solid <?= $editDish ? 'fa-floppy-disk' : 'fa-plus' ?>"></i>
                    <?= $editDish ? 'Save Changes' : 'Add Dish' ?>
                </button>
                <?php if ($editDish): ?>
                    <a href="menu.php" class="btn btn-ghost btn-block" style="margin-top:9px">Cancel editing</a>
                <?php endif; ?>
            </form>
        </section>

        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-link"></i> Link Ingredients</h2>
                    <div class="sub">Set what is deducted per 1 serving</div>
                </div>
            </div>
            <?php if (!$dishes || !$inventoryList): ?>
                <div class="empty-state" style="padding:26px 14px">
                    <i class="fa-solid fa-link-slash"></i>
                    <p>Add at least one dish and one inventory item first.</p>
                </div>
            <?php else: ?>
            <form method="POST" class="card-pad">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_recipe">
                <div class="field mb-3">
                    <label for="menu_id">Menu dish</label>
                    <select class="select" id="menu_id" name="menu_id" required>
                        <?php foreach ($dishes as $d): ?>
                            <option value="<?= (int) $d['id'] ?>" <?= ($editDish && (int) $editDish['id'] === (int) $d['id']) ? 'selected' : '' ?>>
                                <?= e($d['dish_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field mb-3">
                    <label for="inventory_id">Inventory ingredient</label>
                    <select class="select" id="inventory_id" name="inventory_id" required>
                        <?php foreach ($inventoryList as $inv): ?>
                            <option value="<?= (int) $inv['id'] ?>">
                                <?= e($inv['item_name']) ?> (<?= qty($inv['stock']) ?> <?= e($inv['unit']) ?> left)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field mb-3">
                    <label for="qty_needed">Qty deducted per 1 serving</label>
                    <input class="input" type="number" id="qty_needed" name="qty_needed" min="0.01" step="0.01" value="1" required>
                    <span class="hint">This amount will be deducted from inventory every time the dish is served (uses the ingredient's unit).</span>
                </div>
                <button type="submit" class="btn btn-block"><i class="fa-solid fa-link"></i> Attach Ingredient</button>
            </form>
            <?php endif; ?>
        </section>
    </div>

    <!-- Right: dish cards + recent orders -->
    <div class="grid" style="gap:18px">
        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-bell-concierge"></i> Serve Orders</h2>
                    <div class="sub">Each served dish deducts its recipe ingredients automatically</div>
                </div>
            </div>
            <div class="card-pad">
                <?php if (!$dishes): ?>
                    <div class="empty-state">
                        <i class="fa-solid fa-bowl-food"></i>
                        <p>No dishes yet.</p>
                        <p class="small">Create your first dish on the left to get started.</p>
                    </div>
                <?php else: ?>
                    <div class="menu-grid">
                        <?php foreach ($dishes as $dish):
                            $ings = $recipesByDish[(int) $dish['id']] ?? [];
                            $maxServings = null;
                            foreach ($ings as $ing) {
                                $needed = (float) $ing['qty_needed'];
                                $possible = $needed > 0 ? (int) floor(((float) $ing['stock'] + 0.00001) / $needed) : 0;
                                $maxServings = $maxServings === null ? $possible : min($maxServings, $possible);
                            }
                            $canServe = (int) $dish['is_available'] === 1 && !empty($ings) && (int) $maxServings > 0;
                        ?>
                        <div class="dish-card">
                            <div class="dish-head">
                                <div class="dish-title-row">
                                    <div>
                                        <div class="dish-title"><?= e($dish['dish_name']) ?></div>
                                        <?php if (!empty($dish['description'])): ?>
                                            <div class="dish-desc"><?= e($dish['description']) ?></div>
                                        <?php endif; ?>
                                        <div class="dish-price"><?= peso($dish['price']) ?></div>
                                    </div>
                                    <div class="flex gap-2" style="align-items:center">
                                        <a href="menu.php?edit=<?= (int) $dish['id'] ?>" class="btn btn-sm btn-icon" title="Edit dish">
                                            <i class="fa-solid fa-pen"></i>
                                        </a>
                                        <form method="POST" data-confirm="Delete '<?= e($dish['dish_name']) ?>'? Its recipe links will also be removed." style="margin:0">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_dish">
                                            <input type="hidden" name="id" value="<?= (int) $dish['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-icon btn-danger" title="Delete dish">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                                <div class="flex gap-2 mt-2" style="flex-wrap:wrap">
                                    <?php if ((int) $dish['is_available'] === 1): ?>
                                        <span class="badge badge-emerald"><i class="fa-solid fa-circle-check"></i> Available</span>
                                    <?php else: ?>
                                        <span class="badge badge-rose"><i class="fa-solid fa-circle-xmark"></i> Unavailable</span>
                                    <?php endif; ?>
                                    <?php if (!empty($ings)): ?>
                                        <span class="badge badge-slate">~<?= (int) $maxServings ?> serving<?= (int) $maxServings === 1 ? '' : 's' ?> left</span>
                                    <?php else: ?>
                                        <span class="badge badge-amber">No recipe linked</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="dish-body">
                                <span class="text-muted small" style="text-transform:uppercase;letter-spacing:.1em;font-weight:700">Auto-deducted per serving</span>
                                <?php if (!empty($ings)): ?>
                                    <ul class="recipe-list">
                                        <?php foreach ($ings as $ing): ?>
                                            <li class="recipe-item">
                                                <span>−<?= qty($ing['qty_needed']) ?> <?= e($ing['unit']) ?> <strong style="color:#fff"><?= e($ing['item_name']) ?></strong> <span class="muted">(<?= qty($ing['stock']) ?> left)</span></span>
                                                <form method="POST" style="margin:0">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="remove_recipe">
                                                    <input type="hidden" name="recipe_id" value="<?= (int) $ing['recipe_id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-icon btn-ghost" style="width:22px;height:22px;padding:0" title="Unlink">&times;</button>
                                                </form>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <p class="small" style="color:var(--amber);margin-top:7px"><i class="fa-solid fa-triangle-exclamation"></i> Link ingredients before serving so stock is deducted automatically.</p>
                                <?php endif; ?>
                            </div>

                            <div class="dish-foot">
                                <form method="POST" style="display:flex;flex-direction:column;gap:8px;width:100%;margin:0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="serve_order">
                                    <input type="hidden" name="menu_id" value="<?= (int) $dish['id'] ?>">
                                    <input class="input" type="text" name="note" placeholder="Note / table no. (optional)" style="padding:7px 10px;font-size:11px">
                                    <div class="flex gap-2" style="align-items:center">
                                        <input class="qty-input" type="number" name="qty_served" min="1" max="<?= max(1, (int) $maxServings) ?>" value="1" title="Quantity served">
                                        <button type="submit" class="btn btn-emerald" style="flex:1" <?= $canServe ? '' : 'disabled style="flex:1;opacity:.5;cursor:not-allowed"' ?>>
                                            <i class="fa-solid fa-check"></i> Serve
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-receipt"></i> Recent Orders</h2>
                    <div class="sub">Latest 10 served orders</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="data">
                    <thead>
                        <tr>
                            <th>Dish</th>
                            <th class="right">Qty</th>
                            <th class="right">Total</th>
                            <th>Served by</th>
                            <th>Time</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($recentOrders): foreach ($recentOrders as $o): ?>
                        <tr>
                            <td>
                                <div class="strong"><?= e($o['dish_name']) ?></div>
                                <?php if (!empty($o['note'])): ?><div class="small muted"><?= e($o['note']) ?></div><?php endif; ?>
                            </td>
                            <td class="right nowrap"><span class="text-cyan strong"><?= (int) $o['qty_served'] ?>×</span></td>
                            <td class="right nowrap strong text-emerald"><?= peso($o['total_amount']) ?></td>
                            <td class="nowrap"><?= e($o['served_by'] ?? '—') ?></td>
                            <td class="nowrap muted"><?= e(date('M j, g:i A', strtotime($o['served_at']))) ?></td>
                            <td class="right"><a class="btn btn-sm" href="menu.php?receipt=<?= (int) $o['id'] ?>#receipt"><i class="fa-solid fa-receipt"></i> Receipt</a></td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr><td colspan="6">
                            <div class="empty-state" style="padding:28px 12px">
                                <i class="fa-solid fa-utensils"></i>
                                <p>No orders served yet.</p>
                            </div>
                        </td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>

<?php require 'includes/footer.php'; ?>
