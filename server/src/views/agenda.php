<?php
use Chronik\Chart;
use Chronik\Format;
use Chronik\Insights;

$time = static function (?int $ms) use ($e, $calendar): string {
    if ($ms === null) {
        return '';
    }
    [$hour, $minute] = explode(':', $calendar->formatTime($ms));
    return '<b>' . $e($hour) . '</b><span>:' . $e($minute) . '</span>';
};
?>
<?= Chronik\View::fragment('_band', ['page' => 'agenda', 'verdict' => $verdict, 'detail' => $detail, 'csrf' => $csrf]) ?>
<main class="board"<?= $live !== null ? ' data-refresh="120"' : '' ?>>
  <?= Chart::defs() ?>
  <div class="week">
  <div class="pager">
    <h2><?= $e(Format::range($days[0]['date'], $days[6]['date'])) ?></h2>
    <nav class="pages" aria-label="Autres semaines">
      <a href="/?fin=<?= $e($previous) ?>">7 jours avant</a>
      <?php if ($next !== null): ?><a href="/?fin=<?= $e($next) ?>">7 jours après</a><?php endif; ?>
    </nav>
  </div>
  <table class="timetable">
    <thead>
      <tr>
        <th scope="col">Jour</th>
        <th scope="col">Début</th>
        <th scope="col">Fin</th>
        <th scope="col" class="hours"><span class="visually-hidden">Activité par heure</span><?= Chart::ruler($window) ?></th>
        <th scope="col" class="number">Total</th>
        <th scope="col">Notes</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($live === null ? $days : [...$days, $live] as $day): ?>
      <?php $isToday = $day['date'] === $today; $measured = $firstDate !== null && $day['date'] >= $firstDate; ?>
      <tr<?= $isToday ? ' class="today"' : '' ?>>
        <th scope="row"><?= $e(Format::date($day['date'])) ?><?php if (($place = $calendar->placeOf($day['date'])) !== ''): ?> <small class="place">heure de <?= $e($place) ?></small><?php endif; ?></th>
        <td class="time"><?= $time($day['total']['first_ms']) ?></td>
        <td class="time"><?= $time($day['total']['last_ms']) ?></td>
        <td class="day-strip"><?= Chart::strip($day, $window, $calendar, $isToday ? $nowMs : null) ?></td>
        <td class="number total">
          <?php if ($insights->worked($day) || $day['total']['active_ms'] > 0): ?>
            <?php [$hours, $minutes] = explode('h', Format::duration($day['total']['active_ms'])); ?>
            <span<?= in_array('a', $insights->notes($day), true) ? ' class="over"' : '' ?>><?= $e($hours) ?>h<small><?= $e($minutes) ?></small></span>
          <?php else: ?>
            <span class="muted"><?= $measured ? ($isToday ? 'En attente' : 'Repos') : 'Non mesuré' ?></span>
          <?php endif; ?>
        </td>
        <td class="notes-cell">
          <?php foreach ($insights->notes($day) as $note): ?>
            <abbr class="note" title="<?= $e(Insights::NOTES[$note]) ?>"><?= $e($note) ?></abbr>
          <?php endforeach; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($hasEvents): ?>
    <p class="hint key"><?= Chart::key() ?> <span>Réunion, conférence ou appel <a href="/evenements">saisi à la main</a>. Le temps passé sur un PC pendant l'événement ne compte qu'une fois.</span></p>
  <?php endif; ?>
  </div>
  <section class="consult" aria-labelledby="notes-title">
    <h2 id="notes-title">Notes à consulter</h2>
    <dl>
      <?php foreach (Insights::NOTES as $note => $label): ?>
        <div><dt><span class="note"><?= $e($note) ?></span></dt><dd><?= $e($label) ?></dd></div>
      <?php endforeach; ?>
    </dl>
  </section>
  <section class="devices" aria-labelledby="devices-title">
    <h2 id="devices-title">Postes</h2>
    <?php if ($devices === []): ?>
      <p>Aucun poste enregistré pour l'instant.</p>
    <?php else: ?>
      <table>
        <thead><tr><th scope="col">Poste</th><th scope="col">État</th><th scope="col">Dernier envoi</th><th scope="col">Version</th><th scope="col">Écart d'horloge</th></tr></thead>
        <tbody>
        <?php foreach ($devices as $device): ?>
          <?php $seen = $device['last_seen_ms'] === null ? null : (int) $device['last_seen_ms']; $online = $seen !== null && $nowMs - $seen < 180000; ?>
          <tr>
            <th scope="row"><?= $e($device['name']) ?></th>
            <td><span class="state<?= $online ? ' is-on' : '' ?>"><?= $online ? 'En ligne' : ($seen === null ? 'Jamais connecté' : 'Hors ligne') ?></span></td>
            <td><?= $seen === null ? 'Jamais' : $e(Format::ago($nowMs - $seen)) ?></td>
            <td><?= $e($device['agent_version'] ?? '-') ?></td>
            <td><?= $device['clock_skew_ms'] === null ? '-' : $e(round((int) $device['clock_skew_ms'] / 1000) . ' s') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</main>
<div id="tip" role="status" hidden></div>
