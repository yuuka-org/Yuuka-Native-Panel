<?php
/**
 * Stylesheet block shared by every page shell (header.php,
 * embed_header.php, login.php). app.css is always loaded and on its own
 * IS the classic theme, kept untouched; the Graphite layer and its fonts
 * only load on top of it when Settings > Page has Graphite selected (the
 * default) - see ui_style() in app/helpers/response.php.
 */
?>
<link href="<?= e(asset_url('/assets/vendor/bootstrap/css/bootstrap.min.css')) ?>" rel="stylesheet">
<link href="<?= e(asset_url('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>" rel="stylesheet">
<?php if (ui_style() === 'graphite'): ?>
<link href="<?= e(asset_url('/assets/vendor/fonts/fonts.css')) ?>" rel="stylesheet">
<?php endif; ?>
<link href="<?= e(asset_url('/assets/css/app.css')) ?>" rel="stylesheet">
<?php if (ui_style() === 'graphite'): ?>
<link href="<?= e(asset_url('/assets/css/graphite.css')) ?>" rel="stylesheet">
<?php endif; ?>
