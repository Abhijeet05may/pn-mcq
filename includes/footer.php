    </main>
  </div> <!-- .main-col -->
</div> <!-- .shell -->

<!-- Drawer overlay for mobile -->
<div class="drawer-overlay" onclick="document.body.classList.remove('drawer-open')"></div>

<script>
function toggleSidebar() {
    const body = document.body;
    body.classList.toggle('sidebar-collapsed');
    const isCollapsed = body.classList.contains('sidebar-collapsed');
    const base = typeof window.BASE_URL === 'string' ? window.BASE_URL || '/' : '/';
    document.cookie = "sidebar_collapsed=" + (isCollapsed ? "1" : "0") + "; path=" + base + "; max-age=31536000; SameSite=Lax";
}
</script>
</body>
</html>
