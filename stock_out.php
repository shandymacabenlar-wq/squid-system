<?php
require_once 'db.php';
require_once 'includes/auth.php';

$inventory = $conn->query("SELECT id, item_name, stock, unit, unit_price FROM inventory ORDER BY item_name ASC")->fetch_all(MYSQLI_ASSOC);

if (is_post()) {
    verify_csrf();

    $inventory_id = (int) ($_POST['inventory_id'] ?? 0);
    $qty          = (float) ($_POST['qty'] ?? 0);
    $unit_price   = max(0, (float) ($_POST['unit_price'] ?? 0));
    $note         = trim($_POST['note'] ?? '');
    $date         = $_POST['movement_date'] ?? date('Y-m-d');

    $dt = DateTime::createFromFormat('Y-m-d', $date);
    $validDate = $dt && $dt->format('Y-m-d') === $date && $date <= date('Y-m-d');

    if ($inventory_id <= 0 || $qty <= 0) {
        flash('error', 'Select an item and enter a quantity greater than zero.');
        redirect('stock_out.php');
    }
    if (!$validDate) {
        flash('error', 'Please choose a valid date (not in the future).');
        redirect('stock_out.php');
    }

    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT item_name, stock, unit FROM inventory WHERE id = ? FOR UPDATE");
        $lock->bind_param('i', $inventory_id);
        $lock->execute();
        $item = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$item) {
            throw new RuntimeException('That inventory item no longer exists.');
        }
        if ((float) $item['stock'] + 0.00001 < $qty) {
            throw new RuntimeException("Not enough stock for {$item['item_name']}. Only " . qty($item['stock']) . " {$item['unit']} available.");
        }

        $createdAt = $date . ' ' . date('H:i:s');
        $total     = $qty * $unit_price;

        $upd = $conn->prepare("UPDATE inventory SET stock = stock - ? WHERE id = ?");
        $upd->bind_param('di', $qty, $inventory_id);
        $upd->execute();
        $upd->close();

        $ins = $conn->prepare("
            INSERT INTO stock_movements (inventory_id, item_name, movement_type, qty, unit_price, total_amount, note, created_at)
            VALUES (?, ?, 'STOCK_OUT', ?, ?, ?, ?, ?)
        ");
        $ins->bind_param('isdddss', $inventory_id, $item['item_name'], $qty, $unit_price, $total, $note, $createdAt);
        $ins->execute();
        $ins->close();

        $conn->commit();

        activity_log($conn, 'STOCK_OUT', "Stock Out: " . qty($qty) . " {$item['unit']} of '{$item['item_name']}' (" . peso($total) . ")");
        flash('success', "Stocked out " . qty($qty) . " {$item['unit']} of {$item['item_name']}.");
    } catch (Throwable $ex) {
        $conn->rollback();
        flash('error', $ex->getMessage() ?: 'Could not record the stock-out.');
    }
    redirect('stock_out.php');
}

$monthTotal = (float) ($conn->query("
    SELECT COALESCE(SUM(total_amount), 0) AS t
    FROM stock_movements
    WHERE movement_type = 'STOCK_OUT' AND DATE_FORMAT(created_at, '%Y-%m') = '" . date('Y-m') . "'
")->fetch_assoc()['t'] ?? 0);

$recent = $conn->query("
    SELECT sm.*, i.unit
    FROM stock_movements sm
    LEFT JOIN inventory i ON i.id = sm.inventory_id
    WHERE sm.movement_type = 'STOCK_OUT'
    ORDER BY sm.created_at DESC, sm.id DESC
    LIMIT 10
")->fetch_all(MYSQLI_ASSOC);

$pageTitle    = 'Stock-Out';
$pageSubtitle = 'Dispatch or sell stock and record the income';
$active       = 'stock_out';
$pageIcon     = 'fa-arrow-up-from-bracket';
$topActions   = '<a href="stock_in.php" class="btn btn-sm"><i class="fa-solid fa-arrow-down"></i> Go to Stock-In</a>';
require 'includes/header.php';
?>

<div class="grid grid-side-main">
    <section class="card">
        <div class="card-head">
            <div>
                <h2><i class="fa-solid fa-arrow-up-from-bracket"></i> Record Stock-Out</h2>
                <div class="sub">Deducts quantity from inventory and logs the sale</div>
            </div>
        </div>

        <?php if (!$inventory): ?>
            <div class="empty-state">
                <i class="fa-solid fa-box-open"></i>
                <p>No inventory items yet.</p>
                <p class="small"><a href="inventory.php">Add an inventory item first</a> before recording stock-out.</p>
            </div>
        <?php else: ?>
        <form method="POST" class="card-pad" data-calc-total>
            <?= csrf_field() ?>

            <div class="field mb-3">
                <label for="inventory_id">Inventory item</label>
                <select class="select" id="inventory_id" name="inventory_id" required
                        data-price-from-select="#unit_price" data-max-from-select="#qty">
                    <?php foreach ($inventory as $item): ?>
                        <option value="<?= (int) $item['id'] ?>" data-price="<?= e($item['unit_price']) ?>" data-stock="<?= e($item['stock']) ?>">
                            <?= e($item['item_name']) ?> — <?= qty($item['stock']) ?> <?= e($item['unit']) ?> available
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-grid mb-3">
                <div class="field">
                    <label for="qty">Quantity out</label>
                    <input class="input" type="number" step="0.01" min="0.01" id="qty" name="qty" required placeholder="0" data-qty>
                </div>
                <div class="field">
                    <label for="unit_price">Unit price (₱)</label>
                    <input class="input" type="number" step="0.01" min="0" id="unit_price" name="unit_price" required data-price>
                </div>
                <div class="field">
                    <label for="movement_date">Date</label>
                    <input class="input" type="date" id="movement_date" name="movement_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                </div>
                <div class="field">
                    <label>Total income</label>
                    <div class="input" style="display:flex;align-items:center;font-weight:800;color:var(--emerald)" data-total-out>₱0.00</div>
                </div>
            </div>

            <div class="field mb-3">
                <label for="note">Note / customer (optional)</label>
                <input class="input" type="text" id="note" name="note" placeholder="e.g. Walk-in customer">
            </div>

            <button type="submit" class="btn btn-emerald btn-block" style="padding:12px">
                <i class="fa-solid fa-arrow-up-from-bracket"></i> Record Stock-Out
            </button>
        </form>
        <?php endif; ?>
    </section>

    <div class="grid" style="gap:18px">
        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Sales This Month</span>
                <span class="stat-icon emerald"><i class="fa-solid fa-sack-dollar"></i></span>
            </div>
            <div class="stat-value text-emerald"><?= peso($monthTotal) ?></div>
            <div class="stat-sub"><i class="fa-regular fa-calendar"></i> <?= e(date('F Y')) ?></div>
        </div>

        <section class="card">
            <div class="card-head">
                <div>
                    <h2><i class="fa-solid fa-clock-rotate-left"></i> Recent Stock-Out</h2>
                    <div class="sub">Latest 10 entries</div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="data">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th class="right">Qty</th>
                            <th class="right">Total</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($recent): foreach ($recent as $r): ?>
                        <tr>
                            <td>
                                <div class="strong"><?= e($r['item_name']) ?></div>
                                <?php if ($r['note']): ?><div class="small muted"><?= e($r['note']) ?></div><?php endif; ?>
                            </td>
                            <td class="right nowrap"><?= qty($r['qty']) ?> <span class="muted"><?= e($r['unit'] ?? '') ?></span></td>
                            <td class="right strong nowrap text-emerald"><?= peso($r['total_amount']) ?></td>
                            <td class="nowrap muted"><?= e(date('M j, g:i A', strtotime($r['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr><td colspan="4">
                            <div class="empty-state" style="padding:28px 12px">
                                <i class="fa-solid fa-inbox"></i>
                                <p>No stock-out records yet.</p>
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
