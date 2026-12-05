<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function h($value): string {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

$adminId = (int)$_SESSION["user_id"];
$policyStatuses = ["active", "lapsed", "expired", "matured", "cancelled"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function policyRedirect(string $type, string $message): void {
    $_SESSION["policies_flash"] = ["type" => $type, "message" => $message];
    header("Location: policies.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (!is_string($token) || !hash_equals($_SESSION["csrf_token"], $token)) {
        policyRedirect("error", "Your session token is invalid. Please try again.");
    }

    if (($_POST["action"] ?? "") !== "update_status") {
        policyRedirect("error", "Invalid request.");
    }

    $policyId = filter_input(INPUT_POST, "policy_id", FILTER_VALIDATE_INT);
    $newStatus = $_POST["policy_status"] ?? "";

    if (!$policyId || !in_array($newStatus, $policyStatuses, true)) {
        policyRedirect("error", "Please select a valid policy and status.");
    }

    try {
        $check = $pdo->prepare("
            SELECT policy_id, policy_number, policy_status
            FROM policies
            WHERE policy_id = ?
        ");
        $check->execute([$policyId]);
        $policy = $check->fetch();

        if (!$policy) {
            policyRedirect("error", "Policy not found.");
        }

        $oldStatus = $policy["policy_status"];

        if ($oldStatus === $newStatus) {
            policyRedirect("info", "The policy already has that status.");
        }

        $update = $pdo->prepare("
            UPDATE policies
            SET policy_status = ?
            WHERE policy_id = ?
        ");
        $update->execute([$newStatus, $policyId]);

        $description = "Changed policy {$policy['policy_number']} status from {$oldStatus} to {$newStatus}.";
        $log = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description)
            VALUES (?, ?, ?)
        ");
        $log->execute([$adminId, "Updated Policy Status", $description]);

        policyRedirect("success", "Policy status updated successfully.");
    } catch (PDOException $e) {
        error_log("Admin policy status update failed: " . $e->getMessage());
        policyRedirect("error", "Unable to update the policy status right now.");
    }
}

$flash = $_SESSION["policies_flash"] ?? null;
unset($_SESSION["policies_flash"]);

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";
if (!in_array($statusFilter, $policyStatuses, true)) {
    $statusFilter = "";
}

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(
        p.policy_number LIKE ?
        OR ap.application_number LIKE ?
        OR u.email LIKE ?
        OR CONCAT_WS(' ', c.first_name, c.middle_name, c.last_name) LIKE ?
        OR ip.plan_name LIKE ?
        OR CAST(p.policy_id AS CHAR) LIKE ?
    )";
    $term = "%" . $search . "%";
    array_push($params, $term, $term, $term, $term, $term, $term);
}

if ($statusFilter !== "") {
    $where[] = "p.policy_status = ?";
    $params[] = $statusFilter;
}

$sql = "
    SELECT
        p.policy_id,
        p.policy_number,
        p.application_id,
        p.policy_status,
        p.coverage_amount,
        p.premium_amount,
        p.payment_frequency,
        p.effective_date,
        p.maturity_date,
        p.created_at,
        ap.application_number,
        c.first_name,
        c.middle_name,
        c.last_name,
        u.email AS customer_email,
        ip.plan_name
    FROM policies p
    INNER JOIN applications ap ON ap.application_id = p.application_id
    INNER JOIN customers c ON c.customer_id = ap.customer_id
    INNER JOIN users u ON u.user_id = c.user_id
    INNER JOIN insurance_plans ip ON ip.plan_id = ap.plan_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY p.created_at DESC, p.policy_id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $policies = $stmt->fetchAll();

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_policies,
            SUM(policy_status = 'active') AS active_policies,
            SUM(policy_status = 'lapsed') AS lapsed_policies,
            SUM(policy_status = 'expired') AS expired_policies,
            SUM(policy_status = 'cancelled') AS cancelled_policies
        FROM policies
    ")->fetch();
} catch (PDOException $e) {
    error_log("Admin policies page query failed: " . $e->getMessage());
    $policies = [];
    $stats = [
        "total_policies" => 0,
        "active_policies" => 0,
        "lapsed_policies" => 0,
        "expired_policies" => 0,
        "cancelled_policies" => 0
    ];
    $pageError = "Unable to load policies. Please refresh the page.";
}

$viewId = filter_input(INPUT_GET, "view", FILTER_VALIDATE_INT);
$viewPolicy = null;

if ($viewId) {
    try {
        $detailStmt = $pdo->prepare("
            SELECT
                p.*,
                ap.application_number,
                ap.application_status,
                c.first_name,
                c.middle_name,
                c.last_name,
                c.birth_date,
                c.gender,
                c.phone,
                c.address,
                c.occupation,
                u.email AS customer_email,
                ip.plan_name
            FROM policies p
            INNER JOIN applications ap ON ap.application_id = p.application_id
            INNER JOIN customers c ON c.customer_id = ap.customer_id
            INNER JOIN users u ON u.user_id = c.user_id
            INNER JOIN insurance_plans ip ON ip.plan_id = ap.plan_id
            WHERE p.policy_id = ?
        ");
        $detailStmt->execute([$viewId]);
        $viewPolicy = $detailStmt->fetch() ?: null;
    } catch (PDOException $e) {
        error_log("Admin policy detail query failed: " . $e->getMessage());
        $detailError = "Unable to load the policy details.";
    }
}

function policyStatusClass(string $status): string {
    return match ($status) {
        "active" => "active",
        "lapsed" => "lapsed",
        "expired" => "expired",
        "matured" => "matured",
        "cancelled" => "cancelled",
        default => ""
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Policy Management | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content{padding:32px;min-width:0}
        .page-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
        .page-heading h1{margin:0 0 7px;color:#202B27;font-size:28px}
        .page-heading p{margin:0;color:#78827D}
        .policy-stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:13px;margin-bottom:22px}
        .policy-stat,.policy-table-wrap,.detail-card{background:#fff;border:1px solid #E6EBE7;border-radius:14px}
        .policy-stat{padding:17px}
        .policy-stat span{display:block;color:#78827D;font-size:12px;margin-bottom:8px}
        .policy-stat strong{display:block;color:#202B27;font-size:24px}
        .flash-message{padding:13px 16px;border-radius:9px;margin-bottom:18px;font-size:14px}
        .flash-success{background:#E8F5EC;color:#276B3D}.flash-error{background:#FBE9E7;color:#A33B32}.flash-info{background:#EEF3F1;color:#40584E}
        .policy-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#fff;border:1px solid #E6EBE7;border-radius:14px;padding:15px;margin-bottom:18px}
        .policy-toolbar input,.policy-toolbar select{min-height:41px;border:1px solid #DCE3DE;border-radius:8px;padding:0 12px;background:#fff;color:#202B27;font:inherit}
        .policy-toolbar input{flex:1 1 250px}
        .primary-button,.secondary-button{display:inline-flex;align-items:center;justify-content:center;min-height:41px;padding:0 16px;border-radius:8px;font-weight:650;text-decoration:none;cursor:pointer}
        .primary-button{border:0;background:#24594E;color:#fff}.secondary-button{border:1px solid #DCE3DE;background:#fff;color:#43534B}
        .policy-table-wrap{overflow:hidden}
        .table-heading{padding:18px 21px;border-bottom:1px solid #E6EBE7;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .table-heading h2{margin:0;font-size:17px;color:#202B27}.table-heading span{font-size:13px;color:#78827D}
        .policy-table{width:100%;border-collapse:collapse}
        .policy-table th{background:#F7F8F6;color:#78827D;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;padding:13px 14px;white-space:nowrap}
        .policy-table td{padding:15px 14px;border-top:1px solid #EDF0ED;color:#43534B;font-size:13px;vertical-align:middle}
        .policy-number{font-weight:700;color:#202B27;margin-bottom:4px}
        .secondary-text{color:#78827D;font-size:12px;line-height:1.5}
        .status-badge{display:inline-flex;align-items:center;justify-content:center;min-height:26px;padding:0 10px;border-radius:20px;font-size:12px;font-weight:700;line-height:1;text-transform:capitalize;white-space:nowrap}
        .status-badge.active{background:#E5F3E9;color:#287344}.status-badge.lapsed{background:#FFF3D9;color:#946200}.status-badge.expired,.status-badge.cancelled{background:#FBE9E7;color:#A33B32}.status-badge.matured{background:#E8F0FA;color:#315F91}
        .table-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
        .view-button{display:inline-flex;align-items:center;justify-content:center;min-height:33px;padding:0 11px;border-radius:7px;background:#EAF3EF;border:1px solid #D5E6DE;color:#24594E;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap}
        .status-form{display:flex;align-items:center;gap:6px;min-width:190px}
        .status-form select{min-height:34px;max-width:125px;border:1px solid #DCE3DE;border-radius:7px;padding:0 7px;background:#fff;color:#43534B;font:inherit;font-size:12px}
        .save-button{min-height:34px;padding:0 10px;border:0;border-radius:7px;background:#24594E;color:#fff;font-size:12px;font-weight:700;cursor:pointer}
        .empty-row{text-align:center;padding:38px 15px!important;color:#78827D!important}
        .detail-card{padding:22px;margin-bottom:20px}
        .detail-header{display:flex;justify-content:space-between;align-items:flex-start;gap:15px;margin-bottom:18px}
        .detail-header h2{margin:0 0 6px;color:#202B27;font-size:19px}
        .detail-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px}
        .detail-item span{display:block;color:#78827D;font-size:12px;margin-bottom:5px}
        .detail-item strong{color:#202B27;font-size:14px;font-weight:650;overflow-wrap:anywhere}
        .back-link{color:#24594E;font-weight:650;text-decoration:none}
        @media(max-width:1200px){.policy-stats{grid-template-columns:repeat(3,minmax(0,1fr))}.policy-table-wrap{overflow-x:auto}.policy-table{min-width:1050px}}
        @media(max-width:700px){.admin-content{padding:20px 14px}.page-heading h1{font-size:23px}.policy-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.policy-stat{padding:14px}.policy-stat strong{font-size:21px}.policy-toolbar{align-items:stretch}.policy-toolbar input,.policy-toolbar select,.policy-toolbar button,.policy-toolbar a{width:100%}.detail-card{padding:17px}.detail-grid{grid-template-columns:1fr 1fr}}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>Policy Management</h1>
                <p>Monitor issued insurance policies and maintain their current status.</p>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="flash-message flash-<?= h($flash["type"]) ?>"><?= h($flash["message"]) ?></div>
        <?php endif; ?>
        <?php if (isset($pageError)): ?>
            <div class="flash-message flash-error"><?= h($pageError) ?></div>
        <?php endif; ?>
        <?php if (isset($detailError)): ?>
            <div class="flash-message flash-error"><?= h($detailError) ?></div>
        <?php endif; ?>

        <section class="policy-stats">
            <div class="policy-stat"><span>Total Policies</span><strong><?= (int)$stats["total_policies"] ?></strong></div>
            <div class="policy-stat"><span>Active</span><strong><?= (int)$stats["active_policies"] ?></strong></div>
            <div class="policy-stat"><span>Lapsed</span><strong><?= (int)$stats["lapsed_policies"] ?></strong></div>
            <div class="policy-stat"><span>Expired</span><strong><?= (int)$stats["expired_policies"] ?></strong></div>
            <div class="policy-stat"><span>Cancelled</span><strong><?= (int)$stats["cancelled_policies"] ?></strong></div>
        </section>

        <?php if ($viewId): ?>
            <section class="detail-card">
                <div class="detail-header">
                    <div>
                        <h2>Policy Details</h2>
                        <?php if ($viewPolicy): ?>
                            <div class="secondary-text"><?= h($viewPolicy["policy_number"]) ?></div>
                        <?php endif; ?>
                    </div>
                    <a class="back-link" href="policies.php">← Back to Policies</a>
                </div>

                <?php if (!$viewPolicy): ?>
                    <p class="secondary-text">The requested policy could not be found.</p>
                <?php else: ?>
                    <div class="detail-grid">
                        <div class="detail-item"><span>Policy Number</span><strong><?= h($viewPolicy["policy_number"]) ?></strong></div>
                        <div class="detail-item"><span>Customer Name</span><strong><?= h(trim($viewPolicy["first_name"] . " " . ($viewPolicy["middle_name"] ?? "") . " " . $viewPolicy["last_name"])) ?></strong></div>
                        <div class="detail-item"><span>Customer Email</span><strong><?= h($viewPolicy["customer_email"]) ?></strong></div>
                        <div class="detail-item"><span>Phone</span><strong><?= h($viewPolicy["phone"]) ?></strong></div>
                        <div class="detail-item"><span>Insurance Plan</span><strong><?= h($viewPolicy["plan_name"]) ?></strong></div>
                        <div class="detail-item"><span>Application Number</span><strong><?= h($viewPolicy["application_number"]) ?></strong></div>
                        <div class="detail-item"><span>Coverage Amount</span><strong>₱<?= number_format((float)$viewPolicy["coverage_amount"], 2) ?></strong></div>
                        <div class="detail-item"><span>Premium Amount</span><strong>₱<?= number_format((float)$viewPolicy["premium_amount"], 2) ?> / <?= h($viewPolicy["payment_frequency"]) ?></strong></div>
                        <div class="detail-item"><span>Policy Status</span><strong><span class="status-badge <?= h(policyStatusClass($viewPolicy["policy_status"])) ?>"><?= h(ucfirst($viewPolicy["policy_status"])) ?></span></strong></div>
                        <div class="detail-item"><span>Effective Date</span><strong><?= h($viewPolicy["effective_date"]) ?></strong></div>
                        <div class="detail-item"><span>Maturity Date</span><strong><?= h($viewPolicy["maturity_date"] ?: "Not specified") ?></strong></div>
                        <div class="detail-item"><span>Policy Created</span><strong><?= h($viewPolicy["created_at"] ? date("M d, Y g:i A", strtotime($viewPolicy["created_at"])) : "—") ?></strong></div>
                        <div class="detail-item"><span>Birth Date</span><strong><?= h($viewPolicy["birth_date"]) ?></strong></div>
                        <div class="detail-item"><span>Gender</span><strong><?= h($viewPolicy["gender"]) ?></strong></div>
                        <div class="detail-item"><span>Occupation</span><strong><?= h($viewPolicy["occupation"]) ?></strong></div>
                        <div class="detail-item"><span>Address</span><strong><?= h($viewPolicy["address"]) ?></strong></div>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <form class="policy-toolbar" method="GET" action="policies.php">
            <input type="search" name="search" value="<?= h($search) ?>" placeholder="Search policy no., customer, email, plan or ID">
            <select name="status" aria-label="Filter by policy status">
                <option value="">All statuses</option>
                <?php foreach ($policyStatuses as $status): ?>
                    <option value="<?= h($status) ?>" <?= $statusFilter === $status ? "selected" : "" ?>><?= h(ucfirst($status)) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="primary-button" type="submit">Apply Filters</button>
            <a class="secondary-button" href="policies.php">Reset</a>
        </form>

        <section class="policy-table-wrap">
            <div class="table-heading">
                <h2>All Policies</h2>
                <span><?= count($policies) ?> result(s)</span>
            </div>
            <table class="policy-table">
                <thead>
                    <tr>
                        <th>Policy</th>
                        <th>Customer</th>
                        <th>Insurance Plan</th>
                        <th>Coverage</th>
                        <th>Premium</th>
                        <th>Status</th>
                        <th>Effective Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$policies): ?>
                    <tr><td colspan="8" class="empty-row">No policies found.</td></tr>
                <?php else: ?>
                    <?php foreach ($policies as $policy): ?>
                        <?php $customerName = trim($policy["first_name"] . " " . ($policy["middle_name"] ?? "") . " " . $policy["last_name"]); ?>
                        <tr>
                            <td>
                                <div class="policy-number"><?= h($policy["policy_number"]) ?></div>
                                <div class="secondary-text">ID: <?= (int)$policy["policy_id"] ?></div>
                            </td>
                            <td>
                                <div class="policy-number"><?= h($customerName) ?></div>
                                <div class="secondary-text"><?= h($policy["customer_email"]) ?></div>
                            </td>
                            <td><?= h($policy["plan_name"]) ?></td>
                            <td>₱<?= number_format((float)$policy["coverage_amount"], 2) ?></td>
                            <td>₱<?= number_format((float)$policy["premium_amount"], 2) ?><div class="secondary-text"><?= h($policy["payment_frequency"]) ?></div></td>
                            <td><span class="status-badge <?= h(policyStatusClass($policy["policy_status"])) ?>"><?= h(ucfirst($policy["policy_status"])) ?></span></td>
                            <td><?= h($policy["effective_date"]) ?></td>
                            <td>
                                <div class="table-actions">
                                    <a class="view-button" href="policies.php?view=<?= (int)$policy["policy_id"] ?>">View</a>
                                    <form class="status-form" method="POST" action="policies.php">
                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_token"]) ?>">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="policy_id" value="<?= (int)$policy["policy_id"] ?>">
                                        <select name="policy_status" aria-label="Change status for <?= h($policy["policy_number"]) ?>">
                                            <?php foreach ($policyStatuses as $status): ?>
                                                <option value="<?= h($status) ?>" <?= $policy["policy_status"] === $status ? "selected" : "" ?>><?= h(ucfirst($status)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="save-button" type="submit">Save</button>
                                    </form>
                                </div>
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
