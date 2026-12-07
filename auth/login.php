<?php

require_once __DIR__ . '/../config/session.php';

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

require_once __DIR__ . '/../config/database.php';

// Redirect already logged-in users.
if (isset($_SESSION["user_id"], $_SESSION["role"])) {
    switch ($_SESSION["role"]) {
        case "customer":
            header("Location: ../customer/dashboard.php");
            exit;
        case "agent":
            header("Location: ../agent/dashboard.php");
            exit;
        case "admin":
            header("Location: ../admin/dashboard.php");
            exit;
        default:
            // Invalid session role: clear the authentication state.
            unset($_SESSION["user_id"], $_SESSION["email"], $_SESSION["role"]);
    }
}

// Generate a CSRF token for this login form.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$emailValue = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";
    $sessionToken = $_SESSION["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !is_string($sessionToken) ||
        $token === "" ||
        $sessionToken === "" ||
        !hash_equals($sessionToken, $token)
    ) {
        $message = "Invalid request. Please refresh the page.";
    } else {
        $emailInput = $_POST["email"] ?? "";
        $passwordInput = $_POST["password"] ?? "";

        $email = is_string($emailInput) ? trim($emailInput) : "";
        $password = is_string($passwordInput) ? $passwordInput : "";
        $emailValue = $email;

        if ($email === "" || $password === "") {
            $message = "Please enter your email and password.";
        } elseif (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = "Invalid email or password.";
        } else {
            try {
                /*
                 * Rate limit policy:
                 * - 5 failed attempts for the same email address
                 * - 15-minute lockout after the fifth failure
                 * - Successful login clears the counter
                 *
                 * The login_attempts table is created using the SQL
                 * supplied with this file.
                 */

                // Read the current rate-limit record.
                $limitQuery = $pdo->prepare("
                    SELECT failed_attempts, locked_until
                    FROM login_attempts
                    WHERE email = ?
                    LIMIT 1
                ");
                $limitQuery->execute([$email]);
                $limitRecord = $limitQuery->fetch();

                // If a previous lockout has expired, reset the counter.
                if (
                    $limitRecord &&
                    !empty($limitRecord["locked_until"]) &&
                    strtotime($limitRecord["locked_until"]) <= time()
                ) {
                    $resetQuery = $pdo->prepare("
                        UPDATE login_attempts
                        SET failed_attempts = 0,
                            locked_until = NULL,
                            last_attempt_at = CURRENT_TIMESTAMP
                        WHERE email = ?
                    ");
                    $resetQuery->execute([$email]);
                    $limitRecord = [
                        "failed_attempts" => 0,
                        "locked_until" => null
                    ];
                }

                // Do not process credentials while this email is locked.
                if (
                    $limitRecord &&
                    !empty($limitRecord["locked_until"]) &&
                    strtotime($limitRecord["locked_until"]) > time()
                ) {
                    $message = "Too many unsuccessful login attempts. Please try again in 15 minutes.";
                } else {
                    // Find the account by email.
                    $query = $pdo->prepare("
                        SELECT user_id, email, password, role, account_status
                        FROM users
                        WHERE email = ?
                        LIMIT 1
                    ");
                    $query->execute([$email]);
                    $user = $query->fetch();

                    $validRole = $user && in_array(
                        $user["role"],
                        ["customer", "agent", "admin"],
                        true
                    );

                    // Verify credentials and account status without revealing which check failed.
                    if (
                        $user &&
                        $validRole &&
                        $user["account_status"] === "active" &&
                        password_verify($password, $user["password"])
                    ) {
                        // Clear failed attempts after successful authentication.
                        $clearQuery = $pdo->prepare("
                            DELETE FROM login_attempts
                            WHERE email = ?
                        ");
                        $clearQuery->execute([$email]);

                        // Increment the account's successful login count.
                        $incrementLoginCount = $pdo->prepare("
                            UPDATE users
                            SET login_count = login_count + 1
                            WHERE user_id = ?
                        ");
                        $incrementLoginCount->execute([(int) $user["user_id"]]);

                        // Read the updated count to determine the dashboard greeting.
                        $countLoginQuery = $pdo->prepare("
                            SELECT login_count
                            FROM users
                            WHERE user_id = ?
                            LIMIT 1
                        ");
                        $countLoginQuery->execute([(int) $user["user_id"]]);
                        $loginCount = (int) $countLoginQuery->fetchColumn();

                        // Prevent session fixation and rotate the CSRF token.
                        session_regenerate_id(true);

                        $_SESSION["user_id"] = (int) $user["user_id"];
                        $_SESSION["email"] = $user["email"];
                        $_SESSION["role"] = $user["role"];
                        $_SESSION["login_count"] = $loginCount;
                        $_SESSION["is_returning_user"] = ($loginCount > 1);
                        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                        // Redirect according to the account role.
                        switch ($user["role"]) {
                            case "customer":
                                header("Location: ../customer/dashboard.php");
                                exit;
                            case "agent":
                                header("Location: ../agent/dashboard.php");
                                exit;
                            case "admin":
                                header("Location: ../admin/dashboard.php");
                                exit;
                        }
                    } else {
                        // Count this failed attempt, including unknown or inactive accounts.
                        $recordFailure = $pdo->prepare("
                            INSERT INTO login_attempts
                                (email, failed_attempts, locked_until, last_attempt_at)
                            VALUES
                                (?, 1, NULL, CURRENT_TIMESTAMP)
                            ON DUPLICATE KEY UPDATE
                                failed_attempts = failed_attempts + 1,
                                locked_until = CASE
                                    WHEN failed_attempts + 1 >= 5
                                    THEN DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)
                                    ELSE locked_until
                                END,
                                last_attempt_at = CURRENT_TIMESTAMP
                        ");
                        $recordFailure->execute([$email]);

                        $countQuery = $pdo->prepare("
                            SELECT failed_attempts, locked_until
                            FROM login_attempts
                            WHERE email = ?
                            LIMIT 1
                        ");
                        $countQuery->execute([$email]);
                        $updatedRecord = $countQuery->fetch();

                        if (
                            $updatedRecord &&
                            (int) $updatedRecord["failed_attempts"] >= 5 &&
                            !empty($updatedRecord["locked_until"])
                        ) {
                            $message = "Too many unsuccessful login attempts. Please try again in 15 minutes.";
                        } else {
                            $message = "Invalid email or password.";
                        }
                    }
                }
            } catch (PDOException $e) {
                error_log("Login error: " . $e->getMessage());
                $message = "Unable to log in right now. Please try again.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login | Succor</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: "Segoe UI", sans-serif;
            background: #F7F8F6;
            color: #202B27;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .login-container {
            width: 100%;
            max-width: 430px;
            background: white;
            padding: 40px;
            border-radius: 16px;
            border: 1px solid #E3E9E5;
        }

        h1 {
            color: #153C35;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #78827D;
            margin-bottom: 28px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            font-size: 14px;
        }

        input {
            width: 100%;
            padding: 13px;
            border: 1px solid #DCE3DE;
            border-radius: 8px;
            font-size: 15px;
        }

        input:focus {
            outline: 2px solid #24594E;
            border-color: #24594E;
        }

        button {
            width: 100%;
            padding: 14px;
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
            background: #FCE8E6;
            color: #9B2929;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 20px;
        }

        .register-link {
            text-align: center;
            margin-top: 22px;
            color: #78827D;
        }

        a {
            color: #24594E;
            font-weight: 600;
        }
    </style>
</head>

<body>

<div class="login-container">

    <h1>Welcome To Succor</h1>

    <p class="subtitle">
        Log in to your Succor account.
    </p>

    <?php if ($message !== ""): ?>
        <div class="message">
            <?= htmlspecialchars($message, ENT_QUOTES, "UTF-8") ?>
        </div>
    <?php endif; ?>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8") ?>"
        >

        <div class="form-group">
            <label>Email Address</label>

            <input
                type="email"
                name="email"
                maxlength="150"
                value="<?= htmlspecialchars($emailValue, ENT_QUOTES, "UTF-8") ?>"
                autocomplete="username"
                required
            >
        </div>

        <div class="form-group">
            <label>Password</label>

            <input
                type="password"
                name="password"
                autocomplete="current-password"
                required
            >
        </div>

        <button type="submit">Log In</button>

    </form>

    <p class="register-link">
        Don't have an account?
        <a href="register.php">Register here</a>
    </p>

</div>

<script src="../assets/js/script.js"></script>
</body>



</html>
