<?php
use Chronik\Chart;
use Chronik\Format;
use Chronik\Insights;
?>
<?= Chronik\View::fragment('_band', ['page' => 'trends', 'verdict' => $verdict, 'detail' => $detail, 'csrf' => $csrf, 'query' => $period->query()]) ?>
<main class="board">
  <?= Chart::defs() ?>
  <?= Chronik\View::fragment('_period', ['period' => $period, 'last' => $last, 'action' => '/tendances']) ?>
  <?php if ($days === []): ?>
    <p class="empty">Aucune mesure sur cette période.</p>
  <?php else: ?>
    <?php if (count($days) < 7): ?>
      <p class="empty">Seulement <?= $e(Format::plural(count($days), 'jour')) ?> de mesure pour l'instant : les moyennes deviennent parlantes après deux semaines.</p>
    <?php endif; ?>
    <div class="pair">
      <section aria-labelledby="weekday-title">
        <h2 id="weekday-title">Temps moyen par jour de la semaine</h2>
        <p class="hint">Sur tous les jours de la période, repos compris, sans la journée en cours.</p>
        <?= Chart::columns($weekdayBars, 'Temps moyen par jour de la semaine', 9 * 3600000, '9h') ?>
        <div class="scroll">
          <table class="averages">
            <thead><tr><th scope="col">Jour</th><th scope="col" class="number">Moyenne</th><th scope="col" class="number">Jour travaillé</th><th scope="col" class="number">Travaillés</th></tr></thead>
            <tbody>
            <?php foreach ($weekdays as $weekday => $row): ?>
              <tr>
                <th scope="row"><?= $e(Format::LONG_DAYS[$weekday]) ?></th>
                <td class="number"><b><?= $e(Format::duration($row['active_ms'])) ?></b></td>
                <td class="number"><?= $e(Format::duration($row['per_worked_ms'])) ?></td>
                <td class="number"><?= $e($row['worked'] . ' sur ' . $row['days']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <section aria-labelledby="heat-title">
        <h2 id="heat-title">À quelles heures je travaille</h2>
        <p class="hint">Plus la barre est haute, plus le créneau est chargé.</p>
        <?= Chart::heat($heat, $insights, $days) ?>
      </section>
    </div>
    <section aria-labelledby="wall-title">
      <h2 id="wall-title">Toutes les journées</h2>
      <p class="hint">Une colonne par jour, du matin en haut à la nuit en bas.<?= $detailed ? '' : ' Au-delà de quatre mois, chaque heure est résumée en un bloc.' ?></p>
      <?= Chart::wall($days, $window, $insights, $calendar) ?>
    </section>
    <section aria-labelledby="evolution-title">
      <h2 id="evolution-title"><?= $byWeek ? 'Temps par semaine' : 'Temps par jour' ?></h2>
      <?= Chart::columns($evolutionBars, $byWeek ? 'Temps par semaine' : 'Temps par jour', $byWeek ? 45 * 3600000 : 9 * 3600000, $byWeek ? '45h' : '9h', 14) ?>
    </section>
    <div class="pair">
      <section aria-labelledby="records-title">
        <h2 id="records-title">Records de la période</h2>
        <dl class="records">
          <?php foreach ($records as [$label, $value, $when]): ?>
            <div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd><dd class="when"><?= $e($when) ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </section>
      <section aria-labelledby="notes-title">
        <h2 id="notes-title">Notes de la période</h2>
        <dl class="records tally">
          <?php foreach (Insights::NOTES as $note => $label): ?>
            <div><dt><span class="note"><?= $e($note) ?></span> <?= $e($label) ?></dt><dd><?= $e(Format::plural($summary['notes'][$note], 'jour')) ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </section>
    </div>
    <?php if ($kinds !== []): ?>
    <section aria-labelledby="events-title">
      <h2 id="events-title">Réunions, conférences et appels</h2>
      <p class="hint">Saisis à la main. « Loin des PC » est la part qui s'ajoute au temps travaillé : le reste chevauche une activité au clavier et ne compte qu'une fois. Un appel pendant une réunion compte dans les deux lignes, une seule fois dans l'ensemble.</p>
      <div class="scroll">
        <table class="weeks kinds">
          <thead><tr><th scope="col">Type</th><th scope="col" class="number">Nombre</th><th scope="col" class="number">Durée</th><th scope="col" class="number">Loin des PC</th><th scope="col" class="number">Part du temps travaillé</th></tr></thead>
          <tbody>
          <?php foreach ($kinds as $row): ?>
            <tr>
              <th scope="row"><?= $e($row['label']) ?></th>
              <td class="number"><?= $e($row['count']) ?></td>
              <td class="number"><b><?= $e(Format::duration($row['ms'])) ?></b></td>
              <td class="number"><?= $e(Format::duration($row['away_ms'])) ?></td>
              <td class="number"><?= $e(Format::percent($row['ms'], $summary['active_ms'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (count($kinds) > 1): ?>
            <tr class="sum">
              <th scope="row">Ensemble</th>
              <td class="number"><?= $e(array_sum(array_column($kinds, 'count'))) ?></td>
              <td class="number"><b><?= $e(Format::duration($summary['events_ms'])) ?></b></td>
              <td class="number"><?= $e(Format::duration($summary['away_ms'])) ?></td>
              <td class="number"><?= $e(Format::percent($summary['events_ms'], $summary['active_ms'])) ?></td>
            </tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
    <?php endif; ?>
    <section aria-labelledby="weeks-title">
      <h2 id="weeks-title">Semaines</h2>
      <div class="scroll">
        <table class="weeks">
          <thead><tr><th scope="col">Semaine</th><th scope="col">Dates</th><th scope="col" class="number">Total</th><th scope="col" class="number">Jours travaillés</th><th scope="col" class="number">Par jour travaillé</th><th scope="col" class="number">Amplitude moyenne</th><th scope="col" class="number">Hors horaires</th></tr></thead>
          <tbody>
          <?php foreach (array_reverse($weeks) as $week): ?>
            <tr>
              <th scope="row"><?= $e($week['label']) ?></th>
              <td><?= $e(Format::range($week['from'], $week['to'])) ?></td>
              <td class="number"><?= $e(Format::duration($week['active_ms'])) ?></td>
              <td class="number"><?= $e($week['worked']) ?></td>
              <td class="number"><?= $e(Format::duration($week['per_worked_ms'])) ?></td>
              <td class="number"><?= $e(Format::duration($week['amplitude_avg_ms'])) ?></td>
              <td class="number"><?= $e(Format::duration($week['off_ms'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>
</main>
<div id="tip" role="status" hidden></div>
