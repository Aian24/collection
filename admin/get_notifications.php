<?php
include '../config.php';
session_start();

if (!isset($_SESSION['username'])) {
    header('HTTP/1.1 401 Unauthorized');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unauthorized', 'notifications' => [], 'total' => 0]);
    exit();
}
session_write_close();

date_default_timezone_set('Asia/Manila');

$today = date('Y-m-d');
$startOfDay = $today . ' 00:00:00';
$endOfDay = $today . ' 23:59:59';

$branch_filter = isset($_GET['branch']) ? trim($_GET['branch']) : '';
$limit_param = isset($_GET['limit']) ? $_GET['limit'] : '20';
$limit = ($limit_param === 'all') ? 250 : max(10, min(100, intval($limit_param)));

$table_branch_map = [
    'Sanko Market' => 'collected',
    'Nova Market'  => 'collectednova',
    'APM'          => 'collectedapm',
];

function get_table_columns($conn, $table) {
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

function select_col_expr($colsMap, $colName, $defaultSql = '0') {
    return isset($colsMap[strtolower($colName)]) ? "`{$colName}`" : "{$defaultSql} AS `{$colName}`";
}

function build_collection_select($conn, $table) {
    $colsMap = get_table_columns($conn, $table);
    $fields = [
        'transaction_number',
        'tenantname',
        'spacecode',
        'collector',
        select_col_expr($colsMap, 'payment_method', "''"),
        'paidrent',
        'paidbal',
        select_col_expr($colsMap, 'paidelec', '0'),
        select_col_expr($colsMap, 'paidelecarrear', '0'),
        select_col_expr($colsMap, 'paidwater', '0'),
        select_col_expr($colsMap, 'paidwaterarrear', '0'),
        select_col_expr($colsMap, 'total', '0'),
        select_col_expr($colsMap, 'charges', "''"),
        'collected_date',
        'branch',
    ];
    return "(SELECT " . implode(', ', $fields) . " FROM `{$table}` WHERE collected_date BETWEEN ? AND ?)";
}

function parse_charges_total($chargesRaw) {
    if (empty($chargesRaw) || $chargesRaw === 'null') return 0.0;
    $sum = 0.0;
    $decoded = json_decode($chargesRaw, true);
    if (is_array($decoded)) {
        foreach ($decoded as $val) {
            $sum += floatval(str_replace(',', '', (string)$val));
        }
        return $sum;
    }
    if (preg_match_all('/[^:,]+:\s*([\d,]+(?:\.\d+)?)/', (string)$chargesRaw, $matches)) {
        foreach ($matches[1] as $numStr) {
            $sum += floatval(str_replace(',', '', $numStr));
        }
    }
    return $sum;
}

function compute_tx_breakdown($row) {
    $paidrent = floatval($row['paidrent'] ?? 0);
    $paidbal = floatval($row['paidbal'] ?? 0);
    $paidelec = floatval($row['paidelec'] ?? 0) + floatval($row['paidelecarrear'] ?? 0);
    $paidwater = floatval($row['paidwater'] ?? 0) + floatval($row['paidwaterarrear'] ?? 0);
    $charges_total = parse_charges_total($row['charges'] ?? '');

    $computed = $paidrent + $paidbal + $paidelec + $paidwater + $charges_total;
    $stored_total = floatval($row['total'] ?? 0);
    $amount = ($computed > 0) ? $computed : $stored_total;

    $parts = [];
    if ($paidrent > 0) $parts[] = 'Rent';
    if ($paidbal > 0) $parts[] = 'Arrear';
    if ($paidelec > 0) $parts[] = 'Elec';
    if ($paidwater > 0) $parts[] = 'Water';
    if ($charges_total > 0) $parts[] = 'Charges';

    return [
        'paidrent'      => round($paidrent, 2),
        'paidbal'       => round($paidbal, 2),
        'paidelec'      => round($paidelec, 2),
        'paidwater'     => round($paidwater, 2),
        'charges_total' => round($charges_total, 2),
        'amount'        => round($amount, 2),
        'parts'         => $parts,
    ];
}

function format_relative_time($timestamp) {
    if (!$timestamp) return '';
    $diff = time() - $timestamp;
    if ($diff < 60) return 'just now';
    if ($diff < 3600) {
        $mins = (int) floor($diff / 60);
        return $mins . ' min' . ($mins > 1 ? 's' : '') . ' ago';
    }
    return date('h:i A', $timestamp);
}

$queries = [];
if (isset($table_branch_map[$branch_filter])) {
    $queries[] = build_collection_select($conn, $table_branch_map[$branch_filter]);
} else {
    $branch_filter = '';
    foreach ($table_branch_map as $tbl) {
        $queries[] = build_collection_select($conn, $tbl);
    }
}

$all_items = [];
$total_payments = 0;
$total_collected = 0.0;
$branch_counts = [
    'APM'          => 0,
    'Sanko Market' => 0,
    'Nova Market'  => 0,
];

// Fetch today's payment transactions
$sql = implode(' UNION ALL ', $queries) . ' ORDER BY collected_date DESC';
$stmt = mysqli_prepare($conn, $sql);
if ($stmt) {
    $param_count = count($queries) * 2;
    $types = str_repeat('s', $param_count);
    $bind_params = [];
    for ($i = 0; $i < count($queries); $i++) {
        $bind_params[] = $startOfDay;
        $bind_params[] = $endOfDay;
    }
    mysqli_stmt_bind_param($stmt, $types, ...$bind_params);
    if (mysqli_stmt_execute($stmt)) {
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $b = compute_tx_breakdown($row);
            $action = empty($b['parts']) ? 'payment recorded' : 'paid ' . strtolower(implode(' & ', $b['parts']));

            $branch = trim((string)($row['branch'] ?? ''));
            if ($branch !== '') {
                $branch_counts[$branch] = ($branch_counts[$branch] ?? 0) + 1;
            }

            $ts = strtotime($row['collected_date'] ?? '') ?: time();
            $tx = (string)($row['transaction_number'] ?? '');
            $tenant = trim((string)($row['tenantname'] ?? 'Tenant'));
            $chargesText = trim((string)($row['charges'] ?? ''));
            if ($chargesText === 'null') $chargesText = '';

            $total_payments++;
            $total_collected += $b['amount'];

            $all_items[] = [
                'id'                 => 'pay-' . ($branch ?: 'br') . '-' . ($tx ?: $ts . '-' . $total_payments),
                'type'               => 'payment',
                'transaction_number' => $tx,
                'tenantname'         => $tenant,
                'spacecode'          => (string)($row['spacecode'] ?? ''),
                'collector'          => (string)($row['collector'] ?? ''),
                'payment_method'     => (string)($row['payment_method'] ?? ''),
                'note'               => '',
                'paidrent'           => $b['paidrent'],
                'paidbal'            => $b['paidbal'],
                'paidelec'           => $b['paidelec'],
                'paidwater'          => $b['paidwater'],
                'charges_total'      => $b['charges_total'],
                'charges_text'       => $chargesText,
                'payment_tags'       => $b['parts'],
                'amount'             => $b['amount'],
                'message'            => $tenant . ' ' . $action,
                'branch'             => $branch,
                'time'               => format_relative_time($ts),
                'time_exact'         => date('h:i A', $ts),
                'timestamp'          => $ts,
            ];
        }
        mysqli_free_result($res);
    }
    mysqli_stmt_close($stmt);
}

// Fetch today's voided transactions for operational alerts
$void_count = 0;
$voidColsMap = get_table_columns($conn, 'void');
$void_select = implode(', ', [
    'transaction_number',
    'branch',
    'spacecode',
    'note',
    'void_date',
    'paidrent',
    'paidbal',
    select_col_expr($voidColsMap, 'paidelec', '0'),
    select_col_expr($voidColsMap, 'paidelecarrear', '0'),
    select_col_expr($voidColsMap, 'paidwater', '0'),
    select_col_expr($voidColsMap, 'paidwaterarrear', '0'),
    select_col_expr($voidColsMap, 'charges', "''"),
    'collector',
    'tenantname',
]);
$void_sql = "SELECT {$void_select} FROM void WHERE void_date BETWEEN ? AND ?";
if ($branch_filter !== '') {
    $void_sql .= " AND branch = ?";
}
$void_sql .= " ORDER BY void_date DESC LIMIT 50";

$void_stmt = mysqli_prepare($conn, $void_sql);
if ($void_stmt) {
    if ($branch_filter !== '') {
        mysqli_stmt_bind_param($void_stmt, 'sss', $startOfDay, $endOfDay, $branch_filter);
    } else {
        mysqli_stmt_bind_param($void_stmt, 'ss', $startOfDay, $endOfDay);
    }
    if (mysqli_stmt_execute($void_stmt)) {
        $vres = mysqli_stmt_get_result($void_stmt);
        while ($vrow = mysqli_fetch_assoc($vres)) {
            $vb = compute_tx_breakdown($vrow);
            $vts = strtotime($vrow['void_date'] ?? '') ?: time();
            $vtx = (string)($vrow['transaction_number'] ?? '');
            $vbranch = trim((string)($vrow['branch'] ?? ''));
            $vtenant = trim((string)($vrow['tenantname'] ?? 'Transaction'));
            $vnote = trim((string)($vrow['note'] ?? 'Voided receipt'));
            $vChargesText = trim((string)($vrow['charges'] ?? ''));
            if ($vChargesText === 'null') $vChargesText = '';

            $void_count++;
            $all_items[] = [
                'id'                 => 'void-' . ($vbranch ?: 'br') . '-' . ($vtx ?: $vts . '-' . $void_count),
                'type'               => 'void',
                'transaction_number' => $vtx,
                'tenantname'         => $vtenant,
                'spacecode'          => (string)($vrow['spacecode'] ?? ''),
                'collector'          => (string)($vrow['collector'] ?? ''),
                'payment_method'     => 'Voided',
                'note'               => $vnote,
                'paidrent'           => $vb['paidrent'],
                'paidbal'            => $vb['paidbal'],
                'paidelec'           => $vb['paidelec'],
                'paidwater'          => $vb['paidwater'],
                'charges_total'      => $vb['charges_total'],
                'charges_text'       => $vChargesText,
                'payment_tags'       => $vb['parts'],
                'amount'             => $vb['amount'],
                'message'            => 'Voided: ' . $vtenant . ($vnote !== '' ? ' (' . $vnote . ')' : ''),
                'branch'             => $vbranch,
                'time'               => format_relative_time($vts),
                'time_exact'         => date('h:i A', $vts),
                'timestamp'          => $vts,
            ];
        }
        mysqli_free_result($vres);
    }
    mysqli_stmt_close($void_stmt);
}

mysqli_close($conn);

usort($all_items, function ($a, $b) {
    return $b['timestamp'] <=> $a['timestamp'];
});

$notifications = array_slice($all_items, 0, $limit);

header('Content-Type: application/json');
echo json_encode([
    'notifications'   => $notifications,
    'total'           => $total_payments,
    'void_count'      => $void_count,
    'total_collected' => round($total_collected, 2),
    'branch_counts'   => $branch_counts,
    'date'            => $today,
]);
