<?php
session_start();
if (!isset($_SESSION["user_id"], $_SESSION["role"]) || $_SESSION["role"] !== "agent") {
    header("Location: ../auth/login.php");
    exit;
}
require_once "../config/database.php";

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

try {
    $stmt = $pdo->prepare("SELECT agent_id, first_name, last_name FROM agents WHERE user_id = ? LIMIT 1");
    $stmt->execute([(int)$_SESSION["user_id"]]);
    $agent = $stmt->fetch();
    if (!$agent) {
        http_response_code(403);
        exit("Agent profile not found.");
    }

    $stmt = $pdo->prepare("
        SELECT cl.claim_id, cl.claim_number, cl.claimant_name, cl.relationship,
               cl.claim_amount, cl.claim_status, cl.submitted_at, cl.claim_reason,
               p.policy_number, ip.plan_name
        FROM claims cl
        INNER JOIN policies p ON cl.policy_id = p.policy_id
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        WHERE cl.agent_id = ?
        ORDER BY cl.submitted_at DESC
    ");
    $stmt->execute([(int)$agent["agent_id"]]);
    $claims = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Agent claims page error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load claims. Please try again later.");
}

$total = count($claims);
$pending = count(array_filter($claims, fn($c) => in_array($c["claim_status"], ["pending", "under_review"], true)));
$approved = count(array_filter($claims, fn($c) => $c["claim_status"] === "approved"));

function statusClass($status) {
    return match ($status) {
        "approved" => "approved",
        "rejected" => "rejected",
        "under_review" => "review",
        default => "pending"
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Claims Management | Succor</title>
<link rel="stylesheet" href="../assets/css/dashboard.css">
<style>
.claims-page{max-width:1200px;margin:0 auto}
.claims-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:24px 0}
.claim-stat,.claim-card{background:#fff;border:1px solid #E4EAE6;border-radius:13px;padding:20px}
.claim-stat span,.claim-meta span{display:block;color:#78827D;font-size:12px;margin-bottom:8px}
.claim-stat strong{font-size:27px;color:#153C35}
.claim-list{display:grid;gap:14px;margin-top:18px}
.claim-card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px}
.claim-card h3{font-size:15px;color:#153C35;margin:0 0 7px}
.claim-card p{font-size:13px;color:#78827D;margin:4px 0}
.claim-meta{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;border-top:1px solid #E8EDE9;margin-top:16px;padding-top:15px}
.claim-meta strong{font-size:13px;color:#202B27}
.claim-badge{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    align-self:flex-start;
    flex:0 0 auto;
    width:auto;
    min-width:0;
    height:auto;
    min-height:0;
    padding:6px 12px;
    border-radius:999px;
    font-size:11px;
    line-height:1.3;
    font-weight:600;
    white-space:nowrap;
    box-sizing:border-box;
}
.claim-badge.pending{background:#FFF1D8;color:#8A5B13}
.claim-badge.review{background:#E8F0FA;color:#315D91}
.claim-badge.approved{background:#DCEBE4;color:#24594E}
.claim-badge.rejected{background:#FCE7E5;color:#A52E25}
.claim-link{display:inline-block;margin-top:16px;padding:10px 16px;background:#24594E;color:white;text-decoration:none;border-radius:8px;font-size:13px;font-weight:600}
.claim-empty{background:#fff;border:1px solid #E4EAE6;border-radius:13px;padding:40px;text-align:center;color:#78827D;margin-top:18px}
@media(max-width:700px){
    .claims-stats{grid-template-columns:1fr}
    .claim-meta{grid-template-columns:1fr}
    .claim-card-head{align-items:flex-start}
}
</style>
</head>
<body>
<?php require_once "../includes/agent-sidebar.php"; ?>
<main class="main-content">
<div class="claims-page">
<header class="topbar"><div><h1>Claims Management</h1><p>Review and manage claims assigned to you.</p></div><span><?= escape($agent["first_name"]." ".$agent["last_name"]) ?></span></header>
<div class="claims-stats">
<div class="claim-stat"><span>Total Assigned Claims</span><strong><?= $total ?></strong></div>
<div class="claim-stat"><span>Pending Reviews</span><strong><?= $pending ?></strong></div>
<div class="claim-stat"><span>Approved Claims</span><strong><?= $approved ?></strong></div>
</div>
<h2>Assigned Claims</h2>
<?php if ($claims): ?><div class="claim-list">
<?php foreach ($claims as $claim): ?>
<article class="claim-card">
<div class="claim-card-head"><div><h3><?= escape($claim["claim_number"]) ?></h3>
<p>Claimant: <?= escape($claim["claimant_name"]) ?> · <?= escape($claim["relationship"]) ?></p>
<p>Policy: <?= escape($claim["policy_number"]) ?> · <?= escape($claim["plan_name"]) ?></p></div>
<span class="claim-badge <?= statusClass($claim["claim_status"]) ?>"><?= escape(ucwords(str_replace("_"," ",$claim["claim_status"]))) ?></span></div>
<div class="claim-meta">
<div><span>Claim Amount</span><strong>₱<?= number_format((float)$claim["claim_amount"],2) ?></strong></div>
<div><span>Submitted</span><strong><?= escape($claim["submitted_at"] ?: "Not available") ?></strong></div>
<div><span>Claim Reason</span><strong><?= escape($claim["claim_reason"]) ?></strong></div>
</div>
<a class="claim-link" href="review-claim.php?id=<?= (int)$claim["claim_id"] ?>">Review Claim</a>
</article>
<?php endforeach; ?></div>
<?php else: ?><div class="claim-empty"><h3>No claims assigned</h3><p>Claims assigned to your account will appear here.</p></div><?php endif; ?>
</div>
</main>
</body>
</html>
