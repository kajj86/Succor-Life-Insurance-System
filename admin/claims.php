<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/database.php";

function h($value): string {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

$claimStatuses = ["pending", "under_review", "approved", "rejected"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";
if (!in_array($statusFilter, $claimStatuses, true)) {
    $statusFilter = "";
}

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(
        cl.claim_number LIKE ?
        OR cl.claimant_name LIKE ?
        OR u.email LIKE ?
        OR p.policy_number LIKE ?
        OR CONCAT_WS(' ', c.first_name, c.middle_name, c.last_name) LIKE ?
        OR CAST(cl.claim_id AS CHAR) LIKE ?
    )";
    $term = "%" . $search . "%";
    array_push($params, $term, $term, $term, $term, $term, $term);
}

if ($statusFilter !== "") {
    $where[] = "cl.claim_status = ?";
    $params[] = $statusFilter;
}

$sql = "
    SELECT
        cl.claim_id,
        cl.claim_number,
        cl.claimant_name,
        cl.relationship,
        cl.claim_amount,
        cl.claim_reason,
        cl.claim_status,
        cl.decision_reason,
        cl.submitted_at,
        cl.reviewed_at,
        p.policy_id,
        p.policy_number,
        p.policy_status,
        c.first_name,
        c.middle_name,
        c.last_name,
        u.email AS customer_email,
        ag.first_name AS agent_first_name,
        ag.last_name AS agent_last_name,
        ag.employee_number
    FROM claims cl
    INNER JOIN policies p ON p.policy_id = cl.policy_id
    INNER JOIN applications ap ON ap.application_id = p.application_id
    INNER JOIN customers c ON c.customer_id = ap.customer_id
    INNER JOIN users u ON u.user_id = c.user_id
    LEFT JOIN agents ag ON ag.agent_id = cl.agent_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY cl.submitted_at DESC, cl.claim_id DESC";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $claims = $stmt->fetchAll();

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_claims,
            SUM(claim_status = 'pending') AS pending_claims,
            SUM(claim_status = 'under_review') AS under_review_claims,
            SUM(claim_status = 'approved') AS approved_claims,
            SUM(claim_status = 'rejected') AS rejected_claims
        FROM claims
    ")->fetch();
} catch (PDOException $e) {
    error_log("Admin claims page query failed: " . $e->getMessage());
    $claims = [];
    $stats = [
        "total_claims" => 0,
        "pending_claims" => 0,
        "under_review_claims" => 0,
        "approved_claims" => 0,
        "rejected_claims" => 0
    ];
    $pageError = "Unable to load claims. Please refresh the page.";
}

$viewId = filter_input(INPUT_GET, "view", FILTER_VALIDATE_INT);
$viewClaim = null;
$viewDocuments = [];

if ($viewId) {
    try {
        $detailStmt = $pdo->prepare("
            SELECT
                cl.*,
                p.policy_number,
                p.policy_status,
                p.coverage_amount,
                p.premium_amount,
                p.payment_frequency,
                ap.application_number,
                c.first_name AS customer_first_name,
                c.middle_name AS customer_middle_name,
                c.last_name AS customer_last_name,
                c.phone AS customer_phone,
                c.address AS customer_address,
                u.email AS customer_email,
                ag.first_name AS agent_first_name,
                ag.last_name AS agent_last_name,
                ag.employee_number
            FROM claims cl
            INNER JOIN policies p ON p.policy_id = cl.policy_id
            INNER JOIN applications ap ON ap.application_id = p.application_id
            INNER JOIN customers c ON c.customer_id = ap.customer_id
            INNER JOIN users u ON u.user_id = c.user_id
            LEFT JOIN agents ag ON ag.agent_id = cl.agent_id
            WHERE cl.claim_id = ?
        ");
        $detailStmt->execute([$viewId]);
        $viewClaim = $detailStmt->fetch() ?: null;

        if ($viewClaim) {
            $documentsStmt = $pdo->prepare("
                SELECT document_name, document_type, uploaded_at
                FROM claim_documents
                WHERE claim_id = ?
                ORDER BY uploaded_at DESC
            ");
            $documentsStmt->execute([$viewId]);
            $viewDocuments = $documentsStmt->fetchAll();
        }
    } catch (PDOException $e) {
        error_log("Admin claim detail query failed: " . $e->getMessage());
        $detailError = "Unable to load the claim details.";
    }
}

function claimStatusClass(string $status): string {
    return match ($status) {
        "pending" => "pending",
        "under_review" => "review",
        "approved" => "approved",
        "rejected" => "rejected",
        default => ""
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Claims Management | Succor Admin</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        .admin-content{padding:32px;min-width:0}
        .page-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:25px}
        .page-heading h1{margin:0 0 7px;color:#202B27;font-size:28px}
        .page-heading p{margin:0;color:#78827D}
        .claim-stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:13px;margin-bottom:22px}
        .claim-stat,.claim-table-wrap,.detail-card{background:#fff;border:1px solid #E6EBE7;border-radius:14px}
        .claim-stat{padding:17px}
        .claim-stat span{display:block;color:#78827D;font-size:12px;margin-bottom:8px}
        .claim-stat strong{display:block;color:#202B27;font-size:24px}
        .flash-message{padding:13px 16px;border-radius:9px;margin-bottom:18px;font-size:14px}
        .flash-error{background:#FBE9E7;color:#A33B32}
        .claim-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#fff;border:1px solid #E6EBE7;border-radius:14px;padding:15px;margin-bottom:18px}
        .claim-toolbar input,.claim-toolbar select{min-height:41px;border:1px solid #DCE3DE;border-radius:8px;padding:0 12px;background:#fff;color:#202B27;font:inherit}
        .claim-toolbar input{flex:1 1 250px}
        .primary-button,.secondary-button{display:inline-flex;align-items:center;justify-content:center;min-height:41px;padding:0 16px;border-radius:8px;font-weight:650;text-decoration:none;cursor:pointer}
        .primary-button{border:0;background:#24594E;color:#fff}.secondary-button{border:1px solid #DCE3DE;background:#fff;color:#43534B}
        .claim-table-wrap{overflow:hidden}
        .table-heading{padding:18px 21px;border-bottom:1px solid #E6EBE7;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .table-heading h2{margin:0;font-size:17px;color:#202B27}.table-heading span{font-size:13px;color:#78827D}
        .claim-table{width:100%;border-collapse:collapse}
        .claim-table th{background:#F7F8F6;color:#78827D;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;padding:13px 14px;white-space:nowrap}
        .claim-table td{padding:15px 14px;border-top:1px solid #EDF0ED;color:#43534B;font-size:13px;vertical-align:middle}
        .claim-number{font-weight:700;color:#202B27;margin-bottom:4px}
        .secondary-text{color:#78827D;font-size:12px;line-height:1.5}
        .status-badge{display:inline-flex;align-items:center;justify-content:center;min-height:26px;padding:0 10px;border-radius:20px;font-size:12px;font-weight:700;line-height:1;text-transform:capitalize;white-space:nowrap}
        .status-badge.pending{background:#FFF3D9;color:#946200}.status-badge.review{background:#E8F0FA;color:#315F91}.status-badge.approved{background:#E5F3E9;color:#287344}.status-badge.rejected{background:#FBE9E7;color:#A33B32}
        .view-button{display:inline-flex;align-items:center;justify-content:center;min-height:33px;padding:0 11px;border-radius:7px;background:#EAF3EF;border:1px solid #D5E6DE;color:#24594E;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap}
        .empty-row{text-align:center;padding:38px 15px!important;color:#78827D!important}
        .detail-card{padding:22px;margin-bottom:20px}
        .detail-header{display:flex;justify-content:space-between;align-items:flex-start;gap:15px;margin-bottom:18px}
        .detail-header h2{margin:0 0 6px;color:#202B27;font-size:19px}
        .detail-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px}
        .detail-item span{display:block;color:#78827D;font-size:12px;margin-bottom:5px}
        .detail-item strong{color:#202B27;font-size:14px;font-weight:650;overflow-wrap:anywhere}
        .detail-subtitle{margin:22px 0 13px;color:#202B27;font-size:15px}
        .documents-table{width:100%;border-collapse:collapse}
        .documents-table th,.documents-table td{text-align:left;padding:11px;border-bottom:1px solid #EDF0ED;font-size:13px}
        .documents-table th{color:#78827D;font-size:11px;text-transform:uppercase}
        .back-link{color:#24594E;font-weight:650;text-decoration:none}
        .reason-text{white-space:pre-wrap;line-height:1.6;color:#43534B;font-size:13px}
        @media(max-width:1200px){.claim-stats{grid-template-columns:repeat(3,minmax(0,1fr))}.claim-table-wrap{overflow-x:auto}.claim-table{min-width:1050px}}
        @media(max-width:700px){.admin-content{padding:20px 14px}.page-heading h1{font-size:23px}.claim-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.claim-stat{padding:14px}.claim-stat strong{font-size:21px}.claim-toolbar{align-items:stretch}.claim-toolbar input,.claim-toolbar select,.claim-toolbar button,.claim-toolbar a{width:100%}.detail-card{padding:17px}.detail-grid{grid-template-columns:1fr 1fr}}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include "../includes/admin-sidebar.php"; ?>

    <main class="main-content admin-content">
        <div class="page-heading">
            <div>
                <h1>Claims Management</h1>
                <p>Monitor submitted insurance claims and review their processing progress.</p>
            </div>
        </div>

        <?php if (isset($pageError)): ?>
            <div class="flash-message flash-error"><?= h($pageError) ?></div>
        <?php endif; ?>
        <?php if (isset($detailError)): ?>
            <div class="flash-message flash-error"><?= h($detailError) ?></div>
        <?php endif; ?>

        <section class="claim-stats">
            <div class="claim-stat"><span>Total Claims</span><strong><?= (int)$stats["total_claims"] ?></strong></div>
            <div class="claim-stat"><span>Pending</span><strong><?= (int)$stats["pending_claims"] ?></strong></div>
            <div class="claim-stat"><span>Under Review</span><strong><?= (int)$stats["under_review_claims"] ?></strong></div>
            <div class="claim-stat"><span>Approved</span><strong><?= (int)$stats["approved_claims"] ?></strong></div>
            <div class="claim-stat"><span>Rejected</span><strong><?= (int)$stats["rejected_claims"] ?></strong></div>
        </section>

        <?php if ($viewId): ?>
            <section class="detail-card">
                <div class="detail-header">
                    <div>
                        <h2>Claim Details</h2>
                        <?php if ($viewClaim): ?>
                            <div class="secondary-text"><?= h($viewClaim["claim_number"]) ?></div>
                        <?php endif; ?>
                    </div>
                    <a class="back-link" href="claims.php">← Back to Claims</a>
                </div>

                <?php if (!$viewClaim): ?>
                    <p class="secondary-text">The requested claim could not be found.</p>
                <?php else: ?>
                    <div class="detail-grid">
                        <div class="detail-item"><span>Claim Number</span><strong><?= h($viewClaim["claim_number"]) ?></strong></div>
                        <div class="detail-item"><span>Claimant Name</span><strong><?= h($viewClaim["claimant_name"]) ?></strong></div>
                        <div class="detail-item"><span>Relationship</span><strong><?= h($viewClaim["relationship"]) ?></strong></div>
                        <div class="detail-item"><span>Customer Name</span><strong><?= h(trim($viewClaim["customer_first_name"] . " " . ($viewClaim["customer_middle_name"] ?? "") . " " . $viewClaim["customer_last_name"])) ?></strong></div>
                        <div class="detail-item"><span>Customer Email</span><strong><?= h($viewClaim["customer_email"]) ?></strong></div>
                        <div class="detail-item"><span>Customer Phone</span><strong><?= h($viewClaim["customer_phone"]) ?></strong></div>
                        <div class="detail-item"><span>Policy Number</span><strong><?= h($viewClaim["policy_number"]) ?></strong></div>
                        <div class="detail-item"><span>Policy Status</span><strong><?= h(ucfirst($viewClaim["policy_status"])) ?></strong></div>
                        <div class="detail-item"><span>Application Number</span><strong><?= h($viewClaim["application_number"]) ?></strong></div>
                        <div class="detail-item"><span>Claim Amount</span><strong>₱<?= number_format((float)$viewClaim["claim_amount"], 2) ?></strong></div>
                        <div class="detail-item"><span>Claim Status</span><strong><span class="status-badge <?= h(claimStatusClass($viewClaim["claim_status"])) ?>"><?= h(str_replace("_", " ", $viewClaim["claim_status"])) ?></span></strong></div>
                        <div class="detail-item"><span>Assigned Agent</span><strong><?= $viewClaim["agent_first_name"] ? h($viewClaim["agent_first_name"] . " " . $viewClaim["agent_last_name"]) : "Not assigned" ?></strong></div>
                        <div class="detail-item"><span>Submitted At</span><strong><?= h($viewClaim["submitted_at"] ? date("M d, Y g:i A", strtotime($viewClaim["submitted_at"])) : "—") ?></strong></div>
                        <div class="detail-item"><span>Reviewed At</span><strong><?= h($viewClaim["reviewed_at"] ? date("M d, Y g:i A", strtotime($viewClaim["reviewed_at"])) : "Not reviewed") ?></strong></div>
                        <div class="detail-item"><span>Agent Employee No.</span><strong><?= h($viewClaim["employee_number"] ?: "—") ?></strong></div>
                    </div>

                    <h3 class="detail-subtitle">Claim Reason</h3>
                    <p class="reason-text"><?= h($viewClaim["claim_reason"]) ?></p>

                    <h3 class="detail-subtitle">Decision Reason</h3>
                    <p class="reason-text"><?= h($viewClaim["decision_reason"] ?: "No decision has been recorded.") ?></p>

                    <h3 class="detail-subtitle">Supporting Documents</h3>
                    <?php if (!$viewDocuments): ?>
                        <p class="secondary-text">No supporting documents are recorded for this claim.</p>
                    <?php else: ?>
                        <div style="overflow-x:auto">
                            <table class="documents-table">
                                <thead><tr><th>Document</th><th>Type</th><th>Uploaded</th></tr></thead>
                                <tbody>
                                <?php foreach ($viewDocuments as $document): ?>
                                    <tr>
                                        <td><?= h($document["document_name"]) ?></td>
                                        <td><?= h($document["document_type"]) ?></td>
                                        <td><?= h($document["uploaded_at"] ? date("M d, Y g:i A", strtotime($document["uploaded_at"])) : "—") ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <form class="claim-toolbar" method="GET" action="claims.php">
            <input type="search" name="search" value="<?= h($search) ?>" placeholder="Search claim no., claimant, customer, email, policy or ID">
            <select name="status" aria-label="Filter by claim status">
                <option value="">All statuses</option>
                <?php foreach ($claimStatuses as $status): ?>
                    <option value="<?= h($status) ?>" <?= $statusFilter === $status ? "selected" : "" ?>><?= h(ucwords(str_replace("_", " ", $status))) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="primary-button" type="submit">Apply Filters</button>
            <a class="secondary-button" href="claims.php">Reset</a>
        </form>

        <section class="claim-table-wrap">
            <div class="table-heading">
                <h2>All Claims</h2>
                <span><?= count($claims) ?> result(s)</span>
            </div>
            <table class="claim-table">
                <thead>
                    <tr>
                        <th>Claim</th>
                        <th>Claimant</th>
                        <th>Policy</th>
                        <th>Customer</th>
                        <th>Claim Amount</th>
                        <th>Status</th>
                        <th>Assigned Agent</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$claims): ?>
                    <tr><td colspan="9" class="empty-row">No claims found.</td></tr>
                <?php else: ?>
                    <?php foreach ($claims as $claim): ?>
                        <?php $customerName = trim($claim["first_name"] . " " . ($claim["middle_name"] ?? "") . " " . $claim["last_name"]); ?>
                        <tr>
                            <td>
                                <div class="claim-number"><?= h($claim["claim_number"]) ?></div>
                                <div class="secondary-text">ID: <?= (int)$claim["claim_id"] ?></div>
                            </td>
                            <td>
                                <div class="claim-number"><?= h($claim["claimant_name"]) ?></div>
                                <div class="secondary-text"><?= h($claim["relationship"]) ?></div>
                            </td>
                            <td><?= h($claim["policy_number"]) ?></td>
                            <td>
                                <div class="claim-number"><?= h($customerName) ?></div>
                                <div class="secondary-text"><?= h($claim["customer_email"]) ?></div>
                            </td>
                            <td>₱<?= number_format((float)$claim["claim_amount"], 2) ?></td>
                            <td><span class="status-badge <?= h(claimStatusClass($claim["claim_status"])) ?>"><?= h(str_replace("_", " ", $claim["claim_status"])) ?></span></td>
                            <td>
                                <?php if ($claim["agent_first_name"]): ?>
                                    <div class="claim-number"><?= h($claim["agent_first_name"] . " " . $claim["agent_last_name"]) ?></div>
                                    <div class="secondary-text"><?= h($claim["employee_number"]) ?></div>
                                <?php else: ?>
                                    <span class="secondary-text">Not assigned</span>
                                <?php endif; ?>
                            </td>
                            <td><?= h($claim["submitted_at"] ? date("M d, Y", strtotime($claim["submitted_at"])) : "—") ?></td>
                            <td><a class="view-button" href="claims.php?view=<?= (int)$claim["claim_id"] ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </section>
    </main>
</div>
</body>
</html>
