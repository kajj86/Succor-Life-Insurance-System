<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../auth/login.php");
    exit;
}
require_once "../config/database.php";

$userId = (int)$_SESSION["user_id"];
function e($v): string { return htmlspecialchars((string)($v ?? ""), ENT_QUOTES, "UTF-8"); }
function goList(): never { header("Location: beneficiaries.php"); exit; }

if (empty($_SESSION["csrf_token"])) $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
$csrf = $_SESSION["csrf_token"];
$errors = [];
$success = $_SESSION["beneficiary_success"] ?? "";
unset($_SESSION["beneficiary_success"]);
$pageError = "";
$action = $_GET["action"] ?? "list";
if (!in_array($action, ["list", "add", "edit"], true)) $action = "list";
$beneficiaryId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT) ?: 0;
$form = ["application_id"=>"", "first_name"=>"", "last_name"=>"", "relationship"=>"", "birth_date"=>"", "contact_number"=>"", "allocation_percentage"=>"100.00"];
$beneficiaries = [];
$customerApplications = [];
$customerId = 0;

try {
    $q = $pdo->prepare("SELECT customer_id FROM customers WHERE user_id = ?");
    $q->execute([$userId]);
    $customerId = (int)$q->fetchColumn();
    if (!$customerId) throw new RuntimeException("Customer profile not found.");

    $q = $pdo->prepare("
        SELECT a.application_id, a.application_number, a.application_status,
               ip.plan_name, p.policy_id, p.policy_number
        FROM applications a
        JOIN insurance_plans ip ON ip.plan_id = a.plan_id
        LEFT JOIN policies p ON p.application_id = a.application_id
        WHERE a.customer_id = ?
          AND a.application_status IN ('pending','under_review','approved')
        ORDER BY a.created_at DESC
    ");
    $q->execute([$customerId]);
    $customerApplications = $q->fetchAll();
    $appMap = [];
    foreach ($customerApplications as $app) $appMap[(int)$app["application_id"]] = $app;

    if ($action === "edit" && $_SERVER["REQUEST_METHOD"] !== "POST") {
        $q = $pdo->prepare("
            SELECT b.* FROM beneficiaries b
            JOIN applications a ON a.application_id = b.application_id
            WHERE b.beneficiary_id = ? AND a.customer_id = ?
        ");
        $q->execute([$beneficiaryId, $customerId]);
        $found = $q->fetch();
        if (!$found) {
            $action = "list";
            $errors[] = "Beneficiary not found in your account.";
        } else {
            foreach ($form as $key => $unused) $form[$key] = $found[$key] ?? "";
        }
    }

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        if (!hash_equals($csrf, $_POST["csrf_token"] ?? "")) {
            $errors[] = "Session verification failed. Refresh and try again.";
        } else {
            $op = $_POST["operation"] ?? "";
            if ($op === "delete") {
                $deleteId = filter_var($_POST["beneficiary_id"] ?? null, FILTER_VALIDATE_INT);
                if (!$deleteId) throw new RuntimeException("Invalid beneficiary selected.");
                $pdo->beginTransaction();
                $q = $pdo->prepare("
                    SELECT b.first_name, b.last_name
                    FROM beneficiaries b JOIN applications a ON a.application_id=b.application_id
                    WHERE b.beneficiary_id=? AND a.customer_id=? FOR UPDATE
                ");
                $q->execute([$deleteId, $customerId]);
                $row = $q->fetch();
                if (!$row) throw new RuntimeException("Beneficiary not found in your account.");
                $q = $pdo->prepare("DELETE FROM beneficiaries WHERE beneficiary_id=?");
                $q->execute([$deleteId]);
                $q = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, created_at) VALUES (?, 'Beneficiary Deleted', ?, NOW())");
                $q->execute([$userId, "Removed beneficiary {$row['first_name']} {$row['last_name']}"]);
                $pdo->commit();
                $_SESSION["beneficiary_success"] = "Beneficiary removed successfully.";
                goList();
            }

            if (!in_array($op, ["create", "update"], true)) throw new RuntimeException("Invalid request.");
            foreach ($form as $key => $unused) $form[$key] = trim((string)($_POST[$key] ?? ""));
            $appId = filter_var($form["application_id"], FILTER_VALIDATE_INT);
            if (!$appId || !isset($appMap[$appId])) $errors[] = "Select one of your pending, under-review, or approved applications.";
            if ($form["first_name"] === "" || strlen($form["first_name"]) > 100) $errors[] = "Enter a first name (maximum 100 characters).";
            if ($form["last_name"] === "" || strlen($form["last_name"]) > 100) $errors[] = "Enter a last name (maximum 100 characters).";
            if ($form["relationship"] === "" || strlen($form["relationship"]) > 50) $errors[] = "Enter a relationship (maximum 50 characters).";
            $date = DateTime::createFromFormat("Y-m-d", $form["birth_date"]);
            if (!$date || $date->format("Y-m-d") !== $form["birth_date"] || $form["birth_date"] > date("Y-m-d")) $errors[] = "Enter a valid birth date that is not in the future.";
            if ($form["contact_number"] !== "" && !preg_match('/^[0-9+\-\s()]{7,20}$/', $form["contact_number"])) $errors[] = "Enter a valid contact number (7–20 characters).";
            if (!is_numeric($form["allocation_percentage"]) || (float)$form["allocation_percentage"] <= 0 || (float)$form["allocation_percentage"] > 100) $errors[] = "Allocation must be greater than 0 and no more than 100%.";

            if (!$errors) {
                $pdo->beginTransaction();
                $q = $pdo->prepare("SELECT application_id FROM applications WHERE application_id=? AND customer_id=? AND application_status IN ('pending','under_review','approved') FOR UPDATE");
                $q->execute([$appId, $customerId]);
                if (!$q->fetchColumn()) throw new RuntimeException("Selected application is no longer available.");

                $currentId = $op === "update" ? (int)($_POST["beneficiary_id"] ?? 0) : 0;
                if ($op === "update") {
                    $q = $pdo->prepare("SELECT b.beneficiary_id FROM beneficiaries b JOIN applications a ON a.application_id=b.application_id WHERE b.beneficiary_id=? AND a.customer_id=? FOR UPDATE");
                    $q->execute([$currentId, $customerId]);
                    if (!$q->fetchColumn()) throw new RuntimeException("Beneficiary not found in your account.");
                }

                $sql = "SELECT COALESCE(SUM(allocation_percentage),0) FROM beneficiaries WHERE application_id=?";
                $params = [$appId];
                if ($op === "update") { $sql .= " AND beneficiary_id<>?"; $params[] = $currentId; }
                $q = $pdo->prepare($sql);
                $q->execute($params);
                $used = (float)$q->fetchColumn();
                if ($used + (float)$form["allocation_percentage"] > 100.0001) {
                    $errors[] = "Allocation for one application cannot exceed 100%. Available allocation: " . number_format(max(0, 100-$used), 2) . "%.";
                }

                if (!$errors) {
                    $policyId = $appMap[$appId]["policy_id"] ?: null;
                    if ($op === "create") {
                        $q = $pdo->prepare("INSERT INTO beneficiaries (application_id, policy_id, first_name, last_name, relationship, birth_date, contact_number, allocation_percentage, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                        $q->execute([$appId,$policyId,$form["first_name"],$form["last_name"],$form["relationship"],$form["birth_date"],$form["contact_number"] ?: null,number_format((float)$form["allocation_percentage"],2,".","")]);
                        $logAction = "Beneficiary Added";
                        $logDescription = "Added beneficiary {$form['first_name']} {$form['last_name']}";
                        $message = "Beneficiary added successfully.";
                    } else {
                        $q = $pdo->prepare("UPDATE beneficiaries SET application_id=?, policy_id=?, first_name=?, last_name=?, relationship=?, birth_date=?, contact_number=?, allocation_percentage=? WHERE beneficiary_id=?");
                        $q->execute([$appId,$policyId,$form["first_name"],$form["last_name"],$form["relationship"],$form["birth_date"],$form["contact_number"] ?: null,number_format((float)$form["allocation_percentage"],2,".",""),$currentId]);
                        $logAction = "Beneficiary Updated";
                        $logDescription = "Updated beneficiary {$form['first_name']} {$form['last_name']}";
                        $message = "Beneficiary updated successfully.";
                    }
                    $q = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, created_at) VALUES (?, ?, ?, NOW())");
                    $q->execute([$userId,$logAction,$logDescription]);
                    $pdo->commit();
                    $_SESSION["beneficiary_success"] = $message;
                    goList();
                }
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
            $action = $op === "update" ? "edit" : "add";
            if ($op === "update") $beneficiaryId = (int)($_POST["beneficiary_id"] ?? 0);
        }
    }

    $q = $pdo->prepare("
        SELECT b.beneficiary_id,b.first_name,b.last_name,b.relationship,b.birth_date,
               b.contact_number,b.allocation_percentage,b.created_at,a.application_number,
               p.policy_number,ip.plan_name
        FROM beneficiaries b
        JOIN applications a ON a.application_id=b.application_id
        JOIN customers c ON c.customer_id=a.customer_id
        JOIN insurance_plans ip ON ip.plan_id=a.plan_id
        LEFT JOIN policies p ON p.policy_id=b.policy_id
        WHERE c.user_id=?
        ORDER BY b.created_at DESC,b.beneficiary_id DESC
    ");
    $q->execute([$userId]);
    $beneficiaries = $q->fetchAll();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Beneficiary management error: " . $ex->getMessage());
    $pageError = "We couldn't complete that request. Please check your information and try again.";
}

$totalBeneficiaries = count($beneficiaries);
$isForm = in_array($action, ["add","edit"], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Beneficiaries | Succor</title>
<link rel="stylesheet" href="../assets/css/dashboard.css">
<style>
.main-content{padding:28px 32px 40px!important;min-width:0;box-sizing:border-box}
.beneficiary-page{padding:0;max-width:none;width:100%;margin:0;box-sizing:border-box}
.page-heading{margin-bottom:26px}.page-heading h1{margin:0 0 7px;color:#202B27;font-size:27px;font-weight:750}.page-heading p{margin:0;color:#78827D;font-size:14px}
.summary-card{display:inline-block;min-width:220px;padding:18px 22px;margin-bottom:25px;background:#fff;border:1px solid #E4EAE6;border-radius:13px}.summary-card span{display:block;color:#78827D;font-size:12px}.summary-card strong{display:block;margin-top:7px;color:#24594E;font-size:27px}
.section-heading{display:flex;justify-content:space-between;align-items:center;gap:18px;margin-bottom:15px}.section-heading h2{margin:0 0 5px;color:#202B27;font-size:20px}.section-heading p{margin:0;color:#78827D;font-size:13px}
.primary-button,.secondary-button,.action-button{display:inline-flex;align-items:center;justify-content:center;min-height:39px;padding:0 15px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;cursor:pointer}
.primary-button{border:1px solid #24594E;background:#24594E;color:#fff}.primary-button:hover{background:#1B493F}.secondary-button{border:1px solid #DCE4DE;background:#fff;color:#43534B}
.action-button{min-height:32px;padding:0 10px;border:1px solid #DCE8E0;background:#EFF6F1;color:#24594E}.delete-button{border-color:#F0D8D4;background:#FFF4F2;color:#A33B32}
.notice{padding:13px 15px;border-radius:9px;margin-bottom:16px;font-size:13px;line-height:1.55}.notice.success{background:#EAF5ED;border:1px solid #D5E9DA;color:#287344}.notice.error{background:#FFF3F1;border:1px solid #F0D8D4;color:#A33B32}.notice ul{margin:6px 0 0;padding-left:19px}.notice.error strong{display:block;margin-bottom:3px}.notice.error li{margin-top:2px}
.table-card,.form-card,.empty-card{background:#fff;border:1px solid #E4EAE6;border-radius:14px;overflow:hidden}.table-wrap{overflow-x:auto}
.beneficiary-table{width:100%;min-width:1020px;border-collapse:collapse}.beneficiary-table th{padding:14px 15px;background:#F7F9F7;color:#78827D;text-align:left;font-size:11px;font-weight:700;white-space:nowrap}.beneficiary-table td{padding:15px;border-top:1px solid #E8EDE9;color:#35423C;font-size:12px;vertical-align:middle}.beneficiary-table tbody tr:hover{background:#FAFCFA}
.beneficiary-name{color:#153C35;font-weight:700}.subtext{display:block;margin-top:4px;color:#87918B;font-size:11px}.allocation-badge{display:inline-flex;padding:6px 10px;border-radius:20px;background:#E5F2EB;color:#24594E;font-size:11px;font-weight:700;white-space:nowrap}
.action-group{display:flex;gap:7px;align-items:center}.inline-form{display:inline}.empty-card{padding:48px 20px;text-align:center}.empty-card h3{margin:0 0 8px;color:#153C35;font-size:18px}.empty-card p{max-width:430px;margin:0 auto 18px;color:#78827D;font-size:13px;line-height:1.6}
.form-card{max-width:760px;padding:24px}.form-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:15px;margin-bottom:22px}.form-heading h2{margin:0 0 5px;color:#202B27;font-size:20px}.form-heading p{margin:0;color:#78827D;font-size:13px}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:17px}.field{display:flex;flex-direction:column;gap:7px}.field.full{grid-column:1/-1}.field label{color:#43534B;font-size:12px;font-weight:700}.field input,.field select{width:100%;height:43px;padding:0 12px;border:1px solid #DCE4DE;border-radius:8px;background:#fff;color:#202B27;font:inherit;font-size:13px;box-sizing:border-box}.field input:focus,.field select:focus{outline:3px solid #DCEBE4;border-color:#78A494}.field small{color:#78827D;font-size:11px;line-height:1.5}
.form-actions{display:flex;gap:9px;margin-top:22px;padding-top:18px;border-top:1px solid #EDF0ED}.form-note{padding:12px 14px;margin-top:16px;border-radius:9px;background:#F4F8F5;color:#5E6D64;font-size:12px;line-height:1.6}.allocation-help{display:block;margin-top:6px;padding:9px 11px;border-radius:7px;background:#F7F9F7;color:#65736B;font-size:11px;line-height:1.5}.allocation-help.warning{background:#FFF6E8;color:#8A5A13}.field input:disabled{background:#F3F5F3;color:#78827D;cursor:not-allowed}
@media(max-width:900px){.main-content{padding:24px 22px 35px!important}}@media(max-width:600px){.main-content{padding:20px 15px 30px!important}.page-heading h1{font-size:23px}.section-heading{align-items:flex-start;flex-direction:column}.form-card{padding:17px}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.form-actions{flex-direction:column}.form-actions a,.form-actions button{width:100%}}
</style>
</head>
<body>
<div class="dashboard-container">
<?php require_once "../includes/customer-sidebar.php"; ?>
<main class="main-content">
<div class="beneficiary-page">
<header class="page-heading"><h1>Beneficiaries</h1><p>View and manage the people designated to receive your insurance benefits.</p></header>

<?php if ($pageError): ?><div class="notice error"><?=e($pageError)?></div><?php endif; ?>
<?php if ($success): ?><div class="notice success"><?=e($success)?></div><?php endif; ?>
<?php if ($errors): ?><div class="notice error"><strong>We couldn’t save this beneficiary yet.</strong><ul><?php foreach($errors as $error): ?><li><?=e($error)?></li><?php endforeach; ?></ul></div><?php endif; ?>

<div class="summary-card"><span>Total Registered Beneficiaries</span><strong><?=$totalBeneficiaries?></strong></div>

<?php if ($isForm): ?>
<section class="form-card">
<div class="form-heading"><div><h2><?=$action==="edit"?"Edit Beneficiary":"Add Beneficiary"?></h2><p>Enter the beneficiary's information below.</p></div><a class="secondary-button" href="beneficiaries.php">Back</a></div>
<?php if (!$customerApplications): ?>
<div class="notice error">You need an eligible application (pending, under review, or approved) before adding a beneficiary.</div>
<?php else: ?>
<form method="POST" action="beneficiaries.php?action=<?=$action?><?=$action==="edit"?"&id=".(int)$beneficiaryId:""?>">
<input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><input type="hidden" name="operation" value="<?=$action==="edit"?"update":"create"?>">
<?php if($action==="edit"): ?><input type="hidden" name="beneficiary_id" value="<?=(int)$beneficiaryId?>"><?php endif; ?>
<div class="form-grid">
<div class="field full"><label for="application_id">Insurance Application</label><select id="application_id" name="application_id" required><option value="">Select an application</option><?php foreach($customerApplications as $app): ?><option value="<?=(int)$app["application_id"]?>" <?=((string)$form["application_id"]===(string)$app["application_id"])?"selected":""?>><?=e($app["plan_name"])?> — <?=e($app["application_number"])?> (<?=e(str_replace("_"," ",$app["application_status"]))?>)</option><?php endforeach; ?></select><small>Choose which insurance application this beneficiary belongs to.</small></div>
<div class="field"><label for="first_name">First Name</label><input id="first_name" name="first_name" maxlength="100" value="<?=e($form["first_name"])?>" required></div>
<div class="field"><label for="last_name">Last Name</label><input id="last_name" name="last_name" maxlength="100" value="<?=e($form["last_name"])?>" required></div>
<div class="field"><label for="relationship">Relationship</label><input id="relationship" name="relationship" maxlength="50" placeholder="e.g. Spouse, Child, Parent" value="<?=e($form["relationship"])?>" required></div>
<div class="field"><label for="birth_date">Birth Date</label><input id="birth_date" name="birth_date" type="date" max="<?=date("Y-m-d")?>" value="<?=e($form["birth_date"])?>" required></div>
<div class="field"><label for="contact_number">Contact Number</label><input id="contact_number" name="contact_number" type="tel" maxlength="20" placeholder="e.g. 09XXXXXXXXX" value="<?=e($form["contact_number"])?>"></div>
<div class="field"><label for="allocation_percentage">Benefit Allocation (%)</label><input id="allocation_percentage" name="allocation_percentage" type="number" min="0.01" max="100" step="0.01" value="<?=e($form["allocation_percentage"])?>" required><small>All beneficiaries linked to this application share a maximum total of 100%.</small></div>
</div>
<div class="form-note">Each insurance application has a total beneficiary allocation limit of 100%. For example, one beneficiary can receive 100%, or two beneficiaries can receive 60% and 40%. If an application already has a beneficiary at 100%, edit that beneficiary’s allocation first or select a different application.</div>
<div class="form-actions"><button type="submit" class="primary-button"><?=$action==="edit"?"Save Changes":"Add Beneficiary"?></button><a href="beneficiaries.php" class="secondary-button">Cancel</a></div>
</form>
<?php endif; ?>
</section>
<?php else: ?>
<div class="section-heading"><div><h2>My Beneficiaries</h2><p>Manage the people designated to receive your insurance benefits.</p></div><a href="beneficiaries.php?action=add" class="primary-button">Add Beneficiary</a></div>
<?php if($beneficiaries): ?>
<section class="table-card"><div class="table-wrap"><table class="beneficiary-table">
<thead><tr><th>Beneficiary Name</th><th>Relationship</th><th>Contact Number</th><th>Insurance Plan</th><th>Policy Number</th><th>Allocation</th><th>Actions</th></tr></thead>
<tbody><?php foreach($beneficiaries as $b): ?><tr>
<td><span class="beneficiary-name"><?=e($b["first_name"]." ".$b["last_name"])?></span><span class="subtext"><?=e($b["application_number"])?></span></td>
<td><?=e($b["relationship"])?></td><td><?=e($b["contact_number"]?: "Not provided")?></td><td><?=e($b["plan_name"])?></td><td><?=e($b["policy_number"]?: "Not assigned")?></td>
<td><span class="allocation-badge"><?=number_format((float)$b["allocation_percentage"],2)?>%</span></td>
<td><div class="action-group"><a class="action-button" href="beneficiaries.php?action=edit&id=<?=(int)$b["beneficiary_id"]?>">Edit</a>
<form class="inline-form" method="POST" action="beneficiaries.php" onsubmit="return confirm('Are you sure you want to remove this beneficiary?');"><input type="hidden" name="csrf_token" value="<?=e($csrf)?>"><input type="hidden" name="operation" value="delete"><input type="hidden" name="beneficiary_id" value="<?=(int)$b["beneficiary_id"]?>"><button type="submit" class="action-button delete-button">Remove</button></form></div></td>
</tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
<section class="empty-card"><h3>No Beneficiaries Yet</h3><p>Add a beneficiary to one of your eligible insurance applications. You can edit or remove the record later.</p><a href="beneficiaries.php?action=add" class="primary-button">Add Beneficiary</a></section>
<?php endif; ?>
<?php endif; ?>
</div>
</main>
</div>
</body>
</html>
