<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

$adminId = (int) $_SESSION["user_id"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function h($value): string {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

$allowedRoles = ["customer", "agent", "admin"];
$allowedStatuses = ["active", "inactive", "suspended"];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";
    $targetUserId = filter_input(INPUT_POST, "user_id", FILTER_VALIDATE_INT);
    $newStatus = $_POST["account_status"] ?? "";

    if (!is_string($token) || !hash_equals($_SESSION["csrf_token"], $token)) {
        $_SESSION["users_flash"] = ["type" => "error", "message" => "Your session token is invalid. Please try again."];
    } elseif (!$targetUserId || !in_array($newStatus, $allowedStatuses, true)) {
        $_SESSION["users_flash"] = ["type" => "error", "message" => "Invalid user or account status."];
    } elseif ((int)$targetUserId === $adminId) {
        $_SESSION["users_flash"] = ["type" => "error", "message" => "You cannot change your own account status."];
    } else {
        try {
            $stmt = $pdo->prepare(
                "UPDATE users
                 SET account_status = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE user_id = ?"
            );
            $stmt->execute([$newStatus, $targetUserId]);

            if ($stmt->rowCount() > 0) {
                $log = $pdo->prepare(
                    "INSERT INTO activity_logs (user_id, action, description)
                     VALUES (?, ?, ?)"
                );
                $log->execute([
                    $adminId,
                    "Updated User Status",
                    "Changed user ID {$targetUserId} account status to {$newStatus}."
                ]);

                $_SESSION["users_flash"] = ["type" => "success", "message" => "User account status updated successfully."];
            } else {
                $_SESSION["users_flash"] = ["type" => "info", "message" => "No changes were made. The account may already have that status."];
            }
        } catch (PDOException $e) {
            error_log("Admin user status update failed: " . $e->getMessage());
            $_SESSION["users_flash"] = ["type" => "error", "message" => "Unable to update this account right now."];
        }
    }

    header("Location: users.php");
    exit;
}

$flash = $_SESSION["users_flash"] ?? null;
unset($_SESSION["users_flash"]);

$search = trim($_GET["search"] ?? "");
$roleFilter = $_GET["role"] ?? "";
$statusFilter = $_GET["status"] ?? "";

if (!in_array($roleFilter, $allowedRoles, true)) {
    $roleFilter = "";
}
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = "";
}

$where = [];
$params = [];

if ($roleFilter !== "") {
    $where[] = "u.role = ?";
    $params[] = $roleFilter;
}

if ($statusFilter !== "") {
    $where[] = "u.account_status = ?";
    $params[] = $statusFilter;
}

if ($search !== "") {
    $where[] = "(
        u.email LIKE ?
        OR CAST(u.user_id AS CHAR) LIKE ?
        OR CONCAT_WS(' ', c.first_name, c.middle_name, c.last_name) LIKE ?
        OR CONCAT_WS(' ', a.first_name, a.last_name) LIKE ?
        OR a.employee_number LIKE ?
    )";
    $term = "%" . $search . "%";
    array_push($params, $term, $term, $term, $term, $term);
}

$sql = "
    SELECT
        u.user_id,
        u.email,
        u.role,
        u.account_status,
        u.created_at,
        COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', c.first_name, c.middle_name, c.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', a.first_name, a.last_name)), ''),
            '—'
        ) AS full_name,
        a.employee_number
    FROM users u
    LEFT JOIN customers c ON c.user_id = u.user_id
    LEFT JOIN agents a ON a.user_id = u.user_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY u.created_at DESC, u.user_id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();

    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_users,
            SUM(role = 'customer') AS total_customers,
            SUM(role = 'agent') AS total_agents,
            SUM(role = 'admin') AS total_admins,
            SUM(account_status = 'suspended') AS suspended_users
        FROM users
    ");
    $stats = $statsStmt->fetch();
} catch (PDOException $e) {
    error_log("Admin users page query failed: " . $e->getMessage());
    $users = [];
    $stats = [
        "total_users" => 0,
        "total_customers" => 0,
        "total_agents" => 0,
        "total_admins" => 0,
        "suspended_users" => 0
    ];
    $pageError = "Unable to load user records. Please refresh the page.";
}

function statusClass(string $status): string {
    return match ($status) {
        "active" => "status-active",
        "inactive" => "status-inactive",
        "suspended" => "status-suspended",
        default => ""
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content { padding: 32px; min-width: 0; }
        .page-heading { display:flex; justify-content:space-between; align-items:flex-start; gap:20px; margin-bottom:26px; }
        .page-heading h1 { margin:0 0 7px; color:#202B27; font-size:28px; }
        .page-heading p { margin:0; color:#78827D; }
        .user-stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:16px; margin-bottom:24px; }
        .user-stat { background:#fff; border:1px solid #E6EBE7; border-radius:14px; padding:20px; }
        .user-stat span { display:block; color:#78827D; font-size:13px; margin-bottom:9px; }
        .user-stat strong { display:block; color:#202B27; font-size:26px; }
        .user-toolbar { display:flex; flex-wrap:wrap; gap:12px; align-items:center; background:#fff; border:1px solid #E6EBE7; border-radius:14px; padding:16px; margin-bottom:18px; }
        .user-toolbar input, .user-toolbar select { min-height:42px; border:1px solid #DCE3DE; border-radius:8px; padding:0 12px; background:#fff; color:#202B27; font:inherit; }
        .user-toolbar input { flex:1 1 230px; }
        .user-toolbar select { min-width:150px; }
        .filter-button, .reset-button { min-height:42px; display:inline-flex; align-items:center; justify-content:center; padding:0 17px; border-radius:8px; text-decoration:none; font-weight:600; cursor:pointer; }
        .filter-button { border:0; background:#24594E; color:#fff; }
        .reset-button { border:1px solid #DCE3DE; color:#43534B; background:#fff; }
        .user-table-wrap { background:#fff; border:1px solid #E6EBE7; border-radius:14px; overflow:hidden; }
        .table-heading { padding:19px 21px; border-bottom:1px solid #E6EBE7; display:flex; justify-content:space-between; align-items:center; gap:12px; }
        .table-heading h2 { margin:0; color:#202B27; font-size:17px; }
        .table-heading span { color:#78827D; font-size:13px; }
        .user-table { width:100%; border-collapse:collapse; }
        .user-table th { background:#F7F8F6; color:#78827D; text-align:left; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; padding:14px 17px; white-space:nowrap; }
        .user-table td { padding:16px 17px; border-top:1px solid #EDF0ED; color:#43534B; font-size:13px; vertical-align:middle; }
        .user-name { color:#202B27; font-weight:650; margin-bottom:4px; }
        .user-email { color:#78827D; overflow-wrap:anywhere; }
        .role-label { display:inline-block; padding:5px 9px; border-radius:20px; background:#EDF3EF; color:#36594D; font-size:12px; text-transform:capitalize; }
        .account-status { display:inline-block; padding:5px 9px; border-radius:20px; font-size:12px; text-transform:capitalize; font-weight:650; }
        .status-active { background:#E5F3E9; color:#287344; }
        .status-inactive { background:#F0F1EF; color:#66716B; }
        .status-suspended { background:#FBE9E7; color:#A33B32; }
        .status-form { display:flex; gap:7px; align-items:center; min-width:205px; }
        .status-form select { min-height:35px; border:1px solid #DCE3DE; border-radius:7px; padding:0 7px; background:#fff; color:#43534B; }
        .save-status { min-height:35px; border:0; border-radius:7px; padding:0 11px; background:#24594E; color:#fff; font-weight:600; cursor:pointer; }
        .save-status:disabled { opacity:.5; cursor:not-allowed; }
        .flash-message { padding:13px 16px; border-radius:9px; margin-bottom:18px; font-size:14px; }
        .flash-success { background:#E8F5EC; color:#276B3D; }
        .flash-error { background:#FBE9E7; color:#A33B32; }
        .flash-info { background:#EEF3F1; color:#40584E; }
        .empty-users { text-align:center; padding:42px 20px !important; color:#78827D !important; }
        .self-account-note { color:#78827D; font-size:12px; }
        @media (max-width:1050px) { .user-stats { grid-template-columns:repeat(2,minmax(0,1fr)); } .user-table-wrap { overflow-x:auto; } .user-table { min-width:900px; } }
        @media (max-width:650px) { .admin-content { padding:20px 14px; } .page-heading h1 { font-size:23px; } .user-stats { gap:10px; } .user-stat { padding:15px; } .user-stat strong { font-size:22px; } .user-toolbar { align-items:stretch; } .user-toolbar input, .user-toolbar select, .filter-button, .reset-button { width:100%; } }
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>User Management</h1>
                <p>View registered accounts and manage their access to Succor.</p>
            </div>
        </div>

        <?php if (!empty($flash)): ?>
            <div class="flash-message flash-<?= h($flash["type"]) ?>"><?= h($flash["message"]) ?></div>
        <?php endif; ?>

        <?php if (isset($pageError)): ?>
            <div class="flash-message flash-error"><?= h($pageError) ?></div>
        <?php endif; ?>

        <section class="user-stats">
            <div class="user-stat"><span>Total Users</span><strong><?= (int)$stats["total_users"] ?></strong></div>
            <div class="user-stat"><span>Customers</span><strong><?= (int)$stats["total_customers"] ?></strong></div>
            <div class="user-stat"><span>Agents</span><strong><?= (int)$stats["total_agents"] ?></strong></div>
            <div class="user-stat"><span>Suspended Accounts</span><strong><?= (int)$stats["suspended_users"] ?></strong></div>
        </section>

        <form class="user-toolbar" method="GET" action="users.php">
            <input type="search" name="search" placeholder="Search name, email, employee no. or user ID" value="<?= h($search) ?>">
            <select name="role" aria-label="Filter by role">
                <option value="">All roles</option>
                <option value="customer" <?= $roleFilter === "customer" ? "selected" : "" ?>>Customer</option>
                <option value="agent" <?= $roleFilter === "agent" ? "selected" : "" ?>>Agent</option>
                <option value="admin" <?= $roleFilter === "admin" ? "selected" : "" ?>>Admin</option>
            </select>
            <select name="status" aria-label="Filter by account status">
                <option value="">All statuses</option>
                <option value="active" <?= $statusFilter === "active" ? "selected" : "" ?>>Active</option>
                <option value="inactive" <?= $statusFilter === "inactive" ? "selected" : "" ?>>Inactive</option>
                <option value="suspended" <?= $statusFilter === "suspended" ? "selected" : "" ?>>Suspended</option>
            </select>
            <button class="filter-button" type="submit">Apply Filters</button>
            <a class="reset-button" href="users.php">Reset</a>
        </form>

        <section class="user-table-wrap">
            <div class="table-heading">
                <h2>Registered Accounts</h2>
                <span><?= count($users) ?> result(s)</span>
            </div>
            <table class="user-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Role</th>
                        <th>Account Status</th>
                        <th>Date Registered</th>
                        <th>Manage Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$users): ?>
                    <tr><td class="empty-users" colspan="5">No user accounts found.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td>
                                <div class="user-name"><?= h($user["full_name"]) ?></div>
                                <div class="user-email"><?= h($user["email"]) ?></div>
                                <?php if (!empty($user["employee_number"])): ?>
                                    <div class="user-email">Employee No. <?= h($user["employee_number"]) ?></div>
                                <?php endif; ?>
                                <div class="user-email">ID: <?= (int)$user["user_id"] ?></div>
                            </td>
                            <td><span class="role-label"><?= h($user["role"]) ?></span></td>
                            <td><span class="account-status <?= h(statusClass($user["account_status"])) ?>"><?= h($user["account_status"]) ?></span></td>
                            <td><?= h(date("M d, Y", strtotime($user["created_at"]))) ?></td>
                            <td>
                                <?php if ((int)$user["user_id"] === $adminId): ?>
                                    <span class="self-account-note">Your account — protected</span>
                                <?php else: ?>
                                    <form class="status-form" method="POST" action="users.php">
                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_token"]) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int)$user["user_id"] ?>">
                                        <select name="account_status" aria-label="New account status for user <?= (int)$user["user_id"] ?>">
                                            <?php foreach ($allowedStatuses as $status): ?>
                                                <option value="<?= h($status) ?>" <?= $user["account_status"] === $status ? "selected" : "" ?>><?= h(ucfirst($status)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="save-status" type="submit">Save</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </section>
    </main>
</div>
</body>
</html>
