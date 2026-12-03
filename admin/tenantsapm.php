<?php
ob_start(); // Start output buffering
include '../config.php'; // Include your database configuration
include 'includes/tenant_helpers.php'; // Shared tenant helpers
include 'tenant_history_logger.php'; // Include tenant history logger
session_start();

// Set timezone to Manila
date_default_timezone_set('Asia/Manila');

// Check if user is logged in
if (!isset($_SESSION["username"])) {
    header("Location: ../index.php");
    exit();
}
$lname = isset($_SESSION["lname"]) ? $_SESSION["lname"] : "Admin";

$successMessage = ''; // Variable to hold success message

// Get all branch tables
$tables_query = "SHOW TABLES";
$tables_result = $conn->query($tables_query);
$allowedTables = [];

// Filter tables to get only branch tables (excluding collected tables)
while ($table = $tables_result->fetch_array()) {
    $table_name = $table[0];
    // Only include tables that are not collection tables
    if (!str_starts_with($table_name, 'collected') && 
        (in_array($table_name, ['apm', 'nova', 'sanko']) || 
        // For custom branch tables, check if their collection table exists
        $conn->query("SHOW TABLES LIKE 'collected$table_name'")->num_rows > 0)) {
        $allowedTables[] = $table_name;
    }
}

// Set the selected branch to APM by default
$branch = 'apm';


// Handle Create operation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    // Check if branch is selected before attempting insert
    if (!empty($_POST['branch'])) {
        $tenantname = $_POST['tenantname'];
        $tenantcode = $_POST['tenantcode'];
        $spacecode = $_POST['spacecode'];
        // Ensure numerical fields are treated correctly, prevent issues with currency symbols etc.
        $daily = filter_var($_POST['daily'], FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $rentbal = filter_var($_POST['rentbal'], FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $runningbal = filter_var($_POST['runningbal'], FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $elecbal = filter_var($_POST['elecbal'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $elecarrear = filter_var($_POST['elecarrear'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $waterbal = filter_var($_POST['waterbal'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $waterarrear = filter_var($_POST['waterarrear'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $started_date = $_POST['started_date'];
        $branch = $_POST['branch']; // Get the selected branch from the modal/form

        // Dynamic table name based on selected branch (already validated if !empty($branch))
        $tableName = $conn->real_escape_string($branch); // Sanitize table name just in case

        // Validate table name against expected values to prevent SQL injection
        if (in_array($tableName, $allowedTables)) {
             // Check for duplicate space code (primary unique key per stall)
             $checkQuery = "SELECT * FROM $tableName WHERE LOWER(spacecode) = LOWER(?)";
             $checkStmt = $conn->prepare($checkQuery);
             $checkStmt->bind_param("s", $spacecode);
             $checkStmt->execute();
             $checkResult = $checkStmt->get_result();
             
             if ($checkResult->num_rows > 0) {
                 $_SESSION['errorMessage'] = "Cannot add tenant. Space Code '" . htmlspecialchars($spacecode) . "' already exists in " . strtoupper($branch) . " branch!";
                 $checkStmt->close();
                 header("Location: ".$_SERVER['PHP_SELF']."?branch=" . urlencode($branch));
                 exit();
             }
             $checkStmt->close();
             
             $insertQuery = "INSERT INTO $tableName (tenantname, tenantcode, spacecode, daily, rentbal, runningbal, elecbal, elecarrear, waterbal, waterarrear, started_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
             $stmt = $conn->prepare($insertQuery);
             // Use "d" for decimal/double for float/double types in bind_param
             $stmt->bind_param("ssssdddddds", $tenantname, $tenantcode, $spacecode, $daily, $rentbal, $runningbal, $elecbal, $elecarrear, $waterbal, $waterarrear, $started_date);

            if ($stmt->execute()) {
                // Get the inserted tenant ID
                $insertedId = $conn->insert_id;
                
                // Prepare tenant data for logging
                $tenantData = [
                    'id' => $insertedId,
                    'tenantname' => $tenantname,
                    'tenantcode' => $tenantcode,
                    'spacecode' => $spacecode,
                    'daily' => $daily,
                    'rentbal' => $rentbal,
                    'runningbal' => $runningbal,
                    'elecbal' => $elecbal,
                    'elecarrear' => $elecarrear,
                    'waterbal' => $waterbal,
                    'waterarrear' => $waterarrear
                ];
                
                // Get user information
                $userEmail = $_SESSION['username'] ?? 'unknown';
                $userName = $_SESSION['fname'] . ' ' . $_SESSION['lname'] ?? 'Unknown User';
                
                // Log tenant creation
                logTenantHistory($conn, 'created', $tenantData, $userEmail, $userName, $branch);
                
                $_SESSION['successMessage'] = "Tenant added successfully to " . strtoupper($branch) . "!"; // Store success message in session
                // Redirect back to the same branch view
                header("Location: ".$_SERVER['PHP_SELF']."?branch=" . urlencode($branch));
                exit();
            } else {
                // Handle insertion error (optional)
                 $_SESSION['errorMessage'] = "Error adding tenant: " . $conn->error;
                 header("Location: ".$_SERVER['PHP_SELF']."?branch=" . urlencode($branch));
                 exit();
            }
             $stmt->close();
        } else {
            // Handle invalid branch submission (optional)
             $_SESSION['errorMessage'] = "Invalid branch selected!";
             header("Location: ".$_SERVER['PHP_SELF']);
             exit();
        }
    } else {
         $_SESSION['errorMessage'] = "Please select a branch before adding a tenant.";
         header("Location: ".$_SERVER['PHP_SELF']);
         exit();
    }
}


// Fetch updated data if a branch is selected and is valid
$data = [];
if (!empty($branch) && in_array($branch, $allowedTables)) {
     $tableName = $conn->real_escape_string($branch);
    $query = "SELECT * FROM $tableName"; // Use the selected branch table
    $result = $conn->query($query);
    if ($result) {
        $data = $result->fetch_all(MYSQLI_ASSOC);
        $result->free(); // Free result set
    } else {
        // Handle query error (optional)
        $_SESSION['errorMessage'] = "Error fetching data: " . $conn->error;
         // Optionally unset branch to show the "Please select branch" message again
         // $branch = '';
    }
}

// Calculate totals (only if data is fetched)
$totalDaily = 0;
$totalRentBal = 0;
$totalRunningBal = 0;
$totalRentOutstanding = 0;
$totalElecBal = 0;
$totalElecArrear = 0;
$totalElecOutstanding = 0;
$totalWaterBal = 0;
$totalWaterArrear = 0;
$totalWaterOutstanding = 0;
$totalCombinedArrears = 0;
$grandTotalOutstanding = 0;

$activeCount = 0;
$archivedCount = 0;

foreach ($data as $row) {
    $isActiveRow = !isset($row['is_active']) || (int)$row['is_active'] === 1;
    if (!$isActiveRow) {
        $archivedCount++;
        continue;
    }
    $activeCount++;
    $daily = (float)($row['daily'] ?? 0);
    $r_bal = (float)($row['rentbal'] ?? 0);
    $r_arr = (float)($row['runningbal'] ?? 0);
    $e_bal = (float)($row['elecbal'] ?? 0);
    $e_arr = (float)($row['elecarrear'] ?? 0);
    $w_bal = (float)($row['waterbal'] ?? 0);
    $w_arr = (float)($row['waterarrear'] ?? 0);
    
    $r_out = $r_bal + $r_arr;
    $e_out = $e_bal + $e_arr;
    $w_out = $w_bal + $w_arr;
    $c_arr = $r_arr + $e_arr + $w_arr;
    $g_out = $r_out + $e_out + $w_out;

    $totalDaily += $daily;
    $totalRentBal += $r_bal;
    $totalRunningBal += $r_arr;
    $totalRentOutstanding += $r_out;
    $totalElecBal += $e_bal;
    $totalElecArrear += $e_arr;
    $totalElecOutstanding += $e_out;
    $totalWaterBal += $w_bal;
    $totalWaterArrear += $w_arr;
    $totalWaterOutstanding += $w_out;
    $totalCombinedArrears += $c_arr;
    $grandTotalOutstanding += $g_out;
}

// Direct export handling (Excel & CSV)
if (isset($_GET['export']) && in_array($_GET['export'], ['excel', 'csv'])) {
    $exportFormat = $_GET['export'];
    $exportDate = date('Y-m-d');
    
    if ($exportFormat === 'csv') {
        $filename = "APM_Tenants_" . $exportDate . ".csv";
        
        if (ob_get_length()) ob_end_clean();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        fputs($output, "\xEF\xBB\xBF"); // UTF-8 BOM
        
        fputcsv($output, [
            'Tenant Name',
            'Tenant Code',
            'Space Code',
            'Daily Rent',
            'Rent Bal',
            'Rent Arrear',
            'Rent Total Out',
            'Elec Bal',
            'Elec Arrear',
            'Elec Total Out',
            'Water Bal',
            'Water Arrear',
            'Water Total Out',
            'Total Arrears',
            'Grand Total Out',
            'Started Date'
        ]);
        
        foreach ($data as $row) {
            $r_bal = (float)($row['rentbal'] ?? 0);
            $r_arr = (float)($row['runningbal'] ?? 0);
            $e_bal = (float)($row['elecbal'] ?? 0);
            $e_arr = (float)($row['elecarrear'] ?? 0);
            $w_bal = (float)($row['waterbal'] ?? 0);
            $w_arr = (float)($row['waterarrear'] ?? 0);

            $r_out = $r_bal + $r_arr;
            $e_out = $e_bal + $e_arr;
            $w_out = $w_bal + $w_arr;
            $t_arr = $r_arr + $e_arr + $w_arr;
            $g_out = $r_out + $e_out + $w_out;
            
            fputcsv($output, [
                $row['tenantname'] ?? '',
                $row['tenantcode'] ?? '',
                $row['spacecode'] ?? '',
                number_format((float)($row['daily'] ?? 0), 2, '.', ''),
                number_format($r_bal, 2, '.', ''),
                number_format($r_arr, 2, '.', ''),
                number_format($r_out, 2, '.', ''),
                number_format($e_bal, 2, '.', ''),
                number_format($e_arr, 2, '.', ''),
                number_format($e_out, 2, '.', ''),
                number_format($w_bal, 2, '.', ''),
                number_format($w_arr, 2, '.', ''),
                number_format($w_out, 2, '.', ''),
                number_format($t_arr, 2, '.', ''),
                number_format($g_out, 2, '.', ''),
                $row['started_date'] ?? ''
            ]);
        }
        
        fputcsv($output, [
            'TOTAL',
            '',
            '',
            number_format($totalDaily, 2, '.', ''),
            number_format($totalRentBal, 2, '.', ''),
            number_format($totalRunningBal, 2, '.', ''),
            number_format($totalRentOutstanding, 2, '.', ''),
            number_format($totalElecBal, 2, '.', ''),
            number_format($totalElecArrear, 2, '.', ''),
            number_format($totalElecOutstanding, 2, '.', ''),
            number_format($totalWaterBal, 2, '.', ''),
            number_format($totalWaterArrear, 2, '.', ''),
            number_format($totalWaterOutstanding, 2, '.', ''),
            number_format($totalCombinedArrears, 2, '.', ''),
            number_format($grandTotalOutstanding, 2, '.', ''),
            ''
        ]);
        
        fclose($output);
        $conn->close();
        exit();
    } elseif ($exportFormat === 'excel') {
        require_once '../vendor/autoload.php';
        
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('APM Tenants');
        
        $headers = [
            'Tenant Name',
            'Tenant Code',
            'Space Code',
            'Daily Rent',
            'Rent Bal',
            'Rent Arrear',
            'Rent Total Out',
            'Elec Bal',
            'Elec Arrear',
            'Elec Total Out',
            'Water Bal',
            'Water Arrear',
            'Water Total Out',
            'Total Arrears',
            'Grand Total Out',
            'Started Date'
        ];
        
        $headerCol = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($headerCol . '1', $header);
            $headerCol++;
        }
        $lastCol = 'P';
        
        // Header styling
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E293B']
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
            ]
        ];
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray($headerStyle);
        $sheet->getRowDimension(1)->setRowHeight(25);
        
        $rowIdx = 2;
        foreach ($data as $row) {
            $r_bal = (float)($row['rentbal'] ?? 0);
            $r_arr = (float)($row['runningbal'] ?? 0);
            $e_bal = (float)($row['elecbal'] ?? 0);
            $e_arr = (float)($row['elecarrear'] ?? 0);
            $w_bal = (float)($row['waterbal'] ?? 0);
            $w_arr = (float)($row['waterarrear'] ?? 0);

            $r_out = $r_bal + $r_arr;
            $e_out = $e_bal + $e_arr;
            $w_out = $w_bal + $w_arr;
            $t_arr = $r_arr + $e_arr + $w_arr;
            $g_out = $r_out + $e_out + $w_out;
            
            $sheet->setCellValue('A' . $rowIdx, $row['tenantname'] ?? '');
            $sheet->setCellValueExplicit('B' . $rowIdx, $row['tenantcode'] ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C' . $rowIdx, $row['spacecode'] ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('D' . $rowIdx, (float)($row['daily'] ?? 0));
            $sheet->setCellValue('E' . $rowIdx, $r_bal);
            $sheet->setCellValue('F' . $rowIdx, $r_arr);
            $sheet->setCellValue('G' . $rowIdx, $r_out);
            $sheet->setCellValue('H' . $rowIdx, $e_bal);
            $sheet->setCellValue('I' . $rowIdx, $e_arr);
            $sheet->setCellValue('J' . $rowIdx, $e_out);
            $sheet->setCellValue('K' . $rowIdx, $w_bal);
            $sheet->setCellValue('L' . $rowIdx, $w_arr);
            $sheet->setCellValue('M' . $rowIdx, $w_out);
            $sheet->setCellValue('N' . $rowIdx, $t_arr);
            $sheet->setCellValue('O' . $rowIdx, $g_out);
            $sheet->setCellValue('P' . $rowIdx, $row['started_date'] ?? '');
            
            $rowIdx++;
        }
        
        // Totals row
        $sheet->setCellValue('A' . $rowIdx, 'TOTAL');
        $sheet->setCellValue('D' . $rowIdx, $totalDaily);
        $sheet->setCellValue('E' . $rowIdx, $totalRentBal);
        $sheet->setCellValue('F' . $rowIdx, $totalRunningBal);
        $sheet->setCellValue('G' . $rowIdx, $totalRentOutstanding);
        $sheet->setCellValue('H' . $rowIdx, $totalElecBal);
        $sheet->setCellValue('I' . $rowIdx, $totalElecArrear);
        $sheet->setCellValue('J' . $rowIdx, $totalElecOutstanding);
        $sheet->setCellValue('K' . $rowIdx, $totalWaterBal);
        $sheet->setCellValue('L' . $rowIdx, $totalWaterArrear);
        $sheet->setCellValue('M' . $rowIdx, $totalWaterOutstanding);
        $sheet->setCellValue('N' . $rowIdx, $totalCombinedArrears);
        $sheet->setCellValue('O' . $rowIdx, $grandTotalOutstanding);
        
        $totalStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F1F5F9']
            ],
            'borders' => [
                'top' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN],
                'bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_DOUBLE]
            ]
        ];
        $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray($totalStyle);
        
        $sheet->getStyle("D2:O{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("B2:C{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("P2:P{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        
        foreach (range('A', $lastCol) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        
        $filename = "APM_Tenants_" . $exportDate . ".xlsx";
        
        if (ob_get_length()) ob_end_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        $conn->close();
        exit();
    }
}

// Get messages from session
$successMessage = isset($_SESSION['successMessage']) ? $_SESSION['successMessage'] : '';
$errorMessage = isset($_SESSION['errorMessage']) ? $_SESSION['errorMessage'] : '';

// Unset session messages after retrieving them
unset($_SESSION['successMessage']);
unset($_SESSION['errorMessage']);

$conn->close(); // Close the database connection

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="shortcut icon" type="image/x-icon" href="../images/lc.png" />
    <title>LCLopez Resources - Tenant Management <?php echo !empty($branch) ? '- ' . strtoupper($branch) : ''; ?></title>
    
    <!-- SB Admin 2 / Modern Dashboard Styles -->
    <link href="vendor/fontawesome-free/css/all.min.css" rel="stylesheet" type="text/css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="css/sb-admin-2.min.css" rel="stylesheet">
    <link href="css/modern-dashboard.css?v=<?= time() ?>" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="https://code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css">

    <style>
        /* Hide DataTables buttons in table toolbar so export only appears in Hero */
        .dt-buttons {
            display: none !important;
        }

        /* Summary Cards Grid (Compact & Light) */
        .summary-dashboard {
            margin-top: 1.1rem;
            margin-bottom: 0.5rem;
        }
        .summary-card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .summary-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.08), 0 4px 6px -2px rgba(0, 0, 0, 0.04);
        }
        .summary-card-header {
            padding: 10px 16px;
            font-size: 0.82rem;
            font-weight: 700;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .summary-card-body {
            padding: 14px 16px;
            flex-grow: 1;
        }
        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 5px 0;
            font-size: 0.88rem;
            color: #475569;
        }
        .summary-row .label {
            font-weight: 500;
        }
        .summary-row .value {
            font-weight: 700;
            color: #1e293b;
        }
        .summary-card-footer {
            padding: 12px 16px;
            border-top: 1px dashed #cbd5e1;
            background: #f8fafc;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .summary-card-footer .total-label {
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
        }
        .summary-card-footer .total-val {
            font-size: 1.25rem;
            font-weight: 800;
        }

        /* Card Specific Themes */
        .card-rent {
            border-top: 4px solid #2563eb;
        }
        .card-rent .summary-card-header {
            background: #eff6ff;
            color: #1d4ed8;
        }
        .card-rent .summary-card-footer .total-val {
            color: #1d4ed8;
        }

        .card-elec {
            border-top: 4px solid #f59e0b;
        }
        .card-elec .summary-card-header {
            background: #fffbeb;
            color: #b45309;
        }
        .card-elec .summary-card-footer .total-val {
            color: #b45309;
        }

        .card-water {
            border-top: 4px solid #06b6d4;
        }
        .card-water .summary-card-header {
            background: #ecfeff;
            color: #0e7490;
        }
        .card-water .summary-card-footer .total-val {
            color: #0e7490;
        }

        .card-grand {
            border-top: 4px solid #6366f1;
        }
        .card-grand .summary-card-header {
            background: #eef2ff;
            color: #4338ca;
        }
        .card-grand .summary-card-footer {
            background: #f5f3ff;
        }
        .card-grand .summary-card-footer .total-val {
            color: #4338ca;
            font-size: 1.35rem;
        }

        /* SweetAlert2 custom styling */
        .swal2-popup { font-size: 0.875rem; }
        .swal2-title { font-size: 1.25rem; }
        .swal2-html-container { font-size: 0.875rem; }

        /* Custom File Upload Dropzone */
        .custom-file-dropzone, .custom-file-dropzone-branch {
            border: 2px dashed #4e73df !important;
            background: #f8f9fc;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.2s ease-in-out;
        }
        .custom-file-dropzone:hover, .custom-file-dropzone-branch:hover {
            border-color: #224abe !important;
            background: #eef2ff;
        }
        .visually-hidden {
            position: absolute !important;
            width: 1px !important;
            height: 1px !important;
            padding: 0 !important;
            margin: -1px !important;
            overflow: hidden !important;
            clip: rect(0,0,0,0) !important;
            white-space: nowrap !important;
            border: 0 !important;
        }
    </style>
</head>

<body id="page-top">
    <!-- Modern Page Loader -->
    <div id="loader-overlay" style="display:none;">
        <div class="modern-spinner">
            <div></div><div></div><div></div><div></div>
        </div>
        <div class="loader-text">Loading Data...</div>
    </div>

    <div id="wrapper">
        <!-- Sidebar -->
        
                <ul class="navbar-nav sidebar sidebar-dark accordion" id="accordionSidebar">

            <a class="sidebar-brand d-flex align-items-center" href="adminapm.php">
                <div class="sidebar-brand-icon">
                    <img src="../images/lc.png" alt="logo" class="brand-image">
                </div>
                <div class="sidebar-brand-text mx-3">
                    <span class="brand-text-main">LCLopez</span>
                    <span class="brand-text-sub">Resources</span>
                </div>
            </a>

            <hr class="sidebar-divider my-0">

            <li class="nav-item">
                <a class="nav-link" href="adminapm.php">
                    <i class="fas fa-fw fa-crown dashboard-icon"></i>
                    <span class="dashboard-text">Dashboard</span>
                </a>
            </li>
            <hr class="sidebar-divider">

            <div class="sidebar-heading">
                Menu
            </div>

            <li class="nav-item">
                <a class="nav-link" href="collectionapm.php">
                    <i class="fas fa-fw fa-cash-register"></i>
                    <span>Collection</span>
                </a>
            </li>

            <li class="nav-item">
                <a class="nav-link" href="soaapm.php">
                    <i class="fas fa-fw fa-file-invoice"></i>
                    <span>SOA</span>
                </a>
            </li>

            <li class="nav-item active">
                <a class="nav-link" href="tenantsapm.php">
                    <i class="fas fa-fw fa-user-tie"></i>
                    <span>Tenants</span>
                </a>
            </li>

            <li class="nav-item">
                <a class="nav-link" href="voidedtransactionsapm.php">
                    <i class="fas fa-fw fa-ban"></i>
                    <span>Voided Transactions</span>
                </a>
            </li>

            <li class="nav-item">
                <a class="nav-link" href="../index.php">
                    <i class="fas fa-fw fa-sign-in-alt"></i>
                    <span>Login Page</span>
                </a>
            </li>

            <hr class="sidebar-divider d-none d-md-block">
        </ul>

        <!-- End of Sidebar -->

        <div id="content-wrapper" class="d-flex flex-column">
            <div id="content">
                <!-- Topbar -->
                <nav class="navbar navbar-expand navbar-light bg-white topbar mb-4 static-top shadow">
                    <button id="sidebarToggleTop" class="btn btn-link d-md-none rounded-circle mr-3">
                        <i class="fa fa-bars"></i>
                    </button>
                    <ul class="navbar-nav ml-auto">
                        
                        <!-- Auto Update Toggle -->
                        <li class="nav-item dropdown no-arrow mx-1 d-flex align-items-center">
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="dashboardAutoUpdate" checked>
                                <label class="custom-control-label text-gray-600" for="dashboardAutoUpdate">Auto Update</label>
                                <span class="update-status ml-2"></span>
                            </div>
                        </li>

                        <?php include 'notification_bell.php'; ?>
                        <div class="topbar-divider d-none d-sm-block"></div>
                        <li class="nav-item dropdown no-arrow">
                            <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                <span class="mr-2 d-none d-lg-inline text-gray-600 small"><?php echo htmlspecialchars($lname); ?></span>
                                <img class="img-profile rounded-circle" src="<?php echo isset($_SESSION['profile_photo']) && !empty($_SESSION['profile_photo']) ? htmlspecialchars($_SESSION['profile_photo']) : 'img/undraw_profile.svg'; ?>">
                            </a>
                            <div class="dropdown-menu dropdown-menu-right shadow animated--grow-in" aria-labelledby="userDropdown">
                                <a class="dropdown-item" href="#" data-toggle="modal" data-target="#profileModal">
                                    <i class="fas fa-user fa-sm fa-fw mr-2 text-gray-400"></i> Profile
                                </a>
                                <a class="dropdown-item" href="#" data-toggle="modal" data-target="#settingsModal">
                                    <i class="fas fa-cog fa-sm fa-fw mr-2 text-gray-400"></i> Settings
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item" href="#" data-toggle="modal" data-target="#logoutModal">
                                    <i class="fas fa-sign-out-alt fa-sm fa-fw mr-2 text-gray-400"></i> Logout
                                </a>
                            </div>
                        </li>
                    </ul>
                </nav>
                <!-- End of Topbar -->

                <div class="container-fluid dashboard-container">

        <!-- Modern Hero Header -->
        <div class="page-hero anim-fade-up">
            <div class="page-hero-left">
                <div class="page-hero-icon">
                    <i class="fas fa-user-tie"></i>
                </div>
                <div>
                    <h1 class="page-hero-title">Tenants Management <span class="badge-soft-indigo ml-1" style="font-size:0.74rem; vertical-align:middle;">APM</span> <?= !empty($data) ? '<span class="badge-soft-emerald ml-1" style="font-size:0.74rem; vertical-align:middle;">' . count($data) . ' Tenants</span>' : '' ?></h1>
                    <p class="page-hero-subtitle">APM stalls, daily rent rates &amp; utility balances.</p>
                </div>
            </div>
            <div class="d-flex flex-nowrap align-items-center" style="gap: 6px;">
                <form method="post" class="mb-0" style="min-width: 110px;">
                    <select name="branch" class="form-control form-control-modern w-100" disabled style="background-color: #f1f5f9; cursor: not-allowed; opacity: 0.85;">
                        <option value="apm" selected>APM</option>
                    </select>
                </form>
                <button class="btn btn-compact btn-modern-gradient" data-toggle="modal" data-target="#createModal" <?= empty($branch) ? 'disabled' : '' ?>>
                    <i class="fas fa-user-plus"></i> Add Tenant
                </button>
                <button class="btn btn-compact btn-soft-indigo" data-toggle="modal" data-target="#bulkUpdateModal">
                    <i class="fas fa-upload"></i> Bulk Update
                </button>
                <div class="dropdown">
                    <button class="btn btn-compact btn-soft-emerald dropdown-toggle" type="button" id="exportDropdownMenu" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                        <i class="fas fa-file-export"></i> Export
                    </button>
                    <div class="dropdown-menu dropdown-menu-right shadow" aria-labelledby="exportDropdownMenu">
                        <a class="dropdown-item" href="tenantsapm.php?export=excel" id="headerExportExcel">
                            <i class="fas fa-file-excel text-success mr-2"></i> Export to Excel (.xlsx)
                        </a>
                        <a class="dropdown-item" href="tenantsapm.php?export=csv" id="headerExportCsv">
                            <i class="fas fa-file-csv text-info mr-2"></i> Export to CSV (.csv)
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow mb-4 interactive-card anim-fade-up" style="border:none; --delay: 60ms;">
            <div class="card-body p-3">
                 <?php if (empty($branch)): ?>
                     <div class="alert alert-warning text-center" role="alert">
                         <i class="fas fa-info-circle me-2"></i> Please select a branch from the dropdown above to view tenant data and add new tenants.
                     </div>
                 <?php elseif (!in_array($branch, $allowedTables)): ?>
                     <div class="alert alert-danger text-center" role="alert">
                          <i class="fas fa-exclamation-triangle me-2"></i> Invalid branch selected. Please choose from the list.
                     </div>
                 <?php elseif (empty($data)): ?>
                      <div class="alert alert-info text-center" role="alert">
                           <i class="fas fa-info-circle me-2"></i> No tenant data found for the selected branch (<?= strtoupper($branch) ?>).
                      </div>
                 <?php else: ?>
                      <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap: 8px;">
                          <div class="tenant-status-pills" role="group" aria-label="Stall Status Filter">
                              <button type="button" class="btn tenant-status-filter active" data-status="active">
                                  Active (<?= $activeCount ?>)
                              </button>
                              <button type="button" class="btn tenant-status-filter" data-status="archived">
                                  Archived (<?= $archivedCount ?>)
                              </button>
                              <button type="button" class="btn tenant-status-filter" data-status="all">
                                  All (<?= count($data) ?>)
                              </button>
                          </div>
                      </div>
                      <div class="table-responsive">
                           <table id="tenantTable" class="table table-striped table-bordered dt-responsive nowrap" style="width: 100%;">
                               <thead class="bg-blue-600 text-white"> 
                                   <tr>
                                       <th>Tenant Name</th>
                                       <th>Tenant Code</th>
                                       <th>Space Code</th>
                                       <th>Daily Rent</th>
                                       <th>Rent Bal</th>
                                       <th>Rent Arrear</th>
                                       <th>Rent Total Out</th>
                                       <th>Elec Bal</th>
                                       <th>Elec Arrear</th>
                                       <th>Elec Total Out</th>
                                       <th>Water Bal</th>
                                       <th>Water Arrear</th>
                                       <th>Water Total Out</th>
                                       <th>Total Arrears</th>
                                       <th>Grand Total Out</th>
                                       <th>Started Date</th>
                                       <th>Status</th>
                                       <th>Actions</th>
                                   </tr>
                               </thead>
                               <tbody>
                                   <?php foreach ($data as $row): 
                                       $isActive = !isset($row['is_active']) || (int)$row['is_active'] === 1;
                                       $r_bal = (float)($row['rentbal'] ?? 0);
                                       $r_arr = (float)($row['runningbal'] ?? 0);
                                       $e_bal = (float)($row['elecbal'] ?? 0);
                                       $e_arr = (float)($row['elecarrear'] ?? 0);
                                       $w_bal = (float)($row['waterbal'] ?? 0);
                                       $w_arr = (float)($row['waterarrear'] ?? 0);

                                       $r_out = $r_bal + $r_arr;
                                       $e_out = $e_bal + $e_arr;
                                       $w_out = $w_bal + $w_arr;
                                       $t_arr = $r_arr + $e_arr + $w_arr;
                                       $g_out = $r_out + $e_out + $w_out;
                                   ?>
                                       <tr data-status="<?= $isActive ? 'active' : 'archived' ?>">
                                           <td><?= htmlspecialchars($row['tenantname'] ?? '') ?></td>
                                           <td><?= htmlspecialchars($row['tenantcode'] ?? '') ?></td>
                                           <td><?= htmlspecialchars($row['spacecode'] ?? '') ?></td>
                                           <td><?= number_format((float) ($row['daily'] ?? 0), 2) ?></td>
                                           <td><?= number_format($r_bal, 2) ?></td>
                                           <td><?= number_format($r_arr, 2) ?></td>
                                           <td class="font-weight-bold text-primary"><?= number_format($r_out, 2) ?></td>
                                           <td><?= number_format($e_bal, 2) ?></td>
                                           <td><?= number_format($e_arr, 2) ?></td>
                                           <td class="font-weight-bold text-warning"><?= number_format($e_out, 2) ?></td>
                                           <td><?= number_format($w_bal, 2) ?></td>
                                           <td><?= number_format($w_arr, 2) ?></td>
                                           <td class="font-weight-bold text-info"><?= number_format($w_out, 2) ?></td>
                                           <td class="font-weight-bold text-danger"><?= number_format($t_arr, 2) ?></td>
                                           <td class="font-weight-bold" style="color: #4f46e5;"><?= number_format($g_out, 2) ?></td>
                                           <td><?= htmlspecialchars($row['started_date'] ?? '') ?></td>
                                           <td>
                                               <?php if ($isActive): ?>
                                                   <span class="badge badge-success">Active</span>
                                               <?php else: ?>
                                                   <span class="badge badge-secondary">Archived</span>
                                               <?php endif; ?>
                                           </td>
                                           <td>
                                               <button class="btn btn-warning btn-sm me-1" data-toggle="modal" data-target="#editModal"
                                                   data-id="<?= htmlspecialchars($row['id'] ?? '') ?>"
                                                   data-tenantname="<?= htmlspecialchars($row['tenantname'] ?? '') ?>"
                                                   data-tenantcode="<?= htmlspecialchars($row['tenantcode'] ?? '') ?>"
                                                   data-spacecode="<?= htmlspecialchars($row['spacecode'] ?? '') ?>"
                                                   data-daily="<?= htmlspecialchars($row['daily'] ?? '') ?>"
                                                   data-rentbal="<?= htmlspecialchars($row['rentbal'] ?? '') ?>"
                                                   data-runningbal="<?= htmlspecialchars($row['runningbal'] ?? '') ?>"
                                                   data-elecbal="<?= htmlspecialchars($row['elecbal'] ?? '0') ?>"
                                                   data-elecarrear="<?= htmlspecialchars($row['elecarrear'] ?? '0') ?>"
                                                   data-waterbal="<?= htmlspecialchars($row['waterbal'] ?? '0') ?>"
                                                   data-waterarrear="<?= htmlspecialchars($row['waterarrear'] ?? '0') ?>"
                                                   data-branch="<?= htmlspecialchars($branch) ?>"
                                                   title="Edit Tenant"><i class="fas fa-edit"></i></button>

                                               <button type="button" class="btn btn-<?= $isActive ? 'secondary' : 'success' ?> btn-sm me-1 btn-toggle-status"
                                                   data-branch="<?= htmlspecialchars($branch) ?>"
                                                   data-spacecode="<?= htmlspecialchars($row['spacecode'] ?? '') ?>"
                                                   data-next-active="<?= $isActive ? '0' : '1' ?>"
                                                   title="<?= $isActive ? 'Archive Stall' : 'Restore Stall' ?>">
                                                   <i class="fas fa-<?= $isActive ? 'archive' : 'undo' ?>"></i>
                                               </button>

                                               <button class="btn btn-danger btn-sm" data-toggle="modal" data-target="#deleteModal"
                                                   data-id="<?= htmlspecialchars($row['id'] ?? '') ?>"
                                                   data-branch="<?= htmlspecialchars($branch) ?>"
                                                   title="Delete Tenant"><i class="fas fa-trash-alt"></i></button>
                                           </td>
                                       </tr>
                                   <?php endforeach; ?>
                               </tbody>
                           </table>
                       </div>

                      <div class="summary-dashboard">
                          <div class="row">
                              <!-- RENT SUMMARY -->
                              <div class="col-xl-3 col-md-6 mb-3">
                                  <div class="summary-card card-rent">
                                      <div class="summary-card-header">
                                          <span><i class="fas fa-home mr-1"></i> Rent Breakdown</span>
                                          <span class="badge badge-primary">Rent</span>
                                      </div>
                                      <div class="summary-card-body">
                                          <div class="summary-row">
                                              <span class="label">Daily Rent:</span>
                                              <span class="value"><?= number_format($totalDaily, 2) ?></span>
                                          </div>
                                          <div class="summary-row">
                                              <span class="label">Rent Balance:</span>
                                              <span class="value"><?= number_format($totalRentBal, 2) ?></span>
                                          </div>
                                          <div class="summary-row">
                                              <span class="label">Rent Arrear:</span>
                                              <span class="value"><?= number_format($totalRunningBal, 2) ?></span>
                                          </div>
                                      </div>
                                      <div class="summary-card-footer">
                                          <span class="total-label text-primary">Rent Total Out:</span>
                                          <span class="total-val" data-count-target="<?= round($totalRentOutstanding, 2) ?>" data-count-decimals="2"><?= number_format($totalRentOutstanding, 2) ?></span>
                                      </div>
                                  </div>
                              </div>

                              <!-- ELECTRICITY SUMMARY -->
                              <div class="col-xl-3 col-md-6 mb-3">
                                  <div class="summary-card card-elec">
                                      <div class="summary-card-header">
                                          <span><i class="fas fa-bolt mr-1"></i> Electricity Breakdown</span>
                                          <span class="badge badge-warning text-dark">Elec</span>
                                      </div>
                                      <div class="summary-card-body">
                                          <div class="summary-row">
                                              <span class="label">Elec Balance:</span>
                                              <span class="value"><?= number_format($totalElecBal, 2) ?></span>
                                          </div>
                                          <div class="summary-row">
                                              <span class="label">Elec Arrear:</span>
                                              <span class="value"><?= number_format($totalElecArrear, 2) ?></span>
                                          </div>
                                          <div class="summary-row text-muted" style="font-size: 0.8rem; font-style: italic;">
                                              <span>Current & Arrears</span>
                                              <span>Utility</span>
                                          </div>
                                      </div>
                                      <div class="summary-card-footer">
                                          <span class="total-label text-warning">Elec Total Out:</span>
                                          <span class="total-val" data-count-target="<?= round($totalElecOutstanding, 2) ?>" data-count-decimals="2"><?= number_format($totalElecOutstanding, 2) ?></span>
                                      </div>
                                  </div>
                              </div>

                              <!-- WATER SUMMARY -->
                              <div class="col-xl-3 col-md-6 mb-3">
                                  <div class="summary-card card-water">
                                      <div class="summary-card-header">
                                          <span><i class="fas fa-tint mr-1"></i> Water Breakdown</span>
                                          <span class="badge badge-info">Water</span>
                                      </div>
                                      <div class="summary-card-body">
                                          <div class="summary-row">
                                              <span class="label">Water Balance:</span>
                                              <span class="value"><?= number_format($totalWaterBal, 2) ?></span>
                                          </div>
                                          <div class="summary-row">
                                              <span class="label">Water Arrear:</span>
                                              <span class="value"><?= number_format($totalWaterArrear, 2) ?></span>
                                          </div>
                                          <div class="summary-row text-muted" style="font-size: 0.8rem; font-style: italic;">
                                              <span>Current & Arrears</span>
                                              <span>Utility</span>
                                          </div>
                                      </div>
                                      <div class="summary-card-footer">
                                          <span class="total-label text-info">Water Total Out:</span>
                                          <span class="total-val" data-count-target="<?= round($totalWaterOutstanding, 2) ?>" data-count-decimals="2"><?= number_format($totalWaterOutstanding, 2) ?></span>
                                      </div>
                                  </div>
                              </div>

                              <!-- OVERALL GRAND TOTALS -->
                              <div class="col-xl-3 col-md-6 mb-3">
                                  <div class="summary-card card-grand">
                                      <div class="summary-card-header">
                                          <span><i class="fas fa-calculator mr-1"></i> Overall Totals</span>
                                          <span class="badge badge-indigo text-white" style="background-color: #6366f1;">Combined</span>
                                      </div>
                                      <div class="summary-card-body">
                                          <div class="summary-row">
                                              <span class="label text-danger font-weight-bold">Combined Arrears:</span>
                                              <span class="value text-danger font-weight-bold" data-count-target="<?= round($totalCombinedArrears, 2) ?>" data-count-decimals="2"><?= number_format($totalCombinedArrears, 2) ?></span>
                                          </div>
                                          <div class="summary-row text-muted" style="font-size: 0.78rem;">
                                              <span>Rent + Elec + Water Arrears</span>
                                          </div>
                                      </div>
                                      <div class="summary-card-footer">
                                          <span class="total-label" style="color: #4338ca;">Grand Total Out:</span>
                                          <span class="total-val" data-count-target="<?= round($grandTotalOutstanding, 2) ?>" data-count-decimals="2"><?= number_format($grandTotalOutstanding, 2) ?></span>
                                      </div>
                                  </div>
                              </div>
                          </div>
                      </div>
                  <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <form method="post" action="edittenant.php" id="editForm">
                <div class="modal-content">
                    <div class="modal-header bg-warning text-white">
                        <h5 class="modal-title" id="editModalLabel"><i class="fas fa-edit mr-2"></i> Edit Tenant</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="returnUrl" value="<?= basename($_SERVER['PHP_SELF']) ?>">
                        <input type="hidden" name="editTenantId" id="editTenantId">
                        <input type="hidden" name="editBranch" id="editBranch">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editTenantName" class="form-label">Tenant Name:</label>
                                    <input type="text" name="editTenantName" id="editTenantName" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editTenantCode" class="form-label">Tenant Code:</label>
                                    <input type="text" name="editTenantCode" id="editTenantCode" class="form-control" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editSpaceCode" class="form-label">Space Code:</label>
                                    <input type="text" name="editSpaceCode" id="editSpaceCode" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editDailyRent" class="form-label">Daily Rent:</label>
                                    <input type="text" name="editDailyRent" id="editDailyRent" class="form-control decimal" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editRentBal" class="form-label">Rent Balance:</label>
                                    <input type="text" name="editRentBal" id="editRentBal" class="form-control signed-decimal" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editRunningBal" class="form-label">Rent Arrear:</label>
                                    <input type="text" name="editRunningBal" id="editRunningBal" class="form-control signed-decimal" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editElecBal" class="form-label">Elec Balance:</label>
                                    <input type="text" name="editElecBal" id="editElecBal" class="form-control signed-decimal" value="0">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editElecArrear" class="form-label">Elec Arrear:</label>
                                    <input type="text" name="editElecArrear" id="editElecArrear" class="form-control signed-decimal" value="0">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editWaterBal" class="form-label">Water Balance:</label>
                                    <input type="text" name="editWaterBal" id="editWaterBal" class="form-control signed-decimal" value="0">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="editWaterArrear" class="form-label">Water Arrear:</label>
                                    <input type="text" name="editWaterArrear" id="editWaterArrear" class="form-control signed-decimal" value="0">
                                </div>
                            </div>
                        </div>
                        <small class="text-muted d-block">Note: Positive (<code>+</code>) = owed debt/arrear, negative (<code>-</code>) = overpayment/advance, <code>0</code> = settled.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="post" action="deletetenant.php" id="deleteForm">
                <div class="modal-content">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title" id="deleteModalLabel"><i class="fas fa-trash-alt mr-2"></i> Delete Tenant</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="returnUrl" value="<?= basename($_SERVER['PHP_SELF']) ?>">
                        <input type="hidden" name="deleteTenantId" id="deleteTenantId">
                        <input type="hidden" name="deleteBranch" id="deleteBranch">
                        <p>Are you sure you want to delete this tenant?</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="createModal" tabindex="-1" aria-labelledby="createModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <form method="post" id="createForm">
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title" id="createModalLabel"><i class="fas fa-user-plus mr-2"></i> Add Tenant</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="tenantname" class="form-label">Tenant Name:</label>
                                    <input type="text" name="tenantname" id="tenantname" placeholder="Enter Tenant Name" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="tenantcode" class="form-label">Tenant Code:</label>
                                    <input type="text" name="tenantcode" id="tenantcode" placeholder="Enter Tenant Code" class="form-control" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="spacecode" class="form-label">Space Code:</label>
                                    <input type="text" name="spacecode" id="spacecode" placeholder="Enter Space Code" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="daily" class="form-label">Daily Rent:</label>
                                    <input type="text" name="daily" id="daily" placeholder="Enter Daily Rent" class="form-control decimal" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="rentbal" class="form-label">Rent Balance:</label>
                                    <input type="text" name="rentbal" id="rentbal" placeholder="Enter Rent Balance" class="form-control signed-decimal" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="runningbal" class="form-label">Rent Arrear:</label>
                                    <input type="text" name="runningbal" id="runningbal" placeholder="Enter Rent Arrear" class="form-control signed-decimal" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="elecbal" class="form-label">Elec Balance:</label>
                                    <input type="text" name="elecbal" id="elecbal" placeholder="Enter Elec Balance" value="0" class="form-control signed-decimal">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="elecarrear" class="form-label">Elec Arrear:</label>
                                    <input type="text" name="elecarrear" id="elecarrear" placeholder="Enter Elec Arrear" value="0" class="form-control signed-decimal">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="waterbal" class="form-label">Water Balance:</label>
                                    <input type="text" name="waterbal" id="waterbal" placeholder="Enter Water Balance" value="0" class="form-control signed-decimal">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="waterarrear" class="form-label">Water Arrear:</label>
                                    <input type="text" name="waterarrear" id="waterarrear" placeholder="Enter Water Arrear" value="0" class="form-control signed-decimal">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="started_date" class="form-label">Started Date:</label>
                                    <input type="text" name="started_date" id="started_date" class="form-control datepicker" placeholder="YYYY-MM-DD" value="<?= date('Y-m-d') ?>" readonly required style="cursor: pointer;">
                                </div>
                            </div>
                        </div>
                        <input type="hidden" name="branch" value="<?= htmlspecialchars($branch) ?>">
                        <input type="hidden" name="create" value="1">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Add Tenant</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Core plugin JavaScript-->
    <script src="vendor/jquery/jquery.min.js"></script>
    <script src="https://code.jquery.com/ui/1.13.2/jquery-ui.min.js"></script>
    <script src="vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="vendor/jquery-easing/jquery.easing.min.js"></script>
    <script src="js/sb-admin-2.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap4.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap4.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>


    <script>
        $(document).ready(function () {
            // Initialize jQuery UI Datepicker (matches Collection pages)
            $(".datepicker").datepicker({
                dateFormat: 'yy-mm-dd',
                changeMonth: true,
                changeYear: true
            });

            // Debug: Check for messages
            console.log('Success Message: <?= !empty($successMessage) ? addslashes($successMessage) : "none" ?>');
            console.log('Error Message: <?= !empty($errorMessage) ? addslashes($errorMessage) : "none" ?>');

            // Show success message with SweetAlert2 - moved to top for immediate display
            <?php if (!empty($successMessage)): ?>
                Swal.fire({
                    icon: 'success',
                    title: 'Success!',
                    text: '<?= addslashes($successMessage) ?>',
                    showConfirmButton: true,
                    confirmButtonText: 'OK',
                    confirmButtonColor: '#198754',
                    allowOutsideClick: false,
                    allowEscapeKey: false
                });
            <?php endif; ?>

            // Show error message with SweetAlert2 - moved to top for immediate display
            <?php if (!empty($errorMessage)): ?>
                Swal.fire({
                    icon: 'error',
                    title: 'Error!',
                    text: '<?= addslashes($errorMessage) ?>',
                    showConfirmButton: true,
                    confirmButtonText: 'OK',
                    confirmButtonColor: '#dc3545',
                    allowOutsideClick: false,
                    allowEscapeKey: false
                });
            <?php endif; ?>

            // Initialize DataTable if the table exists (i.e., a branch is selected and has data)
            if ($('#tenantTable').length && $('#tenantTable tbody tr').length > 0) {
                 const tenantTable = $('#tenantTable').DataTable({
                    searching: true,
                    paging: true,
                    lengthMenu: [
                        [10, 25, 50, 100, -1],
                        [10, 25, 50, 100, "All"]
                    ],
                    responsive: true, // Use DataTables responsive plugin
                    // Ensure modern flexbox styling is applied correctly without center buttons
                    "dom": '<"d-flex flex-wrap align-items-center justify-content-between mb-3"l f>rt<"d-flex flex-wrap align-items-center justify-content-between mt-3"i p>',
                    "language": {
                         "search": "Search:", // Customize search label
                         "lengthMenu": "Show _MENU_ entries", // Customize length menu label
                         "info": "Showing _START_ to _END_ of _TOTAL_ entries", // Customize info label
                         "infoEmpty": "Showing 0 to 0 of 0 entries",
                         "infoFiltered": "(filtered from _MAX_ total entries)",
                         "paginate": {
                             "first": "First",
                             "last": "Last",
                             "next": "Next",
                             "previous": "Previous"
                         }
                     },
                     // Prevent the last column (Actions) from being hidden or collapsed
                     "columnDefs": [
                        { "targets": -1, "orderable": false, "width": "140px" }
                     ]
                 });

                 // Initialize export buttons instance for header dropdown trigger
                 new $.fn.dataTable.Buttons(tenantTable, {
                     buttons: [
                         {
                             extend: 'csvHtml5',
                             className: 'buttons-csv',
                             exportOptions: {
                                 columns: ':not(:last-child)'
                             },
                             filename: function () {
                                 var today = new Date();
                                 var d = String(today.getDate()).padStart(2, '0');
                                 var m = String(today.getMonth() + 1).padStart(2, '0');
                                 var y = today.getFullYear();
                                 return 'APM_Tenants_' + y + '-' + m + '-' + d;
                             },
                             title: null
                         },
                         {
                             extend: 'excelHtml5',
                             className: 'buttons-excel',
                             exportOptions: {
                                 columns: ':not(:last-child)'
                             },
                             filename: function () {
                                 var today = new Date();
                                 var d = String(today.getDate()).padStart(2, '0');
                                 var m = String(today.getMonth() + 1).padStart(2, '0');
                                 var y = today.getFullYear();
                                 return 'APM_Tenants_' + y + '-' + m + '-' + d;
                             },
                             title: null,
                             customizeData: function(data) {
                                 var tenantcodeCol = -1;
                                 var spacecodeCol = -1;
                                 for (var k = 0; k < data.header.length; k++) {
                                     if (data.header[k] === 'Tenant Code') tenantcodeCol = k;
                                     if (data.header[k] === 'Space Code') spacecodeCol = k;
                                 }
                                 for (var i = 0; i < data.body.length; i++) {
                                     if (tenantcodeCol !== -1 && data.body[i][tenantcodeCol] !== undefined && data.body[i][tenantcodeCol] !== null) {
                                         data.body[i][tenantcodeCol] = "\u200B" + String(data.body[i][tenantcodeCol]);
                                     }
                                     if (spacecodeCol !== -1 && data.body[i][spacecodeCol] !== undefined && data.body[i][spacecodeCol] !== null) {
                                         data.body[i][spacecodeCol] = "\u200B" + String(data.body[i][spacecodeCol]);
                                     }
                                 }
                             }
                         }
                     ]
                 });

                 // Bind Header Export dropdown items to DataTables export
                 $('#headerExportExcel').on('click', function(e) {
                     e.preventDefault();
                     tenantTable.button('.buttons-excel').trigger();
                 });
                 $('#headerExportCsv').on('click', function(e) {
                     e.preventDefault();
                     tenantTable.button('.buttons-csv').trigger();
                 });
            }


            // Handle Edit Modal Data Population
            $('#editModal').on('show.bs.modal', function (e) {
                const button = $(e.relatedTarget);
                const id = button.data('id');
                const tenantname = button.data('tenantname');
                const tenantcode = button.data('tenantcode');
                const spacecode = button.data('spacecode');
                const daily = button.data('daily');
                const rentbal = button.data('rentbal');
                const runningbal = button.data('runningbal');
                const elecbal = button.data('elecbal') || 0;
                const elecarrear = button.data('elecarrear') || 0;
                const waterbal = button.data('waterbal') || 0;
                const waterarrear = button.data('waterarrear') || 0;
                const branch = button.data('branch');

                $(this).find('#editTenantId').val(id);
                $(this).find('#editTenantName').val(tenantname);
                $(this).find('#editTenantCode').val(tenantcode);
                $(this).find('#editSpaceCode').val(spacecode);
                $(this).find('#editDailyRent').val(daily);
                $(this).find('#editRentBal').val(rentbal);
                $(this).find('#editRunningBal').val(runningbal);
                $(this).find('#editElecBal').val(elecbal);
                $(this).find('#editElecArrear').val(elecarrear);
                $(this).find('#editWaterBal').val(waterbal);
                $(this).find('#editWaterArrear').val(waterarrear);
                $(this).find('#editBranch').val(branch);
            });

            // Handle Delete Modal Data Population
            $('#deleteModal').on('show.bs.modal', function (e) {
                const button = $(e.relatedTarget);
                const id = button.data('id');
                const branch = button.data('branch');

                $(this).find('#deleteTenantId').val(id);
                $(this).find('#deleteBranch').val(branch);
            });

            // Edit form confirmation
            $('#editForm').on('submit', function(e) {
                e.preventDefault();
                const form = this;
                
                Swal.fire({
                    title: 'Update Tenant?',
                    text: "Are you sure you want to save these changes?",
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#0d6efd',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Yes, update it!',
                    cancelButtonText: 'Cancel'
                }).then((result) => {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            });

            // Delete form confirmation
            $('#deleteForm').on('submit', function(e) {
                e.preventDefault();
                const form = this;
                
                Swal.fire({
                    title: 'Delete Tenant?',
                    text: "This action cannot be undone!",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#dc3545',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Yes, delete it!',
                    cancelButtonText: 'Cancel'
                }).then((result) => {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            });

            // Create form confirmation
            $('#createForm').on('submit', function(e) {
                e.preventDefault();
                const form = this;
                
                Swal.fire({
                    title: 'Add New Tenant?',
                    text: "Do you want to add this tenant?",
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#0d6efd',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Yes, add it!',
                    cancelButtonText: 'Cancel'
                }).then((result) => {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            });

             // Optional: Prevent non-numeric input for decimal fields
             $('.decimal').on('input', function() {
                 let value = $(this).val();
                 // Allow digits, a single decimal point, and handle potential leading decimal point
                 value = value.replace(/[^0-9.]/g, ''); // Remove anything that's not a digit or a dot
                 value = value.replace(/\.{2,}/g, '.'); // Replace multiple dots with a single dot
                 value = value.replace(/^\./, '0.'); // Add a leading zero if it starts with a dot
                  // Optional: Restrict to only two decimal places after the dot
                 if (value.includes('.')) {
                      const parts = value.split('.');
                      if (parts[1].length > 2) {
                          value = parts[0] + '.' + parts[1].substring(0, 2);
                      }
                 }
                 $(this).val(value);
             });

             // CSV file validation
             $('#csvFile').on('change', function() {
                 const file = this.files[0];
                 const fileType = file.type || 'application/octet-stream';
                 const fileSize = file.size;
                 
                 // Check file type
                 if (fileType !== 'text/csv' && !file.name.endsWith('.csv')) {
                     Swal.fire({
                         icon: 'error',
                         title: 'Invalid File Type',
                         text: 'Please upload a CSV file',
                         confirmButtonColor: '#dc3545'
                     });
                     this.value = '';
                     return;
                 }
                 
                 // Check file size (max 5MB)
                 if (fileSize > 5 * 1024 * 1024) {
                     Swal.fire({
                         icon: 'error',
                         title: 'File Too Large',
                         text: 'File size should not exceed 5MB',
                         confirmButtonColor: '#dc3545'
                     });
                     this.value = '';
                     return;
                 }
             });

             // Branch name validation
             $('#branchName').on('input', function() {
                 this.value = this.value.toLowerCase().replace(/[^a-z]/g, '');
             });

             // Form validation before submission with SweetAlert2 confirmation
             $('#createBranchModal form').on('submit', function(e) {
                 e.preventDefault();
                 const form = this;
                 const branchName = $('#branchName').val();
                 const csvFile = $('#csvFile').val();
                 
                 if (!branchName) {
                     Swal.fire({
                         icon: 'warning',
                         title: 'Missing Information',
                         text: 'Please enter a branch name',
                         confirmButtonColor: '#0d6efd'
                     });
                     return;
                 }
                 
                 if (!csvFile) {
                     Swal.fire({
                         icon: 'warning',
                         title: 'Missing File',
                         text: 'Please select a CSV file',
                         confirmButtonColor: '#0d6efd'
                     });
                     return;
                 }

                 // Confirmation dialog
                 Swal.fire({
                     title: 'Create New Branch?',
                     text: `Create branch "${branchName}" with the selected CSV data?`,
                     icon: 'question',
                     showCancelButton: true,
                     confirmButtonColor: '#198754',
                     cancelButtonColor: '#6c757d',
                     confirmButtonText: 'Yes, create it!',
                     cancelButtonText: 'Cancel'
                 }).then((result) => {
                     if (result.isConfirmed) {
                         form.submit();
                     }
                 });
             });

             // Bulk Update & Status handling moved to includes/tenant_bulk_script.php

            // Auto Update Functions
            let autoUpdateInterval;
            let countdownInterval;
            let lastUpdateTime;
            const UPDATE_INTERVAL = 59000; // 59 seconds

            function updateTimeRemaining() {
                if ($('#dashboardAutoUpdate').is(':checked') && lastUpdateTime) {
                    const now = new Date().getTime();
                    const nextUpdate = lastUpdateTime + UPDATE_INTERVAL;
                    const remaining = Math.max(0, Math.ceil((nextUpdate - now) / 1000));
                    
                    if (remaining > 0) {
                        $('.update-status').html(`<span class="badge badge-info" style="font-size: 0.75rem; background-color: var(--accent-indigo); color: white;">Next update in ${remaining}s</span>`);
                    } else {
                        $('.update-status').empty();
                    }
                } else {
                    $('.update-status').empty();
                }
            }

            function performUpdate() {
                // Prevent update if a modal is open
                if ($('.modal.show').length > 0) {
                    lastUpdateTime = new Date().getTime(); // Reset timer without interrupting user
                    return;
                }
                
                lastUpdateTime = new Date().getTime();
                if (window.location.pathname.includes('collection.php')) {
                    if (typeof dataTable !== 'undefined') {
                        dataTable.ajax.reload(null, false);
                    }
                } else {
                    location.reload();
                }
            }

            $('#dashboardAutoUpdate').change(function() {
                if ($(this).is(':checked')) {
                    lastUpdateTime = new Date().getTime();
                    autoUpdateInterval = setInterval(performUpdate, UPDATE_INTERVAL);
                    countdownInterval = setInterval(updateTimeRemaining, 1000);
                    updateTimeRemaining();
                } else {
                    clearInterval(autoUpdateInterval);
                    clearInterval(countdownInterval);
                    $('.update-status').empty();
                }
            });

            // Initialize Auto Update if checked
            if ($('#dashboardAutoUpdate').is(':checked')) {
                lastUpdateTime = new Date().getTime();
                autoUpdateInterval = setInterval(performUpdate, UPDATE_INTERVAL);
                countdownInterval = setInterval(updateTimeRemaining, 1000);
                updateTimeRemaining();
            }


        });
    </script>

    <!-- Create Branch Modal -->
    <div class="modal fade" id="createBranchModal" tabindex="-1" aria-labelledby="createBranchModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="post" action="create_branch.php" enctype="multipart/form-data">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title" id="createBranchModalLabel"><i class="fas fa-building mr-2"></i> Create New Branch</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="branchName" class="form-label">Branch Name:</label>
                            <input type="text" name="branchName" id="branchName" class="form-control" required 
                                   placeholder="Enter branch name (lowercase, no spaces)" 
                                   pattern="[a-z]+" 
                                   title="Please use lowercase letters only, no spaces or special characters">
                            <small class="text-muted">Example: apm, nova, sanko</small>
                        </div>
                        <div class="mb-3">
                            <label class="form-label font-weight-bold">Import Initial Data (CSV):</label>
                            <label for="csvFile" class="custom-file-dropzone-branch d-block text-center p-3 rounded mb-0" style="border: 2px dashed #1cc88a !important; background: #f8f9fc; cursor: pointer; transition: all 0.2s;">
                                <input type="file" name="csvFile" id="csvFile" class="d-none" accept=".csv" required onchange="if(this.files[0]){ $('#branchFileName').html('<span class=\'text-success font-weight-bold\'><i class=\'fas fa-check-circle mr-1\'></i> ' + $('<div>').text(this.files[0].name).html() + '</span>'); } else { $('#branchFileName').text('Click to browse CSV file'); }">
                                <i class="fas fa-file-csv text-success fa-2x mb-2" id="branchFileIcon"></i>
                                <div class="font-weight-bold text-gray-800 mb-1" id="branchFileName">Click to browse CSV file</div>
                                <small class="text-muted d-block">Columns: tenantname, tenantcode, spacecode, daily, rentbal, runningbal</small>
                            </label>
                        </div>
                        <div class="alert alert-info">
                            <h6 class="alert-heading"><i class="fas fa-info-circle"></i> Important Integration Steps:</h6>
                            <hr>
                            <p class="mb-2"><strong>After creating the branch, you need to:</strong></p>
                            <ol class="ps-3">
                               
                                <li class="mb-2">Update collection display files:
                                    <ul class="ps-3 mt-1">
                                        <li>Modify collection.php</li>
                                        <li>Modify collectionacc.php</li>
                                        <li>Add branch to branch filters</li>
                                    </ul>
                                </li>
                                <li class="mb-2">Update transaction processing:
                                    <ul class="ps-3 mt-1">
                                        <li>Update fetch_tenants.php</li>
                                        <li>Update fetch_spacecodes.php</li>
                                        <li>Modify transaction handling in collection forms</li>
                                    </ul>
                                </li>
                                <li class="mb-2">Update user transaction files:
                                    <ul class="ps-3 mt-1">
                                        <li>Modify user.php to include new branch in table selection:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // In the table selection logic (around line 20-35)<br>
                                                } elseif ($branch === 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$tableName = 'collected{branchname}';<br>
                                                &nbsp;&nbsp;$latestTransactionQuery = $conn->query("SELECT MAX(transaction_number) AS max_transaction FROM collected{branchname}");<br>
                                                }
                                            </code>
                                        </li>
                                        <li>Update get_tenant_details.php:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // Add new branch condition<br>
                                                } elseif ($branch === 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$query = "SELECT * FROM {branchname} WHERE spacecode = ?";<br>
                                                }
                                            </code>
                                        </li>
                                        <li>Update print.php for receipts:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // Add new branch table selection<br>
                                                } elseif ($branch === 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$table = "collected{branchname}";<br>
                                                &nbsp;&nbsp;$tenant_table = "{branchname}";<br>
                                                }
                                            </code>
                                        </li>
                                        <li>Update summary.php for reports:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // Add new branch to summary queries<br>
                                                UNION ALL<br>
                                                SELECT * FROM collected{branchname}<br>
                                                WHERE DATE(collected_date) = CURDATE()
                                            </code>
                                        </li>
                                    </ul>
                                </li>
                                <li class="mb-2">Update printing and reporting:
                                    <ul class="ps-3 mt-1">
                                        <li>Modify reprint.php:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // Add new branch condition<br>
                                                } elseif ($branch === 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$table = "collected{branchname}";<br>
                                                }
                                            </code>
                                        </li>
                                        <li>Update printsummary.php:
                                            <code class="d-block bg-light p-2 mt-1">
                                                // Add new branch to summary printing<br>
                                                } elseif ($selectedBranch === 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$table = "collected{branchname}";<br>
                                                &nbsp;&nbsp;$query .= " UNION ALL SELECT * FROM $table";<br>
                                                }
                                            </code>
                                        </li>
                                    </ul>
                                </li>
                                <li class="mb-2">Update collection display:
                                    <ul class="ps-3 mt-1">
                                        <li>Add branch to collection.php table selection:
                                            <code class="d-block bg-light p-2 mt-1">
                                                } elseif ($selectedBranch == 'New Branch Name') {<br>
                                                &nbsp;&nbsp;$table = 'collected{branchname}';<br>
                                                }
                                            </code>
                                        </li>
                                        <li>Update branch filters in collection forms</li>
                                        <li>Update collection reports and summaries</li>
                                    </ul>
                                </li>
                            </ol>
                            <div class="alert alert-warning mt-3">
                                <h6 class="alert-heading"><i class="fas fa-exclamation-triangle"></i> Important Files to Update:</h6>
                                <hr>
                                <p class="mb-2">The following files need to be modified for the new branch:</p>
                                <ul class="mb-0">
                                    <li>user.php - Main transaction interface and processing</li>
                                    <li>get_tenant_details.php - Tenant information lookup</li>
                                    <li>print.php - Receipt printing</li>
                                    <li>summary.php - Daily summary reports</li>
                                    <li>reprint.php - Receipt reprinting</li>
                                    <li>printsummary.php - Summary printing</li>
                                    <li>collection.php - Collection display and reporting</li>
                                    <li>modalsuccess.php - Transaction success handling</li>
                                </ul>
                                <p class="mt-2 mb-0">Each file needs to be updated to handle the new branch's table structure and naming convention.</p>
                            </div>
                            <div class="alert alert-info mt-3">
                                <h6 class="alert-heading"><i class="fas fa-info-circle"></i> Testing Steps:</h6>
                                <hr>
                                <ol class="mb-0">
                                    <li>Test tenant lookup with the new branch</li>
                                    <li>Create a test transaction</li>
                                    <li>Verify balance updates</li>
                                    <li>Test receipt printing:
                                        <ul>
                                            <li>Print new transaction receipt</li>
                                            <li>Test receipt reprinting</li>
                                            <li>Verify all receipt details</li>
                                        </ul>
                                    </li>
                                    <li>Test summary reports:
                                        <ul>
                                            <li>Check daily summary</li>
                                            <li>Verify branch totals</li>
                                            <li>Test summary printing</li>
                                        </ul>
                                    </li>
                                    <li>Check collection reports</li>
                                    <li>Verify transaction success modal</li>
                                </ol>
                            </div>
                            <p class="mb-0 mt-3"><strong>Note:</strong> These changes require direct database access and code modifications. Please coordinate with your system administrator.</p>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-success">Create Branch</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <?php include 'includes/tenant_bulk_modal.php'; ?>
                </div> <!-- Closes #content -->

            <!-- Footer -->
            <footer class="sticky-footer bg-white mt-4 shadow-sm border-top">
                <div class="container my-auto">
                    <div class="copyright text-center my-auto text-gray-500 font-weight-500">
                        <span>Copyright &copy; IT Department <?php echo date('Y'); ?></span>
                    </div>
                </div>
            </footer>
        </div> <!-- Closes #content-wrapper -->
    </div> <!-- Closes #wrapper -->

    

    <!-- MODALS (Logout, Profile, Settings) -->
    <div class="modal fade" id="logoutModal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
        aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLabel">Ready to Leave?</h5>
                    <button class="close" type="button" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">×</span>
                    </button>
                </div>
                <div class="modal-body">Select "Logout" below if you are ready to end your current session.</div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" type="button" data-dismiss="modal">Cancel</button>
                    <a class="btn btn-primary" href="../logout.php">Logout</a> </div>
            </div>
        </div>
    </div>

    <!-- Profile Modal -->
    <div class="modal fade" id="profileModal" tabindex="-1" role="dialog" aria-labelledby="profileModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="profileModalLabel">Edit Profile</h5>
                    <button class="close" type="button" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">×</span>
                    </button>
                </div>
                <form action="update_profile.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="returnUrl" value="<?php echo htmlspecialchars(basename($_SERVER['PHP_SELF'])); ?>">
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-4 text-center">
                                <div class="mb-4">
                                    <img id="profilePreview" class="img-profile rounded-circle" 
                                        src="<?php echo isset($_SESSION['profile_photo']) && !empty($_SESSION['profile_photo']) ? 
                                            htmlspecialchars($_SESSION['profile_photo']) : 
                                            'img/undraw_profile.svg'; ?>" 
                                        style="width: 200px; height: 200px; object-fit: cover;">
                                    <div class="mt-3">
                                        <label class="btn btn-primary btn-sm">
                                            <i class="fas fa-upload"></i> Upload Photo
                                            <input type="file" name="profile_photo" id="profilePhotoInput" 
                                                accept="image/*" style="display: none;" onchange="previewImage(this)">
                                        </label>
                                    </div>
                                </div>
                                <div class="text-muted small">
                                    <p>Recommended: Square image<br>Max size: 5MB</p>
                                </div>
                            </div>
                            <div class="col-md-8">
                                <ul class="nav nav-tabs" id="profileTabs" role="tablist">
                                    <li class="nav-item">
                                        <a class="nav-link active" id="basic-tab" data-toggle="tab" href="#basic" role="tab">
                                            <i class="fas fa-user"></i> Basic Info
                                        </a>
                                    </li>
                                    <li class="nav-item">
                                        <a class="nav-link" id="security-tab" data-toggle="tab" href="#security" role="tab">
                                            <i class="fas fa-lock"></i> Security
                                        </a>
                                    </li>
                                </ul>
                                <div class="tab-content mt-3" id="profileTabContent">
                                    <div class="tab-pane fade show active" id="basic" role="tabpanel">
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>First Name</label>
                                                    <input type="text" class="form-control" name="fname" 
                                                        value="<?php echo isset($_SESSION['fname']) ? htmlspecialchars($_SESSION['fname']) : ''; ?>" required>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Last Name</label>
                                                    <input type="text" class="form-control" name="lname" 
                                                        value="<?php echo isset($_SESSION['lname']) ? htmlspecialchars($_SESSION['lname']) : ''; ?>" required>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group">
                                            <label>Username</label>
                                            <input type="text" class="form-control" name="username" 
                                                value="<?php echo isset($_SESSION['username']) ? htmlspecialchars($_SESSION['username']) : ''; ?>" required>
                                        </div>
                                        <div class="form-group">
                                            <label>Email</label>
                                            <input type="email" class="form-control" name="email" 
                                                value="<?php echo isset($_SESSION['email']) ? htmlspecialchars($_SESSION['email']) : ''; ?>" required>
                                        </div>
                                        <div class="form-group">
                                            <label>Branch</label>
                                            <input type="text" class="form-control" name="branch" 
                                                value="<?php echo isset($_SESSION['branch']) ? htmlspecialchars($_SESSION['branch']) : ''; ?>" required>
                                        </div>
                                    </div>
                                    <div class="tab-pane fade" id="security" role="tabpanel">
                                        <div class="form-group">
                                            <label>Current Password</label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" name="current_password">
                                                <div class="input-group-append">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword(this)">
                                                        <i class="fas fa-eye-slash"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group">
                                            <label>New Password</label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" name="new_password">
                                                <div class="input-group-append">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword(this)">
                                                        <i class="fas fa-eye-slash"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <small class="form-text text-muted">
                                                Password must be at least 8 characters long and contain uppercase, lowercase, and numbers
                                            </small>
                                        </div>
                                        <div class="form-group">
                                            <label>Confirm New Password</label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" name="confirm_password">
                                                <div class="input-group-append">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword(this)">
                                                        <i class="fas fa-eye-slash"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button class="btn btn-secondary" type="button" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Settings Modal -->
    <div class="modal fade" id="settingsModal" tabindex="-1" role="dialog" aria-labelledby="settingsModalLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="settingsModalLabel">Settings</h5>
                    <button class="close" type="button" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">×</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="settings-sections">
                        <!-- Appearance Section -->
                        <h6 class="settings-section-title mb-3">
                            <i class="fas fa-paint-brush mr-2"></i> Appearance
                        </h6>
                        <div class="card mb-4">
                            <div class="card-body">
                                <!-- Dark Mode Toggle -->
                                <div class="form-group mb-3">
                                    <div class="custom-control custom-switch">
                                        <input type="checkbox" class="custom-control-input" id="darkModeToggle">
                                        <label class="custom-control-label" for="darkModeToggle">Dark Mode</label>
                                    </div>
                                    <small class="form-text text-muted">Switch between light and dark theme</small>
                                </div>
                                
                                <!-- Font Size Setting -->
                                <div class="form-group mb-3">
                                    <label for="fontSize">Font Size</label>
                                    <select class="form-control" id="fontSize">
                                        <option value="small">Small</option>
                                        <option value="medium" selected>Medium</option>
                                        <option value="large">Large</option>
                                    </select>
                                    <small class="form-text text-muted">Change the text size across the application</small>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Notification Settings -->
                        <h6 class="settings-section-title mb-3">
                            <i class="fas fa-bell mr-2"></i> Notifications
                        </h6>
                        <div class="card">
                            <div class="card-body">
                                <div class="form-group">
                                    <div class="custom-control custom-switch">
                                        <input type="checkbox" class="custom-control-input" id="enableNotifications" checked>
                                        <label class="custom-control-label" for="enableNotifications">Enable Notifications</label>
                                    </div>
                                    <small class="form-text text-muted">Receive alerts about new transactions</small>
                                </div>
                                
                                <div class="form-group mb-0">
                                    <div class="custom-control custom-switch">
                                        <input type="checkbox" class="custom-control-input" id="notificationSound" checked>
                                        <label class="custom-control-label" for="notificationSound">Notification Sound</label>
                                    </div>
                                    <small class="form-text text-muted">Play sound for new notifications</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" id="saveSettings">Save Settings</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Add this before the closing body tag -->
    <script>
    // Add window load event handler to control page loader
    window.addEventListener('load', function() {
        // Hide the page loader when everything is fully loaded
        setTimeout(function() {
            $('.page-loader, #loader-overlay').fadeOut();
        }, 500);
    });
    
    function previewImage(input) {
        if (input.files && input.files[0]) {
            // Check file size
            if (input.files[0].size > 5 * 1024 * 1024) {
                alert('File size must be less than 5MB');
                input.value = '';
                return;
            }

            // Check file type
            const validTypes = ['image/jpeg', 'image/png', 'image/gif'];
            if (!validTypes.includes(input.files[0].type)) {
                alert('Only JPG, PNG & GIF files are allowed');
                input.value = '';
                return;
            }

            var reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('profilePreview').src = e.target.result;
            }
            reader.readAsDataURL(input.files[0]);
        }
    }

    function togglePassword(button) {
        const input = button.closest('.input-group').querySelector('input');
        const icon = button.querySelector('i');
        
        if (input.type === 'password') {
            input.type = 'text';
            icon.classList.remove('fa-eye-slash');
            icon.classList.add('fa-eye');
        } else {
            input.type = 'password';
            icon.classList.remove('fa-eye');
            icon.classList.add('fa-eye-slash');
        }
    }
    </script>
    <!-- END MODALS -->

<!-- Scroll to Top Button-->
    <a class="scroll-to-top rounded" href="#page-top">
        <i class="fas fa-angle-up"></i>
    </a>
<?php include 'includes/tenant_bulk_script.php'; ?>
<?php include 'notification_script.php'; ?>
<script src="js/modern-ui.js?v=<?= time() ?>"></script>
<script>
    // Drag-and-drop highlight support for dropzones
    document.querySelectorAll('.custom-file-dropzone, .custom-file-dropzone-branch').forEach(function(zone) {
        zone.addEventListener('dragover', function(e) {
            e.preventDefault();
            zone.style.transform = 'scale(1.015)';
            zone.style.boxShadow = '0 0 0 4px rgba(99, 102, 241, 0.16)';
        });
        zone.addEventListener('dragleave', function() {
            zone.style.transform = '';
            zone.style.boxShadow = '';
        });
        zone.addEventListener('drop', function(e) {
            e.preventDefault();
            zone.style.transform = '';
            zone.style.boxShadow = '';
            const input = zone.querySelector('input[type="file"]');
            if (input && e.dataTransfer && e.dataTransfer.files.length) {
                input.files = e.dataTransfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    });
</script>
</body>
</html>
<?php
ob_end_flush(); // Flush the output buffer
?>

