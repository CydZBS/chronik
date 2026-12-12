<?php

declare(strict_types=1);

// Runs against a live server and database, see scripts/test-server.sh. It writes a known
// password and token, so it refuses to run anywhere but a throwaway local database.
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'local') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/harness.php';

use Chronik\Db;

const TOKEN = 'chr-abcdef-123456';
const OTHER_TOKEN = 'bad-abcdef-123456';
const PASSWORD = 'pwd-abcdef-123456';

$base = getenv('CHRONIK_TEST_URL');
$db = Db::connect();
$jar = tempnam(sys_get_temp_dir(), 'chronik');

$db->prepare('INSERT INTO devices (name, token_hash, created_ms) VALUES (?, ?, ?)')
    ->execute(['fixe', hash('sha256', TOKEN), 1]);
Db::setSetting($db, 'admin_user', 'moi');
Db::setSetting($db, 'admin_password_hash', password_hash(PASSWORD, PASSWORD_DEFAULT));

/** @return array{status: int, body: string, location: string} */
function http(string $method, string $path, array $headers = [], ?string $body = null, bool $cookies = true): array
{
    global $base, $jar;
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true,
    ]);
    if ($cookies) {
        curl_setopt_array($curl, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($curl);
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    preg_match('/^Location: (.+)$/mi', substr($raw, 0, $size), $m);
    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size), 'location' => trim($m[1] ?? '')];
}

function ingest(array $batch, string $token = TOKEN): array
{
    return http('POST', '/api/ingest', ['Authorization: Bearer ' . $token, 'Content-Type: application/json'], json_encode($batch), false);
}

function batch(array $spans, array $beats = []): array
{
    return ['agent_version' => 'test-1', 'sent_at' => (int) (microtime(true) * 1000) - 2000, 'spans' => $spans, 'heartbeats' => $beats];
}

function spanRow(string $id, array $extra = []): array
{
    $now = (int) (microtime(true) * 1000);
    return $extra + ['id' => $id, 'start' => $now - 60000, 'end' => $now - 30000, 'n' => 4, 'app' => 'WindowsTerminal.exe', 'profile' => null, 'end_reason' => 'idle'];
}

function csrf(string $html): string
{
    preg_match('/name="csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}

function login(string $user, string $password): array
{
    $token = csrf(http('GET', '/login')['body']);
    return http('POST', '/login', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => $token, 'user' => $user, 'password' => $password]));
}

$id1 = '00000000-0000-4000-8000-000000000001';
$id2 = '00000000-0000-4000-8000-000000000002';

// Ingest: authentication.
same(401, http('POST', '/api/ingest', [], '{}', false)['status'], 'ingest without token');
same(401, ingest(batch([]), OTHER_TOKEN)['status'], 'ingest with a wrong token');
same(405, http('GET', '/api/ingest', ['Authorization: Bearer ' . TOKEN], null, false)['status'], 'token cannot read');

// Ingest: storage and idempotence.
$first = ingest(batch([spanRow($id1), spanRow($id2)], [(int) (microtime(true) * 1000)]));
same(200, $first['status'], 'ingest accepted');
same('{"accepted":2,"duplicates":0}', $first['body'], 'two spans stored');
same('{"accepted":0,"duplicates":2}', ingest(batch([spanRow($id1), spanRow($id2)]))['body'], 'resending a batch adds nothing');
same(2, (int) $db->query('SELECT COUNT(*) FROM spans')->fetchColumn(), 'no duplicate row');
same('windowsterminal.exe', $db->query('SELECT DISTINCT app FROM spans')->fetchColumn(), 'app is lower-cased');
same(1, (int) $db->query('SELECT COUNT(*) FROM heartbeats')->fetchColumn(), 'heartbeat stored');
$skew = (int) $db->query('SELECT clock_skew_ms FROM devices')->fetchColumn();
same(true, $skew >= 2000 && $skew < 10000, 'clock skew recorded');

// Ingest: rejected content.
$id3 = '00000000-0000-4000-8000-000000000003';
same(422, ingest(batch([spanRow($id3, ['title' => 'Client secret'])]))['status'], 'title field is refused');
same(422, ingest(batch([spanRow($id3, ['url' => 'https://example.test/x'])]))['status'], 'url field is refused');
same(422, ingest(batch([spanRow($id3, ['end' => 1, 'start' => 2])]))['status'], 'end before start is refused');
same(422, ingest(batch([], [1]))['status'], 'heartbeat before any real data is refused');
same(422, ingest(batch([], [(int) (microtime(true) * 1000) + 2 * 86_400_000]))['status'], 'heartbeat far in the future is refused');
same(422, ingest(batch([spanRow($id3, ['app' => '<script>'])]))['status'], 'unsafe app name is refused');
same(422, ingest(batch([spanRow($id3, ['end_reason' => 'x'])]))['status'], 'unknown end reason is refused');
same(422, ingest(['agent_version' => 'x', 'sent_at' => 1, 'spans' => [], 'heartbeats' => [], 'extra' => 1])['status'], 'unknown batch field is refused');
same(400, http('POST', '/api/ingest', ['Authorization: Bearer ' . TOKEN], 'not json', false)['status'], 'invalid json is refused');
same(2, (int) $db->query('SELECT COUNT(*) FROM spans')->fetchColumn(), 'refused batches store nothing');

same(422, ingest(batch([spanRow($id3, ['app' => 'Facture client Dupont (brouillon) - Word'])]))['status'], 'window title in app is refused');
same(422, ingest(batch([spanRow($id3, ['app' => 'www.client-exemple.fr'])]))['status'], 'domain in app is refused');
same(422, ingest(batch([spanRow($id3, ['app' => "code.exe\n"])]))['status'], 'trailing newline is refused');
same(422, ingest(batch([spanRow($id3, ['profile' => 'www.client-exemple.fr'])]))['status'], 'domain in profile is refused');
same(200, ingest(batch([spanRow($id3, ['profile' => 'Profile 12'])]))['status'], 'chrome profile directory is accepted');
$id4 = '00000000-0000-4000-8000-000000000004';
same(422, ingest(batch([spanRow($id4, ['start' => 1000])]))['status'], 'implausible start is refused');
$now = (int) (microtime(true) * 1000);
same(422, ingest(batch([spanRow($id4, ['start' => $now - 3600000, 'end' => $now])]))['status'], 'overlong span is refused');
same(422, ingest(['sent_at' => 1] + batch([]))['status'], 'implausible sent_at is refused');
same(413, http('POST', '/api/ingest', ['Authorization: Bearer ' . TOKEN], str_repeat('x', 2000001), false)['status'], 'oversized batch is refused');
same(3, (int) $db->query('SELECT COUNT(*) FROM spans')->fetchColumn(), 'only the valid span was added');

// No session file without a cookie.
$raw = shell_exec('curl -s -D - -o /dev/null ' . escapeshellarg($base . '/'));
same(false, stripos((string) $raw, 'set-cookie'), 'no cookie for anonymous visitors');

// Dashboard: access.
same(302, http('GET', '/', [], null, false)['status'], 'dashboard needs a login');
same('/login', http('GET', '/', [], null, false)['location'], 'redirected to the login page');

// Login: CSRF, wrong credentials, right credentials, logout.
http('GET', '/login');
same(403, http('POST', '/login', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => 'x', 'user' => 'moi', 'password' => PASSWORD]))['status'], 'login without csrf');
same(401, login('moi', 'wrong')['status'], 'wrong password');
same(401, login('quelquun', PASSWORD)['status'], 'wrong user');
same(302, login('moi', PASSWORD)['status'], 'right credentials');
$home = http('GET', '/');
same(200, $home['status'], 'dashboard after login');
same(true, str_contains($home['body'], 'fixe'), 'dashboard lists the device');
same(403, http('POST', '/logout', ['Content-Type: application/x-www-form-urlencoded'], 'csrf=x')['status'], 'logout without csrf');
same(302, http('POST', '/logout', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => csrf($home['body'])]))['status'], 'logout');
same(302, http('GET', '/')['status'], 'session closed after logout');

// Dashboard pages need a login too.
foreach (['/tendances', '/applications', '/evenements'] as $page) {
    same(302, http('GET', $page, [], null, false)['status'], "{$page} needs a login");
}

login('moi', PASSWORD);
foreach (['/tendances', '/tendances?p=7', '/tendances?du=2026-09-01&au=2026-09-30', '/tendances?p=x&du=bad', '/applications', '/applications?p=365', '/?fin=2026-10-01', '/?fin=bad', '/?fin=0000-01-05'] as $page) {
    same(200, http('GET', $page)['status'], "{$page} renders");
}
same(404, http('GET', '/introuvable')['status'], 'unknown page');

// Today is unfinished: only yesterday's ten minutes count, today shows as a live row.
$dayAgo = (int) (microtime(true) * 1000) - 86_400_000;
same(200, ingest(batch([spanRow('00000000-0000-4000-8000-000000000009', ['start' => $dayAgo - 600000, 'end' => $dayAgo, 'app' => 'Yesterday.exe'])]))['status'], 'span from yesterday');
$home = http('GET', '/')['body'];
same(true, str_contains($home, '<b>0h10</b> sur 7 jours'), 'the 7 days stop at yesterday');
same(true, str_contains($home, 'class="today"'), 'today stays visible');
same(true, str_contains($home, 'data-refresh="120"'), 'the latest week refreshes itself');
same(false, str_contains(http('GET', '/?fin=2026-10-01')['body'], 'data-refresh'), 'a past week does not refresh');
same(false, str_contains($home, 'une semaine plus tôt'), 'no comparison with a week not yet measured');
$apps = http('GET', '/applications')['body'];
same(true, str_contains($apps, 'yesterday'), 'applications lists what was measured');
same(false, str_contains($apps, 'windowsterminal'), 'applications leave today out');
same(404, http('POST', '/applications')['status'], 'applications are read only');

// Events entered by hand: they add to the total, but time on a PC during the event counts once.
$form = static function (string $path, array $fields): array {
    $token = csrf(http('GET', '/evenements')['body']);
    return http('POST', $path, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields + ['csrf' => $token]));
};
$eventsPage = http('GET', '/evenements');
same(200, $eventsPage['status'], 'events page renders');
same(true, str_contains($eventsPage['body'], 'Aucun événement saisi'), 'no event yet');
same(403, http('POST', '/evenements', ['Content-Type: application/x-www-form-urlencoded'], 'csrf=x&kind=call')['status'], 'event without csrf');
same(302, http('POST', '/evenements', [], null, false)['status'], 'adding an event needs a login');
$t0 = intdiv($dayAgo - 20 * 60000, 60000) * 60000;
$local = (new DateTimeImmutable('@' . intdiv($t0, 1000)))->setTimezone(new DateTimeZone('Europe/Paris'));
$meeting = ['kind' => 'meeting', 'date' => $local->format('Y-m-d'), 'slots' => $local->format('G\hi') . '+30min', 'label' => 'Review <Day>'];
$refused = $form('/evenements', ['slots' => 'demain'] + $meeting);
same(422, $refused['status'], 'unreadable slots refused');
same(true, str_contains($refused['body'], 'Horaire illisible') && str_contains($refused['body'], 'value="demain"'), 'the form comes back with its error and values');
same(422, $form('/evenements', ['kind' => 'party'] + $meeting)['status'], 'unknown kind refused');
same(422, $form('/evenements', ['date' => gmdate('Y-m-d', time() + 2 * 86400), 'slots' => '10h-11h'] + $meeting)['status'], 'an event to come is refused');
$running = (new DateTimeImmutable('@' . (time() - 600)))->setTimezone(new DateTimeZone('Europe/Paris'));
same(422, $form('/evenements', ['date' => $running->format('Y-m-d'), 'slots' => $running->format('G\hi') . '+60'] + $meeting)['status'], 'an event not over yet is refused');
same(422, $form('/evenements', ['date' => '2026-03-29', 'slots' => '2h30-3h'] + $meeting)['status'], 'a slot inside the skipped hour is refused');
same(0, (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn(), 'refused events store nothing');
same(302, $form('/evenements', $meeting)['status'], 'event added');
same([1, 1800000], array_map('intval', $db->query('SELECT COUNT(*), SUM(end_ms - start_ms) FROM event_slots')->fetch(PDO::FETCH_NUM)), 'one slot of 30 minutes');
$eventsPage = http('GET', '/evenements')['body'];
same(true, str_contains($eventsPage, 'Événement ajouté') && str_contains($eventsPage, 'Review &lt;Day&gt;'), 'event listed, escaped');
$home = http('GET', '/')['body'];
same(true, str_contains($home, '<b>0h30</b> sur 7 jours'), 'the PC minutes inside the meeting count once');
same(true, str_contains($home, '0h30 en réunions, conférences et appels'), 'event time in the detail');
same(true, str_contains($home, 'class="event"') && str_contains($home, 'id="hatch"'), 'event drawn on the strip');
same(true, str_contains(http('GET', '/applications')['body'], '<b>0h10</b> sur'), 'applications count the PCs only');
$trends = http('GET', '/tendances?p=7')['body'];
same(true, str_contains($trends, 'Réunions, conférences et appels') && str_contains($trends, '<b>0h30</b>'), 'trends show the meetings');
same(200, $form('/evenements', ['kind' => 'call', 'slots' => '9h52+3'] + $meeting)['status'] === 302 ? 200 : 0, 'a call added');

// Editing: the form comes back filled in, and saving replaces the event instead of adding one.
$meetingId = (int) $db->query("SELECT id FROM events WHERE kind = 'meeting'")->fetchColumn();
$edit = http('GET', '/evenements?modifier=' . $meetingId)['body'];
same(true, str_contains($edit, 'Modifier l\'événement') && str_contains($edit, 'name="id" value="' . $meetingId . '"'), 'edit form opened');
same(true, str_contains($edit, 'value="' . $meeting['date'] . '"') && str_contains($edit, 'value="' . $local->format('G\hi') . '-' . $local->modify('+30 minutes')->format('G\hi') . '"'), 'edit form filled with the date and slots');
same(true, str_contains($edit, 'value="meeting" checked') && str_contains($edit, 'value="Review &lt;Day&gt;"'), 'edit form keeps kind and label');
same(404, http('GET', '/evenements?modifier=999999')['status'], 'editing a missing event');
same(404, http('GET', '/evenements?modifier=abc')['status'], 'editing a bad id');
$bad = $form('/evenements', ['id' => $meetingId, 'slots' => 'bla'] + $meeting);
same([422, true], [$bad['status'], str_contains($bad['body'], 'name="id" value="' . $meetingId . '"')], 'a refused edit stays an edit');
same(302, $form('/evenements', ['id' => $meetingId, 'kind' => 'conference', 'slots' => $local->format('G\hi') . '+20min', 'label' => 'Atelier'] + $meeting)['status'], 'event edited');
same(['conference', 'Atelier', 1200000], (fn ($r) => [$r[0], $r[1], (int) $r[2]])($db->query("SELECT e.kind, e.label, SUM(s.end_ms - s.start_ms) FROM events e JOIN event_slots s ON s.event_id = e.id WHERE e.id = {$meetingId} GROUP BY e.id")->fetch(PDO::FETCH_NUM)), 'edit replaced kind, label and slots');
same(2, (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn(), 'editing adds no event');
same(true, str_contains(http('GET', '/evenements')['body'], 'Événement modifié'), 'edit confirmed');
same(302, $form('/evenements', ['id' => 999999] + $meeting)['status'], 'saving a missing event');
same(2, (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn(), 'saving a missing event creates nothing');
same(true, str_contains(http('GET', '/evenements')['body'], 'existe plus'), 'missing event reported');
same(302, $form('/evenements', ['id' => $meetingId, 'kind' => 'meeting', 'label' => 'Review <Day>'] + $meeting)['status'], 'event edited back');
$form('/evenements', ['kind' => 'call', 'date' => '2026-11-02', 'slots' => '23h50+20, 0h30-1h', 'label' => 'Nuit']);
$nightId = (int) $db->query("SELECT id FROM events WHERE label = 'Nuit'")->fetchColumn();
$before = $db->query("SELECT start_ms, end_ms FROM event_slots WHERE event_id = {$nightId} ORDER BY start_ms")->fetchAll(PDO::FETCH_NUM);
$edit = http('GET', '/evenements?modifier=' . $nightId)['body'];
same(true, str_contains($edit, 'value="2026-11-02"') && str_contains($edit, 'value="0h30-1h00, 23h50-0h10"'), 'a night event reads back on its typed date');
preg_match('/name="slots" value="([^"]+)"/', $edit, $typed);
$form('/evenements', ['id' => $nightId, 'kind' => 'call', 'date' => '2026-11-02', 'slots' => $typed[1], 'label' => 'Nuit']);
same($before, $db->query("SELECT start_ms, end_ms FROM event_slots WHERE event_id = {$nightId} ORDER BY start_ms")->fetchAll(PDO::FETCH_NUM), 'saving the form unchanged keeps the same slots');
same('2026-11-01', $db->query("SELECT event_date FROM events WHERE id = {$nightId}")->fetchColumn(), 'kept on the logical day of its first slot');
$db->exec("DELETE FROM events WHERE id = {$nightId}");
same(2, (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn(), 'two events');

$cli = static function (string ...$args): array {
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/bin/add-event.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
same(1, $cli('call', '2026-11-04', '25h')[0], 'cli refuses bad slots');
[$code, $out] = $cli('call', '2026-11-04', '9h52+3', 'Appel test');
same([0, true], [$code, str_contains($out, '2026-11-04  call        09:52-09:55  Appel test')], 'cli adds and lists');
$cliId = (int) $db->query("SELECT id FROM events WHERE label = 'Appel test'")->fetchColumn();
same(0, $cli('--remove', (string) $cliId)[0], 'cli removes');
same(1, $cli('--remove', (string) $cliId)[0], 'cli removing nothing is an error');

foreach ($db->query('SELECT id FROM events')->fetchAll(PDO::FETCH_COLUMN) as $eventId) {
    same(302, $form('/evenements/supprimer', ['id' => $eventId])['status'], 'event removed');
}
same([0, 0], [(int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn(), (int) $db->query('SELECT COUNT(*) FROM event_slots')->fetchColumn()], 'slots go with their event');
same(true, str_contains(http('GET', '/')['body'], '<b>0h10</b> sur 7 jours'), 'back to the PC time');
same(405, http('GET', '/evenements/supprimer')['status'], 'removal is a POST');

// Time zone changes: checked on the way in, and every page still renders across them.
$tz = static function (string ...$args): array {
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/bin/set-timezone.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
same(1, $tz('2027-01-10', 'Mars/Olympus')[0], 'unknown zone refused');
same(1, $tz('2026-02-30', 'Asia/Bangkok')[0], 'invalid date refused');
$yesterdayDate = gmdate('Y-m-d', intdiv($dayAgo, 1000) - 86400);
same(0, $tz($yesterdayDate, 'Asia/Bangkok')[0], 'zone change saved');
same(true, str_contains($tz()[1], "From {$yesterdayDate}: Asia/Bangkok"), 'zone change listed');
$home = http('GET', '/');
same(200, $home['status'], 'agenda across a zone change');
same(true, str_contains($home['body'], 'heure de Bangkok'), 'days away say where they were read');
foreach (['/tendances', '/applications'] as $page) {
    same(200, http('GET', $page)['status'], "{$page} across a zone change");
}
same(0, $tz($yesterdayDate, '--remove')[0], 'zone change removed');
same(false, str_contains($tz()[1], 'From '), 'no change left');
same(1, $tz($yesterdayDate, '--remove')[0], 'removing nothing is an error');

// The demo seed refuses a database that holds a real device.
$spans = (int) $db->query('SELECT COUNT(*) FROM spans')->fetchColumn();
exec('php ' . escapeshellarg(dirname(__DIR__) . '/bin/seed-demo.php') . ' 2>/dev/null', $output, $code);
same(1, $code, 'seed refused on real data');
same($spans, (int) $db->query('SELECT COUNT(*) FROM spans')->fetchColumn(), 'seed left the data alone');

// A password change closes open sessions.
same(200, http('GET', '/')['status'], 'logged in again');
Db::setSetting($db, 'admin_password_hash', password_hash(PASSWORD, PASSWORD_DEFAULT));
same(302, http('GET', '/')['status'], 'password change closes the session');

// Malformed form fields are a refusal, not a crash.
$token = csrf(http('GET', '/login')['body']);
same(403, http('POST', '/login', ['Content-Type: application/x-www-form-urlencoded'], 'csrf[]=x')['status'], 'array csrf');
same(401, http('POST', '/login', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => $token, 'user' => ['x'], 'password' => 'y']))['status'], 'array user');

// Login: throttling, even with the right password.
$db->exec('DELETE FROM login_failures');
for ($i = 0; $i < 5; $i++) {
    login('moi', 'wrong');
}
same(429, login('moi', PASSWORD)['status'], 'throttled after five failures');


// A success clears its own attempt, and an old hash is upgraded on login.
$db->exec('DELETE FROM login_failures');
Db::setSetting($db, 'admin_password_hash', password_hash(PASSWORD, PASSWORD_BCRYPT, ['cost' => 10]));
same(302, login('moi', PASSWORD)['status'], 'login with an old hash');
same(0, (int) $db->query('SELECT COUNT(*) FROM login_failures')->fetchColumn(), 'a success leaves no failure');
same(false, password_needs_rehash((string) Db::setting($db, 'admin_password_hash'), PASSWORD_DEFAULT), 'old hash upgraded');
same(true, password_verify(PASSWORD, (string) Db::setting($db, 'admin_password_hash')), 'upgraded hash keeps the password');
http('POST', '/logout', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => csrf(http('GET', '/')['body'])]));
same(302, login('moi', PASSWORD)['status'], 'login again after the upgrade');
same('127.0.0.1', Db::setting($db, 'last_login_key'), 'address of the last login kept');
http('POST', '/logout', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['csrf' => csrf(http('GET', '/')['body'])]));

// Global cap: many failures from elsewhere close the login, except from the last known address.
$db->exec('DELETE FROM login_failures');
$spread = $db->prepare('INSERT INTO login_failures (ip, failed_ms) VALUES (?, ?)');
for ($i = 1; $i <= 50; $i++) {
    $spread->execute(["198.51.100.$i", (int) (microtime(true) * 1000)]);
}
same(401, login('moi', 'wrong')['status'], 'the last known address still gets in under a wide attack');
Db::setSetting($db, 'last_login_key', '192.0.2.1');
same(429, login('moi', PASSWORD)['status'], 'another address is held back under a wide attack');
$db->exec('DELETE FROM login_failures');

// Auto-login never opens a server that has an account.
putenv('CHRONIK_AUTO_LOGIN=1');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
same(false, (new Chronik\Auth($db))->isLoggedIn(), 'no auto-login once an account exists');
$savedHash = (string) Db::setting($db, 'admin_password_hash');
$db->exec("DELETE FROM settings WHERE name = 'admin_password_hash'");
same(true, (new Chronik\Auth($db))->isLoggedIn(), 'auto-login on a fresh local database');
Db::setSetting($db, 'admin_password_hash', $savedHash);
putenv('CHRONIK_AUTO_LOGIN');

// Parallel attempts, each in its own session, cannot test more passwords than the limit.
$db->exec('DELETE FROM login_failures');
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 20; $i++) {
    $ownJar = tempnam(sys_get_temp_dir(), 'chronik');
    $page = curl_init($base . '/login');
    curl_setopt_array($page, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $ownJar, CURLOPT_COOKIEFILE => $ownJar]);
    $html = (string) curl_exec($page);
    unset($page); // writes the cookie jar
    $curl = curl_init($base . '/login');
    curl_setopt_array($curl, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $ownJar,
        CURLOPT_POSTFIELDS => http_build_query(['csrf' => csrf($html), 'user' => 'moi', 'password' => 'wrong']),
    ]);
    curl_multi_add_handle($multi, $curl);
    $handles[] = $curl;
}
do {
    curl_multi_exec($multi, $active);
    curl_multi_select($multi);
} while ($active > 0);
$codes = array_count_values(array_map(static fn ($curl): int => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $handles));
ksort($codes);
same([401 => 5, 429 => 15], $codes, 'parallel attempts: exactly five passwords tested');
same(5, (int) $db->query('SELECT COUNT(*) FROM login_failures')->fetchColumn(), 'parallel attempts: five failures kept');

finish();
