<?php
require_once __DIR__ . "/../config/db.php";
require_once "../includes/session.php";
require_once "../includes/csrf.php";
require_once "../admin/auth.php";
require_once __DIR__ . "/../config/crypto.php";

$user_id   = $_SESSION['user_id'] ?? null;
$user_role = $_SESSION['role'] ?? '';

$rawId = trim((string)($_GET['id'] ?? ''));
$pc_id = 0;

if ($rawId !== '') {
    if (ctype_digit($rawId)) {
        $pc_id = (int)$rawId;
    } else {
        $decrypted = decrypt_id($rawId);
        if ($decrypted !== false && $decrypted !== null && ctype_digit((string)$decrypted)) {
            $pc_id = (int)$decrypted;
        }
    }
}

$returnKey = $_POST['return_to'] ?? ($_GET['return_to'] ?? 'list');
$redirectMap = [
    'list'          => 'assembled_pcs_list.php',
    'stock_details' => $rawId !== ''
        ? 'view_stock_details.php?assembled_id=' . urlencode($rawId)
        : 'view_stock_details.php',
];
$redirectUrl = $redirectMap[$returnKey] ?? 'assembled_pcs_list.php';

if ($user_role !== 'SuperAdmin') {
    echo "<div class='container mt-5'>
            <div class='alert alert-danger text-center'>
                <h5>Access Denied</h5>
                <p>Only SuperAdmin can edit assembled PC records.</p>
            </div>
          </div>";
    exit;
}

if (!function_exists('notify')) {
    function notify(string $type, string $msg): void {
        $_SESSION['swal_type'] = ($type === 'danger') ? 'error' : $type;
        $_SESSION['swal_msg']  = $msg;
    }
}

if ($pc_id <= 0) {
    notify("danger", "Invalid Assembled PC ID.");
    header("Location: " . $redirectUrl);
    exit;
}

/* Fetch existing Assembled PC */
$stmt = $conn->prepare("SELECT * FROM assembled_pcs WHERE id = ?");
$stmt->bind_param("i", $pc_id);
$stmt->execute();
$pc = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pc) {
    notify("danger", "Assembled PC record not found.");
    header("Location: " . $redirectUrl);
    exit;
}

$isDispatched = (strtolower(trim((string)$pc['status'])) === 'dispatched');

/* Fetch bundled components */
$compStmt = $conn->prepare("SELECT * FROM assembled_pc_components WHERE assembled_pc_id = ? ORDER BY id ASC");
$compStmt->bind_param("i", $pc_id);
$compStmt->execute();
$components = $compStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$compStmt->close();

/* Fetch dropdown options (adjust table/column names if your schema differs) */
$models  = $conn->query("SELECT id, model_name FROM item_models ORDER BY model_name ASC");
$vendors = $conn->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC");

$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_assembled_pc'])) {
    $parent_asset_id = strtoupper(trim($_POST['parent_asset_id'] ?? ''));
    $model_id        = !empty($_POST['model_id']) ? (int)$_POST['model_id'] : null;
    $vendor_id       = !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null;
    $bill_no         = trim($_POST['bill_no'] ?? '');
    $bill_date       = trim($_POST['bill_date'] ?? '');
    $po_number       = trim($_POST['po_number'] ?? '');
    $procurement_yr  = trim($_POST['procurement_year'] ?? '');
    $warranty_upto   = trim($_POST['warranty_upto'] ?? '');
    $amount          = ($_POST['amount'] !== '' && $_POST['amount'] !== null) ? (float)$_POST['amount'] : null;

    // Keep current status intact; only allow changing status if not already dispatched
    $new_status = $isDispatched
        ? 'dispatched'
        : (in_array($_POST['status'] ?? 'assembled', ['assembled', 'scrapped'], true) ? $_POST['status'] : 'assembled');

    $comp_serials   = $_POST['comp_serial'] ?? [];
    $comp_specs     = $_POST['comp_spec'] ?? [];
    $comp_warranties = $_POST['comp_warranty'] ?? [];

    if ($parent_asset_id === '') {
        $error = "Parent Asset ID / Serial Number cannot be empty.";
    }

    if ($error === '') {
        $conn->begin_transaction();
        try {
            $billDateVal   = $bill_date !== '' ? $bill_date : null;
            $warrantyVal   = $warranty_upto !== '' ? $warranty_upto : null;
            $procYearVal   = $procurement_yr !== '' ? $procurement_yr : null;
            $poNumberVal   = $po_number !== '' ? $po_number : null;
            $billNoVal     = $bill_no !== '' ? $bill_no : null;

            $updPc = $conn->prepare("
                UPDATE assembled_pcs
                SET parent_asset_id = ?,
                    model_id = ?,
                    vendor_id = ?,
                    bill_no = ?,
                    bill_date = ?,
                    po_number = ?,
                    procurement_year = ?,
                    warranty_upto = ?,
                    amount = ?,
                    status = ?
                WHERE id = ?
            ");
            $updPc->bind_param(
                "siisssssdsi",
                $parent_asset_id,
                $model_id,
                $vendor_id,
                $billNoVal,
                $billDateVal,
                $poNumberVal,
                $procYearVal,
                $warrantyVal,
                $amount,
                $new_status,
                $pc_id
            );
            $updPc->execute();
            $updPc->close();

            if (!empty($comp_serials)) {
                $updComp = $conn->prepare("
                    UPDATE assembled_pc_components
                    SET serial_number = ?,
                        component_spec = ?,
                        warranty_upto = ?
                    WHERE id = ? AND assembled_pc_id = ?
                ");
                foreach ($comp_serials as $cid => $cSerial) {
                    $cid = (int)$cid;
                    $cleanSerial = strtoupper(trim((string)$cSerial));
                    if ($cid <= 0 || $cleanSerial === '') continue;

                    $cleanSpec = trim((string)($comp_specs[$cid] ?? ''));
                    $cleanWarr = trim((string)($comp_warranties[$cid] ?? ''));
                    $specVal   = $cleanSpec !== '' ? $cleanSpec : null;
                    $warrVal   = $cleanWarr !== '' ? $cleanWarr : null;

                    $updComp->bind_param("sssii", $cleanSerial, $specVal, $warrVal, $cid, $pc_id);
                    $updComp->execute();
                }
                $updComp->close();
            }

            $conn->commit();
            notify("success", "Assembled PC '{$parent_asset_id}' updated successfully.");
            header("Location: " . $redirectUrl);
            exit;
        } catch (Throwable $e) {
            $conn->rollback();
            $error = "Failed to update assembled PC: " . $e->getMessage();
        }
    }
}

$page_title = "Edit Assembled PC";
$page_icon  = "bi-pencil-square";
ob_start();
?>

<div class="container-fluid py-4" style="max-width: 1100px;">
    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
        <div>
            <h4 class="mb-0 fw-bold"><?= htmlspecialchars($page_title) ?></h4>
            <small class="text-muted">SuperAdmin override for typo corrections, amount, and hardware metadata</small>
        </div>
        <a href="<?= htmlspecialchars($redirectUrl, ENT_QUOTES) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i> Back
        </a>
    </div>

    <?php if ($isDispatched): ?>
        <div class="alert alert-warning d-flex align-items-center gap-2 small">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div>
                <strong>Dispatched Record:</strong> This PC is currently <strong>DISPATCHED</strong>. Typo fixes (Parent Asset ID, bill no, component serials) and amount/warranty updates will reflect in dispatched views, while dispatch status remains locked.
            </div>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger small"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" class="card border-0 shadow-sm rounded-3">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnKey, ENT_QUOTES) ?>">
        <div class="card-body p-4">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Parent Asset ID / Serial *</label>
                    <input type="text" name="parent_asset_id" class="form-control text-uppercase font-monospace"
                           value="<?= htmlspecialchars($pc['parent_asset_id'] ?? '') ?>" required>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Model</label>
                    <select name="model_id" class="form-select">
                        <option value="">-- Select Model --</option>
                        <?php if ($models): while ($m = $models->fetch_assoc()): ?>
                            <option value="<?= (int)$m['id'] ?>" <?= ((int)($pc['model_id'] ?? 0) === (int)$m['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($m['model_name']) ?>
                            </option>
                        <?php endwhile; endif; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Status</label>
                    <?php if ($isDispatched): ?>
                        <input type="text" class="form-control bg-light text-uppercase fw-semibold" value="dispatched" readonly>
                    <?php else: ?>
                        <select name="status" class="form-select">
                            <option value="assembled" <?= ($pc['status'] === 'assembled') ? 'selected' : '' ?>>Assembled (In Stock)</option>
                            <option value="scrapped" <?= ($pc['status'] === 'scrapped') ? 'selected' : '' ?>>Scrapped</option>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Vendor</label>
                    <select name="vendor_id" class="form-select">
                        <option value="">-- Select Vendor --</option>
                        <?php if ($vendors): while ($v = $vendors->fetch_assoc()): ?>
                            <option value="<?= (int)$v['id'] ?>" <?= ((int)($pc['vendor_id'] ?? 0) === (int)$v['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($v['vendor_name']) ?>
                            </option>
                        <?php endwhile; endif; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Bill No</label>
                    <input type="text" name="bill_no" class="form-control" value="<?= htmlspecialchars($pc['bill_no'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Bill Date</label>
                    <input type="date" name="bill_date" class="form-control" value="<?= htmlspecialchars($pc['bill_date'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">PO Number</label>
                    <input type="text" name="po_number" class="form-control" value="<?= htmlspecialchars($pc['po_number'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Procurement Year</label>
                    <input type="text" name="procurement_year" class="form-control" value="<?= htmlspecialchars($pc['procurement_year'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Amount (₹)</label>
                    <input type="number" step="0.01" min="0" name="amount" class="form-control"
                           value="<?= ($pc['amount'] !== null && $pc['amount'] !== '') ? htmlspecialchars((string)$pc['amount']) : '' ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Warranty Upto</label>
                    <input type="date" name="warranty_upto" class="form-control" value="<?= htmlspecialchars($pc['warranty_upto'] ?? '') ?>">
                </div>
            </div>

            <?php if (!empty($components)): ?>
                <hr class="my-4">
                <h6 class="fw-bold mb-3">Bundled Component Serials</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle small">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Component</th>
                                <th>Spec / Make</th>
                                <th>Serial Number</th>
                                <th>Warranty Upto</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($components as $i => $c): $cid = (int)$c['id']; ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td class="fw-semibold"><?= htmlspecialchars($c['component_type']) ?></td>
                                    <td>
                                        <input type="text" name="comp_spec[<?= $cid ?>]" class="form-control form-control-sm"
                                               value="<?= htmlspecialchars($c['component_spec'] ?? '') ?>">
                                    </td>
                                    <td>
                                        <input type="text" name="comp_serial[<?= $cid ?>]" class="form-control form-control-sm text-uppercase font-monospace"
                                               value="<?= htmlspecialchars($c['serial_number'] ?? '') ?>" required>
                                    </td>
                                    <td>
                                        <input type="date" name="comp_warranty[<?= $cid ?>]" class="form-control form-control-sm"
                                               value="<?= htmlspecialchars($c['warranty_upto'] ?? '') ?>">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                <a href="<?= htmlspecialchars($redirectUrl, ENT_QUOTES) ?>" class="btn btn-light border px-4">Cancel</a>
                <button type="submit" name="save_assembled_pc" class="btn btn-primary px-4">
                    <i class="bi bi-check2 me-1"></i> Save Changes
                </button>
            </div>
        </div>
    </form>
</div>

<?php
$content = ob_get_clean();
include "stocklayout.php";
?>