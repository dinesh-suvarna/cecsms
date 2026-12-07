<?php
require_once __DIR__ . "/../config/db.php";
require_once "../includes/session.php";
require_once "../admin/auth.php";

if (!function_exists('notify')) {
    function notify(string $type, string $msg): void {
        $_SESSION['swal_type'] = ($type === 'danger') ? 'error' : $type;
        $_SESSION['swal_msg']  = $msg;
    }
}

$page_title = "Assemble PC";
$page_icon  = "bi-pc-display";
$admin_id   = $_SESSION['user_id'] ?? null;

$errorMsg = "";
$oldParentTag = "";
$oldItemId = "";
$oldModelId = "";
$oldBillNo = "";
$oldBillDate = "";
$oldPoNumber = "";
$oldVendorId = "";
$oldAmount = "";
$oldGstRate = "0";
$oldGstMode = "exclusive";
$oldWarranty = "";
$oldProcYear = date('Y');
$oldComponents = [];

function getComponentPlaceholder(string $type): string {
    return match (strtolower(trim($type))) {
        'cabinet'     => 'e.g. ATX Mid-Tower / Zebronics',
        'motherboard' => 'e.g. Biostar H510MH/E 2.0',
        'ram'         => 'e.g. 8GB DDR4 3200MHz',
        'ssd', 'hdd', 'nvme', 'storage' => 'e.g. 512GB NVMe / 1TB SATA',
        'processor', 'cpu' => 'e.g. Intel Core i5-11400',
        'smps', 'psu' => 'e.g. 450W / 550W PSU',
        'gpu'         => 'e.g. GT 710 2GB',
        'monitor'     => 'e.g. 21.5" FHD IPS / Dell',
        'keyboard'    => 'e.g. Wired USB QWERTY / Logitech',
        'mouse'       => 'e.g. Wired Optical USB / Logitech',
        default       => 'e.g. Spec / Make'
    };
}

/* ---------------- HANDLE CREATE ASSEMBLED PC ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_assembled_pc'])) {
    $parent_asset_id  = strtoupper(trim($_POST['parent_asset_id'] ?? ''));
    $item_master_id   = !empty($_POST['item_master_id']) ? (int)$_POST['item_master_id'] : null;
    $model_id         = !empty($_POST['model_id']) ? (int)$_POST['model_id'] : null;
    $bill_no          = trim($_POST['bill_no'] ?? '');
    $bill_date        = !empty($_POST['bill_date']) ? $_POST['bill_date'] : null;
    $po_number        = trim($_POST['po_number'] ?? '');
    $vendor_id        = !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null;
    $amount           = ($_POST['amount'] !== '' && $_POST['amount'] !== null) ? (float)$_POST['amount'] : null;
    $gst_rate         = in_array((string)($_POST['gst_rate'] ?? '0'), ['0', '5', '12', '18', '28'], true) ? (float)$_POST['gst_rate'] : 0.0;
    $gst_mode         = (($_POST['gst_mode'] ?? 'exclusive') === 'inclusive') ? 'inclusive' : 'exclusive';
    $warranty_upto    = !empty($_POST['warranty_upto']) ? $_POST['warranty_upto'] : null;
    $procurement_year = trim($_POST['procurement_year'] ?? '');

    $comp_types      = $_POST['component_type'] ?? [];
    $comp_specs      = $_POST['component_spec'] ?? [];
    $comp_serials    = $_POST['component_serial'] ?? [];
    $comp_warranties = $_POST['component_warranty'] ?? [];
    $comp_amounts    = $_POST['component_amount'] ?? [];
    $comp_share_mode = $_POST['component_share_mode'] ?? [];
    $comp_share_with = $_POST['component_share_with'] ?? [];

    $cleanComponents = [];

    for ($i = 0; $i < count($comp_types); $i++) {
        $type      = trim($comp_types[$i] ?? '');
        $spec      = trim($comp_specs[$i] ?? '');
        $serial    = strtoupper(trim($comp_serials[$i] ?? ''));
        $cWarr     = !empty($comp_warranties[$i]) ? $comp_warranties[$i] : null;
        $rawAmt    = trim((string)($comp_amounts[$i] ?? ''));
        $cAmount   = ($rawAmt !== '') ? (float)$rawAmt : null;
        $shareMode = in_array(($comp_share_mode[$i] ?? 'none'), ['none', 'both', 'serial', 'amount'], true)
            ? ($comp_share_mode[$i] ?? 'none')
            : 'none';
        $shareWith = ($shareMode !== 'none' && isset($comp_share_with[$i]) && $comp_share_with[$i] !== '')
            ? (int)$comp_share_with[$i]
            : null;

        $oldComponents[] = [
            'type'        => $type,
            'spec'        => $spec,
            'serial'      => $serial,
            'warranty'    => $cWarr,
            'amount'      => $rawAmt,
            'share_mode'  => $shareMode,
            'share_with'  => $shareWith,
            'placeholder' => getComponentPlaceholder($type)
        ];

        // Skip completely blank rows
        if ($type === '' && $serial === '' && $spec === '' && $rawAmt === '') {
            continue;
        }

        if ($type === '' || $serial === '') {
            $errorMsg = "Every active component row must have both a Component Type and a Serial Number.";
            break;
        }

        if ($cAmount !== null && $cAmount < 0) {
            $errorMsg = "Component amount cannot be negative.";
            break;
        }

        $cleanComponents[] = [
            'form_index' => $i,
            'type'       => $type,
            'spec'       => $spec !== '' ? $spec : null,
            'serial'     => $serial,
            'warranty'   => $cWarr,
            'amount'     => $cAmount,
            'share_mode' => $shareMode,
            'share_with' => $shareWith
        ];
    }

    if (empty($errorMsg)) {
        $filledWarranties = array_values(array_unique(array_filter(
            array_column($cleanComponents, 'warranty'),
            static fn($w) => !empty($w)
        )));
        if (count($filledWarranties) === 1) {
            $warranty_upto = $filledWarranties[0];
        } elseif (count($filledWarranties) > 1) {
            $warranty_upto = null;
        }
    }

    // Build lookup of clean components by original form row index
    $cleanByFormIdx = [];
    foreach ($cleanComponents as $idx => $c) {
        $cleanByFormIdx[$c['form_index']] = $idx;
    }

    // Sync shared serials and amounts between linked rows before validation
    if (empty($errorMsg)) {
        for ($a = 0; $a < count($cleanComponents); $a++) {
            $ca = $cleanComponents[$a];
            if ($ca['share_mode'] === 'none') {
                continue;
            }
            if ($ca['share_with'] === null || !isset($cleanByFormIdx[$ca['share_with']]) || $cleanByFormIdx[$ca['share_with']] === $a) {
                $errorMsg = "Please choose a valid target component to share with for '{$ca['type']}'.";
                break;
            }
            $targetCleanPos = $cleanByFormIdx[$ca['share_with']];

            if (in_array($ca['share_mode'], ['both', 'serial'], true)) {
                if ($ca['serial'] !== '') {
                    $cleanComponents[$targetCleanPos]['serial'] = $ca['serial'];
                } elseif ($cleanComponents[$targetCleanPos]['serial'] !== '') {
                    $cleanComponents[$a]['serial'] = $cleanComponents[$targetCleanPos]['serial'];
                }
            }

            if (in_array($ca['share_mode'], ['both', 'amount'], true)) {
                $cleanComponents[$targetCleanPos]['amount'] = null;
            }
        }
    }

    // Sum non-shared component amounts and check duplicate serials only among unlinked rows
    $compAmountSum = 0.0;
    $hasAnyCompAmount = false;
    $serialList = [];

    if (empty($errorMsg)) {
        $compCount = count($cleanComponents);
        for ($a = 0; $a < $compCount; $a++) {
            $ca = $cleanComponents[$a];
            if ($ca['amount'] !== null) {
                $hasAnyCompAmount = true;
                $compAmountSum += $ca['amount'];
            }
            $serialList[] = $ca['serial'];

            for ($b = $a + 1; $b < $compCount; $b++) {
                $cb = $cleanComponents[$b];
                if ($ca['serial'] === $cb['serial']) {
                    $aSharesSerial = in_array($ca['share_mode'], ['both', 'serial'], true)
                        && $ca['share_with'] === $cb['form_index'];
                    $bSharesSerial = in_array($cb['share_mode'], ['both', 'serial'], true)
                        && $cb['share_with'] === $ca['form_index'];
                    $sameShareGroup = ($ca['share_with'] !== null && $ca['share_with'] === $cb['share_with']);

                    if (!$aSharesSerial && !$bSharesSerial && !$sameShareGroup) {
                        $errorMsg = "Duplicate serial number '{$ca['serial']}' found. Link the sharing components first if they intentionally share a serial.";
                        break 2;
                    }
                }
            }
        }
    }

    // Compute final build amount from component sum or manual amount + GST setting
    if (empty($errorMsg)) {
        if ($hasAnyCompAmount) {
            $baseAmt = round($compAmountSum, 2);
            $amount = ($gst_rate > 0 && $gst_mode === 'exclusive')
                ? round($baseAmt * (1 + ($gst_rate / 100)), 2)
                : $baseAmt;
        } elseif ($amount !== null && $amount < 0) {
            $errorMsg = "Total build amount cannot be negative.";
        } elseif ($amount !== null && $gst_rate > 0 && $gst_mode === 'exclusive') {
            $amount = round($amount * (1 + ($gst_rate / 100)), 2);
        }
    }

    // Derive Parent Asset ID from Motherboard serial when present
    foreach ($cleanComponents as $comp) {
        if (strtolower($comp['type']) === 'motherboard' && $comp['serial'] !== '') {
            $parent_asset_id = $comp['serial'];
            break;
        }
    }

    // Preserve old values on validation failure
    $oldParentTag = $parent_asset_id;
    $oldItemId    = $item_master_id;
    $oldModelId   = $model_id;
    $oldBillNo    = $bill_no;
    $oldBillDate  = $bill_date;
    $oldPoNumber  = $po_number;
    $oldVendorId  = $vendor_id;
    $oldAmount    = $amount;
    $oldGstRate   = (string)(int)$gst_rate;
    $oldGstMode   = $gst_mode;
    $oldWarranty  = $warranty_upto;
    $oldProcYear  = $procurement_year;

    if (empty($errorMsg) && $parent_asset_id === '') {
        $errorMsg = "Parent Asset ID is required (enter a Motherboard serial number).";
    }

    if (empty($errorMsg) && empty($cleanComponents)) {
        $errorMsg = "Please enter at least one component with its serial number.";
    }

    if (empty($errorMsg) && !empty($bill_date) && $bill_date > date('Y-m-d')) {
        $errorMsg = "Bill date cannot be a future date.";
    }

    if (empty($errorMsg) && !empty($procurement_year) && !preg_match('/^\d{4}$/', $procurement_year)) {
        $errorMsg = "Procurement year must be a valid 4-digit year.";
    }

    // Check if Parent Asset ID already exists
    if (empty($errorMsg)) {
        $chkParent = $conn->prepare("SELECT id FROM assembled_pcs WHERE parent_asset_id = ? LIMIT 1");
        $chkParent->bind_param("s", $parent_asset_id);
        $chkParent->execute();
        $chkParent->store_result();
        if ($chkParent->num_rows > 0) {
            $errorMsg = "Parent Asset ID '$parent_asset_id' already exists.";
        }
        $chkParent->close();
    }

    // Check if any component serial already exists in database
    $uniqueSerials = array_values(array_unique($serialList));
    if (empty($errorMsg) && !empty($uniqueSerials)) {
        $placeholders = implode(',', array_fill(0, count($uniqueSerials), '?'));
        $typesStr = str_repeat('s', count($uniqueSerials));
        $chkSerial = $conn->prepare("SELECT serial_number FROM assembled_pc_components WHERE serial_number IN ($placeholders)");
        $chkSerial->bind_param($typesStr, ...$uniqueSerials);
        $chkSerial->execute();
        $resSerial = $chkSerial->get_result();
        if ($resSerial->num_rows > 0) {
            $existing = [];
            while ($r = $resSerial->fetch_assoc()) {
                $existing[] = $r['serial_number'];
            }
            $errorMsg = "Component serial number(s) already registered: " . implode(', ', $existing);
        }
        $chkSerial->close();
    }

    // Insert inside transaction
    if (empty($errorMsg)) {
        $conn->begin_transaction();
        try {
            $billNoVal   = $bill_no !== '' ? $bill_no : null;
            $poNumberVal = $po_number !== '' ? $po_number : null;
            $procYearVal = $procurement_year !== '' ? $procurement_year : null;

            $stmtParent = $conn->prepare("
                INSERT INTO assembled_pcs 
                (parent_asset_id, item_master_id, model_id, bill_no, bill_date, po_number, vendor_id, amount, warranty_upto, procurement_year, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'assembled', ?)
            ");
            $stmtParent->bind_param(
                "siisssidsii",
                $parent_asset_id,
                $item_master_id,
                $model_id,
                $billNoVal,
                $bill_date,
                $poNumberVal,
                $vendor_id,
                $amount,
                $warranty_upto,
                $procYearVal,
                $admin_id
            );
            $stmtParent->execute();
            $new_pc_id = $stmtParent->insert_id;
            $stmtParent->close();

            $stmtComp = $conn->prepare("
                INSERT INTO assembled_pc_components 
                (assembled_pc_id, component_type, component_spec, serial_number, warranty_upto, amount, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            foreach ($cleanComponents as $comp) {
                $stmtComp->bind_param(
                    "issssd",
                    $new_pc_id,
                    $comp['type'],
                    $comp['spec'],
                    $comp['serial'],
                    $comp['warranty'],
                    $comp['amount']
                );
                $stmtComp->execute();
            }
            $stmtComp->close();

            $conn->commit();
            notify("success", "Assembled PC '$parent_asset_id' saved with " . count($cleanComponents) . " components!");
            header("Location: assembled_pcs.php");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $errorMsg = "Database error while saving bundle: " . $e->getMessage();
        }
    }
}

/* ---------------- FETCH DROPDOWN & COUNT DATA ---------------- */
$totalSavedCount = 0;
$cntRes = $conn->query("SELECT COUNT(*) AS cnt FROM assembled_pcs");
if ($cntRes && ($cntRow = $cntRes->fetch_assoc())) {
    $totalSavedCount = (int)$cntRow['cnt'];
}

$computerItems = [];
$defaultItemId = "";
$itemRes = $conn->query("SELECT id, item_name FROM items_master WHERE status='Active' AND category='Computer' ORDER BY item_name ASC");
if ($itemRes) {
    while ($r = $itemRes->fetch_assoc()) {
        $computerItems[] = $r;
        if (stripos($r['item_name'], 'assembled') !== false && $defaultItemId === "") {
            $defaultItemId = $r['id'];
        }
    }
}
if ($oldItemId === "" && $defaultItemId !== "") {
    $oldItemId = $defaultItemId;
}

$modelsList = [];
$modelRes = $conn->query("
    SELECT id, item_id, model_name, processor, ram, storage_type, storage_size 
    FROM item_models 
    WHERE status='Active' 
    ORDER BY model_name ASC
");
if ($modelRes) {
    while ($r = $modelRes->fetch_assoc()) {
        $modelsList[] = $r;
    }
}

$vendorsList = [];
$vendorRes = $conn->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC");
if ($vendorRes) {
    while ($r = $vendorRes->fetch_assoc()) {
        $vendorsList[] = $r;
    }
}

$defaultRows = !empty($oldComponents) ? $oldComponents : [
    ['type' => 'Cabinet',     'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. ATX Mid-Tower / Zebronics'],
    ['type' => 'Motherboard', 'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. Biostar H510MH/E 2.0'],
    ['type' => 'RAM',         'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. 8GB DDR4 3200MHz'],
    ['type' => 'SSD',         'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. 512GB NVMe / 1TB SATA'],
    ['type' => 'Processor',   'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. Intel Core i5-11400'],
    ['type' => 'SMPS',        'spec' => '', 'serial' => '', 'warranty' => '', 'amount' => '', 'share_mode' => 'none', 'share_with' => null, 'placeholder' => 'e.g. 450W / 550W PSU'],
];

ob_start();
?>

<style>
/* Enterprise UI Local Overrides & Scaled Font Sizing */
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

.form-control-erp, .form-select-erp {
    font-size: 0.9rem !important;
    padding: 0.5rem 0.75rem;
    border-radius: 4px;
    border: 1px solid #cbd5e1;
    color: #1e293b;
    transition: all 0.15s ease-in-out;
}

.form-control-erp:focus, .form-select-erp:focus {
    border-color: var(--erp-navy, #173f63) !important;
    box-shadow: 0 0 0 3px rgba(23, 63, 99, 0.1) !important;
}

.form-control-erp[readonly] {
    background-color: #f1f5f9 !important;
    border-color: #e2e8f0;
    color: #102f4a;
}

.form-control-erp.form-control-sm, .form-select-erp.form-select-sm {
    font-size: 0.84rem !important;
    padding: 0.38rem 0.6rem;
}

.form-select-erp,
.form-select-erp.form-select-sm {
    padding-right: 1.85rem !important;
}

.form-control-erp::placeholder, .form-select-erp::placeholder {
    font-size: 0.72rem;
    text-transform: lowercase;
}

.input-group-text-erp {
    font-size: 0.9rem;
    background-color: #f8fafc;
    border: 1px solid #cbd5e1;
    color: #64748b;
    font-weight: 600;
}

.spec-hidden-col {
    display: none !important;
}

.btn-erp-primary {
    background-color: var(--erp-navy, #173f63);
    border-color: var(--erp-navy, #173f63);
    color: #ffffff;
    font-size: 0.85rem;
    font-weight: 600;
    padding: 0.55rem 1.5rem;
    border-radius: 4px;
    transition: all 0.15s ease;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
}

.btn-erp-primary:hover {
    background-color: var(--erp-navy-dark, #102f4a);
    border-color: var(--erp-navy-dark, #102f4a);
    color: #ffffff;
}

.btn-erp-outline {
    border: 1px solid var(--erp-navy, #173f63);
    background: #ffffff;
    color: var(--erp-navy, #173f63);
    font-size: 0.82rem;
    font-weight: 600;
    padding: 0.45rem 0.9rem;
    border-radius: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
}

.btn-erp-outline:hover {
    background: #edf3f8;
    color: var(--erp-navy-dark, #102f4a);
}

.btn-erp-cancel {
    border: 1px solid #c8d2db;
    background: #ffffff;
    color: #596b7a;
    font-size: 0.85rem;
    font-weight: 600;
    padding: 0.55rem 1.25rem;
    border-radius: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
}

.btn-erp-cancel:hover {
    background: #f5f7f9;
    color: #334451;
}
</style>

<div class="container-fluid mt-4 px-4">

    <!-- Page Header -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 pb-2 border-bottom">
        <div>
            <h4 class="fw-bold mb-1 text-dark" style="font-size: 1.25rem;">
                <i class="bi <?= $page_icon ?> me-2" style="color: var(--erp-navy, #173f63);"></i><?= htmlspecialchars($page_title) ?>
            </h4>
            <p class="text-muted mb-0" style="font-size: 0.85rem;">Register custom-built PCs under a Parent Asset ID with individual component serial numbers and amounts.</p>
        </div>
        <a href="assembled_pcs_list.php" class="btn btn-erp-outline">
            <i class="bi bi-list-ul me-1"></i>View All Assembled PCs
            <span class="badge bg-primary ms-2"><?= $totalSavedCount ?></span>
        </a>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-1 shadow-sm mb-4" style="font-size: 0.88rem;" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($errorMsg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <form method="POST" autocomplete="off" id="assembledPcForm">

        <!-- Section 1: Parent Asset & Model Classification -->
        <div class="card stock-form-card shadow-sm mb-4">
            <div class="stock-card-header d-flex justify-content-between align-items-center">
                <span class="stock-card-title"><i class="bi bi-motherboard me-2"></i>1. Parent Asset &amp; Model Details</span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Parent Asset ID (Motherboard S/N) <span class="text-danger">*</span></label>
                        <input type="text"
                               name="parent_asset_id"
                               id="parentAssetIdInput"
                               class="form-control form-control-erp text-uppercase fw-bold"
                               placeholder="auto-filled from motherboard serial number"
                               value="<?= htmlspecialchars($oldParentTag) ?>"
                               readonly
                               required>
                        <div class="form-text text-muted" style="font-size: 0.72rem;">Synced automatically from Motherboard serial number.</div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Catalog Item</label>
                        <select name="item_master_id" id="asmItemSelect" class="form-select form-select-erp">
                            <option value="">Select Catalog Item...</option>
                            <?php foreach ($computerItems as $item): ?>
                                <option value="<?= $item['id'] ?>" <?= ((string)$item['id'] === (string)$oldItemId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($item['item_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Model / Variant</label>
                        <select name="model_id" id="asmModelSelect" class="form-select form-select-erp">
                            <option value="">Select Model...</option>
                            <?php foreach ($modelsList as $m): 
                                $specSummary = trim(implode(' | ', array_filter([
                                    $m['processor'],
                                    $m['ram'],
                                    trim(($m['storage_size'] ?? '') . ' ' . ($m['storage_type'] ?? ''))
                                ])));
                            ?>
                                <option value="<?= $m['id'] ?>" 
                                        data-item="<?= $m['item_id'] ?>" 
                                        data-specs="<?= htmlspecialchars($specSummary) ?>"
                                        <?= ((string)$m['id'] === (string)$oldModelId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($m['model_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="modelSpecPreview" class="form-text text-primary fw-medium" style="font-size: 0.72rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Section 2: Bundled Component Serial Numbers -->
        <div class="card stock-form-card shadow-sm mb-4">
            <div class="stock-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="stock-card-title"><i class="bi bi-cpu me-2"></i>2. Bundled Component Serial Numbers <span class="text-danger">*</span></span>
                <div class="d-flex flex-wrap align-items-center gap-1">
                    <button type="button"
                            id="toggleSpecColBtn"
                            class="btn btn-outline-secondary btn-sm"
                            onclick="toggleSpecColumn()"
                            style="font-size: 0.75rem;"
                            title="Show or hide the optional Spec / Make column">
                        <i class="bi bi-sliders me-1"></i> <span id="toggleSpecBtnText">Show Spec / Make</span>
                    </button>
                    <button type="button"
                            id="applyAllWarrantyBtn"
                            class="btn btn-outline-success btn-sm d-none"
                            onclick="applyFirstWarrantyToAll()"
                            style="font-size: 0.75rem;"
                            title="Copy the first component's warranty date to all components">
                        <i class="bi bi-calendar-check me-1"></i> Same Warranty for All (<span id="firstWarrantyPreview"></span>)
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm" onclick="addComponentRow('RAM', 'e.g. 8GB DDR4 3200MHz')" style="font-size: 0.75rem;">
                        <i class="bi bi-memory me-1"></i> + Add RAM
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm" onclick="addComponentRow('SSD', 'e.g. 512GB NVMe / 1TB SATA')" style="font-size: 0.75rem;">
                        <i class="bi bi-hdd me-1"></i> + Add Storage (SSD/HDD)
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="addComponentRow('', 'e.g. 1TB HDD / GT 710 2GB')" style="font-size: 0.75rem;">
                        <i class="bi bi-plus-circle me-1"></i> + Add Part
                    </button>
                </div>
            </div>
            <div class="card-body p-4">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 bg-white border rounded-1" id="componentsTable">
                        <thead class="table-light">
                            <tr style="font-size: 0.72rem;" class="text-uppercase text-secondary">
                                <th class="col-comp-type" style="width: 17%;">Component Type <span class="text-danger">*</span></th>
                                <th class="col-comp-spec spec-hidden-col" style="width: 17%;">Spec / Make</th>
                                <th class="col-comp-serial" style="width: 23%;">Serial Number <span class="text-danger">*</span></th>
                                <th class="col-comp-share" style="width: 25%;">Share With</th>
                                <th class="col-comp-warranty" style="width: 13%;">Warranty Upto</th>
                                <th class="col-comp-amount" style="width: 15%;">Amount (₹)</th>
                                <th class="col-comp-action text-center" style="width: 7%;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="componentRowsBody">
                            <?php foreach ($defaultRows as $rowIdx => $row): 
                                $rowPlaceholder = $row['placeholder'] ?? getComponentPlaceholder($row['type'] ?? '');
                                $rowShareMode   = $row['share_mode'] ?? 'none';
                                $rowShareWith   = $row['share_with'] ?? null;
                            ?>
                                <tr class="comp-row" data-row-index="<?= (int)$rowIdx ?>" data-saved-share-with="<?= $rowShareWith !== null ? (int)$rowShareWith : '' ?>">
                                    <td>
                                        <input type="text" name="component_type[]" class="form-control form-control-erp form-control-sm comp-type-input" list="componentTypeOptions" value="<?= htmlspecialchars($row['type']) ?>" placeholder="e.g. RAM or SSD" required>
                                    </td>
                                    <td class="comp-spec-cell spec-hidden-col">
                                        <input type="text" name="component_spec[]" class="form-control form-control-erp form-control-sm comp-spec-input" value="<?= htmlspecialchars($row['spec']) ?>" placeholder="<?= htmlspecialchars($rowPlaceholder) ?>">
                                    </td>
                                    <td>
                                        <input type="text" name="component_serial[]" class="form-control form-control-erp form-control-sm text-uppercase" value="<?= htmlspecialchars($row['serial']) ?>" required>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <select name="component_share_mode[]" class="form-select form-select-erp form-select-sm comp-share-mode" style="min-width: 112px; max-width: 118px;">
                                                <option value="none" <?= $rowShareMode === 'none' ? 'selected' : '' ?>>No Share</option>
                                                <option value="both" <?= $rowShareMode === 'both' ? 'selected' : '' ?>>S/N + Amt</option>
                                                <option value="serial" <?= $rowShareMode === 'serial' ? 'selected' : '' ?>>S/N Only</option>
                                                <option value="amount" <?= $rowShareMode === 'amount' ? 'selected' : '' ?>>Amt Only</option>
                                            </select>
                                            <select name="component_share_with[]" class="form-select form-select-erp form-select-sm comp-share-with" <?= $rowShareMode === 'none' ? 'disabled' : '' ?>>
                                                <option value="">Select row...</option>
                                            </select>
                                        </div>
                                    </td>
                                    <td>
                                        <input type="date" name="component_warranty[]" class="form-control form-control-erp form-control-sm comp-warranty-input" value="<?= htmlspecialchars($row['warranty'] ?? '') ?>">
                                    </td>
                                    <td>
                                        <input type="number" step="0.01" min="0" name="component_amount[]" class="form-control form-control-erp form-control-sm comp-amount-input" value="<?= htmlspecialchars((string)($row['amount'] ?? '')) ?>" placeholder="0.00">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="removeComponentRow(this)" title="Remove Row">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Section 3: Purchase & Billing Details -->
        <div class="card stock-form-card shadow-sm mb-4">
            <div class="stock-card-header">
                <span class="stock-card-title"><i class="bi bi-file-earmark-text me-2"></i>3. Invoice &amp; Vendor Information</span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Bill No</label>
                        <input type="text" name="bill_no" class="form-control form-control-erp" value="<?= htmlspecialchars($oldBillNo) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Bill Date</label>
                        <input type="date" name="bill_date" class="form-control form-control-erp" value="<?= htmlspecialchars($oldBillDate) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">PO Number</label>
                        <input type="text" name="po_number" class="form-control form-control-erp" value="<?= htmlspecialchars($oldPoNumber) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Vendor</label>
                        <select name="vendor_id" class="form-select form-select-erp">
                            <option value="">Select Vendor...</option>
                            <?php foreach ($vendorsList as $v): ?>
                                <option value="<?= $v['id'] ?>" <?= ((string)$v['id'] === (string)$oldVendorId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($v['vendor_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">GST Slab &amp; Calculation Mode</label>
                        <div class="input-group">
                            <select name="gst_rate" id="gstRateSelect" class="form-select form-select-erp">
                                <?php foreach (['0', '5', '12', '18', '28'] as $rate): ?>
                                    <option value="<?= $rate ?>" <?= ($oldGstRate === $rate) ? 'selected' : '' ?>>
                                        <?= $rate === '0' ? 'No GST (0%)' : "GST {$rate}%" ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <select name="gst_mode" id="gstModeSelect" class="form-select form-select-erp">
                                <option value="exclusive" <?= ($oldGstMode === 'exclusive') ? 'selected' : '' ?>>+ GST (Exclusive)</option>
                                <option value="inclusive" <?= ($oldGstMode === 'inclusive') ? 'selected' : '' ?>>Inclusive</option>
                            </select>
                        </div>
                        <div id="gstSummaryText" class="form-text text-muted" style="font-size: 0.72rem;">Subtotal: ₹0.00 | GST: ₹0.00</div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Total Build Amount</label>
                        <div class="input-group">
                            <span class="input-group-text input-group-text-erp">₹</span>
                            <input type="number" step="0.01" min="0" name="amount" id="totalBuildAmountInput" class="form-control form-control-erp border-start-0" value="<?= htmlspecialchars((string)$oldAmount) ?>">
                        </div>
                        <div id="buildAmountHint" class="form-text text-muted" style="font-size: 0.72rem;">Enter directly or let component amounts auto-calculate.</div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Bundle Warranty Upto</label>
                        <input type="date" name="warranty_upto" id="bundleWarrantyInput" class="form-control form-control-erp" value="<?= htmlspecialchars($oldWarranty) ?>">
                        <div id="bundleWarrantyHint" class="form-text text-muted" style="font-size: 0.72rem;">Auto-updates when all component warranties match; locks if they differ.</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Section 4: Procurement Year -->
        <div class="card stock-form-card shadow-sm mb-4">
            <div class="stock-card-header">
                <span class="stock-card-title"><i class="bi bi-calendar-event me-2"></i>4. Procurement Year</span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Procurement Year</label>
                        <select name="procurement_year" class="form-select form-select-erp">
                            <?php for ($y = (int)date('Y'); $y >= 2000; $y--): ?>
                                <option value="<?= $y ?>" <?= ((string)$y === (string)$oldProcYear) ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endfor; ?>
                        </select>
                        <div class="form-text text-muted" style="font-size: 0.75rem;">Select the year of procurement.</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Submit Button Area -->
        <div class="d-flex justify-content-end gap-2 mb-5">
            <a href="assembled_pcs_list.php" class="btn btn-erp-cancel shadow-sm">View Registry</a>
            <button type="submit" name="save_assembled_pc" class="btn btn-erp-primary shadow-sm">
                <i class="bi bi-check2-circle me-1"></i> Save Assembled PC
            </button>
        </div>

    </form>

</div>

<!-- Shared Component Datalist -->
<datalist id="componentTypeOptions">
    <option value="Cabinet">
    <option value="Motherboard">
    <option value="RAM">
    <option value="SSD">
    <option value="HDD">
    <option value="NVMe">
    <option value="Processor">
    <option value="SMPS">
    <option value="GPU">
    <option value="Cooling Fan">
    <option value="Monitor">
    <option value="Keyboard">
    <option value="Mouse">
</datalist>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<?php if (isset($_SESSION['swal_msg'])): 
    $type = ($_SESSION['swal_type'] ?? 'info') === 'danger' ? 'error' : ($_SESSION['swal_type'] ?? 'info');
    $msg  = $_SESSION['swal_msg'];
    unset($_SESSION['swal_type'], $_SESSION['swal_msg']);
?>
<script>
    Swal.fire({
        icon: <?= json_encode($type) ?>,
        title: <?= json_encode($type === "success" ? "Done!" : "Notice") ?>,
        text: <?= json_encode($msg) ?>,
        timer: 3000,
        showConfirmButton: false
    });
</script>
<?php endif; ?>

<script>
const asmItemSelect         = document.getElementById('asmItemSelect');
const asmModelSelect        = document.getElementById('asmModelSelect');
const specPreview           = document.getElementById('modelSpecPreview');
const parentAssetInput      = document.getElementById('parentAssetIdInput');
const componentBody         = document.getElementById('componentRowsBody');
const applyAllWarrantyBtn   = document.getElementById('applyAllWarrantyBtn');
const firstWarrantyPreview  = document.getElementById('firstWarrantyPreview');
const bundleWarrantyInput = document.getElementById('bundleWarrantyInput');
const bundleWarrantyHint  = document.getElementById('bundleWarrantyHint');
const toggleSpecBtnText     = document.getElementById('toggleSpecBtnText');
const gstRateSelect         = document.getElementById('gstRateSelect');
const gstModeSelect         = document.getElementById('gstModeSelect');
const gstSummaryText        = document.getElementById('gstSummaryText');
const totalBuildAmountInput = document.getElementById('totalBuildAmountInput');
const buildAmountHint       = document.getElementById('buildAmountHint');

let isSpecColumnVisible = false;
let manualBaseAmount = null;
let nextRowIndex = <?= count($defaultRows) ?>;

function getPlaceholderForType(type) {
    const key = String(type || '').trim().toLowerCase();
    const map = {
        'cabinet':     'e.g. ATX Mid-Tower / Zebronics',
        'motherboard': 'e.g. Biostar H510MH/E 2.0',
        'ram':         'e.g. 8GB DDR4 3200MHz',
        'ssd':         'e.g. 512GB NVMe / 1TB SATA',
        'hdd':         'e.g. 1TB SATA 7200RPM',
        'nvme':        'e.g. 512GB PCIe Gen3 NVMe',
        'storage':     'e.g. 512GB NVMe / 1TB SATA',
        'processor':   'e.g. Intel Core i5-11400',
        'cpu':         'e.g. Intel Core i5-11400',
        'smps':        'e.g. 450W / 550W PSU',
        'psu':         'e.g. 450W / 550W PSU',
        'gpu':         'e.g. GT 710 2GB',
        'monitor':     'e.g. 21.5" FHD IPS / Dell',
        'keyboard':    'e.g. Wired USB QWERTY / Logitech',
        'mouse':       'e.g. Wired Optical USB / Logitech'
    };
    return map[key] || 'e.g. Spec / Make';
}

function applySpecColumnVisibility() {
    const headers = document.querySelectorAll('#componentsTable .col-comp-spec');
    const cells   = document.querySelectorAll('#componentsTable .comp-spec-cell');

    headers.forEach((el) => el.classList.toggle('spec-hidden-col', !isSpecColumnVisible));
    cells.forEach((el) => el.classList.toggle('spec-hidden-col', !isSpecColumnVisible));

    const typeTh   = document.querySelector('#componentsTable .col-comp-type');
    const serialTh = document.querySelector('#componentsTable .col-comp-serial');
    const shareTh  = document.querySelector('#componentsTable .col-comp-share');
    const warrTh   = document.querySelector('#componentsTable .col-comp-warranty');
    const amtTh    = document.querySelector('#componentsTable .col-comp-amount');
    const actTh    = document.querySelector('#componentsTable .col-comp-action');

    if (isSpecColumnVisible) {
        if (typeTh)   typeTh.style.width   = '15%';
        if (serialTh) serialTh.style.width = '20%';
        if (shareTh)  shareTh.style.width  = '22%';
        if (warrTh)   warrTh.style.width   = '12%';
        if (amtTh)    amtTh.style.width    = '13%';
        if (actTh)    actTh.style.width    = '6%';
        if (toggleSpecBtnText) toggleSpecBtnText.textContent = 'Hide Spec / Make';
    } else {
        if (typeTh)   typeTh.style.width   = '17%';
        if (serialTh) serialTh.style.width = '23%';
        if (shareTh)  shareTh.style.width  = '25%';
        if (warrTh)   warrTh.style.width   = '13%';
        if (amtTh)    amtTh.style.width    = '15%';
        if (actTh)    actTh.style.width    = '7%';
        if (toggleSpecBtnText) toggleSpecBtnText.textContent = 'Show Spec / Make';
    }
}

function toggleSpecColumn() {
    isSpecColumnVisible = !isSpecColumnVisible;
    applySpecColumnVisibility();
}

function refreshShareDropdowns(changedEl = null) {
    if (!componentBody) return;
    const rows = Array.from(componentBody.querySelectorAll('tr.comp-row'));

    // If a row's share mode was just set to 'none', reset its target immediately
    if (changedEl && changedEl.classList.contains('comp-share-mode') && changedEl.value === 'none') {
        const ownerRow = changedEl.closest('tr.comp-row');
        const targetSel = ownerRow?.querySelector('select.comp-share-with');
        if (targetSel) {
            targetSel.value = '';
            ownerRow.removeAttribute('data-saved-share-with');
        }
    }

    // Prevent two-way circular share links between the same pair of rows
    if (changedEl && (changedEl.classList.contains('comp-share-mode') || changedEl.classList.contains('comp-share-with'))) {
        const sourceRow = changedEl.closest('tr.comp-row');
        const srcIdx = sourceRow?.getAttribute('data-row-index');
        const srcMode = sourceRow?.querySelector('select.comp-share-mode')?.value || 'none';
        const srcTarget = sourceRow?.querySelector('select.comp-share-with')?.value || '';

        if (srcIdx && srcMode !== 'none' && srcTarget !== '') {
            rows.forEach((otherRow) => {
                const otherIdx = otherRow.getAttribute('data-row-index');
                if (otherIdx === srcTarget) {
                    const otherModeSel = otherRow.querySelector('select.comp-share-mode');
                    const otherTargetSel = otherRow.querySelector('select.comp-share-with');
                    if (otherTargetSel && otherTargetSel.value === srcIdx && otherModeSel && otherModeSel.value !== 'none') {
                        otherModeSel.value = 'none';
                        otherTargetSel.value = '';
                        otherTargetSel.disabled = true;
                    }
                }
            });
        }
    }

    const rowDescriptors = rows.map((row, pos) => {
        const idx = row.getAttribute('data-row-index');
        const typeLabel = (row.querySelector('input[name="component_type[]"]')?.value || '').trim();
        const serialVal = (row.querySelector('input[name="component_serial[]"]')?.value || '').trim().toUpperCase();
        const label = `#${pos + 1} ${typeLabel || 'Part'}${serialVal ? ' (' + serialVal + ')' : ''}`;
        return { idx, label, row };
    });

    const rowMap = new Map(rowDescriptors.map((d) => [String(d.idx), d.row]));

    const lockedAmountTargets = new Set();
    const serialSyncLinks = [];

    rows.forEach((row) => {
        const currentIdx = row.getAttribute('data-row-index');
        const modeSelect = row.querySelector('select.comp-share-mode');
        const targetSelect = row.querySelector('select.comp-share-with');
        if (!modeSelect || !targetSelect) return;

        const mode = modeSelect.value;
        if (mode === 'none') {
            targetSelect.value = '';
            targetSelect.disabled = true;
            row.removeAttribute('data-saved-share-with');
        } else {
            targetSelect.disabled = false;
        }

        let desiredTarget = (mode === 'none')
            ? ''
            : (targetSelect.value || row.getAttribute('data-saved-share-with') || '');
        row.removeAttribute('data-saved-share-with');

        // Clear stale target reference if the target row was deleted
        const validTargetExists = desiredTarget !== '' && rowDescriptors.some(
            (d) => d.idx !== currentIdx && String(d.idx) === String(desiredTarget)
        );
        if (!validTargetExists) {
            desiredTarget = '';
        }

        targetSelect.innerHTML = '<option value="">Select row...</option>';
        rowDescriptors.forEach((desc) => {
            if (desc.idx === currentIdx) return;
            const opt = document.createElement('option');
            opt.value = desc.idx;
            opt.textContent = desc.label;
            if (String(desc.idx) === String(desiredTarget)) {
                opt.selected = true;
            }
            targetSelect.appendChild(opt);
        });

        const chosenTargetIdx = mode !== 'none' ? targetSelect.value : '';
        if (chosenTargetIdx && rowMap.has(String(chosenTargetIdx))) {
            const targetRow = rowMap.get(String(chosenTargetIdx));
            if (mode === 'both' || mode === 'amount') {
                lockedAmountTargets.add(targetRow);
            }
            if (mode === 'both' || mode === 'serial') {
                serialSyncLinks.push({ sourceRow: row, targetRow, mode });
            }
        }
    });

    // Apply serial auto-sync from source component to shared target component
    serialSyncLinks.forEach(({ sourceRow, targetRow }) => {
        const srcSerialInput = sourceRow.querySelector('input[name="component_serial[]"]');
        const tgtSerialInput = targetRow.querySelector('input[name="component_serial[]"]');
        if (!srcSerialInput || !tgtSerialInput) return;

        const srcSerial = srcSerialInput.value.trim().toUpperCase();
        const tgtSerial = tgtSerialInput.value.trim().toUpperCase();

        if (srcSerial !== '') {
            tgtSerialInput.value = srcSerial;
            tgtSerialInput.readOnly = true;
            tgtSerialInput.title = 'Auto-synced from shared component serial number';
        } else if (tgtSerial !== '') {
            srcSerialInput.value = tgtSerial;
            srcSerialInput.readOnly = true;
            srcSerialInput.title = 'Auto-synced from shared component serial number';
        } else {
            tgtSerialInput.readOnly = false;
            tgtSerialInput.title = '';
        }
    });

    // Unlock serial inputs that are no longer shared targets
    const activeSerialTargets = new Set(serialSyncLinks.map((x) => x.targetRow));
    rows.forEach((row) => {
        if (!activeSerialTargets.has(row)) {
            const serialInput = row.querySelector('input[name="component_serial[]"]');
            if (serialInput) {
                serialInput.readOnly = false;
                serialInput.title = '';
            }
        }
    });

    // Lock amount on shared target rows so the source row holds the amount
    rows.forEach((row) => {
        const amtInput = row.querySelector('input.comp-amount-input');
        if (!amtInput) return;
        if (lockedAmountTargets.has(row)) {
            amtInput.disabled = true;
            amtInput.value = '';
            amtInput.placeholder = 'Shared';
        } else {
            amtInput.disabled = false;
            amtInput.placeholder = '0.00';
        }
    });
}

function getFirstComponentWarranty() {
    if (!componentBody) return '';
    const firstWarrantyInput = componentBody.querySelector('input[name="component_warranty[]"]');
    return firstWarrantyInput ? firstWarrantyInput.value : '';
}

function updateSameWarrantyOption() {
    if (!applyAllWarrantyBtn || !firstWarrantyPreview) return;
    const firstVal = getFirstComponentWarranty();
    if (firstVal) {
        firstWarrantyPreview.textContent = firstVal;
        applyAllWarrantyBtn.classList.remove('d-none');
    } else {
        firstWarrantyPreview.textContent = '';
        applyAllWarrantyBtn.classList.add('d-none');
    }
}

function applyFirstWarrantyToAll() {
    const firstVal = getFirstComponentWarranty();
    if (!firstVal || !componentBody) return;

    componentBody.querySelectorAll('input[name="component_warranty[]"]').forEach((input) => {
        input.value = firstVal;
    });
    updateSameWarrantyOption();
    syncBundleWarrantyFromComponents();
}

function syncBundleWarrantyFromComponents() {
    if (!componentBody || !bundleWarrantyInput) return;

    const dates = Array.from(componentBody.querySelectorAll('input[name="component_warranty[]"]'))
        .map((el) => String(el.value || '').trim())
        .filter((val) => val !== '');

    if (dates.length === 0) {
        bundleWarrantyInput.readOnly = false;
        if (bundleWarrantyHint) {
            bundleWarrantyHint.textContent = 'Auto-updates when all component warranties match; locks if they differ.';
        }
        return;
    }

    const uniqueDates = Array.from(new Set(dates));

    if (uniqueDates.length === 1) {
        bundleWarrantyInput.readOnly = false;
        bundleWarrantyInput.value = uniqueDates[0];
        if (bundleWarrantyHint) {
            bundleWarrantyHint.textContent = `Synced from matching component warranty (${uniqueDates[0]}).`;
        }
    } else {
        bundleWarrantyInput.readOnly = true;
        bundleWarrantyInput.value = '';
        if (bundleWarrantyHint) {
            bundleWarrantyHint.textContent = 'Locked because component warranties differ.';
        }
    }
}

function syncAmountsAndGst() {
    if (!componentBody || !totalBuildAmountInput) return;

    const rate = parseFloat(gstRateSelect?.value || '0') || 0;
    const mode = gstModeSelect?.value || 'exclusive';

    let hasAnyCompAmount = false;
    let compSum = 0;

    componentBody.querySelectorAll('tr.comp-row').forEach((row) => {
        const input = row.querySelector('input[name="component_amount[]"]');
        if (!input || input.disabled) return;
        const raw = String(input.value || '').trim();
        if (raw !== '') {
            const num = parseFloat(raw);
            if (!Number.isNaN(num)) {
                hasAnyCompAmount = true;
                compSum += num;
            }
        }
    });

    if (hasAnyCompAmount) {
        totalBuildAmountInput.readOnly = true;
        if (mode === 'inclusive') {
            const totalInc = compSum;
            const baseSub  = rate > 0 ? totalInc / (1 + rate / 100) : totalInc;
            const gstAmt   = totalInc - baseSub;
            totalBuildAmountInput.value = totalInc.toFixed(2);
            if (gstSummaryText) {
                gstSummaryText.textContent = `Base: ₹${baseSub.toFixed(2)} | GST (${rate}%): ₹${gstAmt.toFixed(2)}`;
            }
            if (buildAmountHint) {
                buildAmountHint.textContent = 'Auto-summed from components (GST inclusive).';
            }
        } else {
            const baseSub  = compSum;
            const gstAmt   = baseSub * (rate / 100);
            const totalInc = baseSub + gstAmt;
            totalBuildAmountInput.value = totalInc.toFixed(2);
            if (gstSummaryText) {
                gstSummaryText.textContent = `Subtotal: ₹${baseSub.toFixed(2)} | GST (${rate}%): ₹${gstAmt.toFixed(2)}`;
            }
            if (buildAmountHint) {
                buildAmountHint.textContent = rate > 0
                    ? `Auto-summed ₹${baseSub.toFixed(2)} + ${rate}% GST.`
                    : 'Auto-summed from component amounts.';
            }
        }
    } else {
        totalBuildAmountInput.readOnly = false;
        const enteredVal = parseFloat(String(totalBuildAmountInput.value || '').trim());
        if (!Number.isNaN(enteredVal) && enteredVal > 0) {
            if (manualBaseAmount === null) {
                manualBaseAmount = enteredVal;
            }
            if (mode === 'inclusive') {
                const baseSub = rate > 0 ? enteredVal / (1 + rate / 100) : enteredVal;
                const gstAmt  = enteredVal - baseSub;
                if (gstSummaryText) {
                    gstSummaryText.textContent = `Base: ₹${baseSub.toFixed(2)} | GST (${rate}%): ₹${gstAmt.toFixed(2)}`;
                }
            } else {
                const baseSub = manualBaseAmount;
                const gstAmt  = baseSub * (rate / 100);
                const finalVal = baseSub + gstAmt;
                totalBuildAmountInput.value = finalVal.toFixed(2);
                if (gstSummaryText) {
                    gstSummaryText.textContent = `Subtotal: ₹${baseSub.toFixed(2)} | GST (${rate}%): ₹${gstAmt.toFixed(2)}`;
                }
            }
        } else {
            manualBaseAmount = null;
            if (gstSummaryText) {
                gstSummaryText.textContent = 'Subtotal: ₹0.00 | GST: ₹0.00';
            }
        }
        if (buildAmountHint) {
            buildAmountHint.textContent = 'Enter directly or let component amounts auto-calculate.';
        }
    }
}

function syncParentAssetFromMotherboard() {
    if (!parentAssetInput || !componentBody) return;

    const rows = componentBody.querySelectorAll('tr.comp-row');
    let mbSerial = '';

    for (const row of rows) {
        const typeVal   = (row.querySelector('input[name="component_type[]"]')?.value || '').trim().toLowerCase();
        const serialVal = (row.querySelector('input[name="component_serial[]"]')?.value || '').trim().toUpperCase();

        if (typeVal === 'motherboard' && serialVal !== '') {
            mbSerial = serialVal;
            break;
        }
    }

    parentAssetInput.value = mbSerial;
}

function filterAsmModels() {
    const selectedItem = asmItemSelect.value;
    const currentModel = asmModelSelect.value;
    let currentStillVisible = false;

    for (const opt of asmModelSelect.options) {
        if (opt.value === '') {
            opt.style.display = 'block';
            continue;
        }
        if (!selectedItem || opt.dataset.item === selectedItem) {
            opt.style.display = 'block';
            if (opt.value === currentModel) currentStillVisible = true;
        } else {
            opt.style.display = 'none';
        }
    }

    if (!currentStillVisible) {
        asmModelSelect.value = '';
    }
    updateModelSpecPreview();
}

function updateModelSpecPreview() {
    const opt = asmModelSelect.options[asmModelSelect.selectedIndex];
    if (opt && opt.value && opt.dataset.specs) {
        specPreview.textContent = 'Specs: ' + opt.dataset.specs;
    } else {
        specPreview.textContent = '';
    }
}

function addComponentRow(defaultType = '', specPlaceholder = '') {
    const resolvedPlaceholder = specPlaceholder || getPlaceholderForType(defaultType);
    const hiddenCls = isSpecColumnVisible ? '' : ' spec-hidden-col';
    const rowIdx = nextRowIndex++;
    const tbody = document.getElementById('componentRowsBody');
    const tr = document.createElement('tr');
    tr.className = 'comp-row';
    tr.setAttribute('data-row-index', String(rowIdx));
    tr.innerHTML = `
        <td>
            <input type="text" name="component_type[]" class="form-control form-control-erp form-control-sm comp-type-input" list="componentTypeOptions" value="${escapeHtml(defaultType)}" placeholder="e.g. RAM or SSD" required>
        </td>
        <td class="comp-spec-cell${hiddenCls}">
            <input type="text" name="component_spec[]" class="form-control form-control-erp form-control-sm comp-spec-input" placeholder="${escapeHtml(resolvedPlaceholder)}">
        </td>
        <td>
            <input type="text" name="component_serial[]" class="form-control form-control-erp form-control-sm text-uppercase" required>
        </td>
        <td>
            <div class="d-flex gap-1">
                <select name="component_share_mode[]" class="form-select form-select-erp form-select-sm comp-share-mode" style="min-width: 112px; max-width: 118px;">
                    <option value="none" selected>No Share</option>
                    <option value="both">S/N + Amt</option>
                    <option value="serial">S/N Only</option>
                    <option value="amount">Amt Only</option>
                </select>
                <select name="component_share_with[]" class="form-select form-select-erp form-select-sm comp-share-with" disabled>
                    <option value="">Select row...</option>
                </select>
            </div>
        </td>
        <td>
            <input type="date" name="component_warranty[]" class="form-control form-control-erp form-control-sm comp-warranty-input">
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="component_amount[]" class="form-control form-control-erp form-control-sm comp-amount-input" placeholder="0.00">
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="removeComponentRow(this)" title="Remove Row">
                <i class="bi bi-trash"></i>
            </button>
        </td>
    `;
    tbody.appendChild(tr);
    refreshShareDropdowns();

    const targetInput = defaultType ? tr.querySelector('input[name="component_serial[]"]') : tr.querySelector('input[name="component_type[]"]');
    if (targetInput) targetInput.focus();
}

function removeComponentRow(btn) {
    const tbody = document.getElementById('componentRowsBody');
    if (tbody.querySelectorAll('.comp-row').length <= 1) {
        return;
    }
    btn.closest('tr').remove();
    refreshShareDropdowns();
    syncParentAssetFromMotherboard();
    updateSameWarrantyOption();
    syncBundleWarrantyFromComponents();
    syncAmountsAndGst();
}

function escapeHtml(str) {
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

document.addEventListener('DOMContentLoaded', () => {
    const hasExistingSpec = Array.from(document.querySelectorAll('input[name="component_spec[]"]'))
        .some((el) => String(el.value || '').trim() !== '');
    if (hasExistingSpec) {
        isSpecColumnVisible = true;
    }
    applySpecColumnVisibility();

    refreshShareDropdowns();
    filterAsmModels();
    syncParentAssetFromMotherboard();
    updateSameWarrantyOption();
    syncBundleWarrantyFromComponents();
    syncAmountsAndGst();
    

    asmItemSelect.addEventListener('change', filterAsmModels);
    asmModelSelect.addEventListener('change', updateModelSpecPreview);

    gstRateSelect?.addEventListener('change', syncAmountsAndGst);
    gstModeSelect?.addEventListener('change', () => {
        manualBaseAmount = null;
        syncAmountsAndGst();
    });

    totalBuildAmountInput?.addEventListener('input', () => {
        if (!totalBuildAmountInput.readOnly) {
            const v = parseFloat(String(totalBuildAmountInput.value || '').trim());
            const rate = parseFloat(gstRateSelect?.value || '0') || 0;
            const mode = gstModeSelect?.value || 'exclusive';
            if (!Number.isNaN(v) && v > 0 && gstSummaryText) {
                if (mode === 'inclusive') {
                    const baseSub = rate > 0 ? v / (1 + rate / 100) : v;
                    gstSummaryText.textContent = `Base: ₹${baseSub.toFixed(2)} | GST (${rate}%): ₹${(v - baseSub).toFixed(2)}`;
                } else {
                    const gstAmt = v * (rate / 100);
                    gstSummaryText.textContent = `Subtotal: ₹${v.toFixed(2)} | GST (${rate}%): ₹${gstAmt.toFixed(2)}`;
                }
            } else if (gstSummaryText) {
                gstSummaryText.textContent = 'Subtotal: ₹0.00 | GST: ₹0.00';
            }
        }
    });

    totalBuildAmountInput?.addEventListener('change', () => {
        if (!totalBuildAmountInput.readOnly) {
            const v = parseFloat(String(totalBuildAmountInput.value || '').trim());
            manualBaseAmount = Number.isNaN(v) ? null : v;
            syncAmountsAndGst();
        }
    });

    componentBody.addEventListener('input', function (e) {
        if (!e.target) return;
        if (e.target.classList.contains('comp-type-input')) {
            const row = e.target.closest('tr');
            const specInput = row ? row.querySelector('.comp-spec-input') : null;
            if (specInput) {
                specInput.placeholder = getPlaceholderForType(e.target.value);
            }
            refreshShareDropdowns(e.target);
        }
        if (e.target.matches('input[name="component_serial[]"], input[name="component_type[]"]')) {
            refreshShareDropdowns(e.target);
            syncParentAssetFromMotherboard();
        }
        if (e.target.matches('input[name="component_warranty[]"]')) {
            updateSameWarrantyOption();
            syncBundleWarrantyFromComponents();
        }
        if (e.target.matches('input[name="component_amount[]"]')) {
            syncAmountsAndGst();
        }
    });

    componentBody.addEventListener('change', function (e) {
        if (!e.target) return;
        if (e.target.classList.contains('comp-share-mode') || e.target.classList.contains('comp-share-with')) {
            refreshShareDropdowns(e.target);
            syncParentAssetFromMotherboard();
            syncAmountsAndGst();
        }
        if (e.target.matches('input[name="component_warranty[]"]')) {
            updateSameWarrantyOption();
            syncBundleWarrantyFromComponents();
        }
        if (e.target.matches('input[name="component_amount[]"]')) {
            syncAmountsAndGst();
        }
    });
});
</script>

<?php
$main_content = ob_get_clean();
include "stocklayout.php";
?>