
<?php
require_once "../config/database.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "customer") {
    header("Location: ../auth/login.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT
        a.application_id,
        a.application_number,
        a.application_status,
        a.coverage_amount,
        a.premium_amount,
        a.payment_frequency,
        a.submitted_at,
        a.reviewed_at,
        a.rejection_reason,
        ip.plan_name
    FROM applications a
    INNER JOIN customers c
        ON a.customer_id = c.customer_id
    INNER JOIN insurance_plans ip
        ON a.plan_id = ip.plan_id
    WHERE c.user_id = ?
    ORDER BY a.created_at DESC
");

$stmt->execute([$_SESSION["user_id"]]);
$applications = $stmt->fetchAll();

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function statusClass($status) {
    return match ($status) {
        "approved" => "status-approved",
        "rejected" => "status-rejected",
        "pending" => "status-pending",
        "under_review" => "status-review",
        "cancelled" => "status-cancelled",
        default => ""
    };
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Applications | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">

    <style>
        .application-list {
            display: grid;
            gap: 20px;
        }

        .application-card {
            background: #fff;
            border: 1px solid #e1e8e4;
            border-radius: 14px;
            padding: 24px;
        }

        .application-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .application-header h3 {
            margin: 0;
            color: #153c35;
        }

        .application-info {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .info-item small {
            display: block;
            color: #78827d;
            margin-bottom: 5px;
        }

        .info-item strong {
            color: #202b27;
        }

        .application-status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            text-transform: capitalize;
        }

        .status-approved {
            background: #dcebe4;
            color: #24594e;
        }

        .status-pending {
            background: #fff1cc;
            color: #8a6200;
        }

        .status-review {
            background: #e5edff;
            color: #315b9b;
        }

        .status-rejected {
            background: #fce4e4;
            color: #a33131;
        }

        .status-cancelled {
            background: #eeeeee;
            color: #555;
        }

        .rejection-reason {
            margin-top: 18px;
            padding: 14px;
            background: #fceeee;
            border-radius: 8px;
            color: #8c3030;
        }

        .empty-state {
            padding: 35px;
            background: #fff;
            border: 1px solid #e1e8e4;
            border-radius: 14px;
            text-align: center;
        }

        @media (max-width: 600px) {
            .application-info {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<div class="dashboard-container">

    <?php require_once "../includes/customer-sidebar.php"; ?>

    <main class="main-content">

        <header class="topbar">
            <div>
                <h2>My Applications</h2>
                <p>Track the status of your insurance applications.</p>
            </div>
        </header>

        <section class="content-section">

            <div class="section-heading">
                <div>
                    <h2>Application History</h2>
                    <p>View your submitted insurance applications.</p>
                </div>
            </div>

            <?php if (empty($applications)): ?>

                <div class="empty-state">
                    <h3>No applications found</h3>
                    <p>You haven't submitted an insurance application yet.</p>
                    <a href="dashboard.php" class="apply-button">
                        Explore Insurance Plans
                    </a>
                </div>

            <?php else: ?>

                <div class="application-list">

                    <?php foreach ($applications as $application): ?>

                        
<article class="application-card">

    <div class="application-card-header">
        <div>
            <span class="application-label">INSURANCE APPLICATION</span>
            <h3><?= e($application["plan_name"]) ?></h3>
        </div>

        <span class="application-status <?= e(statusClass($application["application_status"])) ?>">
            <span class="application-status-dot"></span>
            <?= e(str_replace("_", " ", ucfirst($application["application_status"]))) ?>
        </span>
    </div>

    <div class="application-number">
        <span>Application Number</span>
        <strong><?= e($application["application_number"]) ?></strong>
    </div>

    <div class="application-coverage">
        <span>Coverage Amount</span>
        <h2>₱<?= number_format((float)$application["coverage_amount"], 2) ?></h2>
    </div>

    <div class="application-details">

        <div class="application-detail-item">
            <span>Premium Amount</span>
            <strong>
                ₱<?= number_format((float)$application["premium_amount"], 2) ?>
            </strong>
            <small>/ <?= e($application["payment_frequency"]) ?></small>
        </div>

        <div class="application-detail-item">
            <span>Date Submitted</span>
            <strong>
                <?= e($application["submitted_at"] ?? "Not submitted") ?>
            </strong>
        </div>

        <div class="application-detail-item">
            <span>Date Reviewed</span>
            <strong>
                <?= e($application["reviewed_at"] ?? "Not reviewed yet") ?>
            </strong>
        </div>

    </div>

    <?php if (
        $application["application_status"] === "rejected"
        && !empty($application["rejection_reason"])
    ): ?>

        <div class="application-rejection">
            <strong>Reason for Rejection</strong>
            <p><?= e($application["rejection_reason"]) ?></p>
        </div>

    <?php endif; ?>

</article>


                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </section>

    </main>

</div>

</body>
</html>
