// assets/app.js
// ========================================
// ✅ Basic Bootstrap Form Validation
// ========================================
(function () {
  'use strict';
  const forms = document.querySelectorAll('.needs-validation');
  Array.from(forms).forEach(form => {
    form.addEventListener('submit', event => {
      if (!form.checkValidity()) {
        event.preventDefault();
        event.stopPropagation();
      }
      form.classList.add('was-validated');
    }, false);
  });
})();

// ========================================
// 🌙 Theme Toggle (Dark / Light Mode)
// ========================================
(function () {
  const html = document.documentElement;

  // Load saved theme or fallback to light
  const savedTheme = localStorage.getItem("theme");
  if (savedTheme === "light" || savedTheme === "dark") {
    html.setAttribute("data-bs-theme", savedTheme);
  } else {
    html.setAttribute("data-bs-theme", "light");
  }

  // Theme toggle button logic
  const toggleBtn = document.getElementById("toggleThemeBtn");
  if (toggleBtn) {
    toggleBtn.addEventListener("click", () => {
      const current = html.getAttribute("data-bs-theme") || "light";
      const next = current === "light" ? "dark" : "light";
      html.setAttribute("data-bs-theme", next);
      try {
        localStorage.setItem("theme", next);
      } catch (e) {}
    });
  }
})();

// ========================================
// 🔔 Flash Alerts: auto-dismiss (SAFE)
// - Only affects alerts with class .auto-dismiss
// - Uses Bootstrap's Alert API so it won't touch accordions
// ========================================
(function () {
  document.addEventListener("DOMContentLoaded", function () {
    const alerts = document.querySelectorAll(".alert.auto-dismiss");
    alerts.forEach(el => {
      // default 3s; allow override via data-timeout (ms)
      const timeout = parseInt(el.getAttribute("data-timeout") || "3000", 10);
      setTimeout(() => {
        try {
          // Will only close the alert element itself
          const inst = bootstrap.Alert.getOrCreateInstance(el);
          inst.close();
        } catch (e) {
          // Fallback if Bootstrap JS isn't present for some reason
          el.classList.remove("show");
          el.classList.add("fade");
          setTimeout(() => el.remove(), 300);
        }
      }, timeout);
    });
  });
})();

// ========================================
// 🛡️ Accordion Guard (opt-in): prevent auto-collapses
// - Blocks programmatic hides unless the user just clicked a header
// - Opt-in by giving the container an ID (e.g., #faq) or data attribute
// ========================================
(function () {
  function guardAccordion(rootEl) {
    if (!rootEl) return;

    let userToggle = false;

    // When user clicks any accordion header inside root, allow the next hide
    rootEl.querySelectorAll('.accordion-button').forEach(btn => {
      btn.addEventListener('click', () => {
        userToggle = true;
        // small window during which a hide is allowed
        setTimeout(() => { userToggle = false; }, 700);
      });
    });

    // Block non-user hides on all panels within root
    rootEl.querySelectorAll('.accordion-collapse').forEach(panel => {
      panel.addEventListener('hide.bs.collapse', function (e) {
        if (!userToggle) {
          e.preventDefault(); // cancel auto-hide triggered by other scripts/timers
        }
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    // Default: protect the FAQ on help-docs.php if present
    const faq = document.getElementById('faq');
    if (faq) guardAccordion(faq);

    // Optional: protect any container marked with data-protect-collapse
    document.querySelectorAll('[data-protect-collapse="true"]').forEach(guardAccordion);
  });
})();
