    </main>

    <?php
    // The name and contact details are the super admin's settings, so
    // renaming the institute changes this line with everything else.
    $footerContact = array_filter([
        trim((string)get_setting('contact_phone')),
        trim((string)get_setting('contact_email')),
    ]);
    ?>
    <footer class="app-footer">
      <span>&copy; <?= date('Y') ?> <?= e(brand_name()) ?></span>
      <?php if ($footerContact): ?>
        <span><?= e(implode(' · ', $footerContact)) ?></span>
      <?php endif; ?>
    </footer>
  </div> <!-- .main-col -->
</div> <!-- .shell -->


</body>
</html>
