<?php

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/database.php';

// Create a CSRF token for the registration form.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "";

// Keep non-password values when validation fails.
$form = [
    "first_name" => "",
    "middle_name" => "",
    "last_name" => "",
    "email" => "",
    "birth_date" => "",
    "gender" => "",
    "phone" => "",
    "address" => "",
    "occupation" => ""
];

function registrationLength(string $value): int {
    return function_exists("mb_strlen")
        ? mb_strlen($value, "UTF-8")
        : strlen($value);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $submittedToken = $_POST["csrf_token"] ?? "";
    $sessionToken = $_SESSION["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !is_string($sessionToken) ||
        $submittedToken === "" ||
        $sessionToken === "" ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        $message = "Invalid request. Please refresh the page and try again.";
        $messageType = "error";
    } else {
        // Read only scalar input values; trim text but do not HTML-escape
        // before storing it. Escape values when displaying them in HTML.
        foreach ($form as $field => $unused) {
            $value = $_POST[$field] ?? "";
            $form[$field] = is_string($value) ? trim($value) : "";
        }

        $passwordInput = $_POST["password"] ?? "";
        $confirmInput = $_POST["confirm_password"] ?? "";
        $password = is_string($passwordInput) ? $passwordInput : "";
        $confirmPassword = is_string($confirmInput) ? $confirmInput : "";

        $firstName = $form["first_name"];
        $middleName = $form["middle_name"];
        $lastName = $form["last_name"];
        $email = strtolower($form["email"]);
        $birthDate = $form["birth_date"];
        $gender = $form["gender"];
        $phone = $form["phone"];
        $address = $form["address"];
        $occupation = $form["occupation"];

        // Normalize email consistently before checking uniqueness.
        $form["email"] = $email;

        $requiredMissing = (
            $firstName === "" ||
            $lastName === "" ||
            $email === "" ||
            $birthDate === "" ||
            $phone === "" ||
            $address === "" ||
            $password === ""
        );

        if ($requiredMissing) {
            $message = "Please complete all required fields.";
            $messageType = "error";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || registrationLength($email) > 150) {
            $message = "Please enter a valid email address.";
            $messageType = "error";

        } elseif (
            registrationLength($firstName) > 100 ||
            registrationLength($middleName) > 100 ||
            registrationLength($lastName) > 100 ||
            registrationLength($phone) > 20 ||
            registrationLength($address) > 500 ||
            registrationLength($occupation) > 100
        ) {
            $message = "One or more fields exceed the allowed length.";
            $messageType = "error";

        } elseif (
            !preg_match("/^[\p{L}\p{M} .'-]+$/u", $firstName) ||
            !preg_match("/^[\p{L}\p{M} .'-]+$/u", $lastName) ||
            ($middleName !== "" && !preg_match("/^[\p{L}\p{M} .'-]+$/u", $middleName))
        ) {
            $message = "Names may contain letters, spaces, apostrophes, periods, and hyphens only.";
            $messageType = "error";

        } elseif (!in_array($gender, ["Male", "Female", "Other"], true)) {
            $message = "Please select your gender.";
            $messageType = "error";

        } elseif (!preg_match('/^[0-9]{11}$/', $phone)) {
            $message = "Phone number must contain exactly 11 digits.";
            $messageType = "error";

        } elseif ($password !== $confirmPassword) {
            $message = "Passwords do not match.";
            $messageType = "error";

        } elseif (strlen($password) < 8 || strlen($password) > 72) {
            $message = "Password must contain between 8 and 72 characters.";
            $messageType = "error";

        } else {
            // Validate strict YYYY-MM-DD date and minimum age.
            $date = DateTime::createFromFormat("!Y-m-d", $birthDate);
            $dateErrors = DateTime::getLastErrors();

            $validDate = $date !== false &&
                ($dateErrors === false ||
                    ($dateErrors["warning_count"] === 0 && $dateErrors["error_count"] === 0)) &&
                $date->format("Y-m-d") === $birthDate;

            if (!$validDate || $date > new DateTime("today")) {
                $message = "Please enter a valid birth date.";
                $messageType = "error";
            } else {
                $age = $date->diff(new DateTime("today"))->y;

                if ($age < 18) {
                    $message = "You must be at least 18 years old to register.";
                    $messageType = "error";
                } else {
                    try {
                        // Check for an existing email. The UNIQUE constraint on
                        // users.email remains the final protection against races.
                        $checkEmail = $pdo->prepare(
                            "SELECT user_id FROM users WHERE email = ? LIMIT 1"
                        );
                        $checkEmail->execute([$email]);

                        if ($checkEmail->fetch()) {
                            $message = "This email address is already registered.";
                            $messageType = "error";
                        } else {
                            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

                            if ($hashedPassword === false) {
                                throw new RuntimeException("Password hashing failed.");
                            }

                            $pdo->beginTransaction();

                            $userQuery = $pdo->prepare("
                                INSERT INTO users (email, password, role)
                                VALUES (?, ?, 'customer')
                            ");
                            $userQuery->execute([$email, $hashedPassword]);

                            $userId = (int) $pdo->lastInsertId();

                            $customerQuery = $pdo->prepare("
                                INSERT INTO customers (
                                    user_id,
                                    first_name,
                                    middle_name,
                                    last_name,
                                    birth_date,
                                    gender,
                                    phone,
                                    address,
                                    occupation
                                )
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");

                            $customerQuery->execute([
                                $userId,
                                $firstName,
                                $middleName !== "" ? $middleName : null,
                                $lastName,
                                $birthDate,
                                $gender !== "" ? $gender : null,
                                $phone,
                                $address,
                                $occupation !== "" ? $occupation : null
                            ]);

                            $pdo->commit();

                            $message = "Registration successful! You can now log in.";
                            $messageType = "success";

                            // Clear personal form values after successful registration.
                            foreach ($form as $field => $unused) {
                                $form[$field] = "";
                            }

                            // Rotate the CSRF token after a successful submission.
                            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                        }
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log("Registration database error: " . $e->getMessage());

                        // Handle duplicate email race without exposing SQL details.
                        if ($e->getCode() === "23000") {
                            $message = "This email address may already be registered. Please check it and try again.";
                        } else {
                            $message = "Registration failed. Please try again.";
                        }
                        $messageType = "error";
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log("Registration error: " . $e->getMessage());
                        $message = "Registration failed. Please try again.";
                        $messageType = "error";
                    }
                }
            }
        }
    }
}

function registrationEscape($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Customer Registration | Succor</title>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: "Segoe UI", sans-serif;
            background: #F7F8F6;
            color: #202B27;
            padding: 40px 20px;
        }

        .register-container {
            max-width: 650px;
            margin: auto;
            background: white;
            padding: 35px;
            border-radius: 16px;
            border: 1px solid #E3E9E5;
        }

        h1 {
            color: #153C35;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #78827D;
            margin-bottom: 25px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        label {
            font-size: 14px;
            font-weight: 600;
        }

        input, select, textarea {
            padding: 12px;
            border: 1px solid #DCE3DE;
            border-radius: 8px;
            font: inherit;
            width: 100%;
        }

        input:focus, select:focus, textarea:focus {
            outline: 2px solid #24594E;
            border-color: #24594E;
        }

        textarea {
            resize: vertical;
            min-height: 90px;
        }

        button {
            width: 100%;
            padding: 14px;
            margin-top: 22px;
            background: #153C35;
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            cursor: pointer;
        }

        button:hover {
            background: #24594E;
        }

        .message {
            padding: 12px;
            margin-bottom: 20px;
            border-radius: 8px;
        }

        .success {
            background: #DCEBE4;
            color: #153C35;
        }

        .error {
            background: #FCE8E6;
            color: #9B2929;
        }

        .login-link {
            text-align: center;
            margin-top: 20px;
            color: #78827D;
        }

        .login-link a {
            color: #24594E;
            font-weight: 600;
        }

        @media (max-width: 550px) {
            .form-grid {
                grid-template-columns: 1fr;
            }

            .full-width {
                grid-column: auto;
            }
        }
    </style>
</head>

<body>

<div class="register-container">

    <h1>Create Your Account</h1>

    <p class="subtitle">
        Register with Succor to explore life insurance plans.
    </p>

    <?php if ($message !== ""): ?>
        <div class="message <?= registrationEscape($messageType) ?>">
            <?= registrationEscape($message) ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= registrationEscape($_SESSION["csrf_token"]) ?>"
        >

        <div class="form-grid">

            <div class="form-group">
                <label>First Name *</label>
                <input type="text" name="first_name" maxlength="100" value="<?= registrationEscape($form["first_name"]) ?>" autocomplete="given-name" required>
            </div>

            <div class="form-group">
                <label>Last Name *</label>
                <input type="text" name="last_name" maxlength="100" value="<?= registrationEscape($form["last_name"]) ?>" autocomplete="family-name" required>
            </div>

            <div class="form-group">
                <label>Middle Name</label>
                <input type="text" name="middle_name" maxlength="100" value="<?= registrationEscape($form["middle_name"]) ?>">
            </div>

            <div class="form-group">
                <label>Email Address *</label>
                <input type="email" name="email" maxlength="150" value="<?= registrationEscape($form["email"]) ?>" autocomplete="email" required>
            </div>

            <div class="form-group">
                <label>Date of Birth *</label>
                <input type="date" name="birth_date" value="<?= registrationEscape($form["birth_date"]) ?>" required>
            </div>

            <div class="form-group">
                <label>Gender *</label>
                    <select name="gender" required>
                        <option value="">Select gender</option>
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                        <option value="Other">Other</option>
                    </select>
            </div>

            <div class="form-group">
                <label>Phone Number *</label>
                <input type="tel" name="phone" maxlength="11" minlength="11" pattern="[0-9]{11}" inputmode="numeric" placeholder="09XXXXXXXXX" required>
            </div>

            <div class="form-group">
                <label>Occupation</label>
                <input type="text" name="occupation" maxlength="100" value="<?= registrationEscape($form["occupation"]) ?>">
            </div>

            <div class="form-group full-width">
                <label>Complete Address *</label>
                <textarea name="address" maxlength="500" required><?= registrationEscape($form["address"]) ?></textarea>
            </div>

            <div class="form-group">
                <label>Password *</label>
                <input type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" required>
            </div>

            <div class="form-group">
                <label>Confirm Password *</label>
                <input type="password" name="confirm_password" minlength="8" maxlength="72" autocomplete="new-password" required>
            </div>

        </div>

        <button type="submit">Create Account</button>

    </form>

    <p class="login-link">
        Already have an account?
        <a href="login.php">Log in</a>
    </p>

</div>

</body>
</html>
