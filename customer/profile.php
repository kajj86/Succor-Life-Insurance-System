<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

$userId = (int)$_SESSION["user_id"];

function e($value): string {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION["csrf_token"];

$success = $_SESSION["profile_success"] ?? "";
unset($_SESSION["profile_success"]);
$errors = [];
$pageError = "";
$activeTab = $_POST["form_type"] ?? $_GET["tab"] ?? "personal";
if (!in_array($activeTab, ["personal", "password"], true)) {
    $activeTab = "personal";
}

$profile = [
    "first_name" => "",
    "middle_name" => "",
    "last_name" => "",
    "birth_date" => "",
    "gender" => "",
    "phone" => "",
    "address" => "",
    "occupation" => "",
    "email" => ""
];

try {
    $stmt = $pdo->prepare("
        SELECT
            c.customer_id, c.first_name, c.middle_name, c.last_name,
            c.birth_date, c.gender, c.phone, c.address, c.occupation,
            u.email, u.created_at
        FROM customers c
        INNER JOIN users u ON u.user_id = c.user_id
        WHERE c.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $customer = $stmt->fetch();

    if (!$customer) {
        throw new RuntimeException("Customer profile not found.");
    }

    $profile = array_merge($profile, $customer);

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        if (!hash_equals($csrfToken, $_POST["csrf_token"] ?? "")) {
            $errors[] = "Your session verification failed. Refresh the page and try again.";
        } else {
            $formType = $_POST["form_type"] ?? "";

            if ($formType === "personal") {
                $profile["first_name"] = trim($_POST["first_name"] ?? "");
                $profile["middle_name"] = trim($_POST["middle_name"] ?? "");
                $profile["last_name"] = trim($_POST["last_name"] ?? "");
                $profile["birth_date"] = trim($_POST["birth_date"] ?? "");
                $profile["gender"] = trim($_POST["gender"] ?? "");
                $profile["phone"] = trim($_POST["phone"] ?? "");
                $profile["address"] = trim($_POST["address"] ?? "");
                $profile["occupation"] = trim($_POST["occupation"] ?? "");

                if ($profile["first_name"] === "" || mb_strlen($profile["first_name"]) > 100) {
                    $errors[] = "First name is required and must be 100 characters or fewer.";
                }
                if ($profile["last_name"] === "" || mb_strlen($profile["last_name"]) > 100) {
                    $errors[] = "Last name is required and must be 100 characters or fewer.";
                }
                if ($profile["middle_name"] !== "" && mb_strlen($profile["middle_name"]) > 100) {
                    $errors[] = "Middle name must be 100 characters or fewer.";
                }

                if ($profile["birth_date"] !== "") {
                    $birthDate = DateTime::createFromFormat("Y-m-d", $profile["birth_date"]);
                    if (!$birthDate || $birthDate->format("Y-m-d") !== $profile["birth_date"] || $profile["birth_date"] > date("Y-m-d")) {
                        $errors[] = "Enter a valid birth date that is not in the future.";
                    }
                }

                $validGenders = ["", "Male", "Female", "Other", "Prefer not to say"];
                if (!in_array($profile["gender"], $validGenders, true)) {
                    $errors[] = "Select a valid gender option.";
                }
                if ($profile["phone"] !== "" && !preg_match('/^[0-9+\-\s()]{7,20}$/', $profile["phone"])) {
                    $errors[] = "Enter a valid phone number (7–20 characters).";
                }
                if (mb_strlen($profile["address"]) > 255) {
                    $errors[] = "Address must be 255 characters or fewer.";
                }
                if (mb_strlen($profile["occupation"]) > 100) {
                    $errors[] = "Occupation must be 100 characters or fewer.";
                }

                if (!$errors) {
                    $pdo->beginTransaction();

                    $update = $pdo->prepare("
                        UPDATE customers
                        SET first_name = ?, middle_name = ?, last_name = ?,
                            birth_date = ?, gender = ?, phone = ?, address = ?, occupation = ?
                        WHERE user_id = ?
                    ");
                    $update->execute([
                        $profile["first_name"],
                        $profile["middle_name"] !== "" ? $profile["middle_name"] : null,
                        $profile["last_name"],
                        $profile["birth_date"] !== "" ? $profile["birth_date"] : null,
                        $profile["gender"] !== "" ? $profile["gender"] : null,
                        $profile["phone"] !== "" ? $profile["phone"] : null,
                        $profile["address"] !== "" ? $profile["address"] : null,
                        $profile["occupation"] !== "" ? $profile["occupation"] : null,
                        $userId
                    ]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, action, description, created_at)
                        VALUES (?, 'Profile Updated', 'Customer updated personal profile information.', NOW())
                    ");
                    $log->execute([$userId]);

                    $pdo->commit();
                    $_SESSION["profile_success"] = "Your profile information has been updated.";
                    header("Location: profile.php");
                    exit;
                }
                $activeTab = "personal";

            } elseif ($formType === "password") {
                $currentPassword = $_POST["current_password"] ?? "";
                $newPassword = $_POST["new_password"] ?? "";
                $confirmPassword = $_POST["confirm_password"] ?? "";

                if ($currentPassword === "" || $newPassword === "" || $confirmPassword === "") {
                    $errors[] = "Complete all password fields.";
                } elseif (strlen($newPassword) < 8) {
                    $errors[] = "Your new password must contain at least 8 characters.";
                } elseif ($newPassword !== $confirmPassword) {
                    $errors[] = "The new password and confirmation do not match.";
                } elseif ($currentPassword === $newPassword) {
                    $errors[] = "Your new password must be different from your current password.";
                }

                if (!$errors) {
                    $passwordStmt = $pdo->prepare("SELECT password FROM users WHERE user_id = ? LIMIT 1");
                    $passwordStmt->execute([$userId]);
                    $storedHash = $passwordStmt->fetchColumn();

                    if (!$storedHash || !password_verify($currentPassword, $storedHash)) {
                        $errors[] = "Your current password is incorrect.";
                    } else {
                        $pdo->beginTransaction();

                        $updatePassword = $pdo->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE user_id = ?");
                        $updatePassword->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);

                        $log = $pdo->prepare("
                            INSERT INTO activity_logs (user_id, action, description, created_at)
                            VALUES (?, 'Password Changed', 'Customer changed account password.', NOW())
                        ");
                        $log->execute([$userId]);

                        $pdo->commit();
                        session_regenerate_id(true);
                        $_SESSION["profile_success"] = "Your password has been changed successfully.";
                        header("Location: profile.php?tab=password");
                        exit;
                    }
                }
                $activeTab = "password";
            } else {
                $errors[] = "Invalid form submission.";
            }
        }
    }
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Customer profile error: " . $ex->getMessage());
    $pageError = "We couldn't load or update your profile right now. Please try again.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .profile-page{padding:28px 32px 42px;max-width:1500px;margin:0 auto;box-sizing:border-box}
        .profile-heading{margin-bottom:25px}
        .profile-heading h1{margin:0 0 7px;color:#202B27;font-size:27px;font-weight:750}
        .profile-heading p{margin:0;color:#78827D;font-size:14px}
        .profile-layout{display:grid;grid-template-columns:minmax(220px,280px) minmax(0,1fr);gap:20px;align-items:start}
        .profile-summary,.profile-card{background:#fff;border:1px solid #E4EAE6;border-radius:14px}
        .profile-summary{padding:22px}
        .avatar{width:58px;height:58px;display:flex;align-items:center;justify-content:center;border-radius:50%;background:#E3EFE8;color:#24594E;font-size:21px;font-weight:750;margin-bottom:15px}
        .profile-summary h2{margin:0 0 5px;color:#202B27;font-size:17px}
        .profile-summary p{margin:0;color:#78827D;font-size:12px;overflow-wrap:anywhere}
        .profile-summary .account-label{display:block;margin-top:19px;padding-top:16px;border-top:1px solid #EDF0ED;color:#78827D;font-size:11px}
        .profile-summary .account-value{display:block;margin-top:5px;color:#35423C;font-size:12px;font-weight:650;overflow-wrap:anywhere}
        .profile-content{min-width:0}
        .profile-tabs{display:flex;gap:7px;padding:6px;margin-bottom:15px;background:#EEF3EF;border-radius:10px;width:max-content;max-width:100%}
        .profile-tabs a{padding:9px 14px;border-radius:7px;color:#65736B;text-decoration:none;font-size:12px;font-weight:700}
        .profile-tabs a.active{background:#fff;color:#24594E;box-shadow:0 1px 4px rgba(20,45,33,.08)}
        .profile-card{padding:24px}
        .card-heading{margin-bottom:21px}
        .card-heading h2{margin:0 0 5px;color:#202B27;font-size:19px}
        .card-heading p{margin:0;color:#78827D;font-size:12px}
        .form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
        .field{display:flex;flex-direction:column;gap:7px;min-width:0}
        .field.full{grid-column:1/-1}
        .field label{color:#43534B;font-size:12px;font-weight:700}
        .field input,.field select,.field textarea{width:100%;min-height:43px;padding:10px 12px;border:1px solid #DCE4DE;border-radius:8px;background:#fff;color:#202B27;font:inherit;font-size:13px;box-sizing:border-box}
        .field textarea{min-height:82px;resize:vertical}
        .field input:focus,.field select:focus,.field textarea:focus{outline:3px solid #DCEBE4;border-color:#78A494}
        .field small{color:#87918B;font-size:11px}
        .form-actions{display:flex;gap:9px;margin-top:22px;padding-top:18px;border-top:1px solid #EDF0ED}
        .primary-button,.secondary-button{display:inline-flex;align-items:center;justify-content:center;min-height:39px;padding:0 16px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;cursor:pointer}
        .primary-button{border:1px solid #24594E;background:#24594E;color:#fff}.primary-button:hover{background:#1B493F}
        .secondary-button{border:1px solid #DCE4DE;background:#fff;color:#43534B}
        .notice{padding:13px 15px;border-radius:9px;margin-bottom:15px;font-size:13px;line-height:1.5}
        .notice.success{background:#EAF5ED;border:1px solid #D5E9DA;color:#287344}
        .notice.error{background:#FFF3F1;border:1px solid #F0D8D4;color:#A33B32}
        .notice ul{margin:6px 0 0;padding-left:19px}
        .security-note{margin-top:17px;padding:12px 14px;border-radius:9px;background:#F4F8F5;color:#65736B;font-size:12px;line-height:1.6}
        @media(max-width:850px){.profile-layout{grid-template-columns:1fr}.profile-summary{display:grid;grid-template-columns:auto 1fr;column-gap:15px;align-items:center}.avatar{grid-row:span 2;margin:0}.profile-summary .account-label{grid-column:1/-1}}
        @media(max-width:600px){.profile-page{padding:20px 15px 30px}.profile-heading h1{font-size:23px}.profile-card{padding:17px}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.form-actions{flex-direction:column}.form-actions button,.form-actions a{width:100%}.profile-tabs{width:100%}.profile-tabs a{flex:1;text-align:center;padding:9px 7px}}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php require_once "../includes/customer-sidebar.php"; ?>
    <main class="main-content">
        <div class="profile-page">
            <header class="profile-heading">
                <h1>My Profile</h1>
                <p>View and manage your personal information and account security.</p>
            </header>

            <?php if ($pageError): ?><div class="notice error"><?= e($pageError) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="notice success"><?= e($success) ?></div><?php endif; ?>
            <?php if ($errors): ?>
                <div class="notice error">
                    <strong>We couldn't save your changes.</strong>
                    <ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <div class="profile-layout">
                <aside class="profile-summary">
                    <div class="avatar">
                        <?= e(strtoupper(substr($profile["first_name"] ?: "C", 0, 1) . substr($profile["last_name"] ?: "", 0, 1))) ?>
                    </div>
                    <div>
                        <h2><?= e(trim($profile["first_name"] . " " . $profile["last_name"])) ?></h2>
                        <p><?= e($profile["email"]) ?></p>
                    </div>
                    <div class="account-label">ACCOUNT ROLE<span class="account-value">Customer</span></div>
                    <div class="account-label">ACCOUNT STATUS<span class="account-value">Managed by Succor</span></div>
                </aside>

                <section class="profile-content">
                    <nav class="profile-tabs">
                        <a href="profile.php?tab=personal" class="<?= $activeTab === "personal" ? "active" : "" ?>">Personal Information</a>
                        <a href="profile.php?tab=password" class="<?= $activeTab === "password" ? "active" : "" ?>">Change Password</a>
                    </nav>

                    <?php if ($activeTab === "personal"): ?>
                        <div class="profile-card">
                            <div class="card-heading">
                                <h2>Personal Information</h2>
                                <p>Keep your contact and personal details up to date.</p>
                            </div>
                            <form method="POST" action="profile.php?tab=personal">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="form_type" value="personal">
                                <div class="form-grid">
                                    <div class="field">
                                        <label for="first_name">First Name *</label>
                                        <input id="first_name" name="first_name" maxlength="100" value="<?= e($profile["first_name"]) ?>" required>
                                    </div>
                                    <div class="field">
                                        <label for="middle_name">Middle Name</label>
                                        <input id="middle_name" name="middle_name" maxlength="100" value="<?= e($profile["middle_name"]) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="last_name">Last Name *</label>
                                        <input id="last_name" name="last_name" maxlength="100" value="<?= e($profile["last_name"]) ?>" required>
                                    </div>
                                    <div class="field">
                                        <label for="birth_date">Birth Date</label>
                                        <input id="birth_date" name="birth_date" type="date" max="<?= date("Y-m-d") ?>" value="<?= e($profile["birth_date"]) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="gender">Gender</label>
                                        <select id="gender" name="gender">
                                            <option value="">Select gender</option>
                                            <?php foreach (["Male","Female","Other","Prefer not to say"] as $gender): ?>
                                                <option value="<?= e($gender) ?>" <?= $profile["gender"] === $gender ? "selected" : "" ?>><?= e($gender) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="phone">Phone Number</label>
                                        <input id="phone" name="phone" type="tel" maxlength="20" value="<?= e($profile["phone"]) ?>" placeholder="09XXXXXXXXX">
                                    </div>
                                    <div class="field full">
                                        <label for="address">Address</label>
                                        <textarea id="address" name="address" maxlength="255" placeholder="Enter your complete address"><?= e($profile["address"]) ?></textarea>
                                    </div>
                                    <div class="field full">
                                        <label for="occupation">Occupation</label>
                                        <input id="occupation" name="occupation" maxlength="100" value="<?= e($profile["occupation"]) ?>" placeholder="Enter your occupation">
                                    </div>
                                    <div class="field full">
                                        <label>Email Address</label>
                                        <input value="<?= e($profile["email"]) ?>" disabled>
                                        <small>Email address is read-only in this profile page.</small>
                                    </div>
                                </div>
                                <div class="form-actions">
                                    <button type="submit" class="primary-button">Save Changes</button>
                                    <a href="profile.php" class="secondary-button">Cancel</a>
                                </div>
                            </form>
                        </div>
                    <?php else: ?>
                        <div class="profile-card">
                            <div class="card-heading">
                                <h2>Change Password</h2>
                                <p>Use your current password to set a new password for your account.</p>
                            </div>
                            <form method="POST" action="profile.php?tab=password">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="form_type" value="password">
                                <div class="form-grid">
                                    <div class="field full">
                                        <label for="current_password">Current Password *</label>
                                        <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                                    </div>
                                    <div class="field">
                                        <label for="new_password">New Password *</label>
                                        <input id="new_password" name="new_password" type="password" minlength="8" autocomplete="new-password" required>
                                        <small>At least 8 characters.</small>
                                    </div>
                                    <div class="field">
                                        <label for="confirm_password">Confirm New Password *</label>
                                        <input id="confirm_password" name="confirm_password" type="password" minlength="8" autocomplete="new-password" required>
                                    </div>
                                </div>
                                <div class="security-note">Your new password is securely hashed before it is saved. Never share your password with anyone.</div>
                                <div class="form-actions">
                                    <button type="submit" class="primary-button">Update Password</button>
                                    <a href="profile.php" class="secondary-button">Cancel</a>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </main>
</div>
</body>
</html>
