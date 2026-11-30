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

$page_title = "Assembled PCs & Component Bundles";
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

    // Preserve old values for validation fallback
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

    if (empty($errorMsg) && $parent_asset_id === '') {
        $errorMsg = "Parent Asset ID is required.";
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

/* ---------------- HANDLE DELETE UNDISPATCHED BUNDLE ---------------- */
if (isset($_GET['delete'])) {
    $del_id = (int)$_GET['delete'];
    $chkDel = $conn->prepare("SELECT status, parent_asset_id FROM assembled_pcs WHERE id = ?");
    $chkDel->bind_param("i", $del_id);
    $chkDel->execute();
    $delRow = $chkDel->get_result()->fetch_assoc();
    $chkDel->close();

    if ($delRow) {
        if ($delRow['status'] !== 'assembled') {
            notify("danger", "Cannot delete an assembled PC that has already been dispatched or retired.");
        } else {
            $delStmt = $conn->prepare("DELETE FROM assembled_pcs WHERE id = ?");
            $delStmt->bind_param("i", $del_id);
            $delStmt->execute();
            $delStmt->close();
            notify("success", "Assembled PC '{$delRow['parent_asset_id']}' and its component records were deleted.");
        }
    }
    header("Location: assembled_pcs.php");
    exit;
}

/* ---------------- FETCH DROPDOWN & REGISTRY DATA ---------------- */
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

$assembledList = [];
$componentsByPc = [];
$totalAssembled = 0;
$readyCount = 0;
$dispatchedCount = 0;

$listSql = "
    SELECT 
        ap.*,
        im.item_name,
        m.model_name,
        m.processor,
        m.ram,
        m.storage_type,
        m.storage_size,
        v.vendor_name,
        u.username AS created_by_name
    FROM assembled_pcs ap
    LEFT JOIN items_master im ON ap.item_master_id = im.id
    LEFT JOIN item_models m ON ap.model_id = m.id
    LEFT JOIN vendors v ON ap.vendor_id = v.id
    LEFT JOIN users u ON ap.created_by = u.id
    ORDER BY ap.created_at DESC, ap.id DESC
";
$listRes = $conn->query($listSql);
if ($listRes) {
    while ($row = $listRes->fetch_assoc()) {
        $assembledList[] = $row;
        $totalAssembled++;
        if ($row['status'] === 'assembled') $readyCount++;
        if ($row['status'] === 'dispatched') $dispatchedCount++;
    }
}

$compRes = $conn->query("SELECT * FROM assembled_pc_components ORDER BY id ASC");
if ($compRes) {
    while ($c = $compRes->fetch_assoc()) {
        $componentsByPc[$c['assembled_pc_id']][] = $c;
    }
}

$defaultRows = !empty($oldComponents) ? $oldComponents : [
    ['type' => 'Cabinet',     'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. ATX Mid-Tower / Zebronics'],
    ['type' => 'Motherboard', 'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Biostar H510MH/E 2.0'],
    ['type' => 'RAM',         'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 8GB DDR4 3200MHz'],
    ['type' => 'SSD',         'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 512GB NVMe / 1TB SATA'],
    ['type' => 'Processor',   'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. Intel Core i5-11400'],
    ['type' => 'SMPS',        'spec' => '', 'serial' => '', 'warranty' => '', 'placeholder' => 'e.g. 450W / 550W PSU'],
];

ob_start();
?>

<style>
:root {
    --erp-navy: #173f63;
    --erp-navy-dark: #102f4a;
    --erp-text: #263746;
    --erp-muted: #71808f;
    --erp-border: #dce3e9;
    --erp-shadow: 0 1px 3px rgba(20, 40, 60, .06);
}

.erp-page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 24px 20px 40px;
}

.inst-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    padding-bottom: 20px;
    margin-bottom: 22px;
    border-bottom: 1px solid var(--erp-border);
}
.inst-header-left { display: flex; align-items: center; gap: 14px; }
.inst-header-icon {
    width: 48px; height: 48px;
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, #edf3f8 0%, #e2ecf5 100%);
    border: 1px solid #cddde9; border-radius: 8px;
    color: var(--erp-navy); font-size: 1.35rem;
}
.inst-header h3 { margin: 0; color: var(--erp-navy-dark); font-size: 1.25rem; font-weight: 700; }
.inst-header p { margin: 3px 0 0; color: var(--erp-muted); font-size: .8rem; }

.stat-widget-card {
    background: #ffffff;
    border: 1px solid var(--erp-border);
    border-radius: 8px;
    padding: 14px 18px;
    box-shadow: var(--erp-shadow);
    position: relative;
    overflow: hidden;
}
.stat-widget-card::before {
    content: '';
    position: absolute;
    top: 0; left: 0; bottom: 0;
    width: 4px;
    background: var(--card-accent, var(--erp-navy));
}
.stat-widget-card .title {
    font-size: 0.7rem;
    text-transform: uppercase;
    font-weight: 700;
    color: var(--erp-muted);
    letter-spacing: 0.5px;
}
.stat-widget-card .value {
    font-size: 1.4rem;
    font-weight: 700;
    color: var(--erp-navy-dark);
    margin-top: 4px;
}
.stat-widget-icon {
    position: absolute;
    right: 14px;
    bottom: 12px;
    font-size: 1.6rem;
    opacity: 0.15;
    color: var(--card-accent, var(--erp-navy));
}

.inst-panel {
    background: #ffffff;
    border: 1px solid var(--erp-border);
    border-radius: 8px;
    box-shadow: var(--erp-shadow);
}

.btn-erp-primary {
    height: 38px; background: var(--erp-navy); border: 1px solid var(--erp-navy);
    color: #fff; border-radius: 6px !important; font-size: .8rem; font-weight: 600;
    display: inline-flex; align-items: center; justify-content: center;
}
.btn-erp-primary:hover { background: var(--erp-navy-dark); color: #fff; }

.btn-erp-cancel {
    height: 38px; border: 1px solid #c8d2db; background: #fff;
    color: #596b7a; border-radius: 6px !important; font-size: .8rem; font-weight: 600;
    display: inline-flex; align-items: center; justify-content: center;
}
.btn-erp-cancel:hover { background: #f5f7f9; color: #334451; }

.table-erp { font-size: .83rem; margin: 0; }
.table-erp thead th {
    background: #f8fafc; color: #475569; font-size: .7rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .05em; border-bottom: 1px solid var(--erp-border);
    padding: 12px 16px;
}
.table-erp tbody td {
    padding: 12px 16px;
    border-bottom: 1px solid var(--erp-border);
    vertical-align: middle;
}

.action-btn-erp {
    width: 32px; height: 32px;
    border-radius: 6px;
    display: inline-flex; align-items: center; justify-content: center;
    color: #64748b; border: 1px solid #cbd5e1; background: #ffffff;
}
.action-btn-erp:hover { background: #f8fafc; color: var(--erp-navy-dark); border-color: #94a3b8; }
.action-btn-erp.danger:hover { background: #fef2f2; color: #dc2626; border-color: #fca5a5; }
</style>

<div class="erp-page-container">

    <!-- PAGE HEADER -->
    <div class="inst-header">
        <div class="inst-header-left">
            <div class="inst-header-icon">
                <i class="bi <?= $page_icon ?>"></i>
            </div>
            <div>
                <h3 class="mb-0"><?= htmlspecialchars($page_title) ?></h3>
                <p>Register custom-built PCs under a Parent Asset ID with individual component serial numbers.</p>
            </div>
        </div>
        <button class="btn btn-erp-primary px-3" type="button" data-bs-toggle="collapse" data-bs-target="#assembleFormCollapse" aria-expanded="true">
            <i class="bi bi-plus-lg me-1"></i> Assemble New PC
        </button>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-2 shadow-sm mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($errorMsg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- STATS SUMMARY -->
    <div class="row g-3 mb-4">
        <div class="col-md-4 col-12">
            <div class="stat-widget-card" style="--card-accent: #173f63;">
                <div class="title">Total Assembled PCs</div>
                <div class="value"><?= $totalAssembled ?></div>
                <i class="bi bi-pc-display stat-widget-icon"></i>
            </div>
        </div>
        <div class="col-md-4 col-6">
            <div class="stat-widget-card" style="--card-accent: #16a34a;">
                <div class="title">Ready / In Stock</div>
                <div class="value text-success"><?= $readyCount ?></div>
                <i class="bi bi-check2-circle stat-widget-icon"></i>
            </div>
        </div>
        <div class="col-md-4 col-6">
            <div class="stat-widget-card" style="--card-accent: #2563eb;">
                <div class="title">Dispatched</div>
                <div class="value text-primary"><?= $dispatchedCount ?></div>
                <i class="bi bi-send-check stat-widget-icon"></i>
            </div>
        </div>
    </div>

    <!-- COLLAPSIBLE BUILDER FORM -->
    <div class="collapse <?= (!empty($errorMsg) || $totalAssembled === 0) ? 'show' : '' ?> mb-4" id="assembleFormCollapse">
        <div class="inst-panel p-4">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <div class="fw-bold text-dark">
                    <i class="bi bi-motherboard me-2 text-primary"></i>New Assembled PC Bundle
                </div>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#assembleFormCollapse"></button>
            </div>

            <form method="POST" autocomplete="off" id="assembledPcForm">
                <!-- 1. Parent Asset & Model Info -->
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold text-secondary">Parent Asset ID <span class="text-danger">*</span></label>
                        <input type="text" name="parent_asset_id" class="form-control form-control-sm text-uppercase fw-bold" placeholder="e.g. ASM-2026-001" value="<?= htmlspecialchars($oldParentTag) ?>" required>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-semibold text-secondary">Catalog Item</label>
                        <select name="item_master_id" id="asmItemSelect" class="form-select form-select-sm">
                            <option value="">Select Catalog Item...</option>
                            <?php foreach ($computerItems as $item): ?>
                                <option value="<?= $item['id'] ?>" <?= ((string)$item['id'] === (string)$oldItemId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($item['item_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-semibold text-secondary">Model / Variant</label>
                        <select name="model_id" id="asmModelSelect" class="form-select form-select-sm">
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

                <!-- 2. Component Serial Numbers -->
                <div class="p-3 bg-light rounded-2 border mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <span class="fw-bold small text-dark">
                            <i class="bi bi-cpu me-1 text-primary"></i>Bundled Component Serial Numbers <span class="text-danger">*</span>
                        </span>
                        <div class="d-flex flex-wrap gap-1">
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
                                            <input type="text" name="component_type[]" class="form-control form-control-sm comp-type-input" list="componentTypeOptions" value="<?= htmlspecialchars($row['type']) ?>" placeholder="e.g. RAM or SSD" required>
                                        </td>
                                        <td>
                                            <input type="text" name="component_spec[]" class="form-control form-control-sm comp-spec-input" value="<?= htmlspecialchars($row['spec']) ?>" placeholder="<?= htmlspecialchars($rowPlaceholder) ?>">
                                        </td>
                                        <td>
                                            <input type="text" name="component_serial[]" class="form-control form-control-sm text-uppercase" value="<?= htmlspecialchars($row['serial']) ?>" placeholder="Enter component S/N" required>
                                        </td>
                                        <td>
                                            <input type="date" name="component_warranty[]" class="form-control form-control-sm" value="<?= htmlspecialchars($row['warranty'] ?? '') ?>">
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

                <!-- 3. Optional Purchase & Invoice Info -->
                <div class="accordion mb-3" id="invoiceAccordion">
                    <div class="accordion-item border rounded-2">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed py-2 small fw-semibold bg-white text-dark" type="button" data-bs-toggle="collapse" data-bs-target="#invoiceCollapse">
                                <i class="bi bi-receipt me-2 text-secondary"></i>Purchase, Vendor &amp; Bundle Warranty Details (Optional)
                            </button>
                        </h2>
                        <div id="invoiceCollapse" class="accordion-collapse collapse">
                            <div class="accordion-body p-3">
                                <div class="row g-3">
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold text-secondary">Bill No</label>
                                        <input type="text" name="bill_no" class="form-control form-control-sm" value="<?= htmlspecialchars($oldBillNo) ?>">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold text-secondary">Bill Date</label>
                                        <input type="date" name="bill_date" class="form-control form-control-sm" value="<?= htmlspecialchars($oldBillDate) ?>">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold text-secondary">PO Number</label>
                                        <input type="text" name="po_number" class="form-control form-control-sm" value="<?= htmlspecialchars($oldPoNumber) ?>">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold text-secondary">Vendor</label>
                                        <select name="vendor_id" class="form-select form-select-sm">
                                            <option value="">Select Vendor...</option>
                                            <?php foreach ($vendorsList as $v): ?>
                                                <option value="<?= $v['id'] ?>" <?= ((string)$v['id'] === (string)$oldVendorId) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($v['vendor_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-semibold text-secondary">Total Build Amount (₹)</label>
                                        <input type="number" step="0.01" name="amount" class="form-control form-control-sm" value="<?= htmlspecialchars((string)$oldAmount) ?>">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-semibold text-secondary">Bundle Warranty Upto</label>
                                        <input type="date" name="warranty_upto" class="form-control form-control-sm" value="<?= htmlspecialchars($oldWarranty) ?>">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-semibold text-secondary">Procurement Year</label>
                                        <select name="procurement_year" class="form-select form-select-sm">
                                            <?php for ($y = (int)date('Y'); $y >= 2000; $y--): ?>
                                                <option value="<?= $y ?>" <?= ((string)$y === (string)$oldProcYear) ? 'selected' : '' ?>><?= $y ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                    <button type="button" class="btn btn-erp-cancel px-3" data-bs-toggle="collapse" data-bs-target="#assembleFormCollapse">Cancel</button>
                    <button type="submit" name="save_assembled_pc" class="btn btn-erp-primary px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save Assembled PC
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- SEARCH TOOLBAR -->
    <div class="mb-3 p-2 bg-white rounded-3 border">
        <div class="input-group input-group-sm">
            <span class="input-group-text bg-transparent border-0 pe-1"><i class="bi bi-search text-muted"></i></span>
            <input type="text" id="bundleSearch" class="form-control border-0 bg-transparent shadow-none" placeholder="Search by Parent Asset ID, model, or component serial number...">
        </div>
    </div>

    <!-- ASSEMBLED PCS REGISTRY TABLE -->
    <div class="inst-panel overflow-hidden">
        <div class="table-responsive">
            <table class="table table-erp table-hover align-middle" id="assembledTable">
                <thead>
                    <tr>
                        <th>Parent Asset ID</th>
                        <th>Item &amp; Model</th>
                        <th>Components</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($assembledList)): ?>
                        <?php foreach ($assembledList as $pc): 
                            $pcComps = $componentsByPc[$pc['id']] ?? [];
                            $allSerialsText = implode(' ', array_column($pcComps, 'serial_number'));
                            $statusBadge = 'bg-success-subtle text-success';
                            if ($pc['status'] === 'dispatched') $statusBadge = 'bg-primary-subtle text-primary';
                            elseif ($pc['status'] === 'retired') $statusBadge = 'bg-secondary-subtle text-secondary';
                        ?>
                            <tr class="bundle-row" data-search="<?= htmlspecialchars(strtolower($pc['parent_asset_id'] . ' ' . ($pc['model_name'] ?? '') . ' ' . $allSerialsText)) ?>">
                                <td>
                                    <span class="fw-bold text-dark"><?= htmlspecialchars($pc['parent_asset_id']) ?></span>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($pc['item_name'] ?? 'Assembled PC') ?></div>
                                    <div class="small text-muted"><?= htmlspecialchars($pc['model_name'] ?? 'Custom Build') ?></div>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-outline-primary py-1 px-2" style="font-size: 0.75rem;" onclick='openInspectModal(<?= json_encode($pc) ?>, <?= json_encode($pcComps) ?>)'>
                                        <i class="bi bi-cpu me-1"></i> <?= count($pcComps) ?> Parts (View S/N)
                                    </button>
                                </td>
                                <td>
                                    <span class="badge <?= $statusBadge ?> text-uppercase" style="font-size: 0.68rem;">
                                        <?= htmlspecialchars($pc['status']) ?>
                                    </span>
                                </td>
                                <td class="small text-muted">
                                    <?= date('d M, Y', strtotime($pc['created_at'])) ?>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="action-btn-erp" title="Inspect Bundle" onclick='openInspectModal(<?= json_encode($pc) ?>, <?= json_encode($pcComps) ?>)'>
                                            <i class="bi bi-eye"></i>
                                        </button>
                                        <?php if ($pc['status'] === 'assembled'): ?>
                                            <button type="button" class="action-btn-erp danger delete-bundle-btn" data-id="<?= $pc['id'] ?>" data-tag="<?= htmlspecialchars($pc['parent_asset_id']) ?>" title="Delete Bundle">
                                                <i class="bi bi-trash3"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                <i class="bi bi-pc-display fs-3 d-block mb-2 opacity-50"></i>
                                No assembled PCs registered yet. Use the form above to build your first bundle.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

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
</datalist>

<!-- INSPECT BUNDLE MODAL -->
<div class="modal fade" id="inspectBundleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow rounded-3">
            <div class="modal-header border-bottom">
                <h6 class="modal-title fw-bold text-dark">
                    <i class="bi bi-pc-display text-primary me-2"></i>Bundle Details: <span id="inspectParentTag" class="text-primary"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 p-3 bg-light rounded-2 mb-3 small">
                    <div class="col-md-4"><strong>Model:</strong> <span id="inspectModel"></span></div>
                    <div class="col-md-4"><strong>Status:</strong> <span id="inspectStatus" class="text-uppercase fw-bold"></span></div>
                    <div class="col-md-4"><strong>Bundle Warranty:</strong> <span id="inspectWarranty"></span></div>
                    <div class="col-md-6"><strong>Bill No:</strong> <span id="inspectBill"></span></div>
                    <div class="col-md-6"><strong>Vendor:</strong> <span id="inspectVendor"></span></div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Component</th>
                                <th>Spec / Make</th>
                                <th>Serial Number</th>
                                <th>Warranty Upto</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="inspectComponentsBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-erp-cancel px-3" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<?php if (isset($_SESSION['swal_msg'])): 
    $type = $_SESSION['swal_type'] === 'danger' ? 'error' : $_SESSION['swal_type'];
    $msg  = $_SESSION['swal_msg'];
    unset($_SESSION['swal_type'], $_SESSION['swal_msg']);
?>
<script>
    Swal.fire({
        icon: '<?= $type ?>',
        title: '<?= ($type === "success" ? "Done!" : "Notice") ?>',
        text: '<?= htmlspecialchars($msg, ENT_QUOTES) ?>',
        timer: 3000,
        showConfirmButton: false
    });
</script>
<?php endif; ?>

<script>
const asmItemSelect  = document.getElementById('asmItemSelect');
const asmModelSelect = document.getElementById('asmModelSelect');
const specPreview    = document.getElementById('modelSpecPreview');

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
        'gpu':         'e.g. GT 710 2GB'
    };
    return map[key] || 'e.g. Spec / Make';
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
        specPreview.textContent = 'Template Specs: ' + opt.dataset.specs;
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
            <input type="text" name="component_type[]" class="form-control form-control-sm comp-type-input" list="componentTypeOptions" value="${escapeHtml(defaultType)}" placeholder="e.g. RAM or SSD" required>
        </td>
        <td>
            <input type="text" name="component_spec[]" class="form-control form-control-sm comp-spec-input" placeholder="${escapeHtml(resolvedPlaceholder)}">
        </td>
        <td>
            <input type="text" name="component_serial[]" class="form-control form-control-sm text-uppercase" placeholder="Enter component S/N" required>
        </td>
        <td>
            <input type="date" name="component_warranty[]" class="form-control form-control-sm">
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
}

function openInspectModal(pc, components) {
    document.getElementById('inspectParentTag').textContent = pc.parent_asset_id || '';
    document.getElementById('inspectModel').textContent     = pc.model_name || 'Custom Build';
    document.getElementById('inspectStatus').textContent    = pc.status || '-';
    document.getElementById('inspectWarranty').textContent  = pc.warranty_upto || '-';
    document.getElementById('inspectBill').textContent      = pc.bill_no || '-';
    document.getElementById('inspectVendor').textContent    = pc.vendor_name || '-';

    const tbody = document.getElementById('inspectComponentsBody');
    tbody.innerHTML = '';

    if (!components || components.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">No components recorded.</td></tr>';
    } else {
        components.forEach((c, idx) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${idx + 1}</td>
                <td class="fw-semibold">${escapeHtml(c.component_type)}</td>
                <td>${escapeHtml(c.component_spec || '-')}</td>
                <td class="fw-bold text-dark">${escapeHtml(c.serial_number)}</td>
                <td>${escapeHtml(c.warranty_upto || '-')}</td>
                <td><span class="badge bg-success-subtle text-success text-uppercase">${escapeHtml(c.status)}</span></td>
            `;
            tbody.appendChild(tr);
        });
    }

    const modalEl = document.getElementById('inspectBundleModal');
    document.body.appendChild(modalEl);
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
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
    asmItemSelect.addEventListener('change', filterAsmModels);
    asmModelSelect.addEventListener('change', updateModelSpecPreview);

    document.getElementById('componentRowsBody').addEventListener('input', function (e) {
        if (e.target && e.target.classList.contains('comp-type-input')) {
            const row = e.target.closest('tr');
            const specInput = row ? row.querySelector('.comp-spec-input') : null;
            if (specInput) {
                specInput.placeholder = getPlaceholderForType(e.target.value);
            }
        }
    });

    const searchInput = document.getElementById('bundleSearch');
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            const q = this.value.toLowerCase().trim();
            document.querySelectorAll('.bundle-row').forEach(row => {
                const hay = row.dataset.search || '';
                row.style.display = (!q || hay.includes(q)) ? '' : 'none';
            });
        });
    }

    document.querySelectorAll('.delete-bundle-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const id = this.dataset.id;
            const tag = this.dataset.tag;
            Swal.fire({
                title: 'Delete Assembled PC?',
                text: `Remove bundle "${tag}" and all of its component serial records?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Yes, delete it'
            }).then(res => {
                if (res.isConfirmed) {
                    window.location.href = `assembled_pcs.php?delete=${id}`;
                }
            });
        });
    });
});
</script>

<?php
$main_content = ob_get_clean();
include "stocklayout.php";
?>