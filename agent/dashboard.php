
<?php
require_once __DIR__ . '/../config/session.php';

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "agent"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

$userId = (int) $_SESSION["user_id"];

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

try {
    // Get agent profile
    $stmt = $pdo->prepare("
        SELECT agent_id, first_name, last_name, employee_number
        FROM agents
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $agent = $stmt->fetch();

    if (!$agent) {
        exit("Agent profile could not be found.");
    }

    $agentId = (int)$agent["agent_id"];

    // Count assigned applications
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM applications
        WHERE agent_id = ?
    ");
    $stmt->execute([$agentId]);
    $totalApplications = $stmt->fetchColumn();

    // Count pending and under-review applications
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM applications
        WHERE agent_id = ?
        AND application_status IN ('pending', 'under_review')
    ");
    $stmt->execute([$agentId]);
    $pendingApplications = $stmt->fetchColumn();

    // Count approved applications
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM applications
        WHERE agent_id = ?
        AND application_status = 'approved'
    ");
    $stmt->execute([$agentId]);
    $approvedApplications = $stmt->fetchColumn();

    // Get assigned applications
    $stmt = $pdo->prepare("
        SELECT
            a.application_id,
            a.application_number,
            a.application_status,
            a.submitted_at,
            a.coverage_amount,
            a.premium_amount,
            a.payment_frequency,
            c.first_name,
            c.last_name,
            ip.plan_name
        FROM applications a
        INNER JOIN customers c
            ON a.customer_id = c.customer_id
        INNER JOIN insurance_plans ip
            ON a.plan_id = ip.plan_id
        WHERE a.agent_id = ?
        ORDER BY a.created_at DESC
    ");
    $stmt->execute([$agentId]);
    $applications = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Agent dashboard error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the agent dashboard.");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Agent Dashboard | Succor</title>

    <link rel="stylesheet" href="../assets/css/dashboard.css">

</head>

<body>

<div class="dashboard-layout">

    <?php require_once "../includes/agent-sidebar.php"; ?>

    <!-- Main Content -->
    <main class="main-content" id="dashboard">

        <header class="topbar">
            <div>
                <h1>Agent Dashboard</h1>
                <p>Manage and review your assigned applications.</p>
            </div>

            <div class="user-info">
                <?= escape($agent["first_name"] . " " . $agent["last_name"]) ?>
            </div>
        </header>

        <!-- Welcome -->
        <section class="welcome-card">
            <h2>
                Welcome back, <?= escape($agent["first_name"]) ?>!
            </h2>

            <p>
                Review customer applications and help them through
                their insurance application process.
            </p>

            <p class="agent-employee-number">
                Employee Number: <?= escape($agent["employee_number"]) ?>
            </p>
        </section>

        <!-- Overview -->
        <section>
            <h2 class="section-title">Application Overview</h2>

            <div class="stats-grid">

                <div class="stat-card">
                    <span>Total Assigned Applications</span>
                    <h3><?= escape($totalApplications) ?></h3>
                </div>

                <div class="stat-card">
                    <span>Pending Reviews</span>
                    <h3><?= escape($pendingApplications) ?></h3>
                </div>

                <div class="stat-card">
                    <span>Approved Applications</span>
                    <h3><?= escape($approvedApplications) ?></h3>
                </div>

            </div>
        </section>

        <!-- Assigned Applications -->
        <section id="applications">

            <h2 class="section-title">Assigned Applications</h2>

            <div class="application-list">

                <?php if (count($applications) > 0): ?>

                    <?php foreach ($applications as $application): ?>

                        <?php
                        $status = $application["application_status"];

                        $statusClass = "";

                        if ($status === "approved") {
                            $statusClass = "status-approved";
                        } elseif ($status === "rejected") {
                            $statusClass = "status-rejected";
                        }
                        ?>

                        <article class="application-card">

                            <div class="application-header">

                                <div>
                                    <h3>
                                        <?= escape($application["application_number"]) ?>
                                    </h3>

                                    <p>
                                        Customer:
                                        <?= escape(
                                            $application["first_name"] . " " .
                                            $application["last_name"]
                                        ) ?>
                                    </p>

                                    <p>
                                        Plan: <?= escape($application["plan_name"]) ?>
                                    </p>
                                </div>

                                <span class="status-badge <?= $statusClass ?>">
                                    <?= escape(ucwords(str_replace("_", " ", $status))) ?>
                                </span>

                            </div>

                            <div class="application-details">

                                <div>
                                    <span class="detail-label">Coverage Amount</span>
                                    <span class="detail-value">
                                        ₱<?= number_format(
                                            (float)$application["coverage_amount"],
                                            2
                                        ) ?>
                                    </span>
                                </div>

                                

                                <div>
                                    <span class="detail-label">Premium</span>
                                    <span class="detail-value">
                                        ₱<?= number_format(
                                            (float)$application["premium_amount"],
                                            2
                                        ) ?>
                                    </span>
                                </div>

                                <div>
                                    <span class="detail-label">Submitted</span>
                                    <span class="detail-value">
                                        <?= $application["submitted_at"]
                                            ? escape(date(
                                                "M d, Y",
                                                strtotime($application["submitted_at"])
                                            ))
                                            : "Not submitted" ?>
                                    </span>
                                </div>

                            </div>

                            <div class="review-action">
                                <a
                                    href="review-application.php?id=<?= (int)$application['application_id'] ?>"
                                    class="apply-button review-button"
                                >
                                    Review Application
                                </a>
                            </div>

                        </article>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="empty-state">
                        <h3>No Assigned Applications</h3>
                        <p class="empty-state-message">
                            Applications assigned to you will appear here.
                        </p>
                    </div>

                <?php endif; ?>

            </div>

        </section>

    </main>

</div>

</body>
</html>
