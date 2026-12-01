<?php
include 'config.php';

$selectedBranch = isset($_GET['branch']) ? trim($_GET['branch']) : '';

$branchTableMap = [
    'Sanko Market' => 'collected',
    'Nova Market'  => 'collectednova',
    'APM'          => 'collectedapm',
    'ACC'          => 'collectedacc',
    'Ambulant'     => 'collectedacc',
];

$table = $branchTableMap[$selectedBranch] ?? '';

if ($table) {
    $sql = "SELECT DISTINCT tenantname FROM `{$table}` WHERE tenantname IS NOT NULL AND tenantname <> '' ORDER BY tenantname ASC";
    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $name = htmlspecialchars($row['tenantname'], ENT_QUOTES, 'UTF-8');
            echo "<option value=\"{$name}\">{$name}</option>";
        }
    } else {
        echo "<option value=\"\">No tenants found</option>";
    }
} else {
    echo "<option value=\"\">Select a branch first</option>";
}

if (isset($conn) && $conn) {
    $conn->close();
}
