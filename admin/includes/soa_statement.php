<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['username'])) {
    header("Location: ../index.php");
    exit();
}

include '../config.php';
date_default_timezone_set('Asia/Manila');

$returnPage = $soaReturnPage ?? 'soa.php';
$issuerDefault = $_SESSION['lname'] ?? $_SESSION['username'] ?? '';

$selectedBranch = trim($_POST['branchFilter'] ?? '');
$selectedTenant = trim($_POST['tenantFilter'] ?? '');
$selectedSpacecode = trim($_POST['spacecodeFilter'] ?? '');
$fromDate = trim($_POST['fromDateFilter'] ?? '');
$toDate = trim($_POST['toDateFilter'] ?? '');

$branchTables = [
    'Sanko Market' => ['collected' => 'collected',     'tenant' => 'sanko'],
    'Nova Market'  => ['collected' => 'collectednova', 'tenant' => 'nova'],
    'APM'          => ['collected' => 'collectedapm',  'tenant' => 'apm'],
    'ACC'          => ['collected' => 'collectedacc',  'tenant' => 'acc'],
    'Ambulant'     => ['collected' => 'collectedacc',  'tenant' => 'acc'],
];

function soa_get_cols($conn, $table) {
    $cols = [];
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            if (!empty($r['Field'])) {
                $cols[strtolower($r['Field'])] = true;
            }
        }
        mysqli_free_result($res);
    }
    return $cols;
}

function soa_col_expr($colsMap, $col, $defaultSql = '0') {
    return isset($colsMap[strtolower($col)]) ? "`{$col}`" : "{$defaultSql} AS `{$col}`";
}

function soa_parse_charges($chargesRaw) {
    if (empty($chargesRaw) || $chargesRaw === 'null') return 0.0;
    $sum = 0.0;
    $decoded = json_decode($chargesRaw, true);
    if (is_array($decoded)) {
        foreach ($decoded as $v) {
            $sum += floatval(str_replace(',', '', (string)$v));
        }
        return $sum;
    }
    if (preg_match_all('/[^:,]+:\s*([\d,]+(?:\.\d+)?)/', (string)$chargesRaw, $matches)) {
        foreach ($matches[1] as $numStr) {
            $sum += floatval(str_replace(',', '', $numStr));
        }
    } elseif (is_numeric(trim((string)$chargesRaw))) {
        $sum += floatval(trim((string)$chargesRaw));
    }
    return $sum;
}

// Validate inputs cleanly
$validationError = '';
$fromDt = DateTime::createFromFormat('Y-m-d', $fromDate);
$toDt = DateTime::createFromFormat('Y-m-d', $toDate);

if (!isset($branchTables[$selectedBranch])) {
    $validationError = 'Please select a valid branch before generating a Statement of Account.';
} elseif ($selectedTenant === '') {
    $validationError = 'Please select a tenant before generating a Statement of Account.';
} elseif (!$fromDt || $fromDt->format('Y-m-d') !== $fromDate || !$toDt || $toDt->format('Y-m-d') !== $toDate) {
    $validationError = 'Please choose valid From and To dates.';
} elseif ($fromDt > $toDt) {
    $validationError = 'From Date cannot be later than To Date.';
}

$table = $branchTables[$selectedBranch]['collected'] ?? '';
$tenantTableName = $branchTables[$selectedBranch]['tenant'] ?? '';

$dailyRent = 0.0;
$ledgerRentBal = 0.0;
$ledgerArrearsBal = 0.0;
$ledgerElecBal = 0.0;
$ledgerWaterBal = 0.0;

$totalPaidRent = 0.0;
$totalPaidBalance = 0.0;
$totalPaidElec = 0.0;
$totalPaidWater = 0.0;
$totalCharges = 0.0;
$totalCollected = 0.0;
$totalPaidCount = 0;
$totalUnpaidDays = 0;
$unpaidRentAmount = 0.0;

$ledgerRows = [];
$dateRangeDisplay = '';

if ($validationError === '') {
    $formattedFromDate = $fromDt->format('M d, Y');
    $formattedToDate = $toDt->format('M d, Y');
    $dateRangeDisplay = $formattedFromDate . ' — ' . $formattedToDate;

    // Fetch current tenant ledger snapshot
    $tCols = soa_get_cols($conn, $tenantTableName);
    $tSelect = implode(', ', [
        soa_col_expr($tCols, 'daily', '0'),
        soa_col_expr($tCols, 'rentbal', '0'),
        soa_col_expr($tCols, 'runningbal', '0'),
        soa_col_expr($tCols, 'elecbal', '0'),
        soa_col_expr($tCols, 'elecarrear', '0'),
        soa_col_expr($tCols, 'waterbal', '0'),
        soa_col_expr($tCols, 'waterarrear', '0'),
    ]);

    if ($selectedSpacecode !== '') {
        $tStmt = $conn->prepare("SELECT {$tSelect} FROM `{$tenantTableName}` WHERE spacecode = ? LIMIT 1");
        if ($tStmt) {
            $tStmt->bind_param('s', $selectedSpacecode);
        }
    } else {
        $tStmt = $conn->prepare("SELECT {$tSelect} FROM `{$tenantTableName}` WHERE tenantname = ? LIMIT 1");
        if ($tStmt) {
            $tStmt->bind_param('s', $selectedTenant);
        }
    }

    if (!empty($tStmt)) {
        $tStmt->execute();
        $tRes = $tStmt->get_result();
        if ($tRes && ($tRow = $tRes->fetch_assoc())) {
            $dailyRent = floatval($tRow['daily'] ?? 0);
            $rawRentBal = floatval($tRow['rentbal'] ?? 0);
            $rawRunningBal = floatval($tRow['runningbal'] ?? 0);
            $rawElec = floatval($tRow['elecbal'] ?? 0) + floatval($tRow['elecarrear'] ?? 0);
            $rawWater = floatval($tRow['waterbal'] ?? 0) + floatval($tRow['waterarrear'] ?? 0);

            $ledgerRentBal = ($rawRentBal < 0) ? abs($rawRentBal) : 0.0;
            $ledgerArrearsBal = ($rawRunningBal < 0) ? abs($rawRunningBal) : 0.0;
            $ledgerElecBal = ($rawElec < 0) ? abs($rawElec) : 0.0;
            $ledgerWaterBal = ($rawWater < 0) ? abs($rawWater) : 0.0;
        }
        $tStmt->close();
    }

    // Fetch all collection transactions in range safely
    $cCols = soa_get_cols($conn, $table);
    $cSelect = implode(', ', [
        'transaction_number',
        'collected_date',
        'spacecode',
        'paidrent',
        'paidbal',
        soa_col_expr($cCols, 'paidelec', '0'),
        soa_col_expr($cCols, 'paidelecarrear', '0'),
        soa_col_expr($cCols, 'paidwater', '0'),
        soa_col_expr($cCols, 'paidwaterarrear', '0'),
        soa_col_expr($cCols, 'total', '0'),
        soa_col_expr($cCols, 'charges', "''"),
    ]);

    $startBoundary = $fromDate . ' 00:00:00';
    $endBoundary = $toDate . ' 23:59:59';

    if ($selectedSpacecode !== '') {
        $cStmt = $conn->prepare("SELECT {$cSelect} FROM `{$table}` WHERE tenantname = ? AND spacecode = ? AND collected_date BETWEEN ? AND ? ORDER BY collected_date ASC, transaction_number ASC");
        if ($cStmt) {
            $cStmt->bind_param('ssss', $selectedTenant, $selectedSpacecode, $startBoundary, $endBoundary);
        }
    } else {
        $cStmt = $conn->prepare("SELECT {$cSelect} FROM `{$table}` WHERE tenantname = ? AND collected_date BETWEEN ? AND ? ORDER BY collected_date ASC, transaction_number ASC");
        if ($cStmt) {
            $cStmt->bind_param('sss', $selectedTenant, $startBoundary, $endBoundary);
        }
    }

    $dayTransactions = [];
    $rentPaidDates = [];

    if (!empty($cStmt)) {
        $cStmt->execute();
        $cRes = $cStmt->get_result();
        while ($row = $cRes->fetch_assoc()) {
            $txDate = date('Y-m-d', strtotime($row['collected_date']));
            $paidRent = floatval($row['paidrent'] ?? 0);
            $paidBal = floatval($row['paidbal'] ?? 0);
            $paidElec = floatval($row['paidelec'] ?? 0) + floatval($row['paidelecarrear'] ?? 0);
            $paidWater = floatval($row['paidwater'] ?? 0) + floatval($row['paidwaterarrear'] ?? 0);
            $chargesStr = trim((string)($row['charges'] ?? ''));
            if ($chargesStr === 'null') $chargesStr = '';
            $chargesVal = soa_parse_charges($chargesStr);
            $computedRowTotal = $paidRent + $paidBal + $paidElec + $paidWater + $chargesVal;
            $storedRowTotal = floatval($row['total'] ?? 0);
            $rowTotal = ($computedRowTotal > 0) ? $computedRowTotal : $storedRowTotal;

            $totalPaidRent += $paidRent;
            $totalPaidBalance += $paidBal;
            $totalPaidElec += $paidElec;
            $totalPaidWater += $paidWater;
            $totalCharges += $chargesVal;
            $totalCollected += $rowTotal;
            $totalPaidCount++;

            if ($paidRent > 0) {
                $rentPaidDates[$txDate] = true;
            }

            $dayTransactions[$txDate][] = [
                'type' => ($paidRent > 0) ? 'paid_rent' : 'other_payment',
                'tx' => (string)($row['transaction_number'] ?? '-'),
                'date_label' => date('m/d/y · D', strtotime($row['collected_date'])),
                'paid_rent' => $paidRent,
                'paid_bal' => $paidBal,
                'paid_elec' => $paidElec,
                'paid_water' => $paidWater,
                'charges_str' => $chargesStr,
                'charges_val' => $chargesVal,
                'row_total' => $rowTotal,
            ];
        }
        $cStmt->close();
    }

    // Iterate every calendar day in range chronologically
    $cursor = clone $fromDt;
    while ($cursor <= $toDt) {
        $dKey = $cursor->format('Y-m-d');
        $dLabel = $cursor->format('m/d/y · D');

        if (!empty($dayTransactions[$dKey])) {
            foreach ($dayTransactions[$dKey] as $entry) {
                $ledgerRows[] = $entry;
            }
            if (empty($rentPaidDates[$dKey])) {
                // Day had utility/charges/arrear payment only, no daily rent paid
                $totalUnpaidDays++;
                $ledgerRows[] = [
                    'type' => 'unpaid_rent',
                    'tx' => '—',
                    'date_label' => $dLabel,
                    'paid_rent' => $dailyRent,
                    'paid_bal' => 0.0,
                    'paid_elec' => 0.0,
                    'paid_water' => 0.0,
                    'charges_str' => '',
                    'charges_val' => 0.0,
                    'row_total' => 0.0,
                ];
            }
        } else {
            $totalUnpaidDays++;
            $ledgerRows[] = [
                'type' => 'unpaid_rent',
                'tx' => '—',
                'date_label' => $dLabel,
                'paid_rent' => $dailyRent,
                'paid_bal' => 0.0,
                'paid_elec' => 0.0,
                'paid_water' => 0.0,
                'charges_str' => '',
                'charges_val' => 0.0,
                'row_total' => 0.0,
            ];
        }

        $cursor->modify('+1 day');
    }

    $unpaidRentAmount = round($dailyRent * $totalUnpaidDays, 2);
}

if (isset($conn) && $conn) {
    $conn->close();
}

$utilitiesAndArrearsPaid = $totalPaidBalance + $totalPaidElec + $totalPaidWater;
$defaultTotalDue = $unpaidRentAmount + $ledgerArrearsBal + $ledgerElecBal + $ledgerWaterBal;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="shortcut icon" type="image/x-icon" href="../images/lc.png" />
    <title>Statement of Account — <?php echo htmlspecialchars($selectedTenant ?: 'Print'); ?></title>
    <link href="vendor/fontawesome-free/css/all.min.css" rel="stylesheet" type="text/css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --ink: #0f172a;
            --ink-muted: #64748b;
            --ink-soft: #334155;
            --accent: #4338ca;
            --accent-blue: #2563eb;
            --accent-soft: #eef2ff;
            --border: #e2e8f0;
            --surface: #ffffff;
            --bg: #eef2f7;
            --danger: #dc2626;
            --danger-bg: #fef2f2;
            --emerald: #047857;
            --emerald-bg: #ecfdf5;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg);
            color: var(--ink);
            font-size: 12.5px;
            -webkit-font-smoothing: antialiased;
        }

        /* ── TOP ACTION TOOLBAR (SCREEN ONLY) ── */
        .soa-toolbar {
            position: sticky;
            top: 0;
            z-index: 50;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid var(--border);
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05);
        }
        .toolbar-left {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .toolbar-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 11px;
            border-radius: 999px;
            font-size: 11.5px;
            font-weight: 700;
            background: var(--accent-soft);
            color: var(--accent);
        }
        .toolbar-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tb-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 10px;
            font-size: 12.5px;
            font-weight: 700;
            border: 1px solid var(--border);
            background: #fff;
            color: var(--ink-soft);
            cursor: pointer;
            font-family: inherit;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .tb-btn:not(.tb-btn-primary):hover { background: #f8fafc; border-color: #cbd5e1; color: var(--ink); }
        .tb-btn-primary {
            background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
            color: #fff;
            border: none;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25);
        }
        .tb-btn-primary:hover,
        .tb-btn-primary:focus {
            background: linear-gradient(135deg, #1d4ed8 0%, #4338ca 100%);
            color: #fff;
            border: none;
            box-shadow: 0 6px 16px rgba(37, 99, 235, 0.35);
            transform: translateY(-1px);
        }
        .tb-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--ink-soft);
            padding: 6px 10px;
            border-radius: 9px;
            background: #f8fafc;
            border: 1px solid var(--border);
            cursor: pointer;
        }

        /* ── DOCUMENT CONTAINER (FULL WIDTH ON SCREEN) ── */
        .soa-page-container {
            width: 100%;
            max-width: none;
            margin: 14px auto 28px;
            padding: 0 18px;
        }
        .soa-sheet {
            background: var(--surface);
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.06);
            padding: 28px 32px;
        }

        /* Formal Letterhead */
        .soa-letterhead {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            padding-bottom: 14px;
            border-bottom: 2px solid #0f172a;
            margin-bottom: 16px;
        }
        .lh-brand {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .lh-brand img {
            height: 68px;
            width: auto;
            object-fit: contain;
        }
        .lh-company {
            font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
            font-size: 18px;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: 0.01em;
            text-transform: uppercase;
        }
        .lh-sub {
            font-size: 11.5px;
            color: #475569;
            font-weight: 600;
            margin-top: 2px;
        }
        .lh-doc-meta {
            text-align: right;
        }
        .lh-doc-title {
            font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #0f172a;
            line-height: 1.1;
        }
        .lh-generated {
            font-size: 11px;
            color: #475569;
            font-weight: 600;
            margin-top: 4px;
        }

        /* Real SOA Two-Box Info Block (Bill To + Period Summary) */
        .soa-header-boxes {
            display: grid;
            grid-template-columns: 1.15fr 1fr;
            gap: 16px;
            margin-bottom: 18px;
        }
        @media (max-width: 820px) {
            .soa-header-boxes { grid-template-columns: 1fr; }
        }
        .soa-info-box {
            border: 1px solid #cbd5e1;
            background: #fff;
        }
        .soa-info-box-head {
            background: #f1f5f9;
            border-bottom: 1px solid #cbd5e1;
            padding: 6px 12px;
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #1e293b;
        }
        .soa-info-table {
            width: 100%;
            border-collapse: collapse;
        }
        .soa-info-table td {
            padding: 5px 12px;
            font-size: 12px;
            border-bottom: 1px solid #f1f5f9;
        }
        .soa-info-table tr:last-child td {
            border-bottom: none;
        }
        .soa-info-lbl {
            color: #64748b;
            font-weight: 600;
            width: 44%;
        }
        .soa-info-val {
            color: #0f172a;
            font-weight: 700;
            text-align: right;
            font-variant-numeric: tabular-nums;
        }
        .soa-info-box.bill-to .soa-info-val {
            text-align: left;
        }

        .soa-section-title {
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: #0f172a;
            padding-bottom: 5px;
            border-bottom: 1.5px solid #cbd5e1;
            margin-bottom: 8px;
        }

        /* Itemized Schedule Table */
        .ledger-table-wrap {
            border: 1px solid #cbd5e1;
            overflow-x: auto;
            background: #fff;
            margin-bottom: 20px;
        }
        table.soa-table {
            width: 100%;
            border-collapse: collapse;
            font-variant-numeric: tabular-nums;
        }
        table.soa-table th {
            background: #f1f5f9;
            color: #0f172a;
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 8px 9px;
            text-align: left;
            border-bottom: 2px solid #0f172a;
            border-right: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        table.soa-table th:last-child { border-right: none; }
        table.soa-table th.num,
        table.soa-table td.num {
            text-align: right;
        }
        table.soa-table td {
            padding: 6px 9px;
            border-bottom: 1px solid #e2e8f0;
            border-right: 1px solid #f1f5f9;
            font-size: 12px;
            color: #1e293b;
            vertical-align: middle;
        }
        table.soa-table td:last-child { border-right: none; }
        table.soa-table tbody tr:nth-child(even) {
            background: #fafafa;
        }
        table.soa-table tbody tr.row-unpaid {
            background: #fff5f5 !important;
        }
        table.soa-table tbody tr.row-unpaid td {
            color: #991b1b !important;
            font-weight: 600;
        }
        table.soa-table tbody tr.row-other {
            background: #fffbeb !important;
        }
        table.soa-table tfoot td {
            background: #f1f5f9;
            font-weight: 800;
            color: #0f172a;
            border-top: 2px solid #0f172a;
            padding: 8px 9px;
            font-size: 12px;
        }
        body.hide-unpaid-rows tr.row-unpaid {
            display: none;
        }

        /* Bottom Invoice/SOA Footer Grid: Left Notice+Signatories, Right Balances Due */
        .soa-bottom-grid {
            display: grid;
            grid-template-columns: 1.15fr minmax(340px, 460px);
            gap: 24px;
            align-items: start;
        }
        @media (max-width: 900px) {
            .soa-bottom-grid { grid-template-columns: 1fr; }
        }
        .soa-notes-box {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            padding: 12px 14px;
            font-size: 11.5px;
            line-height: 1.55;
            color: #334155;
        }
        .soa-notes-box strong {
            display: block;
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #0f172a;
            margin-bottom: 4px;
        }

        /* Balances Summary Table/Card */
        .balance-card {
            border: 1px solid #94a3b8;
            background: #fff;
        }
        .balance-card-head {
            background: #f1f5f9;
            color: #0f172a;
            border-bottom: 2px solid #0f172a;
            padding: 8px 14px;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .balance-card-body {
            padding: 10px 14px 12px;
        }
        .bal-row-group {
            padding-bottom: 6px;
            margin-bottom: 6px;
            border-bottom: 1px solid #e2e8f0;
        }
        .bal-line {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .balance-input {
            border: none;
            border-bottom: 1px dotted #cbd5e1;
            padding: 2px;
            background: transparent;
            font-family: inherit;
            font-size: 12px;
            color: var(--ink);
            outline: none;
        }
        .balance-input:focus {
            border-bottom: 1.5px solid var(--accent-blue);
        }
        .balance-input.label-input {
            width: 54%;
            font-weight: 700;
            color: #334155;
            border-bottom: none;
        }
        .custom-field .balance-input.label-input {
            border-bottom: 1px dotted #cbd5e1;
        }
        .balance-input.value-input {
            width: 44%;
            text-align: right;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
        }
        .balance-input.remarks-input {
            width: 100%;
            font-size: 10.5px;
            font-style: italic;
            color: var(--ink-muted);
            border-bottom: none;
            margin-top: 1px;
        }
        .delete-btn {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #dc2626;
            border-radius: 4px;
            width: 20px;
            height: 20px;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            flex-shrink: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .add-field-btn {
            margin-top: 10px;
            padding: 6px;
            border: 1px dashed #94a3b8;
            background: #f8fafc;
            color: #1e293b;
            border-radius: 4px;
            text-align: center;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
        }
        .add-field-btn:hover { background: #f1f5f9; }

        .total-due-box {
            margin-top: 8px;
            background: #f8fafc;
            border-top: 2px solid #0f172a;
            border-bottom: 4px double #0f172a;
            padding: 8px 6px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .total-due-box .label-input {
            border: none !important;
            color: #0f172a;
            font-weight: 800;
            font-size: 12.5px;
            letter-spacing: 0.03em;
            width: 48%;
        }
        .total-due-box .value-input {
            border: none !important;
            color: #0f172a;
            font-weight: 900;
            font-size: 16px;
            width: 52%;
        }

        /* Signature Footer */
        .signature-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 32px;
            margin-top: 38px;
            padding-top: 6px;
        }
        .sig-box {
            text-align: center;
        }
        .sig-name-input {
            width: 100%;
            border: none;
            border-bottom: 1.5px solid #0f172a;
            text-align: center;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            padding: 4px 6px;
            background: transparent;
            outline: none;
            color: var(--ink);
        }
        .sig-role {
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #475569;
            margin-top: 5px;
        }

        .status-tag {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }
        .tag-unpaid { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .tag-util { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }

        /* Validation Error Card */
        .soa-error-card {
            max-width: 520px;
            margin: 48px auto;
            background: #fff;
            border: 1px solid #fecaca;
            border-radius: 12px;
            padding: 28px;
            text-align: center;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
        }

        /* ── PRINT A4 PORTRAIT RULES (COMPACT SINGLE-PAGE FIT) ── */
        @media print {
            body {
                background: #fff !important;
                margin: 0 !important;
                padding: 0 !important;
                font-size: 9px !important;
            }
            .no-print { display: none !important; }
            .soa-page-container {
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .soa-sheet {
                border: none !important;
                box-shadow: none !important;
                border-radius: 0 !important;
                padding: 1.5mm 2mm !important;
            }
            .soa-letterhead {
                padding-bottom: 5px !important;
                margin-bottom: 6px !important;
            }
            .lh-brand img { height: 56px !important; }
            .lh-company { font-size: 13.5px !important; }
            .lh-sub { font-size: 9.5px !important; }
            .lh-doc-title { font-size: 14.5px !important; }
            .lh-generated { font-size: 9px !important; margin-top: 2px !important; }
            .soa-header-boxes {
                display: grid !important;
                grid-template-columns: 1.15fr 1fr !important;
                gap: 8px !important;
                margin-bottom: 7px !important;
            }
            .soa-info-box-head {
                background: #f1f5f9 !important;
                padding: 2.5px 7px !important;
                font-size: 8.5px !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .soa-info-table td {
                padding: 2px 7px !important;
                font-size: 9px !important;
                line-height: 1.2 !important;
            }
            .soa-section-title {
                font-size: 9px !important;
                padding-bottom: 2px !important;
                margin-bottom: 4px !important;
            }
            .ledger-table-wrap { margin-bottom: 7px !important; }
            table.soa-table th {
                background: #f1f5f9 !important;
                color: #0f172a !important;
                padding: 3px 5px !important;
                font-size: 8px !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            table.soa-table td {
                padding: 1.8px 5px !important;
                font-size: 8.5px !important;
                line-height: 1.18 !important;
            }
            .status-tag {
                font-size: 7.5px !important;
                padding: 0 4px !important;
            }
            table.soa-table tfoot td {
                background: #f1f5f9 !important;
                padding: 3.5px 5px !important;
                font-size: 8.5px !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            table.soa-table tbody tr.row-unpaid {
                background: #fff5f5 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .soa-bottom-section {
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }
            .soa-bottom-grid {
                display: grid !important;
                grid-template-columns: 1.1fr 1fr !important;
                gap: 12px !important;
            }
            .soa-notes-box {
                padding: 6px 8px !important;
                font-size: 8.5px !important;
                line-height: 1.3 !important;
            }
            .soa-notes-box strong { font-size: 8.5px !important; margin-bottom: 2px !important; }
            .balance-card-head {
                background: #f1f5f9 !important;
                color: #0f172a !important;
                padding: 4px 8px !important;
                font-size: 8.5px !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .balance-card-body { padding: 5px 8px 6px !important; }
            .bal-row-group { padding-bottom: 2.5px !important; margin-bottom: 2.5px !important; }
            .balance-input {
                border-bottom-color: #94a3b8 !important;
                font-size: 9px !important;
                padding: 1px !important;
            }
            .balance-input.remarks-input { font-size: 8px !important; }
            .total-due-box {
                margin-top: 4px !important;
                padding: 4px 5px !important;
                background: #f8fafc !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .total-due-box .label-input { font-size: 9.5px !important; }
            .total-due-box .value-input { font-size: 11.5px !important; }
            .signature-grid {
                margin-top: 18px !important;
                gap: 16px !important;
            }
            .sig-name-input { font-size: 9.5px !important; padding: 2px 4px !important; }
            .sig-role { font-size: 8px !important; margin-top: 2px !important; }
            @page {
                size: A4 portrait;
                margin: 4mm 5mm;
            }
        }
    </style>
</head>
<body>
    <div class="soa-toolbar no-print">
        <div class="toolbar-left">
            <span class="toolbar-pill"><i class="fas fa-file-invoice"></i> Statement Preview</span>
            <?php if ($validationError === ''): ?>
                <span style="font-weight:700;color:var(--ink-soft);font-size:12.5px;">
                    <?php echo htmlspecialchars($selectedBranch . ' · ' . $selectedTenant . ($selectedSpacecode ? ' (' . $selectedSpacecode . ')' : '')); ?>
                </span>
            <?php endif; ?>
        </div>
        <div class="toolbar-actions">
            <?php if ($validationError === ''): ?>
                <label class="tb-toggle">
                    <input type="checkbox" id="toggleUnpaidRows" checked>
                    <span>Show Unpaid Days (<?php echo $totalUnpaidDays; ?>)</span>
                </label>
                <button type="button" onclick="resetToLedger()" class="tb-btn" title="Restore values calculated from database">
                    <i class="fas fa-undo"></i> Reset Balances
                </button>
                <button type="button" onclick="printStatement()" class="tb-btn tb-btn-primary">
                    <i class="fas fa-print"></i> Print Statement
                </button>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars($returnPage); ?>" class="tb-btn">
                <i class="fas fa-arrow-left"></i> Back to Form
            </a>
        </div>
    </div>

    <?php if ($validationError !== ''): ?>
        <div class="soa-error-card">
            <div style="width:52px;height:52px;border-radius:14px;background:#fef2f2;color:#dc2626;display:inline-flex;align-items:center;justify-content:center;font-size:22px;margin-bottom:12px;">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            <h2 style="margin:0 0 8px;font-size:18px;font-weight:800;">Unable to Generate Statement</h2>
            <p style="margin:0 0 18px;color:#64748b;font-size:13px;"><?php echo htmlspecialchars($validationError); ?></p>
            <a href="<?php echo htmlspecialchars($returnPage); ?>" class="tb-btn tb-btn-primary" style="display:inline-flex;">
                <i class="fas fa-arrow-left"></i> Return to SOA Builder
            </a>
        </div>
    <?php else: ?>
        <div class="soa-page-container">
            <div class="soa-sheet">
                <!-- Formal Company Letterhead -->
                <div class="soa-letterhead">
                    <div class="lh-brand">
                        <img src="../images/lc.png" alt="LC Lopez Logo">
                        <div>
                            <div class="lh-company">LC Lopez Resources, Inc.</div>
                            <div class="lh-sub"><?php echo htmlspecialchars($selectedBranch); ?> &middot; Market Leasing &amp; Collection Office</div>
                        </div>
                    </div>
                    <div class="lh-doc-meta">
                        <div class="lh-doc-title">Statement of Account</div>
                        <div class="lh-generated">Date Issued: <?php echo date('M d, Y · h:i A'); ?></div>
                    </div>
                </div>

                <!-- Two-Column Formal Account Info & Period Summary -->
                <div class="soa-header-boxes">
                    <div class="soa-info-box bill-to">
                        <div class="soa-info-box-head">Account / Tenant Details</div>
                        <table class="soa-info-table">
                            <tr>
                                <td class="soa-info-lbl">Tenant Name:</td>
                                <td class="soa-info-val"><?php echo htmlspecialchars($selectedTenant); ?></td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Branch &amp; Space Code:</td>
                                <td class="soa-info-val"><?php echo htmlspecialchars($selectedBranch . ($selectedSpacecode ? ' · ' . $selectedSpacecode : ' (All Spaces)')); ?></td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Contract Daily Rate:</td>
                                <td class="soa-info-val">₱<?php echo number_format($dailyRent, 2); ?> / day</td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Current Ledger Rent Bal:</td>
                                <td class="soa-info-val">₱<?php echo number_format($ledgerRentBal, 2); ?></td>
                            </tr>
                        </table>
                    </div>

                    <div class="soa-info-box">
                        <div class="soa-info-box-head">Period Collection Summary</div>
                        <table class="soa-info-table">
                            <tr>
                                <td class="soa-info-lbl">Statement Period:</td>
                                <td class="soa-info-val"><?php echo htmlspecialchars($dateRangeDisplay); ?></td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Rent Paid (<?php echo $totalPaidCount; ?> rcpts):</td>
                                <td class="soa-info-val" style="color:#047857;">₱<?php echo number_format($totalPaidRent, 2); ?></td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Arrears &amp; Utilities Paid:</td>
                                <td class="soa-info-val">₱<?php echo number_format($utilitiesAndArrearsPaid, 2); ?></td>
                            </tr>
                            <tr>
                                <td class="soa-info-lbl">Other Charges / Total Paid:</td>
                                <td class="soa-info-val">₱<?php echo number_format($totalCharges, 2); ?> / ₱<?php echo number_format($totalCollected, 2); ?></td>
                            </tr>
                        </table>
                    </div>
                </div>

                <!-- Section I: Full-Width Itemized Schedule -->
                <div class="soa-section-title">I. Itemized Collection &amp; Daily Rent Schedule</div>
                <div class="ledger-table-wrap">
                    <table class="soa-table">
                        <thead>
                            <tr>
                                <th>Trans # / Ref</th>
                                <th>Date</th>
                                <th class="num">Rent</th>
                                <th class="num">Arrear</th>
                                <th class="num">Electricity</th>
                                <th class="num">Water</th>
                                <th>Charges</th>
                                <th class="num">Total Paid</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($ledgerRows)): ?>
                                <tr>
                                    <td colspan="8" style="text-align:center;padding:24px;color:#94a3b8;">No records for the selected period.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($ledgerRows as $r): ?>
                                    <?php if ($r['type'] === 'paid_rent'): ?>
                                        <tr>
                                            <td style="font-weight:700;color:#1d4ed8;">#<?php echo htmlspecialchars($r['tx']); ?></td>
                                            <td><?php echo htmlspecialchars($r['date_label']); ?></td>
                                            <td class="num" style="font-weight:700;color:#047857;"><?php echo number_format($r['paid_rent'], 2); ?></td>
                                            <td class="num"><?php echo $r['paid_bal'] > 0 ? number_format($r['paid_bal'], 2) : '—'; ?></td>
                                            <td class="num"><?php echo $r['paid_elec'] > 0 ? number_format($r['paid_elec'], 2) : '—'; ?></td>
                                            <td class="num"><?php echo $r['paid_water'] > 0 ? number_format($r['paid_water'], 2) : '—'; ?></td>
                                            <td style="max-width:220px;white-space:normal;"><?php echo $r['charges_str'] !== '' ? htmlspecialchars($r['charges_str']) : '—'; ?></td>
                                            <td class="num" style="font-weight:800;color:#0f172a;"><?php echo number_format($r['row_total'], 2); ?></td>
                                        </tr>
                                    <?php elseif ($r['type'] === 'other_payment'): ?>
                                        <tr class="row-other">
                                            <td style="font-weight:700;color:#92400e;">#<?php echo htmlspecialchars($r['tx']); ?></td>
                                            <td><?php echo htmlspecialchars($r['date_label']); ?> <span class="status-tag tag-util">Util/Chg</span></td>
                                            <td class="num">0.00</td>
                                            <td class="num"><?php echo $r['paid_bal'] > 0 ? number_format($r['paid_bal'], 2) : '—'; ?></td>
                                            <td class="num"><?php echo $r['paid_elec'] > 0 ? number_format($r['paid_elec'], 2) : '—'; ?></td>
                                            <td class="num"><?php echo $r['paid_water'] > 0 ? number_format($r['paid_water'], 2) : '—'; ?></td>
                                            <td style="max-width:220px;white-space:normal;"><?php echo $r['charges_str'] !== '' ? htmlspecialchars($r['charges_str']) : '—'; ?></td>
                                            <td class="num" style="font-weight:800;color:#92400e;"><?php echo number_format($r['row_total'], 2); ?></td>
                                        </tr>
                                    <?php else: ?>
                                        <tr class="row-unpaid">
                                            <td><span class="status-tag tag-unpaid">UNPAID</span></td>
                                            <td><?php echo htmlspecialchars($r['date_label']); ?></td>
                                            <td class="num"><?php echo number_format($r['paid_rent'], 2); ?> (Due)</td>
                                            <td class="num">—</td>
                                            <td class="num">—</td>
                                            <td class="num">—</td>
                                            <td>—</td>
                                            <td class="num">0.00</td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="2" style="text-align:right;text-transform:uppercase;letter-spacing:0.04em;">Period Paid Totals:</td>
                                <td class="num"><?php echo number_format($totalPaidRent, 2); ?></td>
                                <td class="num"><?php echo number_format($totalPaidBalance, 2); ?></td>
                                <td class="num"><?php echo number_format($totalPaidElec, 2); ?></td>
                                <td class="num"><?php echo number_format($totalPaidWater, 2); ?></td>
                                <td>₱<?php echo number_format($totalCharges, 2); ?></td>
                                <td class="num">₱<?php echo number_format($totalCollected, 2); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <!-- Section II: Notice + Signatories on Left, Outstanding Balances Due on Right -->
                <div class="soa-bottom-section">
                    <div class="soa-section-title">II. Balances Due &amp; Acknowledgement</div>
                    <div class="soa-bottom-grid">
                    <div>
                        <div class="soa-notes-box">
                            <strong>Reminders &amp; Payment Terms</strong>
                            Please verify all entries above against your official collection receipts. Settle any remaining unpaid rent, utility charges, or arrears promptly at the <?php echo htmlspecialchars($selectedBranch); ?> collection office. Discrepancies should be reported within 5 business days of statement receipt.
                        </div>

                        <div class="signature-grid">
                            <div class="sig-box">
                                <input type="text" class="sig-name-input" id="issuerName" placeholder="Issued By Name" value="<?php echo htmlspecialchars($issuerDefault); ?>">
                                <div class="sig-role">Prepared / Issued By</div>
                            </div>
                            <div class="sig-box">
                                <input type="text" class="sig-name-input" id="receiverName" placeholder="Tenant / Representative Name">
                                <div class="sig-role">Received By (Signature over Printed Name)</div>
                            </div>
                        </div>
                    </div>

                    <!-- Right: Formal Outstanding Balance Due Box -->
                    <div class="balance-card">
                        <div class="balance-card-head">
                            <span>Outstanding Balances Due</span>
                            <span class="no-print" style="opacity:0.75;font-size:9.5px;font-weight:600;">Editable before print</span>
                        </div>
                        <div class="balance-card-body">
                            <div class="bal-row-group">
                                <div class="bal-line">
                                    <input type="text" class="balance-input label-input" value="Rent (Period Unpaid):" readonly>
                                    <input type="text" class="balance-input value-input" id="rentBalance" value="<?php echo number_format($unpaidRentAmount, 2); ?>">
                                </div>
                                <div class="rent-balances-remarks">
                                    <input type="text" class="balance-input remarks-input" id="rentBalanceRemarks" placeholder="Remarks"
                                           value="<?php echo $totalUnpaidDays > 0 ? htmlspecialchars('₱' . number_format($dailyRent, 2) . ' × ' . $totalUnpaidDays . ' unpaid day(s)') : ''; ?>">
                                </div>
                            </div>

                            <div class="bal-row-group">
                                <div class="bal-line">
                                    <input type="text" class="balance-input label-input" value="Arrears Balance:" readonly>
                                    <input type="text" class="balance-input value-input" id="arrearsBalance" value="<?php echo number_format($ledgerArrearsBal, 2); ?>">
                                </div>
                                <div class="rent-balances-remarks">
                                    <input type="text" class="balance-input remarks-input" id="arrearsBalanceRemarks" placeholder="Remarks">
                                </div>
                            </div>

                            <div class="bal-row-group">
                                <div class="bal-line">
                                    <input type="text" class="balance-input label-input" value="Electricity Balance:" readonly>
                                    <input type="text" class="balance-input value-input" id="electricityBalance" value="<?php echo number_format($ledgerElecBal, 2); ?>">
                                </div>
                                <div class="rent-balances-remarks">
                                    <input type="text" class="balance-input remarks-input" id="electricityBalanceRemarks" placeholder="Remarks">
                                </div>
                            </div>

                            <div class="bal-row-group">
                                <div class="bal-line">
                                    <input type="text" class="balance-input label-input" value="Water Balance:" readonly>
                                    <input type="text" class="balance-input value-input" id="waterBalance" value="<?php echo number_format($ledgerWaterBal, 2); ?>">
                                </div>
                                <div class="rent-balances-remarks">
                                    <input type="text" class="balance-input remarks-input" id="waterBalanceRemarks" placeholder="Remarks">
                                </div>
                            </div>

                            <div id="customFieldsContainer"></div>

                            <div class="total-due-box">
                                <input type="text" class="balance-input label-input" value="TOTAL AMOUNT DUE:" readonly>
                                <input type="text" class="balance-input value-input" id="totalBalance" value="<?php echo number_format($defaultTotalDue, 2); ?>" readonly>
                            </div>

                            <div class="add-field-btn no-print" onclick="addCustomField()">
                                <i class="fas fa-plus mr-1"></i> Add Custom Fee / Adjustment
                            </div>
                        </div>
                    </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script>
        const DEFAULT_LEDGER = {
            rent: <?php echo json_encode($unpaidRentAmount); ?>,
            rentRemark: <?php echo json_encode($totalUnpaidDays > 0 ? ('₱' . number_format($dailyRent, 2) . ' × ' . $totalUnpaidDays . ' unpaid day(s)') : ''); ?>,
            arrears: <?php echo json_encode($ledgerArrearsBal); ?>,
            elec: <?php echo json_encode($ledgerElecBal); ?>,
            water: <?php echo json_encode($ledgerWaterBal); ?>
        };

        function formatNumber(num) {
            return (parseFloat(num) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function parseNumber(str) {
            return parseFloat(String(str || '0').replace(/,/g, '')) || 0;
        }

        function calculateTotal() {
            const rent = parseNumber(document.getElementById('rentBalance')?.value);
            const arrears = parseNumber(document.getElementById('arrearsBalance')?.value);
            const elec = parseNumber(document.getElementById('electricityBalance')?.value);
            const water = parseNumber(document.getElementById('waterBalance')?.value);

            let customSum = 0;
            document.querySelectorAll('.custom-field .value-input').forEach(inp => {
                customSum += parseNumber(inp.value);
            });

            const total = rent + arrears + elec + water + customSum;
            const totalEl = document.getElementById('totalBalance');
            if (totalEl) totalEl.value = formatNumber(total);
        }

        function addCustomField() {
            const container = document.getElementById('customFieldsContainer');
            if (!container) return;

            const group = document.createElement('div');
            group.className = 'bal-row-group custom-field';
            group.innerHTML = `
                <div class="bal-line">
                    <input type="text" class="balance-input label-input" placeholder="Charge / Fee Label">
                    <input type="text" class="balance-input value-input" value="0.00">
                    <button type="button" class="delete-btn no-print" title="Remove">×</button>
                </div>
                <div class="rent-balances-remarks">
                    <input type="text" class="balance-input remarks-input" placeholder="Remarks">
                </div>
            `;

            const valInput = group.querySelector('.value-input');
            valInput.addEventListener('input', calculateTotal);
            valInput.addEventListener('blur', function () { this.value = formatNumber(parseNumber(this.value)); });
            group.querySelector('.delete-btn').addEventListener('click', function () {
                container.removeChild(group);
                calculateTotal();
            });

            container.appendChild(group);
            calculateTotal();
        }

        function resetToLedger() {
            const r = document.getElementById('rentBalance');
            const rr = document.getElementById('rentBalanceRemarks');
            const a = document.getElementById('arrearsBalance');
            const e = document.getElementById('electricityBalance');
            const w = document.getElementById('waterBalance');
            if (r) r.value = formatNumber(DEFAULT_LEDGER.rent);
            if (rr) rr.value = DEFAULT_LEDGER.rentRemark;
            if (a) a.value = formatNumber(DEFAULT_LEDGER.arrears);
            if (e) e.value = formatNumber(DEFAULT_LEDGER.elec);
            if (w) w.value = formatNumber(DEFAULT_LEDGER.water);
            document.getElementById('customFieldsContainer').innerHTML = '';
            calculateTotal();
        }

        function prepareSinglePagePrint() {
            const issuer = document.getElementById('issuerName');
            const receiver = document.getElementById('receiverName');
            if (issuer) {
                issuer.dataset.ph = issuer.placeholder;
                if (!issuer.value.trim()) issuer.placeholder = '';
            }
            if (receiver) {
                receiver.dataset.ph = receiver.placeholder;
                if (!receiver.value.trim()) receiver.placeholder = '';
            }

            document.querySelectorAll('.rent-balances-remarks').forEach(wrap => {
                const inp = wrap.querySelector('.remarks-input');
                if (inp && !inp.value.trim()) {
                    wrap.classList.add('no-print');
                }
            });

            const sheet = document.querySelector('.soa-sheet');
            if (sheet) {
                sheet.style.zoom = '';
                const hideUnpaid = document.body.classList.contains('hide-unpaid-rows');
                let visibleRows = 0;
                let wrappedLines = 0;
                sheet.querySelectorAll('table.soa-table tbody tr').forEach(tr => {
                    if (hideUnpaid && tr.classList.contains('row-unpaid')) return;
                    visibleRows++;
                    const chargesCell = tr.children[6];
                    if (chargesCell && chargesCell.textContent.trim().length > 26) {
                        wrappedLines += Math.ceil(chargesCell.textContent.trim().length / 26) - 1;
                    }
                });
                const customRows = document.querySelectorAll('#customFieldsContainer .custom-field').length;
                const estPrintHeight = 385 + (visibleRows * 15.5) + (wrappedLines * 10) + (customRows * 22);
                const maxPrintHeightPx = 1035; // usable A4 portrait height at 96dpi (~289mm minus safety margin)
                if (estPrintHeight > maxPrintHeightPx) {
                    const scale = Math.max(0.52, maxPrintHeightPx / estPrintHeight);
                    sheet.style.zoom = scale.toFixed(4);
                }
            }
        }

        function cleanupAfterPrint() {
            const issuer = document.getElementById('issuerName');
            const receiver = document.getElementById('receiverName');
            if (issuer && issuer.dataset.ph !== undefined) issuer.placeholder = issuer.dataset.ph;
            if (receiver && receiver.dataset.ph !== undefined) receiver.placeholder = receiver.dataset.ph;
            document.querySelectorAll('.rent-balances-remarks').forEach(wrap => wrap.classList.remove('no-print'));
            const sheet = document.querySelector('.soa-sheet');
            if (sheet) sheet.style.zoom = '';
        }

        window.addEventListener('beforeprint', prepareSinglePagePrint);
        window.addEventListener('afterprint', cleanupAfterPrint);

        function printStatement() {
            prepareSinglePagePrint();
            window.print();
            setTimeout(cleanupAfterPrint, 500);
        }

        document.addEventListener('DOMContentLoaded', function () {
            ['rentBalance', 'arrearsBalance', 'electricityBalance', 'waterBalance'].forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                el.addEventListener('input', calculateTotal);
                el.addEventListener('blur', function () { this.value = formatNumber(parseNumber(this.value)); });
            });

            const toggleUnpaid = document.getElementById('toggleUnpaidRows');
            if (toggleUnpaid) {
                toggleUnpaid.addEventListener('change', function () {
                    document.body.classList.toggle('hide-unpaid-rows', !this.checked);
                });
            }

            calculateTotal();
        });
    </script>
</body>
</html>

