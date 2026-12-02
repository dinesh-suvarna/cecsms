<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../includes/functions.php";

$page_title = "Import Assembled PCs";
$page_icon  = "bi-file-earmark-spreadsheet";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$currentUserId = null;
foreach (['user_id', 'id', 'admin_id'] as $sessKey) {
    if (!empty($_SESSION[$sessKey]) && is_numeric($_SESSION[$sessKey])) {
        $currentUserId = (int)$_SESSION[$sessKey];
        break;
    }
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

// Load Catalog Items, Models, and Vendors
$itemsList = [];
$itemRes = $conn->query("SELECT id, item_name, category FROM items_master ORDER BY item_name ASC");
if ($itemRes) {
    while ($r = $itemRes->fetch_assoc()) {
        $itemsList[] = $r;
    }
}

$modelsList = [];
$modelRes = $conn->query("SELECT id, model_name, item_id FROM item_models ORDER BY model_name ASC");
if ($modelRes) {
    while ($r = $modelRes->fetch_assoc()) {
        $modelsList[] = $r;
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

// Downloadable sample CSV template
if (isset($_GET['download_template']) && $_GET['download_template'] === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="assembled_pcs_import_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'pc_id',
        'cabinet',
        'motherboard',
        'processor',
        'ram',
        'ssd',
        'smps',
        'keyboard',
        'mouse',
        'bill_no',
        'bill_date',
        'po_number',
        'vendor',
        'procurement_year',
        'amount',
        'warranty_upto'
    ]);
    fputcsv($out, [
        'PC-001',
        'CAB12345',
        'MB98765',
        'CPU11111',
        'RAM22222',
        'SSD33333',
        'SMPS44444',
        'KB55555',
        'MS66666',
        'INV-2026-01',
        '2026-03-15',
        'PO/CEC/2026/10',
        'Alpha Systems',
        '2026',
        '32500.00',
        '2029-03-14'
    ]);
    fclose($out);
    exit;
}

$errors = [];
$warnings = [];
$previewRows = [];
$importedCount = 0;
$isDryRun = isset($_POST['dry_run']) && $_POST['dry_run'] === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $postedToken)) {
        $errors[] = "Invalid security token. Please refresh and try again.";
    }

    $itemMasterId = (int)($_POST['item_master_id'] ?? 0);
    $modelId      = (int)($_POST['model_id'] ?? 0);

    $defaultBillNo   = trim($_POST['default_bill_no'] ?? '');
    $defaultBillDate = trim($_POST['default_bill_date'] ?? '');
    $defaultPoNo     = trim($_POST['default_po_number'] ?? '');
    $defaultVendorId = (int)($_POST['default_vendor_id'] ?? 0);
    $defaultProcYear = trim($_POST['default_procurement_year'] ?? '');
    $defaultAmount   = trim($_POST['default_amount'] ?? '');
    $defaultWarranty = trim($_POST['default_warranty_upto'] ?? '');

    if ($itemMasterId <= 0) {
        $errors[] = "Please manually select a Catalog Item.";
    }
    if ($modelId <= 0) {
        $errors[] = "Please manually select a Model Variant.";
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

                $componentAliases = [
                    'cabinet'     => ['cabinet', 'cabinet_serial', 'cab_serial'],
                    'motherboard' => ['motherboard', 'motherboard_serial', 'mb_serial', 'parent_asset_id'],
                    'processor'   => ['processor', 'processor_serial', 'cpu', 'cpu_serial'],
                    'ram'         => ['ram', 'ram_serial', 'memory', 'memory_serial'],
                    'ssd'         => ['ssd', 'ssd_serial', 'storage', 'hdd', 'hdd_serial'],
                    'smps'        => ['smps', 'smps_serial', 'psu', 'psu_serial'],
                    'keyboard'    => ['keyboard', 'keyboard_serial', 'kb', 'kb_serial'],
                    'mouse'       => ['mouse', 'mouse_serial'],
                    'monitor'     => ['monitor', 'monitor_serial', 'display', 'display_serial'],
                ];

                $existingParents = [];
                $epRes = $conn->query("SELECT UPPER(TRIM(parent_asset_id)) AS s FROM assembled_pcs WHERE parent_asset_id IS NOT NULL AND parent_asset_id != ''");
                if ($epRes) {
                    while ($r = $epRes->fetch_assoc()) {
                        $existingParents[$r['s']] = true;
                    }
                }

                $existingSerials = [];
                $esRes = $conn->query("SELECT UPPER(TRIM(serial_number)) AS s FROM assembled_pc_components WHERE serial_number IS NOT NULL AND serial_number != ''");
                if ($esRes) {
                    while ($r = $esRes->fetch_assoc()) {
                        $existingSerials[$r['s']] = true;
                    }
                }

                $seenParentsInBatch = [];
                $seenSerialsByTypeInBatch = [];
                $parsedRows = [];
                $lineNum = 1;

                while (($row = fgetcsv($handle)) !== false) {
                    $lineNum++;
                    $nonEmpty = array_filter($row, fn($v) => trim((string)$v) !== '');
                    if (empty($nonEmpty)) {
                        continue;
                    }

                    $pcRef = $getCell($row, ['pc_id', 'pcid', 'pc_no', 'asset_tag']);
                    $mbSerial = strtoupper($getCell($row, $componentAliases['motherboard']));

                    $rowErrors = [];
                    if ($mbSerial === '') {
                        $rowErrors[] = "Missing Motherboard serial (required for Parent Asset ID).";
                    } elseif (isset($existingParents[$mbSerial]) || isset($seenParentsInBatch[$mbSerial])) {
                        $rowErrors[] = "Duplicate Motherboard / Parent Asset ID '{$mbSerial}'.";
                    }

                    $rowComponents = [];
                    foreach ($componentAliases as $compType => $aliases) {
                        $serialVal = strtoupper($getCell($row, $aliases));
                        if ($serialVal === '') {
                            continue;
                        }
                        if (
                            isset($existingSerials[$serialVal]) ||
                            isset($seenSerialsByTypeInBatch[$compType][$serialVal])
                        ) {
                            $rowErrors[] = "Duplicate {$compType} serial '{$serialVal}'.";
                            continue;
                        }
                        $rowComponents[] = [
                            'component_type' => $compType,
                            'serial_number'  => $serialVal,
                        ];
                    }

                    $billNo    = $getCell($row, ['bill_no', 'billno', 'bill', 'invoice_no', 'invoice']);
                    $billDate  = $getCell($row, ['bill_date', 'billdate', 'invoice_date', 'date']);
                    $poNo      = $getCell($row, ['po_number', 'ponumber', 'po', 'po_no']);
                    $vendorStr = $getCell($row, ['vendor', 'vendor_name', 'supplier']);
                    $procYear  = $getCell($row, ['procurement_year', 'proc_year', 'year']);
                    $amountStr = $getCell($row, ['amount', 'unit_cost', 'cost', 'price']);
                    $warranty  = $getCell($row, ['warranty_upto', 'warranty', 'warranty_date']);

                    $finalBillNo   = $billNo !== '' ? $billNo : ($defaultBillNo !== '' ? $defaultBillNo : null);
                    $finalBillDate = normalize_sql_date($billDate !== '' ? $billDate : $defaultBillDate);
                    $finalPoNo     = $poNo !== '' ? $poNo : ($defaultPoNo !== '' ? $defaultPoNo : null);
                    $finalProcYear = $procYear !== '' ? $procYear : ($defaultProcYear !== '' ? $defaultProcYear : null);
                    $finalWarranty = normalize_sql_date($warranty !== '' ? $warranty : $defaultWarranty);

                    $finalAmount = null;
                    if ($amountStr !== '' && is_numeric($amountStr)) {
                        $finalAmount = (float)$amountStr;
                    } elseif ($defaultAmount !== '' && is_numeric($defaultAmount)) {
                        $finalAmount = (float)$defaultAmount;
                    }

                    $finalVendorId = null;
                    $vendorKey = strtolower(trim($vendorStr));
                    if ($vendorKey !== '' && isset($vendorMapByName[$vendorKey])) {
                        $finalVendorId = $vendorMapByName[$vendorKey];
                    } elseif ($defaultVendorId > 0) {
                        $finalVendorId = $defaultVendorId;
                    } elseif ($vendorKey !== '') {
                        $warnings[] = "Row {$lineNum}: Vendor '{$vendorStr}' not found in vendors table; left blank.";
                    }

                    if (!empty($rowErrors)) {
                        foreach ($rowErrors as $re) {
                            $errors[] = "Row {$lineNum}: {$re}";
                        }
                        $previewRows[] = [
                            'line'            => $lineNum,
                            'parent_asset_id' => $mbSerial !== '' ? $mbSerial : '—',
                            'bill_no'         => $finalBillNo ?? '—',
                            'po_number'       => $finalPoNo ?? '—',
                            'proc_year'       => $finalProcYear ?? '—',
                            'components_cnt'  => count($rowComponents),
                            'amount'          => $finalAmount,
                            'status'          => 'Invalid',
                            'note'            => implode('; ', $rowErrors),
                        ];
                        continue;
                    }

                    if ($mbSerial !== '') {
                        $seenParentsInBatch[$mbSerial] = true;
                    }
                    foreach ($rowComponents as $rc) {
                        $seenSerialsByTypeInBatch[$rc['component_type']][$rc['serial_number']] = true;
                    }

                    $record = [
                        'line'             => $lineNum,
                        'pc_ref'           => $pcRef,
                        'parent_asset_id'  => $mbSerial,
                        'bill_no'          => $finalBillNo,
                        'bill_date'        => $finalBillDate,
                        'po_number'        => $finalPoNo,
                        'vendor_id'        => $finalVendorId,
                        'procurement_year' => $finalProcYear,
                        'amount'           => $finalAmount,
                        'warranty_upto'    => $finalWarranty,
                        'components'       => $rowComponents,
                    ];
                    $parsedRows[] = $record;

                    $previewRows[] = [
                        'line'            => $lineNum,
                        'parent_asset_id' => $mbSerial,
                        'bill_no'         => $finalBillNo ?? '—',
                        'po_number'       => $finalPoNo ?? '—',
                        'proc_year'       => $finalProcYear ?? '—',
                        'components_cnt'  => count($rowComponents),
                        'amount'          => $finalAmount,
                        'status'          => $isDryRun ? 'Ready (Dry Run)' : 'Valid',
                        'note'            => count($rowComponents) . ' component(s) mapped',
                    ];
                }
                fclose($handle);

                if (empty($parsedRows) && empty($errors)) {
                    $errors[] = "No valid PC rows found in the CSV file.";
                }

                // Commit to DB only when NOT in Dry Run mode and there are zero errors
                if (!$isDryRun && empty($errors) && !empty($parsedRows)) {
                    $conn->begin_transaction();
                    try {
                        $insertPcSql = "
                            INSERT INTO assembled_pcs (
                                parent_asset_id,
                                item_master_id,
                                model_id,
                                bill_no,
                                bill_date,
                                po_number,
                                vendor_id,
                                amount,
                                warranty_upto,
                                procurement_year,
                                status,
                                created_by
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'assembled', ?)
                        ";
                        $stmtPc = $conn->prepare($insertPcSql);

                        $insertCompSql = "
                            INSERT INTO assembled_pc_components (
                                assembled_pc_id,
                                component_type,
                                serial_number,
                                warranty_upto,
                                status
                            ) VALUES (?, ?, ?, ?, 'active')
                        ";
                        $stmtComp = $conn->prepare($insertCompSql);

                        foreach ($parsedRows as $pr) {
                            $stmtPc->bind_param(
                                "siissssdssi",
                                $pr['parent_asset_id'],
                                $itemMasterId,
                                $modelId,
                                $pr['bill_no'],
                                $pr['bill_date'],
                                $pr['po_number'],
                                $pr['vendor_id'],
                                $pr['amount'],
                                $pr['warranty_upto'],
                                $pr['procurement_year'],
                                $currentUserId
                            );
                            if (!$stmtPc->execute()) {
                                throw new Exception("Failed inserting PC ({$pr['parent_asset_id']}): " . $stmtPc->error);
                            }

                            $newPcId = (int)$conn->insert_id;
                            foreach ($pr['components'] as $comp) {
                                $stmtComp->bind_param(
                                    "isss",
                                    $newPcId,
                                    $comp['component_type'],
                                    $comp['serial_number'],
                                    $pr['warranty_upto']
                                );
                                if (!$stmtComp->execute()) {
                                    throw new Exception("Failed inserting {$comp['component_type']} ({$comp['serial_number']}): " . $stmtComp->error);
                                }
                            }
                            $importedCount++;
                        }

                        $stmtPc->close();
                        $stmtComp->close();
                        $conn->commit();
                    } catch (Throwable $e) {
                        $conn->rollback();
                        $errors[] = "Import rolled back: " . $e->getMessage();
                        $importedCount = 0;
                    }
                }
            }
        }
    }
}

ob_start();
?>

<div class="container-fluid py-3 px-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
        <div>
            <h4 class="fw-bold mb-0"><i class="bi <?= $page_icon ?> me-2 text-primary"></i><?= htmlspecialchars($page_title) ?></h4>
            <small class="text-muted">Select Catalog Item &amp; Model Variant manually, run a Dry Run check, then import from CSV.</small>
        </div>
        <div class="d-flex gap-2">
            <a href="?download_template=1" class="btn btn-outline-success btn-sm">
                <i class="bi bi-download me-1"></i> Download Sample CSV
            </a>
            <a href="view_stock_details.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Stock Details
            </a>
        </div>
    </div>

    <?php if ($importedCount > 0): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-1"></i>
            Successfully imported <strong><?= (int)$importedCount ?></strong> assembled PC(s) and their components.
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

    <form method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                1. Manual Catalog &amp; Model Selection
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Catalog Item <span class="text-danger">*</span></label>
                    <select name="item_master_id" id="itemMasterSelect" class="form-select" required>
                        <option value="">-- Select Catalog Item --</option>
                        <?php foreach ($itemsList as $item): ?>
                            <option value="<?= (int)$item['id'] ?>" <?= (($_POST['item_master_id'] ?? '') == $item['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($item['item_name']) ?> (<?= htmlspecialchars($item['category'] ?? 'General') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Model Variant <span class="text-danger">*</span></label>
                    <select name="model_id" id="modelSelect" class="form-select" required>
                        <option value="">-- Select Model Variant --</option>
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
                2. Batch Defaults (Used When CSV Column Is Blank or Omitted)
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Default Vendor</label>
                    <select name="default_vendor_id" class="form-select">
                        <option value="">-- Optional Default Vendor --</option>
                        <?php foreach ($vendorsList as $v): ?>
                            <option value="<?= (int)$v['id'] ?>" <?= (($_POST['default_vendor_id'] ?? '') == $v['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($v['vendor_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Default Bill No</label>
                    <input type="text" name="default_bill_no" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_no'] ?? '') ?>" placeholder="e.g. INV-1024">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Default Bill Date</label>
                    <input type="date" name="default_bill_date" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_date'] ?? '') ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Default PO Number</label>
                    <input type="text" name="default_po_number" class="form-control" value="<?= htmlspecialchars($_POST['default_po_number'] ?? '') ?>" placeholder="e.g. PO/2026/05">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Default Proc. Year</label>
                    <input type="text" name="default_procurement_year" class="form-control" value="<?= htmlspecialchars($_POST['default_procurement_year'] ?? '') ?>" placeholder="e.g. 2026">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Default Unit Cost (₹)</label>
                    <input type="number" step="0.01" name="default_amount" class="form-control" value="<?= htmlspecialchars($_POST['default_amount'] ?? '') ?>" placeholder="0.00">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Default Warranty Upto</label>
                    <input type="date" name="default_warranty_upto" class="form-control" value="<?= htmlspecialchars($_POST['default_warranty_upto'] ?? '') ?>">
                </div>
            </div>

            <hr class="my-4">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                3. Upload Excel Export (.CSV) &amp; Run Mode
            </h6>
            <div class="row g-3 align-items-center">
                <div class="col-md-7">
                    <label class="form-label fw-semibold">CSV File <span class="text-danger">*</span></label>
                    <input type="file" name="csv_file" accept=".csv" class="form-control" required>
                    <div class="form-text">
                        Component columns: <code>Cabinet</code>, <code>Motherboard</code> (synced to <code>parent_asset_id</code>), <code>Processor</code>, <code>RAM</code>, <code>SSD</code>, <code>SMPS</code>, <code>Keyboard</code>, <code>Mouse</code>, <code>Monitor</code>. Optional overrides: <code>bill_no</code>, <code>bill_date</code>, <code>po_number</code>, <code>vendor</code>, <code>procurement_year</code>, <code>amount</code>, <code>warranty_upto</code>.
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="dry_run" value="1" id="dryRunCheck" <?= $isDryRun ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="dryRunCheck">
                            Dry Run (Validate &amp; preview only, do not insert)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary px-4 py-2 fw-semibold">
                        <i class="bi bi-play-circle me-1"></i> <?= $isDryRun ? 'Run Dry Check' : 'Import Assembled PCs' ?>
                    </button>
                </div>
            </div>
        </div>
    </form>

    <?php if (!empty($previewRows)): ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0">Parsed Row Preview (<?= count($previewRows) ?>)</h6>
                <span class="badge bg-secondary-subtle text-dark border"><?= $isDryRun ? 'Dry Run Mode' : 'Import Summary' ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Row</th>
                            <th>Parent Asset ID (MB S/N)</th>
                            <th>Bill No</th>
                            <th>PO Number</th>
                            <th class="text-center">Proc. Year</th>
                            <th class="text-center">Parts</th>
                            <th class="text-end">Amount</th>
                            <th class="text-center">Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRows as $pr): ?>
                            <tr>
                                <td><?= (int)$pr['line'] ?></td>
                                <td class="font-monospace fw-semibold"><?= htmlspecialchars($pr['parent_asset_id']) ?></td>
                                <td><?= htmlspecialchars($pr['bill_no']) ?></td>
                                <td><?= htmlspecialchars($pr['po_number']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($pr['proc_year']) ?></td>
                                <td class="text-center"><?= (int)$pr['components_cnt'] ?></td>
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
    const itemSelect = document.getElementById('itemMasterSelect');
    const modelSelect = document.getElementById('modelSelect');
    const dryRunCheck = document.getElementById('dryRunCheck');
    const submitBtn = document.querySelector('form button[type="submit"]');

    if (dryRunCheck && submitBtn) {
        const syncBtnLabel = () => {
            submitBtn.innerHTML = dryRunCheck.checked
                ? '<i class="bi bi-eye me-1"></i> Run Dry Check'
                : '<i class="bi bi-upload me-1"></i> Import Assembled PCs';
        };
        dryRunCheck.addEventListener('change', syncBtnLabel);
        syncBtnLabel();
    }

    if (!itemSelect || !modelSelect) return;

    const allModelOptions = Array.from(modelSelect.querySelectorAll('option')).slice(1);

    function filterModels() {
        const selectedItem = itemSelect.value;
        const currentModel = modelSelect.value;

        modelSelect.innerHTML = '<option value="">-- Select Model Variant --</option>';
        allModelOptions.forEach(opt => {
            const linkedItem = opt.getAttribute('data-item-id');
            if (!selectedItem || !linkedItem || linkedItem === '0' || linkedItem === selectedItem) {
                modelSelect.appendChild(opt.cloneNode(true));
            }
        });

        if (currentModel && modelSelect.querySelector(`option[value="${currentModel}"]`)) {
            modelSelect.value = currentModel;
        }
    }

    itemSelect.addEventListener('change', filterModels);
    filterModels();
});
</script>

<?php
$content = ob_get_clean();
include "stocklayout.php";