<?php
$tabs = ['agenda' => ['/', 'Agenda'], 'trends' => ['/tendances', 'Tendances'], 'apps' => ['/applications', 'Applications'], 'events' => ['/evenements', 'Événements']];
?>
<header class="band">
  <div class="band-top">
    <a class="wordmark" href="/">Chronik</a>
    <form method="post" action="/logout">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <button class="quiet">Se déconnecter</button>
    </form>
  </div>
  <h1 class="verdict"><?= $verdict ?></h1>
  <?php if (($detail ?? '') !== ''): ?><p class="detail"><?= $detail ?></p><?php endif; ?>
  <nav class="tabs" aria-label="Pages">
    <?php foreach ($tabs as $key => [$href, $label]): ?>
      <a href="<?= $e($href . (in_array($key, ['trends', 'apps'], true) && ($query ?? '') !== '' ? '?' . $query : '')) ?>"<?= $key === $page ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
    <?php endforeach; ?>
  </nav>
</header>
