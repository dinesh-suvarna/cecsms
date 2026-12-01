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
    $warranty_upto    = !empty($_POST['warranty_upto']) ? $_POST['warranty_upto'] : null;
    $procurement_year = trim($_POST['procurement_year'] ?? '');

    $comp_types      = $_POST['component_type'] ?? [];
    $comp_specs      = $_POST['component_spec'] ?? [];
    $comp_serials    = $_POST['component_serial'] ?? [];
    $comp_warranties = $_POST['component_warranty'] ?? [];

    $cleanComponents = [];
    $serialList = [];

    for ($i = 0; $i < count($comp_types); $i++) {
        $type   = trim($comp_types[$i] ?? '');
        $spec   = trim($comp_specs[$i] ?? '');
        $serial = strtoupper(trim($comp_serials[$i] ?? ''));
        $cWarr  = !empty($comp_warranties[$i]) ? $comp_warranties[$i] : null;

        $oldComponents[] = [
            'type'        => $type,
            'spec'        => $spec,
            'serial'      => $serial,
            'warranty'    => $cWarr,
            'placeholder' => getComponentPlaceholder($type)
        ];

        // Skip completely blank rows
        if ($type === '' && $serial === '' && $spec === '') {
            continue;
        }

        if ($type === '' || $serial === '') {
            $errorMsg = "Every active component row must have both a Component Type and a Serial Number.";
            break;
        }

        $cleanComponents[] = [
            'type'     => $type,
            'spec'     => $spec !== '' ? $spec : null,
            'serial'   => $serial,
            'warranty' => $cWarr
        ];
        $serialList[] = $serial;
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

    // Check duplicate serials inside submitted form
    if (empty($errorMsg) && count($serialList) !== count(array_unique($serialList))) {
        $errorMsg = "Duplicate component serial numbers found in the form.";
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
    if (empty($errorMsg) && !empty($serialList)) {
        $placeholders = implode(',', array_fill(0, count($serialList), '?'));
        $typesStr = str_repeat('s', count($serialList));
        $chkSerial = $conn->prepare("SELECT serial_number FROM assembled_pc_components WHERE serial_number IN ($placeholders)");
        $chkSerial->bind_param($typesStr, ...$serialList);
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
                (assembled_pc_id, component_type, component_spec, serial_number, warranty_upto, status)
                VALUES (?, ?, ?, ?, ?, 'active')
            ");
            foreach ($cleanComponents as $comp) {
                $stmtComp->bind_param(
                    "issss",
                    $new_pc_id,
                    $comp['type'],
                    $comp['spec'],
                    $comp['serial'],
                    $comp['warranty']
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
    ['type' => 'Cabinet',     'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. ATX Mid-Tower / Zebronics'],
    ['type' => 'Motherboard', 'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Biostar H510MH/E 2.0'],
    ['type' => 'RAM',         'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 8GB DDR4 3200MHz'],
    ['type' => 'SSD',         'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 512GB NVMe / 1TB SATA'],
    ['type' => 'Processor',   'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Intel Core i5-11400'],
    ['type' => 'SMPS',        'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 450W / 550W PSU'],
    ['type' => 'Monitor',     'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 21.5" FHD IPS / Dell'],
    ['type' => 'Keyboard',    'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Wired USB QWERTY / Logitech'],
    ['type' => 'Mouse',       'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Wired Optical USB / Logitech'],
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
    cursor: not-allowed;
}

.form-control-erp.form-control-sm, .form-select-erp.form-select-sm {
    font-size: 0.84rem !important;
    padding: 0.38rem 0.6rem;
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
            <p class="text-muted mb-0" style="font-size: 0.85rem;">Register custom-built PCs under a Parent Asset ID with individual component serial numbers.</p>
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
                                <th style="width: 22%;">Component Type <span class="text-danger">*</span></th>
                                <th style="width: 28%;">Spec / Make (Optional)</th>
                                <th style="width: 30%;">Serial Number <span class="text-danger">*</span></th>
                                <th style="width: 14%;">Warranty Upto</th>
                                <th style="width: 6%;" class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="componentRowsBody">
                            <?php foreach ($defaultRows as $row): 
                                $rowPlaceholder = $row['placeholder'] ?? getComponentPlaceholder($row['type'] ?? '');
                            ?>
                                <tr class="comp-row">
                                    <td>
                                        <input type="text" name="component_type[]" class="form-control form-control-erp form-control-sm comp-type-input" list="componentTypeOptions" value="<?= htmlspecialchars($row['type']) ?>" placeholder="e.g. RAM or SSD" required>
                                    </td>
                                    <td>
                                        <input type="text" name="component_spec[]" class="form-control form-control-erp form-control-sm comp-spec-input" value="<?= htmlspecialchars($row['spec']) ?>" placeholder="<?= htmlspecialchars($rowPlaceholder) ?>">
                                    </td>
                                    <td>
                                        <input type="text" name="component_serial[]" class="form-control form-control-erp form-control-sm text-uppercase" value="<?= htmlspecialchars($row['serial']) ?>" required>
                                    </td>
                                    <td>
                                        <input type="date" name="component_warranty[]" class="form-control form-control-erp form-control-sm comp-warranty-input" value="<?= htmlspecialchars($row['warranty'] ?? '') ?>">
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
                        <label class="form-label form-label-erp">Total Build Amount</label>
                        <div class="input-group">
                            <span class="input-group-text input-group-text-erp">₹</span>
                            <input type="number" step="0.01" name="amount" class="form-control form-control-erp border-start-0" value="<?= htmlspecialchars((string)$oldAmount) ?>">
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label form-label-erp">Bundle Warranty Upto</label>
                        <input type="date" name="warranty_upto" class="form-control form-control-erp" value="<?= htmlspecialchars($oldWarranty) ?>">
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
const asmItemSelect        = document.getElementById('asmItemSelect');
const asmModelSelect       = document.getElementById('asmModelSelect');
const specPreview          = document.getElementById('modelSpecPreview');
const parentAssetInput     = document.getElementById('parentAssetIdInput');
const componentBody        = document.getElementById('componentRowsBody');
const applyAllWarrantyBtn  = document.getElementById('applyAllWarrantyBtn');
const firstWarrantyPreview = document.getElementById('firstWarrantyPreview');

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
    const tbody = document.getElementById('componentRowsBody');
    const tr = document.createElement('tr');
    tr.className = 'comp-row';
    tr.innerHTML = `
        <td>
            <input type="text" name="component_type[]" class="form-control form-control-erp form-control-sm comp-type-input" list="componentTypeOptions" value="${escapeHtml(defaultType)}" placeholder="e.g. RAM or SSD" required>
        </td>
        <td>
            <input type="text" name="component_spec[]" class="form-control form-control-erp form-control-sm comp-spec-input" placeholder="${escapeHtml(resolvedPlaceholder)}">
        </td>
        <td>
            <input type="text" name="component_serial[]" class="form-control form-control-erp form-control-sm text-uppercase" required>
        </td>
        <td>
            <input type="date" name="component_warranty[]" class="form-control form-control-erp form-control-sm comp-warranty-input">
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="removeComponentRow(this)" title="Remove Row">
                <i class="bi bi-trash"></i>
            </button>
        </td>
    `;
    tbody.appendChild(tr);

    const targetInput = defaultType ? tr.querySelector('input[name="component_serial[]"]') : tr.querySelector('input[name="component_type[]"]');
    if (targetInput) targetInput.focus();
}

function removeComponentRow(btn) {
    const tbody = document.getElementById('componentRowsBody');
    if (tbody.querySelectorAll('.comp-row').length <= 1) {
        return;
    }
    btn.closest('tr').remove();
    syncParentAssetFromMotherboard();
    updateSameWarrantyOption();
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
    filterAsmModels();
    syncParentAssetFromMotherboard();
    updateSameWarrantyOption();
    asmItemSelect.addEventListener('change', filterAsmModels);
    asmModelSelect.addEventListener('change', updateModelSpecPreview);

    componentBody.addEventListener('input', function (e) {
        if (!e.target) return;
        if (e.target.classList.contains('comp-type-input')) {
            const row = e.target.closest('tr');
            const specInput = row ? row.querySelector('.comp-spec-input') : null;
            if (specInput) {
                specInput.placeholder = getPlaceholderForType(e.target.value);
            }
        }
        if (e.target.matches('input[name="component_serial[]"], input[name="component_type[]"]')) {
            syncParentAssetFromMotherboard();
        }
        if (e.target.matches('input[name="component_warranty[]"]')) {
            updateSameWarrantyOption();
        }
    });

    componentBody.addEventListener('change', function (e) {
        if (e.target && e.target.matches('input[name="component_warranty[]"]')) {
            updateSameWarrantyOption();
        }
    });
});
</script>

<?php
$main_content = ob_get_clean();
include "stocklayout.php";
?>