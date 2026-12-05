
<?php
$currentPage = basename($_SERVER["PHP_SELF"]);

if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}
?>


<style>
/* Sidebar logout button */
.sidebar .logout-form {
    width: 100%;
    margin: auto 0 0 !important;
    padding: 18px 0 0 !important;
}

.sidebar .logout-form .logout-link {
    appearance: none;
    -webkit-appearance: none;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    min-height: 42px;
    margin: 0 !important;
    padding: 10px 14px !important;
    background: transparent !important;
    color: #FFFFFF !important;
    border: 1px solid rgba(255, 255, 255, 0.30) !important;
    border-radius: 8px !important;
    box-shadow: none !important;
    font: 600 13px/1.2 "Segoe UI", sans-serif !important;
    text-align: center;
    cursor: pointer;
    transition: background 0.2s ease, color 0.2s ease, border-color 0.2s ease;
}

.sidebar .logout-form .logout-link:hover {
    background: #FFFFFF !important;
    color: #153C35 !important;
    border-color: #FFFFFF !important;
}

.sidebar .logout-form .logout-link:focus-visible {
    outline: 2px solid #DCEBE4;
    outline-offset: 3px;
}

@media (max-width: 700px) {
    .sidebar .logout-form .logout-link {
        font-size: 0 !important;
        padding: 10px 5px !important;
    }

    .sidebar .logout-form .logout-link::after {
        content: "↪";
        font-size: 17px;
    }
}
</style>

<aside class="sidebar">

    <img
        src="../assets/images/succor-logo.png"
        alt="Succor Logo"
        class="sidebar-logo"
    >

    <p class="sidebar-section-label">MAIN MENU</p>

    <nav class="customer-navigation">

        <a href="dashboard.php"
           class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">
            Dashboard
        </a>

        <a href="dashboard.php#insurance-plans"
           class="<?= $currentPage === 'dashboard.php' && isset($_GET['plans']) ? 'active' : '' ?>">
            Insurance Plans
        </a>

        <a href="applications.php"
           class="<?= $currentPage === 'applications.php' ? 'active' : '' ?>">
            My Applications
        </a>

        <a href="policies.php"
           class="<?= $currentPage === 'policies.php' ? 'active' : '' ?>">
            My Policies
        </a>

        <a href="beneficiaries.php"
            class="<?= $currentPage === 'beneficiaries.php' ? 'active' : '' ?>">
            Beneficiaries
        </a>

        <a href="notifications.php"
            class="<?= $currentPage === 'notifications.php' ? 'active' : '' ?>">
             Notifications
        </a>

        <a href="payments.php"
           class="<?= $currentPage === 'payments.php' ? 'active' : '' ?>">
            Payments
        </a>

        <a href="claims.php"
           class="<?= $currentPage === 'claims.php' ? 'active' : '' ?>">
            Claims
        </a>

        <a href="profile.php"
           class="<?= $currentPage === 'profile.php' ? 'active' : '' ?>">
            My Profile
        </a>

    </nav>

    <form action="../auth/logout.php" method="POST" class="logout-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" class="logout-link">Logout</button>
    </form>

</aside>
