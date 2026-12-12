<?php
use Chronik\Format;

$top = $rows === [] ? 1 : max(1, $rows[0]['ms']);
?>
<?= Chronik\View::fragment('_band', ['page' => 'apps', 'verdict' => $verdict, 'csrf' => $csrf, 'query' => $period->query()]) ?>
<main class="board">
  <?= Chronik\View::fragment('_period', ['period' => $period, 'last' => $last, 'action' => '/applications']) ?>
  <?php if ($rows === []): ?>
    <p class="empty">Aucune application sur cette période.</p>
  <?php else: ?>
    <p class="hint">Un même instant sur deux postes compte ici pour les deux.</p>
    <table class="apps">
      <thead><tr><th scope="col">Application</th><th scope="col" class="share">Temps</th><th scope="col" class="number">Durée</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $row): ?>
        <tr>
          <th scope="row">
            <?= $e(preg_replace('/\.exe$/', '', $row['app'])) ?>
            <?php if ($row['profile'] !== ''): ?><small><?= $e($row['profile']) ?>, <?= $e($row['device']) ?></small><?php endif; ?>
          </th>
          <td class="share"><svg width="100%" height="14" aria-hidden="true"><rect width="<?= $e(round(max(0.4, $row['ms'] / $top * 100), 2)) ?>%" height="14" class="cell"/></svg></td>
          <td class="number"><?= $e(Format::duration($row['ms'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</main>
