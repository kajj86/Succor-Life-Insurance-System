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

function peso($amount): string {
    return "₱" . number_format((float)($amount ?? 0), 2);
}

function percentage($value, $total): float {
    return $total > 0 ? round(((float)$value / (float)$total) * 100, 1) : 0;
}

$pageError = null;

$report = [
    "users" => ["total" => 0, "customers" => 0, "agents" => 0, "admins" => 0],
    "plans" => ["total" => 0, "active" => 0, "inactive" => 0],
    "applications" => ["total" => 0, "pending" => 0, "under_review" => 0, "approved" => 0, "rejected" => 0, "cancelled" => 0, "draft" => 0],
    "policies" => ["total" => 0, "active" => 0, "lapsed" => 0, "expired" => 0, "matured" => 0, "cancelled" => 0],
    "claims" => ["total" => 0, "pending" => 0, "under_review" => 0, "approved" => 0, "rejected" => 0],
    "payments" => ["total" => 0, "paid_count" => 0, "pending_count" => 0, "failed_count" => 0, "refunded_count" => 0, "paid_amount" => 0, "all_amount" => 0]
];

$recentActivity = [];

try {
    $userStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(role = 'customer') AS customers,
            SUM(role = 'agent') AS agents,
            SUM(role = 'admin') AS admins
        FROM users
    ")->fetch();
    if ($userStats) $report["users"] = $userStats;

    $planStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(plan_status = 'active') AS active,
            SUM(plan_status = 'inactive') AS inactive
        FROM insurance_plans
    ")->fetch();
    if ($planStats) $report["plans"] = $planStats;

    $applicationStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(application_status = 'pending') AS pending,
            SUM(application_status = 'under_review') AS under_review,
            SUM(application_status = 'approved') AS approved,
            SUM(application_status = 'rejected') AS rejected,
            SUM(application_status = 'cancelled') AS cancelled,
            SUM(application_status = 'draft') AS draft
        FROM applications
    ")->fetch();
    if ($applicationStats) $report["applications"] = $applicationStats;

    $policyStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(policy_status = 'active') AS active,
            SUM(policy_status = 'lapsed') AS lapsed,
            SUM(policy_status = 'expired') AS expired,
            SUM(policy_status = 'matured') AS matured,
            SUM(policy_status = 'cancelled') AS cancelled
        FROM policies
    ")->fetch();
    if ($policyStats) $report["policies"] = $policyStats;

    $claimStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(claim_status = 'pending') AS pending,
            SUM(claim_status = 'under_review') AS under_review,
            SUM(claim_status = 'approved') AS approved,
            SUM(claim_status = 'rejected') AS rejected
        FROM claims
    ")->fetch();
    if ($claimStats) $report["claims"] = $claimStats;

    $paymentStats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(payment_status = 'paid') AS paid_count,
            SUM(payment_status = 'pending') AS pending_count,
            SUM(payment_status = 'failed') AS failed_count,
            SUM(payment_status = 'refunded') AS refunded_count,
            COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount ELSE 0 END), 0) AS paid_amount,
            COALESCE(SUM(amount), 0) AS all_amount
        FROM payments
    ")->fetch();
    if ($paymentStats) $report["payments"] = $paymentStats;

    $recentActivity = $pdo->query("
        SELECT
            al.action,
            al.description,
            al.created_at,
            u.email,
            u.role
        FROM activity_logs al
        LEFT JOIN users u ON u.user_id = al.user_id
        ORDER BY al.created_at DESC, al.log_id DESC
        LIMIT 10
    ")->fetchAll();

} catch (PDOException $e) {
    error_log("Admin reports query failed: " . $e->getMessage());
    $pageError = "Some report data could not be loaded. Please check your database tables and refresh the page.";
}

$applicationTotal = (int)$report["applications"]["total"];
$policyTotal = (int)$report["policies"]["total"];
$claimTotal = (int)$report["claims"]["total"];
$paymentTotal = (int)$report["payments"]["total"];

$applicationRows = [
    ["Pending", (int)$report["applications"]["pending"], "#C18A24"],
    ["Under Review", (int)$report["applications"]["under_review"], "#4779A8"],
    ["Approved", (int)$report["applications"]["approved"], "#39835A"],
    ["Rejected", (int)$report["applications"]["rejected"], "#B74E46"],
    ["Cancelled", (int)$report["applications"]["cancelled"], "#78827D"],
    ["Draft", (int)$report["applications"]["draft"], "#A2AAA5"]
];
$policyRows = [
    ["Active", (int)$report["policies"]["active"], "#39835A"],
    ["Lapsed", (int)$report["policies"]["lapsed"], "#C18A24"],
    ["Expired", (int)$report["policies"]["expired"], "#78827D"],
    ["Matured", (int)$report["policies"]["matured"], "#4779A8"],
    ["Cancelled", (int)$report["policies"]["cancelled"], "#B74E46"]
];
$claimRows = [
    ["Pending", (int)$report["claims"]["pending"], "#C18A24"],
    ["Under Review", (int)$report["claims"]["under_review"], "#4779A8"],
    ["Approved", (int)$report["claims"]["approved"], "#39835A"],
    ["Rejected", (int)$report["claims"]["rejected"], "#B74E46"]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content{padding:32px;min-width:0}
        .page-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
        .page-heading h1{margin:0 0 7px;color:#202B27;font-size:28px}
        .page-heading p{margin:0;color:#78827D}
        .report-section{margin-bottom:23px}
.print-report-button{display:inline-flex;align-items:center;justify-content:center;gap:9px;min-height:44px;padding:0 18px;border:1px solid #24594E;border-radius:10px;background:linear-gradient(135deg,#24594E 0%,#153C35 100%);color:#fff;font-size:13px;font-weight:700;letter-spacing:.01em;cursor:pointer;box-shadow:0 4px 10px rgba(21,60,53,.14);transition:transform .18s ease,box-shadow .18s ease,background .18s ease}.print-report-button:hover{transform:translateY(-2px);box-shadow:0 7px 16px rgba(21,60,53,.22);background:linear-gradient(135deg,#2D6B5C 0%,#1B4A40 100%)}.print-report-button:active{transform:translateY(0);box-shadow:0 2px 6px rgba(21,60,53,.16)}.print-report-button:focus-visible{outline:3px solid #A9D2BE;outline-offset:3px}.print-report-button svg{width:17px;height:17px;flex:none}
        .section-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 0 13px}
        .section-heading h2{margin:0;color:#202B27;font-size:18px}
        .section-heading span{color:#78827D;font-size:12px}
        .metric-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
        .metric-card,.report-card,.activity-card{background:#fff;border:1px solid #E6EBE7;border-radius:14px}
        .metric-card{padding:18px}
        .metric-label{color:#78827D;font-size:12px;margin-bottom:8px}
        .metric-value{font-size:27px;line-height:1.2;font-weight:750;color:#202B27}
        .metric-note{color:#78827D;font-size:12px;margin-top:7px}
        .report-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
        .report-card{padding:20px}
        .report-card h3{font-size:15px;color:#202B27;margin:0 0 17px}
        .bar-row{display:grid;grid-template-columns:105px 1fr 35px;align-items:center;gap:10px;margin:13px 0}
        .bar-label{font-size:12px;color:#536159}
        .bar-track{height:9px;border-radius:20px;background:#EEF1EF;overflow:hidden}
        .bar-fill{height:100%;border-radius:20px;min-width:0}
        .bar-value{text-align:right;font-size:12px;font-weight:700;color:#34443B}
        .mini-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:17px;padding-top:15px;border-top:1px solid #EDF0ED}
        .mini-summary span{display:block;color:#78827D;font-size:11px;margin-bottom:5px}
        .mini-summary strong{font-size:15px;color:#202B27}
        .payment-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
        .payment-box{padding:16px;background:#F7F8F6;border-radius:10px}
        .payment-box span{display:block;color:#78827D;font-size:11px;margin-bottom:7px}
        .payment-box strong{display:block;color:#202B27;font-size:18px;overflow-wrap:anywhere}
        .activity-card{overflow:hidden}
        .activity-table{width:100%;border-collapse:collapse}
        .activity-table th{background:#F7F8F6;color:#78827D;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.04em;padding:13px 15px}
        .activity-table td{padding:14px 15px;border-top:1px solid #EDF0ED;color:#43534B;font-size:13px;vertical-align:top}
        .activity-action{font-weight:700;color:#202B27}
        .activity-description{max-width:520px;line-height:1.5;overflow-wrap:anywhere}
        .role-tag{display:inline-block;padding:4px 8px;border-radius:20px;background:#EAF3EF;color:#24594E;font-size:11px;text-transform:capitalize}
        .empty-state{text-align:center;padding:30px;color:#78827D}
        .flash-message{padding:13px 16px;border-radius:9px;margin-bottom:18px;background:#FBE9E7;color:#A33B32;font-size:14px}
        .report-note{padding:13px 15px;background:#F0F5F1;border:1px solid #DCE9E0;border-radius:10px;color:#536159;font-size:12px;line-height:1.6;margin-top:16px}
        @media(max-width:1100px){.metric-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.payment-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:750px){.admin-content{padding:20px 14px}.page-heading h1{font-size:23px}.report-grid{grid-template-columns:1fr}.bar-row{grid-template-columns:90px 1fr 30px}.activity-card{overflow-x:auto}.activity-table{min-width:700px}}
        @media(max-width:420px){.metric-grid{gap:9px}.metric-card{padding:14px}.metric-value{font-size:22px}.payment-summary{gap:8px}.payment-box{padding:12px}.payment-box strong{font-size:15px}.mini-summary{grid-template-columns:1fr 1fr}}
        @media print{
            .sidebar,.topbar,.no-print{display:none!important}
            .dashboard-layout{display:block!important}
            .admin-content{padding:0!important}
            body{background:#fff!important}
            .metric-card,.report-card,.activity-card{break-inside:avoid}
        }
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>Reports & Analytics</h1>
                <p>Review Succor's users, insurance operations, claims, and simulated payment activity.</p>
            </div>
            <button class="print-report-button no-print" type="button" onclick="window.print()" aria-label="Print Succor report"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect><line x1="18" y1="12" x2="18.01" y2="12"></line></svg><span>Print Report</span></button>
        </div>

        <?php if ($pageError): ?>
            <div class="flash-message"><?= h($pageError) ?></div>
        <?php endif; ?>

        <section class="report-section">
            <div class="section-heading"><h2>User Overview</h2><span>All registered accounts</span></div>
            <div class="metric-grid">
                <div class="metric-card"><div class="metric-label">Total Users</div><div class="metric-value"><?= (int)$report["users"]["total"] ?></div><div class="metric-note">All account roles</div></div>
                <div class="metric-card"><div class="metric-label">Customers</div><div class="metric-value"><?= (int)$report["users"]["customers"] ?></div><div class="metric-note">Registered policy applicants</div></div>
                <div class="metric-card"><div class="metric-label">Insurance Agents</div><div class="metric-value"><?= (int)$report["users"]["agents"] ?></div><div class="metric-note">Agent accounts</div></div>
                <div class="metric-card"><div class="metric-label">Administrators</div><div class="metric-value"><?= (int)$report["users"]["admins"] ?></div><div class="metric-note">Administrative accounts</div></div>
            </div>
        </section>

        <section class="report-section">
            <div class="section-heading"><h2>Insurance Operations</h2><span>Current database totals</span></div>
            <div class="metric-grid">
                <div class="metric-card"><div class="metric-label">Insurance Plans</div><div class="metric-value"><?= (int)$report["plans"]["total"] ?></div><div class="metric-note"><?= (int)$report["plans"]["active"] ?> active · <?= (int)$report["plans"]["inactive"] ?> inactive</div></div>
                <div class="metric-card"><div class="metric-label">Applications</div><div class="metric-value"><?= $applicationTotal ?></div><div class="metric-note"><?= (int)$report["applications"]["pending"] ?> pending · <?= (int)$report["applications"]["approved"] ?> approved</div></div>
                <div class="metric-card"><div class="metric-label">Policies</div><div class="metric-value"><?= $policyTotal ?></div><div class="metric-note"><?= (int)$report["policies"]["active"] ?> active policies</div></div>
                <div class="metric-card"><div class="metric-label">Claims</div><div class="metric-value"><?= $claimTotal ?></div><div class="metric-note"><?= (int)$report["claims"]["pending"] ?> pending · <?= (int)$report["claims"]["approved"] ?> approved</div></div>
            </div>
        </section>

        <section class="report-section">
            <div class="section-heading"><h2>Status Breakdown</h2><span>Counts by current status</span></div>
            <div class="report-grid">
                <div class="report-card">
                    <h3>Application Status</h3>
                    <?php foreach ($applicationRows as [$label, $value, $color]): ?>
                        <div class="bar-row">
                            <span class="bar-label"><?= h($label) ?></span>
                            <div class="bar-track"><div class="bar-fill" style="width:<?= percentage($value, $applicationTotal) ?>%;background:<?= h($color) ?>"></div></div>
                            <span class="bar-value"><?= $value ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="mini-summary">
                        <div><span>Total</span><strong><?= $applicationTotal ?></strong></div>
                        <div><span>Approved</span><strong><?= (int)$report["applications"]["approved"] ?></strong></div>
                        <div><span>Approval share</span><strong><?= percentage($report["applications"]["approved"], $applicationTotal) ?>%</strong></div>
                    </div>
                </div>

                <div class="report-card">
                    <h3>Policy Status</h3>
                    <?php foreach ($policyRows as [$label, $value, $color]): ?>
                        <div class="bar-row">
                            <span class="bar-label"><?= h($label) ?></span>
                            <div class="bar-track"><div class="bar-fill" style="width:<?= percentage($value, $policyTotal) ?>%;background:<?= h($color) ?>"></div></div>
                            <span class="bar-value"><?= $value ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="mini-summary">
                        <div><span>Total</span><strong><?= $policyTotal ?></strong></div>
                        <div><span>Active</span><strong><?= (int)$report["policies"]["active"] ?></strong></div>
                        <div><span>Active share</span><strong><?= percentage($report["policies"]["active"], $policyTotal) ?>%</strong></div>
                    </div>
                </div>

                <div class="report-card">
                    <h3>Claim Status</h3>
                    <?php foreach ($claimRows as [$label, $value, $color]): ?>
                        <div class="bar-row">
                            <span class="bar-label"><?= h($label) ?></span>
                            <div class="bar-track"><div class="bar-fill" style="width:<?= percentage($value, $claimTotal) ?>%;background:<?= h($color) ?>"></div></div>
                            <span class="bar-value"><?= $value ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="mini-summary">
                        <div><span>Total</span><strong><?= $claimTotal ?></strong></div>
                        <div><span>Approved</span><strong><?= (int)$report["claims"]["approved"] ?></strong></div>
                        <div><span>Approval share</span><strong><?= percentage($report["claims"]["approved"], $claimTotal) ?>%</strong></div>
                    </div>
                </div>

                <div class="report-card">
                    <h3>Insurance Plan Availability</h3>
                    <?php
                    $planTotal = (int)$report["plans"]["total"];
                    $planRows = [
                        ["Active", (int)$report["plans"]["active"], "#39835A"],
                        ["Inactive", (int)$report["plans"]["inactive"], "#A2AAA5"]
                    ];
                    ?>
                    <?php foreach ($planRows as [$label, $value, $color]): ?>
                        <div class="bar-row">
                            <span class="bar-label"><?= h($label) ?></span>
                            <div class="bar-track"><div class="bar-fill" style="width:<?= percentage($value, $planTotal) ?>%;background:<?= h($color) ?>"></div></div>
                            <span class="bar-value"><?= $value ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="mini-summary">
                        <div><span>Total plans</span><strong><?= $planTotal ?></strong></div>
                        <div><span>Active</span><strong><?= (int)$report["plans"]["active"] ?></strong></div>
                        <div><span>Availability</span><strong><?= percentage($report["plans"]["active"], $planTotal) ?>%</strong></div>
                    </div>
                </div>
            </div>
        </section>

        <section class="report-section">
            <div class="section-heading"><h2>Simulated Payment Summary</h2><span>Recorded payment transactions</span></div>
            <div class="report-card">
                <div class="payment-summary">
                    <div class="payment-box"><span>Total Transactions</span><strong><?= $paymentTotal ?></strong></div>
                    <div class="payment-box"><span>Successful Payments</span><strong><?= (int)$report["payments"]["paid_count"] ?></strong></div>
                    <div class="payment-box"><span>Total Paid Amount</span><strong><?= peso($report["payments"]["paid_amount"]) ?></strong></div>
                    <div class="payment-box"><span>All Recorded Amounts</span><strong><?= peso($report["payments"]["all_amount"]) ?></strong></div>
                </div>
                <div class="mini-summary">
                    <div><span>Pending</span><strong><?= (int)$report["payments"]["pending_count"] ?></strong></div>
                    <div><span>Failed</span><strong><?= (int)$report["payments"]["failed_count"] ?></strong></div>
                    <div><span>Refunded</span><strong><?= (int)$report["payments"]["refunded_count"] ?></strong></div>
                </div>
                <div class="report-note">These figures represent simulated transactions stored in the Succor prototype. They are not actual bank deposits, collections, or processed insurance premiums.</div>
            </div>
        </section>

        <section class="report-section">
            <div class="section-heading"><h2>Recent System Activity</h2><span>Latest 10 activity log entries</span></div>
            <div class="activity-card">
                <?php if (!$recentActivity): ?>
                    <div class="empty-state">No activity records are available yet.</div>
                <?php else: ?>
                    <table class="activity-table">
                        <thead><tr><th>Action</th><th>Description</th><th>User</th><th>Role</th><th>Date & Time</th></tr></thead>
                        <tbody>
                        <?php foreach ($recentActivity as $activity): ?>
                            <tr>
                                <td class="activity-action"><?= h($activity["action"]) ?></td>
                                <td class="activity-description"><?= h($activity["description"]) ?></td>
                                <td><?= h($activity["email"] ?: "Unknown user") ?></td>
                                <td><span class="role-tag"><?= h($activity["role"] ?: "Unknown") ?></span></td>
                                <td><?= h($activity["created_at"] ? date("M d, Y g:i A", strtotime($activity["created_at"])) : "—") ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </section>
    </main>
</div>
</body>
</html>
