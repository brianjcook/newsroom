<?php

declare(strict_types=1);

$root = file_exists(__DIR__ . '/../bootstrap.php') ? __DIR__ . '/..' : __DIR__;
require_once $root . '/bootstrap.php';
require_once $root . '/lib/content.php';

newsroom_publication_require_publisher();
if (empty($_SESSION['correction_csrf'])) {
    $_SESSION['correction_csrf'] = bin2hex(random_bytes(32));
}
$posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($posted && !hash_equals($_SESSION['correction_csrf'], is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '')) {
    http_response_code(403);
    exit('This correction could not be verified. Reload the form.');
}
$fields = $posted ? $_POST : $_GET;
$field = static function (string $key) use ($fields): string {
    return is_string($fields[$key] ?? null) ? trim($fields[$key]) : '';
};
$h = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$kind = $field('kind') ?: 'meeting_location';
$selector = $field('selector');
$error = '';
$snapshot = null;
try {
    newsroom_publication_schema();
    $db = newsroom_db();
    newsroom_correction_schema($db);
    if ($posted) {
        newsroom_correction_record($db, $kind, $selector, $field('version'), $field('old'), $field('new'),
            $field('evidence'), $field('note'), (string) newsroom_config()['editorial_auth']['user']);
        header('Location: /editorial-corrections.php?' . http_build_query(['kind' => $kind, 'selector' => $selector, 'saved' => '1']), true, 303);
        exit;
    }
    $snapshot = $selector !== '' ? newsroom_correction_snapshot($db, $kind, $selector) : null;
    if ($selector !== '' && !$snapshot) {
        http_response_code(404);
        $error = 'No eligible public item with a matching Town of Wareham source. Publisher-reviewed stories must be handled through the review queue.';
    }
} catch (PDOException $exception) {
    error_log('Newsroom correction storage request failed.');
    http_response_code(503);
    $error = 'Correction storage is unavailable.';
} catch (RuntimeException | InvalidArgumentException $exception) {
    http_response_code(409);
    $error = $exception->getMessage();
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Corrections | Wareham Times News Desk</title>
<link rel="stylesheet" href="/assets/styles.css">
<style>
.correction-desk{max-width:50rem;margin:2rem auto;padding:0 1rem}.correction-desk label{display:block;margin:1rem 0}
.correction-desk input,.correction-desk select,.correction-desk textarea{display:block;width:100%;box-sizing:border-box;padding:.5rem}
.correction-desk button{padding:.55rem}.correction-desk dd{overflow-wrap:anywhere}
</style>
</head>
<body><main class="correction-desk">
<p><a href="/desk">News Desk</a> · <a href="/editorial-reviews.php">Publisher review</a></p>
<h1>Meeting corrections</h1>
<p>Correct a venue or remote-attendance link from the official agenda. This does not edit source records, publish held material, or override a decision in Publisher review.</p>
<?php if ($error !== ''): ?><p role="alert"><?= $h($error) ?></p><?php endif; ?>
<?php if (!$posted && $field('saved') === '1' && $snapshot): ?><p role="status">Correction saved. Verify the public item before closing the issue.</p><?php endif; ?>
<form method="get">
<label>Type<select name="kind">
<option value="meeting_location"<?= $kind === 'meeting_location' ? ' selected' : '' ?>>Meeting location (use published preview slug)</option>
<option value="event_zoom"<?= $kind === 'event_zoom' ? ' selected' : '' ?>>Zoom link (use official community event ID)</option>
</select></label>
<label>Story slug or event ID<input name="selector" value="<?= $h($selector) ?>" maxlength="200" required></label>
<button>Find item</button>
</form>
<?php if ($snapshot): ?>
<h2><?= $h((string) $snapshot['title']) ?></h2>
<p><a href="<?= $h($snapshot['target']['source_url']) ?>" rel="noopener noreferrer">Open the linked public record</a></p>
<dl><dt>Current source text</dt><dd><?= $h($snapshot['value']) ?></dd></dl>
<?php if ($snapshot['active']): ?><p>Latest correction: <?= $h($snapshot['active']['new_value']) ?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= $h($_SESSION['correction_csrf']) ?>">
<input type="hidden" name="kind" value="<?= $h($kind) ?>">
<input type="hidden" name="selector" value="<?= $h($selector) ?>">
<input type="hidden" name="version" value="<?= $h($snapshot['version']) ?>">
<label>Incorrect value as it appears in the source text<input name="old" value="<?= $h($kind === 'meeting_location' ? $snapshot['value'] : ($snapshot['active']['old_value'] ?? '')) ?>" maxlength="512" required></label>
<label>Replacement<input name="new" maxlength="512" required></label>
<label>Official agenda PDF URL<input type="url" name="evidence" maxlength="1024" value="<?= $h($kind === 'meeting_location' ? $snapshot['target']['source_url'] : ($snapshot['active']['evidence_url'] ?? '')) ?>" required></label>
<label>Public correction note<textarea name="note" rows="3" maxlength="512" required></textarea></label>
<button type="submit">Save verified correction</button>
</form>
<?php if ($snapshot['entries']): ?>
<h2>Desk history</h2><ol>
<?php foreach ($snapshot['entries'] as $entry): ?>
<li><?= $h($entry['created_at']) ?> · <?= $h($entry['actor']) ?> · <?= $h($entry['old_value']) ?> → <?= $h($entry['new_value']) ?><br><?= $h($entry['note']) ?></li>
<?php endforeach; ?>
</ol>
<?php endif; endif; ?>
</main></body></html>
