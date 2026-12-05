
<?php
session_start();

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

$userId = (int) $_SESSION["user_id"];

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function calculateAge($birthDate) {
    $birth = new DateTime($birthDate);
    return $birth->diff(new DateTime())->y;
}

$errors = [];
$success = isset($_GET["submitted"]) && $_GET["submitted"] === "1";

$planId = filter_input(INPUT_GET, "plan_id", FILTER_VALIDATE_INT);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $planId = filter_input(INPUT_POST, "plan_id", FILTER_VALIDATE_INT);
}

if (!$planId || $planId < 1) {
    http_response_code(400);
    exit("Invalid insurance plan selected.");
}

// Create CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

try {
    // Retrieve customer profile
    $stmt = $pdo->prepare("
        SELECT customer_id, first_name, last_name, birth_date,
               phone, address
        FROM customers
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $customer = $stmt->fetch();

    if (!$customer) {
        exit("Customer profile could not be found.");
    }

    // Retrieve selected active plan
    $stmt = $pdo->prepare("
        SELECT plan_id, plan_name, description, coverage_amount,
               premium_amount, payment_frequency,
               minimum_age, maximum_age
        FROM insurance_plans
        WHERE plan_id = ?
          AND plan_status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$planId]);
    $plan = $stmt->fetch();

    if (!$plan) {
        http_response_code(404);
        exit("The selected insurance plan is unavailable.");
    }

} catch (PDOException $e) {
    error_log("Application form loading error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load the application form.");
}

// Process application submission
if ($_SERVER["REQUEST_METHOD"] === "POST" && !$success) {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $errors[] = "Invalid form request. Please refresh and try again.";
    }

    $beneficiaryFirstName = trim($_POST["beneficiary_first_name"] ?? "");
    $beneficiaryLastName = trim($_POST["beneficiary_last_name"] ?? "");
    $relationship = trim($_POST["relationship"] ?? "");
    $beneficiaryBirthDate = trim($_POST["beneficiary_birth_date"] ?? "");
    $beneficiaryContact = trim($_POST["beneficiary_contact"] ?? "");

    // Beneficiary name validation
    if (
        $beneficiaryFirstName === "" ||
        strlen($beneficiaryFirstName) > 100
    ) {
        $errors[] = "Enter a valid beneficiary first name.";
    }

    if (
        $beneficiaryLastName === "" ||
        strlen($beneficiaryLastName) > 100
    ) {
        $errors[] = "Enter a valid beneficiary last name.";
    }

    // Relationship validation
    $allowedRelationships = [
        "Spouse",
        "Parent",
        "Child",
        "Sibling",
        "Relative",
        "Other"
    ];

    if (!in_array($relationship, $allowedRelationships, true)) {
        $errors[] = "Select a valid beneficiary relationship.";
    }

    // Beneficiary birth date validation
    $birthDateObject = DateTime::createFromFormat(
        "!Y-m-d",
        $beneficiaryBirthDate
    );

    if (
        !$birthDateObject ||
        $birthDateObject->format("Y-m-d") !== $beneficiaryBirthDate ||
        $birthDateObject > new DateTime("today")
    ) {
        $errors[] = "Enter a valid beneficiary birth date.";
    }

    // Contact number validation
    if (
        !preg_match('/^[0-9+\-\s()]{7,20}$/', $beneficiaryContact)
    ) {
        $errors[] = "Enter a valid beneficiary contact number.";
    }

    // Check customer eligibility based on age
    $customerAge = calculateAge($customer["birth_date"]);

    if (
        $customerAge < (int)$plan["minimum_age"] ||
        $customerAge > (int)$plan["maximum_age"]
    ) {
        $errors[] = "You do not meet the age requirements for this insurance plan.";
    }

    // Insert application and beneficiary
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $applicationNumber = "APP-" .
                date("Ymd") . "-" .
                strtoupper(bin2hex(random_bytes(4)));

            $stmt = $pdo->prepare("
                INSERT INTO applications (
                    application_number,
                    customer_id,
                    plan_id,
                    agent_id,
                    coverage_amount,
                    premium_amount,
                    payment_frequency,
                    application_status,
                    submitted_at
                ) VALUES (
                    ?, ?, ?, NULL, ?, ?, ?, 'pending', NOW()
                )
            ");

            $stmt->execute([
                $applicationNumber,
                $customer["customer_id"],
                $plan["plan_id"],
                $plan["coverage_amount"],
                $plan["premium_amount"],
                $plan["payment_frequency"]
            ]);

            $applicationId = $pdo->lastInsertId();

            $stmt = $pdo->prepare("
                INSERT INTO beneficiaries (
                    application_id,
                    policy_id,
                    first_name,
                    last_name,
                    relationship,
                    birth_date,
                    contact_number,
                    allocation_percentage
                ) VALUES (?, NULL, ?, ?, ?, ?, ?, 100.00)
            ");

            $stmt->execute([
                $applicationId,
                $beneficiaryFirstName,
                $beneficiaryLastName,
                $relationship,
                $beneficiaryBirthDate,
                $beneficiaryContact
            ]);

            $pdo->commit();

            // Rotate CSRF token after successful submission
            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

            header(
                "Location: apply.php?plan_id=" .
                (int)$plan["plan_id"] .
                "&submitted=1"
            );
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("Application submission error: " . $e->getMessage());
            $errors[] = "Your application could not be submitted. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Insurance Application | Succor</title>

    <link rel="stylesheet" href="../assets/css/dashboard.css">

    <style>
        .application-container {
            max-width: 850px;
            margin: 0 auto;
        }

        .back-link {
            display: inline-block;
            color: #24594E;
            text-decoration: none;
            margin-bottom: 22px;
            font-size: 14px;
        }

        .form-card {
            background: white;
            border: 1px solid #E5EAE6;
            border-radius: 14px;
            padding: 30px;
            margin-bottom: 22px;
        }

        .form-card h2 {
            color: #153C35;
            font-size: 19px;
            margin-bottom: 8px;
        }

        .form-description {
            color: #78827D;
            font-size: 13px;
            margin-bottom: 24px;
            line-height: 1.6;
        }

        .plan-summary {
            background: #F0F6F2;
            border: 1px solid #DCEBE4;
            border-radius: 10px;
            padding: 20px;
        }

        .plan-summary h3 {
            color: #153C35;
            margin-bottom: 12px;
        }

        .plan-summary p {
            font-size: 14px;
            margin-top: 8px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            font-size: 13px;
            font-weight: 600;
            color: #35423C;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #DCE3DE;
            border-radius: 8px;
            font-family: inherit;
            font-size: 14px;
            color: #202B27;
            background: white;
        }

        .form-group input:focus,
        .form-group select:focus {
            outline: none;
            border-color: #24594E;
            box-shadow: 0 0 0 3px rgba(36, 89, 78, 0.10);
        }

        .form-group input[readonly] {
            background: #F5F7F5;
            color: #78827D;
        }

        .form-note {
            color: #78827D;
            font-size: 12px;
            line-height: 1.5;
        }

        .error-message {
            background: #FFF0EF;
            border: 1px solid #F3C7C3;
            color: #A52E25;
            padding: 14px 18px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        .success-card {
            background: #EAF5EE;
            border: 1px solid #C9E4D1;
            color: #24594E;
            padding: 25px;
            border-radius: 12px;
            margin-bottom: 25px;
        }

        .success-card h2 {
            margin-bottom: 10px;
        }

        .submit-button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 9px;
            background: #24594E;
            color: white;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .submit-button:hover {
            background: #153C35;
        }

        .cancel-link {
            display: block;
            text-align: center;
            margin-top: 15px;
            color: #78827D;
            text-decoration: none;
            font-size: 13px;
        }

        @media (max-width: 650px) {
            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .form-card {
                padding: 20px;
            }
        }
    </style>
</head>

<body>

<main class="main-content" style="margin-left:0;width:100%;">

    <div class="application-container">

        <a href="dashboard.php#plans" class="back-link">
            ← Back to Dashboard
        </a>

        <header class="topbar">
            <div>
                <h1>Insurance Application</h1>
                <p>Complete the form to apply for your selected plan.</p>
            </div>
        </header>

        <?php if ($success): ?>

            <div class="success-card">
                <h2>Application Submitted!</h2>
                <p>
                    Your insurance application has been successfully
                    submitted and is now pending review.
                </p>
                <p style="margin-top:15px;">
                    You can check your application status from your dashboard.
                </p>
            </div>

            <a href="dashboard.php#applications" class="apply-button">
                View My Applications
            </a>

        <?php else: ?>

            <?php if (!empty($errors)): ?>
                <div class="error-message">
                    <strong>Please check the following:</strong>
                    <ul style="margin:10px 0 0 20px;">
                        <?php foreach ($errors as $error): ?>
                            <li><?= escape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="apply.php?plan_id=<?= (int)$plan["plan_id"] ?>">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escape($_SESSION["csrf_token"]) ?>"
                >

                <input
                    type="hidden"
                    name="plan_id"
                    value="<?= (int)$plan["plan_id"] ?>"
                >

                <!-- Selected Plan -->
                <section class="form-card">
                    <h2>Selected Insurance Plan</h2>
                    <p class="form-description">
                        Review your selected insurance coverage and premium.
                    </p>

                    <div class="plan-summary">
                        <h3><?= escape($plan["plan_name"]) ?></h3>

                        <p>
                            Coverage Amount:
                            <strong>
                                ₱<?= number_format((float)$plan["coverage_amount"], 2) ?>
                            </strong>
                        </p>

                        <p>
                            Premium:
                            <strong>
                                ₱<?= number_format((float)$plan["premium_amount"], 2) ?>
                                / <?= escape($plan["payment_frequency"]) ?>
                            </strong>
                        </p>

                        <p>
                            Eligible Age:
                            <strong>
                                <?= (int)$plan["minimum_age"] ?>–<?= (int)$plan["maximum_age"] ?>
                                years old
                            </strong>
                        </p>
                    </div>
                </section>

                <!-- Customer Information -->
                <section class="form-card">
                    <h2>Customer Information</h2>
                    <p class="form-description">
                        This information comes from your registered account.
                    </p>

                    <div class="form-grid">

                        <div class="form-group">
                            <label>First Name</label>
                            <input
                                type="text"
                                value="<?= escape($customer["first_name"]) ?>"
                                readonly
                            >
                        </div>

                        <div class="form-group">
                            <label>Last Name</label>
                            <input
                                type="text"
                                value="<?= escape($customer["last_name"]) ?>"
                                readonly
                            >
                        </div>

                        <div class="form-group">
                            <label>Birth Date</label>
                            <input
                                type="text"
                                value="<?= escape($customer["birth_date"]) ?>"
                                readonly
                            >
                        </div>

                        <div class="form-group">
                            <label>Contact Number</label>
                            <input
                                type="text"
                                value="<?= escape($customer["phone"]) ?>"
                                readonly
                            >
                        </div>

                        <div class="form-group full">
                            <label>Address</label>
                            <input
                                type="text"
                                value="<?= escape($customer["address"]) ?>"
                                readonly
                            >
                        </div>

                    </div>

                    <p class="form-note" style="margin-top:15px;">
                        To change your personal information, update your profile.
                    </p>
                </section>

                <!-- Beneficiary Information -->
                <section class="form-card">
                    <h2>Beneficiary Information</h2>
                    <p class="form-description">
                        A beneficiary is the person designated to receive
                        the insurance benefit according to the policy terms.
                    </p>

                    <div class="form-grid">

                        <div class="form-group">
                            <label for="beneficiary_first_name">
                                First Name *
                            </label>
                            <input
                                type="text"
                                id="beneficiary_first_name"
                                name="beneficiary_first_name"
                                maxlength="100"
                                value="<?= escape($_POST["beneficiary_first_name"] ?? "") ?>"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="beneficiary_last_name">
                                Last Name *
                            </label>
                            <input
                                type="text"
                                id="beneficiary_last_name"
                                name="beneficiary_last_name"
                                maxlength="100"
                                value="<?= escape($_POST["beneficiary_last_name"] ?? "") ?>"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="relationship">
                                Relationship *
                            </label>
                            <select id="relationship" name="relationship" required>
                                <option value="">Select relationship</option>

                                <?php
                                $relationships = [
                                    "Spouse", "Parent", "Child",
                                    "Sibling", "Relative", "Other"
                                ];

                                foreach ($relationships as $item):
                                ?>
                                    <option
                                        value="<?= escape($item) ?>"
                                        <?= (($_POST["relationship"] ?? "") === $item) ? "selected" : "" ?>
                                    >
                                        <?= escape($item) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </div>

                        <div class="form-group">
                            <label for="beneficiary_birth_date">
                                Birth Date *
                            </label>
                            <input
                                type="date"
                                id="beneficiary_birth_date"
                                name="beneficiary_birth_date"
                                max="<?= date("Y-m-d") ?>"
                                value="<?= escape($_POST["beneficiary_birth_date"] ?? "") ?>"
                                required
                            >
                        </div>

                        <div class="form-group full">
                            <label for="beneficiary_contact">
                                Contact Number *
                            </label>
                            <input
                                type="tel"
                                id="beneficiary_contact"
                                name="beneficiary_contact"
                                maxlength="20"
                                placeholder="e.g. 09123456789"
                                value="<?= escape($_POST["beneficiary_contact"] ?? "") ?>"
                                required
                            >
                        </div>

                    </div>

                    <p class="form-note" style="margin-top:18px;">
                        Beneficiary allocation: <strong>100%</strong>.
                        This first version supports one beneficiary per application.
                    </p>
                </section>

                <!-- Submission -->
                <section class="form-card">
                    <h2>Review and Submit</h2>

                    <p class="form-description">
                        Please check your information before submitting.
                        Your application will be marked as pending for review.
                    </p>

                    <button type="submit" class="submit-button">
                        Submit Insurance Application
                    </button>

                    <a href="dashboard.php#plans" class="cancel-link">
                        Cancel and Return to Dashboard
                    </a>
                </section>

            </form>

        <?php endif; ?>

    </div>

</main>

</body>
</html>
