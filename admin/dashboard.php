<?php
require_once __DIR__ . '/../config/session.php';
if (!isset($_SESSION["user_id"], $_SESSION["role"]) || $_SESSION["role"] !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}
require_once "../config/database.php";

function escape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
function statusClass(string $status): string {
    return match ($status) {
        "approved", "active" => "status-success",
        "rejected", "cancelled", "suspended" => "status-danger",
        "under_review" => "status-review",
        default => "status-pending"
    };
}
function statusLabel(string $status): string {
    return ucwords(str_replace("_", " ", $status));
}

try {
    $stmt = $pdo->prepare("SELECT email FROM users WHERE user_id = ? AND role = 'admin' LIMIT 1");
    $stmt->execute([(int)$_SESSION["user_id"]]);
    $admin = $stmt->fetch();
    if (!$admin) {
        http_response_code(403);
        exit("Administrator account not found.");
    }

    $stats = [
        "users" => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
        "customers" => (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn(),
        "agents" => (int)$pdo->query("SELECT COUNT(*) FROM agents")->fetchColumn(),
        "active_policies" => (int)$pdo->query("SELECT COUNT(*) FROM policies WHERE policy_status = 'active'")->fetchColumn(),
        "pending_applications" => (int)$pdo->query("SELECT COUNT(*) FROM applications WHERE application_status IN ('pending', 'under_review')")->fetchColumn(),
        "pending_claims" => (int)$pdo->query("SELECT COUNT(*) FROM claims WHERE claim_status IN ('pending', 'under_review')")->fetchColumn()
    ];

    $recentApplications = $pdo->query("
        SELECT a.application_number, a.application_status, a.submitted_at,
               c.first_name, c.last_name, ip.plan_name
        FROM applications a
        INNER JOIN customers c ON a.customer_id = c.customer_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        ORDER BY a.created_at DESC, a.application_id DESC
        LIMIT 5
    ")->fetchAll();

    $recentClaims = $pdo->query("
        SELECT cl.claim_number, cl.claim_status, cl.claim_amount, cl.submitted_at,
               cl.claimant_name, c.first_name, c.last_name
        FROM claims cl
        INNER JOIN policies p ON cl.policy_id = p.policy_id
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN customers c ON a.customer_id = c.customer_id
        ORDER BY cl.submitted_at DESC, cl.claim_id DESC
        LIMIT 5
    ")->fetchAll();
} catch (PDOException $e) {
    error_log("Admin dashboard error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the administrator dashboard. Please try again later.");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Dashboard | Succor</title>
<link rel="stylesheet" href="../assets/css/dashboard.css">
<style>
.admin-page{max-width:1320px;margin:0 auto}
.admin-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;margin-bottom:24px}
.admin-heading h1{margin:0 0 6px;color:#202B27;font-size:26px}
.admin-heading p{margin:0;color:#78827D;font-size:13px}
.admin-account{padding:9px 13px;border:1px solid #E4EAE6;border-radius:9px;background:#fff;color:#425149;font-size:12px}
.admin-welcome{padding:25px 27px;margin-bottom:24px;border-radius:14px;background:#153C35;color:#fff}
.admin-welcome h2{margin:0 0 8px;font-size:21px}
.admin-welcome p{margin:0;color:#E0EEE8;font-size:13px;line-height:1.6}
.admin-section-title{margin:0 0 14px;color:#202B27;font-size:18px}
.admin-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px;margin-bottom:27px}
.admin-stat{padding:19px 20px;background:#fff;border:1px solid #E4EAE6;border-radius:12px}
.admin-stat span{display:block;margin-bottom:9px;color:#78827D;font-size:12px}
.admin-stat strong{color:#153C35;font-size:27px}
.admin-stat small{display:block;margin-top:5px;color:#89938D;font-size:11px}
.admin-table-card{margin-bottom:24px;padding:20px;background:#fff;border:1px solid #E4EAE6;border-radius:12px}
.admin-table-heading{margin-bottom:15px}
.admin-table-heading h2{margin:0;color:#202B27;font-size:17px}
.admin-table-wrap{width:100%;overflow-x:auto}
.admin-table{width:100%;border-collapse:collapse;min-width:650px}
.admin-table th{padding:12px 11px;background:#F7F9F7;color:#78827D;text-align:left;font-size:11px;font-weight:600;white-space:nowrap}
.admin-table td{padding:13px 11px;border-bottom:1px solid #EDF0ED;color:#35413B;font-size:12px;vertical-align:middle}
.admin-table tr:last-child td{border-bottom:0}
.admin-table strong{color:#202B27;font-size:12px}
.status-badge{display:inline-flex;align-items:center;justify-content:center;padding:5px 10px;border-radius:999px;font-size:10px;font-weight:600;white-space:nowrap}
.status-success{background:#DCEBE4;color:#24594E}
.status-pending{background:#FFF1D8;color:#8A5B13}
.status-review{background:#E8F0FA;color:#315D91}
.status-danger{background:#FCE7E5;color:#A52E25}
.admin-empty{text-align:center;padding:25px;color:#78827D;font-size:13px}
@media(max-width:900px){.admin-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.admin-heading{flex-direction:column}.admin-stats{grid-template-columns:1fr}.admin-welcome{padding:21px}}
</style>
</head>
<body>
<?php require_once "../includes/admin-sidebar.php"; ?>
<main class="main-content">
<div class="admin-page">
<header class="admin-heading">
<div><h1>Admin Dashboard</h1><p>Monitor and manage the Succor life insurance system.</p></div>
<span class="admin-account"><?= escape($admin["email"]) ?></span>
</header>

<section class="admin-welcome">
<h2>Welcome to Succor Administration</h2>
<p>Review system activity, monitor applications and claims, and oversee customer and agent accounts.</p>
</section>

<h2 class="admin-section-title">System Overview</h2>
<section class="admin-stats">
<div class="admin-stat"><span>Total User Accounts</span><strong><?= $stats["users"] ?></strong><small>All registered system accounts</small></div>
<div class="admin-stat"><span>Registered Customers</span><strong><?= $stats["customers"] ?></strong><small>Customer profiles</small></div>
<div class="admin-stat"><span>Registered Agents</span><strong><?= $stats["agents"] ?></strong><small>Insurance agent profiles</small></div>
<div class="admin-stat"><span>Active Policies</span><strong><?= $stats["active_policies"] ?></strong><small>Policies currently marked active</small></div>
<div class="admin-stat"><span>Pending Applications</span><strong><?= $stats["pending_applications"] ?></strong><small>Pending or under review</small></div>
<div class="admin-stat"><span>Pending Claims</span><strong><?= $stats["pending_claims"] ?></strong><small>Pending or under review</small></div>
</section>

<section class="admin-table-card">
<div class="admin-table-heading"><h2>Recent Applications</h2></div>
<?php if ($recentApplications): ?>
<div class="admin-table-wrap"><table class="admin-table">
<thead><tr><th>Application Number</th><th>Customer</th><th>Insurance Plan</th><th>Submitted</th><th>Status</th></tr></thead>
<tbody>
<?php foreach ($recentApplications as $application): ?>
<tr>
<td><strong><?= escape($application["application_number"]) ?></strong></td>
<td><?= escape($application["first_name"] . " " . $application["last_name"]) ?></td>
<td><?= escape($application["plan_name"]) ?></td>
<td><?= escape($application["submitted_at"] ?: "Not available") ?></td>
<td><span class="status-badge <?= statusClass($application["application_status"]) ?>"><?= escape(statusLabel($application["application_status"])) ?></span></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="admin-empty">No applications have been submitted yet.</div><?php endif; ?>
</section>

<section class="admin-table-card">
<div class="admin-table-heading"><h2>Recent Claims</h2></div>
<?php if ($recentClaims): ?>
<div class="admin-table-wrap"><table class="admin-table">
<thead><tr><th>Claim Number</th><th>Customer</th><th>Claimant</th><th>Claim Amount</th><th>Submitted</th><th>Status</th></tr></thead>
<tbody>
<?php foreach ($recentClaims as $claim): ?>
<tr>
<td><strong><?= escape($claim["claim_number"]) ?></strong></td>
<td><?= escape($claim["first_name"] . " " . $claim["last_name"]) ?></td>
<td><?= escape($claim["claimant_name"]) ?></td>
<td>₱<?= number_format((float)$claim["claim_amount"], 2) ?></td>
<td><?= escape($claim["submitted_at"] ?: "Not available") ?></td>
<td><span class="status-badge <?= statusClass($claim["claim_status"]) ?>"><?= escape(statusLabel($claim["claim_status"])) ?></span></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="admin-empty">No claims have been submitted yet.</div><?php endif; ?>
</section>
</div>
</main>
</body>
</html>
