<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (
    !isset($_SESSION["user_id"], $_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$userId = (int)$_SESSION["user_id"];
$errors = [];
$success = isset($_GET["submitted"]) && $_GET["submitted"] === "1";
$selectedPolicyId = 0;
$claimantName = "";
$relationship = "";
$claimAmount = "";
$claimReason = "";

try {
    // Retrieve the logged-in customer's profile.
    $stmt = $pdo->prepare("
        SELECT customer_id, first_name, last_name
        FROM customers
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $customer = $stmt->fetch();

    if (!$customer) {
        http_response_code(403);
        exit("Customer profile not found.");
    }

    $customerId = (int)$customer["customer_id"];

    // Only active policies belonging to this customer can be used for a claim.
    $stmt = $pdo->prepare("
        SELECT
            p.policy_id,
            p.policy_number,
            p.coverage_amount,
            p.policy_status,
            ip.plan_name,
            a.agent_id
        FROM policies p
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        WHERE a.customer_id = ?
          AND p.policy_status = 'active'
        ORDER BY p.created_at DESC
    ");
    $stmt->execute([$customerId]);
    $policies = $stmt->fetchAll();

    // Claim history for this customer.
    $stmt = $pdo->prepare("
        SELECT
            cl.claim_number,
            cl.claimant_name,
            cl.claim_amount,
            cl.claim_status,
            cl.submitted_at,
            cl.claim_reason,
            p.policy_number,
            ip.plan_name
        FROM claims cl
        INNER JOIN policies p ON cl.policy_id = p.policy_id
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        WHERE a.customer_id = ?
        ORDER BY cl.submitted_at DESC
    ");
    $stmt->execute([$customerId]);
    $claimHistory = $stmt->fetchAll();

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $selectedPolicyId = filter_input(INPUT_POST, "policy_id", FILTER_VALIDATE_INT) ?: 0;
        $claimantName = trim((string)($_POST["claimant_name"] ?? ""));
        $relationship = trim((string)($_POST["relationship"] ?? ""));
        $claimAmount = trim((string)($_POST["claim_amount"] ?? ""));
        $claimReason = trim((string)($_POST["claim_reason"] ?? ""));
        $token = $_POST["csrf_token"] ?? "";

        if (
            !is_string($token) ||
            !hash_equals($_SESSION["csrf_token"] ?? "", $token)
        ) {
            $errors[] = "Invalid form request. Refresh the page and try again.";
        }

        if ($selectedPolicyId < 1) {
            $errors[] = "Please select a valid policy.";
        }

        if ($claimantName === "" || mb_strlen($claimantName) < 2 || mb_strlen($claimantName) > 150) {
            $errors[] = "Enter a claimant name between 2 and 150 characters.";
        }

        if ($relationship === "" || mb_strlen($relationship) > 80) {
            $errors[] = "Enter the claimant's relationship to the insured person (maximum 80 characters).";
        }

        if (!is_numeric($claimAmount) || (float)$claimAmount <= 0) {
            $errors[] = "Enter a valid claim amount greater than zero.";
        }

        if ($claimReason === "" || mb_strlen($claimReason) < 10 || mb_strlen($claimReason) > 2000) {
            $errors[] = "Describe the reason for the claim using 10 to 2,000 characters.";
        }

        // Confirm that the selected policy belongs to this customer.
        $selectedPolicy = null;
        if ($selectedPolicyId > 0) {
            $stmt = $pdo->prepare("
                SELECT
                    p.policy_id,
                    p.policy_number,
                    p.coverage_amount,
                    p.policy_status,
                    a.agent_id,
                    ag.user_id AS agent_user_id
                FROM policies p
                INNER JOIN applications a ON p.application_id = a.application_id
                LEFT JOIN agents ag ON a.agent_id = ag.agent_id
                WHERE p.policy_id = ?
                  AND a.customer_id = ?
                LIMIT 1
            ");
            $stmt->execute([$selectedPolicyId, $customerId]);
            $selectedPolicy = $stmt->fetch();

            if (!$selectedPolicy || $selectedPolicy["policy_status"] !== "active") {
                $errors[] = "The selected policy is invalid or is not active.";
            } elseif (empty($selectedPolicy["agent_id"]) || empty($selectedPolicy["agent_user_id"])) {
                $errors[] = "This policy does not have an assigned agent yet. Please contact the administrator.";
            } elseif (is_numeric($claimAmount) && (float)$claimAmount > (float)$selectedPolicy["coverage_amount"]) {
                $errors[] = "The claim amount cannot exceed the policy coverage amount of ₱" .
                    number_format((float)$selectedPolicy["coverage_amount"], 2) . ".";
            }
        }

        if (!$errors && $selectedPolicy) {
            try {
                $pdo->beginTransaction();

                // Lock and re-check the policy before inserting the claim.
                $stmt = $pdo->prepare("
                    SELECT p.policy_status, p.coverage_amount, a.agent_id, ag.user_id AS agent_user_id
                    FROM policies p
                    INNER JOIN applications a ON p.application_id = a.application_id
                    LEFT JOIN agents ag ON a.agent_id = ag.agent_id
                    WHERE p.policy_id = ?
                      AND a.customer_id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$selectedPolicyId, $customerId]);
                $lockedPolicy = $stmt->fetch();

                if (
                    !$lockedPolicy ||
                    $lockedPolicy["policy_status"] !== "active" ||
                    empty($lockedPolicy["agent_id"]) ||
                    empty($lockedPolicy["agent_user_id"]) ||
                    (float)$claimAmount > (float)$lockedPolicy["coverage_amount"]
                ) {
                    throw new RuntimeException("The policy is no longer eligible for this claim.");
                }

                $claimNumber = "CLM-" . date("Ymd") . "-" . strtoupper(bin2hex(random_bytes(4)));

                $stmt = $pdo->prepare("
                    INSERT INTO claims (
                        claim_number,
                        policy_id,
                        agent_id,
                        claimant_name,
                        relationship,
                        claim_amount,
                        claim_reason,
                        claim_status,
                        submitted_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
                ");
                $stmt->execute([
                    $claimNumber,
                    $selectedPolicyId,
                    (int)$lockedPolicy["agent_id"],
                    $claimantName,
                    $relationship,
                    (float)$claimAmount,
                    $claimReason
                ]);

                $claimId = (int)$pdo->lastInsertId();

                // Record the customer's submission in the activity log.
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, action, description)
                    VALUES (?, 'SUBMIT_CLAIM', ?)
                ");
                $stmt->execute([
                    $userId,
                    "Submitted claim " . $claimNumber
                ]);

                // Notify the agent assigned to the policy.
                $stmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, title, message, notification_type)
                    VALUES (?, ?, ?, 'claim')
                ");
                $stmt->execute([
                    (int)$lockedPolicy["agent_user_id"],
                    "New Claim Assigned",
                    "A new claim " . $claimNumber . " has been submitted and assigned to you."
                ]);

                $pdo->commit();

                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                header("Location: claims.php?submitted=1");
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("Customer claim submission error: " . $e->getMessage());
                $errors[] = "Unable to submit your claim. Please check the information and try again.";
            }
        }
    }
} catch (PDOException $e) {
    error_log("Customer claims page error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the claims page. Please try again later.");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function claimStatusClass($status): string {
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
    <title>My Claims | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .claims-content { max-width: 1200px; margin: 0 auto; }
        .claims-intro { margin: 22px 0; }
        .claims-intro h2 { color: #202B27; font-size: 21px; margin: 0 0 6px; }
        .claims-intro p { color: #78827D; font-size: 13px; margin: 0; }
        .claims-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin: 22px 0 28px; }
        .claims-summary-card { background: #fff; border: 1px solid #E4EAE6; border-radius: 12px; padding: 19px 21px; }
        .claims-summary-card span { display: block; color: #78827D; font-size: 12px; margin-bottom: 9px; }
        .claims-summary-card strong { color: #153C35; font-size: 26px; }
        .claim-form-card, .claim-history-card { background: #fff; border: 1px solid #E4EAE6; border-radius: 13px; padding: 24px; margin-bottom: 22px; }
        .claim-form-card h2, .claim-history-card h2 { color: #153C35; font-size: 18px; margin: 0 0 7px; }
        .claim-section-description { color: #78827D; font-size: 13px; margin: 0 0 20px; line-height: 1.6; }
        .claim-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 17px 20px; }
        .claim-form-group { display: flex; flex-direction: column; gap: 7px; }
        .claim-form-group.full { grid-column: 1 / -1; }
        .claim-form-group label { color: #34413B; font-size: 13px; font-weight: 600; }
        .claim-form-group input, .claim-form-group select, .claim-form-group textarea { width: 100%; box-sizing: border-box; border: 1px solid #DCE3DE; border-radius: 8px; padding: 11px 12px; color: #202B27; background: #fff; font: inherit; font-size: 13px; }
        .claim-form-group textarea { min-height: 115px; resize: vertical; }
        .claim-form-group input:focus, .claim-form-group select:focus, .claim-form-group textarea:focus { outline: 2px solid #DCEBE4; border-color: #24594E; }
        .claim-form-help { color: #78827D; font-size: 11px; line-height: 1.5; }
        .claim-submit-button { margin-top: 19px; padding: 12px 20px; border: 0; border-radius: 8px; background: #24594E; color: #fff; font-weight: 600; cursor: pointer; }
        .claim-submit-button:hover { background: #153C35; }
        .claim-alert { border-radius: 9px; padding: 14px 16px; margin: 18px 0; font-size: 13px; }
        .claim-alert.error { color: #A52E25; background: #FFF0EF; border: 1px solid #F3C7C3; }
        .claim-alert.success { color: #24594E; background: #EAF5EE; border: 1px solid #C9E4D1; }
        .claim-table-wrap { overflow-x: auto; }
        .claim-table { width: 100%; border-collapse: collapse; min-width: 720px; }
        .claim-table th { background: #F7F9F7; color: #78827D; text-align: left; font-size: 11px; font-weight: 600; padding: 13px 14px; border-bottom: 1px solid #E8EDE9; }
        .claim-table td { color: #34413B; font-size: 12px; padding: 15px 14px; border-bottom: 1px solid #EEF1EF; }
        .claim-table tr:last-child td { border-bottom: 0; }
        .claim-status { display: inline-block; border-radius: 20px; padding: 6px 10px; font-size: 11px; font-weight: 600; white-space: nowrap; }
        .claim-status.pending { background: #FFF1D8; color: #8A5B13; }
        .claim-status.review { background: #E8F0FA; color: #315D91; }
        .claim-status.approved { background: #DCEBE4; color: #24594E; }
        .claim-status.rejected { background: #FCE7E5; color: #A52E25; }
        .claim-empty { padding: 35px 20px; text-align: center; color: #78827D; background: #F9FBF9; border: 1px dashed #DCE3DE; border-radius: 10px; }
        .claim-empty h3 { color: #34413B; font-size: 15px; margin: 0 0 7px; }
        .claim-empty p { font-size: 13px; margin: 0; }
        @media (max-width: 700px) {
            .claims-summary { grid-template-columns: 1fr; }
            .claim-form-grid { grid-template-columns: 1fr; }
            .claim-form-group.full { grid-column: auto; }
            .claim-form-card, .claim-history-card { padding: 18px; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php require_once "../includes/customer-sidebar.php"; ?>

    <main class="main-content">
        <div class="claims-content">
            <header class="topbar">
                <div>
                    <h1>My Claims</h1>
                    <p>Submit and track claims for your active life insurance policies.</p>
                </div>
            </header>

            <?php if ($success): ?>
                <div class="claim-alert success">
                    Your claim has been submitted successfully. The assigned agent has been notified.
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="claim-alert error">
                    <strong>Please review the following:</strong>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <section class="claims-summary">
                <div class="claims-summary-card">
                    <span>Total Claims</span>
                    <strong><?= count($claimHistory) ?></strong>
                </div>
                <div class="claims-summary-card">
                    <span>Pending / Under Review</span>
                    <strong><?= count(array_filter($claimHistory, fn($claim) => in_array($claim["claim_status"], ["pending", "under_review"], true))) ?></strong>
                </div>
                <div class="claims-summary-card">
                    <span>Approved Claims</span>
                    <strong><?= count(array_filter($claimHistory, fn($claim) => $claim["claim_status"] === "approved")) ?></strong>
                </div>
            </section>

            <section class="claim-form-card">
                <h2>Submit a Claim</h2>
                <p class="claim-section-description">
                    Select one of your active policies and provide the claimant details.
                    This is a demonstration workflow for the Succor academic project.
                </p>

                <?php if (empty($policies)): ?>
                    <div class="claim-empty">
                        <h3>No eligible active policies</h3>
                        <p>You need an active policy before you can submit a claim.</p>
                    </div>
                <?php else: ?>
                    <form method="POST" action="claims.php" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">

                        <div class="claim-form-grid">
                            <div class="claim-form-group full">
                                <label for="policy_id">Insurance Policy</label>
                                <select id="policy_id" name="policy_id" required>
                                    <option value="">Select an active policy</option>
                                    <?php foreach ($policies as $policy): ?>
                                        <option
                                            value="<?= (int)$policy["policy_id"] ?>"
                                            data-coverage="<?= e($policy["coverage_amount"]) ?>"
                                            <?= $selectedPolicyId === (int)$policy["policy_id"] ? "selected" : "" ?>
                                        >
                                            <?= e($policy["policy_number"]) ?> —
                                            <?= e($policy["plan_name"]) ?> (Coverage: ₱<?= number_format((float)$policy["coverage_amount"], 2) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="claim-form-group">
                                <label for="claimant_name">Claimant Full Name</label>
                                <input
                                    type="text"
                                    id="claimant_name"
                                    name="claimant_name"
                                    maxlength="150"
                                    value="<?= e($claimantName) ?>"
                                    placeholder="Enter claimant's full name"
                                    required
                                >
                            </div>

                            <div class="claim-form-group">
                                <label for="relationship">Relationship to Insured</label>
                                <input
                                    type="text"
                                    id="relationship"
                                    name="relationship"
                                    maxlength="80"
                                    value="<?= e($relationship) ?>"
                                    placeholder="e.g. Spouse, Child, Parent"
                                    required
                                >
                            </div>

                            <div class="claim-form-group">
                                <label for="claim_amount">Requested Claim Amount (₱)</label>
                                <input
                                    type="number"
                                    id="claim_amount"
                                    name="claim_amount"
                                    min="0.01"
                                    step="0.01"
                                    value="<?= e($claimAmount) ?>"
                                    placeholder="Enter requested amount"
                                    required
                                >
                                <span class="claim-form-help" id="coverage-help">The requested amount must not exceed the selected policy's coverage.</span>
                            </div>

                            <div class="claim-form-group full">
                                <label for="claim_reason">Reason for Claim</label>
                                <textarea
                                    id="claim_reason"
                                    name="claim_reason"
                                    maxlength="2000"
                                    minlength="10"
                                    placeholder="Provide details explaining the reason for this claim."
                                    required
                                ><?= e($claimReason) ?></textarea>
                            </div>
                        </div>

                        <button type="submit" class="claim-submit-button"
                            onclick="return confirm('Submit this insurance claim for review?');">
                            Submit Claim
                        </button>
                    </form>
                <?php endif; ?>
            </section>

            <section class="claim-history-card">
                <h2>Claim History</h2>
                <p class="claim-section-description">Track the status of claims you have submitted.</p>

                <?php if ($claimHistory): ?>
                    <div class="claim-table-wrap">
                        <table class="claim-table">
                            <thead>
                                <tr>
                                    <th>Claim Number</th>
                                    <th>Policy</th>
                                    <th>Claimant</th>
                                    <th>Amount</th>
                                    <th>Date Submitted</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($claimHistory as $claim): ?>
                                    <tr>
                                        <td><strong><?= e($claim["claim_number"]) ?></strong></td>
                                        <td><?= e($claim["policy_number"]) ?><br><small><?= e($claim["plan_name"]) ?></small></td>
                                        <td><?= e($claim["claimant_name"]) ?></td>
                                        <td>₱<?= number_format((float)$claim["claim_amount"], 2) ?></td>
                                        <td><?= e($claim["submitted_at"]) ?></td>
                                        <td>
                                            <span class="claim-status <?= e(claimStatusClass($claim["claim_status"])) ?>">
                                                <?= e(ucwords(str_replace("_", " ", $claim["claim_status"]))) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="claim-empty">
                        <h3>No claims submitted yet</h3>
                        <p>Your submitted claims and their review status will appear here.</p>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</div>

<script>
const policySelect = document.getElementById("policy_id");
const amountInput = document.getElementById("claim_amount");
const coverageHelp = document.getElementById("coverage-help");

function updateClaimCoverage() {
    if (!policySelect || !amountInput || !coverageHelp) return;

    const option = policySelect.options[policySelect.selectedIndex];
    const coverage = option ? Number(option.dataset.coverage || 0) : 0;

    if (coverage > 0) {
        amountInput.max = coverage.toFixed(2);
        coverageHelp.textContent =
            "Maximum claim amount for this policy: ₱" +
            coverage.toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    } else {
        amountInput.removeAttribute("max");
        coverageHelp.textContent =
            "The requested amount must not exceed the selected policy's coverage.";
    }
}

if (policySelect) {
    policySelect.addEventListener("change", updateClaimCoverage);
    updateClaimCoverage();
}
</script>
</body>
</html>
