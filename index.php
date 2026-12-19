<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
$config = require __DIR__ . '/config.example.php';
if (is_file(__DIR__ . '/config.php')) {
    $config = array_replace($config, require __DIR__ . '/config.php');
}
const COURSES = [
    'starter' => 'Vorspeise',
    'main' => 'Hauptgericht',
    'sides' => 'Beilagen',
    'dessert' => 'Nachtisch',
];
const SIDE_VOTE_LIMIT = 2;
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
// Bestehende Stimmen bleiben lesbar: normale Gänge speichern eine ID,
// Beilagen speichern eine Liste von bis zu zwei verschiedenen IDs.
function selectedIds(mixed $value): array {
    $values = is_array($value) ? $value : [$value];
    return array_values(array_unique(array_filter($values, fn($id) => is_string($id) && $id !== '')));
}
function resultSelection(array $rankedIds, array $counts, int $limit): array {
    $positive = array_values(array_filter($rankedIds, fn($id) => ($counts[$id] ?? 0) > 0));
    if (count($positive) <= $limit) return [$positive, [], 0];
    $cutoff = $counts[$positive[$limit - 1]];
    $above = array_values(array_filter($positive, fn($id) => $counts[$id] > $cutoff));
    $equal = array_values(array_filter($positive, fn($id) => $counts[$id] === $cutoff));
    $slots = $limit - count($above);
    if (count($equal) <= $slots) return [array_merge($above, $equal), [], 0];
    return [$above, $equal, $slots];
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
    if (!isset($db['people'][$id])) throw new DomainException('Melde dich bitte noch einmal mit deinem Namen und deiner PIN an.');
    return $id;
}
function processPost(): void {
    if (!hash_equals($_SESSION['csrf'], input('csrf'))) throw new DomainException('Deine Sitzung ist abgelaufen. Probier es bitte noch einmal.');
    $action = input('action');
    if ($action === 'logout') {
        unset($_SESSION['person']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        flash('Du bist abgemeldet.');
        return;
    }
    if ($action === 'login') {
        $name = clean(input('name'));
        $pin = input('pin');
        if (length($name) < 2 || length($name) > 40 || !preg_match('/^[\p{L}\p{N} .\'-]+$/u', $name)) {
            throw new DomainException('Gib bitte einen Namen mit 2 bis 40 Zeichen ein.');
        }
        if (!preg_match('/^[0-9]{4,12}$/D', $pin)) throw new DomainException('Wähle bitte eine PIN mit 4 bis 12 Ziffern.');
        $attempts = array_values(array_filter($_SESSION['login_attempts'] ?? [], fn($t) => is_int($t) && $t > time()-300));
        if (count($attempts) >= 8) throw new DomainException('Zu viele Versuche. Warte bitte ein paar Minuten.');
        $attempts[] = time();
        $_SESSION['login_attempts'] = $attempts;
        [$id, $registered] = storage(function(array &$db) use ($name, $pin): array {
            foreach ($db['people'] as $id => $person) {
                if (canonical($person['name']) === canonical($name)) {
                    if (!password_verify($pin, $person['pin_hash'])) throw new DomainException('Der Name ist schon vergeben. Nutze bitte deine bisherige PIN. Falls jemand anders denselben Namen hat, ergänze deinen Nachnamen.');
                    return [$id, false];
                }
            }
            if (phase() === 'results') throw new DomainException('Die Abstimmung ist schon vorbei. Falls du mitgemacht hast, nutze bitte deinen bisherigen Namen und deine PIN.');
            if (count($db['people']) >= 200) throw new DomainException('Alle 200 Plätze sind schon vergeben.');
            $id = bin2hex(random_bytes(16));
            $db['people'][$id] = ['name' => $name, 'pin_hash' => password_hash($pin, PASSWORD_DEFAULT)];
            return [$id, true];
        }, true);
        session_regenerate_id(true);
        $_SESSION['person'] = $id;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        unset($_SESSION['login_attempts']);
        flash($registered ? 'Hallo, ' . $name . '!' : 'Hallo, ' . $name . '!');
        return;
    }
    if ($action === 'add') {
        $course = input('course');
        $title = clean(input('title'));
        $notes = clean(input('notes'));
        if (!isset(COURSES[$course])) throw new DomainException('Bitte wähle eine Kategorie aus.');
        if (length($title) < 2 || length($title) > 100) throw new DomainException('Gib deinem Gericht bitte einen Namen mit 2 bis 100 Zeichen.');
        if (length($notes) > 240) throw new DomainException('Deine Notiz ist etwas zu lang (maximal 240 Zeichen).');
        storage(function(array &$db) use ($course,$title,$notes): void {
            $person = requirePerson($db);
            if (phase() !== 'proposals') throw new DomainException('Die Zeit für neue Ideen ist vorbei.');
            if (count($db['proposals']) >= 300) throw new DomainException('Wir haben schon 300 Ideen gesammelt.');
            foreach ($db['proposals'] as $item) {
                if ($item['course'] === $course && canonical($item['title']) === canonical($title)) {
                    throw new DomainException('Das Gericht steht schon auf der Liste.');
                }
            }
            $id = bin2hex(random_bytes(12));
            $db['proposals'][$id] = ['course'=> $course, 'title'=>$title, 'notes'=>$notes, 'author'=>$person];
        }, true);
        flash('Deine Idee ist gespeichert.');
        return;
    }
    if ($action === 'delete') {
        $id = input('proposal_id');
        storage(function(array &$db) use ($id): void {
            $person = requirePerson($db);
            if (phase() !== 'proposals') throw new DomainException('Die Zeit für neue Ideen ist vorbei.');
            if (!isset($db['proposals'][$id]) || $db['proposals'][$id]['author'] !== $person) throw new DomainException('Du kannst nur deine eigenen Ideen von der Liste nehmen.');
            unset($db['proposals'][$id]);
        }, true);
        flash('Deine Idee ist gelöscht.');
        return;
    }
    if ($action === 'vote') {
        $choices = [];
        foreach (COURSES as $course => $label) {
            if ($course !== 'sides') $choices[$course] = input('vote_' . $course);
        }
        $sideChoices = $_POST['vote_sides'] ?? [];
        if (!is_array($sideChoices) || count($sideChoices) > SIDE_VOTE_LIMIT ||
            count(selectedIds($sideChoices)) !== count($sideChoices)) {
            throw new DomainException('Bitte wähle höchstens zwei verschiedene Beilagen.');
        }
        $choices['sides'] = selectedIds($sideChoices);
        storage(function(array &$db) use ($choices): void {
            $person = requirePerson($db);
            if (phase() !== 'voting') throw new DomainException('Du kannst gerade nicht abstimmen. Schau bitte auf die Zeiten oben.');
            foreach ($choices as $course => $value) {
                foreach (selectedIds($value) as $id) {
                    if (!isset($db['proposals'][$id]) || $db['proposals'][$id]['course'] !== $course) {
                        throw new DomainException('Eine deiner ausgewählten Ideen ist nicht verfügbar. Lade bitte die Seite neu.');
                    }
                }
            }
            $db['votes'][$person] = $choices;
        }, true);
        flash('Deine Wahl ist gespeichert. Du kannst sie bis zum Ende ändern.');
        return;
    }
    throw new DomainException('Das hat leider nicht geklappt. Versuch es bitte noch einmal.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        processPost();
    } catch (DomainException $e) {
        flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        error_log('Weihnachtsmenue: ' . $e->getMessage());
        flash('Das Speichern hat leider nicht geklappt. Versuch es bitte später noch einmal.', 'error');
    }
    redirect();
}

try {
    $db = storage(fn(array &$db): array => $db);
} catch (Throwable $e) {
    error_log('Weihnachtsmenue: ' . $e->getMessage());
    http_response_code(503);
    exit('Die Menü-Abstimmung ist gerade nicht erreichbar. Probier es bitte später noch einmal. Falls das Problem bleibt, prüfe bitte die Schreibrechte des Datenverzeichnisses.');
}
$personId = $_SESSION['person'] ?? '';
$person = $db['people'][$personId] ?? null;
$current = phase();
$stage = [
    'proposals' => ['Ideen sammeln', '', $proposalDeadline],
    'voting' => ['Jetzt abstimmen', '', $votingDeadline],
    'results' => ['Das Ergebnis steht fest', '', null],
][$current];
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$groups = array_fill_keys(array_keys(COURSES), []);
foreach ($db['proposals'] as $id => $proposal) $groups[$proposal['course']][$id] = $proposal;
$ownVotes = $db['votes'][$personId] ?? [];
$counts = array_fill_keys(array_keys($db['proposals']), 0);
$totals = array_fill_keys(array_keys(COURSES), 0);
$participating = 0;
foreach ($db['votes'] as $vote) {
    $hasVote = false;
    foreach (COURSES as $course => $label) {
        $limit = $course === 'sides' ? SIDE_VOTE_LIMIT : 1;
        foreach (array_slice(selectedIds($vote[$course] ?? ''), 0, $limit) as $id) {
            if (isset($counts[$id]) && $db['proposals'][$id]['course'] === $course) {
                $counts[$id]++;
                $totals[$course]++;
                $hasVote = true;
            }
        }
    }
    if ($hasVote) $participating++;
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
<link rel="stylesheet" href="style.css?v=20261219-beilagen">
<script src="app.js?v=20261219-beilagen" defer></script>
</head>
<body>
<header class="hero">
  <div class="shell hero-inner">
    <div class="masthead">
      <span class="brand"><svg aria-hidden="true" width="31" height="31" viewBox="0 0 32 32" fill="none"><path d="M16 3 19.5 12.5 29 16 19.5 19.5 16 29 12.5 19.5 3 16 12.5 12.5Z" fill="currentColor"/><circle cx="16" cy="16" r="3" fill="#183c32"/></svg> Weihnachten 2026</span>
      <?php if ($person): ?><form method="post" class="logout"><?=token()?><input type="hidden" name="action" value="logout"><span><?=h($person['name'])?></span><button type="submit" class="button subtle">Abmelden</button></form><?php endif; ?>
    </div>
    <div class="hero-copy">
      <h1>Unser<br class="mobile-break"> Weihnachtsmenü<span>.</span></h1>
      <p>Was würdet ihr gerne zu Weihnachten essen?</p>
    </div>
    <div class="phase-panel">
      <div>
        <span class="phase"><span class="dot"></span><?=h($stage[0])?></span>
        <?php if ($stage[1] !== ''): ?><p><?=h($stage[1])?></p><?php endif; ?>
      </div>
      <?php if ($deadline): ?>
      <div class="deadline" data-deadline="<?=h($deadline->getTimestamp())?>" data-server-time="<?=time()?>">
        <span>Zeit bis <?=h($deadline->format('d.m.'))?> um <?=h($deadline->format('H:i'))?> Uhr</span>
        <strong id="remaining" aria-live="off">MEZ</strong>
      </div>
      <?php endif; ?>
    </div>
  </div>
</header>
<main class="shell">
  <nav class="timeline" aria-label="Zeitplan der Abstimmung">
    <div class="step <?=$current === 'proposals' ? 'active' : 'complete'?>"><span class="step-circle"><?=$current === 'proposals' ? '1' : '✓'?></span><div><strong>Ideen sammeln</strong><small>Bis <?=h($proposalDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
    <div class="step <?=$current === 'voting' ? 'active' : ($current === 'results' ? 'complete' : '')?>"><span class="step-circle"><?=$current === 'results' ? '✓' : '2'?></span><div><strong>Abstimmen</strong><small>Bis <?=h($votingDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
    <div class="step <?=$current === 'results' ? 'active' : ''?>"><span class="step-circle">3</span><div><strong>Ergebnis</strong><small>Ab <?=h($votingDeadline->format('d.m. · H:i'))?> Uhr</small></div></div>
  </nav>

  <?php if ($notice): ?><div class="notice <?=h($notice['kind'])?>" role="status"><?=h($notice['message'])?></div><?php endif; ?>

  <?php if (!$person): ?>
    <section class="auth-card">
      <div class="auth-intro">
        <h2>Mitmachen</h2>
        <p><?= $current === 'results' ? 'Mit deinem Namen und deiner PIN kannst du das Ergebnis ansehen.' : 'Gib deinen Namen ein und such dir eine PIN aus. Beim nächsten Mal nutzt du wieder dieselben Daten.' ?></p>
      </div>
      <form method="post" class="auth-form">
        <?=token()?><input type="hidden" name="action" value="login">
        <label for="name">Dein Name</label><input id="name" name="name" autocomplete="username" placeholder="Dein Vorname" minlength="2" maxlength="40" required>
        <label for="pin">Deine PIN</label><input type="password" id="pin" name="pin" autocomplete="current-password" inputmode="numeric" pattern="[0-9]{4,12}" minlength="4" maxlength="12" placeholder="4–12 Ziffern" required>
        <button class="button primary wide" type="submit"><?=$current === 'results' ? 'Ergebnis ansehen' : 'Mitmachen'?></button>
        <?php if ($current !== 'results'): ?><small>Merk dir deine PIN für die Abstimmung.</small><?php endif; ?>
      </form>
    </section>
  <?php else: ?>
    <section class="section-title">
      <div><h2><?=$current === 'proposals' ? 'Schreib auf, was du gerne essen würdest.' : ($current === 'voting' ? 'Deine Favoriten' : 'Unsere Lieblingsgerichte')?></h2>
      <p><?=$current === 'proposals' ? 'Du kannst auch mehrere Ideen pro Gang hinzufügen.' : ($current === 'voting' ? 'Wähle je Gang deinen Favoriten und bis zu zwei Beilagen.' : 'Hier seht ihr, was die meisten Stimmen bekommen hat.')?></p></div>
      <span class="counter"><?=count($db['proposals'])?> Vorschlag<?=count($db['proposals']) === 1 ? '' : 'e'?></span>
    </section>
    <?php if ($current === 'voting'): ?><form method="post" id="ballot"><?=token()?><input type="hidden" name="action" value="vote"><?php endif; ?>
    <div class="course-grid">
    <?php foreach (COURSES as $course => $label): 
      $items = $groups[$course];
      $voteLimit = $course === 'sides' ? SIDE_VOTE_LIMIT : 1;
      if ($current === 'results') uksort($items, fn($a,$b) => $counts[$b] <=> $counts[$a] ?: strcmp($items[$a]['title'], $items[$b]['title']));
      [$winners, $tied, $openSlots] = $current === 'results'
          ? resultSelection(array_keys($items), $counts, $voteLimit) : [[], [], 0];
    ?>
    <article class="course-card">
      <header class="course-heading">
        <span class="course-icon" aria-hidden="true">
        <?php if ($course === 'starter'): ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 18h30c0 10-6 15-15 15S5 28 5 18Z"/><path d="M10 15c2-3-1-4 1-7m8 7c2-3-1-4 1-7m8 7c2-3-1-4 1-7M15 35h10"/></svg>
        <?php elseif ($course === 'main'): ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="20" cy="20" r="11"/><circle cx="20" cy="20" r="7"/><path d="M4 5v11m3-11v11m3-11v11M4 14c0 3 6 3 6 0M7 17v18m27-30c-4 6-4 12 0 14v16m0-30v14"/></svg>
        <?php elseif ($course === 'sides'): ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 21h30c-1 8-6 13-15 13S6 29 5 21ZM13 35h14M11 18c1-5 5-7 9-5 3-5 9-4 12 1M20 13c-2-5 0-8 7-9-1 5-3 8-7 9Z"/></svg>
        <?php else: ?><svg width="35" height="35" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 16 19 8l16 8-16 7L5 16Zm0 0v13l14 7 16-8V16M19 23v13M5 23l14 7 16-8M19 8V5m0 0c-3-1-3-3 0-5"/></svg><?php endif; ?>
        </span>
        <div><h3><?=h($label)?></h3><?php if ($course === 'sides'): ?><p>Hauptgericht</p><?php endif; ?><?php if ($course === 'sides' && $current === 'voting'): ?><p id="side-choice-count" aria-live="polite"><?=count(selectedIds($ownVotes['sides'] ?? []))?> von <?=SIDE_VOTE_LIMIT?> gewählt</p><?php endif; ?></div>
      </header>
      <div class="course-body">
      <?php if (!$items && $current !== 'proposals'): ?><p class="empty"><?=$course === 'sides' ? 'Keine Beilagen vorgeschlagen.' : 'Keine Vorschläge für diesen Gang.'?></p><?php endif; ?>
      <?php if ($current === 'results' && $items): ?>
        <div class="winner">
          <?php if ($winners): ?>
            <span><?=$course === 'sides' ? (count($winners) > 1 ? 'Unsere Beilagen' : 'Unsere Beilage') : 'Unser Favorit'?></span>
            <?php foreach ($winners as $id): ?><strong><?=h($items[$id]['title'])?></strong><?php endforeach; ?>
          <?php endif; ?>
          <?php if ($tied): ?>
            <span><?=$course === 'sides' ? 'Gleichstand um ' . $openSlots . ($openSlots === 1 ? ' Platz' : ' Plätze') : 'Gleichstand'?></span>
            <?php foreach ($tied as $id): ?><strong><?=h($items[$id]['title'])?></strong><?php endforeach; ?>
          <?php endif; ?>
          <?php if (!$winners && !$tied): ?><span>Keine Stimmen</span><p>Hier hat niemand abgestimmt.</p><?php endif; ?>
        </div>
      <?php endif; ?>
      <?php foreach ($items as $id => $item): ?>
        <?php if ($current === 'proposals'): ?>
          <div class="proposal"><div><strong><?=h($item['title'])?></strong><?php if ($item['notes'] !== ''): ?><p><?=h($item['notes'])?></p><?php endif; ?><small>Von <?=h($db['people'][$item['author']]['name'] ?? 'Unbekannt')?></small></div>
          <?php if ($item['author'] === $personId): ?><form method="post" class="delete-form"><?=token()?><input type="hidden" name="action" value="delete"><input type="hidden" name="proposal_id" value="<?=h($id)?>"><button type="submit" class="delete" aria-label="Vorschlag <?=h($item['title'])?> entfernen" title="Entfernen">×</button></form><?php endif; ?></div>
        <?php elseif ($current === 'voting'): ?>
          <label class="choice"><?php if ($course === 'sides'): ?><input type="checkbox" name="vote_sides[]" value="<?=h($id)?>" <?=in_array($id, selectedIds($ownVotes['sides'] ?? []), true) ? 'checked' : ''?>><?php else: ?><input type="radio" name="vote_<?=h($course)?>" value="<?=h($id)?>" <?=($ownVotes[$course] ?? '') === $id ? 'checked' : ''?>><?php endif; ?><span><strong><?=h($item['title'])?></strong><?php if ($item['notes'] !== ''): ?><small><?=h($item['notes'])?></small><?php endif; ?></span></label>
        <?php else: $percent = $totals[$course] ? (int)round($counts[$id]*100/$totals[$course]) : 0; ?>
          <div class="result-line"><div><strong><?=h($item['title'])?></strong><small><?=$counts[$id]?> Stimme<?=$counts[$id] === 1 ? '' : 'n'?> · <?=$percent?> %</small></div><progress value="<?=$counts[$id]?>" max="<?=max(1,$totals[$course])?>"><?=$percent?> %</progress></div>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if ($current === 'proposals'): ?>
        <form class="add-form" method="post">
          <?=token()?><input type="hidden" name="action" value="add"><input type="hidden" name="course" value="<?=h($course)?>">
          <label for="<?=h($course)?>-title">Deine Idee</label><input id="<?=h($course)?>-title" name="title" maxlength="100" required placeholder="<?=$course === 'sides' ? 'Beilage' : 'Gericht'?>">
          <label for="<?=h($course)?>-notes">Notiz <small>(optional)</small></label><textarea id="<?=h($course)?>-notes" name="notes" maxlength="240" rows="2" placeholder="Z. B. vegan oder Zutaten"></textarea>
          <button type="submit" class="button primary wide">Idee hinzufügen</button>
        </form>
      <?php elseif ($current === 'voting' && $course !== 'sides'): ?>
        <label class="choice abstain"><input type="radio" name="vote_<?=h($course)?>" value="" <?=empty($ownVotes[$course]) ? 'checked' : ''?>> <span>Keine Stimme</span></label>
      <?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
    </div>
    <?php if ($current === 'voting'): ?>
      <div class="save-panel"><div><strong><?=isset($db['votes'][$personId]) ? 'Deine Wahl ist gespeichert.' : 'Noch nicht abgestimmt'?></strong><p>Du kannst deine Wahl bis zum Ende ändern. Danach sehen wir das Ergebnis.</p></div><button class="button primary" type="submit">Meine Wahl speichern</button></div>
      </form>
    <?php endif; ?>
    <?php if ($current === 'results'): ?><p class="result-footer">Bei Gleichstand entscheiden wir gemeinsam. Mitgemacht haben <?=$participating?> <?=$participating === 1 ? 'Person' : 'Personen'?>.</p><?php endif; ?>
  <?php endif; ?>
</main>
<footer class="shell footer"><span>Unser Weihnachtsmenü 2026</span><span>Alle Zeiten nach deutscher Ortszeit</span></footer>
</body>
</html>
