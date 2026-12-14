<?php
/**
 * Legacy action endpoint.
 *
 * The old version of this file wrote to columns that no longer exist
 * (quantity, min_threshold, location) and was vulnerable to SQL injection.
 * All inventory actions now live in inventory.php, and stock movements in
 * stock_in.php / stock_out.php. This shim keeps any old bookmarked form
 * working by sending the user to the new pages.
 */

require_once 'db.php';
require_once 'includes/auth.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

$target = match ($action) {
    'log_catch'      => 'stock_in.php',
    'adjust_stock'   => 'inventory.php',
    'delete_gear'    => 'inventory.php',
    default          => 'inventory.php',
};

flash('info', 'That screen has moved. Use Inventory and Stock-In / Stock-Out to manage items.');
redirect($target);
