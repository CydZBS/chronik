<?php
use Chronik\Period;
?>
<form class="period" method="get" action="<?= $e($action) ?>">
  <div class="presets" role="group" aria-label="Période">
    <?php foreach (Period::PRESETS as $days => $label): ?>
      <a href="<?= $e($action . '?p=' . $days) ?>"<?= $period->preset === $days ? ' aria-current="true"' : '' ?>><?= $e($label) ?></a>
    <?php endforeach; ?>
  </div>
  <label>Du <input type="date" name="du" value="<?= $e($period->from) ?>" max="<?= $e($last) ?>" required></label>
  <label>Au <input type="date" name="au" value="<?= $e($period->to) ?>" max="<?= $e($last) ?>" required></label>
  <button>Afficher</button>
</form>
