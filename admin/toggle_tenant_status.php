<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once '../config.php';
require_once 'includes/tenant_helpers.php';
if (file_exists('tenant_history_logger.php')) {
    require_once 'tenant_history_logger.php';
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION["username"])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$branch = trim($_POST['branch'] ?? '');
$spacecode = trim($_POST['spacecode'] ?? '');
$targetStatus = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 0;
$targetStatus = ($targetStatus === 1) ? 1 : 0;

$allowedTables = getAllowedTenantTables($conn);
if (empty($branch) || !in_array($branch, $allowedTables, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid branch selected']);
    exit();
}
if ($spacecode === '') {
    echo json_encode(['success' => false, 'message' => 'Space code is required']);
    exit();
}

$tableName = $conn->real_escape_string($branch);
if (!ensureTenantIsActiveColumn($conn, $tableName)) {
    echo json_encode(['success' => false, 'message' => 'Unable to prepare is_active column on ' . $tableName]);
    exit();
}

$tenant = findTenantBySpaceCode($conn, $tableName, $spacecode);
if (!$tenant) {
    echo json_encode(['success' => false, 'message' => 'Tenant stall not found for Space Code: ' . $spacecode]);
    exit();
}

$stmt = $conn->prepare("UPDATE `$tableName` SET is_active = ? WHERE spacecode = ? LIMIT 1");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
    exit();
}

$stmt->bind_param("is", $targetStatus, $tenant['spacecode']);
$ok = $stmt->execute();
$stmt->close();

if (!$ok) {
    echo json_encode(['success' => false, 'message' => 'Failed to update stall status: ' . $conn->error]);
    exit();
}

if (function_exists('logTenantHistory')) {
    $userEmail = $_SESSION['email'] ?? $_SESSION['username'] ?? 'admin';
    $userName = trim(($_SESSION['fname'] ?? '') . ' ' . ($_SESSION['lname'] ?? '')) ?: ($_SESSION['username'] ?? 'Admin');
    $action = $targetStatus === 1 ? 'restored' : 'archived';
    $msg = $targetStatus === 1 ? 'Restored stall to Active' : 'Archived stall (hidden from active dropdowns & Missing Days)';
    logTenantHistory($conn, $action, $tenant, $userEmail, $userName, $branch, $msg);
}

$conn->close();

echo json_encode([
    'success' => true,
    'is_active' => $targetStatus,
    'spacecode' => $tenant['spacecode'],
    'message' => $targetStatus === 1 ? 'Stall restored to active list.' : 'Stall archived safely (history preserved).'
]);

