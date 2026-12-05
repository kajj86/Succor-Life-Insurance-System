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

$claimId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $claimId = filter_input(INPUT_POST, "claim_id", FILTER_VALIDATE_INT);
}
if (!$claimId || $claimId < 1) {
    http_response_code(400);
    exit("Invalid claim.");
}

$userId = (int)$_SESSION["user_id"];
$errors = [];

try {
    $stmt = $pdo->prepare("SELECT agent_id, first_name, last_name FROM agents WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $agent = $stmt->fetch();
    if (!$agent) {
        http_response_code(403);
        exit("Agent profile not found.");
    }
    $agentId = (int)$agent["agent_id"];

    $sql = "
        SELECT cl.*, p.policy_number, p.coverage_amount, p.policy_status,
               ip.plan_name, c.user_id AS customer_user_id,
               c.first_name AS customer_first_name, c.last_name AS customer_last_name,
               c.phone AS customer_phone, u.email AS customer_email
        FROM claims cl
        INNER JOIN policies p ON cl.policy_id = p.policy_id
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN customers c ON a.customer_id = c.customer_id
        INNER JOIN users u ON c.user_id = u.user_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        WHERE cl.claim_id = ? AND cl.agent_id = ?
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$claimId, $agentId]);
    $claim = $stmt->fetch();
    if (!$claim) {
        http_response_code(404);
        exit("Claim not found or not assigned to you.");
    }

    $stmt = $pdo->prepare("SELECT document_name, document_type, uploaded_at FROM claim_documents WHERE claim_id = ? ORDER BY uploaded_at DESC");
    $stmt->execute([$claimId]);
    $documents = $stmt->fetchAll();

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $token = $_POST["csrf_token"] ?? "";
        if (!is_string($token) || !hash_equals($_SESSION["csrf_token"] ?? "", $token)) {
            $errors[] = "Invalid form request. Refresh and try again.";
        }
        $decision = $_POST["decision"] ?? "";
        $reason = trim((string)($_POST["decision_reason"] ?? ""));

        if (!in_array($decision, ["approved", "rejected"], true)) {
            $errors[] = "Invalid claim decision.";
        }
        if ($decision === "rejected" && $reason === "") {
            $errors[] = "A rejection reason is required.";
        }
        if (strlen($reason) > 1000) {
            $errors[] = "The decision reason must not exceed 1,000 characters.";
        }
        if (!in_array($claim["claim_status"], ["pending", "under_review"], true)) {
            $errors[] = "This claim has already been processed.";
        }

        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT claim_status FROM claims WHERE claim_id = ? AND agent_id = ? FOR UPDATE");
                $stmt->execute([$claimId, $agentId]);
                $locked = $stmt->fetch();

                if (!$locked || !in_array($locked["claim_status"], ["pending", "under_review"], true)) {
                    throw new RuntimeException("This claim has already been processed.");
                }

                $stmt = $pdo->prepare("
                    UPDATE claims
                    SET claim_status = ?, decision_reason = ?, reviewed_at = NOW()
                    WHERE claim_id = ? AND agent_id = ?
                ");
                $stmt->execute([$decision, $reason !== "" ? $reason : null, $claimId, $agentId]);

                $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description) VALUES (?, ?, ?)");
                $stmt->execute([$userId, strtoupper($decision) . "_CLAIM", ucfirst($decision) . " claim " . $claim["claim_number"]]);

                $title = $decision === "approved" ? "Claim Approved" : "Claim Rejected";
                $message = $decision === "approved"
                    ? "Your claim " . $claim["claim_number"] . " has been approved."
                    : "Your claim " . $claim["claim_number"] . " was rejected. Reason: " . $reason;

                $stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type) VALUES (?, ?, ?, 'claim')");
                $stmt->execute([$claim["customer_user_id"], $title, $message]);

                $pdo->commit();
                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                header("Location: review-claim.php?id=" . $claimId . "&result=" . $decision);
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("Claim decision error: " . $e->getMessage());
                $errors[] = "Unable to process this claim. Check its status and try again.";
            }
        }
    }
} catch (PDOException $e) {
    error_log("Claim review page error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the claim review page.");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}
$result = $_GET["result"] ?? "";
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Review Claim | Succor</title>
<link rel="stylesheet" href="../assets/css/dashboard.css">
<style>
.claim-review-wrap{max-width:1000px;margin:0 auto}
.claim-back{display:inline-block;margin-bottom:20px;color:#24594E;text-decoration:none}
.claim-review-card{background:#fff;border:1px solid #E4EAE6;border-radius:13px;padding:24px;margin-bottom:18px}
.claim-review-card h2{color:#153C35;font-size:18px;margin:0 0 18px}
.claim-review-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
.claim-review-item span{display:block;color:#78827D;font-size:12px;margin-bottom:6px}
.claim-review-item strong{color:#202B27;font-size:14px;overflow-wrap:anywhere}
.claim-decision-card{padding:22px 24px}
.claim-decision-intro{margin:-6px 0 18px;color:#78827D;font-size:13px;line-height:1.5}
.claim-decision-label{display:block;margin-bottom:8px;color:#202B27;font-size:13px;font-weight:600}
.claim-decision-input{
    display:block;
    width:100%;
    min-height:92px;
    padding:12px 14px;
    border:1px solid #DCE3DE;
    border-radius:9px;
    background:#FCFDFC;
    color:#202B27;
    font:inherit;
    font-size:13px;
    line-height:1.5;
    resize:vertical;
    box-sizing:border-box;
    transition:border-color .2s ease,box-shadow .2s ease;
}
.claim-decision-input:focus{
    outline:none;
    border-color:#24594E;
    box-shadow:0 0 0 3px rgba(36,89,78,.10);
    background:#fff;
}
.claim-decision-input::placeholder{color:#929C96}
.claim-actions{display:flex;gap:12px;margin-top:16px}
.claim-button{
    flex:1;
    min-height:44px;
    padding:11px 18px;
    border:0;
    border-radius:8px;
    color:#fff;
    font-size:13px;
    font-weight:600;
    cursor:pointer;
    transition:background .2s ease,transform .2s ease;
}
.claim-button:hover{transform:translateY(-1px)}
.claim-approve{background:#24594E}
.claim-approve:hover{background:#1B493F}
.claim-reject{background:#A83A32}
.claim-reject:hover{background:#922F28}
.claim-alert{padding:14px;border-radius:9px;margin-bottom:16px}
.claim-error{background:#FFF0EF;color:#A52E25;border:1px solid #F3C7C3}
.claim-success{background:#EAF5EE;color:#24594E;border:1px solid #C9E4D1}
@media(max-width:650px){.claim-review-grid{grid-template-columns:1fr}.claim-actions{flex-direction:column}}
</style>
</head>
<body>
<?php require_once "../includes/agent-sidebar.php"; ?>
<main class="main-content">
<div class="claim-review-wrap">
<a class="claim-back" href="claims.php">← Back to Claims</a>
<header class="topbar"><div><h1>Claim Review</h1><p>Review the claim information before making a decision.</p></div></header>

<?php if (in_array($result, ["approved","rejected"], true)): ?>
<div class="claim-alert claim-success"><?= $result === "approved" ? "Claim approved successfully. The customer has been notified." : "Claim rejected. The customer has been notified." ?></div>
<?php endif; ?>
<?php if ($errors): ?><div class="claim-alert claim-error"><strong>Please check:</strong><ul><?php foreach ($errors as $error): ?><li><?= escape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<section class="claim-review-card">
<h2>Claim Information</h2>
<div class="claim-review-grid">
<div class="claim-review-item"><span>Claim Number</span><strong><?= escape($claim["claim_number"]) ?></strong></div>
<div class="claim-review-item"><span>Status</span><strong><?= escape(ucwords(str_replace("_"," ",$claim["claim_status"]))) ?></strong></div>
<div class="claim-review-item"><span>Claim Amount</span><strong>₱<?= number_format((float)$claim["claim_amount"],2) ?></strong></div>
<div class="claim-review-item"><span>Submitted</span><strong><?= escape($claim["submitted_at"] ?: "Not available") ?></strong></div>
<div class="claim-review-item"><span>Claimant</span><strong><?= escape($claim["claimant_name"]) ?></strong></div>
<div class="claim-review-item"><span>Relationship</span><strong><?= escape($claim["relationship"]) ?></strong></div>
<div class="claim-review-item"><span>Claim Reason</span><strong><?= escape($claim["claim_reason"]) ?></strong></div>
<div class="claim-review-item"><span>Decision Reason</span><strong><?= escape($claim["decision_reason"] ?: "None") ?></strong></div>
</div>
</section>

<section class="claim-review-card">
<h2>Customer and Policy</h2>
<div class="claim-review-grid">
<div class="claim-review-item"><span>Customer</span><strong><?= escape($claim["customer_first_name"]." ".$claim["customer_last_name"]) ?></strong></div>
<div class="claim-review-item"><span>Email</span><strong><?= escape($claim["customer_email"]) ?></strong></div>
<div class="claim-review-item"><span>Phone</span><strong><?= escape($claim["customer_phone"]) ?></strong></div>
<div class="claim-review-item"><span>Policy Number</span><strong><?= escape($claim["policy_number"]) ?></strong></div>
<div class="claim-review-item"><span>Insurance Plan</span><strong><?= escape($claim["plan_name"]) ?></strong></div>
<div class="claim-review-item"><span>Policy Status</span><strong><?= escape(ucfirst($claim["policy_status"])) ?></strong></div>
<div class="claim-review-item"><span>Coverage</span><strong>₱<?= number_format((float)$claim["coverage_amount"],2) ?></strong></div>
</div>
</section>

<section class="claim-review-card">
<h2>Supporting Documents</h2>
<?php if ($documents): ?><ul><?php foreach ($documents as $document): ?><li><?= escape($document["document_name"]) ?> (<?= escape($document["document_type"]) ?>)</li><?php endforeach; ?></ul>
<p style="font-size:12px;color:#78827D">File download and secure document access are not implemented yet.</p>
<?php else: ?><p>No supporting documents have been uploaded.</p><?php endif; ?>
</section>

<?php if (in_array($claim["claim_status"], ["pending","under_review"], true)): ?>
<section class="claim-review-card claim-decision-card">
<h2>Claim Decision</h2>
<p class="claim-decision-intro">Review the submitted information before making a decision. A reason is required when rejecting a claim.</p>
<form method="POST">
<input type="hidden" name="claim_id" value="<?= (int)$claimId ?>">
<input type="hidden" name="csrf_token" value="<?= escape($_SESSION["csrf_token"]) ?>">
<label class="claim-decision-label" for="decision_reason">Decision reason / notes</label>
<textarea class="claim-decision-input" id="decision_reason" name="decision_reason" maxlength="1000" placeholder="Add notes about your decision. Required if rejecting."><?= escape($_POST["decision_reason"] ?? "") ?></textarea>
<div class="claim-actions">
<button class="claim-button claim-approve" type="submit" name="decision" value="approved" onclick="return confirm('Approve this claim?')">Approve Claim</button>
<button class="claim-button claim-reject" type="submit" name="decision" value="rejected" onclick="return confirm('Reject this claim?')">Reject Claim</button>
</div>
</form>
</section>
<?php else: ?>
<section class="claim-review-card"><h2>Review Completed</h2><p>This claim has already been processed.</p></section>
<?php endif; ?>
</div>
</main>
</body>
</html>
