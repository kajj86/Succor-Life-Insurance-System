// ================================
// Mobile Navigation Menu
// ================================

const menuToggle = document.getElementById("menuToggle");
const navbar = document.querySelector(".navbar");

if (menuToggle && navbar) {
    menuToggle.addEventListener("click", () => {
        const isOpen = navbar.classList.toggle("menu-open");

        menuToggle.setAttribute(
            "aria-expanded",
            String(isOpen)
        );

        menuToggle.textContent = isOpen ? "✕" : "☰";
    });
}


// ================================
// Login Page - Browser Back Button Fix
// ================================

// Check if the current page is the login page
if (window.location.pathname.endsWith("/auth/login.php")) {

    window.addEventListener("pageshow", function (event) {

        // Reload the login page if restored from browser cache
        if (event.persisted) {
            window.location.reload();
        }

    });

}