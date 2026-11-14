    </main>

    <?php
    // The name and contact details are the super admin's settings, so
    // renaming the institute changes this line with everything else.
    $footerContact = array_filter([
        trim((string)get_setting('contact_phone')),
        trim((string)get_setting('contact_email')),
    ]);
    // Local or live at a glance, so a change meant for this machine is
    // not made on the real site by mistake.
    $footerLive = APP_ENV === 'production';
    ?>
    <footer class="app-footer">
      <span class="footer-brand">&copy; <?= date('Y') ?> <?= e(brand_name()) ?></span>
      <nav class="footer-links" aria-label="Footer">
        <a href="<?= e(url('')) ?>" target="_blank" rel="noopener">Student site</a>
        <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy</a>
        <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms</a>
      </nav>
      <span class="footer-end">
        <?php if ($footerContact): ?>
          <span class="footer-contact"><?= e(implode(' · ', $footerContact)) ?></span>
        <?php endif; ?>
        <span class="env-chip <?= $footerLive ? 'is-live' : '' ?>" title="<?= $footerLive ? 'This is the real site students use.' : 'This is the copy on this computer.' ?>">
          <span class="env-dot" aria-hidden="true"></span><?= $footerLive ? 'Live site' : 'Local copy' ?> · v<?= e(APP_VERSION) ?>
        </span>
      </span>
    </footer>
  </div> <!-- .main-col -->
</div> <!-- .shell -->


</body>
</html>
