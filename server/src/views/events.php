<?php
use Chronik\Events;
use Chronik\Format;

$slots = static function (array $event) use ($calendar): string {
    $parts = [];
    foreach ($event['slots'] as $slot) {
        $parts[] = Format::clock($calendar->clock($slot['start'], $event['date'])) . '-' . Format::clock($calendar->clock($slot['end'], $event['date']));
    }
    return implode(', ', $parts);
};
?>
<?= Chronik\View::fragment('_band', ['page' => 'events', 'verdict' => $verdict, 'detail' => $detail, 'csrf' => $csrf]) ?>
<main class="board">
<?php $editing = ($form['id'] ?? null) !== null; ?>
  <section class="entry" id="saisie" aria-labelledby="entry-title">
    <h2 id="entry-title"><?= $editing ? 'Modifier l\'événement' : 'Ajouter un événement' ?></h2>
    <p class="hint">Le temps passé loin des PC, en réunion, en conférence ou au téléphone. S'il chevauche une activité au clavier, il ne compte qu'une fois.</p>
    <?php if ($error !== null): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($flash !== null): ?><p class="flash" role="status"><?= $e($flash) ?></p><?php endif; ?>
    <form class="event-form" method="post" action="/evenements">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= $e($form['id']) ?>"><?php endif; ?>
      <fieldset class="presets kinds-choice">
        <legend class="visually-hidden">Type</legend>
        <?php foreach (Events::KINDS as $kind => [$label]): ?>
          <label><input type="radio" name="kind" value="<?= $e($kind) ?>"<?= $form['kind'] === $kind ? ' checked' : '' ?> required> <?= $e($label) ?></label>
        <?php endforeach; ?>
      </fieldset>
      <label class="field">Date <input type="date" name="date" value="<?= $e($form['date']) ?>" max="<?= $e($today) ?>" required></label>
      <label class="field wide">Horaires <input name="slots" value="<?= $e($form['slots']) ?>" placeholder="9h00-12h30, 13h45-15h45" autocomplete="off" required aria-describedby="slots-hint"></label>
      <label class="field wide">Motif ou interlocuteur <input name="label" value="<?= $e($form['label']) ?>" maxlength="<?= Events::MAX_LABEL ?>" autocomplete="off" placeholder="Review Day"></label>
      <div class="actions">
        <button><?= $editing ? 'Enregistrer' : 'Ajouter' ?></button>
        <?php if ($editing): ?><a href="/evenements">Annuler</a><?php endif; ?>
      </div>
      <p class="hint" id="slots-hint">Plusieurs plages se séparent par une virgule. Pour un appel, l'heure et la durée suffisent : <b>16h33+3min</b>. Les heures se lisent dans le fuseau du jour ; avant 4h, l'événement compte pour la veille, comme sur l'agenda. Un événement se saisit une fois terminé.</p>
    </form>
  </section>
  <section aria-labelledby="list-title">
    <h2 id="list-title">Derniers événements</h2>
    <?php if ($events === []): ?>
      <p class="hint">Aucun événement saisi pour l'instant.</p>
    <?php else: ?>
      <div class="scroll">
        <table class="weeks event-list">
          <thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col">Motif</th><th scope="col">Horaires</th><th scope="col" class="number">Durée</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($events as $event): ?>
            <tr<?= $editing && $form['id'] === $event['id'] ? ' class="editing" aria-current="true"' : '' ?>>
              <th scope="row"><?= $e(Format::date($event['date'])) ?><?php if (($place = $calendar->placeOf($event['date'])) !== ''): ?> <small class="place">heure de <?= $e($place) ?></small><?php endif; ?></th>
              <td><?= $e(Events::KINDS[$event['kind']][0] ?? $event['kind']) ?></td>
              <td class="label"><?= $e($event['label']) ?></td>
              <td><?= $e($slots($event)) ?></td>
              <td class="number"><?= $e(Format::duration(array_sum(array_map(static fn (array $slot): int => $slot['end'] - $slot['start'], $event['slots'])))) ?></td>
              <td class="number row-actions">
                <a href="/evenements?modifier=<?= $e($event['id']) ?>#saisie">Modifier</a>
                <form method="post" action="/evenements/supprimer" data-confirm="Supprimer cet événement ?">
                  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                  <input type="hidden" name="id" value="<?= $e($event['id']) ?>">
                  <button class="quiet">Supprimer</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
