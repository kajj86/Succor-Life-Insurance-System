
<?php
require_once __DIR__ . "/config/session.php";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Succor | Life Insurance Management</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="icon" type="image/png" href="assets/images/succor_icon.png">
    <script src="assets/js/script.js" defer></script>
</head>
<body>

    <header class="navbar">
        <a href="index.php" class="brand">
            <img
                src="assets/images/succor-logo.png"
                alt="Succor Life Insurance"
                class="brand-logo"
            >
        </a>

        <nav class="nav-links">
            <a href="#home">Home</a>
            <a href="#about">About</a>
            <a href="#features">Features</a>
        </nav>

        <div class="nav-actions">
            <a href="auth/login.php" class="btn btn-outline">
                Log in
            </a>

            <a href="auth/register.php" class="btn btn-primary">
                Get Started
            </a>
        </div>

        <button class="menu-toggle" id="menuToggle"
                aria-label="Toggle navigation"
                aria-expanded="false">
            ☰
        </button>
    </header>

    <main>
        <section class="hero" id="home">

            <div class="hero-content">
                <span class="eyebrow">
                    YOUR FUTURE, PROTECTED
                </span>

                <h1>
                    Protection for
                    <span>what matters.</span>
                </h1>

                <p>
                    Manage your life insurance in one place.
                    Explore insurance plans, submit applications,
                    and keep track of your policies with Succor.
                </p>

                <div class="hero-actions">
                    <a href="auth/register.php"
                       class="btn btn-primary btn-large">
                        Get Started
                    </a>

                    <a href="#features"
                       class="btn btn-outline btn-large">
                        Explore Features
                    </a>
                </div>

                <div class="hero-note">
                    <span class="note-icon">✓</span>
                    Simple, secure, and convenient management
                </div>
            </div>

            <div class="hero-visual">
                <div class="visual-card">
                    <div class="visual-top">
                        <div>
                            <span class="muted">Succor Protection</span>
                            <h3>Peace of mind starts here.</h3>
                        </div>

                        <div class="shield-icon">✓</div>
                    </div>

                    <div class="visual-divider"></div>

                    <div class="visual-info">
                        <div>
                            <span class="muted">Your future</span>
                            <strong>Protected</strong>
                        </div>

                        <span class="status">
                            Explore plans
                        </span>
                    </div>

                    <div class="visual-decoration">
                        <div class="decoration-circle"></div>
                        <div class="decoration-circle small"></div>
                    </div>
                </div>
            </div>

        </section>

        <section class="features section" id="features">
            <div class="section-heading">
                <span class="eyebrow">WHAT WE OFFER</span>
                <h2>Everything in one place.</h2>
                <p>
                    A convenient platform for managing
                    your life insurance journey.
                </p>
            </div>

            <div class="feature-grid">
                <article class="feature-card">
                    <div class="feature-icon">◇</div>
                    <h3>Insurance Plans</h3>
                    <p>
                        Explore and compare available
                        life insurance plans.
                    </p>
                </article>

                <article class="feature-card">
                    <div class="feature-icon">▤</div>
                    <h3>Applications</h3>
                    <p>
                        Submit applications and track
                        their processing status.
                    </p>
                </article>

                <article class="feature-card">
                    <div class="feature-icon">✓</div>
                    <h3>Policy Management</h3>
                    <p>
                        View your policy details and
                        monitor premium payments.
                    </p>
                </article>
            </div>
        </section>

        <section class="about section" id="about">
            <div>
                <span class="eyebrow">ABOUT SUCCOR</span>
                <h2>Making insurance management simpler.</h2>
            </div>

            <p>
                Succor is an academic life insurance management
                system designed to connect customers, insurance
                agents, and administrators through one platform.
            </p>
        </section>
    </main>

    <footer class="footer">
        <a href="index.php" class="brand">
            <span class="brand-icon">S</span>
            Succor
        </a>

        <p>
            Academic project prototype. Not an actual
            insurance provider.
        </p>

        <span>© <?php echo date("Y"); ?> Succor</span>
    </footer>

</body>
</html>
