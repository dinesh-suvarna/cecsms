<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../includes/functions.php";
include "../includes/session.php";

date_default_timezone_set('Asia/Kolkata'); 

$page_title = "Detailed Computer Configuration Report";

// Determine user role and session division context
$role = $_SESSION['role'] ?? '';
$session_division_id = $_SESSION['division_id'] ?? null;
$is_admin_view = ($role === 'SuperAdmin');

if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['SuperAdmin', 'Admin']) || (!$is_admin_view && empty($session_division_id))) {
    header("Location: ../index.php");
    exit();
}

// 1. Get Filters based on role permissions
if (!$is_admin_view) {
    $f_inst = '';
    $f_dept = $session_division_id;
} else {
    $f_inst = $_GET['inst'] ?? '';
    $f_dept = $_GET['dept'] ?? '';
}
$f_unit = $_GET['unit'] ?? '';
$f_search = trim($_GET['search'] ?? '');

// Dynamic Title & Header details
$filter_parts = [];
if ($f_dept) {
    $res = $conn->query("SELECT division_name FROM divisions WHERE id = '$f_dept'");
    if($row = $res->fetch_assoc()) $filter_parts[] = $row['division_name'];
}
if ($f_unit) {
    $res = $conn->query("SELECT unit_code, unit_name FROM units WHERE id = '$f_unit'");
    if($row = $res->fetch_assoc()) {
        $filter_parts[] = htmlspecialchars(($row['unit_code'] ? $row['unit_code'] . " - " : "") . $row['unit_name']);
    }
}
$filter_display = !empty($filter_parts) ? implode(" | ", $filter_parts) : ($is_admin_view ? "All Institutions & Units" : "Division Inventory");

// 2. Querying Stock, Assembled PCs, Assets & Hardware Specifications
$inst_cond = $f_inst ? " AND dm.institution_id = '$f_inst'" : "";
$dept_cond = $f_dept ? " AND dm.division_id = '$f_dept'" : "";
$unit_cond = $f_unit ? " AND dm.unit_id = '$f_unit'" : "";

$stock_search_cond = "";
$asm_search_cond   = "";
if ($f_search !== '') {
    $safe_search = $conn->real_escape_string($f_search);
    $stock_search_cond = " AND (
        im.item_name LIKE '%$safe_search%' OR 
        m.model_name LIKE '%$safe_search%' OR 
        m.processor LIKE '%$safe_search%' OR 
        ss.processor LIKE '%$safe_search%' OR 
        sd.serial_number LIKE '%$safe_search%' OR
        da.division_asset_id LIKE '%$safe_search%'
    )";
    $asm_search_cond = " AND (
        COALESCE(im.item_name, 'Assembled PC') LIKE '%$safe_search%' OR 
        m.model_name LIKE '%$safe_search%' OR 
        m.processor LIKE '%$safe_search%' OR 
        ap.parent_asset_id LIKE '%$safe_search%' OR
        da.division_asset_id LIKE '%$safe_search%' OR
        EXISTS (
            SELECT 1 FROM assembled_pc_components c
            WHERE c.assembled_pc_id = ap.id
              AND (c.serial_number LIKE '%$safe_search%' OR c.component_spec LIKE '%$safe_search%')
        )
    )";
}

// Query fetching each individual stock unit and assembled PC (Row-by-Row)
$query = "
    SELECT * FROM (
        SELECT 
            im.item_name,
            COALESCE(m.model_name, 'Generic Model') AS model_name,
            COALESCE(ss.processor, m.processor, 'N/A') AS processor,
            COALESCE(ss.ram, m.ram, 'N/A') AS ram,
            CONCAT_WS(' ', COALESCE(ss.storage_size, m.storage_size, ''), COALESCE(ss.storage_type, m.storage_type, '')) AS storage_info,
            sd.serial_number,
            COALESCE(da.division_asset_id, 'N/A') AS division_asset_id
        FROM dispatch_master dm
        JOIN dispatch_details dd ON dm.id = dd.dispatch_id
        JOIN stock_details sd ON dd.stock_detail_id = sd.id
        LEFT JOIN division_assets da ON dd.id = da.dispatch_detail_id AND sd.id = da.stock_detail_id
        JOIN items_master im ON sd.stock_item_id = im.id
        LEFT JOIN item_models m ON sd.model_id = m.id
        LEFT JOIN stock_specifications ss ON sd.id = ss.stock_detail_id
        LEFT JOIN units u ON dm.unit_id = u.id
        WHERE im.category = 'Computer' $inst_cond $dept_cond $unit_cond $stock_search_cond

        UNION ALL

        SELECT 
            COALESCE(im.item_name, 'Assembled PC') AS item_name,
            COALESCE(m.model_name, 'Custom Build') AS model_name,
            COALESCE(
                (SELECT GROUP_CONCAT(c.component_spec SEPARATOR ', ')
                 FROM assembled_pc_components c
                 WHERE c.assembled_pc_id = ap.id
                   AND (LOWER(c.component_type) LIKE '%cpu%' OR LOWER(c.component_type) LIKE '%processor%')),
                m.processor,
                'N/A'
            ) AS processor,
            COALESCE(
                (SELECT GROUP_CONCAT(c.component_spec SEPARATOR ', ')
                 FROM assembled_pc_components c
                 WHERE c.assembled_pc_id = ap.id
                   AND (LOWER(c.component_type) LIKE '%ram%' OR LOWER(c.component_type) LIKE '%memory%')),
                m.ram,
                'N/A'
            ) AS ram,
            COALESCE(
                (SELECT GROUP_CONCAT(c.component_spec SEPARATOR ', ')
                 FROM assembled_pc_components c
                 WHERE c.assembled_pc_id = ap.id
                   AND (LOWER(c.component_type) LIKE '%storage%' OR LOWER(c.component_type) LIKE '%ssd%' OR LOWER(c.component_type) LIKE '%hdd%' OR LOWER(c.component_type) LIKE '%nvme%')),
                NULLIF(TRIM(CONCAT_WS(' ', COALESCE(m.storage_size, ''), COALESCE(m.storage_type, ''))), ''),
                'N/A'
            ) AS storage_info,
            ap.parent_asset_id AS serial_number,
            COALESCE(da.division_asset_id, 'N/A') AS division_asset_id
        FROM dispatch_master dm
        JOIN dispatch_details dd ON dm.id = dd.dispatch_id
        JOIN assembled_pcs ap ON dd.assembled_pc_id = ap.id
        LEFT JOIN division_assets da ON dd.id = da.dispatch_detail_id AND ap.id = da.assembled_pc_id
        LEFT JOIN items_master im ON ap.item_master_id = im.id
        LEFT JOIN item_models m ON ap.model_id = m.id
        LEFT JOIN units u ON dm.unit_id = u.id
        WHERE ap.status != 'scrapped' $inst_cond $dept_cond $unit_cond $asm_search_cond
    ) AS combined_configs
    ORDER BY item_name ASC, division_asset_id ASC
";

$result = $conn->query($query);
$config_rows = [];
$total_systems = 0;

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        if(trim($row['storage_info']) === '') {
            $row['storage_info'] = 'N/A';
        }
        $config_rows[] = $row;
        $total_systems++;
    }
}

ob_start();
?>

<style>
    :root {
        --brand-primary: #123b63;
        --brand-navy: #0b2942;
        --brand-white: #ffffff;
        --bg-surface: #f3f5f7;
        --card-bg: #ffffff;
        --card-border: #d9e0e7;
        --card-border-hover: #b8c5d1;
        --text-primary: #18344d;
        --text-body: #4b5f72;
        --text-muted: #6b7c8c;
        --shadow-subtle: 0 1px 2px rgba(20, 45, 70, 0.06);
        --transition-smooth: all 0.18s ease;
    }

    .filter-card-modern {
        background: var(--card-bg);
        border: 1px solid var(--card-border);
        border-radius: 6px;
        box-shadow: var(--shadow-subtle);
        overflow: hidden;
    }

    .filter-card-header {
        background-color: var(--brand-navy);
        color: var(--brand-white);
        padding: 0.75rem 1.25rem;
        border-top-left-radius: 5px;
        border-top-right-radius: 5px;
    }

    .form-label-custom {
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: var(--brand-navy);
        margin-bottom: 6px;
        display: flex;
        align-items: center;
        gap: 4px;
    }

    .form-control-custom, .form-select-custom, .auto-resize-select {
        border-radius: 4px;
        border: 1px solid var(--card-border);
        padding: 0.5rem 0.8rem;
        font-size: 0.85rem;
        font-weight: 500;
        color: var(--text-primary);
        background-color: #f8fafc;
        transition: var(--transition-smooth);
        max-width: none !important;
        min-width: 140px;
        box-sizing: border-box;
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
        border-radius: 4px;
        font-weight: 500;
        font-size: 0.85rem;
        padding: 0.5rem 1.2rem;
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
        border-radius: 4px;
        font-weight: 500;
        font-size: 0.85rem;
        padding: 0.5rem 1.2rem;
        transition: var(--transition-smooth);
    }

    .btn-outline-navy:hover {
        background-color: #eef3f7;
        color: var(--brand-navy) !important;
        border-color: var(--card-border-hover);
    }

    .kpi-card {
        background: var(--card-bg);
        border: 1px solid var(--card-border);
        border-radius: 6px;
        padding: 1rem 1.25rem;
        box-shadow: var(--shadow-subtle);
        border-left: 4px solid var(--brand-primary);
    }

    .report-card { 
        border: none !important; 
        border-radius: 0; 
        background: #fff; 
        box-shadow: none !important;
    }
    
    .table-clean { 
        border-collapse: collapse !important; 
        width: 100%; 
    }
    
    .table-clean th, .table-clean td { 
        border: 1px solid #000000 !important; 
        padding: 8px 10px;
        color: #000000 !important;
    }
    
    .table-clean thead th { 
        background-color: #ffffff !important; 
        text-transform: uppercase; 
        font-size: 0.82rem;
        font-weight: 700;
    }

    .config-badge {
        font-size: 0.75rem;
        background: #edf2f7;
        color: var(--text-primary);
        border: 1px solid #dbe2ef;
        padding: 2px 6px;
        border-radius: 4px;
        display: inline-block;
        font-weight: 600;
    }

    .remarks-cell { display: none; } 

    .pdf-export .remarks-cell {
        display: table-cell !important;
        width: 15%;
    }

    .pdf-export .pdf-signature-area {
        display: block !important;
    }

    .sig-line-box {
        width: 100%;
        height: 2px;
        margin-bottom: 6px;
    }

    @media print {
        header, footer, nav, .sidebar, .navbar, .no-print, .btn, .topbar, #sidebar-wrapper, .nav-container, .kpi-section { 
            display: none !important; 
        }

        body, .main-content, #page-content-wrapper, .content-wrapper, #content {
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            left: 0 !important;
            position: relative !important;
            background: #fff !important;
        }

        .container-fluid { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
        .report-card { border: none !important; padding: 0 !important; }

        .table-clean tr {
            page-break-inside: avoid !important;
            break-inside: avoid !important;
        }

        .table-clean thead {
            display: table-header-group !important;
        }

        .config-badge {
            background: transparent !important;
            border: none !important;
            padding: 0 !important;
            color: #000 !important;
            font-weight: normal !important;
        }

        .signature-block {
            page-break-before: auto !important;
            page-break-inside: avoid !important;
            break-inside: avoid !important;
            margin-top: 50px !important;
            padding-top: 0 !important;
            border: none !important;
        }

        .pdf-export .remarks-cell {
            display: table-cell !important;
        }

        .pdf-export .pdf-signature-area {
            display: block !important;
        }

        @page { 
            size: A4 landscape;
            margin: 1cm; 
        }
    }
</style>

<div class="container-fluid mt-4 mb-5">
    
    <!-- Filter Card -->
    <div class="card mb-4 no-print filter-card-modern">
        <div class="filter-card-header d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-semibold text-white d-flex align-items-center gap-2">
                <i class="bi bi-cpu"></i> Detailed Computer Hardware Configuration Report
            </h6>
            <span class="badge bg-light text-dark fw-semibold px-2 py-1" style="font-size: 0.72rem; border-radius: 4px;">IT Inventory</span>
        </div>
        <div class="card-body p-3">
            <form method="GET" id="filterForm" class="p-3">
                <?php if ($is_admin_view): ?>
                <!-- SuperAdmin Row 1: Institution & Division -->
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label-custom"><i class="bi bi-building me-1"></i>Institution</label>
                        <select name="inst" class="form-select form-select-custom w-100" onchange="this.form.submit()" title="Select Institution">
                            <option value="">All Institutions</option>
                            <?php 
                            $insts = $conn->query("SELECT id, institution_name FROM institutions WHERE status='Active'");
                            while($i = $insts->fetch_assoc()) echo "<option value='{$i['id']}' ".($f_inst==$i['id']?'selected':'').">{$i['institution_name']}</option>";
                            ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-custom"><i class="bi bi-diagram-3 me-1"></i>Division / Dept</label>
                        <select name="dept" class="form-select form-select-custom w-100" onchange="this.form.submit()" title="Select Division">
                            <option value="">All Divisions / Departments</option>
                            <?php 
                            $d_where = $f_inst ? "AND institution_id = '$f_inst'" : "";
                            $depts = $conn->query("SELECT id, division_name FROM divisions WHERE status='Active' $d_where");
                            while($d = $depts->fetch_assoc()) echo "<option value='{$d['id']}' ".($f_dept==$d['id']?'selected':'').">{$d['division_name']}</option>";
                            ?>
                        </select>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Row for Unit & Search (Flex layout) -->
                <div class="d-flex flex-wrap align-items-end gap-3">
                    <div style="flex: 1 1 300px;">
                        <label class="form-label-custom"><i class="bi bi-door-open me-1"></i>Unit / Lab</label>
                        <select name="unit" class="form-select form-select-custom auto-resize-select" style="padding-right: 35px;" onchange="this.form.submit()" title="Select Unit">
                            <option value="">All Units / Labs</option>
                            <?php 
                            if ($is_admin_view) {
                                $u_where = $f_dept ? "AND division_id = '$f_dept'" : "";
                            } else {
                                $u_where = "AND division_id = '$session_division_id'";
                            }
                            $units = $conn->query("SELECT id, unit_name, unit_code FROM units WHERE status='Active' $u_where");
                            while($u = $units->fetch_assoc()) {
                                $u_label = $u['unit_code'] ? $u['unit_code'] . " - " . $u['unit_name'] : $u['unit_name'];
                                echo "<option value='{$u['id']}' ".($f_unit==$u['id']?'selected':'').">{$u_label}</option>";
                            }
                            ?>
                        </select>
                    </div>

                    <div style="flex: 1 1 300px;">
                        <label class="form-label-custom"><i class="bi bi-search me-1"></i>Search Asset ID / Serial</label>
                        <input type="text" name="search" class="form-control form-control-custom w-100" placeholder="e.g. Asset ID, Serial, Model..." value="<?= htmlspecialchars($f_search) ?>">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                    <button type="submit" class="btn btn-navy">
                        <i class="bi bi-filter me-1"></i> Apply Filters
                    </button>
                    <div class="d-flex gap-2">
                        <button type="button" onclick="downloadPDF()" class="btn btn-outline-navy">
                            <i class="bi bi-file-earmark-pdf me-1"></i> Export PDF
                        </button>
                        <button type="button" onclick="triggerPrint()" class="btn btn-navy">
                            <i class="bi bi-printer me-1"></i> Print Report
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Analytics Card -->
    <div class="row g-3 mb-4 no-print kpi-section">
        <div class="col-md-4">
            <div class="kpi-card">
                <div class="text-muted small fw-bold text-uppercase">Total Computer Records</div>
                <div class="h3 fw-bold my-1" style="color: var(--brand-primary);"><?= inr($total_systems) ?></div>
                <div class="small text-muted"><i class="bi bi-pc-display me-1"></i> Listed individual assets</div>
            </div>
        </div>
    </div>

    <!-- Printable & PDF Export Area -->
    <div class="report-card p-4" id="printableReport">
        <div class="text-center mb-4">
            <img src="../admin/assets/header.PNG" alt="Header" style="width:100%; max-width:850px;" class="mb-3">
            
            <h4 class="fw-bold text-uppercase mb-1">Computer Hardware Specification Report</h4>
            <h6 class="text-dark fw-bold mb-1"><?= $filter_display ?></h6>
            <p class="text-muted small">Report Generated: <?= date('d-m-Y h:i A') ?></p>
        </div>

        <table class="table table-bordered table-clean align-middle">
            <thead>
                <tr>
                    <th class="text-center" width="5%">Sl.No</th>
                    <th width="20%">Item Name & Model</th>
                    <th width="15%">Serial Number</th>
                    <th width="16%">Asset Tag ID</th>
                    <th width="15%">Processor / CPU</th>
                    <th width="10%">RAM</th>
                    <th width="12%">Storage</th>
                    <th class="remarks-header remarks-cell">Remarks</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $sl = 1;
                if(!empty($config_rows)):
                    foreach($config_rows as $row): ?>
                    <tr>
                        <td class="text-center"><?= $sl++ ?></td>
                        <td class="fw-bold">
                            <?= htmlspecialchars($row['item_name']) ?>
                            <div class="small text-muted fw-normal"><?= htmlspecialchars($row['model_name']) ?></div>
                        </td>
                        <td class="font-monospace small"><?= htmlspecialchars($row['serial_number'] ?: 'N/A') ?></td>
                        <td class="fw-bold text-dark">
                            <?= htmlspecialchars($row['division_asset_id']) ?>
                        </td>
                        <td><span class="config-badge"><?= htmlspecialchars($row['processor']) ?></span></td>
                        <td><span class="config-badge"><?= htmlspecialchars($row['ram']) ?></span></td>
                        <td><span class="config-badge"><?= htmlspecialchars($row['storage_info']) ?></span></td>
                        <td class="remarks-cell"></td>
                    </tr>
                <?php endforeach; 
                else: ?>
                    <tr><td colspan="8" class="text-center py-5 text-muted">No computer asset records found matching your selection.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- Clean Signatures Area -->
        <div class="d-none d-print-block pdf-signature-area signature-block">
            <div class="d-flex justify-content-between">
                <div class="text-center" style="width: 200px;">
                    <svg class="sig-line-box"><line x1="0" y1="1" x2="200" y2="1" stroke="#000000" stroke-width="1.5"/></svg>
                    <small class="fw-bold">Lab Incharge</small>
                </div>
                <div class="text-center" style="width: 200px;">
                    <svg class="sig-line-box"><line x1="0" y1="1" x2="200" y2="1" stroke="#000000" stroke-width="1.5"/></svg>
                    <small class="fw-bold">System Administrator</small>
                </div>
                <div class="text-center" style="width: 200px;">
                    <svg class="sig-line-box"><line x1="0" y1="1" x2="200" y2="1" stroke="#000000" stroke-width="1.5"/></svg>
                    <small class="fw-bold">HoD / Director</small>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function autoResizeSelect(selectElement) {
    if (!selectElement) return;

    selectElement.style.width = '100%';
    const parentWidth = selectElement.parentElement.clientWidth;

    const tempSpan = document.createElement('span');
    tempSpan.style.visibility = 'hidden';
    tempSpan.style.position = 'absolute';
    tempSpan.style.whiteSpace = 'nowrap';

    const style = window.getComputedStyle(selectElement);
    tempSpan.style.font = style.font;
    tempSpan.style.fontSize = style.fontSize;
    tempSpan.style.fontFamily = style.fontFamily;
    tempSpan.style.fontWeight = style.fontWeight;

    const selectedText = selectElement.options[selectElement.selectedIndex]?.text || '';
    tempSpan.textContent = selectedText;

    document.body.appendChild(tempSpan);

    const calculatedWidth = Math.ceil(tempSpan.getBoundingClientRect().width) + 50;
    const finalWidth = Math.max(parentWidth, calculatedWidth);
    selectElement.style.width = `${finalWidth}px`;

    document.body.removeChild(tempSpan);
}

document.addEventListener('DOMContentLoaded', () => {
    const filterForm = document.getElementById('filterForm');
    
    const navEntries = performance.getEntriesByType('navigation');
    const isReload = navEntries.length > 0 && navEntries[0].type === 'reload';

    if (isReload && filterForm) {
        const dynamicDropdowns = filterForm.querySelectorAll('.auto-resize-select');
        dynamicDropdowns.forEach(select => {
            select.selectedIndex = 0;
            autoResizeSelect(select);
        });
        
        const searchInput = filterForm.querySelector('input[name="search"]');
        if (searchInput) searchInput.value = '';

        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.pathname);
        }
    } else {
        const dynamicDropdowns = document.querySelectorAll('.auto-resize-select');
        dynamicDropdowns.forEach(select => {
            autoResizeSelect(select);
            select.addEventListener('change', (e) => autoResizeSelect(e.target));
        });
    }
});

function downloadPDF() {
    const element = document.getElementById('printableReport');
    element.classList.add('pdf-export');
    window.print();
    setTimeout(() => {
        element.classList.remove('pdf-export');
    }, 1000);
}

function triggerPrint() {
    const element = document.getElementById('printableReport');
    element.classList.remove('pdf-export');
    window.print();
}
</script>

<?php 
$content = ob_get_clean(); 
include "../admin/adminlayout.php"; 
?>
```[cite: 8]