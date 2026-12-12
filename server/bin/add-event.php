<?php

declare(strict_types=1);

// Usage: php add-event.php                                         lists the latest events
//        php add-event.php <meeting|conference|call> <date> <slots> [label]
//        php add-event.php --remove <id>
// Slots are written as on the Événements page: "9h00-12h30, 13h45-15h45" or "16h33+3min",
// wall-clock times of that date in the zone of that day.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

use Chronik\Db;
use Chronik\Events;
use Chronik\Format;

$db = Db::connect();
$calendar = Db::calendar($db);
$events = new Events($db, $calendar);
$args = array_slice($argv, 1);

if (($args[0] ?? null) === '--remove') {
    $id = filter_var($args[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || !$events->remove($id)) {
        fwrite(STDERR, "no event with that id\n");
        exit(1);
    }
} elseif ($args !== []) {
    if (count($args) < 3) {
        fwrite(STDERR, "usage: add-event.php <meeting|conference|call> <YYYY-MM-DD> <slots> [label]\n");
        exit(1);
    }
    try {
        $id = $events->add($args[0], $args[1], $args[2], $args[3] ?? '', (int) (microtime(true) * 1000));
    } catch (InvalidArgumentException $invalid) {
        fwrite(STDERR, $invalid->getMessage() . "\n");
        exit(1);
    }
    echo "Added event {$id}\n";
}

foreach ($events->recent(20) as $event) {
    $slots = array_map(
        static fn (array $slot): string => Format::clock($calendar->clock($slot['start'], $event['date'])) . '-' . Format::clock($calendar->clock($slot['end'], $event['date'])),
        $event['slots'],
    );
    printf("%5d  %s  %-10s  %s  %s\n", $event['id'], $event['date'], $event['kind'], implode(', ', $slots), $event['label']);
}
