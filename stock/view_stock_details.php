<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/crypto.php";
require_once __DIR__ . "/../includes/functions.php";
$page_title = "View Stock Details";
$page_icon  = "bi-clipboard-data";

/* ---------- DECRYPT DEEP-LINK PARAMETERS ---------- */
$highlight_id = 0;
$assembled_id = 0;

if (!empty($_GET['highlight_id'])) {
    $decrypted = decrypt_id($_GET['highlight_id']);

    $highlight_id = ($decrypted !== false && ctype_digit($decrypted))
        ? (int)$decrypted
        : 0;
}

if (!empty($_GET['assembled_id'])) {
    $decrypted = decrypt_id($_GET['assembled_id']);

    $assembled_id = ($decrypted !== false && ctype_digit($decrypted))
        ? (int)$decrypted
        : 0;
}

/* ---------- HELPER: DYNAMIC CATEGORY & ITEM ICONS ---------- */
if (!function_exists('getCategoryIcon')) {
    function getCategoryIcon(string $category): string {
        $cat = strtolower(trim($category));
        if (str_contains($cat, 'computer') || str_contains($cat, 'pc') || str_contains($cat, 'laptop')) {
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

        $cleanName = str_replace([' ', '-', '_'], '', $name);

        switch (true) {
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

            case (str_contains($name, 'computer') || str_contains($name, 'desktop')):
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

            case (str_contains($cat, 'computer')):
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

/* ---------- HELPER: KEYBOARD <-> MOUSE 0.00 COMBO INFERENCE & CAPPED COMPLETE PC COST ---------- */
if (!function_exists('makeBatchKey')) {
    function makeBatchKey(int $vendorId, ?string $billNo, ?string $poNumber): string {
        $bNorm  = strtoupper(trim((string)($billNo ?? '')));
        $poNorm = strtoupper(trim((string)($poNumber ?? '')));
        if ($vendorId <= 0 || $bNorm === '') {
            return '';
        }
        return $vendorId . '|' . $bNorm . '|' . $poNorm;
    }
}

if (!function_exists('getComboRole')) {
    function getComboRole(?string $itemName): ?string {
        $name = strtolower(trim($itemName ?? ''));
        if ($name === '') {
            return null;
        }
        if (str_contains($name, 'keyboard')) {
            return 'keyboard';
        }
        if (str_contains($name, 'mouse')) {
            return 'mouse';
        }
        return null;
    }
}

if (!function_exists('getPeripheralBucket')) {
    function getPeripheralBucket(?string $itemName, ?string $category): string {
        $name = strtolower(trim($itemName ?? ''));
        $cat  = strtolower(trim($category ?? ''));

        if (str_contains($name, 'monitor') || str_contains($name, 'display')) {
            return 'monitor';
        }
        if (str_contains($name, 'keyboard')) {
            return 'keyboard';
        }
        if (str_contains($name, 'mouse')) {
            return 'mouse';
        }
        return $cat !== '' ? $cat : 'accessory';
    }
}

if (!function_exists('buildComboReferenceLookup')) {
    function buildComboReferenceLookup(mysqli $conn): array {
        $refs = [];
        $sql = "
            SELECT
                sd.vendor_id,
                sd.po_number,
                sd.bill_no,
                sd.quantity,
                sd.amount,
                im.item_name,
                im.stock_type
            FROM stock_details sd
            INNER JOIN items_master im ON sd.stock_item_id = im.id
            WHERE (
                LOWER(im.item_name) LIKE '%keyboard%'
                OR LOWER(im.item_name) LIKE '%mouse%'
            )
            AND sd.amount IS NOT NULL
            AND sd.amount > 0
        ";
        $res = $conn->query($sql);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $role = getComboRole($r['item_name'] ?? '');
                $vendorId = (int)($r['vendor_id'] ?? 0);
                $poNorm   = strtoupper(trim((string)($r['po_number'] ?? '')));
                $billNorm = strtoupper(trim((string)($r['bill_no'] ?? '')));
                if ($role === null || $vendorId <= 0 || $billNorm === '') {
                    continue;
                }

                $qty = (int)($r['quantity'] ?? 1);
                $amt = (float)($r['amount'] ?? 0);
                $unitCost = (($r['stock_type'] ?? 'serial') === 'non_serial' && $qty > 0)
                    ? ($amt / $qty)
                    : $amt;

                $keyWithPo    = $vendorId . '|' . $billNorm . '|' . $poNorm;
                $keyWithoutPo = $vendorId . '|' . $billNorm . '|';

                $refs[$keyWithPo][$role][] = $unitCost;
                if ($poNorm !== '') {
                    $refs[$keyWithoutPo][$role][] = $unitCost;
                }
            }
        }
        return $refs;
    }
}

if (!function_exists('resolveRowCostDisplay')) {
    function resolveRowCostDisplay(array $row, array $comboRefs): array {
        $rawAmt   = (float)($row['amount'] ?? 0);
        $role     = getComboRole($row['item_name'] ?? '');
        $vendorId = (int)($row['vendor_id'] ?? 0);
        $poNorm   = strtoupper(trim((string)($row['po_number'] ?? '')));
        $billNorm = strtoupper(trim((string)($row['bill_no'] ?? '')));

        if ($rawAmt <= 0 && $role !== null && $vendorId > 0 && $billNorm !== '') {
            $partnerRole  = ($role === 'keyboard') ? 'mouse' : 'keyboard';
            $partnerLabel = ($partnerRole === 'keyboard') ? 'Keyboard' : 'Mouse';

            $keyWithPo    = $vendorId . '|' . $billNorm . '|' . $poNorm;
            $keyWithoutPo = $vendorId . '|' . $billNorm . '|';

            $partnerAmounts = [];
            if ($poNorm !== '' && !empty($comboRefs[$keyWithPo][$partnerRole])) {
                $partnerAmounts = $comboRefs[$keyWithPo][$partnerRole];
            } elseif (!empty($comboRefs[$keyWithoutPo][$partnerRole])) {
                $partnerAmounts = $comboRefs[$keyWithoutPo][$partnerRole];
            }

            if (!empty($partnerAmounts)) {
                $sharedUnitCost = array_sum($partnerAmounts) / count($partnerAmounts);
                return [
                    'display_amount' => round($sharedUnitCost, 2),
                    'is_shared'      => true,
                    'shared_with'    => $partnerLabel,
                ];
            }
        }

        return [
            'display_amount' => round($rawAmt, 2),
            'is_shared'      => false,
            'shared_with'    => null,
        ];
    }
}

if (!function_exists('buildPeripheralBatchBuckets')) {
    function buildPeripheralBatchBuckets(mysqli $conn): array {
        $bucketsByBatch = [];
        $sql = "
            SELECT
                sd.vendor_id,
                sd.po_number,
                sd.bill_no,
                sd.quantity,
                sd.amount,
                im.item_name,
                im.category,
                im.stock_type
            FROM stock_details sd
            INNER JOIN items_master im ON sd.stock_item_id = im.id
            WHERE (
                LOWER(TRIM(im.category)) = 'accessory'
                OR LOWER(im.item_name) LIKE '%monitor%'
                OR LOWER(im.item_name) LIKE '%keyboard%'
                OR LOWER(im.item_name) LIKE '%mouse%'
            )
            AND sd.amount IS NOT NULL
            AND sd.amount > 0
        ";
        $res = $conn->query($sql);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $batchKey = makeBatchKey(
                    (int)($r['vendor_id'] ?? 0),
                    $r['bill_no'] ?? '',
                    $r['po_number'] ?? ''
                );
                if ($batchKey === '') {
                    continue;
                }

                $isNonSerial = (($r['stock_type'] ?? 'serial') === 'non_serial');
                $units = $isNonSerial ? max(1, (int)($r['quantity'] ?? 1)) : 1;
                $amt = (float)($r['amount'] ?? 0);
                $unitCost = $isNonSerial ? ($amt / $units) : $amt;
                $bucket = getPeripheralBucket($r['item_name'] ?? '', $r['category'] ?? '');

                if (!isset($bucketsByBatch[$batchKey][$bucket])) {
                    $bucketsByBatch[$batchKey][$bucket] = [
                        'units'     => 0,
                        'total_amt' => 0.0,
                    ];
                }
                $bucketsByBatch[$batchKey][$bucket]['units'] += $units;
                $bucketsByBatch[$batchKey][$bucket]['total_amt'] += ($unitCost * $units);
            }
        }
        return $bucketsByBatch;
    }
}

if (!function_exists('computeExactPcCost')) {
    function computeExactPcCost(array $pcRow, array $peripheralBuckets, array $pcCountsByBatch): array {
        $towerCost = (float)($pcRow['amount'] ?? 0);
        $batchKey  = makeBatchKey(
            (int)($pcRow['vendor_id'] ?? 0),
            $pcRow['bill_no'] ?? '',
            $pcRow['po_number'] ?? ''
        );

        $pcCountInBatch = ($batchKey !== '' && !empty($pcCountsByBatch[$batchKey]))
            ? (int)$pcCountsByBatch[$batchKey]
            : 1;

        $batchBuckets = ($batchKey !== '' && !empty($peripheralBuckets[$batchKey]))
            ? $peripheralBuckets[$batchKey]
            : [];

        $perPcPeripheralCost = 0.0;
        $hasSurplus = false;

        foreach ($batchBuckets as $bucketData) {
            $bUnits = (int)($bucketData['units'] ?? 0);
            $bTotal = (float)($bucketData['total_amt'] ?? 0.0);
            if ($bUnits <= 0 || $bTotal <= 0) {
                continue;
            }

            if ($bUnits > $pcCountInBatch) {
                $hasSurplus = true;
            }

            $avgUnitCost = $bTotal / $bUnits;
            $countedUnits = min($bUnits, $pcCountInBatch);
            $perPcPeripheralCost += ($avgUnitCost * $countedUnits) / $pcCountInBatch;
        }

        $perPcPeripheralCost = round($perPcPeripheralCost, 2);
        $completeCost = round($towerCost + $perPcPeripheralCost, 2);

        return [
            'tower_cost'           => round($towerCost, 2),
            'per_pc_periph_cost' => $perPcPeripheralCost,
            'pc_count_in_batch'    => $pcCountInBatch,
            'has_surplus'          => $hasSurplus,
            'complete_cost'        => $completeCost,
        ];
    }
}

/* ================== FETCH DATA WITH DISPATCH MATH ================== */
$query = "
SELECT 
    sd.id,
    sd.quantity AS total_quantity,
    im.item_name,
    IFNULL(NULLIF(im.category, ''), 'Uncategorized') AS category_name,
    sd.serial_number,
    sd.bill_no,
    sd.bill_date,
    sd.po_number,
    sd.vendor_id,
    v.vendor_name,
    sd.amount,
    sd.status,
    im.stock_type,
    sd.procurement_year,
    IFNULL((SELECT SUM(quantity - IFNULL(returned_quantity,0)) 
            FROM dispatch_details 
            WHERE stock_detail_id = sd.id), 0) AS dispatched_qty,
    (
        SELECT dd.dispatch_id 
        FROM dispatch_details dd
        WHERE dd.stock_detail_id = sd.id
        ORDER BY dd.dispatch_id DESC
        LIMIT 1
    ) AS last_dispatch_id
FROM stock_details sd
LEFT JOIN items_master im ON sd.stock_item_id = im.id
LEFT JOIN vendors v ON sd.vendor_id = v.id
ORDER BY category_name ASC, im.item_name ASC, sd.bill_date DESC, sd.id DESC
";

$result = $conn->query($query);
$comboRefs = buildComboReferenceLookup($conn);

/* ================== 3-TIER GROUPING & KPI COUNTS ================== */
$grouped = [];
$totalUnitsCount = 0;
$totalSerialCount = 0;
$totalBulkBatches = 0;
$totalAvailableUnits = 0;

while($row = $result->fetch_assoc()){
    $catName    = !empty($row['category_name']) ? $row['category_name'] : 'Uncategorized';
    $itemName   = $row['item_name'] ?? 'Uncategorized Item';
    $billNo     = !empty($row['bill_no']) ? $row['bill_no'] : 'N/A';
    $vendorName = !empty($row['vendor_name']) ? $row['vendor_name'] : 'Unknown Vendor';
    
    $invoiceKey = md5($billNo . '_' . $vendorName . '_' . $row['bill_date']);
    
    $grouped[$catName][$itemName][$invoiceKey]['meta'] = [
        'bill_no'     => $billNo,
        'vendor_name' => $vendorName,
        'bill_date'   => $row['bill_date'],
        'po_number'   => $row['po_number']
    ];
    $grouped[$catName][$itemName][$invoiceKey]['items'][] = $row;

    if ($row['stock_type'] === 'serial') {
        $totalUnitsCount += 1;
        $totalSerialCount += 1;
        if ($row['status'] === 'available') {
            $totalAvailableUnits += 1;
        }
    } else {
        $qty = (int)$row['total_quantity'];
        $dispatched = (int)$row['dispatched_qty'];
        $rem = max(0, $qty - $dispatched);
        
        $totalUnitsCount += $qty;
        $totalBulkBatches += 1;
        if ($row['status'] !== 'disposed') {
            $totalAvailableUnits += $rem;
        }
    }
}

$categoriesCount = count($grouped);

/* ================== FETCH ASSEMBLED PCS GROUPED BY MODEL & INVOICE ================== */
$groupedAssembled = [];
$assembledPcCount = 0;
$assembledAvailCount = 0;
$peripheralBuckets = buildPeripheralBatchBuckets($conn);

$asmSql = "
    SELECT 
        ap.id,
        ap.parent_asset_id,
        ap.bill_no,
        ap.bill_date,
        ap.po_number,
        ap.vendor_id,
        ap.amount,
        ap.warranty_upto,
        ap.procurement_year,
        ap.status,
        im.item_name,
        m.model_name,
        v.vendor_name,
        COUNT(apc.id) AS component_count
    FROM assembled_pcs ap
    LEFT JOIN items_master im ON ap.item_master_id = im.id
    LEFT JOIN item_models m ON ap.model_id = m.id
    LEFT JOIN vendors v ON ap.vendor_id = v.id
    LEFT JOIN assembled_pc_components apc ON apc.assembled_pc_id = ap.id
    GROUP BY ap.id
    ORDER BY m.model_name ASC, im.item_name ASC, ap.bill_date DESC, ap.id DESC
";

$allAsmRows = [];
$pcCountsByBatch = [];
$asmRes = $conn->query($asmSql);
if ($asmRes) {
    while ($ar = $asmRes->fetch_assoc()) {
        $allAsmRows[] = $ar;

        $batchKey = makeBatchKey(
            (int)($ar['vendor_id'] ?? 0),
            $ar['bill_no'] ?? '',
            $ar['po_number'] ?? ''
        );
        if ($batchKey !== '') {
            $pcCountsByBatch[$batchKey] = ($pcCountsByBatch[$batchKey] ?? 0) + 1;
        }
    }
}

foreach ($allAsmRows as $ar) {
    $assembledPcCount++;
    $st = strtolower(trim($ar['status'] ?? 'assembled'));
    $isAsmAvail = ($st !== 'dispatched' && $st !== 'disposed' && $st !== 'scrapped' && $st !== 'maintenance' && $st !== 'repair');

    $totalUnitsCount += 1;
    $totalSerialCount += 1;
    if ($isAsmAvail) {
        $totalAvailableUnits += 1;
        $assembledAvailCount += 1;
    }

    $ar['cost_breakdown'] = computeExactPcCost($ar, $peripheralBuckets, $pcCountsByBatch);

    $modelLabel = !empty(trim($ar['model_name'] ?? ''))
        ? trim($ar['model_name'])
        : (!empty(trim($ar['item_name'] ?? '')) ? trim($ar['item_name']) : 'Assembled PC');
    $billNo     = !empty($ar['bill_no']) ? $ar['bill_no'] : 'N/A';
    $vendorName = !empty($ar['vendor_name']) ? $ar['vendor_name'] : 'Unknown Vendor';
    $billDate   = !empty($ar['bill_date']) ? $ar['bill_date'] : 'N/A';
    $invKey     = md5($billNo . '_' . $vendorName . '_' . $billDate);

    $groupedAssembled[$modelLabel][$invKey]['meta'] = [
        'bill_no'     => $billNo,
        'vendor_name' => $vendorName,
        'bill_date'   => $billDate,
        'po_number'   => $ar['po_number'] ?? ''
    ];
    $groupedAssembled[$modelLabel][$invKey]['items'][] = $ar;
}

$hasComputerCategory = false;
foreach (array_keys($grouped) as $existingCatName) {
    if (strtolower(trim($existingCatName)) === 'computer') {
        $hasComputerCategory = true;
        break;
    }
}

ob_start();
?>

<style>
:root {
    --erp-border: #e2e8f0;
    --erp-bg-body: #f8fafc;
    --erp-navy: #173f63;
    --erp-navy-accent: #004085;
    --erp-blue-bg: #dbeafe;
    --erp-blue-text: #1d4ed8;
    --erp-text-muted: #64748b;
}

.stock-page-wrapper {
    padding: 0.5rem 1.25rem 2rem 1.25rem;
}

.page-header-title {
    font-size: 1.25rem;
    font-weight: 700;
    color: var(--erp-navy);
}

.header-icon-box {
    width: 42px;
    height: 42px;
    background-color: #eff6ff;
    color: var(--erp-navy-accent);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
    border: 1px solid #dbeafe;
}

.kpi-card {
    background: #ffffff;
    border: 1px solid var(--erp-border);
    border-radius: 8px;
    padding: 1rem 1.25rem;
    position: relative;
    overflow: hidden;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
}

.kpi-card::before {
    content: '';
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 4px;
}

.kpi-card.kpi-navy::before { background-color: #0f172a; }
.kpi-card.kpi-blue::before { background-color: #2563eb; }
.kpi-card.kpi-slate::before { background-color: #475569; }
.kpi-card.kpi-green::before { background-color: #16a34a; }

.kpi-title {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--erp-text-muted);
}

.kpi-value {
    font-size: 1.5rem;
    font-weight: 700;
    color: var(--erp-navy);
    line-height: 1.2;
}

.kpi-icon {
    font-size: 1.6rem;
    opacity: 0.25;
}

.erp-toolbar {
    background: #ffffff;
    border: 1px solid var(--erp-border);
    border-radius: 8px;
    padding: 0.75rem 1rem;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
}

.erp-toolbar .form-control, 
.erp-toolbar .form-select {
    font-size: 0.88rem !important;
    border-color: #cbd5e1;
    border-radius: 6px;
    padding: 0.45rem 0.75rem;
}

.erp-toolbar .form-control:focus, 
.erp-toolbar .form-select:focus {
    border-color: #3b82f6 !important;
    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1) !important;
}

.cat-accordion-card {
    border: 1px solid var(--erp-border) !important;
    border-radius: 8px !important;
    margin-bottom: 0.75rem;
    overflow: hidden;
    background: #ffffff;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.02);
}

.cat-accordion-btn {
    background: #ffffff !important;
    padding: 0.9rem 1.25rem;
    border: none;
    box-shadow: none !important;
}

.cat-accordion-btn:not(.collapsed) {
    background: #ffffff !important;
    border-bottom: 1px solid var(--erp-border);
}

.folder-icon-box {
    width: 38px;
    height: 38px;
    background-color: #eff6ff;
    color: var(--erp-navy-accent);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.15rem;
}

.cat-title-text {
    font-size: 1rem;
    font-weight: 700;
    color: #1e293b;
}

.badge-cat-count {
    background-color: var(--erp-blue-bg) !important;
    color: var(--erp-blue-text) !important;
    font-weight: 600;
    font-size: 0.82rem;
    padding: 0.4rem 0.85rem;
    border-radius: 50rem;
    border: none;
}

.item-accordion-card {
    border: 1px solid var(--erp-border) !important;
    border-radius: 6px !important;
    margin-bottom: 0.6rem;
    background: #ffffff;
}

.item-accordion-btn {
    padding: 0.75rem 1rem;
    background: #ffffff !important;
    font-size: 0.9rem;
}

.invoice-block {
    min-width: 0;
    max-width: 100%;
}

.invoice-block .table-responsive {
    display: block;
    width: 100%;
    max-width: 100%;
    overflow-x: auto !important;
}

.invoice-header {
    background-color: #f8fafc;
    padding: 0.6rem 0.9rem;
    font-size: 0.84rem;
    border-bottom: 1px solid var(--erp-border);
    color: #334155;
}

.erp-subtable {
    margin-bottom: 0;
    font-size: 0.84rem;
    width: 100%;
    table-layout: auto;
}

.erp-subtable thead th {
    background-color: #ffffff;
    color: var(--erp-text-muted);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    border-bottom: 1px solid var(--erp-border);
    padding: 0.5rem 0.6rem;
    white-space: nowrap;
}

.erp-subtable td {
    padding: 0.45rem 0.5rem;
}

.pc-cost-subtext {
    white-space: normal;
    max-width: 190px;
    margin-left: auto;
}

.erp-subtable th:nth-child(1), .erp-subtable td:nth-child(1) { width: 35px; text-align: center; }
.erp-subtable th:nth-child(3), .erp-subtable td:nth-child(3) { white-space: nowrap; }
.erp-subtable th:nth-child(4), .erp-subtable td:nth-child(4),
.erp-subtable th:nth-child(5), .erp-subtable td:nth-child(5),
.erp-subtable th:nth-child(6), .erp-subtable td:nth-child(6) { white-space: nowrap; }

.action-btn-erp {
    width: 30px;
    height: 30px;
    border-radius: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: #475569;
    border: 1px solid var(--erp-border);
    background: #ffffff;
    font-size: 0.88rem;
    transition: all 0.15s ease;
    text-decoration: none;
}

.action-btn-erp:hover {
    background: #f1f5f9;
    color: var(--erp-navy);
    border-color: #cbd5e1;
}

.badge-erp {
    font-size: 0.78rem;
    font-weight: 600;
    padding: 0.35rem 0.65rem;
    border-radius: 4px;
}

.pc-cost-subtext {
    font-size: 0.72rem;
    color: var(--erp-text-muted);
    line-height: 1.25;
}
</style>

<div class="stock-page-wrapper">
    <!-- PAGE HEADER -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-2 mb-3 pb-2 border-bottom">
        <div class="d-flex align-items-center gap-3">
            <div class="header-icon-box">
                <i class="<?= $page_icon ?>"></i>
            </div>
            <div>
                <h4 class="page-header-title m-0"><?= $page_title ?></h4>
                <p class="text-muted m-0" style="font-size: 0.85rem;">Detailed registry grouped by category, item catalog, and procurement invoice.</p>
            </div>
        </div>
        <div>
            <a href="add_stock_details.php" class="btn btn-primary d-inline-flex align-items-center gap-1.5 px-3 py-2 fw-semibold" style="font-size: 0.88rem; background-color: var(--erp-navy); border-color: var(--erp-navy);">
                <i class="bi bi-plus-lg"></i> Add Stock Entry
            </a>
        </div>
    </div>

    <!-- KPI STAT CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-xl-3 col-md-6">
            <div class="kpi-card kpi-navy">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="kpi-title">Total Units Tracked</div>
                        <div class="kpi-value mt-1"><?= number_format($totalUnitsCount) ?></div>
                    </div>
                    <i class="bi bi-box-seam kpi-icon text-dark"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="kpi-card kpi-blue">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="kpi-title">Serialized Items</div>
                        <div class="kpi-value mt-1 text-primary"><?= number_format($totalSerialCount) ?></div>
                    </div>
                    <i class="bi bi-qr-code-scan kpi-icon text-primary"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="kpi-card kpi-slate">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="kpi-title">Categories Covered</div>
                        <div class="kpi-value mt-1"><?= number_format($categoriesCount) ?></div>
                    </div>
                    <i class="bi bi-tags kpi-icon text-secondary"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="kpi-card kpi-green">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="kpi-title">Available Units</div>
                        <div class="kpi-value mt-1 text-success"><?= number_format($totalAvailableUnits) ?></div>
                    </div>
                    <i class="bi bi-check-circle kpi-icon text-success"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- SEARCH & FILTER TOOLBAR -->
    <div class="erp-toolbar mb-3">
        <div class="row g-2 align-items-center">
            <div class="col-md-5 col-sm-6">
                <div class="input-group">
                    <span class="input-group-text bg-white border-end-0 pe-1"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="searchInput" class="form-control border-start-0 shadow-none" placeholder="Search serial, model, bill, PO, or vendor...">
                    <button id="clearSearchBtn" class="btn btn-outline-secondary border-start-0 border-end border-top border-bottom bg-white text-muted d-none" type="button">
                        <i class="bi bi-x"></i>
                    </button>
                </div>
            </div>
            <div class="col-md-3 col-sm-6 ms-auto">
                <select id="statusFilter" class="form-select shadow-none">
                    <option value="all">All Statuses</option>
                    <option value="available">Available</option>
                    <option value="partial">Partially Dispatched</option>
                    <option value="dispatched">Dispatched</option>
                    <option value="maintenance">Under Repair / Maintenance</option>
                    <option value="disposed">Scrapped / Disposed</option>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button id="toggleExpandAll" class="btn btn-outline-secondary px-3" style="font-size: 0.88rem;" title="Expand / Collapse All">
                    <i class="bi bi-arrows-expand me-1"></i> <span id="expandBtnText">Expand All</span>
                </button>
                <button id="resetSearch" class="btn btn-light border text-secondary px-3" style="font-size: 0.88rem;" title="Clear Filters">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
                </button>
            </div>
        </div>
    </div>

    <!-- CATEGORY ACCORDION ROOT -->
    <div id="categoryRootAccordion">
        <?php if (!empty($grouped)): ?>
            <?php foreach ($grouped as $catName => $itemsList): 
                $catId = "cat_" . md5($catName);
                $isComputerCat = (strtolower(trim($catName)) === 'computer');
                
                $catTotalQty = 0;
                foreach ($itemsList as $itemName => $invoices) {
                    foreach ($invoices as $invData) {
                        foreach ($invData['items'] as $s) {
                            $catTotalQty += ($s['stock_type'] === 'serial') ? 1 : (int)$s['total_quantity'];
                        }
                    }
                }
                $catDisplayQty = $catTotalQty + ($isComputerCat ? $assembledPcCount : 0);

                $regularItemsList = [];
                $legacyAssembledInvoices = [];
                foreach ($itemsList as $itemName => $invoices) {
                    if ($isComputerCat && strtoupper(trim($itemName)) === 'ASSEMBLED PC') {
                        $legacyAssembledInvoices = $invoices;
                    } else {
                        $regularItemsList[$itemName] = $invoices;
                    }
                }
            ?>
                <div class="accordion-item cat-accordion-card">
                    <h2 class="accordion-header">
                        <button class="accordion-button cat-accordion-btn collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#<?= $catId ?>">
                            <div class="d-flex justify-content-between align-items-center w-100 me-3">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="folder-icon-box">
                                        <i class="bi <?= getCategoryIcon($catName) ?>"></i>
                                    </div>
                                    <span class="cat-title-text"><?= htmlspecialchars($catName) ?></span>
                                </div>
                                <div>
                                    <span class="badge badge-cat-count">
                                        <?= $catDisplayQty ?> Items
                                    </span>
                                </div>
                            </div>
                        </button>
                    </h2>

                    <div id="<?= $catId ?>" class="accordion-collapse collapse">
                        <div class="accordion-body p-3" style="background: var(--erp-bg-body);">
                            
                            <div id="itemAccordion_<?= $catId ?>">
                                <?php foreach ($regularItemsList as $itemName => $invoices): 
                                    $itemId = "item_" . md5($catName . '_' . $itemName);
                                    
                                    $itemTotalQty = 0;
                                    $itemTotalRemaining = 0;
                                    foreach ($invoices as $invKey => $invData) {
                                        foreach ($invData['items'] as $s) {
                                            if ($s['stock_type'] === 'serial') {
                                                $itemTotalQty += 1;
                                                if ($s['status'] !== 'dispatched' && $s['status'] !== 'disposed') {
                                                    $itemTotalRemaining += 1;
                                                }
                                            } else {
                                                $t = (int)$s['total_quantity'];
                                                $itemTotalQty += $t;
                                                $rem = $t - (int)$s['dispatched_qty'];
                                                $itemTotalRemaining += max(0, $rem);
                                            }
                                        }
                                    }
                                ?>
                                    <div class="accordion-item item-accordion-card shadow-sm">
                                        <h2 class="accordion-header">
                                            <button class="accordion-button item-accordion-btn collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#<?= $itemId ?>">
                                                <div class="d-flex justify-content-between align-items-center w-100 me-2">
                                                    <div class="d-flex align-items-center gap-2">
                                                        <i class="bi <?= getItemDetailIcon($itemName, $catName) ?> text-secondary fs-6"></i>
                                                        <span class="fw-bold text-dark" style="font-size: 0.92rem;"><?= htmlspecialchars($itemName) ?></span>
                                                    </div>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <span class="badge bg-light text-dark border rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                            <?= $itemTotalQty ?> Total
                                                        </span>
                                                        <span class="badge <?= $itemTotalRemaining > 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                            <?= $itemTotalRemaining ?> Available
                                                        </span>
                                                    </div>
                                                </div>
                                            </button>
                                        </h2>

                                        <div id="<?= $itemId ?>" class="accordion-collapse collapse">
                                            <div class="accordion-body p-3 bg-white">
                                                
                                                <?php foreach ($invoices as $invKey => $invData): 
                                                    $meta = $invData['meta'];
                                                    $items = $invData['items'];
                                                ?>
                                                    <div class="invoice-block shadow-sm invoice-card-item">
                                                        <div class="invoice-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                            <div class="d-flex flex-wrap align-items-center gap-3">
                                                                <span><i class="bi bi-file-earmark-text text-secondary me-1"></i><strong>Bill:</strong> <?= htmlspecialchars($meta['bill_no']) ?></span>
                                                                <span><i class="bi bi-calendar3 text-secondary me-1"></i><strong>Date:</strong> <?= htmlspecialchars($meta['bill_date']) ?></span>
                                                                <span><i class="bi bi-building text-secondary me-1"></i><strong>Vendor:</strong> <?= htmlspecialchars($meta['vendor_name']) ?></span>
                                                                <?php if (!empty($meta['po_number'])): ?>
                                                                    <span><i class="bi bi-receipt text-secondary me-1"></i><strong>PO:</strong> <?= htmlspecialchars($meta['po_number']) ?></span>
                                                                <?php endif; ?>
                                                            </div>
                                                            <span class="badge bg-white text-dark border" style="font-size: 0.75rem;">
                                                                <?= count($items) ?> Batch Record(s)
                                                            </span>
                                                        </div>

                                                        <div class="table-responsive" style="overflow-x: visible;">
                                                            <table class="table erp-subtable align-middle">
                                                                <thead>
                                                                    <tr>
                                                                        <th style="width: 50px;">#</th>
                                                                        <th>Serial Number</th>
                                                                        <th class="text-center">Proc. Year</th>
                                                                        <th class="text-center">Total Qty</th>
                                                                        <th class="text-center">Dispatched</th>
                                                                        <th class="text-center">Remaining</th>
                                                                        <th class="text-end">Unit Cost</th>
                                                                        <th class="text-center">Status</th>
                                                                        <th class="text-end pe-3">Actions</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php 
                                                                        $subSl = 1;
                                                                        foreach ($items as $row): 
                                                                            $stockId = (int)$row['id'];
                                                                            
                                                                            $enc_stock_id = encrypt_id($stockId);
                                                                            $enc_dispatch_id = !empty($row['last_dispatch_id']) ? encrypt_id($row['last_dispatch_id']) : '';

                                                                            $calcRemaining = (int)$row['total_quantity'] - (int)$row['dispatched_qty'];
                                                                        
                                                                        if ($row['stock_type'] === 'serial') {
                                                                            if ($row['status'] === 'dispatched') {
                                                                                $remainingQty = 0;
                                                                                $dynamicStatus = "dispatched";
                                                                            } elseif ($row['status'] === 'disposed') {
                                                                                $remainingQty = 0;
                                                                                $dynamicStatus = "disposed";
                                                                            } elseif ($row['status'] === 'maintenance') {
                                                                                $remainingQty = 0;
                                                                                $dynamicStatus = "maintenance";
                                                                            } else {
                                                                                $remainingQty = 1;
                                                                                $dynamicStatus = "available";
                                                                            }
                                                                        } else {
                                                                            if ($row['status'] === 'disposed') {
                                                                                $remainingQty = 0;
                                                                                $dynamicStatus = "disposed";
                                                                            } else {
                                                                                $remainingQty = max(0, $calcRemaining);
                                                                                $dispatchedQty = (int)$row['dispatched_qty'];

                                                                                if ($remainingQty == 0) {
                                                                                    $dynamicStatus = "dispatched";
                                                                                } elseif ($dispatchedQty > 0) {
                                                                                    $dynamicStatus = "partial";
                                                                                } else {
                                                                                    $dynamicStatus = "available";
                                                                                }
                                                                            }
                                                                        }

                                                                        $costInfo = resolveRowCostDisplay($row, $comboRefs);
                                                                    ?>
                                                                        <tr id="row-<?= $stockId ?>" class="unit-data-row" data-status="<?= $dynamicStatus ?>">
                                                                            <td class="text-muted"><?= $subSl++ ?></td>
                                                                            <td class="fw-semibold text-dark">
                                                                                <?php if ($row['stock_type'] === 'serial'): ?>
                                                                                    <span class="text-uppercase font-monospace" style="font-size: 0.9rem;"><?= htmlspecialchars($row['serial_number']) ?></span>
                                                                                <?php else: ?>
                                                                                    <span class="text-muted fst-italic" style="font-size: 0.85rem;">Non-Serialized (Bulk)</span>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                            <td class="text-center">
                                                                                <span class="text-dark fw-normal" style="font-size: 0.78rem;">
                                                                                    <?= !empty($row['procurement_year']) ? htmlspecialchars($row['procurement_year']) : 'N/A' ?>
                                                                                </span>
                                                                            </td>
                                                                            <td class="text-center fw-semibold"><?= inr($row['total_quantity']) ?></td>
                                                                            <td class="text-center text-danger fw-semibold"><?= inr($row['dispatched_qty']) ?></td>
                                                                            <td class="text-center text-success fw-semibold"><?= inr($remainingQty) ?></td>
                                                                            <td class="text-end fw-semibold">
                                                                                <div>₹<?= number_format((float)$costInfo['display_amount'], 2) ?></div>
                                                                                <?php if (!empty($costInfo['is_shared']) && !empty($costInfo['shared_with'])): ?>
                                                                                    <div class="pc-cost-subtext">Shared w/ <?= htmlspecialchars($costInfo['shared_with']) ?></div>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                            <td class="text-center">
                                                                                <?php if ($dynamicStatus === 'dispatched'): ?>
                                                                                    <a href="dispatch_report.php?stock_id=<?= urlencode($enc_stock_id) ?>&dispatch_id=<?= urlencode($enc_dispatch_id) ?>" class="badge badge-erp bg-danger text-decoration-none">
                                                                                        <i class="bi bi-truck me-1"></i> Dispatched
                                                                                    </a>
                                                                                <?php elseif ($dynamicStatus === 'partial'): ?>
                                                                                    <a href="dispatch_report.php?stock_id=<?= urlencode($enc_stock_id) ?>" class="badge badge-erp bg-warning text-dark text-decoration-none">
                                                                                        Partially Dispatched (<?= $row['dispatched_qty'] ?>)
                                                                                    </a>
                                                                                <?php elseif ($dynamicStatus === 'disposed'): ?>
                                                                                    <span class="badge badge-erp bg-dark"><i class="bi bi-trash3 me-1"></i> Scrapped</span>
                                                                                <?php elseif ($dynamicStatus === 'maintenance'): ?>
                                                                                    <span class="badge badge-erp bg-warning text-dark"><i class="bi bi-tools me-1"></i> Repair</span>
                                                                                <?php else: ?>
                                                                                    <span class="badge badge-erp bg-success"><i class="bi bi-check-circle me-1"></i> Available</span>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                            <td class="text-end pe-3">
                                                                            <div class="d-inline-flex gap-1">
                                                                                <a href="edit_stock.php?id=<?= urlencode($enc_stock_id) ?>" class="action-btn-erp" title="Edit Record">
                                                                                    <i class="bi bi-pencil-square"></i>
                                                                                </a>

                                                                                <?php if ($dynamicStatus === 'available' && (int)$row['dispatched_qty'] === 0): ?>
                                                                                    <a href="delete_stock.php?id=<?= urlencode($enc_stock_id) ?>" 
                                                                                    class="action-btn-erp text-danger delete-stock-trigger" 
                                                                                    data-delete-url="delete_stock.php?id=<?= urlencode($enc_stock_id) ?>"
                                                                                    data-stock-type="<?= $row['stock_type'] ?>"
                                                                                    data-quantity="<?= $row['total_quantity'] ?>"
                                                                                    data-identifier="<?= htmlspecialchars($row['serial_number'] ?? 'Bulk Batch (Bill: ' . $meta['bill_no'] . ')') ?>"
                                                                                    title="Delete Record">
                                                                                        <i class="bi bi-trash"></i>
                                                                                    </a>
                                                                                <?php endif; ?>

                                                                                <?php if ($dynamicStatus === 'dispatched'): ?>
                                                                                    <a href="#" class="action-btn-erp text-success" title="Move to E-Waste">
                                                                                        <i class="bi bi-recycle"></i>
                                                                                    </a>
                                                                                <?php endif; ?>
                                                                            </div>
                                                                        </td>
                                                                        </tr>
                                                                    <?php endforeach; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>

                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>

                                <?php if ($isComputerCat && (!empty($groupedAssembled) || !empty($legacyAssembledInvoices))):
                                    $legacyTotalQty = 0;
                                    $legacyAvailQty = 0;
                                    foreach ($legacyAssembledInvoices as $invData) {
                                        foreach ($invData['items'] as $s) {
                                            if ($s['stock_type'] === 'serial') {
                                                $legacyTotalQty += 1;
                                                if ($s['status'] !== 'dispatched' && $s['status'] !== 'disposed' && $s['status'] !== 'maintenance') {
                                                    $legacyAvailQty += 1;
                                                }
                                            } else {
                                                $t = (int)$s['total_quantity'];
                                                $legacyTotalQty += $t;
                                                if ($s['status'] !== 'disposed') {
                                                    $legacyAvailQty += max(0, $t - (int)$s['dispatched_qty']);
                                                }
                                            }
                                        }
                                    }

                                    $mergedAsmTotal = $legacyTotalQty + $assembledPcCount;
                                    $mergedAsmAvail = $legacyAvailQty + $assembledAvailCount;
                                ?>
                                    <div class="accordion-item item-accordion-card shadow-sm" id="assembledPcAccordionCard">
                                        <h2 class="accordion-header">
                                            <button class="accordion-button item-accordion-btn collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#cat_assembled_pcs">
                                                <div class="d-flex justify-content-between align-items-center w-100 me-2">
                                                    <div class="d-flex align-items-center gap-2">
                                                        <i class="bi bi-pc-display text-secondary fs-6"></i>
                                                        <span class="fw-bold text-dark" style="font-size: 0.92rem;">ASSEMBLED PC</span>
                                                    </div>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <span class="badge bg-light text-dark border rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                            <?= $mergedAsmTotal ?> Total
                                                        </span>
                                                        <span class="badge <?= $mergedAsmAvail > 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                            <?= $mergedAsmAvail ?> Available
                                                        </span>
                                                    </div>
                                                </div>
                                            </button>
                                        </h2>

                                        <div id="cat_assembled_pcs" class="accordion-collapse collapse">
                                            <div class="accordion-body p-3 bg-white">
                                                <?php if (!empty($groupedAssembled)): ?>
                                                    <div id="asmModelAccordion">
                                                        <?php foreach ($groupedAssembled as $modelName => $asmInvoices):
                                                            $asmModelId = "asm_model_" . md5($modelName);
                                                            $modelTotalQty = 0;
                                                            $modelAvailQty = 0;

                                                            foreach ($asmInvoices as $invData) {
                                                                foreach ($invData['items'] as $pc) {
                                                                    $modelTotalQty += 1;
                                                                    $st = strtolower(trim($pc['status'] ?? 'assembled'));
                                                                    if ($st !== 'dispatched' && $st !== 'disposed' && $st !== 'scrapped' && $st !== 'maintenance' && $st !== 'repair') {
                                                                        $modelAvailQty += 1;
                                                                    }
                                                                }
                                                            }
                                                        ?>
                                                            <div class="accordion-item item-accordion-card asm-model-card shadow-sm">
                                                                <h2 class="accordion-header">
                                                                    <button class="accordion-button item-accordion-btn collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#<?= $asmModelId ?>">
                                                                        <div class="d-flex justify-content-between align-items-center w-100 me-2">
                                                                            <div class="d-flex align-items-center gap-2">
                                                                                <i class="bi bi-pc-display text-secondary fs-6"></i>
                                                                                <span class="fw-bold text-dark" style="font-size: 0.92rem;"><?= htmlspecialchars(strtoupper($modelName)) ?></span>
                                                                            </div>
                                                                            <div class="d-flex align-items-center gap-2">
                                                                                <span class="badge bg-light text-dark border rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                                                    <?= $modelTotalQty ?> Total
                                                                                </span>
                                                                                <span class="badge <?= $modelAvailQty > 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary' ?> rounded-pill px-2.5 py-1" style="font-size: 0.78rem;">
                                                                                    <?= $modelAvailQty ?> Available
                                                                                </span>
                                                                            </div>
                                                                        </div>
                                                                    </button>
                                                                </h2>

                                                                <div id="<?= $asmModelId ?>" class="accordion-collapse collapse">
                                                                    <div class="accordion-body p-3 bg-white">
                                                                        <?php foreach ($asmInvoices as $invKey => $invData):
                                                                            $meta = $invData['meta'];
                                                                            $pcItems = $invData['items'];
                                                                        ?>
                                                                            <div class="invoice-block shadow-sm invoice-card-item asm-invoice-card">
                                                                                <div class="invoice-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                                                    <div class="d-flex flex-wrap align-items-center gap-3">
                                                                                        <span><i class="bi bi-file-earmark-text text-secondary me-1"></i><strong>Bill:</strong> <?= htmlspecialchars($meta['bill_no']) ?></span>
                                                                                        <span><i class="bi bi-calendar3 text-secondary me-1"></i><strong>Date:</strong> <?= htmlspecialchars($meta['bill_date']) ?></span>
                                                                                        <span><i class="bi bi-building text-secondary me-1"></i><strong>Vendor:</strong> <?= htmlspecialchars($meta['vendor_name']) ?></span>
                                                                                        <?php if (!empty($meta['po_number'])): ?>
                                                                                            <span><i class="bi bi-receipt text-secondary me-1"></i><strong>PO:</strong> <?= htmlspecialchars($meta['po_number']) ?></span>
                                                                                        <?php endif; ?>
                                                                                    </div>
                                                                                    <span class="badge bg-white text-dark border" style="font-size: 0.75rem;">
                                                                                        <?= count($pcItems) ?> Batch Record(s)
                                                                                    </span>
                                                                                </div>

                                                                                <div class="table-responsive" style="overflow-x: visible;">
                                                                                    <table class="table erp-subtable align-middle">
                                                                                        <thead>
                                                                                            <tr>
                                                                                                <th style="width: 50px;">#</th>
                                                                                                <th>Serial Number</th>
                                                                                                <th class="text-center">Proc. Year</th>
                                                                                                <th class="text-center">Total Qty</th>
                                                                                                <th class="text-center">Dispatched</th>
                                                                                                <th class="text-center">Remaining</th>
                                                                                                <th class="text-end">Complete PC Cost</th>
                                                                                                <th class="text-center">Status</th>
                                                                                                <th class="text-end pe-3">Actions</th>
                                                                                            </tr>
                                                                                        </thead>
                                                                                        <tbody>
                                                                                            <?php
                                                                                            $pcSl = 1;
                                                                                            foreach ($pcItems as $pc):
                                                                                                $rawStatus = strtolower(trim($pc['status'] ?? 'assembled'));
                                                                                                if ($rawStatus === 'dispatched') {
                                                                                                    $dispatchedQty = 1;
                                                                                                    $remainingQty  = 0;
                                                                                                    $rowStatus     = 'dispatched';
                                                                                                    $statusLabel   = 'Dispatched';
                                                                                                    $statusClass   = 'bg-danger';
                                                                                                    $statusIcon    = 'bi-truck';
                                                                                                } elseif ($rawStatus === 'disposed' || $rawStatus === 'scrapped') {
                                                                                                    $dispatchedQty = 0;
                                                                                                    $remainingQty  = 0;
                                                                                                    $rowStatus     = 'disposed';
                                                                                                    $statusLabel   = 'Scrapped';
                                                                                                    $statusClass   = 'bg-dark';
                                                                                                    $statusIcon    = 'bi-trash3';
                                                                                                } elseif ($rawStatus === 'maintenance' || $rawStatus === 'repair') {
                                                                                                    $dispatchedQty = 0;
                                                                                                    $remainingQty  = 0;
                                                                                                    $rowStatus     = 'maintenance';
                                                                                                    $statusLabel   = 'Repair';
                                                                                                    $statusClass   = 'bg-warning text-dark';
                                                                                                    $statusIcon    = 'bi-tools';
                                                                                                } else {
                                                                                                    $dispatchedQty = 0;
                                                                                                    $remainingQty  = 1;
                                                                                                    $rowStatus     = 'available';
                                                                                                    $statusLabel   = 'Available';
                                                                                                    $statusClass   = 'bg-success';
                                                                                                    $statusIcon    = 'bi-check-circle';
                                                                                                }

                                                                                                $costBreakdown = $pc['cost_breakdown'] ?? [
                                                                                                    'tower_cost'           => (float)($pc['amount'] ?? 0),
                                                                                                    'per_pc_periph_cost' => 0.0,
                                                                                                    'pc_count_in_batch'    => 1,
                                                                                                    'has_surplus'          => false,
                                                                                                    'complete_cost'        => (float)($pc['amount'] ?? 0),
                                                                                                ];
                                                                                            ?>
                                                                                                <tr id="row-asm-<?= (int)$pc['id'] ?>" class="unit-data-row asm-unit-row" data-status="<?= $rowStatus ?>">
                                                                                                    <td class="text-muted"><?= $pcSl++ ?></td>
                                                                                                    <td class="fw-semibold text-dark">
                                                                                                        <span class="text-uppercase font-monospace" style="font-size: 0.9rem;">
                                                                                                            <?= htmlspecialchars($pc['parent_asset_id']) ?>
                                                                                                        </span>
                                                                                                    </td>
                                                                                                    <td class="text-center">
                                                                                                        <span class="text-dark fw-normal" style="font-size: 0.78rem;">
                                                                                                            <?= !empty($pc['procurement_year']) ? htmlspecialchars($pc['procurement_year']) : 'N/A' ?>
                                                                                                        </span>
                                                                                                    </td>
                                                                                                    <td class="text-center fw-semibold"><?= inr(1) ?></td>
                                                                                                    <td class="text-center text-danger fw-semibold"><?= inr($dispatchedQty) ?></td>
                                                                                                    <td class="text-center text-success fw-semibold"><?= inr($remainingQty) ?></td>
                                                                                                    <td class="text-end fw-semibold">
                                                                                                        <div>₹<?= number_format((float)$costBreakdown['complete_cost'], 2) ?></div>
                                                                                                        <div class="pc-cost-subtext">
                                                                                                            PC: ₹<?= number_format((float)$costBreakdown['tower_cost'], 2) ?>
                                                                                                            <?php if ((float)$costBreakdown['per_pc_periph_cost'] > 0): ?>
                                                                                                                + Periph: ₹<?= number_format((float)$costBreakdown['per_pc_periph_cost'], 2) ?>
                                                                                                                <!-- (max 1/PC<?= !empty($costBreakdown['has_surplus']) ? ', surplus excl.' : '' ?>) -->
                                                                                                            <?php endif; ?>
                                                                                                        </div>
                                                                                                    </td>
                                                                                                    <td class="text-center">
                                                                                                        <?php if ($rowStatus === 'dispatched'): ?>
                                                                                                            <a href="dispatch_report.php?assembled_id=<?= urlencode(encrypt_id((int)$pc['id'])) ?>"
                                                                                                            class="badge badge-erp bg-danger text-decoration-none">
                                                                                                                <i class="bi bi-truck me-1"></i> Dispatched
                                                                                                            </a>
                                                                                                        <?php else: ?>
                                                                                                            <span class="badge badge-erp <?= $statusClass ?>">
                                                                                                                <i class="bi <?= $statusIcon ?> me-1"></i>
                                                                                                                <?= htmlspecialchars($statusLabel) ?>
                                                                                                            </span>
                                                                                                        <?php endif; ?>
                                                                                                    </td>
                                                                                                    <td class="text-end pe-3">
                                                                                                        <div class="d-inline-flex gap-1">
                                                                                                            <?php $enc_asm_id = encrypt_id((int)$pc['id']); ?>
                                                                                                            <a href="edit_assembled_pc.php?id=<?= urlencode($enc_asm_id) ?>&return_to=stock_details&assembled_id=<?= urlencode($enc_asm_id) ?>" class="action-btn-erp" title="Edit Assembled PC">
                                                                                                                <i class="bi bi-pencil-square"></i>
                                                                                                            </a>
                                                                                                        </div>
                                                                                                    </td>
                                                                                                </tr>
                                                                                            <?php endforeach; ?>
                                                                                        </tbody>
                                                                                    </table>
                                                                                </div>
                                                                            </div>
                                                                        <?php endforeach; ?>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <?php if (!empty($legacyAssembledInvoices)): ?>
                                                    <?php foreach ($legacyAssembledInvoices as $invKey => $invData): 
                                                        $meta = $invData['meta'];
                                                        $items = $invData['items'];
                                                    ?>
                                                        <div class="invoice-block shadow-sm invoice-card-item">
                                                            <div class="invoice-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                                <div class="d-flex flex-wrap align-items-center gap-3">
                                                                    <span><i class="bi bi-file-earmark-text text-secondary me-1"></i><strong>Bill:</strong> <?= htmlspecialchars($meta['bill_no']) ?></span>
                                                                    <span><i class="bi bi-calendar3 text-secondary me-1"></i><strong>Date:</strong> <?= htmlspecialchars($meta['bill_date']) ?></span>
                                                                    <span><i class="bi bi-building text-secondary me-1"></i><strong>Vendor:</strong> <?= htmlspecialchars($meta['vendor_name']) ?></span>
                                                                    <?php if (!empty($meta['po_number'])): ?>
                                                                        <span><i class="bi bi-receipt text-secondary me-1"></i><strong>PO:</strong> <?= htmlspecialchars($meta['po_number']) ?></span>
                                                                    <?php endif; ?>
                                                                </div>
                                                                <span class="badge bg-white text-dark border" style="font-size: 0.75rem;">
                                                                    <?= count($items) ?> Batch Record(s)
                                                                </span>
                                                            </div>

                                                            <div class="table-responsive" style="overflow-x: visible;">
                                                                <table class="table erp-subtable align-middle">
                                                                    <thead>
                                                                        <tr>
                                                                            <th style="width: 50px;">#</th>
                                                                            <th>Serial Number</th>
                                                                            <th class="text-center">Proc. Year</th>
                                                                            <th class="text-center">Total Qty</th>
                                                                            <th class="text-center">Dispatched</th>
                                                                            <th class="text-center">Remaining</th>
                                                                            <th class="text-end">Unit Cost</th>
                                                                            <th class="text-center">Status</th>
                                                                            <th class="text-end pe-3">Actions</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody>
                                                                        <?php 
                                                                            $subSl = 1;
                                                                            foreach ($items as $row): 
                                                                                $stockId = (int)$row['id'];
                                                                                
                                                                                $enc_stock_id = encrypt_id($stockId);
                                                                                $enc_dispatch_id = !empty($row['last_dispatch_id']) ? encrypt_id($row['last_dispatch_id']) : '';

                                                                                $calcRemaining = (int)$row['total_quantity'] - (int)$row['dispatched_qty'];
                                                                            
                                                                            if ($row['stock_type'] === 'serial') {
                                                                                if ($row['status'] === 'dispatched') {
                                                                                    $remainingQty = 0;
                                                                                    $dynamicStatus = "dispatched";
                                                                                } elseif ($row['status'] === 'disposed') {
                                                                                    $remainingQty = 0;
                                                                                    $dynamicStatus = "disposed";
                                                                                } elseif ($row['status'] === 'maintenance') {
                                                                                    $remainingQty = 0;
                                                                                    $dynamicStatus = "maintenance";
                                                                                } else {
                                                                                    $remainingQty = 1;
                                                                                    $dynamicStatus = "available";
                                                                                }
                                                                            } else {
                                                                                if ($row['status'] === 'disposed') {
                                                                                    $remainingQty = 0;
                                                                                    $dynamicStatus = "disposed";
                                                                                } else {
                                                                                    $remainingQty = max(0, $calcRemaining);
                                                                                    $dispatchedQty = (int)$row['dispatched_qty'];

                                                                                    if ($remainingQty == 0) {
                                                                                        $dynamicStatus = "dispatched";
                                                                                    } elseif ($dispatchedQty > 0) {
                                                                                        $dynamicStatus = "partial";
                                                                                    } else {
                                                                                        $dynamicStatus = "available";
                                                                                    }
                                                                                }
                                                                            }

                                                                            $costInfo = resolveRowCostDisplay($row, $comboRefs);
                                                                        ?>
                                                                            <tr id="row-<?= $stockId ?>" class="unit-data-row" data-status="<?= $dynamicStatus ?>">
                                                                                <td class="text-muted"><?= $subSl++ ?></td>
                                                                                <td class="fw-semibold text-dark">
                                                                                    <?php if ($row['stock_type'] === 'serial'): ?>
                                                                                        <span class="text-uppercase font-monospace" style="font-size: 0.9rem;"><?= htmlspecialchars($row['serial_number']) ?></span>
                                                                                    <?php else: ?>
                                                                                        <span class="text-muted fst-italic" style="font-size: 0.85rem;">Non-Serialized (Bulk)</span>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                                <td class="text-center">
                                                                                    <span class="text-dark fw-normal" style="font-size: 0.78rem;">
                                                                                        <?= !empty($row['procurement_year']) ? htmlspecialchars($row['procurement_year']) : 'N/A' ?>
                                                                                    </span>
                                                                                </td>
                                                                                <td class="text-center fw-semibold"><?= inr($row['total_quantity']) ?></td>
                                                                                <td class="text-center text-danger fw-semibold"><?= inr($row['dispatched_qty']) ?></td>
                                                                                <td class="text-center text-success fw-semibold"><?= inr($remainingQty) ?></td>
                                                                                <td class="text-end fw-semibold">
                                                                                    <div>₹<?= number_format((float)$costInfo['display_amount'], 2) ?></div>
                                                                                    <?php if (!empty($costInfo['is_shared']) && !empty($costInfo['shared_with'])): ?>
                                                                                        <div class="pc-cost-subtext">Shared w/ <?= htmlspecialchars($costInfo['shared_with']) ?></div>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                                <td class="text-center">
                                                                                    <?php if ($dynamicStatus === 'dispatched'): ?>
                                                                                        <a href="dispatch_report.php?stock_id=<?= urlencode($enc_stock_id) ?>&dispatch_id=<?= urlencode($enc_dispatch_id) ?>" class="badge badge-erp bg-danger text-decoration-none">
                                                                                            <i class="bi bi-truck me-1"></i> Dispatched
                                                                                        </a>
                                                                                    <?php elseif ($dynamicStatus === 'partial'): ?>
                                                                                        <a href="dispatch_report.php?stock_id=<?= urlencode($enc_stock_id) ?>" class="badge badge-erp bg-warning text-dark text-decoration-none">
                                                                                            Partially Dispatched (<?= $row['dispatched_qty'] ?>)
                                                                                        </a>
                                                                                    <?php elseif ($dynamicStatus === 'disposed'): ?>
                                                                                        <span class="badge badge-erp bg-dark"><i class="bi bi-trash3 me-1"></i> Scrapped</span>
                                                                                    <?php elseif ($dynamicStatus === 'maintenance'): ?>
                                                                                        <span class="badge badge-erp bg-warning text-dark"><i class="bi bi-tools me-1"></i> Repair</span>
                                                                                    <?php else: ?>
                                                                                        <span class="badge badge-erp bg-success"><i class="bi bi-check-circle me-1"></i> Available</span>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                                <td class="text-end pe-3">
                                                                                <div class="d-inline-flex gap-1">
                                                                                    <a href="edit_stock.php?id=<?= urlencode($enc_stock_id) ?>" class="action-btn-erp" title="Edit Record">
                                                                                        <i class="bi bi-pencil-square"></i>
                                                                                    </a>

                                                                                    <?php if ($dynamicStatus === 'available' && (int)$row['dispatched_qty'] === 0): ?>
                                                                                        <a href="delete_stock.php?id=<?= urlencode($enc_stock_id) ?>" 
                                                                                        class="action-btn-erp text-danger delete-stock-trigger" 
                                                                                        data-delete-url="delete_stock.php?id=<?= urlencode($enc_stock_id) ?>"
                                                                                        data-stock-type="<?= $row['stock_type'] ?>"
                                                                                        data-quantity="<?= $row['total_quantity'] ?>"
                                                                                        data-identifier="<?= htmlspecialchars($row['serial_number'] ?? 'Bulk Batch (Bill: ' . $meta['bill_no'] . ')') ?>"
                                                                                        title="Delete Record">
                                                                                            <i class="bi bi-trash"></i>
                                                                                        </a>
                                                                                    <?php endif; ?>

                                                                                    <?php if ($dynamicStatus === 'dispatched'): ?>
                                                                                        <a href="#" class="action-btn-erp text-success" title="Move to E-Waste">
                                                                                            <i class="bi bi-recycle"></i>
                                                                                        </a>
                                                                                    <?php endif; ?>
                                                                                </div>
                                                                            </td>
                                                                            </tr>
                                                                        <?php endforeach; ?>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>

                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="card border p-4 text-center text-muted rounded-2 bg-white">
                <i class="bi bi-inbox fs-2 d-block mb-1 opacity-50"></i>
                <p class="mb-0 fw-medium" style="font-size: 0.9rem;">No stock records found.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
ob_start();
?>

<div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-labelledby="deleteConfirmModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header border-0 pb-0 pt-4 px-4">
                <div class="d-flex align-items-center gap-2">
                    <div class="text-danger fs-5"><i class="bi bi-trash3"></i></div>
                    <h5 class="modal-title fw-bold text-dark fs-6" id="deleteConfirmModalLabel">Confirm Stock Deletion</h5>
                </div>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body px-4 py-3">
                <p class="text-muted mb-0" id="deleteModalBodyText" style="font-size: 0.88rem; line-height: 1.5;">
                    Are you sure you want to delete this stock entry? This action cannot be undone.
                </p>
            </div>
            <div class="modal-footer border-0 pt-0 pb-4 px-4 gap-2">
                <button type="button" class="btn btn-light border px-4 py-2 text-secondary fw-semibold rounded-2" data-bs-dismiss="modal" style="font-size: 0.84rem;">Cancel</button>
                <a id="confirmDeleteBtn" href="#" class="btn btn-danger px-4 py-2 fw-semibold rounded-2 text-white" style="font-size: 0.84rem; background-color: #dc3545; border-color: #dc3545;">Yes, Proceed</a>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
$(document).ready(function() {
    let isAllExpanded = false;

    function applyFilters() {
        const filterVal = $('#statusFilter').val();
        const query = $('#searchInput').val().trim().toLowerCase();
        const isFiltering = (filterVal !== 'all' || query !== "");

        $('#clearSearchBtn').toggleClass('d-none', query === '');

        $('.unit-data-row').each(function() {
            const $row = $(this);
            const rowStatus = $row.attr('data-status');
            
            const rowText = $row.text().toLowerCase();
            const $invoiceHeader = $row.closest('.invoice-card-item').find('.invoice-header');
            const invoiceText = $invoiceHeader.length ? $invoiceHeader.text().toLowerCase() : '';
            const $modelTitle = $row.closest('.asm-model-card').find('.item-accordion-btn');
            const modelText = $modelTitle.length ? $modelTitle.text().toLowerCase() : '';

            const matchesStatus = (filterVal === 'all' || rowStatus === filterVal);
            const matchesSearch = (query === "" || rowText.includes(query) || invoiceText.includes(query) || modelText.includes(query));

            if (matchesStatus && matchesSearch) {
                $row.removeClass('d-none').show();
            } else {
                $row.addClass('d-none').hide();
            }
        });

        $('.invoice-card-item').each(function() {
            const visibleRows = $(this).find('.unit-data-row:not(.d-none)').length;
            if (visibleRows > 0) {
                $(this).removeClass('d-none').show();
            } else {
                $(this).addClass('d-none').hide();
            }
        });

        $('.item-accordion-card').each(function() {
            const $itemCard = $(this);
            const visibleInvoices = $itemCard.find('.invoice-card-item:not(.d-none)').length;
            const $collapseElem = $itemCard.find('.accordion-collapse');
            const $button = $itemCard.find('> .accordion-header > .accordion-button');
            
            if (visibleInvoices > 0) {
                $itemCard.removeClass('d-none').show();
                if (isFiltering || isAllExpanded) {
                    $collapseElem.addClass('show').css('display', '');
                    $button.removeClass('collapsed');
                }
            } else {
                $itemCard.addClass('d-none').hide();
            }

            if (!isFiltering && !isAllExpanded) {
                $collapseElem.removeClass('show').css('display', '');
                $button.addClass('collapsed');
            }
        });

        $('.cat-accordion-card').each(function() {
            const $catCard = $(this);
            const visibleItems = $catCard.find('.item-accordion-card:not(.d-none)').length;
            const $collapseElem = $catCard.find('> .accordion-collapse');
            const $button = $catCard.find('> .accordion-header > .accordion-button');

            if (visibleItems > 0) {
                $catCard.removeClass('d-none').show();
                if (isFiltering || isAllExpanded) {
                    $collapseElem.addClass('show').css('display', '');
                    $button.removeClass('collapsed');
                }
            } else {
                $catCard.addClass('d-none').hide();
            }

            if (!isFiltering && !isAllExpanded) {
                $collapseElem.removeClass('show').css('display', '');
                $button.addClass('collapsed');
            }
        });
    }

    $('#toggleExpandAll').on('click', function() {
        isAllExpanded = !isAllExpanded;
        
        if (isAllExpanded) {
            $('#expandBtnText').text('Collapse All');
            $(this).find('i').removeClass('bi-arrows-expand').addClass('bi-arrows-collapse');
            $('.accordion-collapse').addClass('show').css('display', '');
            $('.accordion-button').removeClass('collapsed');
        } else {
            $('#expandBtnText').text('Expand All');
            $(this).find('i').removeClass('bi-arrows-collapse').addClass('bi-arrows-expand');
            $('.accordion-collapse').removeClass('show').css('display', '');
            $('.accordion-button').addClass('collapsed');
        }
    });

    $('#statusFilter').on('change', applyFilters);
    $('#searchInput').on('input', applyFilters);

    $('#clearSearchBtn').on('click', function() {
        $('#searchInput').val('');
        applyFilters();
    });

    $('#resetSearch').on('click', function() {
        $('#searchInput').val('');
        $('#statusFilter').val('all');
        isAllExpanded = false;
        $('#expandBtnText').text('Expand All');
        $('#toggleExpandAll').find('i').removeClass('bi-arrows-collapse').addClass('bi-arrows-expand');
        applyFilters();
    });

    const highlightId = <?= json_encode($highlight_id) ?>;
    const assembledId = <?= json_encode($assembled_id) ?>;

    let $targetRow = $();

    if (assembledId > 0) {
        $targetRow = $('#row-asm-' + assembledId);
    } else if (highlightId > 0) {
        $targetRow = $('#row-' + highlightId);
    }

    if ($targetRow.length) {
        setTimeout(() => {
            const parentCollapses = $targetRow.parents('.accordion-collapse').get();

            parentCollapses.reverse().forEach(function(element) {
                const collapse = bootstrap.Collapse.getOrCreateInstance(
                    element,
                    { toggle: false }
                );

                collapse.show();

                $(element)
                    .siblings('.accordion-header')
                    .find('.accordion-button')
                    .removeClass('collapsed');
            });

            $targetRow.css({
                'background-color': '#fff3cd',
                'outline': '2px solid #ffc107',
                'outline-offset': '-2px'
            });

            setTimeout(() => {
                $targetRow[0].scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
            }, 500);

            setTimeout(() => {
                $targetRow.css({
                    'transition': 'all 2s ease',
                    'background-color': '',
                    'outline': 'none'
                });
            }, 40000);
        }, 300);
    }
});

$(document).on('click', '.delete-stock-trigger', function(e) {
    e.preventDefault();
    const deleteUrl = $(this).attr('data-delete-url');
    const stockType = $(this).attr('data-stock-type');
    const quantity = $(this).attr('data-quantity');
    const identifier = $(this).attr('data-identifier');

    if (stockType === 'non_serial') {
        $('#deleteModalBodyText').html(`
            <div class="alert alert-warning border-0 bg-warning-subtle text-warning-emphasis p-2.5 mb-2 rounded-2" style="font-size: 0.84rem;">
                <i class="bi bi-exclamation-triangle-fill me-1"></i> <strong>Bulk Batch Warning:</strong> This record contains <strong>${quantity} units</strong>. Deleting will remove the entire batch of ${quantity} items.
            </div>
            <p class="mb-0 text-muted" style="font-size: 0.86rem;">
                If you only need to adjust the quantity (e.g., from 52 to 50), please use the <strong>Edit</strong> button instead. Proceed with full batch deletion?
            </p>
        `);
    } else {
        $('#deleteModalBodyText').html(`
            Are you sure you want to delete serialized entry <strong>${identifier}</strong>? This action cannot be undone.
        `);
    }
    
    $('#confirmDeleteBtn').attr('href', deleteUrl);
    const deleteModal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
    deleteModal.show();
});
</script>
<?php
$modal_html = ob_get_clean();
include "stocklayout.php";
?>