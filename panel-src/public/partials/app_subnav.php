<?php
// Tab PHP / Node.js / Python / Go / Bun di atas Website & daftar aplikasi.
// $subnavActive: 'php' atau kunci NodeService::RUNTIMES.
$subnavTabs = [
    'php' => ['/websites', 'PHP', 'php'],
    'node' => ['/nodejs', 'Node.js', 'nodedotjs'],
    'python' => ['/python', 'Python', 'python'],
    'go' => ['/golang', 'Go', 'go'],
    'bun' => ['/bun', 'Bun', 'bun'],
];
$subnavActive = $subnavActive ?? 'php';
?>
<div class="btn-group mb-3 subnav flex-wrap">
  <?php foreach ($subnavTabs as $key => [$href, $label, $icon]): $on = $key === $subnavActive; ?>
  <a href="<?= e($href) ?>" class="btn btn-sm <?= $on ? 'btn-primary' : 'btn-outline-secondary' ?>"<?= $on ? ' aria-current="page"' : '' ?>><img src="https://cdn.jsdelivr.net/npm/simple-icons@v13/icons/<?= e($icon) ?>.svg" alt="" style="width:1em;height:1em;vertical-align:-0.125em;" class="me-1"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>
