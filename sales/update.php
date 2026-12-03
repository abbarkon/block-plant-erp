<?php
// Saves changes to an invoice that was already recorded.
// Stock, the customer balance, the accounts, commission and logistics cost are all adjusted so the books stay correct.
session_start();
require_once "../config/database.php";
require_once __DIR__ . "/../config/helpers.php";
require_login();
require_permission('sales', 'edit');
ensure_logistics_cost_columns();
ensure_gate_schema();
ensure_manufacturing_costing_schema();
ensure_finished_stock_transaction_schema();
ensure_production_curing_schema();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$saleId = (int) ($_POST['id'] ?? 0);
$back = 'create.php?edit=' . $saleId;
$customerId = !empty($_POST['customer_id']) ? (int) $_POST['customer_id'] : null;
$saleDate = (string) ($_POST['sale_date'] ?? date('Y-m-d'));
$vehiclePlate = trim($_POST['vehicle_plate'] ?? '');
$driverName = trim($_POST['driver_name'] ?? '');
$driverPhone = trim($_POST['driver_phone'] ?? '');
$paymentReference = trim($_POST['payment_reference'] ?? '');
$discount = max(0, (float) ($_POST['discount'] ?? 0));
$loadingCost = max(0, (float) ($_POST['loading_cost'] ?? 0));
$unloadingCost = max(0, (float) ($_POST['unloading_cost'] ?? 0));
$logisticsCost = $loadingCost + $unloadingCost;

$items = [];
if (isset($_POST['item_block_type_id']) && is_array($_POST['item_block_type_id'])) {
    $qtyArr = is_array($_POST['item_quantity'] ?? null) ? $_POST['item_quantity'] : [];
    $priceArr = is_array($_POST['item_unit_price'] ?? null) ? $_POST['item_unit_price'] : [];
    foreach ($_POST['item_block_type_id'] as $i => $blockId) {
        $blockId = (int) $blockId;
        $qty = (int) ($qtyArr[$i] ?? 0);
        $price = (float) ($priceArr[$i] ?? 0);
        if ($blockId <= 0 && $qty <= 0 && $price <= 0) {
            continue;
        }
        $items[] = ['block_type_id' => $blockId, 'quantity' => $qty, 'unit_price' => $price];
    }
}
$subtotal = 0.0;
foreach ($items as $item) {
    $subtotal += $item['quantity'] * $item['unit_price'];
}
$subtotal = round($subtotal, 2);
$newTotal = round(max(0, $subtotal + $logisticsCost - $discount), 2);

try {
    if ($saleId <= 0) {
        throw new Exception('Invoice not found.');
    }
    if (!is_valid_date_string($saleDate) || $saleDate > date('Y-m-d')) {
        throw new Exception('Enter a valid invoice date (not in the future).');
    }
    if ($vehiclePlate === '') {
        throw new Exception('A vehicle plate number is required.');
    }
    if (!$items) {
        throw new Exception('Add at least one product line to the invoice.');
    }
    foreach ($items as $item) {
        if ($item['block_type_id'] <= 0 || $item['quantity'] <= 0 || $item['unit_price'] < 0) {
            throw new Exception('Every line needs a product, a quantity of at least 1, and a valid price.');
        }
    }

    $pdo->beginTransaction();

    $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
    $saleStmt->execute([$saleId]);
    $sale = $saleStmt->fetch();
    if (!$sale) {
        throw new Exception('Invoice not found.');
    }
    $invoiceNo = $sale['invoice_no'];
    $oldTotal = (float) $sale['total_amount'];
    $oldCogs = (float) $sale['cogs_amount'];
    $paid = (float) $sale['paid_amount'];

    // Once the vehicle has been loaded or has left, the invoice is locked.
    $gateStmt = $pdo->prepare("SELECT * FROM gate_clearances WHERE sale_id = ? AND status <> 'CANCELLED' ORDER BY id DESC LIMIT 1");
    $gateStmt->execute([$saleId]);
    $gate = $gateStmt->fetch() ?: null;
    if ($gate && !in_array($gate['status'], ['WAITING_LOADING', 'REJECTED'], true)) {
        throw new Exception('This invoice cannot be edited because its gate clearance is already ' . strtolower(str_replace('_', ' ', $gate['status'])) . '. Cancel the gate clearance first if the goods have not left.');
    }
    if ($newTotal + 0.005 < $paid) {
        throw new Exception('The new total (' . money($newTotal) . ') is lower than the ' . money($paid) . ' already paid on this invoice. Refund or correct the payment first.');
    }

    // ---- Stock: compare old and new quantities per block ----
    $oldStmt = $pdo->prepare("SELECT block_type_id, SUM(quantity) AS q FROM sale_items WHERE sale_id = ? GROUP BY block_type_id");
    $oldStmt->execute([$saleId]);
    $oldQty = [];
    foreach ($oldStmt->fetchAll() as $r) {
        $oldQty[(int) $r['block_type_id']] = (int) $r['q'];
    }
    $newQty = [];
    foreach ($items as $item) {
        $newQty[$item['block_type_id']] = ($newQty[$item['block_type_id']] ?? 0) + $item['quantity'];
    }
    $blockIds = array_unique(array_merge(array_keys($oldQty), array_keys($newQty)));

    $ensureStock = $pdo->prepare("INSERT IGNORE INTO finished_stock(block_type_id, quantity, average_unit_cost) VALUES(?,0,0)");
    $stockStmt = $pdo->prepare("SELECT fs.quantity, fs.average_unit_cost,
            COALESCE((SELECT SUM(p.good_quantity) FROM production p
                WHERE p.block_type_id = fs.block_type_id
                  AND COALESCE(p.ready_date, p.production_date) > CURDATE()), 0)
            + COALESCE((SELECT SUM(h.quantity) FROM curing_holds h
                WHERE h.block_type_id = fs.block_type_id
                  AND h.ready_date > CURDATE()), 0) AS curing
        FROM finished_stock fs WHERE fs.block_type_id = ? FOR UPDATE");
    $updateStock = $pdo->prepare("UPDATE finished_stock SET quantity = quantity - ? WHERE block_type_id = ?");

    $cogsDelta = 0.0;
    foreach ($blockIds as $blockId) {
        $old = $oldQty[$blockId] ?? 0;
        $new = $newQty[$blockId] ?? 0;
        $delta = $new - $old;                              // more blocks leaving stock when positive
        $ensureStock->execute([$blockId]);
        $stockStmt->execute([$blockId]);
        $fs = $stockStmt->fetch();
        if ($delta > 0) {
            $ready = max(0, (int) $fs['quantity'] - (int) $fs['curing']);
            if ($ready < $delta) {
                throw new Exception('Only ' . number_format($ready) . ' more finished block(s) are ready to sell for one of the products. Curing stock cannot be invoiced until its ready date.');
            }
        }
        if ($delta !== 0) {
            $updateStock->execute([$delta, $blockId]);
            log_finished_stock_transaction($blockId, -$delta, 'sale_edit', $invoiceNo, 'Sales invoice edited', $saleDate);
            $cogsDelta += $delta * (float) $fs['average_unit_cost'];
        }
    }
    $newCogs = round(max(0, $oldCogs + $cogsDelta), 2);

    // ---- Invoice record and lines ----
    $balance = round($newTotal - $paid, 2);
    if ($balance < 0.005) {
        $balance = 0.0;
    }
    $status = $balance == 0.0 ? 'paid' : ($paid > 0 ? 'partial' : 'credit');
    $pdo->prepare("UPDATE sales SET customer_id = ?, sale_date = ?, subtotal = ?, discount = ?, total_amount = ?, balance = ?, payment_status = ?,
            loading_cost = ?, unloading_cost = ?, vehicle_plate = ?, driver_name = ?, driver_phone = ?, payment_reference = ?, cogs_amount = ? WHERE id = ?")
        ->execute([$customerId, $saleDate, $subtotal, $discount, $newTotal, $balance, $status, $loadingCost, $unloadingCost, $vehiclePlate,
                   $driverName ?: null, $driverPhone ?: null, $paymentReference ?: null, $newCogs, $saleId]);

    $pdo->prepare("DELETE FROM sale_items WHERE sale_id = ?")->execute([$saleId]);
    $itemStmt = $pdo->prepare("INSERT INTO sale_items(sale_id, block_type_id, quantity, unit_price, total_price) VALUES(?,?,?,?,?)");
    foreach ($items as $item) {
        $itemStmt->execute([$saleId, $item['block_type_id'], $item['quantity'], $item['unit_price'], round($item['quantity'] * $item['unit_price'], 2)]);
    }
    $pdo->prepare("UPDATE payments SET customer_id = ? WHERE sale_id = ?")->execute([$customerId, $saleId]);

    // ---- Accounts: post only the difference ----
    $stamp = date('ymdHis') . random_int(10, 99);
    $dTotal = round($newTotal - $oldTotal, 2);
    if ($dTotal != 0.0) {
        $abs = abs($dTotal);
        post_accounting_journal('SALE-' . $invoiceNo . '-E' . $stamp, date('Y-m-d'), 'Sales invoice edited (revenue adjustment)', $invoiceNo, [
            ['1120', $dTotal > 0 ? $abs : 0, $dTotal < 0 ? $abs : 0, 'Customer receivable adjustment'],
            ['4100', $dTotal < 0 ? $abs : 0, $dTotal > 0 ? $abs : 0, 'Sales revenue adjustment'],
        ], $_SESSION['user_id']);
    }
    $dCogs = round($newCogs - $oldCogs, 2);
    if ($dCogs != 0.0) {
        $abs = abs($dCogs);
        post_accounting_journal('COGS-' . $invoiceNo . '-E' . $stamp, date('Y-m-d'), 'Sales invoice edited (cost of goods sold adjustment)', $invoiceNo, [
            ['5000', $dCogs > 0 ? $abs : 0, $dCogs < 0 ? $abs : 0, 'Cost of goods sold adjustment'],
            ['1150', $dCogs < 0 ? $abs : 0, $dCogs > 0 ? $abs : 0, 'Finished goods inventory adjustment'],
        ], $_SESSION['user_id']);
    }

    // ---- Loading and unloading cost ----
    $expStmt = $pdo->prepare("SELECT id, voucher_no FROM expenses WHERE reference_no = ? AND category = 'Loading and Unloading' ORDER BY id LIMIT 1");
    $expStmt->execute([$invoiceNo]);
    $exp = $expStmt->fetch();
    $method = $sale['payment_method'] ?: 'cash';
    if ($exp && $logisticsCost > 0) {
        $pdo->prepare("UPDATE expenses SET amount = ?, expense_date = ? WHERE id = ?")->execute([$logisticsCost, $saleDate, $exp['id']]);
        $pdo->prepare("UPDATE cashbook SET amount = ?, transaction_date = ? WHERE reference_no = ? AND transaction_type = 'expense'")->execute([$logisticsCost, $saleDate, $exp['voucher_no']]);
    } elseif ($exp && $logisticsCost <= 0) {
        $pdo->prepare("DELETE FROM cashbook WHERE reference_no = ? AND transaction_type = 'expense'")->execute([$exp['voucher_no']]);
        $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$exp['id']]);
    } elseif (!$exp && $logisticsCost > 0) {
        $expenseNo = 'EXP-' . date('YmdHis') . '-' . random_int(100, 999);
        $pdo->prepare("INSERT INTO expenses(voucher_no, expense_date, category, description, amount, payment_method, reference_no, created_by) VALUES(?,?,?,?,?,?,?,?)")
            ->execute([$expenseNo, $saleDate, 'Loading and Unloading', "Logistics cost for sale {$invoiceNo}", $logisticsCost, $method, $invoiceNo, $_SESSION['user_id']]);
        $pdo->prepare("INSERT INTO cashbook(transaction_date, transaction_type, reference_no, description, amount, payment_method, created_by) VALUES(?,'expense',?,?,?,?,?)")
            ->execute([$saleDate, $expenseNo, "Logistics cost for sale {$invoiceNo}", $logisticsCost, $method, $_SESSION['user_id']]);
    }

    // ---- Commission follows the new total ----
    try {
        $pdo->prepare("UPDATE sales_commissions SET commission_amount = ROUND(? * commission_percentage / 100, 2) WHERE sale_id = ?")->execute([$newTotal, $saleId]);
    } catch (PDOException $e) {
    }

    // ---- Gate clearance ----
    $gateNote = '';
    if ($gate) {
        $pdo->prepare("UPDATE gate_clearances SET customer_id = ?, vehicle_plate = ?, driver_name = ?, driver_phone = ?, payment_amount = ?, balance = ? WHERE id = ?")
            ->execute([$customerId, $vehiclePlate, $driverName ?: null, $driverPhone ?: null, $paid, $balance, $gate['id']]);
        if ($balance > 0) {
            $gateNote = ' A balance is now due, so do not release the vehicle until it is paid.';
        }
    } elseif ($balance <= 0) {
        $created = create_gate_clearance_for_sale($saleId, $_SESSION['user_id']);
        if ($created) {
            $gateNote = ' Gate clearance ' . $created['clearance_number'] . ' was created.';
        }
    }

    $pdo->commit();
    log_activity('update', 'sales', $saleId, "Invoice {$invoiceNo} edited: total " . money($oldTotal) . ' to ' . money($newTotal));
    set_flash('success', "Invoice {$invoiceNo} was updated. New total: " . currency_symbol() . money($newTotal) . ', balance due: ' . currency_symbol() . money($balance) . '.' . $gateNote);
    header('Location: view.php?id=' . $saleId);
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    set_flash('error', $e->getMessage());
    header('Location: ' . $back);
    exit;
}
