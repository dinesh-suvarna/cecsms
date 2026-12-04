<?php
ob_start();
require_once __DIR__ . "/../config/db.php";
include "../includes/session.php";
require_once __DIR__ . '/../config/crypto.php';
$user_id = $_SESSION['user_id'] ?? null;
$user_role = $_SESSION['role'] ?? '';

$page_title = "Dispatch Report";
$page_icon  = "bi-clipboard-data";

/* Role Restriction */
if($user_role !== 'SuperAdmin'){
    echo "<div class='container mt-5'><div class='alert alert-danger text-center'><h5>Access Denied</h5><p>Only Superadmin can view this report.</p></div></div>";
    exit;
}

/* ---------- DECRYPT DEEP-LINK PARAMETERS ---------- */
$highlight_stock_id = 0;
$highlight_dispatch_id = 0;

if (!empty($_GET['stock_id'])) {
    $decrypted = decrypt_id($_GET['stock_id']);

    $highlight_stock_id = ($decrypted !== false && ctype_digit($decrypted))
        ? (int)$decrypted
        : 0;
}

if (!empty($_GET['dispatch_id'])) {
    $decrypted = decrypt_id($_GET['dispatch_id']);

    $highlight_dispatch_id = ($decrypted !== false && ctype_digit($decrypted))
        ? (int)$decrypted
        : 0;
}

$highlight_assembled_id = 0;
if (!empty($_GET['assembled_id'])) {
    $decrypted = decrypt_id($_GET['assembled_id']);
    $highlight_assembled_id = ($decrypted !== false && ctype_digit($decrypted))
        ? (int)$decrypted
        : (ctype_digit((string)$_GET['assembled_id']) ? (int)$_GET['assembled_id'] : 0);
}

/* ---------- HELPER: DYNAMIC CATEGORY & ITEM ICONS ---------- */
if (!function_exists('getCategoryIcon')) {
    function getCategoryIcon(string $category): string {
        $cat = strtolower(trim($category));
        if (str_contains($cat, 'computer') || str_contains($cat, 'pc') || str_contains($cat, 'laptop') || str_contains($cat, 'assembled')) {
            return 'bi-pc-display';
        } elseif (str_contains($cat, 'accessory') || str_contains($cat, 'peripherals')) {
            return 'bi-keyboard';
        } elseif (str_contains($cat, 'network') || str_contains($cat, 'router') || str_contains($cat, 'switch')) {
            return 'bi-box-seam';
        } elseif (str_contains($cat, 'component') || str_contains($cat, 'hardware')) {
            return 'bi-cpu';
        } elseif (str_contains($cat, 'furniture')) {
            return 'bi-lamp';
        } elseif (str_contains($cat, 'mobile') || str_contains($cat, 'phone')) {
            return 'bi-phone';
        }
        return 'bi-folder';
    }
}

if (!function_exists('getItemDetailIcon')) {
    function getItemDetailIcon(?string $itemName, ?string $category = ''): string {
        $name = strtolower(trim($itemName ?? ''));
        $cat  = strtolower(trim($category ?? ''));

        // Remove spaces, hyphens, underscores to match variations like "ip com", "access point", etc.
        $cleanName = str_replace([' ', '-', '_'], '', $name);

        switch (true) {
            // 1. HIGH-PRIORITY SPECIFIC ITEM MATCHES
            case (
                str_contains($cleanName, 'accesspoint') || 
                str_contains($cleanName, 'ipcom') || 
                str_contains($name, 'wifi')
            ):
                return 'bi-wifi';

            case (str_contains($name, 'rack') || str_contains($name, 'server')):
                return 'bi-hdd-rack'; 

            case (str_contains($name, 'switch') || str_contains($name, 'patch panel') || str_contains($name, 'hub')):
                return 'bi-hdd-stack'; 

            case (str_contains($name, 'router')):
                return 'bi-router';

            case (str_contains($name, 'computer') || str_contains($name, 'desktop') || str_contains($name, 'assembled')):
                return 'bi-pc-display';

            case (str_contains($name, 'laptop')):
                return 'bi-laptop';

            case (str_contains($name, 'monitor') || str_contains($name, 'display')):
                return 'bi-display';

            case (str_contains($name, 'printer')):
                return 'bi-printer';

            case (str_contains($name, 'keyboard')):
                return 'bi-keyboard';

            case (str_contains($name, 'mouse')):
                return 'bi-mouse3';

            case (str_contains($name, 'projector')):
                return 'bi-projector'; 

            case (str_contains($name, 'biometric') || str_contains($name, 'fingerprint')):
                return 'bi-person-bounding-box';

            case (str_contains($name, 'ups') || str_contains($name, 'battery')):
                return 'bi-lightning-charge';

            case (str_contains($name, 'table') || str_contains($name, 'desk')):
                return 'bi-table';

            case (str_contains($name, 'chair')):
                return 'bi-person-workspace';

            case (str_contains($name, 'camera') || str_contains($name, 'cctv')):
                return 'bi-camera-video';

            // 2. CATEGORY FALLBACKS 
            case (str_contains($cat, 'computer') || str_contains($cat, 'assembled')):
                return 'bi-pc-display';

            case (str_contains($cat, 'network')):
                return 'bi-box-seam';

            case (str_contains($cat, 'biometric')):
                return 'bi-person-bounding-box';

            case (str_contains($cat, 'mobile') || str_contains($name, 'phone')):
                return 'bi-phone';

            default:
                return 'bi-box-seam';
        }
    }
}

/* Filters */
$from_date = trim($_GET['from_date'] ?? '');
$to_date   = trim($_GET['to_date'] ?? '');
$institution_filter = $_GET['institution_id'] ?? '';

$dateValid = (
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $from_date) &&
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $to_date)
);

$filterSql = "";
if ($dateValid) {
    $filterSql .= " AND dm.dispatch_date BETWEEN '" . $conn->real_escape_string($from_date) . "' AND '" . $conn->real_escape_string($to_date) . "'";
}
if (!empty($institution_filter)) {
    $filterSql .= " AND dm.institution_id = " . (int)$institution_filter;
}

$institutions = $conn->query("SELECT id, institution_name FROM institutions ORDER BY institution_name ASC");

/* Regular Stock Query */
$stockQuery = "
SELECT 
    dm.id AS dispatch_id,
    dm.status,
    dm.dispatch_date,
    dd.quantity,
    im.model_name,
    si.item_name,
    sd.id AS stock_detail_id,
    NULL AS assembled_pc_id,
    sd.serial_number,
    si.category,
    'stock' AS record_source,
    i.institution_name,
    dm.institution_id,
    d.division_name,
    dm.division_id,
    un.unit_name,
    dm.unit_id,
    un.unit_code
FROM dispatch_details dd
LEFT JOIN dispatch_master dm ON dd.dispatch_id = dm.id
LEFT JOIN stock_details sd ON dd.stock_detail_id = sd.id
LEFT JOIN items_master si ON sd.stock_item_id = si.id
LEFT JOIN item_models im ON sd.model_id = im.id
LEFT JOIN institutions i ON dm.institution_id = i.id
LEFT JOIN divisions d ON dm.division_id = d.id
LEFT JOIN units un ON dm.unit_id = un.id
WHERE dd.stock_detail_id IS NOT NULL
$filterSql
ORDER BY dm.id DESC";

/* Assembled PC Query */
$asmQuery = "
SELECT
    dm.id AS dispatch_id,
    dm.status,
    dm.dispatch_date,
    1 AS quantity,
    mdl.model_name,
    COALESCE(im.item_name, 'Assembled PC') AS item_name,
    NULL AS stock_detail_id,
    ap.id AS assembled_pc_id,
    ap.parent_asset_id AS serial_number,
    COALESCE(im.category, 'Computer') AS category,
    'assembled' AS record_source,
    i.institution_name,
    dm.institution_id,
    d.division_name,
    dm.division_id,
    un.unit_name,
    dm.unit_id,
    un.unit_code
FROM dispatch_details dd
INNER JOIN assembled_pcs ap ON dd.assembled_pc_id = ap.id
LEFT JOIN dispatch_master dm ON dd.dispatch_id = dm.id
LEFT JOIN items_master im ON ap.item_master_id = im.id
LEFT JOIN item_models mdl ON ap.model_id = mdl.id
LEFT JOIN institutions i ON dm.institution_id = i.id
LEFT JOIN divisions d ON dm.division_id = d.id
LEFT JOIN units un ON dm.unit_id = un.id
WHERE dd.assembled_pc_id IS NOT NULL
$filterSql
ORDER BY dm.id DESC";

$grouped = [];

$addRowToGrouped = function(array $row) use (&$grouped): void {
    $inst = $row['institution_name'] ?? 'Unknown';
    $div  = $row['division_name'] ?? 'Unknown';
    $unit_label = ($row['unit_code'] ? $row['unit_code'] . " - " : "") . ($row['unit_name'] ?? 'General/Unassigned');

    $model_group = !empty($row['model_name']) ? $row['model_name'] : (!empty($row['item_name']) ? $row['item_name'] : 'Unknown Model');

    $grouped[$inst]['id'] = $row['institution_id'];
    $grouped[$inst]['computer_total'] ??= 0;

    $grouped[$inst]['divisions'][$div]['id'] = $row['division_id'];
    $grouped[$inst]['divisions'][$div]['computer_total'] ??= 0;

    $grouped[$inst]['divisions'][$div]['units'][$unit_label]['id'] = $row['unit_id'];
    $grouped[$inst]['divisions'][$div]['units'][$unit_label]['computer_total'] ??= 0;

    $grouped[$inst]['divisions'][$div]['units'][$unit_label]['models'][$model_group]['rows'][] = $row;
    $grouped[$inst]['divisions'][$div]['units'][$unit_label]['models'][$model_group]['total_qty'] ??= 0;

    $isAssembled = (($row['record_source'] ?? '') === 'assembled');
    $qty = ($isAssembled || !empty($row['serial_number'])) ? 1 : (int)$row['quantity'];

    $grouped[$inst]['divisions'][$div]['units'][$unit_label]['models'][$model_group]['total_qty'] += $qty;

    $catLower = strtolower(trim((string)($row['category'] ?? '')));
    if ($isAssembled || str_contains($catLower, 'computer') || str_contains($catLower, 'assembled')) {
        $grouped[$inst]['computer_total'] += $qty;
        $grouped[$inst]['divisions'][$div]['computer_total'] += $qty;
        $grouped[$inst]['divisions'][$div]['units'][$unit_label]['computer_total'] += $qty;
    }
};

$stockResult = $conn->query($stockQuery);
if ($stockResult) {
    while ($row = $stockResult->fetch_assoc()) {
        $addRowToGrouped($row);
    }
}

$asmResult = $conn->query($asmQuery);
if ($asmResult) {
    while ($row = $asmResult->fetch_assoc()) {
        $addRowToGrouped($row);
    }
}
?>

<style>
    :root {
        --brand-primary: #123b63;
        --brand-navy: #0b2942;
        --brand-white: #ffffff;
        --bg-surface: #f8fafc;
        --card-bg: #ffffff;
        --card-border: #e2e8f0;
        --card-border-hover: #cbd5e1;
        --text-primary: #1e293b;
        --text-body: #475569;
        --text-muted: #64748b;
        --shadow-subtle: 0 1px 3px rgba(15, 23, 42, 0.05);
        --shadow-hover: 0 4px 12px rgba(15, 23, 42, 0.08);
        --transition-smooth: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    }

    html { overflow-y: scroll; scrollbar-gutter: stable; }

    /* Sticky Filter Card */
    .filter-card-modern {
        background: var(--card-bg);
        border: 1px solid var(--card-border);
        border-radius: 8px;
        box-shadow: var(--shadow-subtle);
        overflow: hidden;
    }

    .filter-card-header {
        background-color: var(--brand-navy);
        color: var(--brand-white);
        padding: 0.75rem 1.25rem;
    }

    .form-label-custom {
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: var(--brand-navy);
        margin-bottom: 4px;
        display: flex;
        align-items: center;
        gap: 4px;
    }

    .form-control-custom, .form-select-custom {
        border-radius: 6px;
        border: 1px solid var(--card-border);
        padding: 0.45rem 0.75rem;
        font-size: 0.84rem;
        font-weight: 500;
        color: var(--text-primary);
        background-color: #f8fafc;
        transition: var(--transition-smooth);
    }

    .form-control-custom:focus, .form-select-custom:focus {
        border-color: var(--brand-primary);
        box-shadow: 0 0 0 3px rgba(18, 59, 99, 0.12);
        background-color: #fff;
    }

    .btn-navy {
        background-color: var(--brand-primary);
        color: var(--brand-white) !important;
        border: 1px solid var(--brand-navy);
        border-radius: 6px;
        font-weight: 600;
        font-size: 0.84rem;
        padding: 0.45rem 1rem;
        transition: var(--transition-smooth);
    }

    .btn-navy:hover {
        background-color: var(--brand-navy);
        box-shadow: var(--shadow-subtle);
    }

    .btn-outline-navy {
        background-color: var(--card-bg);
        color: var(--brand-primary) !important;
        border: 1px solid var(--card-border);
        border-radius: 6px;
        font-weight: 600;
        font-size: 0.84rem;
        padding: 0.45rem 1rem;
        transition: var(--transition-smooth);
    }

    .btn-outline-navy:hover {
        background-color: #f1f5f9;
        color: var(--brand-navy) !important;
        border-color: var(--card-border-hover);
    }

    /* Hierarchy Accordion Core UI */
    .institution-card { 
        border: 1px solid var(--card-border) !important;
        border-radius: 8px !important;
        background: var(--card-bg);
        box-shadow: var(--shadow-subtle);
        transition: var(--transition-smooth);
    }

    .inst-header {
        background-color: #ffffff !important;
        border-left: 5px solid var(--brand-navy) !important;
        padding: 0.9rem 1.25rem;
        transition: background 0.2s ease;
    }
    .inst-header:hover { background-color: #f8fafc !important; }

    .division-header { 
        background-color: #f8fafc !important; 
        border: 1px solid var(--card-border);
        border-left: 4px solid var(--brand-primary) !important;
        border-radius: 6px;
        margin: 8px 0;
        padding: 10px 14px !important;
        transition: var(--transition-smooth);
    }
    .division-header:hover { background-color: #f1f5f9 !important; }

    /* Collapsible Unit Card */
    .unit-block {
        background-color: #ffffff;
        border: 1px solid var(--card-border);
        border-left: 3px solid #0284c7;
        border-radius: 6px;
        margin: 6px 0 10px 16px; 
        box-shadow: var(--shadow-subtle);
        overflow: hidden;
    }

    .unit-header {
        padding: 10px 14px;
        background-color: #ffffff;
        transition: background 0.2s ease;
    }
    .unit-header:hover { background-color: #f8fafc; }

    .category-section {
        border: 1px solid var(--card-border);
        border-radius: 6px;
        margin-bottom: 8px;
        overflow: hidden;
    }

    .category-header {
        background-color: #f8fafc;
        border-bottom: 1px solid var(--card-border);
        padding: 8px 12px;
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--brand-navy);
        transition: background 0.2s ease;
    }
    .category-header:hover {
        background-color: #f1f5f9;
    }

    /* Modern Table UI */
    .table-custom {
        table-layout: fixed !important;
        width: 100% !important;
        margin-bottom: 0;
    }

    .table-custom th {
        background-color: #f8fafc !important;
        color: var(--text-muted) !important;
        font-weight: 700;
        text-transform: uppercase;
        font-size: 0.70rem;
        letter-spacing: 0.05em;
        border-bottom: 1px solid var(--card-border);
        padding: 8px 12px;
    }

    .table-custom td {
        padding: 8px 12px;
        font-size: 0.82rem;
        border-bottom: 1px solid #f1f5f9;
        color: var(--text-primary);
    }

    .toggle-icon {
        transition: transform 0.25s ease;
        font-size: 0.8rem;
        color: var(--text-muted); 
    }

    [aria-expanded="true"] .toggle-icon {
        transform: rotate(90deg);
        color: var(--brand-primary);
    }

    .badge-navy {
        background-color: #eff6ff;
        color: var(--brand-primary);
        border: 1px solid #bfdbfe;
        font-weight: 600;
        font-size: 0.75rem;
    }

    .status-dispatched {
        color: #0d9488;
        font-weight: 700;
        font-size: 0.75rem;
        letter-spacing: 0.03em;
    }

    .match-highlight {
    background-color: #fff3cd !important;
    outline: 2px solid #ffc107;
    outline-offset: -2px;
    transition: background-color 0.3s ease;
}

.match-highlight td {
    background-color: #fff3cd !important;
    color: #664d03 !important;
}

.match-group-highlight {
    transition: background-color 0.3s ease;
}

    /* .match-group-highlight {
        background: rgba(255, 193, 7, 0.12); 
        border-left: 4px solid #ffc107 !important;
        border-radius: 6px;
    } */

    .report-row.match-highlight {
        background-color: #fef3c7 !important;
    }

    @media print { 
        .no-print { display: none !important; }
        .collapse { display: block !important; height: auto !important; overflow: visible !important; }
        .toggle-icon { display: none !important; }
        .sticky-top { position: static !important; }
    }
</style>

<div class="container-fluid mt-4 mb-5">

    <!-- Filter Control Bar -->
    <div class="sticky-top no-print mb-4" style="top: 0; z-index: 1030;">
        <div class="card filter-card-modern">
            <div class="filter-card-header d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-semibold text-white d-flex align-items-center gap-2">
                    <i class="bi <?= $page_icon ?>"></i> <?= $page_title ?>
                </h6>
                <span class="badge bg-light text-dark fw-semibold px-2 py-1" style="font-size: 0.72rem;">Dispatch Audit</span>
            </div>
            <div class="card-body p-3">
                <form method="GET" class="row g-2 align-items-end border-bottom pb-3 mb-3">
                    <div class="col-md-3">
                        <label class="form-label-custom"><i class="bi bi-calendar-event me-1"></i>From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-custom w-100" value="<?= htmlspecialchars($from_date) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label-custom"><i class="bi bi-calendar-event me-1"></i>To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-custom w-100" value="<?= htmlspecialchars($to_date) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label-custom"><i class="bi bi-building me-1"></i>Institution</label>
                        <select name="institution_id" class="form-select form-select-custom w-100">
                            <option value="">All Institutions</option>
                            <?php $institutions->data_seek(0); while($inst_row = $institutions->fetch_assoc()): ?>
                                <option value="<?= $inst_row['id'] ?>" <?= $institution_filter == $inst_row['id'] ? 'selected' : '' ?>><?= htmlspecialchars($inst_row['institution_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-navy flex-fill">
                            <i class="bi bi-filter me-1"></i> Apply
                        </button>
                        <a href="dispatch_report.php" class="btn btn-outline-navy flex-fill text-center">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
                        </a>
                    </div>
                </form>

                <div class="row g-2 align-items-center">
                    <div class="col-md-8">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" id="reportSearch" class="form-control form-control-custom border-start-0 ps-0" placeholder="Search by Model, Item, or Serial Number...">
                        </div>
                    </div>
                    <div class="col-md-4 d-flex justify-content-end gap-2">
                        <button type="button" id="globalToggleBtn" class="btn btn-outline-navy w-100" onclick="handleGlobalToggle()">
                            <i class="bi bi-arrows-angle-expand me-1"></i> <span id="toggleText">Expand All</span>
                        </button>
                        <button id="clearHighlightBtn" class="btn btn-warning btn-sm text-nowrap" style="display:none;">
                            <i class="bi bi-x-circle me-1"></i> Clear Match
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Accordion Report Hierarchy -->
    <div id="reportContent">
        <?php foreach($grouped as $institution => $instData): 
            $inst_id = "inst_" . md5($institution); 
        ?>
        <div class="card institution-card overflow-hidden mb-3">
            <div class="card-header inst-header d-flex justify-content-between align-items-center toggle-header" 
                 data-bs-toggle="collapse" data-bs-target="#body_<?= $inst_id ?>" style="cursor:pointer;" aria-expanded="false">
                <h6 class="mb-0 fw-bold d-flex align-items-center gap-2" style="color: var(--brand-navy);">
                    <i class="bi bi-chevron-right toggle-icon"></i>
                    <i class="bi bi-building me-1" style="color: var(--brand-primary);"></i> <?= htmlspecialchars($institution) ?>
                </h6>
                <span class="badge badge-navy rounded-pill px-3 py-1"><?= $instData['computer_total'] ?> PCs</span>
            </div>

            <div id="body_<?= $inst_id ?>" class="collapse">
                <div class="card-body p-3 border-top">
                    <?php foreach($instData['divisions'] as $division => $divData): 
                        $div_id = "div_" . md5($institution . $division);
                    ?>
                        <div class="division-header d-flex justify-content-between align-items-center toggle-header" 
                            data-bs-toggle="collapse" 
                            data-bs-target="#div_body_<?= $div_id ?>" 
                            style="cursor:pointer;" aria-expanded="false">
                            
                            <div class="fw-bold d-flex align-items-center">
                                <i class="bi bi-chevron-right me-2 toggle-icon"></i>
                                <span class="text-dark me-2">
                                    <i class="bi bi-diagram-3 me-2 opacity-50"></i><?= htmlspecialchars($division) ?>
                                </span>
                            </div>

                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-white text-dark border px-2 py-1 me-2" style="font-size: 0.72rem;">
                                    <?= $divData['computer_total'] ?> computers
                                </span>
                                
                                <a href="print_report.php?type=division&id=<?= $divData['id'] ?>" 
                                target="_blank" 
                                class="btn btn-navy btn-sm"
                                onclick="event.stopPropagation(); window.open(this.href, '_blank'); return false;">
                                    <i class="bi bi-file-earmark-pdf me-1"></i> Division Report
                                </a>
                            </div>
                        </div>

                        <div id="div_body_<?= $div_id ?>" class="collapse">
                            <div class="px-2 py-2">
                                <?php foreach($divData['units'] as $unit => $unitData): 
                                    $unit_id = "unit_" . md5($institution . $division . $unit);
                                ?>
                                    <!-- LEVEL 3: UNIT COLLAPSIBLE CONTAINER -->
                                    <div class="unit-block">
                                        <div class="unit-header d-flex justify-content-between align-items-center toggle-header" 
                                             data-bs-toggle="collapse" data-bs-target="#unit_container_<?= $unit_id ?>" style="cursor:pointer;" aria-expanded="false">
                                            <h6 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2" style="font-size: 0.86rem;">
                                                <i class="bi bi-chevron-right toggle-icon"></i>
                                                <i class="bi bi-geo-alt text-secondary"></i>
                                                <?= htmlspecialchars($unit) ?>
                                            </h6>
                                            <div class="d-flex align-items-center gap-3">
                                                <span class="badge bg-light text-dark border" style="font-size:0.7rem;"><?= $unitData['computer_total'] ?> PCs</span>
                                                <a href="print_unit_report.php?id=<?= $unitData['id'] ?>" 
                                                target="_blank" 
                                                class="btn btn-outline-navy btn-sm no-print px-2 py-0" 
                                                onclick="event.stopPropagation(); window.open(this.href, '_blank'); return false;">
                                                    <i class="bi bi-printer me-1"></i> Print Voucher
                                                </a>
                                            </div>
                                        </div>

                                        <div id="unit_container_<?= $unit_id ?>" class="collapse p-3 border-top bg-light">
                                            <?php foreach($unitData['models'] as $modelName => $modelData): 
                                                $model_md5 = md5($institution . $division . $unit . $modelName);
                                                
                                                $firstRow   = reset($modelData['rows']);

                                                $itemIcon   = getItemDetailIcon($firstRow['item_name'] ?? '', $firstRow['category'] ?? '');
                                            ?>
                                                <!-- LEVEL 4: MODEL / CATEGORY COLLAPSIBLE SECTION (DEFAULT COLLAPSED) -->
                                                <div class="category-section bg-white">
                                                    <div class="category-header d-flex justify-content-between align-items-center toggle-header" 
                                                         data-bs-toggle="collapse" data-bs-target="#table_<?= $model_md5 ?>" style="cursor: pointer;" aria-expanded="false">
                                                        <span class="tracking-wider d-flex align-items-center">
                                                            <i class="bi bi-chevron-right me-2 toggle-icon"></i>
                                                            <i class="bi <?= $itemIcon ?> me-2" style="color: var(--brand-primary);"></i><?= htmlspecialchars($firstRow['item_name']) ?>
                                                        </span>
                                                        <span class="badge bg-secondary text-white rounded-pill" style="font-size:0.7rem;"><?= $modelData['total_qty'] ?> Qty</span>
                                                    </div>
                                                    
                                                    <div id="table_<?= $model_md5 ?>" class="collapse bg-white">
                                                        <div class="table-responsive">
                                                            <table class="table table-custom align-middle searchable-table">
                                                                <thead>
                                                                    <tr>
                                                                        <th style="width: 15%;" class="ps-3">ID</th>
                                                                        <th style="width: 20%;">Date</th>
                                                                        <th style="width: 35%;">Item Detail</th>
                                                                        <th style="width: 15%;">Serial / Qty</th>
                                                                        <th style="width: 15%;">Status</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php foreach($modelData['rows'] as $row): 
                                                                        $isAsmRow = (($row['record_source'] ?? '') === 'assembled');

                                                                        $stockDetailId = (int)($row['stock_detail_id'] ?? 0);
                                                                        $assembledPcId = (int)($row['assembled_pc_id'] ?? 0);

                                                                        $rowKey = $isAsmRow
                                                                            ? 'asm-' . $assembledPcId
                                                                            : 'stk-' . $stockDetailId;

                                                                        $detailUrl = $isAsmRow
                                                                            ? "view_stock_details.php?assembled_id=" . urlencode(encrypt_id($assembledPcId))
                                                                            : "view_stock_details.php?highlight_id=" . urlencode(encrypt_id($stockDetailId));
                                                                    ?>
                                                                    <tr class="report-row"
                                                                        data-stock-id="<?= (int)($row['stock_detail_id'] ?? 0) ?>"
                                                                        data-dispatch-id="<?= (int)($row['dispatch_id'] ?? 0) ?>"
                                                                        data-assembled-id="<?= (int)($row['assembled_pc_id'] ?? 0) ?>"
                                                                        data-row-key="<?= htmlspecialchars($rowKey) ?>">
                                                                        <td class="ps-3 text-muted font-monospace">DSP-<?= str_pad($row['dispatch_id'], 4, '0', STR_PAD_LEFT) ?></td>
                                                                        <td class="text-muted"><?= date("d M, Y", strtotime($row['dispatch_date'])) ?></td>
                                                                        <td class="fw-bold item-name" style="color: var(--brand-primary);">
                                                                            <a href="<?= htmlspecialchars($detailUrl) ?>" 
                                                                            class="text-decoration-none hover-link" style="color: var(--brand-primary);">
                                                                                <i class="bi <?= $itemIcon ?> small me-1"></i>
                                                                                <?= htmlspecialchars($row['model_name'] ?? $row['item_name']) ?>
                                                                                <?php if($isAsmRow): ?>
                                                                                    <span class="badge bg-info-subtle text-dark border ms-1" style="font-size:0.68rem;">Assembled PC</span>
                                                                                <?php endif; ?>
                                                                            </a>
                                                                        </td>
                                                                        <td>
                                                                            <?php if(!empty($row['serial_number'])): ?>
                                                                                <span class="text-dark font-monospace fw-normal serial-text"><?= htmlspecialchars($row['serial_number']) ?></span>
                                                                            <?php else: ?>
                                                                                <span class="fw-bold" style="color: var(--brand-primary);"><?= $row['quantity'] ?></span> <small class="text-muted">Units</small>
                                                                            <?php endif; ?>
                                                                        </td>
                                                                        <td class="text-nowrap">
                                                                            <div class="d-flex align-items-center">
                                                                                <i class="bi bi-truck fs-6 me-1" style="color: #0d9488;"></i> 
                                                                                <span class="status-dispatched">DISPATCHED</span>
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                    <?php endforeach; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    let isAllExpanded = false; 

    // Global toggle button logic
    window.handleGlobalToggle = function() {
        isAllExpanded = !isAllExpanded;
        updateToggleUI(isAllExpanded);
    };

    function updateToggleUI(show) {
        const allCollapsibles = document.querySelectorAll('#reportContent .collapse');
        const btn = document.getElementById('globalToggleBtn');
        const txt = document.getElementById('toggleText');
        const icon = btn.querySelector('i');

        allCollapsibles.forEach(el => {
            let bsCollapse = bootstrap.Collapse.getInstance(el) || new bootstrap.Collapse(el, { toggle: false });
            show ? bsCollapse.show() : bsCollapse.hide();
        });

        if (show) {
            txt.innerText = "Collapse All";
            icon.classList.replace('bi-arrows-angle-expand', 'bi-arrows-angle-contract');
            btn.classList.replace('btn-outline-navy', 'btn-navy');
        } else {
            txt.innerText = "Expand All";
            icon.classList.replace('bi-arrows-angle-contract', 'bi-arrows-angle-expand');
            btn.classList.replace('btn-navy', 'btn-outline-navy');
        }
        isAllExpanded = show;
    }

    // Dynamic Search & Smart Filtered Accordion Expansion Logic
    document.getElementById('reportSearch').addEventListener('input', function() {
        let filter = this.value.toUpperCase().trim();
        let rows = document.querySelectorAll('.report-row');

        if (filter.length === 0) {
            // Reset state: Hide all collapsibles and show all structural containers
            document.querySelectorAll('#reportContent .collapse').forEach(el => {
                let bs = bootstrap.Collapse.getInstance(el) || new bootstrap.Collapse(el, { toggle: false });
                bs.hide();
            });
            document.querySelectorAll('.report-row, .category-section, .unit-block, .division-header, .institution-card').forEach(el => {
                el.style.display = "";
            });
            updateToggleUI(false); 
            return;
        }

        // Hide structural blocks initially during search
        document.querySelectorAll('.institution-card, .unit-block, .category-section').forEach(el => {
            el.style.display = "none";
        });

        rows.forEach(row => {
            let itemName = row.querySelector('.item-name').textContent.toUpperCase();
            let serial = row.querySelector('.serial-text') ? row.querySelector('.serial-text').textContent.toUpperCase() : "";
            
            if (itemName.indexOf(filter) > -1 || serial.indexOf(filter) > -1) {
                row.style.display = "";
                
                // Show matching row's immediate section and parent blocks
                let catSection = row.closest('.category-section');
                if (catSection) catSection.style.display = "";

                let unitBlock = row.closest('.unit-block');
                if (unitBlock) unitBlock.style.display = "";

                let instCard = row.closest('.institution-card');
                if (instCard) instCard.style.display = "";

                expandMatchingParents(row);
            } else {
                row.style.display = "none";
            }
        });
    });

    // Recursively expand parent accordions for matched elements
    function expandMatchingParents(el) {
        let parent = el.closest('.collapse');
        while (parent) {
            let bsCollapse = bootstrap.Collapse.getInstance(parent) || new bootstrap.Collapse(parent, { toggle: false });
            bsCollapse.show();
            parent = parent.parentElement.closest('.collapse');
        }
    }
});

// Deep link highlight handler
window.addEventListener("load", function () {

    const stockId = <?= json_encode($highlight_stock_id) ?>;
    const dispatchId = <?= json_encode($highlight_dispatch_id) ?>;
    const assembledId = <?= json_encode($highlight_assembled_id) ?>;

    let rows = [];

    if (assembledId > 0) {
        rows = Array.from(document.querySelectorAll(
            `.report-row[data-assembled-id="${assembledId}"]`
        ));
    } else if (stockId > 0) {
        rows = Array.from(document.querySelectorAll(
            `.report-row[data-stock-id="${stockId}"]`
        ));
    }

    // Narrow down to the exact dispatch record
    if (dispatchId > 0) {
        rows = rows.filter(row =>
            row.dataset.dispatchId === String(dispatchId)
        );
    }

    if (rows.length === 0) return;

    setTimeout(() => {

        const affectedUnits = new Set();

        rows.forEach((row) => {

            const collapses = [];
            let parent = row.closest(".collapse");

            while (parent) {
                collapses.push(parent);
                parent = parent.parentElement
                    ? parent.parentElement.closest(".collapse")
                    : null;
            }

            // Expand from outermost container to innermost panel
            collapses.reverse().forEach((el) => {
                const bsCollapse = bootstrap.Collapse.getOrCreateInstance(
                    el,
                    { toggle: false }
                );
                bsCollapse.show();
            });

            row.classList.add("match-highlight");

            if (!row.querySelector(".match-badge")) {
                row.insertAdjacentHTML(
                    "beforeend",
                    "<span class='badge bg-warning text-dark ms-2 match-badge'>Matched</span>"
                );
            }

            const unitBlock = row.closest(".unit-block");
            if (unitBlock) affectedUnits.add(unitBlock);

        });

        affectedUnits.forEach(unit =>
            unit.classList.add("match-group-highlight")
        );

        setTimeout(() => {
            rows[0].scrollIntoView({
                behavior: "smooth",
                block: "center"
            });
        }, 700);

        const clearBtn = document.getElementById("clearHighlightBtn");
        if (clearBtn) {
            clearBtn.style.display = "inline-block";
        }

    }, 300);
});


// Clear highlight button
const clearHighlightBtn = document.getElementById("clearHighlightBtn");

if (clearHighlightBtn) {
    clearHighlightBtn.addEventListener("click", function () {

        document.querySelectorAll(".match-highlight").forEach(row => {
            row.classList.remove("match-highlight");

            const badge = row.querySelector(".match-badge");
            if (badge) badge.remove();
        });

        document.querySelectorAll(".match-group-highlight").forEach(unit => {
            unit.classList.remove("match-group-highlight");
        });

        this.style.display = "none";
    });
}
</script>

<?php
$content = ob_get_clean();
include "stocklayout.php";
?>