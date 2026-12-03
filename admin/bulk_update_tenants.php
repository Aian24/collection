<?php
// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

ob_start();
include '../config.php';
require_once 'includes/tenant_helpers.php';
if (file_exists('tenant_history_logger.php')) {
    require_once 'tenant_history_logger.php';
}

// Include PhpSpreadsheet for Excel file support
require_once '../vendor/autoload.php';
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function sendBulkJsonResponse(array $payload): void {
    if (ob_get_length()) {
        ob_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
    echo json_encode($payload);
    exit();
}

if (!isset($_SESSION["username"])) {
    sendBulkJsonResponse(['success' => false, 'message' => 'Unauthorized access']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendBulkJsonResponse(['success' => false, 'message' => 'Invalid request method']);
}

if (!isset($_FILES['bulkUpdateCsvFile']) || $_FILES['bulkUpdateCsvFile']['error'] !== UPLOAD_ERR_OK) {
    sendBulkJsonResponse(['success' => false, 'message' => 'No file uploaded or upload error']);
}

if (empty($_POST['bulkUpdateBranch'])) {
    sendBulkJsonResponse(['success' => false, 'message' => 'Branch not selected']);
}

$branch = trim($_POST['bulkUpdateBranch']);
$requestedUpdateType = strtolower(trim($_POST['updateType'] ?? 'auto'));
if (!in_array($requestedUpdateType, ['auto', 'rent', 'electricity', 'water'], true)) {
    $requestedUpdateType = 'auto';
}

$dryRun = !empty($_POST['dry_run']) && ($_POST['dry_run'] === '1' || $_POST['dry_run'] === 'true');
$requestedSignMode = strtolower(trim($_POST['signMode'] ?? 'auto'));
if (!in_array($requestedSignMode, ['auto', 'accounting', 'ledger', 'invert'], true)) {
    $requestedSignMode = 'auto';
}
$sheetIndex = isset($_POST['sheetIndex']) && $_POST['sheetIndex'] !== '' ? max(0, (int)$_POST['sheetIndex']) : null;
$archiveMissing = !empty($_POST['archive_missing']) && ($_POST['archive_missing'] === '1' || $_POST['archive_missing'] === 'true');

$allowedTables = getAllowedTenantTables($conn);
if (!in_array($branch, $allowedTables, true)) {
    sendBulkJsonResponse(['success' => false, 'message' => 'Invalid branch selected']);
}

$file = $_FILES['bulkUpdateCsvFile'];
$fileName = $file['name'];
$fileSize = $file['size'];
$fileTmpName = $file['tmp_name'];
$fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

if (!in_array($fileExtension, ['csv', 'xls', 'xlsx'], true)) {
    sendBulkJsonResponse(['success' => false, 'message' => 'Only CSV, XLS, and XLSX files are allowed']);
}
if ($fileSize > 50 * 1024 * 1024) {
    sendBulkJsonResponse(['success' => false, 'message' => 'File size exceeds 50MB limit']);
}

function readBulkFileData(string $fileTmpName, string $fileExtension, ?int $sheetIndex = null): array {
    $data = [];
    $selectedSheetTitle = 'CSV Data';

    if ($fileExtension === 'csv') {
        $handle = fopen($fileTmpName, 'r');
        if ($handle === false) {
            throw new Exception('Unable to read CSV file');
        }
        while (($line = fgetcsv($handle)) !== false) {
            $data[] = $line;
        }
        fclose($handle);
        return ['rows' => $data, 'sheetTitle' => $selectedSheetTitle];
    }

    try {
        $reader = IOFactory::createReaderForFile($fileTmpName);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $spreadsheet = $reader->load($fileTmpName);

        $sheetCount = $spreadsheet->getSheetCount();
        if ($sheetIndex !== null && $sheetIndex >= 0 && $sheetIndex < $sheetCount) {
            $worksheet = $spreadsheet->getSheet($sheetIndex);
        } else {
            $worksheet = $spreadsheet->getActiveSheet();
        }
        $selectedSheetTitle = $worksheet->getTitle();

        $highestRow = $worksheet->getHighestRow();
        $highestColumn = $worksheet->getHighestColumn();
        $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);

        for ($row = 1; $row <= $highestRow; $row++) {
            $rowData = [];
            for ($col = 1; $col <= $highestColumnIndex; $col++) {
                $columnLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
                $cell = $worksheet->getCell($columnLetter . $row);
                $cellValue = $cell->getFormattedValue();

                if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC) {
                    $calculatedValue = $cell->getCalculatedValue();
                    if (is_numeric($calculatedValue) &&
                        (strpos((string)$cellValue, 'E') !== false ||
                         strpos((string)$cellValue, 'e') !== false ||
                         preg_match('/\d+\-\d+$/', (string)$cellValue) ||
                         !is_numeric($cellValue))) {
                        $cellValue = number_format((float)$calculatedValue, 2, '.', '');
                    }
                }
                $rowData[] = $cellValue === null ? '' : (string)$cellValue;
            }
            $data[] = $rowData;
        }
    } catch (ReaderException $e) {
        throw new Exception('Error reading Excel file: ' . $e->getMessage());
    }

    return ['rows' => $data, 'sheetTitle' => $selectedSheetTitle];
}

try {
    $loaded = readBulkFileData($fileTmpName, $fileExtension, $sheetIndex);
    $fileData = $loaded['rows'];
    $activeSheetTitle = $loaded['sheetTitle'];
} catch (Exception $e) {
    error_log("Error reading file $fileName ($fileExtension): " . $e->getMessage());
    sendBulkJsonResponse(['success' => false, 'message' => 'Error reading file: ' . $e->getMessage()]);
}

// Function to clean currency amounts with support for accounting (101.57), negative numbers, and dashes
$cleanAmount = function($val): string {
    if ($val === null || $val === '') return '0.00';
    $s = trim((string)$val);
    if ($s === '-' || $s === '--' || $s === '') return '0.00';
    $isNeg = false;
    if (preg_match('/^\s*[^\d(-]*\(([^)]+)\)[^\d)]*\s*$/', $s, $m)) {
        $isNeg = true;
        $s = $m[1];
    } elseif (preg_match('/^[^\d-]*-\s*(.+)$/', $s, $m)) {
        $isNeg = true;
        $s = $m[1];
    }
    $s = preg_replace('/[^\d.]/', '', $s);
    if (!is_numeric($s) || $s === '') return '0.00';
    $num = (float)$s;
    if ($isNeg) $num = -$num;
    if (abs($num) < 0.005) $num = 0.0;
    return number_format($num, 2, '.', '');
};

// Auto-detect updateType and signMode when requested
function detectBulkFileMeta(array $fileData, string $fileName, string $sheetTitle): array {
    $ctxText = strtolower($fileName . ' ' . $sheetTitle);
    $headerText = '';
    $balCols = [];
    $foundHeader = false;
    $parenCount = 0;
    $posCount = 0;
    $negCount = 0;
    $posSum = 0.0;
    $negSum = 0.0;

    foreach ($fileData as $line) {
        if (empty(array_filter($line, fn($v) => trim((string)$v) !== ''))) continue;

        if (!$foundHeader) {
            $matchedCols = 0;
            $tmpSimpleList = [];
            $candBalCols = [];
            foreach ($line as $idx => $val) {
                $s = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)$val)));
                if ($s === '') continue;
                $tmpSimpleList[] = $s;
                if (strpos($s, 'scode') !== false || strpos($s, 'space') !== false || strpos($s, 'stall') !== false) $matchedCols++;
                elseif (strpos($s, 'tenant') !== false || strpos($s, 'sname') !== false || strpos($s, 'name') !== false) $matchedCols++;
                elseif (strpos($s, 'daily') !== false) $matchedCols++;
                elseif (strpos($s, 'arrear') !== false || strpos($s, 'balance') !== false || strpos($s, 'bal') !== false || strpos($s, 'runningbal') !== false) {
                    $matchedCols++;
                    $candBalCols[] = $idx;
                }
            }
            if ($matchedCols >= 2) {
                $foundHeader = true;
                $headerText = implode(' ', $tmpSimpleList);
                $balCols = $candBalCols;
                continue;
            }
            if ($matchedCols === 1) continue;
        }

        // Sample numeric balances from data rows (skip category/total rows where space col might be empty)
        $colsToCheck = !empty($balCols) ? $balCols : [2, 3, 4, 5];
        foreach ($colsToCheck as $cIdx) {
            if (!isset($line[$cIdx])) continue;
            $raw = trim((string)$line[$cIdx]);
            if ($raw === '' || $raw === '-' || $raw === '--') continue;
            $isNeg = false;
            if (preg_match('/^\s*[^\d(-]*\(([^)]+)\)[^\d)]*\s*$/', $raw, $m)) {
                $parenCount++;
                $isNeg = true;
                $clean = preg_replace('/[^\d.]/', '', $m[1]);
            } else {
                if (preg_match('/^[^\d-]*-\s*/', $raw)) $isNeg = true;
                $clean = preg_replace('/[^\d.]/', '', $raw);
            }
            if ($clean === '' || !is_numeric($clean)) continue;
            $num = (float)$clean;
            if ($num < 0.01) continue;
            if ($isNeg) {
                $negCount++;
                $negSum += $num;
            } else {
                $posCount++;
                $posSum += $num;
            }
        }
    }

    // 1. Detect update type
    $type = 'rent';
    $allMeta = $headerText . ' ' . $ctxText;
    if (preg_match('/(elec|kwh|kilowatt|kuryente)/i', $allMeta)) {
        $type = 'electricity';
    } elseif (preg_match('/(water|cubic|tubig)/i', $allMeta)) {
        $type = 'water';
    } elseif (preg_match('/(daily|rent|rentbal|runningbal|started)/i', $allMeta)) {
        $type = 'rent';
    }

    // 2. Balance sign mode: System DB follows Excel convention (+ = Owed Debt, - / () = Overpayment, 0 = Settled),
    // so both client Excel files and exported templates keep their signs directly unless 'invert' is chosen.
    $sign = 'accounting';

    return ['type' => $type, 'sign' => $sign];
}

$detectedMeta = detectBulkFileMeta($fileData, $fileName, $activeSheetTitle);
$wasAutoType = ($requestedUpdateType === 'auto');
$wasAutoSign = ($requestedSignMode === 'auto');
$updateType = $wasAutoType ? $detectedMeta['type'] : $requestedUpdateType;
$signMode   = $wasAutoSign ? $detectedMeta['sign'] : $requestedSignMode;

// Keep Excel signs directly (+ = debt, (adv)/- = overpayment); only invert when legacy 'invert'/'ledger' mode is explicitly chosen
$convertBalanceSign = function(string $amtStr) use ($signMode): string {
    $num = (float)$amtStr;
    if ($signMode === 'invert' || $signMode === 'ledger') {
        $num = -$num;
    }
    if (abs($num) < 0.005) $num = 0.0;
    return number_format($num, 2, '.', '');
};

$tableName = $conn->real_escape_string($branch);
$hasIsActiveCol = hasTenantIsActiveColumn($conn, $tableName);
if (!$dryRun && $archiveMissing && $updateType === 'rent') {
    $hasIsActiveCol = ensureTenantIsActiveColumn($conn, $tableName);
}

$idIsAutoIncrement = false;
$nextManualId = 1;
if ($colRes = $conn->query("SHOW COLUMNS FROM `$tableName` LIKE 'id'")) {
    if ($colRow = $colRes->fetch_assoc()) {
        if (stripos((string)($colRow['Extra'] ?? ''), 'auto_increment') !== false) {
            $idIsAutoIncrement = true;
        }
    }
    $colRes->free();
}
if (!$idIsAutoIncrement) {
    if ($maxRes = $conn->query("SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM `$tableName`")) {
        if ($maxRow = $maxRes->fetch_assoc()) {
            $nextManualId = max(1, (int)$maxRow['next_id']);
        }
        $maxRes->free();
    }
}

$lineNumber = 0;
$updated = 0;
$inserted = 0;
$skipped = 0;
$noChangeCount = 0;
$archivedCount = 0;
$categorySkippedCount = 0;
$errors = [];

$previewUpdates = [];
$previewInserts = [];
$previewMissing = [];

$headerChecked = false;
$headerColMap = [
    'spacecode' => null,
    'name' => null,
    'tenantcode' => null,
    'daily' => null,
    'arrear' => null,
    'balance' => null,
    'total' => null,
    'started_date' => null
];
$processedTenants = [];

$userEmail = $_SESSION['email'] ?? $_SESSION['username'] ?? 'admin';
$userName = trim(($_SESSION['fname'] ?? '') . ' ' . ($_SESSION['lname'] ?? '')) ?: ($_SESSION['username'] ?? 'Admin');

foreach ($fileData as $line) {
    $lineNumber++;

    if (empty(array_filter($line, function($field) { return trim((string)$field) !== ''; }))) {
        continue;
    }

    // Detect header row (require at least 2 recognized column headers so banner rows like ["", "SPACE CODE"] don't prematurely stop detection)
    if (!$headerChecked) {
        $matchedCols = 0;
        $tempMap = [
            'spacecode' => null,
            'name' => null,
            'tenantcode' => null,
            'daily' => null,
            'arrear' => null,
            'balance' => null,
            'total' => null,
            'started_date' => null
        ];

        foreach ($line as $colIdx => $colVal) {
            $cleanedHeader = strtolower(trim((string)$colVal));
            $simpleHeader = preg_replace('/[^a-z0-9]/', '', $cleanedHeader);
            if ($simpleHeader === '') continue;

            if ($tempMap['spacecode'] === null && (strpos($simpleHeader, 'scode') !== false || strpos($simpleHeader, 'spacecode') !== false || strpos($simpleHeader, 'space') !== false || strpos($simpleHeader, 'stall') !== false)) {
                $tempMap['spacecode'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['tenantcode'] === null && (strpos($simpleHeader, 'tenantcode') !== false || strpos($simpleHeader, 'tcode') !== false)) {
                $tempMap['tenantcode'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['daily'] === null && (strpos($simpleHeader, 'daily') !== false || strpos($simpleHeader, 'dailyrent') !== false)) {
                $tempMap['daily'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['started_date'] === null && (strpos($simpleHeader, 'starteddate') !== false || strpos($simpleHeader, 'startdate') !== false || $simpleHeader === 'started')) {
                $tempMap['started_date'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['total'] === null && (strpos($simpleHeader, 'total') !== false || strpos($simpleHeader, 'outstanding') !== false)) {
                $tempMap['total'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['arrear'] === null && (strpos($simpleHeader, 'arrear') !== false || strpos($simpleHeader, 'runningbal') !== false)) {
                $tempMap['arrear'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['balance'] === null && (strpos($simpleHeader, 'rentbal') !== false || strpos($simpleHeader, 'balance') !== false || strpos($simpleHeader, 'bal') !== false || strpos($simpleHeader, 'bill') !== false || strpos($simpleHeader, 'current') !== false || strpos($simpleHeader, 'reading') !== false || strpos($simpleHeader, 'kwh') !== false || strpos($simpleHeader, 'cum') !== false)) {
                $tempMap['balance'] = $colIdx;
                $matchedCols++;
            } elseif ($tempMap['name'] === null && (strpos($simpleHeader, 'sname') !== false || strpos($simpleHeader, 'tenant') !== false || strpos($simpleHeader, 'name') !== false || strpos($simpleHeader, 'store') !== false)) {
                $tempMap['name'] = $colIdx;
                $matchedCols++;
            }
        }

        if ($matchedCols >= 2) {
            $headerChecked = true;
            $headerColMap = $tempMap;
            continue;
        }
        // Single-keyword banner row (e.g. ["", "SPACE CODE", "", ""]) before row 2 header
        if ($matchedCols === 1) {
            continue;
        }
    }

    // -------------------------------------------------------------
    // ELECTRICITY OR WATER BULK UPDATE
    // -------------------------------------------------------------
    if ($updateType === 'electricity' || $updateType === 'water') {
        if (count($line) < 2) {
            $errors[] = "Line $lineNumber: Insufficient columns for $updateType update";
            $skipped++;
            continue;
        }

        $spacecode = '';
        $arrRaw = '0';
        $balRaw = '0';
        $rowName = '';

        if ($headerColMap['spacecode'] !== null && isset($line[$headerColMap['spacecode']])) {
            $spacecode = trim(str_replace('"', '', (string)$line[$headerColMap['spacecode']]));
            if ($headerColMap['name'] !== null && isset($line[$headerColMap['name']])) {
                $rowName = trim(str_replace('"', '', (string)$line[$headerColMap['name']]));
            }
            if ($headerColMap['arrear'] !== null && isset($line[$headerColMap['arrear']])) {
                $arrRaw = trim(str_replace('"', '', (string)$line[$headerColMap['arrear']]));
            }
            if ($headerColMap['balance'] !== null && isset($line[$headerColMap['balance']])) {
                $balRaw = trim(str_replace('"', '', (string)$line[$headerColMap['balance']]));
            }
        } else {
            $colCount = count($line);
            if ($colCount >= 4) {
                $spacecode = trim(str_replace('"', '', (string)$line[0]));
                $rowName   = trim(str_replace('"', '', (string)$line[1]));
                $arrRaw    = trim(str_replace('"', '', (string)$line[2]));
                $balRaw    = trim(str_replace('"', '', (string)$line[3]));
            } elseif ($colCount === 3) {
                $spacecode = trim(str_replace('"', '', (string)$line[0]));
                $arrRaw    = trim(str_replace('"', '', (string)$line[1]));
                $balRaw    = trim(str_replace('"', '', (string)$line[2]));
            } else {
                $spacecode = trim(str_replace('"', '', (string)$line[0]));
                $arrRaw    = trim(str_replace('"', '', (string)$line[1]));
                $balRaw    = '0';
            }
        }

        $spacecode = trim(preg_replace('/\s+/', ' ', $spacecode));
        if ($spacecode === '') {
            if (preg_match('/^(total|grand\s*total|sub\s*total|remarks|category|note)/i', $rowName) || ($rowName !== '' && $arrRaw === '0' && $balRaw === '0')) {
                $categorySkippedCount++;
            } else {
                $errors[] = "Line $lineNumber: Space Code is required.";
                $skipped++;
            }
            continue;
        }

        $tenantKey = strtolower($spacecode);
        if (isset($processedTenants[$tenantKey])) {
            $errors[] = "Line $lineNumber: Duplicate space code entry '$spacecode' (already at line " . $processedTenants[$tenantKey] . "). Skipping.";
            $skipped++;
            continue;
        }
        $processedTenants[$tenantKey] = $lineNumber;

        $newBal = $convertBalanceSign($cleanAmount($balRaw));
        $newArr = $convertBalanceSign($cleanAmount($arrRaw));

        $existingTenant = findTenantBySpaceCode($conn, $tableName, $spacecode);
        if (!$existingTenant) {
            $errors[] = "Line $lineNumber: Space Code '$spacecode' not found in " . strtoupper($branch) . " branch.";
            $skipped++;
            continue;
        }

        $balCol = $updateType === 'electricity' ? 'elecbal' : 'waterbal';
        $arrCol = $updateType === 'electricity' ? 'elecarrear' : 'waterarrear';
        $oldBal = number_format((float)($existingTenant[$balCol] ?? 0), 2, '.', '');
        $oldArr = number_format((float)($existingTenant[$arrCol] ?? 0), 2, '.', '');

        $changed = (abs((float)$newBal - (float)$oldBal) > 0.001) || (abs((float)$newArr - (float)$oldArr) > 0.001);
        if (!$changed) {
            $noChangeCount++;
            $skipped++;
            continue;
        }

        if ($dryRun) {
            $updated++;
            $previewUpdates[] = [
                'spacecode' => $existingTenant['spacecode'],
                'tenantname' => $existingTenant['tenantname'] ?? '',
                'changes' => [
                    ['field' => ucfirst($updateType) . ' Balance', 'old' => $oldBal, 'new' => $newBal],
                    ['field' => ucfirst($updateType) . ' Arrear', 'old' => $oldArr, 'new' => $newArr],
                ],
            ];
            continue;
        }

        $updateQuery = "UPDATE `$tableName` SET `$balCol` = ?, `$arrCol` = ? WHERE spacecode = ? LIMIT 1";
        $updateStmt = $conn->prepare($updateQuery);
        $updateStmt->bind_param("sss", $newBal, $newArr, $existingTenant['spacecode']);
        if ($updateStmt->execute()) {
            $updated++;
            if (function_exists('logTenantHistory')) {
                $newTenantData = $existingTenant;
                $newTenantData[$balCol] = $newBal;
                $newTenantData[$arrCol] = $newArr;
                $histType = $updateType === 'electricity' ? 'bulk_updated_elec' : 'bulk_updated_water';
                $changes = "Updated " . ucfirst($updateType) . ": Bal=$newBal, Arrear=$newArr";
                logTenantHistory($conn, $histType, $newTenantData, $userEmail, $userName, $branch, $changes);
            }
        } else {
            $errors[] = "Line $lineNumber: Failed to update $updateType for Space Code '$spacecode' - " . $conn->error;
            $skipped++;
        }
        $updateStmt->close();
        continue;
    }

    // -------------------------------------------------------------
    // RENT / MASTER TENANT BULK UPDATE
    // -------------------------------------------------------------
    if ($headerColMap['spacecode'] !== null) {
        $tenantname   = ($headerColMap['name'] !== null && isset($line[$headerColMap['name']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['name']])) : '';
        $tenantcode   = ($headerColMap['tenantcode'] !== null && isset($line[$headerColMap['tenantcode']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['tenantcode']])) : '';
        $spacecode    = trim(str_replace('"', '', (string)($line[$headerColMap['spacecode']] ?? '')));
        $daily        = ($headerColMap['daily'] !== null && isset($line[$headerColMap['daily']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['daily']])) : '';
        $rentbal      = ($headerColMap['balance'] !== null && isset($line[$headerColMap['balance']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['balance']])) : '';
        $runningbal   = ($headerColMap['arrear'] !== null && isset($line[$headerColMap['arrear']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['arrear']])) : '';
        $started_date = ($headerColMap['started_date'] !== null && isset($line[$headerColMap['started_date']])) ? trim(str_replace('"', '', (string)$line[$headerColMap['started_date']])) : '';
    } else {
        if (count($line) < 6) {
            // Check if category banner with fewer columns
            $firstCell = trim((string)($line[0] ?? ''));
            if ($firstCell !== '' && count(array_filter($line, fn($v) => trim((string)$v) !== '')) === 1) {
                $categorySkippedCount++;
                continue;
            }
            $errors[] = "Line $lineNumber: Insufficient columns (minimum 6 required, found " . count($line) . ")";
            $skipped++;
            continue;
        }
        $tenantname   = trim(str_replace('"', '', (string)($line[0] ?? '')));
        $tenantcode   = trim(str_replace('"', '', (string)($line[1] ?? '')));
        $spacecode    = trim(str_replace('"', '', (string)($line[2] ?? '')));
        $daily        = trim(str_replace('"', '', (string)($line[3] ?? '')));
        $rentbal      = trim(str_replace('"', '', (string)($line[4] ?? '')));
        $runningbal   = trim(str_replace('"', '', (string)($line[5] ?? '')));
        $started_date = trim(str_replace('"', '', (string)($line[6] ?? '')));

        if ($tenantname !== '' && ctype_digit($tenantname) && count($line) >= 7) {
            $started_date = $runningbal;
            $runningbal = $rentbal;
            $rentbal = $daily;
            $daily = $spacecode;
            $spacecode = $tenantcode;
            $tenantcode = $tenantname;
            $tenantname = isset($line[7]) ? trim(str_replace('"', '', (string)$line[7])) : '';
        }
    }

    $tenantname = preg_replace('/\s+/', ' ', trim($tenantname));
    $spacecode = trim(preg_replace('/\s+/', ' ', $spacecode));

    $hasAnyData = ($tenantname !== '' || $tenantcode !== '' || $spacecode !== '' || $daily !== '' || $rentbal !== '' || $runningbal !== '');
    if (!$hasAnyData) {
        continue;
    }

    // Silently skip category headers, TOTAL, REMARKS, or zero/empty spacer rows when Space Code is empty
    if ($spacecode === '') {
        $hasNonZeroAmount = (abs((float)$cleanAmount($daily)) > 0.004)
            || (abs((float)$cleanAmount($rentbal)) > 0.004)
            || (abs((float)$cleanAmount($runningbal)) > 0.004);
        if (preg_match('/^(total|grand\s*total|sub\s*total|remarks|category|note)/i', $tenantname) || !$hasNonZeroAmount) {
            $categorySkippedCount++;
            continue;
        }
        $linePreview = implode(',', array_slice($line, 0, min(7, count($line))));
        $errors[] = "Line $lineNumber: Space code is required (cannot be empty). Line preview: '$linePreview'";
        $skipped++;
        continue;
    }

    $tenantKey = strtolower($spacecode);
    if (isset($processedTenants[$tenantKey])) {
        $errors[] = "Line $lineNumber: Duplicate space code entry '$spacecode' (already processed at line " . $processedTenants[$tenantKey] . "). Skipping duplicate.";
        $skipped++;
        continue;
    }
    $processedTenants[$tenantKey] = $lineNumber;

    if ($daily !== '') {
        $daily = $cleanAmount($daily);
    }
    if ($rentbal !== '') {
        $rentbal = $convertBalanceSign($cleanAmount($rentbal));
    }
    if ($runningbal !== '') {
        $runningbal = $convertBalanceSign($cleanAmount($runningbal));
    }

    if ($daily !== '' && filter_var($daily, FILTER_VALIDATE_FLOAT) === false && !is_numeric($daily)) {
        $errors[] = "Line $lineNumber: Daily rent must be numeric (value: '$daily')";
        $skipped++;
        continue;
    }
    if ($rentbal !== '' && filter_var($rentbal, FILTER_VALIDATE_FLOAT) === false && !is_numeric($rentbal)) {
        $errors[] = "Line $lineNumber: Rent balance must be numeric (value: '$rentbal')";
        $skipped++;
        continue;
    }
    if ($runningbal !== '' && filter_var($runningbal, FILTER_VALIDATE_FLOAT) === false && !is_numeric($runningbal)) {
        $errors[] = "Line $lineNumber: Arrear balance must be numeric (value: '$runningbal')";
        $skipped++;
        continue;
    }

    if ($started_date !== '') {
        $dateFormats = ['Y-m-d', 'm/d/Y', 'd/m/Y', 'Y/m/d'];
        $parsedDate = null;
        foreach ($dateFormats as $format) {
            $dt = DateTime::createFromFormat($format, $started_date);
            if ($dt && $dt->format($format) === $started_date) {
                $started_date = $dt->format('Y-m-d');
                $parsedDate = $dt;
                break;
            }
        }
        if (!$parsedDate) {
            $errors[] = "Line $lineNumber: Invalid date format (value: '$started_date'). Use YYYY-MM-DD format.";
            $skipped++;
            continue;
        }
    }

    $existingTenant = findTenantBySpaceCode($conn, $tableName, $spacecode);

    if ($existingTenant) {
        $updateFields = [];
        $updateValues = [];
        $updateTypes = "";
        $changedSummary = [];
        $diffList = [];

        if ($tenantname !== '' && $tenantname !== $existingTenant['tenantname']) {
            $updateFields[] = "tenantname = ?";
            $updateValues[] = $tenantname;
            $updateTypes .= "s";
            $changedSummary[] = "Name: {$existingTenant['tenantname']} -> $tenantname";
            $diffList[] = ['field' => 'Tenant Name', 'old' => (string)$existingTenant['tenantname'], 'new' => $tenantname];
        }
        if ($tenantcode !== '' && $tenantcode !== $existingTenant['tenantcode']) {
            $updateFields[] = "tenantcode = ?";
            $updateValues[] = $tenantcode;
            $updateTypes .= "s";
            $changedSummary[] = "Code: {$existingTenant['tenantcode']} -> $tenantcode";
            $diffList[] = ['field' => 'Tenant Code', 'old' => (string)$existingTenant['tenantcode'], 'new' => $tenantcode];
        }
        if ($daily !== '') {
            $dVal = (float)$daily;
            $exD = is_numeric($existingTenant['daily']) ? (float)$existingTenant['daily'] : 0.0;
            if (abs($dVal - $exD) > 0.001) {
                $updateFields[] = "daily = ?";
                $updateValues[] = $daily;
                $updateTypes .= "s";
                $changedSummary[] = "Daily: {$existingTenant['daily']} -> $daily";
                $diffList[] = ['field' => 'Daily Rent', 'old' => number_format($exD, 2, '.', ''), 'new' => $daily];
            }
        }
        if ($rentbal !== '') {
            $rbVal = (float)$rentbal;
            $exRb = is_numeric($existingTenant['rentbal']) ? (float)$existingTenant['rentbal'] : 0.0;
            if (abs($rbVal - $exRb) > 0.001) {
                $updateFields[] = "rentbal = ?";
                $updateValues[] = $rentbal;
                $updateTypes .= "s";
                $changedSummary[] = "RentBal: {$existingTenant['rentbal']} -> $rentbal";
                $diffList[] = ['field' => 'Rent Balance', 'old' => number_format($exRb, 2, '.', ''), 'new' => $rentbal];
            }
        }
        if ($runningbal !== '') {
            $runVal = (float)$runningbal;
            $exRun = is_numeric($existingTenant['runningbal']) ? (float)$existingTenant['runningbal'] : 0.0;
            if (abs($runVal - $exRun) > 0.001) {
                $updateFields[] = "runningbal = ?";
                $updateValues[] = $runningbal;
                $updateTypes .= "s";
                $changedSummary[] = "Arrear: {$existingTenant['runningbal']} -> $runningbal";
                $diffList[] = ['field' => 'Rent Arrear', 'old' => number_format($exRun, 2, '.', ''), 'new' => $runningbal];
            }
        }
        if ($started_date !== '' && $started_date !== $existingTenant['started_date']) {
            $updateFields[] = "started_date = ?";
            $updateValues[] = $started_date;
            $updateTypes .= "s";
            $changedSummary[] = "Started: {$existingTenant['started_date']} -> $started_date";
            $diffList[] = ['field' => 'Started Date', 'old' => (string)($existingTenant['started_date'] ?? ''), 'new' => $started_date];
        }
        if ($hasIsActiveCol && isset($existingTenant['is_active']) && (int)$existingTenant['is_active'] === 0) {
            $updateFields[] = "is_active = 1";
            $changedSummary[] = "Status: Archived -> Active";
            $diffList[] = ['field' => 'Status', 'old' => 'Archived', 'new' => 'Active'];
        }

        if (empty($updateFields)) {
            $noChangeCount++;
            $skipped++;
            continue;
        }

        if ($dryRun) {
            $updated++;
            $previewUpdates[] = [
                'spacecode' => $existingTenant['spacecode'],
                'tenantname' => $tenantname !== '' ? $tenantname : ($existingTenant['tenantname'] ?? ''),
                'changes' => $diffList,
            ];
            continue;
        }

        $updateQuery = "UPDATE `$tableName` SET " . implode(", ", $updateFields) . " WHERE spacecode = ? LIMIT 1";
        $updateStmt = $conn->prepare($updateQuery);
        $updateValues[] = $existingTenant['spacecode'];
        $updateTypes .= "s";
        $updateStmt->bind_param($updateTypes, ...$updateValues);

        if ($updateStmt->execute()) {
            $updated++;
            if (function_exists('logTenantHistory')) {
                $newTenantData = $existingTenant;
                if ($tenantname !== '') $newTenantData['tenantname'] = $tenantname;
                if ($tenantcode !== '') $newTenantData['tenantcode'] = $tenantcode;
                if ($daily !== '') $newTenantData['daily'] = $daily;
                if ($rentbal !== '') $newTenantData['rentbal'] = $rentbal;
                if ($runningbal !== '') $newTenantData['runningbal'] = $runningbal;
                logTenantHistory($conn, 'bulk_updated_rent', $newTenantData, $userEmail, $userName, $branch, implode(' | ', $changedSummary));
            }
        } else {
            $errors[] = "Line $lineNumber: Failed to update tenant - " . $conn->error;
            $skipped++;
        }
        $updateStmt->close();
    } else {
        $insStarted = $started_date !== '' ? $started_date : date('Y-m-d');
        $insDaily = $daily !== '' ? $daily : '0.00';
        $insRentBal = $rentbal !== '' ? $rentbal : '0.00';
        $insRunBal = $runningbal !== '' ? $runningbal : '0.00';

        if ($dryRun) {
            $inserted++;
            $previewInserts[] = [
                'spacecode' => $spacecode,
                'tenantname' => $tenantname,
                'daily' => $insDaily,
                'rentbal' => $insRentBal,
                'runningbal' => $insRunBal,
            ];
            continue;
        }

        if ($idIsAutoIncrement) {
            $insertQuery = "INSERT INTO `$tableName` (tenantname, tenantcode, spacecode, daily, rentbal, runningbal, started_date) VALUES (?, ?, ?, ?, ?, ?, ?)";
            $insertStmt = $conn->prepare($insertQuery);
            $insertStmt->bind_param("sssssss", $tenantname, $tenantcode, $spacecode, $insDaily, $insRentBal, $insRunBal, $insStarted);
        } else {
            $assignId = $nextManualId++;
            $insertQuery = "INSERT INTO `$tableName` (id, tenantname, tenantcode, spacecode, daily, rentbal, runningbal, started_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $insertStmt = $conn->prepare($insertQuery);
            $insertStmt->bind_param("isssssss", $assignId, $tenantname, $tenantcode, $spacecode, $insDaily, $insRentBal, $insRunBal, $insStarted);
        }

        if ($insertStmt->execute()) {
            $inserted++;
            if (function_exists('logTenantHistory')) {
                $newTenantData = [
                    'tenantname' => $tenantname,
                    'tenantcode' => $tenantcode,
                    'spacecode' => $spacecode,
                    'daily' => $insDaily,
                    'rentbal' => $insRentBal,
                    'runningbal' => $insRunBal,
                    'started_date' => $insStarted,
                ];
                logTenantHistory($conn, 'bulk_inserted_tenant', $newTenantData, $userEmail, $userName, $branch, "Inserted via bulk upload (Space Code: $spacecode)");
            }
        } else {
            $errors[] = "Line $lineNumber: Failed to insert new tenant - " . $conn->error;
            $skipped++;
        }
        $insertStmt->close();
    }
}

// Identify existing active DB stalls not present in this upload file (for dry-run visibility & optional archive_missing)
if ($updateType === 'rent') {
    $activeWhere = $hasIsActiveCol ? 'WHERE is_active = 1' : '';
    if ($allDbRes = $conn->query("SELECT spacecode, tenantname, daily, rentbal, runningbal FROM `$tableName` $activeWhere ORDER BY spacecode ASC")) {
        while ($dbRow = $allDbRes->fetch_assoc()) {
            $dbSc = (string)($dbRow['spacecode'] ?? '');
            $dbNorm = strtolower(preg_replace('/\s+/', ' ', trim($dbSc)));
            if ($dbNorm !== '' && !isset($processedTenants[$dbNorm])) {
                $previewMissing[] = [
                    'spacecode' => $dbSc,
                    'tenantname' => $dbRow['tenantname'] ?? '',
                    'daily' => $dbRow['daily'] ?? '0',
                ];
                if (!$dryRun && $archiveMissing && $hasIsActiveCol) {
                    $archStmt = $conn->prepare("UPDATE `$tableName` SET is_active = 0 WHERE spacecode = ? LIMIT 1");
                    if ($archStmt) {
                        $archStmt->bind_param("s", $dbSc);
                        if ($archStmt->execute() && $archStmt->affected_rows > 0) {
                            $archivedCount++;
                            if (function_exists('logTenantHistory')) {
                                logTenantHistory($conn, 'archived_missing', $dbRow, $userEmail, $userName, $branch, "Archived during bulk upload (not present in $fileName)");
                            }
                        }
                        $archStmt->close();
                    }
                }
            }
        }
        $allDbRes->free();
    }
}

$response = [
    'success' => true,
    'dry_run' => $dryRun,
    'sheetTitle' => $activeSheetTitle,
    'updateType' => $updateType,
    'signMode' => $signMode,
    'autoDetectedType' => $wasAutoType,
    'autoDetectedSign' => $wasAutoSign,
    'updated' => $updated,
    'inserted' => $inserted,
    'skipped' => $skipped,
    'no_change' => $noChangeCount,
    'archived' => $archivedCount,
    'category_skipped' => $categorySkippedCount,
    'total_processed' => $lineNumber,
    'errors' => $errors,
    'previewUpdates' => $previewUpdates,
    'previewInserts' => $previewInserts,
    'previewMissing' => $previewMissing,
    'summary' => [
        'total_lines_read' => $lineNumber,
        'successful_updates' => $updated,
        'successful_inserts' => $inserted,
        'no_change_records' => $noChangeCount,
        'archived_records' => $archivedCount,
        'missing_from_file' => count($previewMissing),
        'skipped_records' => $skipped,
        'error_count' => count($errors),
    ],
];

$criticalErrors = 0;
$spaceCodeErrors = 0;
foreach ($errors as $error) {
    if (strpos($error, 'Space code is required') !== false) {
        $spaceCodeErrors++;
    } else {
        $criticalErrors++;
    }
}
if ($criticalErrors > 10 || ($criticalErrors > 5 && $spaceCodeErrors > 20)) {
    $response['success'] = false;
    $response['message'] = 'Too many critical errors occurred during processing. Please check your file format.';
} elseif (count($errors) > 50) {
    $response['success'] = false;
    $response['message'] = 'Too many errors occurred during processing. Your file may have formatting issues or contain many summary/total rows.';
}

$conn->close();
sendBulkJsonResponse($response);
