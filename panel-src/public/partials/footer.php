    </main>
    <footer class="app-footer">
      <span><?= e(t('footer.brand')) ?></span>
      <span class="text-muted">&middot; PHP <?= e(PHP_VERSION) ?> &middot; <?= e(date('Y')) ?></span>
    </footer>
  </div>
</div>

<script src="<?= e(asset_url('/assets/vendor/bootstrap/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset_url('/assets/js/app.js')) ?>"></script>
<?php if (!empty($extraBodyHtml)): ?>
<?= $extraBodyHtml ?>
<?php endif; ?>
</body>
</html>
