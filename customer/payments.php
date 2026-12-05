
<?php
require_once "../config/database.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "customer") {
    header("Location: ../auth/login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$success = "";
$error = "";

// Generate CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Process simulated payment
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $policyId = filter_input(INPUT_POST, "policy_id", FILTER_VALIDATE_INT);

        if (!$policyId || $policyId < 1) {
            $error = "Invalid policy selected.";
        } else {

            try {
                $pdo->beginTransaction();

                // Verify policy belongs to logged-in customer
                $stmt = $pdo->prepare("
                    SELECT p.*
                    FROM policies p
                    INNER JOIN applications a
                        ON p.application_id = a.application_id
                    INNER JOIN customers c
                        ON a.customer_id = c.customer_id
                    WHERE p.policy_id = ?
                    AND c.user_id = ?
                    AND p.policy_status = 'active'
                    FOR UPDATE
                ");

                $stmt->execute([$policyId, $_SESSION["user_id"]]);
                $policy = $stmt->fetch();

                if (!$policy) {
                    throw new Exception("Policy not found or is not active.");
                }

                // Prevent more than one successful payment per calendar month
                $stmt = $pdo->prepare("
                    SELECT payment_id
                    FROM payments
                    WHERE policy_id = ?
                    AND payment_status = 'paid'
                    AND payment_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                    AND payment_date < DATE_ADD(
                        DATE_FORMAT(CURDATE(), '%Y-%m-01'),
                        INTERVAL 1 MONTH
                    )
                    LIMIT 1
                ");

                $stmt->execute([$policyId]);

                if ($stmt->fetch()) {
                    throw new Exception(
                        "This policy has already been paid for this month."
                    );
                }

                // Generate simulated transaction reference
                $reference = "SIM-" . date("Ymd") . "-"
                    . strtoupper(bin2hex(random_bytes(4)));

                // Insert simulated payment
                $stmt = $pdo->prepare("
                    INSERT INTO payments (
                        policy_id,
                        transaction_reference,
                        amount,
                        payment_method,
                        payment_status,
                        payment_date,
                        due_date
                    )
                    VALUES (?, ?, ?, 'simulated', 'paid', NOW(), CURDATE())
                ");

                $stmt->execute([
                    $policyId,
                    $reference,
                    $policy["premium_amount"]
                ]);

                $paymentId = $pdo->lastInsertId();

                // Record activity
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        user_id,
                        action,
                        description
                    )
                    VALUES (?, ?, ?)
                ");

                $stmt->execute([
                    $_SESSION["user_id"],
                    "Simulated Payment",
                    "Simulated premium payment completed. Reference: " . $reference
                ]);

                $pdo->commit();

                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                header("Location: payments.php?success=1");
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("Payment processing error: " . $e->getMessage());

                $error = $e instanceof Exception
                    ? $e->getMessage()
                    : "Unable to process payment. Please try again.";
            }
        }
    }
}

if (isset($_GET["success"])) {
    $success = "Simulated payment completed successfully!";
}

// Fetch customer's active policies
$stmt = $pdo->prepare("
    SELECT
        p.policy_id,
        p.policy_number,
        p.premium_amount,
        p.payment_frequency,
        ip.plan_name
    FROM policies p
    INNER JOIN applications a
        ON p.application_id = a.application_id
    INNER JOIN customers c
        ON a.customer_id = c.customer_id
    INNER JOIN insurance_plans ip
        ON a.plan_id = ip.plan_id
    WHERE c.user_id = ?
    AND p.policy_status = 'active'
    ORDER BY p.created_at DESC
");

$stmt->execute([$_SESSION["user_id"]]);
$policies = $stmt->fetchAll();

// Fetch payment history
$stmt = $pdo->prepare("
    SELECT
        py.payment_id,
        py.transaction_reference,
        py.amount,
        py.payment_method,
        py.payment_status,
        py.payment_date,
        py.due_date,
        p.policy_number
    FROM payments py
    INNER JOIN policies p
        ON py.policy_id = p.policy_id
    INNER JOIN applications a
        ON p.application_id = a.application_id
    INNER JOIN customers c
        ON a.customer_id = c.customer_id
    WHERE c.user_id = ?
    ORDER BY py.created_at DESC
");

$stmt->execute([$_SESSION["user_id"]]);
$payments = $stmt->fetchAll();

// Check policies already paid this month
$stmt = $pdo->prepare("
    SELECT DISTINCT py.policy_id
    FROM payments py
    INNER JOIN policies p
        ON py.policy_id = p.policy_id
    INNER JOIN applications a
        ON p.application_id = a.application_id
    INNER JOIN customers c
        ON a.customer_id = c.customer_id
    WHERE c.user_id = ?
    AND py.payment_status = 'paid'
    AND py.payment_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
    AND py.payment_date < DATE_ADD(
        DATE_FORMAT(CURDATE(), '%Y-%m-01'),
        INTERVAL 1 MONTH
    )
");

$stmt->execute([$_SESSION["user_id"]]);
$paidPolicies = array_column($stmt->fetchAll(), "policy_id");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payments | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">

    <style>
        
        /* =================================
        CUSTOMER PAYMENTS PAGE
        ================================= */

        .content-section {
            margin-bottom: 36px;
        }

        .section-heading {
            margin-bottom: 22px;
        }

        .section-heading h2 {
            color: #202B27;
            font-size: 22px;
            margin-bottom: 6px;
        }

        .section-heading p {
            color: #78827D;
            font-size: 14px;
        }

        /* PAYMENT NOTIFICATIONS */

        .payment-notice {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 15px 18px;
            border-radius: 10px;
            margin: 20px 0 24px;
            font-size: 14px;
            font-weight: 500;
        }

        .payment-success {
            background: #E5F2EB;
            border: 1px solid #CDE4D6;
            color: #24594E;
        }

        .payment-error {
            background: #FCEEEE;
            border: 1px solid #F2D0D0;
            color: #A33131;
        }

        /* PAYMENT CARDS */

        .payment-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 480px));
            gap: 24px;
            margin: 24px 0 36px;
        }

        .payment-card {
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 16px;
            padding: 28px;
            box-shadow: 0 4px 15px rgba(21, 60, 53, 0.04);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .payment-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 24px rgba(21, 60, 53, 0.08);
        }

        .payment-label {
            display: block;
            color: #78827D;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1px;
            margin-bottom: 9px;
        }

        .payment-card h3 {
            color: #153C35;
            font-size: 21px;
            margin: 0 0 20px;
        }

        .payment-number {
            display: flex;
            flex-direction: column;
            gap: 6px;
            background: #F7F9F7;
            border-radius: 10px;
            padding: 16px;
            color: #78827D;
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .payment-number strong {
            color: #202B27;
            font-size: 14px;
        }

        .payment-amount {
            color: #24594E;
            font-size: 30px;
            font-weight: 700;
            margin: 24px 0;
        }

        .payment-amount small {
            color: #78827D;
            font-size: 13px;
            font-weight: 400;
        }

        /* PAYMENT BUTTON */

        .payment-button {
            width: 100%;
            padding: 14px 18px;
            margin-top: 4px;
            border: none;
            border-radius: 9px;
            background: #24594E;
            color: #FFFFFF;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s ease;
        }

        .payment-button:hover:not(:disabled) {
            background: #153C35;
        }

        .payment-button:disabled {
            background: #E5F2EB;
            color: #24594E;
            cursor: not-allowed;
            opacity: 1;
        }

        /* PAYMENT HISTORY TABLE */

        .payment-table-wrapper {
            width: 100%;
            overflow-x: auto;
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 14px;
            margin-top: 20px;
            box-shadow: 0 4px 15px rgba(21, 60, 53, 0.03);
        }

        .payment-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        .payment-table th {
            padding: 17px 20px;
            background: #F7F9F7;
            color: #78827D;
            font-size: 12px;
            font-weight: 600;
            text-align: left;
            white-space: nowrap;
        }

        .payment-table td {
            padding: 18px 20px;
            color: #35423C;
            font-size: 13px;
            border-top: 1px solid #E8EDE9;
            white-space: nowrap;
        }

        .payment-table tbody tr {
            transition: background 0.2s ease;
        }

        .payment-table tbody tr:hover {
            background: #FAFCFA;
        }

        /* PAYMENT STATUS */

        .payment-status {
            display: inline-flex;
            align-items: center;
            padding: 7px 12px;
            border-radius: 30px;
            font-size: 12px;
            font-weight: 600;
        }

        .payment-paid {
            background: #E5F2EB;
            color: #24594E;
        }

        .payment-pending {
            background: #FFF1CC;
            color: #8A6200;
        }

        .payment-failed {
            background: #FCE4E4;
            color: #A33131;
        }

        .payment-refunded {
            background: #E5EDFF;
            color: #315B9B;
        }

        /* EMPTY STATE */

        .empty-payment {
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 14px;
            padding: 40px 24px;
            text-align: center;
            color: #78827D;
        }

        .empty-payment h3 {
            color: #153C35;
            margin-bottom: 8px;
        }

        .empty-payment p {
            font-size: 14px;
            line-height: 1.6;
        }

        /* RESPONSIVE */

        @media (max-width: 600px) {
            .payment-grid {
                grid-template-columns: 1fr;
            }

            .payment-card {
                padding: 22px;
            }

            .payment-amount {
                font-size: 26px;
            }

            .payment-notice {
                align-items: flex-start;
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
                <h2>Payments</h2>
                <p>Manage your insurance premium payments.</p>
            </div>
        </header>

        <section class="content-section">

            <div class="section-heading">
                <div>
                    <h2>Premium Payments</h2>
                    <p>View your active policies and make simulated payments.</p>
                </div>
            </div>

            <?php if ($success): ?>
                <div class="payment-notice payment-success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="payment-notice payment-error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <div class="payment-grid">

                <?php foreach ($policies as $policy): ?>

                    <?php $alreadyPaid = in_array(
                        $policy["policy_id"],
                        $paidPolicies
                    ); ?>

                    <div class="payment-card">

                        <span class="payment-label">ACTIVE INSURANCE POLICY</span>

                        <h3><?= e($policy["plan_name"]) ?></h3>

                        <div class="payment-number">
                            <span>Policy Number</span><br>
                            <strong><?= e($policy["policy_number"]) ?></strong>
                        </div>

                        <div class="payment-amount">
                            ₱<?= number_format((float)$policy["premium_amount"], 2) ?>
                            <small>/ <?= e($policy["payment_frequency"]) ?></small>
                        </div>

                        <?php if ($alreadyPaid): ?>

                            <button class="payment-button" disabled>
                                Paid This Month
                            </button>

                        <?php else: ?>

                            <form method="POST" onsubmit="return confirm('Confirm this simulated premium payment? No real money will be charged.');">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e($_SESSION["csrf_token"]) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="policy_id"
                                    value="<?= (int)$policy["policy_id"] ?>"
                                >

                                <button type="submit" class="payment-button">
                                    Make Simulated Payment
                                </button>

                            </form>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>

            </div>

            <?php if (empty($policies)): ?>
                <div class="empty-payment">
                    <h3>No active policies</h3>
                    <p>You need an approved and active policy before making a payment.</p>
                </div>
            <?php endif; ?>

        </section>

        <section class="content-section">

            <div class="section-heading">
                <div>
                    <h2>Payment History</h2>
                    <p>Review your previous premium transactions.</p>
                </div>
            </div>

            <?php if (empty($payments)): ?>

                <div class="empty-payment">
                    <h3>No payment records yet</h3>
                    <p>Your payment transactions will appear here.</p>
                </div>

            <?php else: ?>

                <div class="payment-table-wrapper">

                    <table class="payment-table">

                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Policy Number</th>
                                <th>Amount</th>
                                <th>Payment Date</th>
                                <th>Method</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($payments as $payment): ?>

                                <tr>
                                    <td><?= e($payment["transaction_reference"]) ?></td>

                                    <td><?= e($payment["policy_number"]) ?></td>

                                    <td>
                                        ₱<?= number_format((float)$payment["amount"], 2) ?>
                                    </td>

                                    <td>
                                        <?= e($payment["payment_date"] ?? "Not paid") ?>
                                    </td>

                                    <td><?= e(ucfirst($payment["payment_method"])) ?></td>

                                    <td>
                                        <span class="payment-status payment-<?= e($payment["payment_status"]) ?>">
                                            <?= e(ucfirst($payment["payment_status"])) ?>
                                        </span>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

    </main>

</div>

</body>
</html>
