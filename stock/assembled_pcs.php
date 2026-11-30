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

$page_title = "Assemble New PC";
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
];

ob_start();
?>

<style>
:root {
    --erp-navy: #173f63;
    --erp-navy-dark: #102f4a;
    --erp-muted: #71808f;
    --erp-border: #dce3e9;
    --erp-shadow: 0 1px 3px rgba(20, 40, 60, .06);
}

.erp-page-container {
    max-width: 1300px;
    margin: 0 auto;
    padding: 24px 20px 40px;
}

.inst-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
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
    text-decoration: none;
}
.btn-erp-primary:hover { background: var(--erp-navy-dark); color: #fff; }

.btn-erp-outline {
    height: 38px; border: 1px solid var(--erp-navy); background: #fff;
    color: var(--erp-navy); border-radius: 6px !important; font-size: .8rem; font-weight: 600;
    display: inline-flex; align-items: center; justify-content: center;
    text-decoration: none;
}
.btn-erp-outline:hover { background: #edf3f8; color: var(--erp-navy-dark); }

.btn-erp-cancel {
    height: 38px; border: 1px solid #c8d2db; background: #fff;
    color: #596b7a; border-radius: 6px !important; font-size: .8rem; font-weight: 600;
    display: inline-flex; align-items: center; justify-content: center;
    text-decoration: none;
}
.btn-erp-cancel:hover { background: #f5f7f9; color: #334451; }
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
        <a href="assembled_pcs_list.php" class="btn btn-erp-outline px-3">
            <i class="bi bi-list-ul me-2"></i>View All Assembled PCs
            <span class="badge bg-primary ms-2"><?= $totalSavedCount ?></span>
        </a>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-2 shadow-sm mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($errorMsg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- BUILDER FORM -->
    <div class="inst-panel p-4">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <div class="fw-bold text-dark">
                <i class="bi bi-motherboard me-2 text-primary"></i>New Assembled PC Bundle
            </div>
            <span class="text-muted small">All serial numbers are validated for uniqueness</span>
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
                <a href="assembled_pcs_list.php" class="btn btn-erp-cancel px-3">View Registry</a>
                <button type="submit" name="save_assembled_pc" class="btn btn-erp-primary px-4">
                    <i class="bi bi-check2-circle me-1"></i> Save Assembled PC
                </button>
            </div>
        </form>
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
});
</script>

<?php
$main_content = ob_get_clean();
include "stocklayout.php";
?>