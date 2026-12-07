<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../includes/functions.php";

$page_title = "Import Stock Details";
$page_icon  = "bi-file-earmark-spreadsheet";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function normalize_csv_header(string $h): string {
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
    $h = strtolower(trim($h));
    return preg_replace('/[^a-z0-9]+/', '_', $h);
}

function normalize_sql_date(?string $raw): ?string {
    $val = trim((string)$raw);
    if ($val === '' || strtolower($val) === 'n/a' || $val === '-') {
        return null;
    }
    $ts = strtotime($val);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d', $ts);
}

function parse_optional_float(?string $raw): ?float {
    $val = trim((string)$raw);
    if ($val === '') {
        return null;
    }
    $cleaned = preg_replace('/[^0-9.\-]/', '', $val);
    if ($cleaned === '' || !is_numeric($cleaned)) {
        return null;
    }
    return (float)$cleaned;
}

/* Extract Category ENUM values directly from items_master table schema */
$categoryEnumValues = [];
$enumQuery = $conn->query("SHOW COLUMNS FROM items_master LIKE 'category'");
if ($enumQuery && $enumRow = $enumQuery->fetch_assoc()) {
    preg_match("/^enum\((.*)\)$/", $enumRow['Type'], $matches);
    if (isset($matches[1])) {
        foreach (explode(',', $matches[1]) as $value) {
            $categoryEnumValues[] = trim($value, "'");
        }
    }
}

/* Load Active Items, Active Models, and Vendors */
$itemsList = [];
$itemMapById = [];
$itemRes = $conn->query("SELECT id, item_name, category, stock_type FROM items_master WHERE status='Active' ORDER BY item_name ASC");
if ($itemRes) {
    while ($r = $itemRes->fetch_assoc()) {
        $itemsList[] = $r;
        $itemMapById[(int)$r['id']] = $r;
    }
}

$modelsList = [];
$modelMapByIdAndItem = [];
$modelMapByNameAndItem = [];
$modelRes = $conn->query("SELECT id, model_name, item_id FROM item_models WHERE status='Active' ORDER BY model_name ASC");
if ($modelRes) {
    while ($r = $modelRes->fetch_assoc()) {
        $modelsList[] = $r;
        $mid = (int)$r['id'];
        $iid = (int)($r['item_id'] ?? 0);
        $modelMapByIdAndItem[$mid] = $iid;
        $modelMapByNameAndItem[$iid][strtolower(trim($r['model_name']))] = $mid;
    }
}

$vendorsList = [];
$vendorMapByName = [];
$vendorRes = $conn->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC");
if ($vendorRes) {
    while ($r = $vendorRes->fetch_assoc()) {
        $vendorsList[] = $r;
        $vendorMapByName[strtolower(trim($r['vendor_name']))] = (int)$r['id'];
    }
}

/* Downloadable sample CSV template */
if (isset($_GET['download_template']) && $_GET['download_template'] === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock_details_import_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'serial_number',
        'quantity',
        'model',
        'bill_no',
        'bill_date',
        'po_number',
        'vendor',
        'amount',
        'warranty_upto',
        'procurement_year'
    ]);
    fputcsv($out, [
        'SN-1001',
        '1',
        '',
        'INV-2026-01',
        '2026-03-15',
        'PO/CEC/2026/10',
        'Alpha Systems',
        '600.00',
        '2027-03-14',
        '2026'
    ]);
    fputcsv($out, [
        'SN-1002',
        '1',
        '',
        'INV-2026-01',
        '2026-03-15',
        'PO/CEC/2026/10',
        'Alpha Systems',
        '0.00',
        '2027-03-14',
        '2026'
    ]);
    fclose($out);
    exit;
}

$errors = [];
$warnings = [];
$previewRows = [];
$importedRecordsCount = 0;
$importedUnitsCount = 0;
$isDryRun = isset($_POST['dry_run']) && $_POST['dry_run'] === '1';

$gstRate = in_array((string)($_POST['gst_rate'] ?? '0'), ['0', '5', '12', '18', '28'], true)
    ? (float)($_POST['gst_rate'] ?? '0')
    : 0.0;
$gstMode = (($_POST['gst_mode'] ?? 'exclusive') === 'inclusive') ? 'inclusive' : 'exclusive';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $postedToken)) {
        $errors[] = "Invalid security token. Please refresh and try again.";
    }

    $selectedCategory = trim($_POST['category'] ?? '');
    $itemId           = (int)($_POST['item_master_id'] ?? 0);
    $defaultModelId   = !empty($_POST['model_id']) ? (int)$_POST['model_id'] : null;

    $defaultBillNo   = trim($_POST['default_bill_no'] ?? '');
    $defaultBillDate = trim($_POST['default_bill_date'] ?? '');
    $defaultPoNo     = trim($_POST['default_po_number'] ?? '');
    $defaultVendorId = !empty($_POST['default_vendor_id']) ? (int)$_POST['default_vendor_id'] : null;
    $defaultAmount   = parse_optional_float($_POST['default_amount'] ?? '');
    $defaultWarranty = trim($_POST['default_warranty_upto'] ?? '');
    $defaultProcYear = trim($_POST['default_procurement_year'] ?? date('Y'));

    if ($selectedCategory === '') {
        $errors[] = "Please select a Category.";
    }

    if ($itemId <= 0 || !isset($itemMapById[$itemId])) {
        $errors[] = "Please select a valid active Item Name.";
    }

    $stockType = 'non_serial';
    $modelCountForItem = 0;
    if (empty($errors)) {
        $itemInfo = $itemMapById[$itemId];
        if ($selectedCategory !== '' && strcasecmp((string)$itemInfo['category'], $selectedCategory) !== 0) {
            $errors[] = "Selected Item does not belong to Category '{$selectedCategory}'.";
        }
        $stockType = (($itemInfo['stock_type'] ?? 'non_serial') === 'serial') ? 'serial' : 'non_serial';

        $stmtCheckModel = $conn->prepare("SELECT COUNT(*) FROM item_models WHERE item_id = ? AND status='Active'");
        $stmtCheckModel->bind_param("i", $itemId);
        $stmtCheckModel->execute();
        $stmtCheckModel->bind_result($modelCountForItem);
        $stmtCheckModel->fetch();
        $stmtCheckModel->close();

        if ($defaultModelId !== null) {
            $linkedItem = $modelMapByIdAndItem[$defaultModelId] ?? 0;
            if ($linkedItem !== $itemId) {
                $errors[] = "Selected default Model does not belong to the chosen Item.";
            }
        } elseif ($modelCountForItem > 0) {
            // Allowed if each CSV row supplies a valid model; checked per row below
        }
    }

    if (!empty($defaultBillDate) && $defaultBillDate > date('Y-m-d')) {
        $errors[] = "Default bill date cannot be a future date.";
    }

    if ($defaultProcYear !== '' && !preg_match('/^\d{4}$/', $defaultProcYear)) {
        $errors[] = "Default procurement year must be a valid 4-digit year (e.g., 2026).";
    }

    if ($defaultAmount !== null && $defaultAmount < 0) {
        $errors[] = "Default amount cannot be negative.";
    }

    if (empty($_FILES['csv_file']['tmp_name']) || ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = "Please choose a valid CSV file exported from Excel.";
    } else {
        $origName = strtolower($_FILES['csv_file']['name'] ?? '');
        if (!str_ends_with($origName, '.csv')) {
            $errors[] = "Please save your Excel sheet as .csv (UTF-8) before uploading.";
        }
    }

    if (empty($errors)) {
        $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
        if (!$handle) {
            $errors[] = "Unable to open uploaded CSV file.";
        } else {
            $rawHeaders = fgetcsv($handle);
            if (!$rawHeaders || !is_array($rawHeaders)) {
                $errors[] = "CSV file appears to be empty or unreadable.";
            } else {
                $colIndex = [];
                foreach ($rawHeaders as $idx => $h) {
                    $norm = normalize_csv_header((string)$h);
                    if ($norm !== '') {
                        $colIndex[$norm] = $idx;
                    }
                }

                $getCell = function(array $row, array $aliases) use ($colIndex): string {
                    foreach ($aliases as $alias) {
                        $key = normalize_csv_header($alias);
                        if (isset($colIndex[$key]) && isset($row[$colIndex[$key]])) {
                            return trim((string)$row[$colIndex[$key]]);
                        }
                    }
                    return '';
                };

                $existingSerialsForItem = [];
                $stmtEx = $conn->prepare("
                    SELECT UPPER(TRIM(serial_number)) AS s
                    FROM stock_details
                    WHERE stock_item_id = ? AND serial_number IS NOT NULL AND serial_number != ''
                ");
                $stmtEx->bind_param("i", $itemId);
                $stmtEx->execute();
                $resEx = $stmtEx->get_result();
                while ($er = $resEx->fetch_assoc()) {
                    $existingSerialsForItem[$er['s']] = true;
                }
                $stmtEx->close();

                $seenSerialsInBatch = [];
                $parsedRows = [];
                $lineNum = 1;

                while (($row = fgetcsv($handle)) !== false) {
                    $lineNum++;
                    $nonEmpty = array_filter($row, fn($v) => trim((string)$v) !== '');
                    if (empty($nonEmpty)) {
                        continue;
                    }

                    $serialRaw = strtoupper($getCell($row, ['serial_number', 'serial_no', 'serial', 'sn']));
                    $qtyRaw    = trim($getCell($row, ['quantity', 'qty', 'count']));
                    $modelStr  = trim($getCell($row, ['model', 'model_name', 'variant']));
                    $billNo    = $getCell($row, ['bill_no', 'billno', 'bill', 'invoice_no', 'invoice']);
                    $billDate  = $getCell($row, ['bill_date', 'billdate', 'invoice_date', 'date']);
                    $poNo      = $getCell($row, ['po_number', 'ponumber', 'po', 'po_no']);
                    $vendorStr = $getCell($row, ['vendor', 'vendor_name', 'supplier']);
                    $amtRaw    = $getCell($row, ['amount', 'unit_cost', 'cost', 'price', 'total_amount']);
                    $warrRaw   = $getCell($row, ['warranty_upto', 'warranty', 'warranty_date']);
                    $procYear  = $getCell($row, ['procurement_year', 'proc_year', 'year']);

                    $finalBillNo   = $billNo !== '' ? $billNo : ($defaultBillNo !== '' ? $defaultBillNo : null);
                    $finalBillDate = normalize_sql_date($billDate !== '' ? $billDate : $defaultBillDate);
                    $finalPoNo     = $poNo !== '' ? $poNo : ($defaultPoNo !== '' ? $defaultPoNo : null);
                    $finalWarranty = normalize_sql_date($warrRaw !== '' ? $warrRaw : $defaultWarranty);
                    $finalProcYear = $procYear !== '' ? $procYear : ($defaultProcYear !== '' ? $defaultProcYear : null);

                    $rowModelId = $defaultModelId;
                    if ($modelStr !== '') {
                        $mKey = strtolower($modelStr);
                        if (isset($modelMapByNameAndItem[$itemId][$mKey])) {
                            $rowModelId = $modelMapByNameAndItem[$itemId][$mKey];
                        } else {
                            $warnings[] = "Row {$lineNum}: Model '{$modelStr}' not found under selected item; using form default.";
                        }
                    }

                    $rowErrors = [];
                    if ($modelCountForItem > 0 && empty($rowModelId)) {
                        $rowErrors[] = "Model is required for this item.";
                    }

                    if ($finalBillDate !== null && $finalBillDate > date('Y-m-d')) {
                        $rowErrors[] = "Bill date cannot be a future date.";
                    }

                    if ($finalProcYear !== null && !preg_match('/^\d{4}$/', $finalProcYear)) {
                        $rowErrors[] = "Procurement year '{$finalProcYear}' must be a valid 4-digit year.";
                    }

                    $qty = 0;
                    $serialForDb = null;

                    if ($stockType === 'serial') {
                        if ($serialRaw === '') {
                            $rowErrors[] = "Serial number is required for serialized item.";
                        } elseif (isset($existingSerialsForItem[$serialRaw])) {
                            $rowErrors[] = "Serial number '{$serialRaw}' already exists for this item.";
                        } elseif (isset($seenSerialsInBatch[$serialRaw])) {
                            $rowErrors[] = "Duplicate serial number '{$serialRaw}' in CSV file.";
                        }

                        if ($qtyRaw !== '' && is_numeric($qtyRaw) && (int)$qtyRaw !== 1) {
                            $warnings[] = "Row {$lineNum}: Serialized rows are stored with quantity = 1 per serial (found '{$qtyRaw}').";
                        }
                        $qty = 1;
                        $serialForDb = $serialRaw !== '' ? $serialRaw : null;
                    } else {
                        if ($serialRaw !== '') {
                            $rowErrors[] = "Serial numbers are not allowed for non-serialized bulk items.";
                        }
                        if ($qtyRaw === '') {
                            $rowErrors[] = "Quantity is required for non-serialized bulk item.";
                        } elseif (!ctype_digit($qtyRaw) || (int)$qtyRaw <= 0) {
                            $rowErrors[] = "Quantity must be a positive whole number.";
                        } else {
                            $qty = (int)$qtyRaw;
                        }
                        $serialForDb = null;
                    }

                    $parsedAmt = parse_optional_float($amtRaw);
                    $baseAmount = ($parsedAmt !== null) ? $parsedAmt : $defaultAmount;
                    if ($baseAmount !== null && $baseAmount < 0) {
                        $rowErrors[] = "Amount cannot be negative.";
                    }

                    $finalAmount = null;
                    if ($baseAmount !== null) {
                        // Preserve 0.00 explicitly for shared combo rows; apply GST if exclusive > 0
                        if ($baseAmount === 0.0) {
                            $finalAmount = 0.0;
                        } elseif ($gstRate > 0 && $gstMode === 'exclusive') {
                            $finalAmount = round($baseAmount * (1 + ($gstRate / 100)), 2);
                        } else {
                            $finalAmount = round($baseAmount, 2);
                        }
                    }

                    $finalVendorId = $defaultVendorId;
                    $vendorKey = strtolower(trim($vendorStr));
                    if ($vendorKey !== '') {
                        if (isset($vendorMapByName[$vendorKey])) {
                            $finalVendorId = $vendorMapByName[$vendorKey];
                        } else {
                            $warnings[] = "Row {$lineNum}: Vendor '{$vendorStr}' not found in vendors table.";
                        }
                    }

                    if (!empty($rowErrors)) {
                        foreach ($rowErrors as $re) {
                            $errors[] = "Row {$lineNum}: {$re}";
                        }
                        $previewRows[] = [
                            'line'       => $lineNum,
                            'tracking'   => ($stockType === 'serial') ? ($serialForDb ?: '—') : 'Bulk',
                            'qty'        => $qty > 0 ? $qty : '—',
                            'bill_no'    => $finalBillNo ?? '—',
                            'po_number'  => $finalPoNo ?? '—',
                            'amount'     => $finalAmount,
                            'status'     => 'Invalid',
                            'note'       => implode('; ', $rowErrors),
                        ];
                        continue;
                    }

                    if ($serialForDb !== null) {
                        $seenSerialsInBatch[$serialForDb] = true;
                    }

                    $parsedRows[] = [
                        'stock_item_id'    => $itemId,
                        'model_id'         => $rowModelId,
                        'quantity'         => $qty,
                        'serial_number'    => $serialForDb,
                        'bill_no'          => $finalBillNo,
                        'bill_date'        => $finalBillDate,
                        'po_number'        => $finalPoNo,
                        'vendor_id'        => $finalVendorId,
                        'amount'           => $finalAmount,
                        'warranty_upto'    => $finalWarranty,
                        'procurement_year' => $finalProcYear,
                    ];

                    $previewRows[] = [
                        'line'       => $lineNum,
                        'tracking'   => ($stockType === 'serial') ? $serialForDb : 'Non-Serialized (Bulk)',
                        'qty'        => $qty,
                        'bill_no'    => $finalBillNo ?? '—',
                        'po_number'  => $finalPoNo ?? '—',
                        'amount'     => $finalAmount,
                        'status'     => $isDryRun ? 'Dry Run OK' : 'Valid',
                        'note'       => ($finalAmount === 0.0) ? '0.00 (combo/shared eligible)' : 'Ready',
                    ];
                }
                fclose($handle);

                if (empty($parsedRows) && empty($errors)) {
                    $errors[] = "No valid stock rows found in the CSV file.";
                }

                if (!$isDryRun && empty($errors) && !empty($parsedRows)) {
                    $conn->begin_transaction();
                    try {
                        $stmtIns = $conn->prepare("
                            INSERT INTO stock_details
                            (stock_item_id, model_id, quantity, serial_number, bill_no, bill_date, po_number, vendor_id, amount, warranty_upto, procurement_year)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");

                        foreach ($parsedRows as $pr) {
                            $stmtIns->bind_param(
                                "iiissssidss",
                                $pr['stock_item_id'],
                                $pr['model_id'],
                                $pr['quantity'],
                                $pr['serial_number'],
                                $pr['bill_no'],
                                $pr['bill_date'],
                                $pr['po_number'],
                                $pr['vendor_id'],
                                $pr['amount'],
                                $pr['warranty_upto'],
                                $pr['procurement_year']
                            );
                            if (!$stmtIns->execute()) {
                                throw new Exception("Failed inserting stock row: " . $stmtIns->error);
                            }
                            $importedRecordsCount++;
                            $importedUnitsCount += (int)$pr['quantity'];
                        }

                        $stmtIns->close();
                        $conn->commit();
                    } catch (Throwable $e) {
                        $conn->rollback();
                        $errors[] = "Import rolled back: " . $e->getMessage();
                        $importedRecordsCount = 0;
                        $importedUnitsCount = 0;
                    }
                }
            }
        }
    }
}

ob_start();
?>

<style>
.stock-form-card {
    border: 1px solid var(--erp-border, #dce3e9) !important;
    background: #ffffff;
    border-radius: 6px !important;
}
.stock-card-header {
    background: #f8fafc;
    border-bottom: 1px solid var(--erp-border, #dce3e9);
    padding: 0.85rem 1.25rem;
}
.stock-card-title {
    font-size: 0.95rem;
    font-weight: 700;
    color: var(--erp-navy-dark, #102f4a);
}
.form-label-erp {
    font-size: 0.82rem;
    font-weight: 600;
    color: #334155;
    margin-bottom: 0.35rem;
}
.btn-erp-primary {
    background-color: var(--erp-navy, #173f63);
    border-color: var(--erp-navy, #173f63);
    color: #ffffff;
    font-size: 0.88rem;
    font-weight: 600;
    padding: 0.55rem 1.5rem;
    border-radius: 4px;
}
.btn-erp-primary:hover {
    background-color: var(--erp-navy-dark, #102f4a);
    border-color: var(--erp-navy-dark, #102f4a);
    color: #ffffff;
}
</style>

<div class="container-fluid py-3 px-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
        <div>
            <h4 class="fw-bold mb-1 text-dark" style="font-size: 1.25rem;">
                <i class="bi <?= $page_icon ?> me-2" style="color: var(--erp-navy, #173f63);"></i><?= htmlspecialchars($page_title) ?>
            </h4>
            <p class="text-muted mb-0" style="font-size: 0.85rem;">
                Bulk import serialized or non-serialized items into <code>stock_details</code> with batch defaults and <code>0.00</code> combo support.
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="?download_template=1" class="btn btn-outline-success btn-sm">
                <i class="bi bi-download me-1"></i> Download Sample CSV
            </a>
            <a href="add_stock_details.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Add Stock
            </a>
        </div>
    </div>

    <?php if ($importedRecordsCount > 0): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-1"></i>
            Successfully imported <strong><?= (int)$importedRecordsCount ?></strong> record(s) covering <strong><?= (int)$importedUnitsCount ?></strong> unit(s) into <code>stock_details</code>.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php elseif ($isDryRun && !empty($previewRows)): ?>
        <div class="alert alert-info" role="alert">
            <i class="bi bi-eye me-1"></i>
            <strong>Dry Run Completed:</strong> Checked <strong><?= count($previewRows) ?></strong> row(s). No changes were written to the database.
        </div>
    <?php endif; ?>

    <?php if (!empty($warnings)): ?>
        <div class="alert alert-warning" role="alert">
            <strong><i class="bi bi-exclamation-triangle me-1"></i> Warnings:</strong>
            <ul class="mb-0 mt-1">
                <?php foreach ($warnings as $w): ?>
                    <li><?= htmlspecialchars($w) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" role="alert">
            <strong><i class="bi bi-x-octagon me-1"></i> Validation / Import Errors:</strong>
            <ul class="mb-0 mt-1">
                <?php foreach ($errors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" class="card stock-form-card shadow-sm mb-4">
        <div class="card-body p-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                1. Product Classification
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label form-label-erp">Category <span class="text-danger">*</span></label>
                    <select name="category" id="categorySelect" class="form-select" required>
                        <option value="">Select Category</option>
                        <?php foreach ($categoryEnumValues as $catVal): ?>
                            <option value="<?= htmlspecialchars($catVal) ?>" <?= (($_POST['category'] ?? '') === $catVal) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($catVal) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label form-label-erp">Item Name <span class="text-danger">*</span></label>
                    <select name="item_master_id" id="itemSelect" class="form-select" required>
                        <option value="">Select Item</option>
                        <?php foreach ($itemsList as $item): ?>
                            <option value="<?= (int)$item['id'] ?>"
                                    data-category="<?= htmlspecialchars($item['category']) ?>"
                                    data-type="<?= htmlspecialchars($item['stock_type']) ?>"
                                    <?= (($_POST['item_master_id'] ?? '') == $item['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($item['item_name']) ?> (<?= htmlspecialchars($item['stock_type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label form-label-erp">Default Model (Optional unless required)</label>
                    <select name="model_id" id="modelSelect" class="form-select">
                        <option value="">Select Model</option>
                        <?php foreach ($modelsList as $mod): ?>
                            <option value="<?= (int)$mod['id'] ?>" data-item-id="<?= (int)($mod['item_id'] ?? 0) ?>" <?= (($_POST['model_id'] ?? '') == $mod['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($mod['model_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <hr class="my-4">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                2. Invoice, GST &amp; Batch Defaults
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Bill No</label>
                    <input type="text" name="default_bill_no" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_no'] ?? '') ?>" placeholder="INV-1024">
                </div>
                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Bill Date</label>
                    <input type="date" name="default_bill_date" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_date'] ?? '') ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default PO Number</label>
                    <input type="text" name="default_po_number" class="form-control" value="<?= htmlspecialchars($_POST['default_po_number'] ?? '') ?>" placeholder="PO/2026/05">
                </div>
                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Vendor</label>
                    <select name="default_vendor_id" class="form-select">
                        <option value="">-- Optional Default Vendor --</option>
                        <?php foreach ($vendorsList as $v): ?>
                            <option value="<?= (int)$v['id'] ?>" <?= (($_POST['default_vendor_id'] ?? '') == $v['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($v['vendor_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Amount (₹)</label>
                    <input type="number" step="0.01" min="0" name="default_amount" class="form-control" value="<?= htmlspecialchars($_POST['default_amount'] ?? '') ?>" placeholder="0.00">
                </div>

                <div class="col-md-4">
                    <label class="form-label form-label-erp">GST Rate &amp; Mode (For Non-Zero Amounts)</label>
                    <div class="input-group">
                        <select name="gst_rate" class="form-select">
                            <?php foreach (['0', '5', '12', '18', '28'] as $rate): ?>
                                <option value="<?= $rate ?>" <?= ((string)(int)$gstRate === $rate) ? 'selected' : '' ?>>
                                    <?= $rate === '0' ? 'No GST (0%)' : "GST {$rate}%" ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="gst_mode" class="form-select">
                            <option value="exclusive" <?= ($gstMode === 'exclusive') ? 'selected' : '' ?>>+ GST (Exclusive)</option>
                            <option value="inclusive" <?= ($gstMode === 'inclusive') ? 'selected' : '' ?>>Inclusive</option>
                        </select>
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Warranty Upto</label>
                    <input type="date" name="default_warranty_upto" class="form-control" value="<?= htmlspecialchars($_POST['default_warranty_upto'] ?? '') ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label form-label-erp">Proc. Year</label>
                    <input type="text" name="default_procurement_year" class="form-control" value="<?= htmlspecialchars($_POST['default_procurement_year'] ?? date('Y')) ?>" maxlength="4" placeholder="2026">
                </div>
            </div>

            <hr class="my-4">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                3. Upload Excel Export (.CSV) &amp; Run Mode
            </h6>
            <div class="row g-3 align-items-center">
                <div class="col-md-7">
                    <label class="form-label form-label-erp">CSV File <span class="text-danger">*</span></label>
                    <input type="file" name="csv_file" accept=".csv" class="form-control" required>
                    <div class="form-text">
                        Serialized items use <code>serial_number</code> (1 row per serial). Bulk items use <code>quantity</code> and leave <code>serial_number</code> blank. Enter <code>0.00</code> in <code>amount</code> for paired combo rows.
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="dry_run" value="1" id="dryRunCheck" <?= $isDryRun ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="dryRunCheck">
                            Dry Run (Validate &amp; preview only, do not insert)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-erp-primary">
                        <i class="bi bi-play-circle me-1"></i> <?= $isDryRun ? 'Run Dry Check' : 'Import Stock Details' ?>
                    </button>
                </div>
            </div>
        </div>
    </form>

    <?php if (!empty($previewRows)): ?>
        <div class="card stock-form-card shadow-sm">
            <div class="stock-card-header d-flex justify-content-between align-items-center">
                <span class="stock-card-title">Parsed Row Preview (<?= count($previewRows) ?>)</span>
                <span class="badge bg-secondary-subtle text-dark border"><?= $isDryRun ? 'Dry Run Mode' : 'Import Summary' ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Row</th>
                            <th>Serial / Tracking</th>
                            <th class="text-center">Qty</th>
                            <th>Bill No</th>
                            <th>PO Number</th>
                            <th class="text-end">Amount</th>
                            <th class="text-center">Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRows as $pr): ?>
                            <tr>
                                <td><?= (int)$pr['line'] ?></td>
                                <td class="font-monospace fw-semibold"><?= htmlspecialchars((string)$pr['tracking']) ?></td>
                                <td class="text-center"><?= htmlspecialchars((string)$pr['qty']) ?></td>
                                <td><?= htmlspecialchars($pr['bill_no']) ?></td>
                                <td><?= htmlspecialchars($pr['po_number']) ?></td>
                                <td class="text-end"><?= ($pr['amount'] !== null) ? '₹' . number_format((float)$pr['amount'], 2) : '—' ?></td>
                                <td class="text-center">
                                    <?php if ($pr['status'] === 'Invalid'): ?>
                                        <span class="badge bg-danger">Invalid</span>
                                    <?php elseif ($isDryRun): ?>
                                        <span class="badge bg-info text-dark">Dry Run OK</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Imported</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted"><?= htmlspecialchars($pr['note']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const categorySelect = document.getElementById('categorySelect');
    const itemSelect     = document.getElementById('itemSelect');
    const modelSelect    = document.getElementById('modelSelect');
    const dryRunCheck    = document.getElementById('dryRunCheck');
    const submitBtn      = document.querySelector('form button[type="submit"]');

    if (dryRunCheck && submitBtn) {
        const syncBtnLabel = () => {
            submitBtn.innerHTML = dryRunCheck.checked
                ? '<i class="bi bi-eye me-1"></i> Run Dry Check'
                : '<i class="bi bi-upload me-1"></i> Import Stock Details';
        };
        dryRunCheck.addEventListener('change', syncBtnLabel);
        syncBtnLabel();
    }

    const allItemOptions = Array.from(itemSelect.querySelectorAll('option')).slice(1);
    const allModelOptions = Array.from(modelSelect.querySelectorAll('option')).slice(1);

    function filterItemsByCategory() {
        const selectedCat = categorySelect.value;
        const currentItem = itemSelect.value;

        itemSelect.innerHTML = '<option value="">Select Item</option>';
        allItemOptions.forEach(opt => {
            if (!selectedCat || opt.getAttribute('data-category') === selectedCat) {
                itemSelect.appendChild(opt.cloneNode(true));
            }
        });

        if (currentItem && itemSelect.querySelector(`option[value="${currentItem}"]`)) {
            itemSelect.value = currentItem;
        } else {
            itemSelect.value = '';
        }
        filterModelsByItem();
    }

    function filterModelsByItem() {
        const selectedItem = itemSelect.value;
        const currentModel = modelSelect.value;

        modelSelect.innerHTML = '<option value="">Select Model</option>';
        allModelOptions.forEach(opt => {
            const linkedItem = opt.getAttribute('data-item-id');
            if (selectedItem && linkedItem === selectedItem) {
                modelSelect.appendChild(opt.cloneNode(true));
            }
        });

        if (currentModel && modelSelect.querySelector(`option[value="${currentModel}"]`)) {
            modelSelect.value = currentModel;
        } else {
            modelSelect.value = '';
        }
    }

    categorySelect.addEventListener('change', filterItemsByCategory);
    itemSelect.addEventListener('change', filterModelsByItem);

    filterItemsByCategory();
    if ("<?= htmlspecialchars((string)($_POST['item_master_id'] ?? '')) ?>") {
        itemSelect.value = "<?= htmlspecialchars((string)($_POST['item_master_id'] ?? '')) ?>";
        filterModelsByItem();
    }
    if ("<?= htmlspecialchars((string)($_POST['model_id'] ?? '')) ?>") {
        modelSelect.value = "<?= htmlspecialchars((string)($_POST['model_id'] ?? '')) ?>";
    }
});
</script>

<?php
$content = ob_get_clean();
include "stocklayout.php";
?>