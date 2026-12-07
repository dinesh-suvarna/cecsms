<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../includes/functions.php";
require_once __DIR__ . "/../includes/session.php";
require_once __DIR__ . "/../admin/auth.php";

if (!function_exists('notify')) {
    function notify(string $type, string $msg): void {
        $_SESSION['swal_type'] = ($type === 'danger') ? 'error' : $type;
        $_SESSION['swal_msg']  = $msg;
    }
}

$page_title = "Import Assembled PCs";
$page_icon  = "bi-file-earmark-spreadsheet";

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

$availableComponents = [
    'cabinet'     => ['label' => 'Cabinet',     'required' => false, 'default_on' => true,  'aliases' => ['cabinet', 'cabinet_serial', 'cab_serial']],
    'motherboard' => ['label' => 'Motherboard', 'required' => true,  'default_on' => true,  'aliases' => ['motherboard', 'motherboard_serial', 'mb_serial', 'parent_asset_id']],
    'ram'         => ['label' => 'RAM',         'required' => false, 'default_on' => true,  'aliases' => ['ram', 'ram_serial', 'memory', 'memory_serial']],
    'ssd'         => ['label' => 'SSD',         'required' => false, 'default_on' => true,  'aliases' => ['ssd', 'ssd_serial', 'nvme', 'nvme_serial']],
    'processor'   => ['label' => 'Processor',   'required' => false, 'default_on' => true,  'aliases' => ['processor', 'processor_serial', 'cpu', 'cpu_serial']],
    'smps'        => ['label' => 'SMPS',        'required' => false, 'default_on' => true,  'aliases' => ['smps', 'smps_serial', 'psu', 'psu_serial']],
    'hdd'         => ['label' => 'HDD',         'required' => false, 'default_on' => false, 'aliases' => ['hdd', 'hdd_serial', 'storage', 'storage_serial']],
    'gpu'         => ['label' => 'GPU',         'required' => false, 'default_on' => false, 'aliases' => ['gpu', 'gpu_serial', 'graphics', 'graphics_serial']],
    'monitor'     => ['label' => 'Monitor',     'required' => false, 'default_on' => false, 'aliases' => ['monitor', 'monitor_serial', 'display', 'display_serial']],
    'keyboard'    => ['label' => 'Keyboard',    'required' => false, 'default_on' => false, 'aliases' => ['keyboard', 'keyboard_serial', 'kb', 'kb_serial']],
    'mouse'       => ['label' => 'Mouse',       'required' => false, 'default_on' => false, 'aliases' => ['mouse', 'mouse_serial']],
];

// Load Catalog Items, Models, and Vendors
$itemsList = [];
$itemRes = $conn->query("SELECT id, item_name, category FROM items_master WHERE status='Active' ORDER BY item_name ASC");
if ($itemRes) {
    while ($r = $itemRes->fetch_assoc()) {
        $itemsList[] = $r;
    }
}

$modelsList = [];
$modelRes = $conn->query("SELECT id, model_name, item_id FROM item_models WHERE status='Active' ORDER BY model_name ASC");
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
        'cabinet',
        'cabinet_amount',
        'cabinet_warranty',
        'motherboard',
        'motherboard_amount',
        'motherboard_warranty',
        'ram',
        'ram_amount',
        'ram_warranty',
        'ssd',
        'ssd_amount',
        'ssd_warranty',
        'processor',
        'processor_amount',
        'processor_warranty',
        'smps',
        'smps_amount',
        'smps_warranty',
        'bill_no',
        'bill_date',
        'po_number',
        'vendor',
        'procurement_year',
        'amount'
    ]);
    fputcsv($out, [
        'CAB-SMPS-101',
        '1800.00',
        '2028-03-14',
        'MB-9001',
        '6500.00',
        '2029-03-14',
        'RAM-3001',
        '2200.00',
        '2029-03-14',
        'SSD-4001',
        '3400.00',
        '2029-03-14',
        'CPU-5001',
        '11500.00',
        '2029-03-14',
        'CAB-SMPS-101',
        '',
        '2028-03-14',
        'INV-2026-01',
        '2026-03-15',
        'PO/CEC/2026/10',
        'Alpha Systems',
        '2026',
        ''
    ]);
    fclose($out);
    exit;
}

$errors = [];
$warnings = [];
$previewRows = [];
$importedCount = 0;
$isDryRun = isset($_POST['dry_run']) && $_POST['dry_run'] === '1';

$selectedComponents = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCompList = $_POST['included_components'] ?? [];
    if (!is_array($postedCompList)) {
        $postedCompList = [];
    }
    foreach ($availableComponents as $compKey => $meta) {
        if (!empty($meta['required']) || in_array($compKey, $postedCompList, true)) {
            $selectedComponents[$compKey] = true;
        }
    }
} else {
    foreach ($availableComponents as $compKey => $meta) {
        if (!empty($meta['default_on'])) {
            $selectedComponents[$compKey] = true;
        }
    }
}

$gstRate = in_array((string)($_POST['gst_rate'] ?? '18'), ['0', '5', '12', '18', '28'], true)
    ? (float)($_POST['gst_rate'] ?? '18')
    : 18.0;
$gstMode = (($_POST['gst_mode'] ?? 'exclusive') === 'inclusive') ? 'inclusive' : 'exclusive';
$warrantyMode = in_array(($_POST['warranty_mode'] ?? 'flexible'), ['flexible', 'same_all', 'per_component'], true)
    ? ($_POST['warranty_mode'] ?? 'flexible')
    : 'flexible';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $postedToken)) {
        $errors[] = "Invalid security token. Please refresh and try again.";
    }

    $itemMasterId = (int)($_POST['item_master_id'] ?? 0);
    $modelId      = !empty($_POST['model_id']) ? (int)$_POST['model_id'] : null;

    $defaultBillNo   = trim($_POST['default_bill_no'] ?? '');
    $defaultBillDate = trim($_POST['default_bill_date'] ?? '');
    $defaultPoNo     = trim($_POST['default_po_number'] ?? '');
    $defaultVendorId = (int)($_POST['default_vendor_id'] ?? 0);
    $defaultProcYear = trim($_POST['default_procurement_year'] ?? '');
    $defaultAmount   = parse_optional_float($_POST['default_amount'] ?? '');
    $defaultWarranty = trim($_POST['default_warranty_upto'] ?? '');

    if ($itemMasterId <= 0) {
        $errors[] = "Please manually select a Catalog Item.";
    }

    if ($defaultAmount !== null && $defaultAmount < 0) {
        $errors[] = "Default pre-GST amount cannot be negative.";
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
                $seenSerialsInBatch = [];
                $parsedRows = [];
                $lineNum = 1;

                $batchDefaultWarrantySql = normalize_sql_date($defaultWarranty);

                while (($row = fgetcsv($handle)) !== false) {
                    $lineNum++;
                    $nonEmpty = array_filter($row, fn($v) => trim((string)$v) !== '');
                    if (empty($nonEmpty)) {
                        continue;
                    }

                    // Motherboard serial is used directly as parent_asset_id; pc_id is ignored
                    $mbSerial = strtoupper($getCell($row, $availableComponents['motherboard']['aliases']));

                    $rowErrors = [];
                    if ($mbSerial === '') {
                        $rowErrors[] = "Missing Motherboard serial (required for Parent Asset ID).";
                    } elseif (isset($existingParents[$mbSerial]) || isset($seenParentsInBatch[$mbSerial])) {
                        $rowErrors[] = "Duplicate Motherboard / Parent Asset ID '{$mbSerial}'.";
                    }

                    // Collect active component entries based on selected components in the form
                    $rawComps = [];
                    foreach ($availableComponents as $compKey => $meta) {
                        if (empty($selectedComponents[$compKey])) {
                            continue;
                        }
                        $serialVal = strtoupper($getCell($row, $meta['aliases']));
                        if ($serialVal === '') {
                            continue;
                        }
                        $specVal = $getCell($row, [$compKey . '_spec', $compKey . '_make']);
                        $amtVal  = parse_optional_float($getCell($row, [$compKey . '_amount', $compKey . '_cost', $compKey . '_price']));
                        $warrRaw = $getCell($row, [$compKey . '_warranty', $compKey . '_warranty_upto']);
                        $warrSql = normalize_sql_date($warrRaw);

                        if ($amtVal !== null && $amtVal < 0) {
                            $rowErrors[] = "Negative amount for {$meta['label']}.";
                            continue;
                        }

                        $rawComps[$compKey] = [
                            'component_type' => $meta['label'],
                            'component_spec' => $specVal !== '' ? $specVal : null,
                            'serial_number'  => $serialVal,
                            'amount'         => $amtVal,
                            'warranty_upto'  => $warrSql,
                        ];
                    }

                    // Handle Cabinet + SMPS sharing the same serial number and/or amount
                    $cabSmpsShared = false;
                    if (isset($rawComps['cabinet']) && isset($rawComps['smps'])) {
                        $cabSerial = $rawComps['cabinet']['serial_number'];
                        $smpsSerial = $rawComps['smps']['serial_number'];
                        if ($cabSerial === $smpsSerial) {
                            $cabSmpsShared = true;
                            // Keep amount on Cabinet and avoid double-counting on SMPS
                            if ($rawComps['cabinet']['amount'] === null && $rawComps['smps']['amount'] !== null) {
                                $rawComps['cabinet']['amount'] = $rawComps['smps']['amount'];
                            }
                            $rawComps['smps']['amount'] = null;
                        }
                    }

                    // Validate serial uniqueness against DB and within the current CSV batch
                    $rowComponents = [];
                    foreach ($rawComps as $compKey => $compData) {
                        $s = $compData['serial_number'];
                        $isAllowedSharedDuplicate = ($cabSmpsShared && in_array($compKey, ['cabinet', 'smps'], true));

                        if (isset($existingSerials[$s])) {
                            $rowErrors[] = "Serial '{$s}' ({$compData['component_type']}) already exists in database.";
                            continue;
                        }
                        if (!$isAllowedSharedDuplicate && isset($seenSerialsInBatch[$s])) {
                            $rowErrors[] = "Duplicate serial '{$s}' in CSV batch.";
                            continue;
                        }

                        // Resolve warranty based on warranty_mode without forcing identical dates when unknown
                        $resolvedWarranty = null;
                        if ($warrantyMode === 'same_all') {
                            $resolvedWarranty = $batchDefaultWarrantySql ?? $compData['warranty_upto'];
                        } elseif ($warrantyMode === 'per_component') {
                            $resolvedWarranty = $compData['warranty_upto'] ?? $batchDefaultWarrantySql;
                        } else {
                            // 'flexible': per-component warranty if given, otherwise batch default warranty
                            $resolvedWarranty = $compData['warranty_upto'] ?? $batchDefaultWarrantySql;
                        }
                        $compData['warranty_upto'] = $resolvedWarranty;
                        $rowComponents[$compKey] = $compData;
                    }

                    // Compute pre-GST base amount and final amount with GST
                    $compPreGstSum = 0.0;
                    $hasAnyCompAmt = false;
                    foreach ($rowComponents as $compData) {
                        if ($compData['amount'] !== null) {
                            $hasAnyCompAmt = true;
                            $compPreGstSum += $compData['amount'];
                        }
                    }

                    $rowCsvAmount = parse_optional_float($getCell($row, ['amount', 'base_amount', 'pre_gst_amount', 'unit_cost', 'cost', 'price']));
                    if ($rowCsvAmount !== null && $rowCsvAmount < 0) {
                        $rowErrors[] = "Amount cannot be negative.";
                    }

                    $preGstBase = null;
                    if ($hasAnyCompAmt) {
                        $preGstBase = round($compPreGstSum, 2);
                    } elseif ($rowCsvAmount !== null) {
                        $preGstBase = round($rowCsvAmount, 2);
                    } elseif ($defaultAmount !== null) {
                        $preGstBase = round($defaultAmount, 2);
                    }

                    $finalAmount = null;
                    if ($preGstBase !== null) {
                        if ($gstRate > 0 && $gstMode === 'exclusive') {
                            $finalAmount = round($preGstBase * (1 + ($gstRate / 100)), 2);
                        } else {
                            $finalAmount = round($preGstBase, 2);
                        }
                    }

                    // Resolve bundle warranty_upto: set if all non-empty component warranties match, else null if they differ
                    $bundleWarranty = null;
                    if ($warrantyMode === 'same_all' && $batchDefaultWarrantySql !== null) {
                        $bundleWarranty = $batchDefaultWarrantySql;
                    } else {
                        $nonEmptyWarranties = array_values(array_unique(array_filter(
                            array_column($rowComponents, 'warranty_upto'),
                            static fn($w) => !empty($w)
                        )));
                        if (count($nonEmptyWarranties) === 1) {
                            $bundleWarranty = $nonEmptyWarranties[0];
                        } elseif (count($nonEmptyWarranties) === 0 && $batchDefaultWarrantySql !== null) {
                            $bundleWarranty = $batchDefaultWarrantySql;
                        }
                    }

                    $billNo    = $getCell($row, ['bill_no', 'billno', 'bill', 'invoice_no', 'invoice']);
                    $billDate  = $getCell($row, ['bill_date', 'billdate', 'invoice_date', 'date']);
                    $poNo      = $getCell($row, ['po_number', 'ponumber', 'po', 'po_no']);
                    $vendorStr = $getCell($row, ['vendor', 'vendor_name', 'supplier']);
                    $procYear  = $getCell($row, ['procurement_year', 'proc_year', 'year']);

                    $finalBillNo   = $billNo !== '' ? $billNo : ($defaultBillNo !== '' ? $defaultBillNo : null);
                    $finalBillDate = normalize_sql_date($billDate !== '' ? $billDate : $defaultBillDate);
                    $finalPoNo     = $poNo !== '' ? $poNo : ($defaultPoNo !== '' ? $defaultPoNo : null);
                    $finalProcYear = $procYear !== '' ? $procYear : ($defaultProcYear !== '' ? $defaultProcYear : null);

                    if ($finalProcYear !== null && !preg_match('/^\d{4}$/', $finalProcYear)) {
                        $rowErrors[] = "Procurement year '{$finalProcYear}' must be a 4-digit year.";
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
                            'components_cnt'  => count($rowComponents),
                            'pre_gst'         => $preGstBase,
                            'final_amount'    => $finalAmount,
                            'warranty_upto'   => $bundleWarranty ?? 'Mixed / Unset',
                            'status'          => 'Invalid',
                            'note'            => implode('; ', $rowErrors),
                        ];
                        continue;
                    }

                    $seenParentsInBatch[$mbSerial] = true;
                    foreach ($rowComponents as $compKey => $compData) {
                        $isAllowedSharedDuplicate = ($cabSmpsShared && in_array($compKey, ['cabinet', 'smps'], true));
                        if (!$isAllowedSharedDuplicate) {
                            $seenSerialsInBatch[$compData['serial_number']] = true;
                        }
                    }

                    $noteParts = [count($rowComponents) . ' part(s)'];
                    if ($cabSmpsShared) {
                        $noteParts[] = 'Cabinet+SMPS shared';
                    }

                    $parsedRows[] = [
                        'line'             => $lineNum,
                        'parent_asset_id'  => $mbSerial,
                        'bill_no'          => $finalBillNo,
                        'bill_date'        => $finalBillDate,
                        'po_number'        => $finalPoNo,
                        'vendor_id'        => $finalVendorId,
                        'procurement_year' => $finalProcYear,
                        'amount'           => $finalAmount,
                        'warranty_upto'    => $bundleWarranty,
                        'components'       => array_values($rowComponents),
                    ];

                    $previewRows[] = [
                        'line'            => $lineNum,
                        'parent_asset_id' => $mbSerial,
                        'bill_no'         => $finalBillNo ?? '—',
                        'po_number'       => $finalPoNo ?? '—',
                        'components_cnt'  => count($rowComponents),
                        'pre_gst'         => $preGstBase,
                        'final_amount'    => $finalAmount,
                        'warranty_upto'   => $bundleWarranty ?? 'Mixed / Unset',
                        'status'          => $isDryRun ? 'Dry Run OK' : 'Valid',
                        'note'            => implode(' · ', $noteParts),
                    ];
                }
                fclose($handle);

                if (empty($parsedRows) && empty($errors)) {
                    $errors[] = "No valid PC rows found in the CSV file.";
                }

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
                                component_spec,
                                serial_number,
                                warranty_upto,
                                amount,
                                status
                            ) VALUES (?, ?, ?, ?, ?, ?, 'active')
                        ";
                        $stmtComp = $conn->prepare($insertCompSql);

                        foreach ($parsedRows as $pr) {
                            $stmtPc->bind_param(
                                "siisssidsii",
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
                                    "issssd",
                                    $newPcId,
                                    $comp['component_type'],
                                    $comp['component_spec'],
                                    $comp['serial_number'],
                                    $comp['warranty_upto'],
                                    $comp['amount']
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
                        notify("success", "Imported {$importedCount} assembled PC(s) successfully.");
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
                Uses Motherboard serial as Parent Asset ID (ignores <code>pc_id</code>), supports Cabinet + SMPS sharing, pre-GST amounts + GST, and flexible warranty dates.
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="?download_template=1" class="btn btn-outline-success btn-sm">
                <i class="bi bi-download me-1"></i> Download Sample CSV
            </a>
            <a href="assembled_pcs.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Assemble PC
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

    <form method="POST" enctype="multipart/form-data" class="card stock-form-card shadow-sm mb-4">
        <div class="card-body p-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                1. Catalog, Model &amp; Included Components
            </h6>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label form-label-erp">Catalog Item <span class="text-danger">*</span></label>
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
                    <label class="form-label form-label-erp">Model Variant</label>
                    <select name="model_id" id="modelSelect" class="form-select">
                        <option value="">-- Select Model Variant --</option>
                        <?php foreach ($modelsList as $mod): ?>
                            <option value="<?= (int)$mod['id'] ?>" data-item-id="<?= (int)($mod['item_id'] ?? 0) ?>" <?= (($_POST['model_id'] ?? '') == $mod['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($mod['model_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="mb-4">
                <label class="form-label form-label-erp d-block">Components Included in This Import</label>
                <div class="d-flex flex-wrap gap-3 p-3 bg-light border rounded-2">
                    <?php foreach ($availableComponents as $compKey => $meta):
                        $checked = !empty($selectedComponents[$compKey]);
                        $isReq   = !empty($meta['required']);
                    ?>
                        <div class="form-check">
                            <input class="form-check-input"
                                   type="checkbox"
                                   name="included_components[]"
                                   value="<?= htmlspecialchars($compKey) ?>"
                                   id="comp_chk_<?= htmlspecialchars($compKey) ?>"
                                   <?= $checked ? 'checked' : '' ?>
                                   <?= $isReq ? 'disabled' : '' ?>>
                            <?php if ($isReq): ?>
                                <input type="hidden" name="included_components[]" value="<?= htmlspecialchars($compKey) ?>">
                            <?php endif; ?>
                            <label class="form-check-label small fw-semibold" for="comp_chk_<?= htmlspecialchars($compKey) ?>">
                                <?= htmlspecialchars($meta['label']) ?><?= $isReq ? ' *' : '' ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-text">
                    Cabinet + SMPS sharing the same serial number are automatically linked without duplicate-serial errors or double-counting.
                </div>
            </div>

            <hr class="my-4">

            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.78rem; letter-spacing: 0.04em;">
                2. Tax (GST), Warranty Flexibility &amp; Batch Defaults
            </h6>
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label form-label-erp">GST Rate &amp; Mode (Amounts Entered Without GST)</label>
                    <div class="input-group">
                        <select name="gst_rate" id="gstRateSelect" class="form-select">
                            <?php foreach (['18', '0', '5', '12', '28'] as $rate): ?>
                                <option value="<?= $rate ?>" <?= ((string)(int)$gstRate === $rate) ? 'selected' : '' ?>>
                                    <?= $rate === '0' ? 'No GST (0%)' : "GST {$rate}%" ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="gst_mode" id="gstModeSelect" class="form-select">
                            <option value="exclusive" <?= ($gstMode === 'exclusive') ? 'selected' : '' ?>>+ GST (Exclusive)</option>
                            <option value="inclusive" <?= ($gstMode === 'inclusive') ? 'selected' : '' ?>>Inclusive</option>
                        </select>
                    </div>
                    <div class="form-text">Enter pre-GST amounts in CSV or Default Amount; GST is calculated on import.</div>
                </div>

                <div class="col-md-4">
                    <label class="form-label form-label-erp">Component Warranty Rule</label>
                    <select name="warranty_mode" class="form-select">
                        <option value="flexible" <?= ($warrantyMode === 'flexible') ? 'selected' : '' ?>>Flexible (Per-component if given, else Default)</option>
                        <option value="per_component" <?= ($warrantyMode === 'per_component') ? 'selected' : '' ?>>Per-Component Column Priority</option>
                        <option value="same_all" <?= ($warrantyMode === 'same_all') ? 'selected' : '' ?>>Same Default Warranty for All</option>
                    </select>
                    <div class="form-text">Safe when component warranty dates are mixed or not yet confirmed.</div>
                </div>

                <div class="col-md-4">
                    <label class="form-label form-label-erp">Default Warranty Upto (Optional)</label>
                    <input type="date" name="default_warranty_upto" class="form-control" value="<?= htmlspecialchars($_POST['default_warranty_upto'] ?? '') ?>">
                </div>

                <div class="col-md-3">
                    <label class="form-label form-label-erp">Default Pre-GST Amount (₹)</label>
                    <input type="number" step="0.01" min="0" name="default_amount" class="form-control" value="<?= htmlspecialchars($_POST['default_amount'] ?? '') ?>" placeholder="0.00">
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

                <div class="col-md-2">
                    <label class="form-label form-label-erp">Default Bill No</label>
                    <input type="text" name="default_bill_no" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_no'] ?? '') ?>" placeholder="INV-1024">
                </div>

                <div class="col-md-2">
                    <label class="form-label form-label-erp">Default Bill Date</label>
                    <input type="date" name="default_bill_date" class="form-control" value="<?= htmlspecialchars($_POST['default_bill_date'] ?? '') ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label form-label-erp">Default PO / Year</label>
                    <div class="input-group">
                        <input type="text" name="default_po_number" class="form-control" value="<?= htmlspecialchars($_POST['default_po_number'] ?? '') ?>" placeholder="PO No">
                        <input type="text" name="default_procurement_year" class="form-control" value="<?= htmlspecialchars($_POST['default_procurement_year'] ?? date('Y')) ?>" placeholder="2026" maxlength="4">
                    </div>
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
                        <code>pc_id</code> is ignored and <code>motherboard</code> becomes <code>parent_asset_id</code>. Supports component serial columns, optional <code>&lt;part&gt;_amount</code> / <code>&lt;part&gt;_warranty</code> columns, or a single <code>amount</code> column (pre-GST).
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
                        <i class="bi bi-play-circle me-1"></i> <?= $isDryRun ? 'Run Dry Check' : 'Import Assembled PCs' ?>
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
                            <th>Parent Asset ID (MB S/N)</th>
                            <th>Bill No</th>
                            <th>PO Number</th>
                            <th class="text-center">Parts</th>
                            <th class="text-end">Pre-GST</th>
                            <th class="text-end">Final (w/ GST)</th>
                            <th>Warranty</th>
                            <th class="text-center">Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRows as $pr): ?>
                            <tr>
                                <td><?= (int)$pr['line'] ?></td>
                                <td class="font-monospace fw-semibold"><?= htmlspecialchars($pr['parent_asset_id']) ?></td>
                                <td><?= htmlspecialchars($pr['bill_no']) ?></td>
                                <td><?= htmlspecialchars($pr['po_number']) ?></td>
                                <td class="text-center"><?= (int)$pr['components_cnt'] ?></td>
                                <td class="text-end"><?= ($pr['pre_gst'] !== null) ? '₹' . number_format((float)$pr['pre_gst'], 2) : '—' ?></td>
                                <td class="text-end fw-semibold"><?= ($pr['final_amount'] !== null) ? '₹' . number_format((float)$pr['final_amount'], 2) : '—' ?></td>
                                <td><?= htmlspecialchars($pr['warranty_upto']) ?></td>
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
?>