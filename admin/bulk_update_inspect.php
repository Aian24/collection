<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once '../config.php';
require_once '../vendor/autoload.php';
use PhpOffice\PhpSpreadsheet\IOFactory;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION["username"])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['bulkUpdateCsvFile']) || $_FILES['bulkUpdateCsvFile']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'message' => 'Please select a valid CSV, XLS, or XLSX file']);
    exit();
}

$file = $_FILES['bulkUpdateCsvFile'];
$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['csv', 'xls', 'xlsx'], true)) {
    echo json_encode(['success' => false, 'message' => 'Unsupported file extension']);
    exit();
}

if ($ext === 'csv') {
    echo json_encode([
        'success' => true,
        'sheetNames' => ['CSV Data'],
        'defaultSheetIndex' => 0,
    ]);
    exit();
}

try {
    $reader = IOFactory::createReaderForFile($file['tmp_name']);
    $reader->setReadDataOnly(true);
    if (method_exists($reader, 'listWorksheetNames')) {
        $sheetNames = $reader->listWorksheetNames($file['tmp_name']);
    } else {
        $spreadsheet = $reader->load($file['tmp_name']);
        $sheetNames = $spreadsheet->getSheetNames();
    }

    if (empty($sheetNames)) {
        $sheetNames = ['Sheet1'];
    }

    // Prefer named "Upload_Data" if present (our pre-filled template); otherwise pick last tab (latest date in client workbooks)
    $defaultIdx = count($sheetNames) - 1;
    foreach ($sheetNames as $idx => $name) {
        if (strcasecmp(trim($name), 'Upload_Data') === 0) {
            $defaultIdx = $idx;
            break;
        }
    }

    echo json_encode([
        'success' => true,
        'sheetNames' => array_values($sheetNames),
        'defaultSheetIndex' => $defaultIdx,
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Unable to inspect workbook: ' . $e->getMessage()]);
}

