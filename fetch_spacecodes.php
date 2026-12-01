<?php
include 'config.php';

$selectedBranch = isset($_GET['branch']) ? trim($_GET['branch']) : '';
$selectedTenant = isset($_GET['tenant']) ? trim($_GET['tenant']) : '';

$branchTableMap = [
    'Sanko Market' => 'collected',
    'Nova Market'  => 'collectednova',
    'APM'          => 'collectedapm',
    'ACC'          => 'collectedacc',
    'Ambulant'     => 'collectedacc',
];

$table = $branchTableMap[$selectedBranch] ?? '';

if ($table && $selectedTenant !== '') {
    $stmt = $conn->prepare("SELECT DISTINCT spacecode FROM `{$table}` WHERE tenantname = ? AND spacecode IS NOT NULL AND spacecode <> '' ORDER BY spacecode ASC");
    if ($stmt) {
        $stmt->bind_param('s', $selectedTenant);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $sc = htmlspecialchars($row['spacecode'], ENT_QUOTES, 'UTF-8');
                echo "<option value=\"{$sc}\">{$sc}</option>";
            }
        } else {
            echo "<option value=\"\">No spacecodes found</option>";
        }
        $stmt->close();
    } else {
        echo "<option value=\"\">Error loading spacecodes</option>";
    }
} else {
    echo "<option value=\"\">Select a branch and tenant first</option>";
}

if (isset($conn) && $conn) {
    $conn->close();
}
