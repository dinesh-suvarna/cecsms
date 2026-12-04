<?php
require_once __DIR__ . "/../config/db.php";
require_once "../includes/session.php";
require_once "../admin/auth.php";

$user_id   = $_SESSION['user_id'] ?? null;
$user_role = $_SESSION['role'] ?? '';

if (!function_exists('notify')) {
    function notify(string $type, string $msg): void {
        $_SESSION['swal_type'] = ($type === 'danger') ? 'error' : $type;
        $_SESSION['swal_msg']  = $msg;
    }
}

$page_title = "Assembled PCs Registry";
$page_icon  = "bi-pc-display-horizontal";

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
            notify("danger", "Cannot delete an assembled PC that has already been dispatched or scrapped.");
        } else {
            $delStmt = $conn->prepare("DELETE FROM assembled_pcs WHERE id = ?");
            $delStmt->bind_param("i", $del_id);
            $delStmt->execute();
            $delStmt->close();
            notify("success", "Assembled PC '{$delRow['parent_asset_id']}' and its component records were deleted.");
        }
    }
    header("Location: assembled_pcs_list.php");
    exit;
}

/* ---------------- SUMMARY COUNTS ---------------- */
$totalAssembled = 0;
$readyCount = 0;
$dispatchedCount = 0;
$scrappedCount = 0;

$statRes = $conn->query("
    SELECT 
        COUNT(*) AS total,
        SUM(status = 'assembled') AS ready_cnt,
        SUM(status = 'dispatched') AS disp_cnt,
        SUM(status = 'scrapped') AS scrap_cnt
    FROM assembled_pcs
");
if ($statRes && ($st = $statRes->fetch_assoc())) {
    $totalAssembled  = (int)($st['total'] ?? 0);
    $readyCount      = (int)($st['ready_cnt'] ?? 0);
    $dispatchedCount = (int)($st['disp_cnt'] ?? 0);
    $scrappedCount   = (int)($st['scrap_cnt'] ?? 0);
}

/* ---------------- SEARCH, FILTER & PAGINATION ---------------- */
$search       = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$perPage      = 25;
$page         = max(1, (int)($_GET['page'] ?? 1));

$whereClauses = [];
$params = [];
$paramTypes = "";

if ($statusFilter !== '' && in_array($statusFilter, ['assembled', 'dispatched', 'scrapped'], true)) {
    $whereClauses[] = "ap.status = ?";
    $params[] = $statusFilter;
    $paramTypes .= "s";
}

if ($search !== '') {
    $like = "%" . $search . "%";
    $whereClauses[] = "(
        ap.parent_asset_id LIKE ? OR
        ap.bill_no LIKE ? OR
        m.model_name LIKE ? OR
        v.vendor_name LIKE ? OR
        EXISTS (
            SELECT 1 FROM assembled_pc_components c
            WHERE c.assembled_pc_id = ap.id AND c.serial_number LIKE ?
        )
    )";
    array_push($params, $like, $like, $like, $like, $like);
    $paramTypes .= "sssss";
}

$whereSql = !empty($whereClauses) ? ("WHERE " . implode(" AND ", $whereClauses)) : "";

// Count matching rows
$countSql = "
    SELECT COUNT(*) AS cnt
    FROM assembled_pcs ap
    LEFT JOIN item_models m ON ap.model_id = m.id
    LEFT JOIN vendors v ON ap.vendor_id = v.id
    $whereSql
";
$stmtCount = $conn->prepare($countSql);
if (!empty($params)) {
    $stmtCount->bind_param($paramTypes, ...$params);
}
$stmtCount->execute();
$filteredTotal = (int)($stmtCount->get_result()->fetch_assoc()['cnt'] ?? 0);
$stmtCount->close();

$totalPages = max(1, (int)ceil($filteredTotal / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Fetch paginated rows
$listSql = "
    SELECT 
        ap.*,
        im.item_name,
        m.model_name,
        v.vendor_name,
        u.username AS created_by_name
    FROM assembled_pcs ap
    LEFT JOIN items_master im ON ap.item_master_id = im.id
    LEFT JOIN item_models m ON ap.model_id = m.id
    LEFT JOIN vendors v ON ap.vendor_id = v.id
    LEFT JOIN users u ON ap.created_by = u.id
    $whereSql
    ORDER BY ap.created_at DESC, ap.id DESC
    LIMIT ? OFFSET ?
";
$stmtList = $conn->prepare($listSql);
$listParams = $params;
$listTypes  = $paramTypes . "ii";
$listParams[] = $perPage;
$listParams[] = $offset;
$stmtList->bind_param($listTypes, ...$listParams);
$stmtList->execute();
$resList = $stmtList->get_result();

$assembledList = [];
$pagePcIds = [];
while ($row = $resList->fetch_assoc()) {
    $assembledList[] = $row;
    $pagePcIds[] = (int)$row['id'];
}
$stmtList->close();

// Fetch components ONLY for PCs shown on the current page
$componentsByPc = [];
if (!empty($pagePcIds)) {
    $idPlaceholders = implode(',', array_fill(0, count($pagePcIds), '?'));
    $idTypes = str_repeat('i', count($pagePcIds));
    $stmtComp = $conn->prepare("SELECT * FROM assembled_pc_components WHERE assembled_pc_id IN ($idPlaceholders) ORDER BY id ASC");
    $stmtComp->bind_param($idTypes, ...$pagePcIds);
    $stmtComp->execute();
    $resComp = $stmtComp->get_result();
    while ($c = $resComp->fetch_assoc()) {
        $componentsByPc[$c['assembled_pc_id']][] = $c;
    }
    $stmtComp->close();
}

function buildPageUrl(int $targetPage, string $search, string $statusFilter): string {
    $q = ['page' => $targetPage];
    if ($search !== '') $q['q'] = $search;
    if ($statusFilter !== '') $q['status'] = $statusFilter;
    return 'assembled_pcs_list.php?' . http_build_query($q);
}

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
    max-width: 1400px;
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
    text-decoration: none;
}
.btn-erp-primary:hover { background: var(--erp-navy-dark); color: #fff; }

.btn-erp-cancel {
    height: 38px; border: 1px solid #c8d2db; background: #fff;
    color: #596b7a; border-radius: 6px !important; font-size: .8rem; font-weight: 600;
    display: inline-flex; align-items: center; justify-content: center;
    text-decoration: none;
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
    text-decoration: none;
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
                <p>Search by Parent Asset ID, model, vendor, or any bundled component serial number.</p>
            </div>
        </div>
        <a href="assembled_pcs.php" class="btn btn-erp-primary px-3">
            <i class="bi bi-plus-lg me-1"></i> Assemble New PC
        </a>
    </div>

    <!-- STATS SUMMARY -->
    <div class="row g-3 mb-4">
        <div class="col-md-3 col-6">
            <div class="stat-widget-card" style="--card-accent: #173f63;">
                <div class="title">Total Assembled PCs</div>
                <div class="value"><?= $totalAssembled ?></div>
                <i class="bi bi-pc-display stat-widget-icon"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-widget-card" style="--card-accent: #16a34a;">
                <div class="title">Ready / In Stock</div>
                <div class="value text-success"><?= $readyCount ?></div>
                <i class="bi bi-check2-circle stat-widget-icon"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-widget-card" style="--card-accent: #2563eb;">
                <div class="title">Dispatched</div>
                <div class="value text-primary"><?= $dispatchedCount ?></div>
                <i class="bi bi-send-check stat-widget-icon"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-widget-card" style="--card-accent: #64748b;">
                <div class="title">Scrapped</div>
                <div class="value text-secondary"><?= $scrappedCount ?></div>
                <i class="bi bi-archive stat-widget-icon"></i>
            </div>
        </div>
    </div>

    <!-- FILTER & SEARCH BAR -->
    <form method="GET" class="mb-3 p-3 bg-white rounded-3 border">
        <div class="row g-2 align-items-center">
            <div class="col-md-6">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-light"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Search Parent Asset ID, model, bill no, or component serial number...">
                </div>
            </div>
            <div class="col-md-3">
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="assembled" <?= $statusFilter === 'assembled' ? 'selected' : '' ?>>Assembled (In Stock)</option>
                    <option value="dispatched" <?= $statusFilter === 'dispatched' ? 'selected' : '' ?>>Dispatched</option>
                    <option value="scrapped" <?= $statusFilter === 'scrapped' ? 'selected' : '' ?>>Scrapped</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-erp-primary px-3" style="height: 32px;">Search</button>
                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a href="assembled_pcs_list.php" class="btn btn-erp-cancel px-3" style="height: 32px;">Reset</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <!-- REGISTRY TABLE -->
    <div class="inst-panel overflow-hidden">
        <div class="table-responsive">
            <table class="table table-erp table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Parent Asset ID</th>
                        <th>Item &amp; Model</th>
                        <th>Vendor / Bill</th>
                        <th>Status</th>
                        <th>Amount</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($assembledList)): ?>
                        <?php foreach ($assembledList as $idx => $pc): 
                            $pcComps = $componentsByPc[$pc['id']] ?? [];
                            $statusBadge = 'bg-success-subtle text-success';
                            if ($pc['status'] === 'dispatched') $statusBadge = 'bg-primary-subtle text-primary';
                            elseif ($pc['status'] === 'scrapped') $statusBadge = 'bg-secondary-subtle text-secondary';
                        ?>
                            <tr>
                                <td class="text-muted small"><?= $offset + $idx + 1 ?></td>
                                <td>
                                    <span class="fw-bold text-dark"><?= htmlspecialchars($pc['parent_asset_id']) ?></span>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($pc['item_name'] ?? 'Assembled PC') ?></div>
                                    <div class="small text-muted"><?= htmlspecialchars($pc['model_name'] ?? 'Custom Build') ?></div>
                                </td>
                                <td class="small">
                                    <div><?= !empty($pc['vendor_name']) ? htmlspecialchars($pc['vendor_name']) : '<span class="text-muted">-</span>' ?></div>
                                    <?php if (!empty($pc['bill_no'])): ?>
                                        <div class="text-muted" style="font-size: 0.72rem;">Bill: <?= htmlspecialchars($pc['bill_no']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $statusBadge ?> text-uppercase" style="font-size: 0.68rem;">
                                        <?= htmlspecialchars($pc['status']) ?>
                                    </span>
                                </td>
                                <td class="small fw-semibold text-dark">
                                    <?= ($pc['amount'] !== null && $pc['amount'] !== '') ? '₹' . number_format((float)$pc['amount'], 2) : '<span class="text-muted">-</span>' ?>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="action-btn-erp" title="Inspect Bundle & Serials" onclick='openInspectModal(<?= json_encode($pc) ?>, <?= json_encode($pcComps) ?>)'>
                                            <i class="bi bi-eye"></i>
                                        </button>
                                        <?php if ($user_role === 'SuperAdmin'): ?>
                                            <a href="edit_assembled_pc.php?id=<?= urlencode(encrypt_id((int)$pc['id'])) ?>&return_to=list" class="action-btn-erp" title="Edit Bundle">
                                                <i class="bi bi-pencil-square"></i>
                                            </a>
                                        <?php endif; ?>
                                        <?php if ($pc['status'] === 'assembled'): ?>
                                            <button type="button" class="action-btn-erp danger delete-bundle-btn"
                                                    data-id="<?= $pc['id'] ?>"
                                                    data-tag="<?= htmlspecialchars($pc['parent_asset_id']) ?>"
                                                    title="Delete Bundle">
                                                <i class="bi bi-trash3"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="bi bi-pc-display fs-3 d-block mb-2 opacity-50"></i>
                                No matching assembled PCs found.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- PAGINATION FOOTER -->
        <?php if ($filteredTotal > 0): ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-2 bg-light border-top small">
                <div class="text-muted">
                    Showing <strong><?= $offset + 1 ?></strong>–<strong><?= min($offset + $perPage, $filteredTotal) ?></strong> of <strong><?= $filteredTotal ?></strong> records
                </div>
                <?php if ($totalPages > 1): ?>
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(buildPageUrl($page - 1, $search, $statusFilter)) ?>">Prev</a>
                            </li>
                            <?php
                            $startP = max(1, $page - 2);
                            $endP   = min($totalPages, $page + 2);
                            for ($p = $startP; $p <= $endP; $p++):
                            ?>
                                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= htmlspecialchars(buildPageUrl($p, $search, $statusFilter)) ?>"><?= $p ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(buildPageUrl($page + 1, $search, $statusFilter)) ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

</div>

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
                    window.location.href = `assembled_pcs_list.php?delete=${id}`;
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