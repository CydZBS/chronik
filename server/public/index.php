<?php

declare(strict_types=1);

use Chronik\Auth;
use Chronik\Db;
use Chronik\Env;
use Chronik\Events;
use Chronik\Format;
use Chronik\Ingest;
use Chronik\Insights;
use Chronik\Period;
use Chronik\Report;
use Chronik\View;

require dirname(__DIR__) . '/src/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$now = (int) (microtime(true) * 1000);

if ($path === '/api/ingest') {
    header('Content-Type: application/json');
    $status = 200;
    if ($method !== 'POST') {
        $status = 405;
        $body = ['error' => 'method not allowed'];
    } elseif ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > Ingest::MAX_BYTES) {
        $status = 413;
        $body = ['error' => 'batch too large'];
    } else {
        // Read one byte past the limit: an absent or false Content-Length cannot bypass it.
        $payload = (string) file_get_contents('php://input', false, null, 0, Ingest::MAX_BYTES + 1);
        if (strlen($payload) > Ingest::MAX_BYTES) {
            $status = 413;
            $body = ['error' => 'batch too large'];
        } else {
            [$status, $body] = (new Ingest(Db::connect()))->handle($_SERVER['HTTP_AUTHORIZATION'] ?? '', $payload, $now);
        }
    }
    http_response_code($status);
    echo json_encode($body);
    return;
}

// Visitors without a cookie get no session file and no database connection.
if ($path !== '/login' && !isset($_COOKIE['chronik']) && !Auth::autoLogin()) {
    header('Location: /login');
    return;
}

$db = Db::connect();
Auth::startSession();
$auth = new Auth($db);
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

if ($path === '/login') {
    if ($auth->isLoggedIn()) {
        header('Location: /');
        return;
    }
    $error = null;
    if ($method === 'POST') {
        if (!Auth::checkCsrf($_POST['csrf'] ?? null)) {
            http_response_code(403);
            $error = 'Session expirée, merci de réessayer.';
        } else {
            $user = $_POST['user'] ?? null;
            $password = $_POST['password'] ?? null;
            $result = is_string($user) && is_string($password) ? $auth->attempt($user, $password, $ip, $now) : 'failed';
            if ($result === 'ok') {
                header('Location: /');
                return;
            }
            http_response_code($result === 'throttled' ? 429 : 401);
            $error = $result === 'throttled'
                ? 'Trop de tentatives, réessayez dans 15 minutes.'
                : 'Identifiant ou mot de passe incorrect.';
        }
    }
    View::render('login', ['error' => $error, 'csrf' => Auth::csrfToken()]);
    return;
}

if (!$auth->isLoggedIn()) {
    header('Location: /login');
    return;
}

if ($path === '/logout' && $method === 'POST') {
    if (!Auth::checkCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        return;
    }
    $auth->logout();
    header('Location: /login');
    return;
}

$cutHour = (int) Db::setting($db, 'day_cut_hour', '4');
$calendar = Db::calendar($db);
$report = new Report($db, $calendar);
$insights = new Insights(cutHour: $cutHour);
$today = $calendar->dateOf($now);
// Today is unfinished: every figure stops at yesterday, today only shows as a live row.
$yesterday = $calendar->addDays($today, -1);
$bold = static fn (string $text): string => '<b>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</b>';

if ($path === '/' && $method === 'GET') {
    $end = Period::date($_GET['fin'] ?? null) ?? $yesterday;
    $end = min($end, $yesterday);
    $from = $calendar->addDays($end, -6);
    $days = $report->days($from, $end);
    $live = $end === $yesterday ? $report->day($today) : null;
    $firstDate = $report->firstDate();
    $summary = $insights->summary($days);
    // A week only partly measured would compare seven days with fewer.
    $previousFrom = $calendar->addDays($from, -7);
    $previous = $firstDate === null || $previousFrom < $firstDate ? null : $insights->summary($report->days($previousFrom, $calendar->addDays($from, -1)));

    $parts = [];
    if ($previous !== null && $previous['active_ms'] > 0) {
        $delta = $summary['active_ms'] - $previous['active_ms'];
        $parts[] = Format::duration(abs($delta)) . ($delta >= 0 ? ' de plus' : ' de moins') . ' qu\'une semaine plus tôt';
    }
    if ($summary['events_ms'] > 0) {
        $parts[] = Format::duration($summary['events_ms']) . ' en réunions, conférences et appels';
    }
    $parts[] = Format::duration($summary['off_ms']) . ' hors horaires';
    $parts[] = Format::workedDays($summary['worked']);

    View::render('agenda', [
        'title' => 'Agenda - Chronik',
        'verdict' => $bold(Format::duration($summary['active_ms'])) . ' sur 7 jours',
        'detail' => htmlspecialchars(implode(', ', $parts), ENT_QUOTES, 'UTF-8'),
        'days' => $days,
        'live' => $live,
        'window' => $insights->window($live === null ? $days : [...$days, $live], $calendar),
        'previous' => $calendar->addDays($end, -7),
        'next' => $end < $yesterday ? min($calendar->addDays($end, 7), $yesterday) : null,
        'firstDate' => $firstDate,
        'today' => $today,
        'nowMs' => $now,
        'insights' => $insights,
        'calendar' => $calendar,
        'hasEvents' => array_filter(array_column($live === null ? $days : [...$days, $live], 'events')) !== [],
        'devices' => $db->query('SELECT name, last_seen_ms, agent_version, clock_skew_ms FROM devices ORDER BY name')->fetchAll(),
        'csrf' => Auth::csrfToken(),
    ]);
    return;
}

if ($path === '/tendances' && $method === 'GET') {
    $period = Period::parse($_GET, $yesterday, $calendar);
    $firstDate = $report->firstDate();
    $from = $firstDate === null ? null : max($period->from, $firstDate);
    // Past four months a column is a few pixels wide: its detail would only weigh on memory.
    $detailed = $from !== null && $calendar->addDays($from, 120) >= $period->to;
    $days = $from === null || $from > $period->to ? [] : $report->days($from, $period->to, $detailed);
    $summary = $insights->summary($days);
    $streaks = $insights->streaks($days);
    $weeks = $insights->weeks($days);

    $weekdays = $insights->weekdays($days);
    $weekdayBars = [];
    foreach ($weekdays as $weekday => $row) {
        $tip = sprintf('%s : %s en moyenne', Format::LONG_DAYS[$weekday], Format::duration($row['active_ms']));
        if ($row['worked'] > 0) {
            $tip .= sprintf(', %s par jour travaillé (%d sur %d)', Format::duration($row['per_worked_ms']), $row['worked'], $row['days']);
        }
        $weekdayBars[] = [
            'label' => Format::SHORT_DAYS[$weekday], 'ms' => $row['active_ms'], 'tip' => $tip,
            'cap' => Format::duration($row['active_ms']),
        ];
    }
    $byWeek = count($days) > 62;
    $evolutionBars = [];
    foreach ($byWeek ? $weeks : $days as $row) {
        $evolutionBars[] = $byWeek
            ? ['label' => $row['label'], 'ms' => $row['active_ms'], 'tip' => sprintf('%s, %s : %s, dont %s hors horaires', $row['label'], Format::range($row['from'], $row['to']), Format::duration($row['active_ms']), Format::duration($row['off_ms']))]
            : ['label' => Format::shortDate($row['date']), 'ms' => $row['total']['active_ms'], 'tip' => sprintf('%s : %s, dont %s hors horaires', Format::date($row['date']), Format::duration($row['total']['active_ms']), Format::duration($insights->offMs($row)))];
    }
    $found = $insights->records($days, $calendar);
    $records = [];
    if ($found['longest'] !== null) {
        $records[] = ['Plus longue journée', Format::duration($found['longest']['total']['active_ms']), Format::date($found['longest']['date'])];
        $records[] = ['Arrêt le plus tardif', $calendar->formatTime($found['latest']['total']['last_ms']), Format::date($found['latest']['date'])];
        $records[] = ['Départ le plus matinal', $calendar->formatTime($found['earliest']['total']['first_ms']), Format::date($found['earliest']['date'])];
    }
    $records[] = ['Plus longue série', Format::plural($streaks['longest'], 'jour'), 'd\'affilée'];
    $records[] = ['Série en cours', Format::plural($streaks['current'], 'jour'), 'd\'affilée'];
    $records[] = ['Jours sans travail', (string) ($summary['days'] - $summary['worked']), 'sur ' . Format::plural($summary['days'], 'jour')];

    $kinds = [];
    foreach (Events::KINDS as $kind => [, $plural]) {
        if (isset($summary['kinds'][$kind])) {
            $kinds[] = ['label' => $plural] + $summary['kinds'][$kind];
        }
    }

    View::render('trends', [
        'title' => 'Tendances - Chronik',
        'verdict' => $bold(Format::duration($summary['per_worked_ms'])) . ' par jour travaillé',
        'detail' => htmlspecialchars(sprintf(
            '%s sur %d, %s hors horaires, amplitude moyenne %s',
            Format::workedDays($summary['worked']), $summary['days'], Format::duration($summary['off_ms']), Format::duration($summary['amplitude_avg_ms']),
        ), ENT_QUOTES, 'UTF-8'),
        'period' => $period,
        'last' => $yesterday,
        'days' => $days,
        'summary' => $summary,
        'weekdays' => $weekdays,
        'weekdayBars' => $weekdayBars,
        'evolutionBars' => $evolutionBars,
        'byWeek' => $byWeek,
        'detailed' => $detailed,
        'heat' => $insights->heat($days),
        'weeks' => $weeks,
        'records' => $records,
        'kinds' => $kinds,
        'window' => $insights->window($days, $calendar),
        'insights' => $insights,
        'calendar' => $calendar,
        'csrf' => Auth::csrfToken(),
    ]);
    return;
}

if ($path === '/applications' && $method === 'GET') {
    $period = Period::parse($_GET, $yesterday, $calendar);
    $firstDate = $report->firstDate();
    $from = $firstDate === null ? null : max($period->from, $firstDate);
    $days = $from === null || $from > $period->to ? [] : $report->days($from, $period->to, false);
    $rows = $insights->apps($days);
    $summary = $insights->summary($days);
    View::render('apps', [
        'title' => 'Applications - Chronik',
        // Events have no application: this page reads the PCs only.
        'verdict' => $bold(Format::duration($summary['active_ms'] - $summary['away_ms'])) . ' sur ' . Format::plural(count(array_unique(array_column($rows, 'app'))), 'application'),
        'period' => $period,
        'last' => $yesterday,
        'rows' => $rows,
        'csrf' => Auth::csrfToken(),
    ]);
    return;
}

if ($path === '/evenements' || $path === '/evenements/supprimer') {
    $events = new Events($db, $calendar);
    $error = null;
    $form = ['kind' => 'meeting', 'date' => $today, 'slots' => '', 'label' => ''];
    $positive = static fn (mixed $value): int|false => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($method === 'POST') {
        if (!Auth::checkCsrf($_POST['csrf'] ?? null)) {
            http_response_code(403);
            echo 'Session expirée, merci de recharger la page.';
            return;
        }
        if ($path === '/evenements/supprimer') {
            $id = $positive($_POST['id'] ?? null);
            $_SESSION['flash'] = $id !== false && $events->remove($id) ? 'Événement supprimé.' : 'Cet événement n\'existe plus.';
            header('Location: /evenements');
            return;
        }
        foreach ($form as $field => $default) {
            $form[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
        }
        // An id means the form was opened from "Modifier": the event is replaced, not added.
        $editing = ($_POST['id'] ?? '') !== '';
        $id = $positive($_POST['id'] ?? null);
        try {
            if (!$editing) {
                $events->add($form['kind'], $form['date'], $form['slots'], $form['label'], $now);
                $_SESSION['flash'] = 'Événement ajouté.';
            } elseif ($id !== false && $events->update($id, $form['kind'], $form['date'], $form['slots'], $form['label'], $now)) {
                $_SESSION['flash'] = 'Événement modifié.';
            } else {
                $_SESSION['flash'] = 'Cet événement n\'existe plus.';
            }
            header('Location: /evenements');
            return;
        } catch (InvalidArgumentException $invalid) {
            http_response_code(422);
            $error = $invalid->getMessage();
            $form['id'] = $id === false ? null : $id;
        }
    } elseif ($path !== '/evenements') {
        http_response_code(405);
        return;
    } elseif (isset($_GET['modifier'])) {
        $id = $positive($_GET['modifier']);
        $found = $id === false ? null : $events->form($id);
        if ($found === null) {
            http_response_code(404);
            $error = 'Cet événement n\'existe plus.';
        } else {
            $form = $found;
        }
    }
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    $from = $calendar->addDays($yesterday, -29);
    $summary = $insights->summary($report->days($from, $yesterday, false));
    View::render('events', [
        'title' => 'Événements - Chronik',
        'verdict' => $bold(Format::duration($summary['events_ms'])) . ' d\'événements sur 30 jours',
        'detail' => htmlspecialchars('Réunions, conférences et appels jusqu\'à hier, dont ' . Format::duration($summary['away_ms']) . ' loin des PC qui s\'ajoutent au temps travaillé', ENT_QUOTES, 'UTF-8'),
        'events' => $events->recent(),
        'form' => $form,
        'error' => $error,
        'flash' => $flash,
        'today' => $today,
        'calendar' => $calendar,
        'csrf' => Auth::csrfToken(),
    ]);
    return;
}

http_response_code(404);
echo 'Page introuvable.';
