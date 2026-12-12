<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/harness.php';

use Chronik\Auth;
use Chronik\Calendar;
use Chronik\Chart;
use Chronik\Events;
use Chronik\Format;
use Chronik\Insights;
use Chronik\Period;
use Chronik\Report;
use Chronik\SessionEngine;

const MIN = 60000;

function span(string $device, int $start, int $end, int $n = 3, string $reason = 'idle'): array
{
    return ['device' => $device, 'start' => $start * MIN, 'end' => $end * MIN, 'n' => $n, 'end_reason' => $reason];
}

$engine = new SessionEngine();

// A pause under the threshold counts, a longer one does not.
$summary = $engine->summarize($engine->union($engine->perDevice([span('a', 0, 10), span('a', 14, 20), span('a', 30, 40)], 5 * MIN)));
same(30 * MIN, $summary['active_ms'], 'gap under threshold is filled');
same(40 * MIN, $summary['amplitude_ms'], 'amplitude');
same(10 * MIN, $summary['pause_ms'], 'pause');

// The same spans with another threshold: the history changes without any stored state.
$summary = $engine->summarize($engine->union($engine->perDevice([span('a', 0, 10), span('a', 14, 20), span('a', 30, 40)], 15 * MIN)));
same(40 * MIN, $summary['active_ms'], 'threshold is retroactive');

// Seconds between two spans are not a pause: the timeline stays in one piece.
$timeline = $engine->union($engine->perDevice([span('a', 0, 10), ['start' => 10 * MIN + 20000] + span('a', 0, 20), span('a', 22, 30)], 5 * MIN));
same([[0, 20 * MIN, true], [20 * MIN, 22 * MIN, false], [22 * MIN, 30 * MIN, true]], array_map(static fn (array $i): array => [$i['start'], $i['end'], $i['input']], $timeline), 'brief gaps merge, longer pauses show');

// Time after the last input never counts.
$summary = $engine->summarize($engine->union($engine->perDevice([span('a', 0, 10)], 5 * MIN)));
same(10 * MIN, $summary['active_ms'], 'no time after the last input');

// A lock or a sleep closes the session even under the threshold.
foreach (['lock', 'sleep'] as $reason) {
    $summary = $engine->summarize($engine->union($engine->perDevice([span('a', 0, 10, reason: $reason), span('a', 12, 20)], 5 * MIN)));
    same(18 * MIN, $summary['active_ms'], "no gap fill after {$reason}");
}

// A lone bump of the desk is dropped, sparse reading is not.
same([], $engine->union($engine->perDevice([span('a', 0, 0, n: 1)], 5 * MIN)), 'isolated single input is dropped');
$sparse = [span('a', 0, 0, n: 1), span('a', 3, 3, n: 1), span('a', 6, 6, n: 1)];
same(6 * MIN, $engine->summarize($engine->union($engine->perDevice($sparse, 5 * MIN)))['active_ms'], 'sparse input stays active');

// Two PCs at once count once, in one piece.
$timeline = $engine->union($engine->perDevice([span('a', 0, 30), span('b', 10, 40)], 5 * MIN));
same(40 * MIN, $engine->summarize($timeline)['active_ms'], 'overlap counts once');
same(1, count($timeline), 'overlap leaves one interval');

// Real input on one PC beats a gap fill on the other.
$timeline = $engine->union($engine->perDevice([span('a', 0, 5), span('a', 9, 15), span('b', 6, 8)], 5 * MIN));
same([[0, 5, true], [5, 6, false], [6, 8, true], [8, 9, false], [9, 15, true]], array_map(static fn (array $i): array => [$i['start'] / MIN, $i['end'] / MIN, $i['input']], $timeline), 'input beats gap of another device');

// Clipping a session on a day boundary keeps both parts.
$intervals = $engine->union($engine->perDevice([span('a', 0, 100)], 5 * MIN));
same(40 * MIN, $engine->summarize($engine->split($intervals, [[60 * MIN, 200 * MIN]])[0])['active_ms'], 'clip');

// Overlapping spans on one PC never count twice, and the gap starts from the latest end.
$spans = [span('a', 0, 20), span('a', 2, 3), span('a', 8, 9), span('a', 22, 30)];
$device = $engine->perDevice($spans, 5 * MIN)['a'];
same(30 * MIN, $engine->summarize($device)['active_ms'], 'contained spans are not double counted');
$device = $engine->perDevice([span('a', 0, 5), span('a', 3, 8)], 5 * MIN)['a'];
same(8 * MIN, $engine->summarize($device)['active_ms'], 'partial overlap is cut');

// The threshold falls back to its default on an unusable setting.
same(300000, Report::thresholdMs(null), 'missing threshold');
same(300000, Report::thresholdMs('0'), 'zero threshold');
same(300000, Report::thresholdMs('abc'), 'text threshold');
same(300000, Report::thresholdMs('-3'), 'negative threshold');
same(600000, Report::thresholdMs('10'), 'valid threshold');

$calendar = new Calendar('Europe/Paris', 4);

// A session crossing the 04:00 cut is shared between both days, with the gap on each side.
[$start, $end] = $calendar->dayBounds('2026-10-29');
$cross = [
    ['device' => 'a', 'start' => $end - 6 * MIN, 'end' => $end - 2 * MIN, 'n' => 3, 'end_reason' => 'idle'],
    ['device' => 'a', 'start' => $end + 2 * MIN, 'end' => $end + 6 * MIN, 'n' => 3, 'end_reason' => 'idle'],
];
$union = $engine->union($engine->perDevice($cross, 5 * MIN));
same(6 * MIN, $engine->summarize($engine->split($union, [[$start, $end]])[0])['active_ms'], 'evening side of the cut');
same(6 * MIN, $engine->summarize($engine->split($union, [[$end, $end + 86400000]])[0])['active_ms'], 'morning side of the cut');

// An empty span from the agent carries a lock that came after an idle cut.
$summary = $engine->summarize($engine->union($engine->perDevice([
    span('a', 0, 10), span('a', 12, 12, 0, 'lock'), span('a', 14, 20),
], 5 * MIN)));
same(18 * MIN, $summary['active_ms'], 'time up to the lock counts, the locked pause does not');

// The same marker far after the last input ends nothing but itself.
$summary = $engine->summarize($engine->union($engine->perDevice([
    span('a', 0, 10), span('a', 30, 30, 0, 'lock'),
], 5 * MIN)));
same(10 * MIN, $summary['active_ms'], 'a lone marker adds no time');

// Activity through the night of a clock change keeps its real length.
[$start, $end] = $calendar->dayBounds('2026-10-24');
$night = strtotime('2026-10-25 01:30:00 UTC') * 1000 - 2 * 3600000;
$long = [['device' => 'a', 'start' => $night, 'end' => $night + 3 * 3600000, 'n' => 9, 'end_reason' => 'idle']];
$summary = $engine->summarize($engine->split($engine->union($engine->perDevice($long, 5 * MIN)), [[$start, $end]])[0]);
same(3 * 3600000, $summary['active_ms'], 'three real hours across the winter change');

// Dates are checked, not corrected.
foreach (['2026-02-30', 'hier', '2026-10-30 01:00'] as $bad) {
    try {
        $calendar->dayBounds($bad);
        same('exception', 'none', "invalid date {$bad}");
    } catch (InvalidArgumentException) {
        same(true, true, "invalid date {$bad}");
    }
}

// 01:00 local belongs to the previous logical day.
same('2026-10-29', $calendar->dateOf(strtotime('2026-10-30 01:00:00 Europe/Paris') * 1000), 'after midnight stays on the evening');
same('2026-10-30', $calendar->dateOf(strtotime('2026-10-30 04:00:00 Europe/Paris') * 1000), 'cut hour opens the day');

// Clock changes: the logical days holding them last 25 and 23 hours.
[$start, $end] = $calendar->dayBounds('2026-10-24');
same(25 * 3600000, $end - $start, '25-hour day, 2026-10-25 change');
[$start, $end] = $calendar->dayBounds('2027-03-27');
same(23 * 3600000, $end - $start, '23-hour day, 2027-03-28 change');
[$start, $end] = $calendar->dayBounds('2026-10-29');
same(24 * 3600000, $end - $start, 'ordinary day');
same('2026-10-29T03:00:00+00:00', gmdate('c', intdiv($start, 1000)), 'winter cut in UTC');

// A stay in Bangkok: each day reads in its own zone, and the days that change zone stretch.
$trip = new Calendar('Europe/Paris', 4, ['2027-01-16' => 'Europe/Paris', '2027-01-10' => 'Asia/Bangkok']);
[$start, $end] = $trip->dayBounds('2027-01-09');
same(['2027-01-09T03:00:00+00:00', 18 * 3600000], [gmdate('c', intdiv($start, 1000)), $end - $start], 'leaving day ends at 04:00 Bangkok');
[$start, $end] = $trip->dayBounds('2027-01-11');
same(['2027-01-10T21:00:00+00:00', 24 * 3600000], [gmdate('c', intdiv($start, 1000)), $end - $start], 'a Bangkok day');
[$start, $end] = $trip->dayBounds('2027-01-15');
same(30 * 3600000, $end - $start, 'coming back adds six hours');
same('2027-01-11', $trip->dateOf(strtotime('2027-01-11 10:00:00 Asia/Bangkok') * 1000), 'morning in Bangkok');
same('2027-01-10', $trip->dateOf(strtotime('2027-01-11 02:00:00 Asia/Bangkok') * 1000), 'Bangkok night stays on the evening');
same('2027-01-09', $trip->dateOf(strtotime('2027-01-09 21:00:00 Europe/Paris') * 1000), 'evening before leaving');
same('2027-01-16', $trip->dateOf(strtotime('2027-01-16 04:00:00 Europe/Paris') * 1000), 'back in Paris');
same('2027-01-15', $trip->dateOf(strtotime('2027-01-16 03:59:00 Europe/Paris') * 1000), 'last Bangkok night');
same(600, $trip->clock(strtotime('2027-01-11 10:00:00 Asia/Bangkok') * 1000, '2027-01-11'), 'clock in Bangkok');
same('10:00', $trip->formatTime(strtotime('2027-01-11 10:00:00 Asia/Bangkok') * 1000), 'time in Bangkok');
same(['', 'Bangkok', ''], [$trip->placeOf('2027-01-09'), $trip->placeOf('2027-01-15'), $trip->placeOf('2027-01-16')], 'place shown away from home');
$misplaced = 0;
for ($ms = strtotime('2027-01-07 00:00 UTC') * 1000; $ms < strtotime('2027-01-19 00:00 UTC') * 1000; $ms += 15 * MIN) {
    [$start, $end] = $trip->dayBounds($trip->dateOf($ms));
    $misplaced += $ms >= $start && $ms < $end ? 0 : 1;
}
same(0, $misplaced, 'every instant lands in the day that holds it');
$back = static fn (string $from, string $to): array => array_filter($trip->hours([['start' => strtotime($from) * 1000, 'end' => strtotime($to) * 1000]], '2027-01-15'));
same([5 => 3600000], $back('2027-01-15 05:00 Asia/Bangkok', '2027-01-15 06:00 Asia/Bangkok'), 'morning of the day back');
same([3 => 3600000], $back('2027-01-16 05:00 Asia/Bangkok', '2027-01-16 06:00 Asia/Bangkok'), 'past the next cut, the hour goes to the night, not the morning');

// Wall clock inside a logical day: after midnight keeps counting, and a clock change shifts nothing.
same(900, $calendar->clock(strtotime('2026-10-29 15:00:00 Europe/Paris') * 1000, '2026-10-29'), 'afternoon clock');
same(1500, $calendar->clock(strtotime('2026-10-30 01:00:00 Europe/Paris') * 1000, '2026-10-29'), 'after midnight clock');
same(900, $calendar->clock(strtotime('2026-10-25 15:00:00 Europe/Paris') * 1000, '2026-10-25'), 'clock on a change day');
same(1500, $calendar->clock(strtotime('2026-03-29 01:00:00 Europe/Paris') * 1000, '2026-03-28'), 'clock before the summer change');
same(['2026-10-31', '2026-11-01'], $calendar->range('2026-10-31', '2026-11-01'), 'date range crosses a month');
same(6, $calendar->weekday('2026-10-31'), 'saturday');

// Hours around clock changes: the wall clock decides where time lands, and nothing is lost.
$slots = static function (string $from, string $to, string $date) use ($calendar): array {
    return array_filter($calendar->hours([['start' => strtotime($from) * 1000, 'end' => strtotime($to) * 1000]], $date));
};
same([10 => 30 * MIN, 11 => 30 * MIN], $slots('2026-10-29 10:30:00 Europe/Paris', '2026-10-29 11:30:00 Europe/Paris', '2026-10-29'), 'an hour across two slots');
same([0 => 30 * MIN, 23 => 30 * MIN], $slots('2026-10-29 23:30:00 Europe/Paris', '2026-10-30 00:30:00 Europe/Paris', '2026-10-29'), 'after midnight wraps');
same([1 => 30 * MIN, 3 => 30 * MIN], $slots('2026-03-29 00:30:00 UTC', '2026-03-29 01:30:00 UTC', '2026-03-28'), 'the summer change skips 02:00');
same([2 => 90 * MIN, 3 => 30 * MIN], $slots('2026-10-25 00:30:00 UTC', '2026-10-25 02:30:00 UTC', '2026-10-24'), 'the winter change repeats 02:00');

// Cutting along days: an interval crossing the cut lands on both sides, and empty days stay.
$days = $engine->split([['start' => 90, 'end' => 110, 'input' => true]], [[0, 100], [100, 200], [200, 300]]);
same([90, 100], [$days[0][0]['start'], $days[0][0]['end']], 'first side of the cut');
same([100, 110], [$days[1][0]['start'], $days[1][0]['end']], 'second side of the cut');
same([], $days[2], 'empty day stays');

// Insights: a day as Report shapes it.
function dayOf(string $date, int $weekday, array $hours, ?int $active = null): array
{
    $all = array_replace(array_fill(0, 24, 0), $hours);
    $sum = $active ?? array_sum($all);
    return [
        'date' => $date, 'weekday' => $weekday, 'hours' => $all, 'apps' => [], 'timeline' => [],
        'total' => ['active_ms' => $sum, 'amplitude_ms' => $sum, 'first_ms' => null, 'last_ms' => null],
    ];
}
$hour = 3600000;
$insights = new Insights();
same(true, $insights->isOffHours(3, 20), '20:00 is off hours');
same(false, $insights->isOffHours(3, 19), '19:00 is working hours');
same(true, $insights->isOffHours(3, 6), '06:00 is off hours');
same(false, $insights->isOffHours(3, 7), '07:00 is working hours');
same(true, $insights->isOffHours(6, 10), 'saturday is off hours all day');
same([], (new Insights(cutHour: 2))->notes(dayOf('2026-10-28', 3, [10 => $hour, 3 => 10 * MIN])), 'night ends at the day cut');

same(['b'], $insights->notes(dayOf('2026-10-28', 3, [10 => $hour, 21 => 10 * MIN])), 'evening note');
same(['a', 'b'], $insights->notes(dayOf('2026-10-28', 3, [10 => 9 * $hour, 21 => $hour])), 'long day note');
same(['c'], $insights->notes(dayOf('2026-10-28', 3, [10 => $hour, 1 => 10 * MIN])), 'night note');
same(['d'], $insights->notes(dayOf('2026-10-31', 6, [10 => $hour])), 'weekend note');
same([], $insights->notes(dayOf('2026-10-31', 6, [10 => MIN])), 'a glance is not a worked weekend');
same([], $insights->notes(dayOf('2026-10-28', 3, [10 => $hour, 21 => MIN])), 'a glance is not an evening');
same(40 * MIN, $insights->offMs(dayOf('2026-10-28', 3, [10 => $hour, 21 => 30 * MIN, 6 => 10 * MIN])), 'off hours add up');

// The weekday average counts rest days, and tells worked days apart.
$week = [
    dayOf('2026-10-19', 1, [10 => 8 * $hour]), dayOf('2026-10-26', 1, []),
    dayOf('2026-10-20', 2, [10 => 6 * $hour]),
];
$rows = $insights->weekdays($week);
same(4 * $hour, $rows[1]['active_ms'], 'average over every monday');
same(8 * $hour, $rows[1]['per_worked_ms'], 'average over worked mondays');
same([2, 1], [$rows[1]['days'], $rows[1]['worked']], 'mondays counted');
same(0, $rows[7]['active_ms'], 'weekday without any day');
same(4 * $hour, $insights->heat($week)[1][10], 'heat is averaged over the same days');

$summary = $insights->summary([dayOf('2026-10-19', 1, [10 => 8 * $hour]), dayOf('2026-10-20', 2, [10 => 4 * $hour]), dayOf('2026-10-21', 3, [])]);
same(6 * $hour, $summary['per_worked_ms'], 'average per worked day');
same([3, 2], [$summary['days'], $summary['worked']], 'worked days counted');

same(['longest' => 2, 'current' => 1], $insights->streaks([
    dayOf('2026-10-19', 1, [10 => $hour]), dayOf('2026-10-20', 2, [10 => $hour]), dayOf('2026-10-21', 3, []), dayOf('2026-10-22', 4, [10 => $hour]),
]), 'worked days in a row');
same(0, $insights->streaks([dayOf('2026-10-19', 1, [10 => $hour]), dayOf('2026-10-20', 2, [])])['current'], 'a day off ends it');

$weeks = $insights->weeks([dayOf('2026-10-25', 7, [10 => $hour]), dayOf('2026-10-26', 1, [10 => 2 * $hour])]);
same(['S43', 'S44'], array_column($weeks, 'label'), 'ISO weeks split on monday');

// Applications: profiles stay apart, devices add up for a plain application.
$day = dayOf('2026-10-28', 3, []);
$day['apps'] = ["portable\0code.exe\0" => 10, "fixe\0code.exe\0" => 5, "portable\0chrome.exe\0Profile 1" => 20, "fixe\0chrome.exe\0Profile 1" => 1];
$apps = $insights->apps([$day]);
same(['chrome.exe', 'code.exe', 'chrome.exe'], array_column($apps, 'app'), 'sorted by time');
same([20, 15, 1], array_column($apps, 'ms'), 'time per application');
same(['portable', '', 'fixe'], array_column($apps, 'device'), 'only profiles keep their device');

// Past four months the wall draws hours: a day without a timeline still shows its work.
$wall = Chart::wall([dayOf('2026-10-28', 3, [10 => 30 * MIN, 1 => $hour])], [360, 1560], $insights, $calendar);
same(2, substr_count($wall, 'class="cell"'), 'one block per worked hour');
same(true, str_contains($wall, 'y="20.000%"'), '10:00 is at its place in the window');
same(true, str_contains($wall, 'y="95.000%"'), 'after midnight lands at the bottom');

// Period: presets, dates, and anything else falls back to the default. The last day is yesterday.
$today = '2026-11-01';
same(['2026-10-03', $today, 30], [Period::parse([], $today, $calendar)->from, Period::parse([], $today, $calendar)->to, Period::parse([], $today, $calendar)->preset], 'default period');
same('2026-10-26', Period::parse(['p' => '7'], $today, $calendar)->from, '7 days end on the last day');
same('2026-10-03', Period::parse(['p' => '1000'], $today, $calendar)->from, 'unknown preset');
same('2026-10-03', Period::parse(['p' => ['x']], $today, $calendar)->from, 'array preset');
same(['2026-09-01', '2026-09-30'], (fn ($p) => [$p->from, $p->to])(Period::parse(['du' => '2026-09-01', 'au' => '2026-09-30'], $today, $calendar)), 'custom dates');
same(['2026-09-01', '2026-09-30'], (fn ($p) => [$p->from, $p->to])(Period::parse(['du' => '2026-09-30', 'au' => '2026-09-01'], $today, $calendar)), 'reversed dates');
same($today, Period::parse(['du' => '2026-09-01', 'au' => '2027-01-01'], $today, $calendar)->to, 'the future is cut');
same($today, Period::parse(['du' => '2030-09-01', 'au' => '2031-01-01'], $today, $calendar)->from, 'a future period stays valid');
same('2026-10-03', Period::parse(['du' => "2026-09-01'; DROP", 'au' => '2026-09-30'], $today, $calendar)->from, 'invalid date');
same('2026-10-03', Period::parse(['du' => '2026-02-30', 'au' => '2026-03-01'], $today, $calendar)->from, 'impossible date');
same('2025-11-01', Period::parse(['du' => '2000-01-01', 'au' => $today], $today, $calendar)->from, 'a period has a limit');
same(null, Period::date('0000-01-05'), 'a date before any measure is invalid');
same('du=2026-09-01&au=2026-09-30', Period::parse(['du' => '2026-09-01', 'au' => '2026-09-30'], $today, $calendar)->query(), 'custom query');

// Labels.
same('7h48', Format::duration(468 * MIN), 'duration');
same('0h00', Format::duration(0), 'empty duration');
same('lun. 26 oct.', Format::date('2026-10-26'), 'date label');
same('26 oct. au 1er nov.', Format::range('2026-10-26', '2026-11-01'), 'first of the month');
same('01:00', Format::clock(1500), 'clock after midnight');
same('1 jour', Format::plural(1, 'jour'), 'singular');
same('2 jours', Format::plural(2, 'jour'), 'plural');
same('1 jour travaillé', Format::workedDays(1), 'one worked day');
same('2 jours travaillés', Format::workedDays(2), 'worked days agree');
same('il y a 40 s', Format::ago(40000), 'seconds ago');
same('il y a 3h', Format::ago(3 * 3600000), 'hours ago');

// Charts: one interval drawn at its hour, and nothing that needs inline style.
$strip = Chart::strip(['date' => '2026-10-29', 'weekday' => 4, 'timeline' => [
    ['start' => strtotime('2026-10-29 12:00:00 Europe/Paris') * 1000, 'end' => strtotime('2026-10-29 13:00:00 Europe/Paris') * 1000, 'input' => true],
]], [360, 1320], $calendar);
same(true, str_contains($strip, 'x="37.500%"'), 'noon is at the right place on the strip');
same(true, str_contains($strip, 'data-tip="12:00 à 13:00, 1h00"'), 'mark explains itself');
same(false, str_contains($strip, 'style='), 'no inline style, the CSP refuses it');

// Columns stand on the baseline, and an empty bar draws nothing.
$columns = Chart::columns([['label' => 'Lun', 'ms' => 6 * $hour, 'tip' => 'a', 'cap' => '6 h 00'], ['label' => 'Mar', 'ms' => 0, 'tip' => 'b', 'cap' => '0 h 00']], 'Colonnes');
same(true, str_contains($columns, 'y="14.286%"') && str_contains($columns, 'height="85.714%"'), 'a bar reaches the baseline');
same(1, substr_count($columns, 'class="cell"'), 'an empty bar draws nothing');
same(1, substr_count($columns, 'class="cap"'), 'an empty bar has no value');

// Events: slots read the way one says them, and refused when unclear.
$slots = static fn (string $text): array => Events::parseSlots($text);
same([[540, 750], [825, 945]], $slots('9h00-12h30, 13h45-15h45'), 'two slots');
same([[600, 750], [825, 945]], $slots('de 10h à 12h30 puis de 13h45 à 15h45'), 'slots in words');
same([[993, 996]], $slots('16h33 - 3min'), 'a call as start and minutes');
same([[592, 595]], $slots('9h52+3'), 'minutes after a plus');
same([[567, 576]], $slots('09h27 - 9 min'), 'spaced minutes');
same([[993, 1083]], $slots('16h33+1h30'), 'a length in hours');
same([[1320, 1500]], $slots('22h-1h'), 'an end before the start is the next morning');
same([[540, 660]], $slots('9h-10h 9h30-11h'), 'overlapping slots merge');
same([[630, 780], [860, 1020]], $slots('14h20-17h, 10h30-13h'), 'slots come out in order');
foreach (['', str_repeat(' ', 301) . '9h-10h', "9h-10h\xff", 'bla', '25h-26h', '9h70-10h', '9h+0', '9h-9h', '10h-11h 12h'] as $bad) {
    try {
        $slots($bad);
        same('exception', 'none', "slots refused: {$bad}");
    } catch (InvalidArgumentException) {
        same(true, true, "slots refused: {$bad}");
    }
}
same('Review Day', Events::label("  Review \t Day "), 'label trimmed');
foreach (["a\u{0}b", str_repeat('x', 121), "\xff"] as $bad) {
    try {
        Events::label($bad);
        same('exception', 'none', 'label refused');
    } catch (InvalidArgumentException) {
        same(true, true, 'label refused');
    }
}

// Events in the summary: one event split by the day cut counts once.
$meeting = dayOf('2026-11-17', 2, [10 => 3 * $hour]);
$meeting['events_ms'] = 2 * $hour;
$meeting['pc_ms'] = 2 * $hour;
$meeting['kinds'] = ['meeting' => ['ms' => 2 * $hour, 'away_ms' => $hour, 'events' => [7]]];
$next = dayOf('2026-11-18', 3, [10 => $hour]);
$next['events_ms'] = $hour;
$next['pc_ms'] = 0;
$next['kinds'] = ['meeting' => ['ms' => $hour, 'away_ms' => $hour, 'events' => [7]], 'call' => ['ms' => 0, 'away_ms' => 0, 'events' => [8]]];
$summary = $insights->summary([$meeting, $next]);
same(['count' => 1, 'ms' => 3 * $hour, 'away_ms' => 2 * $hour], array_diff_key($summary['kinds']['meeting'], ['events' => 0]), 'meetings add up');
same(1, $summary['kinds']['call']['count'], 'calls counted');
same([3 * $hour, 2 * $hour], [$summary['events_ms'], $summary['away_ms']], 'events and the time they add');
same(["0\u{a0}%", "25\u{a0}%", "moins de 1\u{a0}%"], [Format::percent(0, 10), Format::percent(1, 4), Format::percent(1, 1000)], 'percent');

// The strip draws an event under the PC marks, with what it was in its tooltip.
$at = static fn (string $time): int => strtotime("2026-10-29 {$time}:00 Europe/Paris") * 1000;
$strip = Chart::strip(['date' => '2026-10-29', 'weekday' => 4, 'timeline' => [
    ['start' => $at('10:00'), 'end' => $at('10:30'), 'input' => true],
], 'events' => [
    ['start' => $at('09:00'), 'end' => $at('12:30'), 'input' => true, 'event' => 1, 'kind' => 'meeting', 'label' => 'Review Day <b>'],
]], [360, 1320], $calendar);
same(true, str_contains($strip, 'class="event" data-tip="Réunion, Review Day &lt;b&gt; : 09:00 à 12:30, 3h30"'), 'event mark explains itself, escaped');
same(true, strpos($strip, 'class="event"') < strpos($strip, 'class="cell"'), 'event drawn under the PC marks');
$wallDay = ['date' => '2026-10-29', 'weekday' => 4, 'hours' => array_fill(0, 24, 0), 'total' => ['active_ms' => 30 * MIN]] + ['timeline' => [
    ['start' => $at('10:00'), 'end' => $at('10:30'), 'input' => true],
], 'events' => [['start' => $at('09:00'), 'end' => $at('12:30'), 'input' => true, 'event' => 1, 'kind' => 'call', 'label' => '']]];
$wall = Chart::wall(array_fill(0, 3, $wallDay), [360, 1320], $insights, $calendar);
same([3, 3], [substr_count($wall, 'class="event"'), substr_count($wall, 'class="cell"')], 'the wall draws events too');
$callOnly = ['timeline' => [], 'hours' => array_replace(array_fill(0, 24, 0), [9 => 3 * MIN])] + $wallDay;
same(0, substr_count(Chart::wall([$callOnly], [360, 1320], $insights, $calendar), 'class="cell"'), 'a day of events only is not drawn as PC work');

// Auto-login: local only, never behind a proxy or on a public host name.
$auto = static function (array $env, array $server): bool {
    foreach (['APP_ENV' => 'local', 'CHRONIK_AUTO_LOGIN' => '1', 'CHRONIK_DOMAIN' => ''] as $key => $value) {
        putenv($key . '=' . ($env[$key] ?? $value));
    }
    $saved = $_SERVER;
    $_SERVER = $server + ['HTTP_HOST' => 'localhost:8080', 'REMOTE_ADDR' => '127.0.0.1'];
    $result = Auth::autoLogin();
    $_SERVER = $saved;
    return $result;
};
same(true, $auto([], []), 'auto-login on localhost');
same(true, $auto([], ['HTTP_HOST' => '127.0.0.1:8080']), 'auto-login on 127.0.0.1');
same(true, $auto([], ['REMOTE_ADDR' => '::ffff:127.0.0.1']), 'auto-login on mapped loopback');
$gateway = Auth::defaultGateway();
if ($gateway !== null) {
    same(is_file('/.dockerenv'), $auto([], ['REMOTE_ADDR' => $gateway]), 'the gateway counts as the host only in Docker');
}
same(false, $auto([], ['REMOTE_ADDR' => '203.0.113.7']), 'no auto-login for a public client');
same(false, $auto([], ['REMOTE_ADDR' => '::ffff:203.0.113.7']), 'no auto-login for a mapped public client');
same(false, $auto([], ['REMOTE_ADDR' => '192.0.2.20']), 'no auto-login for another machine of the network');
same(false, $auto([], ['REMOTE_ADDR' => '']), 'no auto-login without a client address');
same(false, $auto(['APP_ENV' => 'production'], []), 'no auto-login outside local');
same(false, $auto(['CHRONIK_AUTO_LOGIN' => '0'], []), 'no auto-login unless asked');
same(false, $auto(['CHRONIK_DOMAIN' => 'chronik.example.com'], []), 'no auto-login with the bundled Caddy');
same(false, $auto([], ['HTTP_X_FORWARDED_FOR' => '203.0.113.7']), 'no auto-login behind a proxy');
same(false, $auto([], ['HTTP_FORWARDED' => 'for=203.0.113.7']), 'no auto-login behind a standard proxy');
same(false, $auto([], ['HTTP_HOST' => 'chronik.example.com']), 'no auto-login on a public host');
same(false, $auto([], ['HTTP_HOST' => 'localhost.example.com']), 'no auto-login on a look-alike host');
foreach (['APP_ENV', 'CHRONIK_AUTO_LOGIN', 'CHRONIK_DOMAIN'] as $key) {
    putenv($key);
}

// Login failures count by address, IPv6 by /64.
same('203.0.113.7', Auth::clientKey('203.0.113.7'), 'IPv4 kept whole');
same('2001:db8:1:2::/64', Auth::clientKey('2001:db8:1:2:aaaa:bbbb:cccc:dddd'), 'IPv6 grouped by /64');
same(Auth::clientKey('2001:db8:1:2::1'), Auth::clientKey('2001:db8:1:2:ffff::9'), 'same /64, same key');
same('unknown', Auth::clientKey('unknown'), 'not an address, kept as is');
same('203.0.113.7', Auth::clientKey('::ffff:203.0.113.7'), 'mapped IPv4 counted as IPv4');
$routes = tempnam(sys_get_temp_dir(), 'route');
file_put_contents($routes, "Iface\tDestination\tGateway \tFlags\nlo\t0000FEA9\t00000000\t0001\neth0\t00000000\t012FA8C0\t0003\n");
same('192.168.47.1', Auth::defaultGateway($routes), 'default gateway read from the routing table');
file_put_contents($routes, "Iface\tDestination\tGateway \tFlags\neth0\t002FA8C0\t00000000\t0001\n");
same(null, Auth::defaultGateway($routes), 'no default route, no gateway');
unlink($routes);

finish();
