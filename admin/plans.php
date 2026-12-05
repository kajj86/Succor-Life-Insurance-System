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
$frequencies = ["monthly", "quarterly", "semiannual", "annual"];
$statuses = ["active", "inactive"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function redirectWithMessage(string $type, string $message): void {
    $_SESSION["plans_flash"] = ["type" => $type, "message" => $message];
    header("Location: plans.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (!is_string($token) || !hash_equals($_SESSION["csrf_token"], $token)) {
        redirectWithMessage("error", "Your session token is invalid. Please try again.");
    }

    $action = $_POST["action"] ?? "";

    try {
        if ($action === "save") {
            $planId = filter_input(INPUT_POST, "plan_id", FILTER_VALIDATE_INT);
            $planName = trim($_POST["plan_name"] ?? "");
            $description = trim($_POST["description"] ?? "");
            $coverageRaw = trim($_POST["coverage_amount"] ?? "");
            $premiumRaw = trim($_POST["premium_amount"] ?? "");
            $frequency = $_POST["payment_frequency"] ?? "";
            $minimumAgeRaw = trim($_POST["minimum_age"] ?? "");
            $maximumAgeRaw = trim($_POST["maximum_age"] ?? "");
            $status = $_POST["plan_status"] ?? "active";

            $errors = [];

            if ($planName === "" || mb_strlen($planName) > 150) {
                $errors[] = "Plan name is required and must not exceed 150 characters.";
            }
            if (mb_strlen($description) > 2000) {
                $errors[] = "Description must not exceed 2,000 characters.";
            }
            if (!is_numeric($coverageRaw) || (float)$coverageRaw <= 0 || (float)$coverageRaw > 9999999999.99) {
                $errors[] = "Enter a valid coverage amount greater than zero.";
            }
            if (!is_numeric($premiumRaw) || (float)$premiumRaw <= 0 || (float)$premiumRaw > 9999999999.99) {
                $errors[] = "Enter a valid premium amount greater than zero.";
            }
            if (!in_array($frequency, $frequencies, true)) {
                $errors[] = "Select a valid payment frequency.";
            }
            if (filter_var($minimumAgeRaw, FILTER_VALIDATE_INT) === false ||
                filter_var($maximumAgeRaw, FILTER_VALIDATE_INT) === false ||
                (int)$minimumAgeRaw < 18 ||
                (int)$maximumAgeRaw > 100 ||
                (int)$minimumAgeRaw > (int)$maximumAgeRaw) {
                $errors[] = "Enter valid age limits (18–100), with minimum age not greater than maximum age.";
            }
            if (!in_array($status, $statuses, true)) {
                $errors[] = "Select a valid plan status.";
            }

            if ($errors) {
                redirectWithMessage("error", implode(" ", $errors));
            }

            if ($planId) {
                $stmt = $pdo->prepare("
                    UPDATE insurance_plans
                    SET plan_name = ?, description = ?, coverage_amount = ?,
                        premium_amount = ?, payment_frequency = ?, minimum_age = ?,
                        maximum_age = ?, plan_status = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE plan_id = ?
                ");
                $stmt->execute([
                    $planName, $description, $coverageRaw, $premiumRaw,
                    $frequency, (int)$minimumAgeRaw, (int)$maximumAgeRaw,
                    $status, $planId
                ]);
                $logDescription = "Updated insurance plan ID {$planId}.";
                $successMessage = "Insurance plan updated successfully.";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO insurance_plans
                        (plan_name, description, coverage_amount, premium_amount,
                         payment_frequency, minimum_age, maximum_age, plan_status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $planName, $description, $coverageRaw, $premiumRaw,
                    $frequency, (int)$minimumAgeRaw, (int)$maximumAgeRaw, $status
                ]);
                $newPlanId = (int)$pdo->lastInsertId();
                $logDescription = "Created insurance plan ID {$newPlanId}.";
                $successMessage = "New insurance plan created successfully.";
            }

            $log = $pdo->prepare("
                INSERT INTO activity_logs (user_id, action, description)
                VALUES (?, ?, ?)
            ");
            $log->execute([$adminId, "Managed Insurance Plan", $logDescription]);

            redirectWithMessage("success", $successMessage);
        }

        if ($action === "toggle_status") {
            $planId = filter_input(INPUT_POST, "plan_id", FILTER_VALIDATE_INT);
            $newStatus = $_POST["plan_status"] ?? "";

            if (!$planId || !in_array($newStatus, $statuses, true)) {
                redirectWithMessage("error", "Invalid plan or status.");
            }

            $stmt = $pdo->prepare("
                UPDATE insurance_plans
                SET plan_status = ?, updated_at = CURRENT_TIMESTAMP
                WHERE plan_id = ?
            ");
            $stmt->execute([$newStatus, $planId]);

            if ($stmt->rowCount() > 0) {
                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, action, description)
                    VALUES (?, ?, ?)
                ");
                $log->execute([
                    $adminId,
                    "Changed Insurance Plan Status",
                    "Changed insurance plan ID {$planId} status to {$newStatus}."
                ]);
                redirectWithMessage("success", "Plan status updated successfully.");
            }

            redirectWithMessage("info", "No changes were made. The plan may already have that status.");
        }

        redirectWithMessage("error", "Invalid action.");
    } catch (PDOException $e) {
        error_log("Admin plan operation failed: " . $e->getMessage());
        redirectWithMessage("error", "Unable to save the insurance plan. Please check the details and try again.");
    }
}

$flash = $_SESSION["plans_flash"] ?? null;
unset($_SESSION["plans_flash"]);

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";
if (!in_array($statusFilter, $statuses, true)) {
    $statusFilter = "";
}

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(plan_name LIKE ? OR description LIKE ? OR CAST(plan_id AS CHAR) LIKE ?)";
    $term = "%" . $search . "%";
    array_push($params, $term, $term, $term);
}
if ($statusFilter !== "") {
    $where[] = "plan_status = ?";
    $params[] = $statusFilter;
}

$sql = "SELECT * FROM insurance_plans";
if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY created_at DESC, plan_id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $plans = $stmt->fetchAll();

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_plans,
            SUM(plan_status = 'active') AS active_plans,
            SUM(plan_status = 'inactive') AS inactive_plans
        FROM insurance_plans
    ")->fetch();
} catch (PDOException $e) {
    error_log("Admin plans page query failed: " . $e->getMessage());
    $plans = [];
    $stats = ["total_plans" => 0, "active_plans" => 0, "inactive_plans" => 0];
    $pageError = "Unable to load insurance plans. Please refresh the page.";
}

$editPlan = null;
$editId = filter_input(INPUT_GET, "edit", FILTER_VALIDATE_INT);
if ($editId) {
    try {
        $editStmt = $pdo->prepare("SELECT * FROM insurance_plans WHERE plan_id = ?");
        $editStmt->execute([$editId]);
        $editPlan = $editStmt->fetch() ?: null;
    } catch (PDOException $e) {
        error_log("Admin plan edit lookup failed: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Insurance Plans | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content{padding:32px;min-width:0}
        .page-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
        .page-heading h1{margin:0 0 7px;color:#202B27;font-size:28px}
        .page-heading p{margin:0;color:#78827D}
        .plan-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin-bottom:23px}
        .plan-stat,.plan-form-card,.plans-table-wrap{background:#fff;border:1px solid #E6EBE7;border-radius:14px}
        .plan-stat{padding:19px}
        .plan-stat span{display:block;color:#78827D;font-size:13px;margin-bottom:8px}
        .plan-stat strong{font-size:25px;color:#202B27}
        .plan-form-card{padding:22px;margin-bottom:22px}
        .section-title{margin:0 0 18px;color:#202B27;font-size:18px}
        .plan-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
        .form-field{display:flex;flex-direction:column;gap:7px}
        .form-field.full{grid-column:1/-1}
        .form-field label{font-size:13px;font-weight:650;color:#43534B}
        .form-field input,.form-field select,.form-field textarea{width:100%;box-sizing:border-box;border:1px solid #DCE3DE;border-radius:8px;padding:11px 12px;color:#202B27;background:#fff;font:inherit}
        .form-field textarea{min-height:85px;resize:vertical}
        .form-actions{display:flex;gap:10px;margin-top:18px;flex-wrap:wrap}
        .primary-button,.secondary-button{display:inline-flex;align-items:center;justify-content:center;min-height:41px;padding:0 17px;border-radius:8px;font-weight:650;text-decoration:none;cursor:pointer}
        .primary-button{border:0;background:#24594E;color:#fff}
        .secondary-button{border:1px solid #DCE3DE;background:#fff;color:#43534B}
        .flash-message{padding:13px 16px;border-radius:9px;margin-bottom:18px;font-size:14px}
        .flash-success{background:#E8F5EC;color:#276B3D}.flash-error{background:#FBE9E7;color:#A33B32}.flash-info{background:#EEF3F1;color:#40584E}
        .plans-table-wrap{overflow:hidden}
        .table-heading{padding:18px 21px;border-bottom:1px solid #E6EBE7;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .table-heading h2{margin:0;font-size:17px;color:#202B27}
        .table-heading span{font-size:13px;color:#78827D}
        .plans-table{width:100%;border-collapse:collapse}
        .plans-table th{background:#F7F8F6;color:#78827D;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;padding:13px 15px;white-space:nowrap}
        .plans-table td{padding:15px;border-top:1px solid #EDF0ED;color:#43534B;font-size:13px;vertical-align:middle}
        .plan-name{font-weight:700;color:#202B27;margin-bottom:4px}
        .plan-description{color:#78827D;max-width:270px;line-height:1.45}
        .plan-status{display:inline-block;padding:5px 9px;border-radius:20px;font-size:12px;font-weight:650;text-transform:capitalize}
        .plan-status.active{background:#E5F3E9;color:#287344}.plan-status.inactive{background:#F0F1EF;color:#66716B}
        .table-actions{
            display:flex;
            align-items:center;
            justify-content:flex-start;
            gap:8px;
            flex-wrap:nowrap;
            min-width:150px;
        }
        .action-button{
            display:inline-flex;
            align-items:center;
            justify-content:center;
            min-height:34px;
            padding:0 12px;
            border-radius:7px;
            font:inherit;
            font-size:12px;
            font-weight:700;
            line-height:1;
            text-decoration:none;
            white-space:nowrap;
            cursor:pointer;
            transition:background .18s ease, border-color .18s ease, color .18s ease;
        }
        .edit-link{
            color:#24594E;
            background:#EAF3EF;
            border:1px solid #D5E6DE;
        }
        .edit-link:hover{background:#DCEBE4;border-color:#BDD7CA}
        .status-action{
            color:#A33B32;
            background:#FCEFED;
            border:1px solid #F3D6D2;
        }
        .status-action:hover{background:#F8E1DD;border-color:#EFC2BC}
        .status-action.activate{
            color:#287344;
            background:#E8F5EC;
            border-color:#CFE8D6;
        }
        .status-action.activate:hover{background:#D9EEDF;border-color:#B9DCC4}
        .inline-status-form{display:inline-flex;margin:0}
        .action-button:focus-visible{outline:3px solid rgba(36,89,78,.22);outline-offset:2px}
        @media(max-width:1050px){
            .table-actions{gap:7px}
            .action-button{padding:0 10px}
        }
        @media(max-width:650px){
            .table-actions{min-width:145px}
        }
        .empty-row{text-align:center;padding:38px 15px!important;color:#78827D!important}
        @media(max-width:1050px){.plans-table-wrap{overflow-x:auto}.plans-table{min-width:900px}}
        @media(max-width:650px){.admin-content{padding:20px 14px}.page-heading h1{font-size:23px}.plan-stats{gap:9px}.plan-stat{padding:14px}.plan-stat strong{font-size:21px}.plan-form-card{padding:17px}.plan-form-grid{grid-template-columns:1fr}.form-field.full{grid-column:auto}}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>Insurance Plans</h1>
                <p>Create and manage the life insurance products offered by Succor.</p>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="flash-message flash-<?= h($flash["type"]) ?>"><?= h($flash["message"]) ?></div>
        <?php endif; ?>
        <?php if (isset($pageError)): ?>
            <div class="flash-message flash-error"><?= h($pageError) ?></div>
        <?php endif; ?>

        <section class="plan-stats">
            <div class="plan-stat"><span>Total Plans</span><strong><?= (int)$stats["total_plans"] ?></strong></div>
            <div class="plan-stat"><span>Active Plans</span><strong><?= (int)$stats["active_plans"] ?></strong></div>
            <div class="plan-stat"><span>Inactive Plans</span><strong><?= (int)$stats["inactive_plans"] ?></strong></div>
        </section>

        <section class="plan-form-card" id="plan-form">
            <h2 class="section-title"><?= $editPlan ? "Edit Insurance Plan" : "Add New Insurance Plan" ?></h2>
            <form method="POST" action="plans.php<?= $editPlan ? "?edit=" . (int)$editPlan["plan_id"] : "" ?>">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_token"]) ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editPlan): ?>
                    <input type="hidden" name="plan_id" value="<?= (int)$editPlan["plan_id"] ?>">
                <?php endif; ?>

                <div class="plan-form-grid">
                    <div class="form-field full">
                        <label for="plan_name">Plan Name</label>
                        <input id="plan_name" name="plan_name" type="text" maxlength="150" required value="<?= h($editPlan["plan_name"] ?? "") ?>" placeholder="e.g. Succor Family Protection">
                    </div>
                    <div class="form-field full">
                        <label for="description">Description</label>
                        <textarea id="description" name="description" maxlength="2000" placeholder="Describe the plan's main benefits and coverage."><?= h($editPlan["description"] ?? "") ?></textarea>
                    </div>
                    <div class="form-field">
                        <label for="coverage_amount">Coverage Amount (₱)</label>
                        <input id="coverage_amount" name="coverage_amount" type="number" min="0.01" step="0.01" required value="<?= h($editPlan["coverage_amount"] ?? "") ?>" placeholder="500000">
                    </div>
                    <div class="form-field">
                        <label for="premium_amount">Premium Amount (₱)</label>
                        <input id="premium_amount" name="premium_amount" type="number" min="0.01" step="0.01" required value="<?= h($editPlan["premium_amount"] ?? "") ?>" placeholder="850">
                    </div>
                    <div class="form-field">
                        <label for="payment_frequency">Payment Frequency</label>
                        <select id="payment_frequency" name="payment_frequency" required>
                            <option value="">Select frequency</option>
                            <?php foreach ($frequencies as $frequency): ?>
                                <option value="<?= h($frequency) ?>" <?= ($editPlan["payment_frequency"] ?? "") === $frequency ? "selected" : "" ?>><?= h(ucfirst($frequency)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="plan_status">Plan Status</label>
                        <select id="plan_status" name="plan_status" required>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= h($status) ?>" <?= ($editPlan["plan_status"] ?? "active") === $status ? "selected" : "" ?>><?= h(ucfirst($status)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="minimum_age">Minimum Eligible Age</label>
                        <input id="minimum_age" name="minimum_age" type="number" min="18" max="100" required value="<?= h($editPlan["minimum_age"] ?? "18") ?>">
                    </div>
                    <div class="form-field">
                        <label for="maximum_age">Maximum Eligible Age</label>
                        <input id="maximum_age" name="maximum_age" type="number" min="18" max="100" required value="<?= h($editPlan["maximum_age"] ?? "60") ?>">
                    </div>
                </div>
                <div class="form-actions">
                    <button class="primary-button" type="submit"><?= $editPlan ? "Save Changes" : "Create Plan" ?></button>
                    <?php if ($editPlan): ?>
                        <a class="secondary-button" href="plans.php">Cancel Edit</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <form class="user-toolbar" method="GET" action="plans.php" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#fff;border:1px solid #E6EBE7;border-radius:14px;padding:15px;margin-bottom:18px">
            <input type="search" name="search" value="<?= h($search) ?>" placeholder="Search plan name, description or ID" style="flex:1 1 230px;min-height:41px;border:1px solid #DCE3DE;border-radius:8px;padding:0 12px">
            <select name="status" style="min-height:41px;border:1px solid #DCE3DE;border-radius:8px;padding:0 12px;background:#fff">
                <option value="">All statuses</option>
                <option value="active" <?= $statusFilter === "active" ? "selected" : "" ?>>Active</option>
                <option value="inactive" <?= $statusFilter === "inactive" ? "selected" : "" ?>>Inactive</option>
            </select>
            <button class="primary-button" type="submit">Apply Filters</button>
            <a class="secondary-button" href="plans.php">Reset</a>
        </form>

        <section class="plans-table-wrap">
            <div class="table-heading">
                <h2>All Insurance Plans</h2>
                <span><?= count($plans) ?> result(s)</span>
            </div>
            <table class="plans-table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th>Coverage</th>
                        <th>Premium</th>
                        <th>Frequency</th>
                        <th>Eligible Age</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$plans): ?>
                    <tr><td colspan="7" class="empty-row">No insurance plans found.</td></tr>
                <?php else: ?>
                    <?php foreach ($plans as $plan): ?>
                        <tr>
                            <td>
                                <div class="plan-name"><?= h($plan["plan_name"]) ?></div>
                                <div class="plan-description"><?= h($plan["description"]) ?></div>
                                <div class="plan-description">Plan ID: <?= (int)$plan["plan_id"] ?></div>
                            </td>
                            <td>₱<?= number_format((float)$plan["coverage_amount"], 2) ?></td>
                            <td>₱<?= number_format((float)$plan["premium_amount"], 2) ?></td>
                            <td><?= h(ucfirst($plan["payment_frequency"])) ?></td>
                            <td><?= (int)$plan["minimum_age"] ?>–<?= (int)$plan["maximum_age"] ?> years</td>
                            <td><span class="plan-status <?= h($plan["plan_status"]) ?>"><?= h($plan["plan_status"]) ?></span></td>
                            <td>
                                <div class="table-actions">
                                    <a class="action-button edit-link" href="plans.php?edit=<?= (int)$plan["plan_id"] ?>#plan-form">Edit</a>
                                    <form class="inline-status-form" method="POST" action="plans.php" onsubmit="return confirm('Are you sure you want to <?= $plan["plan_status"] === "active" ? "deactivate" : "activate" ?> this plan?');">
                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_token"]) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="plan_id" value="<?= (int)$plan["plan_id"] ?>">
                                        <input type="hidden" name="plan_status" value="<?= $plan["plan_status"] === "active" ? "inactive" : "active" ?>">
                                        <button class="action-button status-action <?= $plan["plan_status"] === "inactive" ? "activate" : "" ?>" type="submit"><?= $plan["plan_status"] === "active" ? "Deactivate" : "Activate" ?></button>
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
