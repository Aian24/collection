<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once '../config.php';
require_once 'includes/tenant_helpers.php';
require_once '../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["username"])) {
    http_response_code(401);
    die('Unauthorized');
}

$branch = trim($_GET['branch'] ?? '');
$updateType = strtolower(trim($_GET['type'] ?? 'rent'));
if (!in_array($updateType, ['rent', 'electricity', 'water'], true)) {
    $updateType = 'rent';
}
$format = strtolower(trim($_GET['format'] ?? 'xlsx'));
if (!in_array($format, ['xlsx', 'csv'], true)) {
    $format = 'xlsx';
}

$allowedTables = getAllowedTenantTables($conn);
if (empty($branch) || !in_array($branch, $allowedTables, true)) {
    http_response_code(400);
    die('Invalid branch selected.');
}

$tableName = $conn->real_escape_string($branch);
$where = hasTenantIsActiveColumn($conn, $tableName) ? 'WHERE is_active = 1' : '';
$res = $conn->query("SELECT tenantname, tenantcode, spacecode, daily, rentbal, runningbal, elecbal, elecarrear, waterbal, waterarrear, started_date FROM `$tableName` $where ORDER BY spacecode ASC");

$rows = [];
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
}
$conn->close();

$dateTag = date('Y-m-d');
$fileBase = strtolower($tableName) . '_' . $updateType . '_template_' . $dateTag;

if ($updateType === 'electricity') {
    $headers = ['scode', 'sname', 'arrears', 'balance', 'total outstanding balance'];
    $guideNotes = [
        ['Column', 'Field', 'Description / Rule'],
        ['Col A', 'scode', 'Primary matching key (Space Code). Must match existing tenant stall.'],
        ['Col B', 'sname', 'Tenant / Store name (for reference only).'],
        ['Col C', 'arrears', 'Electricity Arrear (elecarrear). Excel format: positive = owed debt, negative / () = overpayment.'],
        ['Col D', 'balance', 'Current Electricity Balance (elecbal).'],
        ['Col E', 'total outstanding balance', 'Reference total (arrears + balance).'],
    ];
} elseif ($updateType === 'water') {
    $headers = ['scode', 'sname', 'arrears', 'balance', 'total outstanding balance'];
    $guideNotes = [
        ['Column', 'Field', 'Description / Rule'],
        ['Col A', 'scode', 'Primary matching key (Space Code). Must match existing tenant stall.'],
        ['Col B', 'sname', 'Tenant / Store name (for reference only).'],
        ['Col C', 'arrears', 'Water Arrear (waterarrear). Excel format: positive = owed debt, negative / () = overpayment.'],
        ['Col D', 'balance', 'Current Water Balance (waterbal).'],
        ['Col E', 'total outstanding balance', 'Reference total (arrears + balance).'],
    ];
} else {
    $headers = ['Tenant Name', 'Tenant Code', 'Space Code', 'Daily Rent', 'Rent Balance', 'Rent Arrear', 'Started Date'];
    $guideNotes = [
        ['Column', 'Field', 'Description / Rule'],
        ['Col A', 'Tenant Name', 'Updates tenantname when non-empty and changed for the matched Space Code.'],
        ['Col B', 'Tenant Code', 'Optional identifier; blank preserves existing tenantcode.'],
        ['Col C', 'Space Code', 'Primary matching key. Matches existing stall or inserts if new.'],
        ['Col D', 'Daily Rent', 'Daily rental rate (numeric).'],
        ['Col E', 'Rent Balance', 'Current Rent Balance (rentbal). Excel format: positive = owed debt, negative / () = overpayment.'],
        ['Col F', 'Rent Arrear', 'Rent Arrear (runningbal). Excel format: positive = owed debt, negative / () = overpayment.'],
        ['Col G', 'Started Date', 'Format YYYY-MM-DD (blank preserves existing started_date).'],
    ];
}

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileBase . '.csv"');
    $fp = fopen('php://output', 'w');
    fputcsv($fp, $headers);
    foreach ($rows as $r) {
        if ($updateType === 'electricity') {
            $arr = (float)($r['elecarrear'] ?? 0);
            $bal = (float)($r['elecbal'] ?? 0);
            fputcsv($fp, [$r['spacecode'] ?? '', $r['tenantname'] ?? '', number_format($arr, 2, '.', ''), number_format($bal, 2, '.', ''), number_format($arr + $bal, 2, '.', '')]);
        } elseif ($updateType === 'water') {
            $arr = (float)($r['waterarrear'] ?? 0);
            $bal = (float)($r['waterbal'] ?? 0);
            fputcsv($fp, [$r['spacecode'] ?? '', $r['tenantname'] ?? '', number_format($arr, 2, '.', ''), number_format($bal, 2, '.', ''), number_format($arr + $bal, 2, '.', '')]);
        } else {
            fputcsv($fp, [
                $r['tenantname'] ?? '',
                $r['tenantcode'] ?? '',
                $r['spacecode'] ?? '',
                number_format((float)($r['daily'] ?? 0), 2, '.', ''),
                number_format((float)($r['rentbal'] ?? 0), 2, '.', ''),
                number_format((float)($r['runningbal'] ?? 0), 2, '.', ''),
                $r['started_date'] ?? '',
            ]);
        }
    }
    fclose($fp);
    exit();
}

$spreadsheet = new Spreadsheet();
$ws = $spreadsheet->getActiveSheet();
$ws->setTitle('Upload_Data');

$lastColLetter = Coordinate::stringFromColumnIndex(count($headers));
foreach ($headers as $idx => $h) {
    $col = Coordinate::stringFromColumnIndex($idx + 1);
    $ws->setCellValue($col . '1', $h);
}
$ws->getStyle("A1:{$lastColLetter}1")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
]);
$ws->getRowDimension(1)->setRowHeight(24);

$rowNum = 2;
foreach ($rows as $r) {
    if ($updateType === 'electricity' || $updateType === 'water') {
        $arr = (float)($updateType === 'electricity' ? ($r['elecarrear'] ?? 0) : ($r['waterarrear'] ?? 0));
        $bal = (float)($updateType === 'electricity' ? ($r['elecbal'] ?? 0) : ($r['waterbal'] ?? 0));
        $ws->setCellValueExplicit("A$rowNum", (string)($r['spacecode'] ?? ''), DataType::TYPE_STRING);
        $ws->setCellValueExplicit("B$rowNum", (string)($r['tenantname'] ?? ''), DataType::TYPE_STRING);
        $ws->setCellValue("C$rowNum", round($arr, 2));
        $ws->setCellValue("D$rowNum", round($bal, 2));
        $ws->setCellValue("E$rowNum", round($arr + $bal, 2));
        $ws->getStyle("C$rowNum:E$rowNum")->getNumberFormat()->setFormatCode('#,##0.00');
    } else {
        $ws->setCellValueExplicit("A$rowNum", (string)($r['tenantname'] ?? ''), DataType::TYPE_STRING);
        $ws->setCellValueExplicit("B$rowNum", (string)($r['tenantcode'] ?? ''), DataType::TYPE_STRING);
        $ws->setCellValueExplicit("C$rowNum", (string)($r['spacecode'] ?? ''), DataType::TYPE_STRING);
        $ws->setCellValue("D$rowNum", round((float)($r['daily'] ?? 0), 2));
        $ws->setCellValue("E$rowNum", round((float)($r['rentbal'] ?? 0), 2));
        $ws->setCellValue("F$rowNum", round((float)($r['runningbal'] ?? 0), 2));
        $ws->setCellValueExplicit("G$rowNum", (string)($r['started_date'] ?? ''), DataType::TYPE_STRING);
        $ws->getStyle("D$rowNum:F$rowNum")->getNumberFormat()->setFormatCode('#,##0.00');
    }
    $rowNum++;
}

$maxDataRow = max(2, $rowNum - 1);
$ws->getStyle("A1:{$lastColLetter}{$maxDataRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
$widths = ($updateType === 'rent')
    ? ['A' => 30, 'B' => 15, 'C' => 24, 'D' => 14, 'E' => 15, 'F' => 15, 'G' => 15]
    : ['A' => 24, 'B' => 30, 'C' => 16, 'D' => 16, 'E' => 22];
foreach ($widths as $col => $w) {
    $ws->getColumnDimension($col)->setWidth($w);
}
$ws->freezePane('A2');

$guide = $spreadsheet->createSheet();
$guide->setTitle('Guide');
foreach ($guideNotes as $gIdx => $gRow) {
    $rIdx = $gIdx + 1;
    foreach ($gRow as $cIdx => $val) {
        $col = Coordinate::stringFromColumnIndex($cIdx + 1);
        $guide->setCellValue($col . $rIdx, $val);
    }
}
$guide->getStyle('A1:C1')->getFont()->setBold(true);
$guide->getColumnDimension('A')->setWidth(14);
$guide->getColumnDimension('B')->setWidth(24);
$guide->getColumnDimension('C')->setWidth(72);

$spreadsheet->setActiveSheetIndex(0);

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $fileBase . '.xlsx"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit();

