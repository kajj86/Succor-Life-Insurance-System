
<?php
require_once __DIR__ . '/../config/session.php';

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

$userId = $_SESSION["user_id"];
$isReturningUser = !empty($_SESSION["is_returning_user"]);

try {
    // Get customer information
    $stmt = $pdo->prepare("
        SELECT customer_id, first_name, last_name
        FROM customers
        WHERE user_id = ?
    ");
    $stmt->execute([$userId]);
    $customer = $stmt->fetch();

    if (!$customer) {
        exit("Customer profile could not be found.");
    }

    $customerId = $customer["customer_id"];

    // Count applications
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM applications
        WHERE customer_id = ?
    ");
    $stmt->execute([$customerId]);
    $applicationCount = $stmt->fetchColumn();

    // Count active policies
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM policies p
        INNER JOIN applications a
            ON p.application_id = a.application_id
        WHERE a.customer_id = ?
        AND p.policy_status = 'active'
    ");
    $stmt->execute([$customerId]);
    $policyCount = $stmt->fetchColumn();

    // Count pending payments
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM payments pay
        INNER JOIN policies p
            ON pay.policy_id = p.policy_id
        INNER JOIN applications a
            ON p.application_id = a.application_id
        WHERE a.customer_id = ?
        AND pay.payment_status = 'pending'
    ");
    $stmt->execute([$customerId]);
    $pendingPayments = $stmt->fetchColumn();

    // Get available insurance plans
    $stmt = $pdo->query("
        SELECT *
        FROM insurance_plans
        WHERE plan_status = 'active'
        ORDER BY plan_id DESC
    ");
    $plans = $stmt->fetchAll();

    // Get recent applications
    $stmt = $pdo->prepare("
        SELECT
            a.application_number,
            a.application_status,
            a.submitted_at,
            ip.plan_name
        FROM applications a
        INNER JOIN insurance_plans ip
            ON a.plan_id = ip.plan_id
        WHERE a.customer_id = ?
        ORDER BY a.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([$customerId]);
    $applications = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log("Customer dashboard error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load your dashboard. Please try again later.");
}

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
</head>
<body>

<div class="dashboard-layout">

    <?php require_once "../includes/customer-sidebar.php"; ?>

    <!-- Main Content -->
    <main class="main-content" id="dashboard">

        <header class="topbar">
            <div>
                <h1>Dashboard</h1>
                <p>Welcome to your Succor customer portal.</p>
            </div>

            <div class="user-info">
                <?= escape($customer["first_name"] . " " . $customer["last_name"]) ?>
            </div>
        </header>

        <!-- Welcome -->
        <section class="welcome-card">
            <h2>
                <?= $isReturningUser ? "Welcome back, " : "Welcome, " ?>
                <?= escape($customer["first_name"]) ?>!
            </h2>

            <p>
                Manage your life insurance applications and policies
                in one convenient place.
            </p>
        </section>

        <!-- Summary Cards -->
        <section>
            <h2 class="section-title">Account Overview</h2>

            <div class="stats-grid">

                <div class="stat-card">
                    <span>Total Applications</span>
                    <h3><?= escape($applicationCount) ?></h3>
                </div>

                <div class="stat-card">
                    <span>Active Policies</span>
                    <h3><?= escape($policyCount) ?></h3>
                </div>

                <div class="stat-card">
                    <span>Pending Payments</span>
                    <h3><?= escape($pendingPayments) ?></h3>
                </div>

            </div>
        </section>

        <!-- Insurance Plans -->
        <section id="plans">
            <h2 class="section-title">Available Insurance Plans</h2>

            <div class="plans-grid">

                <?php if (count($plans) > 0): ?>

                    <?php foreach ($plans as $plan): ?>

                        <article class="plan-card">

                            <h3><?= escape($plan["plan_name"]) ?></h3>

                            <p class="plan-description">
                                <?= escape($plan["description"]) ?>
                            </p>

                            <p class="coverage">
                                Coverage Amount:
                                <strong>
                                    ₱<?= number_format((float)$plan["coverage_amount"], 2) ?>
                                </strong>
                            </p>

                            <p class="coverage">
                                Payment Frequency:
                                <strong>
                                    <?= escape(ucfirst($plan["payment_frequency"])) ?>
                                </strong>
                            </p>

                            <p class="premium">
                                ₱<?= number_format((float)$plan["premium_amount"], 2) ?>
                            </p>

                            <span class="plan-status">Available</span>

                                <a
                                    href="apply.php?plan_id=<?= (int)$plan['plan_id'] ?>"
                                    class="apply-button"
                                >
                                    Apply Now
                                </a>

                        </article>

                    <?php endforeach; ?>

                <?php else: ?>

                    <p>No insurance plans are currently available.</p>

                <?php endif; ?>

            </div>
        </section>

        <!-- Recent Applications -->
        <section id="applications">
            <h2 class="section-title">Recent Applications</h2>

            <div class="table-container">

                <table>
                    <thead>
                        <tr>
                            <th>Application Number</th>
                            <th>Insurance Plan</th>
                            <th>Date Submitted</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (count($applications) > 0): ?>

                            <?php foreach ($applications as $application): ?>

                                <tr>
                                    <td>
                                        <?= escape($application["application_number"]) ?>
                                    </td>

                                    <td>
                                        <?= escape($application["plan_name"]) ?>
                                    </td>

                                    <td>
                                        <?= $application["submitted_at"]
                                            ? escape(date("M d, Y", strtotime($application["submitted_at"])))
                                            : "Not submitted" ?>
                                    </td>

                                    <td>
                                        <?= escape(ucwords(str_replace(
                                            "_",
                                            " ",
                                            $application["application_status"]
                                        ))) ?>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>
                                <td colspan="4" class="empty-state">
                                    You don't have any applications yet.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>
                </table>

            </div>
        </section>

    </main>

</div>

</body>
</html>
