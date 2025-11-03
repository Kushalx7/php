      </main>

      <!-- Footer -->
      <footer class="border-top bg-body py-4 mt-auto">
        <div class="container text-center">
          <!-- Logo and Name -->
          <div class="d-flex justify-content-center align-items-center gap-2 mb-2">
            <img src="<?= htmlspecialchars($BASE) ?>/assets/images/logo.jpg"
                 alt="ClinicApp Logo"
                 width="32"
                 height="32"
                 class="rounded-circle p-1 border"
                 style="background: var(--bs-body-bg);">
            <span class="fw-semibold text-muted">ClinicApp</span>
          </div>

          <!-- Social icons -->
          <div class="mb-2">
            <a href="#" class="text-muted me-3" title="Email" aria-label="Email">
              <i class="ri-mail-line fs-5"></i>
            </a>
            <a href="#" class="text-muted me-3" title="Twitter/X" aria-label="Twitter or X">
              <i class="ri-twitter-x-line fs-5"></i>
            </a>
            <a href="#" class="text-muted" title="GitHub" aria-label="GitHub">
              <i class="ri-github-line fs-5"></i>
            </a>
          </div>

          <!-- Copyright -->
          <div class="small text-muted">
            © <?= date('Y') ?> Port Arthur ClinicApp • All rights reserved
          </div>
        </div>
      </footer>

    </div><!-- /wrapper -->

    <!-- Bootstrap JS (bundle includes Popper) -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <!-- App JS (cache-busted) -->
    <script src="<?= htmlspecialchars($BASE) ?>/assets/app.js?v=<?= isset($jsVer) ? (int)$jsVer : time() ?>" defer></script>

    <!-- Scoped auto-dismiss for flash alerts ONLY (won't affect accordions) -->
    <script>
      document.addEventListener("DOMContentLoaded", function () {
        const container = document.getElementById('flash-messages');
        if (container) {
          container.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
            const timeout = parseInt(el.getAttribute('data-timeout') || '3000', 10);
            setTimeout(function () {
              try {
                const inst = bootstrap.Alert.getOrCreateInstance(el);
                inst.close(); // closes just this alert
              } catch (e) {
                el.classList.remove('show');
                el.classList.add('fade');
                setTimeout(() => el.remove(), 300);
              }
            }, timeout);
          });
        }
      });
    </script>
  </body>
</html>
