<?php
/**
 * Shared helpers for tenant branch management, Excel/CSV bulk imports,
 * active-stall archiving, and template exports.
 */

if (!function_exists('getAllowedTenantTables')) {
    function getAllowedTenantTables(mysqli $conn): array {
        $allowed = [];
        $res = $conn->query("SHOW TABLES");
        if ($res) {
            while ($row = $res->fetch_array()) {
                $t = $row[0];
                if (!str_starts_with($t, 'collected') &&
                    (in_array($t, ['apm', 'nova', 'sanko', 'acc'], true) ||
                     $conn->query("SHOW TABLES LIKE 'collected" . $conn->real_escape_string($t) . "'")->num_rows > 0)) {
                    $allowed[] = $t;
                }
            }
            $res->free();
        }
        return $allowed;
    }
}

if (!function_exists('hasTenantIsActiveColumn')) {
    function hasTenantIsActiveColumn(mysqli $conn, string $tableName): bool {
        static $cache = [];
        if (isset($cache[$tableName])) {
            return $cache[$tableName];
        }
        $safe = $conn->real_escape_string($tableName);
        $res = @$conn->query("SHOW COLUMNS FROM `$safe` LIKE 'is_active'");
        $exists = ($res && $res->num_rows > 0);
        if ($res) {
            $res->free();
        }
        $cache[$tableName] = $exists;
        return $exists;
    }
}

if (!function_exists('ensureTenantIsActiveColumn')) {
    function ensureTenantIsActiveColumn(mysqli $conn, string $tableName): bool {
        if (hasTenantIsActiveColumn($conn, $tableName)) {
            return true;
        }
        $safe = $conn->real_escape_string($tableName);
        $ok = @$conn->query("ALTER TABLE `$safe` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1");
        if ($ok) {
            // Bust static cache by checking SHOW COLUMNS once more or directly confirming
            @$conn->query("UPDATE `$safe` SET `is_active` = 1 WHERE `is_active` IS NULL");
            return true;
        }
        return false;
    }
}

if (!function_exists('findTenantBySpaceCode')) {
    function findTenantBySpaceCode(mysqli $conn, string $tableName, string $spacecode): ?array {
        $safe = $conn->real_escape_string($tableName);
        $stmt = $conn->prepare("SELECT * FROM `$safe` WHERE spacecode = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $spacecode);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res->fetch_assoc();
            $stmt->close();
            if ($row) {
                return $row;
            }
        }

        $targetNorm = strtolower(preg_replace('/\s+/', ' ', trim($spacecode)));
        if ($targetNorm === '') {
            return null;
        }
        if ($allRes = $conn->query("SELECT * FROM `$safe`")) {
            while ($candidate = $allRes->fetch_assoc()) {
                $candNorm = strtolower(preg_replace('/\s+/', ' ', trim((string)($candidate['spacecode'] ?? ''))));
                if ($candNorm === $targetNorm) {
                    $allRes->free();
                    return $candidate;
                }
            }
            $allRes->free();
        }
        return null;
    }
}

