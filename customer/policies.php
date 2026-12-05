<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function e($value): string {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

$policies = [];
$pageError = null;

try {
    $stmt = $pdo->prepare("
        SELECT
            p.policy_id,
            p.policy_number,
            p.policy_status,
            p.coverage_amount,
            p.premium_amount,
            p.payment_frequency,
            p.effective_date,
            p.maturity_date,
            ip.plan_name
        FROM policies p
        INNER JOIN applications a ON p.application_id = a.application_id
        INNER JOIN customers c ON a.customer_id = c.customer_id
        INNER JOIN insurance_plans ip ON a.plan_id = ip.plan_id
        WHERE c.user_id = :user_id
        ORDER BY p.created_at DESC
    ");
    $stmt->execute(["user_id" => $_SESSION["user_id"]]);
    $policies = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Customer policies page failed: " . $e->getMessage());
    $pageError = "We couldn't load your policies right now. Please refresh the page or try again later.";
}

function policyStatusClass(string $status): string {
    return match (strtolower($status)) {
        "active" => "active",
        "lapsed" => "lapsed",
        "expired" => "expired",
        "matured" => "matured",
        "cancelled" => "cancelled",
        default => "default"
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Policies | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .main-content{padding:28px 32px 40px!important;min-width:0}
.policies-page{padding:0;max-width:none;width:100%;margin:0}
        .policies-heading{margin-bottom:28px}
        .policies-heading h1{margin:0 0 7px;color:#202B27;font-size:27px;font-weight:750;letter-spacing:-.45px}
        .policies-heading p{margin:0;color:#78827D;font-size:14px}
        .policies-section-heading{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:16px;max-width:795px;width:100%}
        .policies-section-heading h2{margin:0 0 5px;color:#202B27;font-size:19px;font-weight:700}
        .policies-section-heading p{margin:0;color:#78827D;font-size:13px}
        .policy-count{display:inline-flex;align-items:center;justify-content:center;gap:5px;padding:6px 11px;border:1px solid #E2E9E4;border-radius:30px;background:#fff;color:#536159;font-size:12px;font-weight:650;white-space:nowrap;flex:0 0 auto}
        .policy-count strong{color:#24594E}
        .policies-error{padding:15px 17px;border:1px solid #F0D2CE;border-radius:11px;background:#FFF5F3;color:#9B4037;font-size:13px;margin-bottom:18px}
        .policies-empty{min-height:270px;padding:42px 24px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;background:#fff;border:1px solid #E5EAE6;border-radius:15px;box-shadow:0 3px 12px rgba(27,55,43,.035)}
        .empty-illustration{width:58px;height:58px;display:flex;align-items:center;justify-content:center;margin-bottom:17px;border-radius:16px;background:#EAF3EF;color:#24594E}
        .empty-illustration svg{width:29px;height:29px}
        .policies-empty h3{margin:0 0 7px;color:#202B27;font-size:18px;font-weight:700}
        .policies-empty p{max-width:390px;margin:0 0 22px;color:#78827D;font-size:13px;line-height:1.65}
        .explore-button{display:inline-flex;align-items:center;justify-content:center;gap:9px;min-height:43px;padding:0 19px;border:1px solid #24594E;border-radius:9px;background:#24594E;color:#fff;text-decoration:none;font-size:13px;font-weight:700;box-shadow:0 3px 8px rgba(36,89,78,.12);transition:background .18s ease,transform .18s ease,box-shadow .18s ease}
        .explore-button:hover{background:#1B493F;transform:translateY(-1px);box-shadow:0 6px 13px rgba(36,89,78,.18)}
        .explore-button svg{width:16px;height:16px}
        .policies-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:17px;max-width:795px;width:100%}
        .policy-card-clean{overflow:hidden;background:#fff;border:1px solid #E5EAE6;border-radius:14px;box-shadow:0 3px 12px rgba(27,55,43,.035)}
        .policy-card-top{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;padding:20px 21px 17px;border-bottom:1px solid #EDF0ED}
        .policy-kicker{display:block;margin-bottom:7px;color:#78827D;font-size:10px;font-weight:750;letter-spacing:.09em}
        .policy-card-top h3{margin:0;color:#202B27;font-size:17px;font-weight:700}
        .policy-status-pill{display:inline-flex;align-items:center;gap:7px;min-height:27px;padding:0 10px;border-radius:20px;font-size:11px;font-weight:700;text-transform:capitalize;white-space:nowrap}
        .policy-status-pill:before{content:"";width:6px;height:6px;border-radius:50%;background:currentColor}
        .policy-status-pill.active{background:#E7F4EA;color:#287344}
        .policy-status-pill.lapsed{background:#FFF3D9;color:#946200}
        .policy-status-pill.expired{background:#EEF0EF;color:#65716A}
        .policy-status-pill.matured{background:#E8F0FA;color:#315F91}
        .policy-status-pill.cancelled{background:#FBE9E7;color:#A33B32}
        .policy-status-pill.default{background:#EEF0EF;color:#65716A}
        .policy-card-body{padding:18px 21px 20px}
        .policy-number-block{margin-bottom:17px}
        .policy-number-block span,.policy-coverage-block span,.policy-detail span{display:block;color:#78827D;font-size:11px;margin-bottom:5px}
        .policy-number-block strong{color:#34443B;font-size:13px;letter-spacing:.025em}
        .policy-coverage-block{padding:15px 16px;margin-bottom:17px;border-radius:10px;background:#F4F8F5}
        .policy-coverage-block strong{display:block;color:#24594E;font-size:25px;font-weight:750;letter-spacing:-.4px}
        .policy-details-clean{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
        .policy-detail strong{display:block;color:#34443B;font-size:12px;font-weight:700;overflow-wrap:anywhere}
        .policy-detail small{display:block;margin-top:3px;color:#78827D;font-size:10px}
        @media(max-width:1000px){.main-content{padding:24px 24px 34px!important}.policies-grid,.policies-section-heading{max-width:100%}}
        @media(max-width:600px){.main-content{padding:20px 15px 30px!important}.policies-heading h1{font-size:23px}.policies-section-heading{align-items:center;flex-wrap:nowrap;gap:9px}.policies-empty{min-height:245px;padding:32px 18px}.policy-card-top,.policy-card-body{padding-left:16px;padding-right:16px}.policy-details-clean{grid-template-columns:1fr 1fr;row-gap:16px}.policy-coverage-block strong{font-size:22px}}
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php require_once "../includes/customer-sidebar.php"; ?>

    <main class="main-content">
        <div class="policies-page">
            <header class="policies-heading">
                <h1>My Policies</h1>
                <p>View the details and status of your life insurance coverage.</p>
            </header>

            <?php if ($pageError): ?>
                <div class="policies-error"><?= e($pageError) ?></div>
            <?php endif; ?>

            <section aria-labelledby="insurance-policies-title">
                <div class="policies-section-heading">
                    <div>
                        <h2 id="insurance-policies-title">Insurance Policies</h2>
                        <p>Your approved life insurance policies are listed below.</p>
                    </div>
                    <div class="policy-count">
                        <strong><?= count($policies) ?></strong>
                        <?= count($policies) === 1 ? "policy" : "policies" ?>
                    </div>
                </div>

                <?php if ($pageError): ?>
                    <!-- Error message is displayed above; avoid presenting it as an empty account. -->
                <?php elseif (empty($policies)): ?>
                    <div class="policies-empty">
                        <div class="empty-illustration" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M4 7.5 12 3l8 4.5v9L12 21l-8-4.5z"></path>
                                <path d="M4.5 7.8 12 12l7.5-4.2M12 12v8.5"></path>
                                <path d="m9 5 8 4.5"></path>
                            </svg>
                        </div>
                        <h3>No policies yet</h3>
                        <p>Once your insurance application is approved and a policy is issued, its details will appear here.</p>
                        <a href="dashboard.php" class="explore-button">
                            Explore Insurance Plans
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M5 12h14M13 6l6 6-6 6"></path>
                            </svg>
                        </a>
                    </div>
                <?php else: ?>
                    <div class="policies-grid">
                        <?php foreach ($policies as $policy): ?>
                            <?php $status = strtolower((string)$policy["policy_status"]); ?>
                            <article class="policy-card-clean">
                                <div class="policy-card-top">
                                    <div>
                                        <span class="policy-kicker">INSURANCE POLICY</span>
                                        <h3><?= e($policy["plan_name"]) ?></h3>
                                    </div>
                                    <span class="policy-status-pill <?= e(policyStatusClass($status)) ?>">
                                        <?= e(str_replace("_", " ", $status)) ?>
                                    </span>
                                </div>

                                <div class="policy-card-body">
                                    <div class="policy-number-block">
                                        <span>Policy Number</span>
                                        <strong><?= e($policy["policy_number"]) ?></strong>
                                    </div>

                                    <div class="policy-coverage-block">
                                        <span>Coverage Amount</span>
                                        <strong>₱<?= number_format((float)$policy["coverage_amount"], 2) ?></strong>
                                    </div>

                                    <div class="policy-details-clean">
                                        <div class="policy-detail">
                                            <span>Premium Amount</span>
                                            <strong>₱<?= number_format((float)$policy["premium_amount"], 2) ?></strong>
                                            <small>Per <?= e($policy["payment_frequency"]) ?></small>
                                        </div>
                                        <div class="policy-detail">
                                            <span>Effective Date</span>
                                            <strong><?= e($policy["effective_date"] ? date("M d, Y", strtotime($policy["effective_date"])) : "—") ?></strong>
                                        </div>
                                        <div class="policy-detail">
                                            <span>Maturity Date</span>
                                            <strong><?= e($policy["maturity_date"] ? date("M d, Y", strtotime($policy["maturity_date"])) : "Not specified") ?></strong>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</div>
</body>
</html>
