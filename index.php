<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
$config = require __DIR__ . '/config.example.php';
if (is_file(__DIR__ . '/config.php')) {
    $config = array_replace($config, require __DIR__ . '/config.php');
}
const COURSES = [
    'starter' => ['Vorspeise', 'Der festliche Auftakt'],
    'main' => ['Hauptgericht', 'Das Herzstück des Menüs'],
    'dessert' => ['Nachtisch', 'Der süße Abschluss'],
];
const DATA_HEADER = "<?php exit; ?>\n";
$proposalDeadline = new DateTimeImmutable($config['proposal_deadline']);
$votingDeadline = new DateTimeImmutable($config['voting_deadline']);
if ($proposalDeadline >= $votingDeadline) {
    http_response_code(500);
    exit('Bitte die Fristen in der Konfiguration überprüfen.');
}
$secure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
ini_set('session.use_strict_mode', '1');
session_name('weihnachtsmenue');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function phase(): string {
    global $proposalDeadline, $votingDeadline;
    $now = new DateTimeImmutable();
    if ($now < $proposalDeadline) return 'proposals';
    if ($now < $votingDeadline) return 'voting';
    return 'results';
}
function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function clean(string $value): string {
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}
function canonical(string $value): string {
    return function_exists('mb_strtolower') ? mb_strtolower(clean($value), 'UTF-8') : strtolower(clean($value));
}
function length(string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}
function input(string $key): string {
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}
function token(): string {
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}
function flash(string $message, string $kind = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'kind' => $kind];
}
function redirect(): never {
    header('Location: ./', true, 303);
    exit;
}
function storage(callable $fn, bool $write = false): mixed {
    global $config;
    $dir = $config['data_directory'];
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Speicherverzeichnis konnte nicht angelegt werden.');
    }
    $lock = fopen($dir . '/lock.php', 'c+b');
    if ($lock === false) throw new RuntimeException('Speicher nicht verfügbar.');
    try {
        if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) throw new RuntimeException('Speicher nicht verfügbar.');
        $file = $dir . '/state.php';
        $db = ['people' => [], 'proposals' => [], 'votes' => []];
        if (is_file($file)) {
            $raw = file_get_contents($file);
            if ($raw === false || !str_starts_with($raw, DATA_HEADER)) throw new RuntimeException('Daten nicht lesbar.');
            $db = json_decode(substr($raw, strlen(DATA_HEADER)), true, 512, JSON_THROW_ON_ERROR);
        }
        $result = $fn($db);
        if ($write) {
            $tmp = $dir . '/state-' . bin2hex(random_bytes(8)) . '.php';
            $encoded = DATA_HEADER . json_encode($db, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $written = file_put_contents($tmp, $encoded, LOCK_EX);
            if ($written !== strlen($encoded)) {
                @unlink($tmp);
                throw new RuntimeException('Speichern fehlgeschlagen.');
            }
            @chmod($tmp, 0600);
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('Speichern fehlgeschlagen.');
            }
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function requirePerson(array $db): string {
    $id = $_SESSION['person'] ?? '';
    if (!isset($db['people'][$id])) throw new DomainException('Bitte melde dich erneut an.');
    return $id;
}
function processPost(): void {
    global $config;
    if (!hash_equals($_SESSION['csrf'], input('csrf'))) throw new DomainException('Die Sitzung ist abgelaufen. Bitte versuche es erneut.');
    $action = input('action');
    if ($action === 'logout') {
        unset($_SESSION['person']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        flash('Du wurdest abgemeldet.');
        return;
    }
    if ($action === 'login') {
        $mode = input('mode');
        if (!in_array($mode, ['login','register'], true)) throw new DomainException('Bitte wähle eine Anmeldeart.');
        $name = clean(input('name'));
        $pin = input('pin');
        $code = input('access_code');
        if (length($name) < 2 || length($name) > 40 || !preg_match('/^[\p{L}\p{N} .\'-]+$/u', $name)) {
            throw new DomainException('Bitte gib einen Namen mit 2 bis 40 Zeichen ein.');
        }
        if (!preg_match('/^[0-9]{4,12}$/D', $pin)) throw new DomainException('Die persönliche PIN muss aus 4 bis 12 Ziffern bestehen.');
        if ($config['access_code'] !== '' && !hash_equals((string)$config['access_code'], $code)) {
            throw new DomainException('Der gemeinsame Einladungscode ist nicht korrekt.');
        }
        $attempts = array_values(array_filter($_SESSION['login_attempts'] ?? [], fn($t) => is_int($t) && $t > time()-300));
        if (count($attempts) >= 8) throw new DomainException('Zu viele Versuche. Bitte warte einige Minuten.');
        $attempts[] = time();
        $_SESSION['login_attempts'] = $attempts;
        $id = storage(function(array &$db) use ($name, $pin, $mode): string {
            foreach ($db['people'] as $id => $person) {
                if (canonical($person['name']) === canonical($name)) {
                    if ($mode === 'register') throw new DomainException('Dieser Name ist bereits vergeben. Melde dich mit deiner PIN an oder verwende einen eindeutigen Namen.');
                    if (!password_verify($pin, $person['pin_hash'])) throw new DomainException('Name oder PIN ist nicht korrekt.');
                    return $id;
                }
            }
            if ($mode === 'login') throw new DomainException('Name oder PIN ist nicht korrekt.');
            if (phase() === 'results') throw new DomainException('Die Abstimmung ist beendet. Neue Anmeldungen sind nicht mehr möglich.');
            if (count($db['people']) >= 200) throw new DomainException('Die maximale Teilnehmerzahl ist erreicht.');
            $id = bin2hex(random_bytes(16));
            $db['people'][$id] = ['name' => $name, 'pin_hash' => password_hash($pin, PASSWORD_DEFAULT)];
            return $id;
        }, true);
        session_regenerate_id(true);
        $_SESSION['person'] = $id;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        unset($_SESSION['login_attempts']);
        flash('Willkommen, ' . $name . '!');
        return;
    }
    if ($action === 'add') {
        $course = input('course');
        $title = clean(input('title'));
        $notes = clean(input('notes'));
        if (!isset(COURSES[$course])) throw new DomainException('Ungültiger Gang.');
        if (length($title) < 2 || length($title) > 100) throw new DomainException('Das Gericht muss 2 bis 100 Zeichen lang sein.');
        if (length($notes) > 240) throw new DomainException('Die Beschreibung darf höchstens 240 Zeichen haben.');
        storage(function(array &$db) use ($course,$title,$notes): void {
            $person = requirePerson($db);
            if (phase() !== 'proposals') throw new DomainException('Die Vorschlagsphase ist beendet.');
            if (count($db['proposals']) >= 300) throw new DomainException('Die maximale Vorschlagszahl ist erreicht.');
            foreach ($db['proposals'] as $item) {
                if ($item['course'] === $course && canonical($item['title']) === canonical($title)) {
                    throw new DomainException('Dieses Gericht wurde für diesen Gang bereits vorgeschlagen.');
                }
            }
            $id = bin2hex(random_bytes(12));
            $db['proposals'][$id] = ['course'=> $course, 'title'=>$title, 'notes'=>$notes, 'author'=>$person];
        }, true);
        flash('Dein Vorschlag wurde gespeichert.');
        return;
    }
    if ($action === 'delete') {
        $id = input('proposal_id');
        storage(function(array &$db) use ($id): void {
            $person = requirePerson($db);
            if (phase() !== 'proposals') throw new DomainException('Die Vorschlagsphase ist beendet.');
            if (!isset($db['proposals'][$id]) || $db['proposals'][$id]['author'] !== $person) throw new DomainException('Du kannst nur eigene Vorschläge entfernen.');
            unset($db['proposals'][$id]);
        }, true);
        flash('Dein Vorschlag wurde entfernt.');
        return;
    }
    if ($action === 'vote') {
        $choices = [];
        foreach (COURSES as $course => $label) $choices[$course] = input('vote_' . $course);
        storage(function(array &$db) use ($choices): void {
            $person = requirePerson($db);
            if (phase() !== 'voting') throw new DomainException('Die Abstimmungsphase ist nicht geöffnet.');
            foreach ($choices as $course => $id) {
                if ($id === '') continue;
                if (!isset($db['proposals'][$id]) || $db['proposals'][$id]['course'] !== $course) {
                    throw new DomainException('Ein ausgewählter Vorschlag ist ungültig. Bitte aktualisiere die Seite.');
                }
            }
            $db['votes'][$person] = $choices;
        }, true);
        flash('Deine Stimmen wurden gespeichert. Bis zum Ende kannst du deine Wahl ändern.');
        return;
    }
    throw new DomainException('Unbekannte Aktion.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        processPost();
    } catch (DomainException $e) {
        flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        error_log('Weihnachtsmenue: ' . $e->getMessage());
        flash('Das Speichern hat nicht funktioniert. Bitte versuche es später erneut.', 'error');
    }
    redirect();
}

try {
    $db = storage(fn(array &$db): array => $db);
} catch (Throwable $e) {
    error_log('Weihnachtsmenue: ' . $e->getMessage());
    http_response_code(503);
    exit('Die Abstimmung ist vorübergehend nicht verfügbar. Bitte prüfe die Schreibrechte des Datenverzeichnisses.');
}
$personId = $_SESSION['person'] ?? '';
$person = $db['people'][$personId] ?? null;
$current = phase();
$stage = [
    'proposals' => ['Vorschlagsphase', 'Sammelt eure Ideen für alle drei Gänge.', $proposalDeadline],
    'voting' => ['Abstimmungsphase', 'Wählt je Gang euren Favoriten.', $votingDeadline],
    'results' => ['Das Ergebnis steht fest', 'Hier seht ihr die Auswertung eurer Weihnachtsmenü-Wahl.', null],
][$current];
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$groups = array_fill_keys(array_keys(COURSES), []);
foreach ($db['proposals'] as $id => $proposal) $groups[$proposal['course']][$id] = $proposal;
$ownVotes = $db['votes'][$personId] ?? [];
$counts = array_fill_keys(array_keys($db['proposals']), 0);
$totals = array_fill_keys(array_keys(COURSES), 0);
foreach ($db['votes'] as $vote) {
    foreach ($vote as $course => $id) {
        if ($id !== '' && isset($counts[$id]) && $db['proposals'][$id]['course'] === $course) {
            $counts[$id]++;
            $totals[$course]++;
        }
    }
}
$deadline = $stage[2];
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="Gemeinsam unser Weihnachtsmenü wählen.">
<meta name="theme-color" content="#183c32">
<title>Weihnachtsmenü · Gemeinsam an einem Tisch</title>
<link rel="stylesheet" href="style.css">
<script src="app.js" defer></script>
</head>
<body>
<header class="hero">
  <div class="shell hero-inner">
    <div class="masthead">
      <span class="brand"><svg aria-hidden="true" width="31" height="31" viewBox="0 0 32 32" fill="none"><path d="M16 3 19.5 12.5 29 16 19.5 19.5 16 29 12.5 19.5 3 16 12.5 12.5Z" fill="currentColor"/><circle cx="16" cy="16" r="3" fill="#183c32"/></svg> Weihnachten 2026</span>
      <?php if ($person): ?><form method="post" class="logout"><?=token()?><input type="hidden" name="action" value="logout"><span><?=h($person['name'])?></span><button type="submit" class="button subtle">Abmelden</button></form><?php endif; ?>
    </div>
    <div class="hero-copy">
      <p class="eyebrow">Gemeinsam entscheiden</p>
      <h1>Unser<br class="mobile-break"> Weihnachtsmenü<span>.</span></h1>
      <p>Was kommt dieses Weihnachten auf den Tisch? Sammeln wir Ideen und wählen gemeinsam unsere Favoriten.</p>
    </div>
    <div class="phase-panel">
      <div>
        <span class="phase"><span class="dot"></span><?=h($stage[0])?></span>
        <p><?=h($stage[1])?></p>
      </div>
      <?php if ($deadline): ?>
      <div class="deadline" data-deadline="<?=h($deadline->getTimestamp())?>" data-server-time="<?=time()?>">
        <span>Endet am <?=h($deadline->format('d.m.'))?> um <?=h($deadline->format('H:i'))?> Uhr</span>
        <strong id="remaining" aria-live="off">MEZ</strong>
      </div>
      <?php endif; ?>
    </div>
  </div>
</header>
<main class="shell">
  <nav class="timeline" aria-label="Zeitplan der Abstimmung">
    <div class="step <?=$current === 'proposals' ? 'active' : 'complete'?>"><span class="step-circle"><?=$current === 'proposals' ? '1' : '✓'?></span><div><strong>Vorschläge</strong><small>Bis <?=h($proposalDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
    <div class="step <?=$current === 'voting' ? 'active' : ($current === 'results' ? 'complete' : '')?>"><span class="step-circle"><?=$current === 'results' ? '✓' : '2'?></span><div><strong>Abstimmen</strong><small>Bis <?=h($votingDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
    <div class="step <?=$current === 'results' ? 'active' : ''?>"><span class="step-circle">3</span><div><strong>Ergebnis</strong><small>Ab <?=h($votingDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
  </nav>

  <?php if ($notice): ?><div class="notice <?=h($notice['kind'])?>" role="status"><?=h($notice['message'])?></div><?php endif; ?>

  <?php if (!$person): ?>
    <section class="auth-card">
      <div class="auth-intro">
        <p class="eyebrow">Ein Platz am Tisch</p>
        <h2>Schön, dass du dabei bist!</h2>
        <p>Mel­de dich mit deinem Namen und deiner persönlichen PIN an. So bleiben deine Vorschläge und Stimmen dir zugeordnet – auch wenn du später von einem anderen Gerät teilnimmst.</p>
        <div class="auth-details"><span>3 Gänge</span><span>1 Stimme je Gang</span><span>Gemeinsames Ergebnis</span></div>
      </div>
      <form method="post" class="auth-form">
        <?=token()?><input type="hidden" name="action" value="login">
        <label for="name">Dein Name</label><input id="name" name="name" autocomplete="username" placeholder="Vorname" maxlength="40" required>
        <label for="pin">Persönliche PIN</label><input type="password" id="pin" name="pin" autocomplete="current-password" inputmode="numeric" pattern="[0-9]{4,12}" minlength="4" maxlength="12" placeholder="4–12 Ziffern" required>
        <?php if ($config['access_code'] !== ''): ?><label for="access-code">Gemeinsamer Einladungscode</label><input type="password" id="access-code" name="access_code" autocomplete="off" required><?php endif; ?>
        <button class="button primary wide" name="mode" value="login">Anmelden</button>
        <?php if ($current !== 'results'): ?><button class="button outline wide" name="mode" value="register">Erstmals teilnehmen</button><small>Beim ersten Mal wählst du selbst eine PIN. Merk sie dir für die Abstimmung.</small><?php endif; ?>
      </form>
    </section>
  <?php else: ?>
    <section class="section-title">
      <div><h2><?=$current === 'proposals' ? 'Eure Menüideen' : ($current === 'voting' ? 'Deine Favoriten' : 'Unser Wahlergebnis')?></h2>
      <p><?=$current === 'proposals' ? 'Du kannst mehrere Gerichte für jeden Gang vorschlagen.' : ($current === 'voting' ? 'Wähle einen Vorschlag pro Gang und speichere deine Stimmen.' : 'Die Vorschläge mit den meisten Stimmen gewinnen je Gang.')?></p></div>
      <span class="counter"><?=count($db['proposals'])?> Vorschlag<?=count($db['proposals']) === 1 ? '' : 'e'?></span>
    </section>
    <?php if ($current === 'voting'): ?><form method="post" id="ballot"><?=token()?><input type="hidden" name="action" value="vote"><?php endif; ?>
    <div class="course-grid">
    <?php foreach (COURSES as $course => [$label, $tagline]): 
      $items = $groups[$course];
      $max = $items ? max(array_map(fn($id) => $counts[$id], array_keys($items))) : 0;
      if ($current === 'results') uksort($items, fn($a,$b) => $counts[$b] <=> $counts[$a] ?: strcmp($items[$a]['title'], $items[$b]['title']));
      $winners = array_filter(array_keys($items), fn($id) => $max > 0 && $counts[$id] === $max);
    ?>
    <article class="course-card">
      <header class="course-heading">
        <span class="course-icon" aria-hidden="true">
        <?php if ($course === 'starter'): ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 18h30c0 10-6 15-15 15S5 28 5 18Z"/><path d="M10 15c2-3-1-4 1-7m8 7c2-3-1-4 1-7m8 7c2-3-1-4 1-7M15 35h10"/></svg>
        <?php elseif ($course === 'main'): ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="20" cy="20" r="11"/><circle cx="20" cy="20" r="7"/><path d="M4 5v11m3-11v11m3-11v11M4 14c0 3 6 3 6 0M7 17v18m27-30c-4 6-4 12 0 14v16m0-30v14"/></svg>
        <?php else: ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 16 19 8l16 8-16 7L5 16Zm0 0v13l14 7 16-8V16M19 23v13M5 23l14 7 16-8M19 8V5m0 0c-3-1-3-3 0-5"/></svg><?php endif; ?>
        </span>
        <div><h3><?=h($label)?></h3><p><?=h($tagline)?></p></div>
      </header>
      <div class="course-body">
      <?php if (!$items): ?><p class="empty"><?=$current === 'proposals' ? 'Noch keine Ideen – mach den ersten Vorschlag!' : 'Es wurde kein Vorschlag eingereicht.'?></p><?php endif; ?>
      <?php if ($current === 'results' && $items): ?>
        <div class="winner">
          <span><?=count($winners) > 1 ? 'Gleichstand' : (count($winners) === 1 ? 'Gewinner' : 'Keine Stimmen')?></span>
          <?php foreach ($winners as $id): ?><strong><?=h($items[$id]['title'])?></strong><?php endforeach; ?>
          <?php if (!$winners): ?><p>Für diesen Gang wurde keine Stimme abgegeben.</p><?php endif; ?>
        </div>
      <?php endif; ?>
      <?php foreach ($items as $id => $item): ?>
        <?php if ($current === 'proposals'): ?>
          <div class="proposal"><div><strong><?=h($item['title'])?></strong><?php if ($item['notes'] !== ''): ?><p><?=h($item['notes'])?></p><?php endif; ?><small>Von <?=h($db['people'][$item['author']]['name'] ?? 'Unbekannt')?></small></div>
          <?php if ($item['author'] === $personId): ?><form method="post" class="delete-form"><?=token()?><input type="hidden" name="action" value="delete"><input type="hidden" name="proposal_id" value="<?=h($id)?>"><button type="submit" class="delete" aria-label="Vorschlag <?=h($item['title'])?> entfernen" title="Entfernen">×</button></form><?php endif; ?></div>
        <?php elseif ($current === 'voting'): ?>
          <label class="choice"><input type="radio" name="vote_<?=h($course)?>" value="<?=h($id)?>" <?=($ownVotes[$course] ?? '') === $id ? 'checked' : ''?>><span><strong><?=h($item['title'])?></strong><?php if ($item['notes'] !== ''): ?><small><?=h($item['notes'])?></small><?php endif; ?></span></label>
        <?php else: $percent = $totals[$course] ? (int)round($counts[$id]*100/$totals[$course]) : 0; ?>
          <div class="result-line"><div><strong><?=h($item['title'])?></strong><small><?=$counts[$id]?> Stimme<?=$counts[$id] === 1 ? '' : 'n'?> · <?=$percent?> %</small></div><progress value="<?=$counts[$id]?>" max="<?=max(1,$totals[$course])?>"><?=$percent?> %</progress></div>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if ($current === 'proposals'): ?>
        <form class="add-form" method="post">
          <?=token()?><input type="hidden" name="action" value="add"><input type="hidden" name="course" value="<?=h($course)?>">
          <label for="<?=h($course)?>-title">Dein Vorschlag</label><input id="<?=h($course)?>-title" name="title" maxlength="100" required placeholder="Name des Gerichts">
          <label for="<?=h($course)?>-notes">Notiz <small>(optional)</small></label><textarea id="<?=h($course)?>-notes" name="notes" maxlength="240" rows="2" placeholder="Zum Beispiel vegan, Zutaten oder Beilage"></textarea>
          <button type="submit" class="button primary wide">Vorschlag hinzufügen</button>
        </form>
      <?php elseif ($current === 'voting'): ?>
        <label class="choice abstain"><input type="radio" name="vote_<?=h($course)?>" value="" <?=empty($ownVotes[$course]) ? 'checked' : ''?>> <span>Keine Stimme</span></label>
      <?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
    </div>
    <?php if ($current === 'voting'): ?>
      <div class="save-panel"><div><strong><?=isset($db['votes'][$personId]) ? 'Deine Stimmen sind bereits gespeichert.' : 'Noch nicht abgestimmt.'?></strong><p>Du kannst deine Auswahl bis zum Ende der Abstimmung ändern. Die Ergebnisse sind erst danach sichtbar.</p></div><button class="button primary" type="submit">Stimmen speichern</button></div>
      </form>
    <?php endif; ?>
    <?php if ($current === 'results'): ?><p class="result-footer">Bei Gleichstand entscheidet ihr gemeinsam. Abgestimmt haben <?=count(array_filter($db['votes'], fn($vote) => count(array_filter($vote, fn($id) => $id !== '')) > 0))?> Personen.</p><?php endif; ?>
  <?php endif; ?>
</main>
<footer class="shell footer"><span>Unser Weihnachtsmenü 2026</span><span>Alle Fristen in deutscher Ortszeit</span></footer>
</body>
</html>
