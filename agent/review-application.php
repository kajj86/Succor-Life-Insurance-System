
<?php
session_start();

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "agent"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$userId = (int)$_SESSION["user_id"];
$applicationId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $applicationId = filter_input(INPUT_POST, "application_id", FILTER_VALIDATE_INT);
}

if (!$applicationId || $applicationId < 1) {
    http_response_code(400);
    exit("Invalid application.");
}

$errors = [];

try {
    // Get the logged-in agent
    $stmt = $pdo->prepare("
        SELECT agent_id, first_name, last_name
        FROM agents
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $agent = $stmt->fetch();

    if (!$agent) {
        exit("Agent profile not found.");
    }

    $agentId = (int)$agent["agent_id"];

    // Verify that this application is assigned to this agent
    $stmt = $pdo->prepare("
        SELECT
            a.*,
            c.first_name AS customer_first_name,
            c.last_name AS customer_last_name,
            c.user_id AS customer_user_id,
            c.middle_name,
            c.birth_date AS customer_birth_date,
            c.gender,
            c.phone AS customer_phone,
            c.address AS customer_address,
            c.occupation,
            u.email AS customer_email,
            ip.plan_name,
            ip.description AS plan_description
        FROM applications a
        INNER JOIN customers c
            ON a.customer_id = c.customer_id
        INNER JOIN users u
            ON c.user_id = u.user_id
        INNER JOIN insurance_plans ip
            ON a.plan_id = ip.plan_id
        WHERE a.application_id = ?
          AND a.agent_id = ?
        LIMIT 1
    ");

    $stmt->execute([$applicationId, $agentId]);
    $application = $stmt->fetch();

    if (!$application) {
        http_response_code(404);
        exit("Application not found or not assigned to you.");
    }

    // Retrieve beneficiary
    $stmt = $pdo->prepare("
        SELECT *
        FROM beneficiaries
        WHERE application_id = ?
        ORDER BY beneficiary_id ASC
    ");
    $stmt->execute([$applicationId]);
    $beneficiaries = $stmt->fetchAll();

    // Process approval or rejection
    if ($_SERVER["REQUEST_METHOD"] === "POST") {

        $token = $_POST["csrf_token"] ?? "";

        if (
            !is_string($token) ||
            !hash_equals($_SESSION["csrf_token"] ?? "", $token)
        ) {
            $errors[] = "Invalid form request. Refresh and try again.";
        }

        $decision = $_POST["decision"] ?? "";
        $decisionReason = trim($_POST["decision_reason"] ?? "");

        if (!in_array($decision, ["approved", "rejected"], true)) {
            $errors[] = "Invalid application decision.";
        }

        if ($decision === "rejected" && $decisionReason === "") {
            $errors[] = "A rejection reason is required.";
        }

        if (strlen($decisionReason) > 1000) {
            $errors[] = "The decision reason must not exceed 1,000 characters.";
        }

        if (
            !in_array(
                $application["application_status"],
                ["pending", "under_review"],
                true
            )
        ) {
            $errors[] = "This application has already been processed.";
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // Lock application record to prevent simultaneous decisions
                $stmt = $pdo->prepare("
                    SELECT application_status
                    FROM applications
                    WHERE application_id = ?
                      AND agent_id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$applicationId, $agentId]);
                $currentApplication = $stmt->fetch();

                if (
                    !$currentApplication ||
                    !in_array(
                        $currentApplication["application_status"],
                        ["pending", "under_review"],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        "This application has already been processed."
                    );
                }

                // Approve application and create policy
                if ($decision === "approved") {

                    $policyNumber = "POL-" .
                        date("Ymd") . "-" .
                        strtoupper(bin2hex(random_bytes(4)));

                    $stmt = $pdo->prepare("
                        INSERT INTO policies (
                            policy_number,
                            application_id,
                            policy_status,
                            coverage_amount,
                            premium_amount,
                            payment_frequency,
                            effective_date
                        ) VALUES (?, ?, 'active', ?, ?, ?, CURDATE())
                    ");

                    $stmt->execute([
                        $policyNumber,
                        $applicationId,
                        $application["coverage_amount"],
                        $application["premium_amount"],
                        $application["payment_frequency"]
                    ]);

                    $stmt = $pdo->prepare("
                        UPDATE applications
                        SET application_status = 'approved',
                            reviewed_at = NOW(),
                            rejection_reason = NULL
                        WHERE application_id = ?
                          AND agent_id = ?
                    ");

                    $stmt->execute([$applicationId, $agentId]);

                } else {

                    // Reject application
                    $stmt = $pdo->prepare("
                        UPDATE applications
                        SET application_status = 'rejected',
                            reviewed_at = NOW(),
                            rejection_reason = ?
                        WHERE application_id = ?
                          AND agent_id = ?
                    ");

                    $stmt->execute([
                        $decisionReason,
                        $applicationId,
                        $agentId
                    ]);
                }

                // Record agent activity
                $activityDescription = $decision === "approved"
                    ? "Approved application " . $application["application_number"]
                    : "Rejected application " . $application["application_number"];

                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, action, description)
                    VALUES (?, ?, ?)
                ");

                $stmt->execute([
                    $userId,
                    strtoupper($decision) . "_APPLICATION",
                    $activityDescription
                ]);

                // Notify customer
                $notificationTitle = $decision === "approved"
                    ? "Application Approved"
                    : "Application Rejected";

                $notificationMessage = $decision === "approved"
                    ? "Your application " . $application["application_number"] .
                      " has been approved. Your policy record has been created."
                    : "Your application " . $application["application_number"] .
                      " was rejected. Reason: " . $decisionReason;

                $stmt = $pdo->prepare("
                    INSERT INTO notifications (
                        user_id,
                        title,
                        message,
                        notification_type
                    )
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->execute([
                    $application["customer_user_id"],
                    $notificationTitle,
                    $notificationMessage,
                    "application"
                ]);

                $pdo->commit();

                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                header(
                    "Location: review-application.php?id=" .
                    $applicationId . "&result=" . $decision
                );
                exit;

            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("Application review error: " . $e->getMessage());
                $errors[] = "Unable to process this application. Please check the application status and try again.";
            }
        }

        // Refresh the application after an unsuccessful submission
        $stmt = $pdo->prepare("
            SELECT *
            FROM applications
            WHERE application_id = ?
              AND agent_id = ?
        ");
        $stmt->execute([$applicationId, $agentId]);
        $application = array_merge($application, $stmt->fetch() ?: []);
    }

} catch (PDOException $e) {
    error_log("Review page error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the application review page.");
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

    <title>Review Application | Succor</title>

    <link rel="stylesheet" href="../assets/css/dashboard.css">

    <style>
        .review-container {
            max-width: 950px;
            margin: 0 auto;
        }

        .back-link {
            display: inline-block;
            color: #24594E;
            text-decoration: none;
            margin-bottom: 22px;
            font-size: 14px;
        }

        .review-card {
            background: white;
            border: 1px solid #E5EAE6;
            border-radius: 13px;
            padding: 25px;
            margin-bottom: 20px;
        }

        .review-card h2 {
            color: #153C35;
            font-size: 18px;
            margin-bottom: 20px;
        }

        .review-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
        }

        .review-item span {
            display: block;
            color: #78827D;
            font-size: 12px;
            margin-bottom: 6px;
        }

        .review-item strong {
            font-size: 14px;
            color: #202B27;
            overflow-wrap: anywhere;
        }

        .beneficiary-box {
            background: #F0F6F2;
            border: 1px solid #DCEBE4;
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 12px;
        }

        .status {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 20px;
            background: #FFF1D8;
            color: #8A5B13;
            font-size: 12px;
        }

        .status-approved {
            background: #DCEBE4;
            color: #24594E;
        }

        .status-rejected {
            background: #FCE7E5;
            color: #A52E25;
        }

        .decision-input {
            width: 100%;
            min-height: 110px;
            padding: 12px;
            border: 1px solid #DCE3DE;
            border-radius: 8px;
            font: inherit;
            resize: vertical;
        }

        .decision-actions {
            display: flex;
            gap: 12px;
            margin-top: 18px;
        }

        .decision-button {
            flex: 1;
            padding: 13px;
            border: none;
            border-radius: 8px;
            color: white;
            font-weight: 600;
            cursor: pointer;
        }

        .approve-button {
            background: #24594E;
        }

        .approve-button:hover {
            background: #153C35;
        }

        .reject-button {
            background: #A52E25;
        }

        .reject-button:hover {
            background: #82231D;
        }

        .error-message {
            background: #FFF0EF;
            border: 1px solid #F3C7C3;
            color: #A52E25;
            border-radius: 9px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .success-message {
            background: #EAF5EE;
            border: 1px solid #C9E4D1;
            color: #24594E;
            border-radius: 9px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .reason-box {
            background: #FFF0EF;
            border-radius: 8px;
            padding: 15px;
            color: #82231D;
            font-size: 13px;
            margin-top: 15px;
        }

        @media (max-width: 650px) {
            .review-grid {
                grid-template-columns: 1fr;
            }

            .decision-actions {
                flex-direction: column;
            }
        }
    </style>
</head>

<body>

<main class="main-content" style="margin-left:0;width:100%;">

    <div class="review-container">

        <a href="dashboard.php#applications" class="back-link">
            ← Back to Agent Dashboard
        </a>

        <header class="topbar">
            <div>
                <h1>Application Review</h1>
                <p>Review customer information and application details.</p>
            </div>
        </header>

        <?php if ($result === "approved"): ?>
            <div class="success-message">
                <strong>Application approved successfully.</strong>
                A policy record has been created.
            </div>
        <?php elseif ($result === "rejected"): ?>
            <div class="success-message">
                <strong>Application rejected.</strong>
                The customer has been notified.
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="error-message">
                <strong>Please check:</strong>
                <ul style="margin:10px 0 0 20px;">
                    <?php foreach ($errors as $error): ?>
                        <li><?= escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Application Information -->
        <section class="review-card">
            <h2>Application Information</h2>

            <div class="review-grid">
                <div class="review-item">
                    <span>Application Number</span>
                    <strong><?= escape($application["application_number"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Application Status</span>
                    <strong>
                        <span class="status status-<?= escape($application["application_status"]) ?>">
                            <?= escape(ucwords(str_replace("_", " ", $application["application_status"]))) ?>
                        </span>
                    </strong>
                </div>

                <div class="review-item">
                    <span>Submission Date</span>
                    <strong><?= escape($application["submitted_at"] ?: "Not submitted") ?></strong>
                </div>

                <div class="review-item">
                    <span>Insurance Plan</span>
                    <strong><?= escape($application["plan_name"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Coverage Amount</span>
                    <strong>₱<?= number_format((float)$application["coverage_amount"], 2) ?></strong>
                </div>

                <div class="review-item">
                    <span>Premium</span>
                    <strong>
                        ₱<?= number_format((float)$application["premium_amount"], 2) ?>
                        / <?= escape($application["payment_frequency"]) ?>
                    </strong>
                </div>
            </div>

            <?php if (!empty($application["rejection_reason"])): ?>
                <div class="reason-box">
                    <strong>Rejection Reason:</strong>
                    <p><?= escape($application["rejection_reason"]) ?></p>
                </div>
            <?php endif; ?>
        </section>

        <!-- Customer Information -->
        <section class="review-card">
            <h2>Customer Information</h2>

            <div class="review-grid">
                <div class="review-item">
                    <span>Full Name</span>
                    <strong>
                        <?= escape(
                            $application["customer_first_name"] . " " .
                            $application["middle_name"] . " " .
                            $application["customer_last_name"]
                        ) ?>
                    </strong>
                </div>

                <div class="review-item">
                    <span>Email Address</span>
                    <strong><?= escape($application["customer_email"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Birth Date</span>
                    <strong><?= escape($application["customer_birth_date"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Gender</span>
                    <strong><?= escape($application["gender"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Phone Number</span>
                    <strong><?= escape($application["customer_phone"]) ?></strong>
                </div>

                <div class="review-item">
                    <span>Occupation</span>
                    <strong><?= escape($application["occupation"]) ?></strong>
                </div>

                <div class="review-item" style="grid-column:1/-1;">
                    <span>Address</span>
                    <strong><?= escape($application["customer_address"]) ?></strong>
                </div>
            </div>
        </section>

        <!-- Beneficiary Information -->
        <section class="review-card">
            <h2>Beneficiary Information</h2>

            <?php if (count($beneficiaries) > 0): ?>

                <?php foreach ($beneficiaries as $beneficiary): ?>

                    <div class="beneficiary-box">

                        <div class="review-grid">

                            <div class="review-item">
                                <span>Full Name</span>
                                <strong>
                                    <?= escape(
                                        $beneficiary["first_name"] . " " .
                                        $beneficiary["last_name"]
                                    ) ?>
                                </strong>
                            </div>

                            <div class="review-item">
                                <span>Relationship</span>
                                <strong><?= escape($beneficiary["relationship"]) ?></strong>
                            </div>

                            <div class="review-item">
                                <span>Birth Date</span>
                                <strong><?= escape($beneficiary["birth_date"]) ?></strong>
                            </div>

                            <div class="review-item">
                                <span>Contact Number</span>
                                <strong><?= escape($beneficiary["contact_number"]) ?></strong>
                            </div>

                            <div class="review-item">
                                <span>Allocation</span>
                                <strong><?= escape($beneficiary["allocation_percentage"]) ?>%</strong>
                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <p>No beneficiary information was found.</p>

            <?php endif; ?>
        </section>

        <!-- Decision -->
        <?php if (in_array($application["application_status"], ["pending", "under_review"], true)): ?>

            <section class="review-card">

                <h2>Application Decision</h2>

                <p style="color:#78827D;font-size:13px;line-height:1.6;margin-bottom:20px;">
                    Review all submitted information before making a decision.
                    Approval creates a policy record in this academic prototype.
                </p>

                <form method="POST" id="decisionForm">

                    <input type="hidden" name="application_id"
                           value="<?= (int)$applicationId ?>">

                    <input type="hidden" name="csrf_token"
                           value="<?= escape($_SESSION["csrf_token"]) ?>">

                    <label for="decision_reason"
                           style="display:block;font-size:13px;font-weight:600;margin-bottom:9px;">
                        Decision / Rejection Reason
                    </label>

                    <textarea
                        name="decision_reason"
                        id="decision_reason"
                        class="decision-input"
                        maxlength="1000"
                        placeholder="Required if rejecting. You may also add review notes here."
                    ><?= escape($_POST["decision_reason"] ?? "") ?></textarea>

                    <div class="decision-actions">

                        <button
                            type="submit"
                            name="decision"
                            value="approved"
                            class="decision-button approve-button"
                            onclick="return confirm('Approve this application and create a policy record?');"
                        >
                            Approve Application
                        </button>

                        <button
                            type="submit"
                            name="decision"
                            value="rejected"
                            class="decision-button reject-button"
                            onclick="return confirm('Are you sure you want to reject this application?');"
                        >
                            Reject Application
                        </button>

                    </div>

                </form>

            </section>

        <?php else: ?>

            <section class="review-card">
                <h2>Review Completed</h2>
                <p>This application has already been processed.</p>
            </section>

        <?php endif; ?>

    </div>

</main>

</body>
</html>
