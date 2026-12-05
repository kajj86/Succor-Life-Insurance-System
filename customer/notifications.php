<?php
session_start();

if (
    !isset($_SESSION["user_id"], $_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function escape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$userId = (int) $_SESSION["user_id"];
$errorMessage = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $submittedToken = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $submittedToken)) {
        http_response_code(403);
        exit("Invalid request. Please refresh the page and try again.");
    }

    $action = $_POST["action"] ?? "";

    try {
        if ($action === "mark_read") {
            $notificationId = filter_input(INPUT_POST, "notification_id", FILTER_VALIDATE_INT);

            if (!$notificationId || $notificationId < 1) {
                $errorMessage = "Invalid notification selected.";
            } else {
                $stmt = $pdo->prepare("
                    UPDATE notifications
                    SET is_read = 1
                    WHERE notification_id = ?
                      AND user_id = ?
                ");
                $stmt->execute([$notificationId, $userId]);
            }
        } elseif ($action === "mark_all_read") {
            $stmt = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE user_id = ?
                  AND is_read = 0
            ");
            $stmt->execute([$userId]);
        } else {
            $errorMessage = "Invalid notification action.";
        }

        if ($errorMessage === "") {
            header("Location: notifications.php?updated=1");
            exit;
        }
    } catch (PDOException $e) {
        error_log("Customer notification update failed: " . $e->getMessage());
        $errorMessage = "Unable to update notifications right now. Please try again.";
    }
}

try {
    $stmt = $pdo->prepare("
        SELECT notification_id, title, message, notification_type, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC, notification_id DESC
    ");
    $stmt->execute([$userId]);
    $notifications = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Customer notifications page failed: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load notifications. Please try again later.");
}

$totalNotifications = count($notifications);
$unreadNotifications = count(array_filter(
    $notifications,
    static fn($notification) => (int)$notification["is_read"] === 0
));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | Succor</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .notifications-page {
            max-width: 1100px;
            margin: 0 auto;
        }

        .notifications-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 24px;
        }

        .notifications-heading h1 {
            margin: 0 0 6px;
            color: #202B27;
            font-size: 26px;
        }

        .notifications-heading p {
            margin: 0;
            color: #78827D;
            font-size: 13px;
        }

        .notification-summary {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .notification-summary-card {
            padding: 19px 21px;
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 12px;
        }

        .notification-summary-card span {
            display: block;
            margin-bottom: 8px;
            color: #78827D;
            font-size: 12px;
        }

        .notification-summary-card strong {
            color: #153C35;
            font-size: 26px;
        }

        .notification-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .notification-toolbar h2 {
            margin: 0;
            color: #202B27;
            font-size: 18px;
        }

        .mark-all-button,
        .mark-read-button {
            border: 0;
            border-radius: 8px;
            background: #24594E;
            color: #FFFFFF;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }

        .mark-all-button {
            padding: 10px 14px;
        }

        .mark-all-button:disabled {
            background: #AEBBB4;
            cursor: not-allowed;
        }

        .notification-list {
            display: grid;
            gap: 12px;
        }

        .notification-item {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
            padding: 19px 20px;
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 12px;
        }

        .notification-item.unread {
            background: #F5FAF7;
            border-color: #BFD8CC;
        }

        .notification-content {
            min-width: 0;
        }

        .notification-title-row {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 9px;
            margin-bottom: 7px;
        }

        .notification-title-row h3 {
            margin: 0;
            color: #202B27;
            font-size: 14px;
        }

        .notification-unread-label {
            padding: 4px 8px;
            border-radius: 999px;
            background: #DCEBE4;
            color: #24594E;
            font-size: 10px;
            font-weight: 700;
        }

        .notification-message {
            margin: 0 0 9px;
            color: #59655F;
            font-size: 13px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .notification-date {
            color: #8A948E;
            font-size: 11px;
        }

        .mark-read-button {
            flex: 0 0 auto;
            padding: 9px 12px;
            white-space: nowrap;
        }

        .notification-empty {
            padding: 42px 20px;
            background: #FFFFFF;
            border: 1px solid #E4EAE6;
            border-radius: 12px;
            text-align: center;
        }

        .notification-empty h3 {
            margin: 0 0 7px;
            color: #202B27;
            font-size: 15px;
        }

        .notification-empty p {
            margin: 0;
            color: #78827D;
            font-size: 13px;
        }

        .notification-alert {
            margin-bottom: 16px;
            padding: 11px 14px;
            border-radius: 8px;
            background: #FCE7E5;
            color: #96352D;
            font-size: 13px;
        }

        @media (max-width: 650px) {
            .notifications-heading,
            .notification-toolbar {
                align-items: stretch;
                flex-direction: column;
            }

            .notification-summary {
                grid-template-columns: 1fr 1fr;
            }

            .notification-item {
                flex-direction: column;
            }

            .mark-read-button {
                align-self: flex-start;
            }
        }
    </style>
</head>
<body>
<?php require_once "../includes/customer-sidebar.php"; ?>

<main class="main-content">
    <div class="notifications-page">
        <header class="notifications-heading">
            <div>
                <h1>Notifications</h1>
                <p>Stay updated on your applications, policies, payments, and claims.</p>
            </div>
        </header>

        <?php if ($errorMessage !== ""): ?>
            <div class="notification-alert"><?= escape($errorMessage) ?></div>
        <?php endif; ?>

        <section class="notification-summary">
            <div class="notification-summary-card">
                <span>Total Notifications</span>
                <strong><?= $totalNotifications ?></strong>
            </div>
            <div class="notification-summary-card">
                <span>Unread Notifications</span>
                <strong><?= $unreadNotifications ?></strong>
            </div>
        </section>

        <div class="notification-toolbar">
            <h2>Recent Notifications</h2>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION["csrf_token"]) ?>">
                <input type="hidden" name="action" value="mark_all_read">
                <button
                    class="mark-all-button"
                    type="submit"
                    <?= $unreadNotifications === 0 ? "disabled" : "" ?>
                >Mark All as Read</button>
            </form>
        </div>

        <?php if ($notifications): ?>
            <section class="notification-list">
                <?php foreach ($notifications as $notification): ?>
                    <?php $isUnread = (int)$notification["is_read"] === 0; ?>
                    <article class="notification-item <?= $isUnread ? "unread" : "" ?>">
                        <div class="notification-content">
                            <div class="notification-title-row">
                                <h3><?= escape($notification["title"]) ?></h3>
                                <?php if ($isUnread): ?>
                                    <span class="notification-unread-label">UNREAD</span>
                                <?php endif; ?>
                            </div>
                            <p class="notification-message"><?= escape($notification["message"]) ?></p>
                            <time class="notification-date" datetime="<?= escape($notification["created_at"]) ?>">
                                <?= escape(date("M j, Y · g:i A", strtotime($notification["created_at"]))) ?>
                            </time>
                        </div>

                        <?php if ($isUnread): ?>
                            <form method="POST">
                                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION["csrf_token"]) ?>">
                                <input type="hidden" name="action" value="mark_read">
                                <input type="hidden" name="notification_id" value="<?= (int)$notification["notification_id"] ?>">
                                <button class="mark-read-button" type="submit">Mark as Read</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php else: ?>
            <div class="notification-empty">
                <h3>No notifications yet</h3>
                <p>Updates about your Succor account will appear here.</p>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
