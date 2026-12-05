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
$applicationStatuses = ["draft", "pending", "under_review", "approved", "rejected", "cancelled"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function appRedirect(string $type, string $message): void {
    $_SESSION["applications_flash"] = ["type" => $type, "message" => $message];
    header("Location: applications.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (!is_string($token) || !hash_equals($_SESSION["csrf_token"], $token)) {
        appRedirect("error", "Your session token is invalid. Please try again.");
    }

    $action = $_POST["action"] ?? "";

    if ($action === "assign_agent") {
        $applicationId = filter_input(INPUT_POST, "application_id", FILTER_VALIDATE_INT);
        $agentIdRaw = $_POST["agent_id"] ?? "";

        if (!$applicationId) {
            appRedirect("error", "Invalid application selected.");
        }

        $agentId = null;
        if ($agentIdRaw !== "") {
            $agentId = filter_var($agentIdRaw, FILTER_VALIDATE_INT);
            if (!$agentId || $agentId < 1) {
                appRedirect("error", "Please select a valid agent.");
            }
        }

        try {
            $appStmt = $pdo->prepare("
                SELECT application_id, application_status
                FROM applications
                WHERE application_id = ?
            ");
            $appStmt->execute([$applicationId]);
            $application = $appStmt->fetch();

            if (!$application) {
                appRedirect("error", "Application not found.");
            }

            if (in_array($application["application_status"], ["approved", "rejected", "cancelled"], true)) {
                appRedirect("error", "A finalized or cancelled application cannot be reassigned.");
            }

            if ($agentId !== null) {
                $agentStmt = $pdo->prepare("
                    SELECT a.agent_id
                    FROM agents a
                    INNER JOIN users u ON u.user_id = a.user_id
                    WHERE a.agent_id = ? AND u.account_status = 'active'
                ");
                $agentStmt->execute([$agentId]);
                if (!$agentStmt->fetch()) {
                    appRedirect("error", "The selected agent does not exist or is not active.");
                }
            }

            $update = $pdo->prepare("
                UPDATE applications
                SET agent_id = ?
                WHERE application_id = ?
            ");
            $update->execute([$agentId, $applicationId]);

            $description = $agentId === null
                ? "Unassigned application ID {$applicationId} from its agent."
                : "Assigned application ID {$applicationId} to agent ID {$agentId}.";

            $log = $pdo->prepare("
                INSERT INTO activity_logs (user_id, action, description)
                VALUES (?, ?, ?)
            ");
            $log->execute([$adminId, "Managed Application Assignment", $description]);

            appRedirect("success", $agentId === null
                ? "Application assignment removed successfully."
                : "Application assigned to the selected agent successfully.");
        } catch (PDOException $e) {
            error_log("Admin application assignment failed: " . $e->getMessage());
            appRedirect("error", "Unable to update the application assignment right now.");
        }
    }

    appRedirect("error", "Invalid request.");
}

$flash = $_SESSION["applications_flash"] ?? null;
unset($_SESSION["applications_flash"]);

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";
if (!in_array($statusFilter, $applicationStatuses, true)) {
    $statusFilter = "";
}

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(
        ap.application_number LIKE ?
        OR u.email LIKE ?
        OR CONCAT_WS(' ', c.first_name, c.middle_name, c.last_name) LIKE ?
        OR ip.plan_name LIKE ?
        OR CAST(ap.application_id AS CHAR) LIKE ?
    )";
    $term = "%" . $search . "%";
    array_push($params, $term, $term, $term, $term, $term);
}

if ($statusFilter !== "") {
    $where[] = "ap.application_status = ?";
    $params[] = $statusFilter;
}

$sql = "
    SELECT
        ap.application_id,
        ap.application_number,
        ap.coverage_amount,
        ap.premium_amount,
        ap.payment_frequency,
        ap.application_status,
        ap.submitted_at,
        ap.reviewed_at,
        c.customer_id,
        c.first_name,
        c.middle_name,
        c.last_name,
        u.email AS customer_email,
        ip.plan_name,
        ap.agent_id,
        ag.first_name AS agent_first_name,
        ag.last_name AS agent_last_name,
        ag.employee_number
    FROM applications ap
    INNER JOIN customers c ON c.customer_id = ap.customer_id
    INNER JOIN users u ON u.user_id = c.user_id
    INNER JOIN insurance_plans ip ON ip.plan_id = ap.plan_id
    LEFT JOIN agents ag ON ag.agent_id = ap.agent_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY ap.created_at DESC, ap.application_id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $applications = $stmt->fetchAll();

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_applications,
            SUM(application_status = 'pending') AS pending_applications,
            SUM(application_status = 'under_review') AS under_review_applications,
            SUM(application_status = 'approved') AS approved_applications,
            SUM(application_status = 'rejected') AS rejected_applications
        FROM applications
    ")->fetch();

    $agentsStmt = $pdo->query("
        SELECT a.agent_id, a.first_name, a.last_name, a.employee_number
        FROM agents a
        INNER JOIN users u ON u.user_id = a.user_id
        WHERE u.account_status = 'active'
        ORDER BY a.first_name, a.last_name
    ");
    $agents = $agentsStmt->fetchAll();
} catch (PDOException $e) {
    error_log("Admin applications page query failed: " . $e->getMessage());
    $applications = [];
    $agents = [];
    $stats = [
        "total_applications" => 0,
        "pending_applications" => 0,
        "under_review_applications" => 0,
        "approved_applications" => 0,
        "rejected_applications" => 0
    ];
    $pageError = "Unable to load applications. Please refresh the page.";
}

$viewApplication = null;
$viewBeneficiaries = [];
$viewId = filter_input(INPUT_GET, "view", FILTER_VALIDATE_INT);

if ($viewId) {
    try {
        $detailStmt = $pdo->prepare("
            SELECT
                ap.*,
                c.first_name AS customer_first_name,
                c.middle_name AS customer_middle_name,
                c.last_name AS customer_last_name,
                c.birth_date,
                c.gender,
                c.phone,
                c.address,
                c.occupation,
                u.email AS customer_email,
                ip.plan_name,
                ag.first_name AS agent_first_name,
                ag.last_name AS agent_last_name,
                ag.employee_number
            FROM applications ap
            INNER JOIN customers c ON c.customer_id = ap.customer_id
            INNER JOIN users u ON u.user_id = c.user_id
            INNER JOIN insurance_plans ip ON ip.plan_id = ap.plan_id
            LEFT JOIN agents ag ON ag.agent_id = ap.agent_id
            WHERE ap.application_id = ?
        ");
        $detailStmt->execute([$viewId]);
        $viewApplication = $detailStmt->fetch() ?: null;

        if ($viewApplication) {
            $beneficiaryStmt = $pdo->prepare("
                SELECT first_name, last_name, relationship, birth_date,
                       contact_number, allocation_percentage
                FROM beneficiaries
                WHERE application_id = ?
                ORDER BY beneficiary_id
            ");
            $beneficiaryStmt->execute([$viewId]);
            $viewBeneficiaries = $beneficiaryStmt->fetchAll();
        }
    } catch (PDOException $e) {
        error_log("Admin application detail query failed: " . $e->getMessage());
        $detailError = "Unable to load the application details.";
    }
}

function applicationStatusClass(string $status): string {
    return match ($status) {
        "approved" => "approved",
        "rejected" => "rejected",
        "pending" => "pending",
        "under_review" => "review",
        "cancelled" => "cancelled",
        "draft" => "draft",
        default => ""
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Management | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content{padding:32px;min-width:0}
        .page-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
        .page-heading h1{margin:0 0 7px;color:#202B27;font-size:28px}
        .page-heading p{margin:0;color:#78827D}
        .application-stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:13px;margin-bottom:22px}
        .application-stat,.application-table-wrap,.detail-card{background:#fff;border:1px solid #E6EBE7;border-radius:14px}
        .application-stat{padding:17px}
        .application-stat span{display:block;color:#78827D;font-size:12px;margin-bottom:8px}
        .application-stat strong{display:block;color:#202B27;font-size:24px}
        .flash-message{padding:13px 16px;border-radius:9px;margin-bottom:18px;font-size:14px}
        .flash-success{background:#E8F5EC;color:#276B3D}.flash-error{background:#FBE9E7;color:#A33B32}.flash-info{background:#EEF3F1;color:#40584E}
        .application-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#fff;border:1px solid #E6EBE7;border-radius:14px;padding:15px;margin-bottom:18px}
        .application-toolbar input,.application-toolbar select{min-height:41px;border:1px solid #DCE3DE;border-radius:8px;padding:0 12px;background:#fff;color:#202B27;font:inherit}
        .application-toolbar input{flex:1 1 250px}
        .primary-button,.secondary-button{display:inline-flex;align-items:center;justify-content:center;min-height:41px;padding:0 16px;border-radius:8px;font-weight:650;text-decoration:none;cursor:pointer}
        .primary-button{border:0;background:#24594E;color:#fff}.secondary-button{border:1px solid #DCE3DE;background:#fff;color:#43534B}
        .application-table-wrap{overflow:hidden}
        .table-heading{padding:18px 21px;border-bottom:1px solid #E6EBE7;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .table-heading h2{margin:0;font-size:17px;color:#202B27}.table-heading span{font-size:13px;color:#78827D}
        .application-table{width:100%;border-collapse:collapse}
        .application-table th{background:#F7F8F6;color:#78827D;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;padding:13px 14px;white-space:nowrap}
        .application-table td{padding:15px 14px;border-top:1px solid #EDF0ED;color:#43534B;font-size:13px;vertical-align:middle}
        .application-number{font-weight:700;color:#202B27;margin-bottom:4px}
        .secondary-text{color:#78827D;font-size:12px;line-height:1.5}
        .status-badge{display:inline-flex;align-items:center;justify-content:center;min-height:26px;padding:0 10px;border-radius:20px;font-size:12px;font-weight:700;line-height:1;text-transform:capitalize;white-space:nowrap}
        /* Keep detail-page status pills compact instead of stretching across the grid cell. */
        .detail-status-item .detail-status{display:flex;align-items:center;min-height:27px}
        .detail-status-item .status-badge{display:inline-flex!important;width:max-content!important;max-width:100%;flex:0 0 auto;padding:0 12px;min-height:27px;border:1px solid transparent;letter-spacing:.01em}
        .detail-status-item .status-badge.pending{background:#FFF4D9;color:#8B6100;border-color:#F1DFAF}
        .detail-status-item .status-badge.approved{background:#E8F4EB;color:#246B3D;border-color:#CDE5D3}
        .detail-status-item .status-badge.rejected{background:#FCECEA;color:#A33C34;border-color:#F1D0CC}
        .detail-status-item .status-badge.review{background:#EAF1FA;color:#315F91;border-color:#D4E2F3}
        .detail-status-item .status-badge.cancelled,.detail-status-item .status-badge.draft{background:#F1F3F1;color:#626E67;border-color:#E1E6E2}

        .status-badge.pending{background:#FFF3D9;color:#946200}.status-badge.review{background:#E8F0FA;color:#315F91}.status-badge.approved{background:#E5F3E9;color:#287344}.status-badge.rejected{background:#FBE9E7;color:#A33B32}.status-badge.cancelled,.status-badge.draft{background:#F0F1EF;color:#66716B}
        .table-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
        .view-button{display:inline-flex;align-items:center;justify-content:center;min-height:33px;padding:0 11px;border-radius:7px;background:#EAF3EF;border:1px solid #D5E6DE;color:#24594E;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap}
        .assignment-form{display:flex;align-items:center;gap:6px;min-width:205px}
        .assignment-form select{min-height:34px;max-width:145px;border:1px solid #DCE3DE;border-radius:7px;padding:0 7px;background:#fff;color:#43534B;font:inherit;font-size:12px}
        .assign-button{min-height:34px;padding:0 10px;border:0;border-radius:7px;background:#24594E;color:#fff;font-size:12px;font-weight:700;cursor:pointer}
        .assignment-locked{font-size:12px;color:#78827D}
        .empty-row{text-align:center;padding:38px 15px!important;color:#78827D!important}
        .detail-card{padding:22px;margin-bottom:20px}
        .detail-header{display:flex;justify-content:space-between;align-items:flex-start;gap:15px;margin-bottom:18px}
        .detail-header h2{margin:0 0 6px;color:#202B27;font-size:19px}
        .detail-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px}
        .detail-item span{display:block;color:#78827D;font-size:12px;margin-bottom:5px}
        .detail-item strong{color:#202B27;font-size:14px;font-weight:650;overflow-wrap:anywhere}
        .detail-subtitle{margin:22px 0 13px;color:#202B27;font-size:15px}
        .beneficiary-table{width:100%;border-collapse:collapse}
        .beneficiary-table th,.beneficiary-table td{text-align:left;padding:11px;border-bottom:1px solid #EDF0ED;font-size:13px}
        .beneficiary-table th{color:#78827D;font-size:11px;text-transform:uppercase}
        .back-link{color:#24594E;font-weight:650;text-decoration:none}
        @media(max-width:1200px){.application-stats{grid-template-columns:repeat(3,minmax(0,1fr))}.application-table-wrap{overflow-x:auto}.application-table{min-width:1100px}}
        @media(max-width:700px){.admin-content{padding:20px 14px}.page-heading h1{font-size:23px}.application-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.application-stat{padding:14px}.application-stat strong{font-size:21px}.application-toolbar{align-items:stretch}.application-toolbar input,.application-toolbar select,.application-toolbar button,.application-toolbar a{width:100%}.detail-card{padding:17px}.detail-grid{grid-template-columns:1fr 1fr}}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>Application Management</h1>
                <p>Monitor customer applications and assign them to active insurance agents.</p>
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

        <section class="application-stats">
            <div class="application-stat"><span>Total Applications</span><strong><?= (int)$stats["total_applications"] ?></strong></div>
            <div class="application-stat"><span>Pending</span><strong><?= (int)$stats["pending_applications"] ?></strong></div>
            <div class="application-stat"><span>Under Review</span><strong><?= (int)$stats["under_review_applications"] ?></strong></div>
            <div class="application-stat"><span>Approved</span><strong><?= (int)$stats["approved_applications"] ?></strong></div>
            <div class="application-stat"><span>Rejected</span><strong><?= (int)$stats["rejected_applications"] ?></strong></div>
        </section>

        <?php if ($viewId): ?>
            <section class="detail-card">
                <div class="detail-header">
                    <div>
                        <h2>Application Details</h2>
                        <?php if ($viewApplication): ?>
                            <div class="secondary-text"><?= h($viewApplication["application_number"]) ?></div>
                        <?php endif; ?>
                    </div>
                    <a class="back-link" href="applications.php">← Back to Applications</a>
                </div>

                <?php if (!$viewApplication): ?>
                    <p class="secondary-text">The requested application could not be found.</p>
                <?php else: ?>
                    <div class="detail-grid">
                        <div class="detail-item"><span>Customer Name</span><strong><?= h(trim($viewApplication["customer_first_name"] . " " . ($viewApplication["customer_middle_name"] ?? "") . " " . $viewApplication["customer_last_name"])) ?></strong></div>
                        <div class="detail-item"><span>Email</span><strong><?= h($viewApplication["customer_email"]) ?></strong></div>
                        <div class="detail-item"><span>Phone</span><strong><?= h($viewApplication["phone"]) ?></strong></div>
                        <div class="detail-item"><span>Insurance Plan</span><strong><?= h($viewApplication["plan_name"]) ?></strong></div>
                        <div class="detail-item"><span>Coverage Amount</span><strong>₱<?= number_format((float)$viewApplication["coverage_amount"], 2) ?></strong></div>
                        <div class="detail-item"><span>Premium Amount</span><strong>₱<?= number_format((float)$viewApplication["premium_amount"], 2) ?> / <?= h($viewApplication["payment_frequency"]) ?></strong></div>
                        <div class="detail-item detail-status-item">
                            <span>Application Status</span>
                            <div class="detail-status">
                                <span class="status-badge <?= h(applicationStatusClass($viewApplication["application_status"])) ?>"><?= h(str_replace("_", " ", $viewApplication["application_status"])) ?></span>
                            </div>
                        </div>
                        <div class="detail-item"><span>Assigned Agent</span><strong><?= $viewApplication["agent_first_name"] ? h($viewApplication["agent_first_name"] . " " . $viewApplication["agent_last_name"]) : "Not assigned" ?></strong></div>
                        <div class="detail-item"><span>Submitted At</span><strong><?= h($viewApplication["submitted_at"] ? date("M d, Y g:i A", strtotime($viewApplication["submitted_at"])) : "Not submitted") ?></strong></div>
                        <div class="detail-item"><span>Birth Date</span><strong><?= h($viewApplication["birth_date"]) ?></strong></div>
                        <div class="detail-item"><span>Gender</span><strong><?= h($viewApplication["gender"]) ?></strong></div>
                        <div class="detail-item"><span>Occupation</span><strong><?= h($viewApplication["occupation"]) ?></strong></div>
                        <div class="detail-item"><span>Address</span><strong><?= h($viewApplication["address"]) ?></strong></div>
                        <div class="detail-item"><span>Reviewed At</span><strong><?= h($viewApplication["reviewed_at"] ? date("M d, Y g:i A", strtotime($viewApplication["reviewed_at"])) : "—") ?></strong></div>
                    </div>

                    <h3 class="detail-subtitle">Beneficiary Information</h3>
                    <?php if (!$viewBeneficiaries): ?>
                        <p class="secondary-text">No beneficiary information is recorded for this application.</p>
                    <?php else: ?>
                        <div style="overflow-x:auto">
                            <table class="beneficiary-table">
                                <thead><tr><th>Name</th><th>Relationship</th><th>Birth Date</th><th>Contact</th><th>Allocation</th></tr></thead>
                                <tbody>
                                <?php foreach ($viewBeneficiaries as $beneficiary): ?>
                                    <tr>
                                        <td><?= h($beneficiary["first_name"] . " " . $beneficiary["last_name"]) ?></td>
                                        <td><?= h($beneficiary["relationship"]) ?></td>
                                        <td><?= h($beneficiary["birth_date"]) ?></td>
                                        <td><?= h($beneficiary["contact_number"]) ?></td>
                                        <td><?= number_format((float)$beneficiary["allocation_percentage"], 2) ?>%</td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <form class="application-toolbar" method="GET" action="applications.php">
            <input type="search" name="search" value="<?= h($search) ?>" placeholder="Search application no., customer, email, plan or ID">
            <select name="status" aria-label="Filter by application status">
                <option value="">All statuses</option>
                <?php foreach ($applicationStatuses as $status): ?>
                    <option value="<?= h($status) ?>" <?= $statusFilter === $status ? "selected" : "" ?>><?= h(ucwords(str_replace("_", " ", $status))) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="primary-button" type="submit">Apply Filters</button>
            <a class="secondary-button" href="applications.php">Reset</a>
        </form>

        <section class="application-table-wrap">
            <div class="table-heading">
                <h2>All Applications</h2>
                <span><?= count($applications) ?> result(s)</span>
            </div>
            <table class="application-table">
                <thead>
                    <tr>
                        <th>Application</th>
                        <th>Customer</th>
                        <th>Insurance Plan</th>
                        <th>Coverage</th>
                        <th>Status</th>
                        <th>Assigned Agent</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$applications): ?>
                    <tr><td colspan="8" class="empty-row">No applications found.</td></tr>
                <?php else: ?>
                    <?php foreach ($applications as $application): ?>
                        <?php
                        $customerName = trim($application["first_name"] . " " . ($application["middle_name"] ?? "") . " " . $application["last_name"]);
                        $agentName = $application["agent_first_name"]
                            ? $application["agent_first_name"] . " " . $application["agent_last_name"]
                            : "";
                        $canAssign = !in_array($application["application_status"], ["approved", "rejected", "cancelled"], true);
                        ?>
                        <tr>
                            <td>
                                <div class="application-number"><?= h($application["application_number"]) ?></div>
                                <div class="secondary-text">ID: <?= (int)$application["application_id"] ?></div>
                            </td>
                            <td>
                                <div class="application-number"><?= h($customerName) ?></div>
                                <div class="secondary-text"><?= h($application["customer_email"]) ?></div>
                            </td>
                            <td><?= h($application["plan_name"]) ?></td>
                            <td>₱<?= number_format((float)$application["coverage_amount"], 2) ?></td>
                            <td><span class="status-badge <?= h(applicationStatusClass($application["application_status"])) ?>"><?= h(str_replace("_", " ", $application["application_status"])) ?></span></td>
                            <td>
                                <?php if ($agentName): ?>
                                    <div class="application-number"><?= h($agentName) ?></div>
                                    <div class="secondary-text"><?= h($application["employee_number"]) ?></div>
                                <?php else: ?>
                                    <span class="secondary-text">Not assigned</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($application["submitted_at"] ? date("M d, Y", strtotime($application["submitted_at"])) : "—") ?></td>
                            <td>
                                <div class="table-actions">
                                    <a class="view-button" href="applications.php?view=<?= (int)$application["application_id"] ?>">View</a>
                                    <?php if ($canAssign): ?>
                                        <form class="assignment-form" method="POST" action="applications.php">
                                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_token"]) ?>">
                                            <input type="hidden" name="action" value="assign_agent">
                                            <input type="hidden" name="application_id" value="<?= (int)$application["application_id"] ?>">
                                            <select name="agent_id" aria-label="Assign agent for <?= h($application["application_number"]) ?>">
                                                <option value="">Unassigned</option>
                                                <?php foreach ($agents as $agent): ?>
                                                    <option value="<?= (int)$agent["agent_id"] ?>" <?= (int)$application["agent_id"] === (int)$agent["agent_id"] ? "selected" : "" ?>>
                                                        <?= h($agent["first_name"] . " " . $agent["last_name"]) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="assign-button" type="submit">Save</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="assignment-locked">Finalized</span>
                                    <?php endif; ?>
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
