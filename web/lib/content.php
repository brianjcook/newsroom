<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/publication.php';
require_once __DIR__ . '/corrections.php';

// Held or withdrawn copy must not remain in newly cached public responses.
if (!headers_sent()) { header('Cache-Control: no-store, max-age=0'); }

function newsroom_body_signal(?string $bodyName): array
{
    $name = newsroom_public_body_name((string) $bodyName);
    $palette = [
        ['bg' => '#eadfd1', 'fg' => '#53341d', 'border' => '#b17e45'],
        ['bg' => '#dbe7dc', 'fg' => '#214433', 'border' => '#5b8f73'],
        ['bg' => '#dfe3f1', 'fg' => '#283457', 'border' => '#6d7fba'],
        ['bg' => '#efe0df', 'fg' => '#5a2a28', 'border' => '#bd766d'],
        ['bg' => '#e7e0f0', 'fg' => '#47305c', 'border' => '#8c6bb0'],
        ['bg' => '#f0e8d7', 'fg' => '#5f4420', 'border' => '#c39748'],
        ['bg' => '#dae9ea', 'fg' => '#1f4850', 'border' => '#5c98a0'],
        ['bg' => '#ece2d4', 'fg' => '#5f3825', 'border' => '#c48b62'],
        ['bg' => '#e1e9d9', 'fg' => '#3c5327', 'border' => '#7e9d57'],
        ['bg' => '#e8dde8', 'fg' => '#5a355a', 'border' => '#9c6b9d'],
    ];

    if ($name === '') {
        return [
            'name' => 'Town Meeting',
            'slug' => 'town-meeting',
            'bg' => '#ece4d8',
            'fg' => '#47362b',
            'border' => '#a98767',
        ];
    }

    $index = abs(crc32(strtolower($name))) % count($palette);
    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
    $slug = trim((string) $slug, '-');

    return array_merge(
        [
            'name' => $name,
            'slug' => $slug !== '' ? $slug : 'body',
        ],
        $palette[$index]
    );
}

function newsroom_parse_json($value): array
{
    if (is_array($value)) {
        return $value;
    }

    if (!is_string($value) || $value === '') {
        return [];
    }

    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
}

function newsroom_signal_summary($value): string
{
    $signals = newsroom_sorted_signals($value);
    if (!$signals) {
        return '';
    }

    $parts = [];
    foreach (array_slice($signals, 0, 4) as $signal) {
        if (!is_array($signal)) {
            continue;
        }
        $reason = trim((string) ($signal['reason'] ?? ''));
        $weight = (int) ($signal['weight'] ?? 0);
        if ($reason === '') {
            continue;
        }
        $parts[] = sprintf('%s (%+d)', $reason, $weight);
    }

    return implode('; ', $parts);
}

function newsroom_sorted_signals($value): array
{
    $signals = newsroom_parse_json($value);
    if (!$signals) {
        return [];
    }

    $filtered = [];
    foreach ($signals as $signal) {
        if (!is_array($signal)) {
            continue;
        }
        $reason = trim((string) ($signal['reason'] ?? ''));
        if ($reason === '') {
            continue;
        }
        $signal['reason'] = $reason;
        $signal['weight'] = (int) ($signal['weight'] ?? 0);
        $filtered[] = $signal;
    }

    usort($filtered, static function (array $a, array $b): int {
        $weightCompare = abs((int) $b['weight']) <=> abs((int) $a['weight']);
        if ($weightCompare !== 0) {
            return $weightCompare;
        }
        return strcmp((string) $a['reason'], (string) $b['reason']);
    });

    return $filtered;
}

function newsroom_parse_topics($value): array
{
    $topics = newsroom_parse_json($value);
    if (!$topics) {
        return [];
    }

    $parsed = [];
    foreach ($topics as $topic) {
        if (!is_array($topic)) {
            continue;
        }
        $slug = trim((string) ($topic['slug'] ?? ''));
        $label = trim((string) ($topic['label'] ?? ''));
        if ($slug === '' || $label === '') {
            continue;
        }
        $parsed[] = ['slug' => $slug, 'label' => $label];
    }
    return $parsed;
}

function newsroom_project_root(): ?string
{
    static $root = false;

    if ($root !== false) {
        return $root ?: null;
    }

    $candidates = [
        realpath(__DIR__ . '/../..'),
        realpath(__DIR__ . '/..'),
    ];

    foreach ($candidates as $candidate) {
        if (!is_string($candidate) || $candidate === '') {
            continue;
        }
        if (is_dir($candidate . DIRECTORY_SEPARATOR . 'worker') && is_dir($candidate . DIRECTORY_SEPARATOR . 'storage')) {
            $root = $candidate;
            return $candidate;
        }
    }

    $root = '';
    return null;
}

/** Schedule maintenance once, after every public read has finished. */
function newsroom_schedule_worker_refresh(): void
{
    static $scheduled = false;
    if ($scheduled) {
        return;
    }
    $scheduled = true;
    register_shutdown_function(static function (): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            newsroom_maybe_trigger_worker_refresh();
        } catch (Throwable $exception) {
            error_log('Newsroom background refresh failed: ' . $exception->getMessage());
        }
    });
}

function newsroom_maybe_trigger_worker_refresh(): void
{
    static $attempted = false;

    if ($attempted) {
        return;
    }
    $attempted = true;

    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }

    if (!newsroom_db_available()) {
        return;
    }

    $root = newsroom_project_root();
    if (!is_string($root) || $root === '') {
        return;
    }

    $logsDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logsDir)) {
        return;
    }

    $statement = newsroom_db()->query(
        'SELECT run_status, started_at, finished_at
         FROM generation_runs
         ORDER BY id DESC
         LIMIT 1'
    );
    $latestRun = $statement ? $statement->fetch() : false;
    if (!$latestRun) {
        return;
    }

    $now = time();
    $runStatus = strtolower(trim((string) ($latestRun['run_status'] ?? '')));
    $startedAt = !empty($latestRun['started_at']) ? strtotime($latestRun['started_at'] . ' UTC') : false;
    $finishedAt = !empty($latestRun['finished_at']) ? strtotime($latestRun['finished_at'] . ' UTC') : false;

    if ($runStatus === 'running' && is_int($startedAt) && $startedAt > ($now - 7200)) {
        return;
    }

    $needsContextBootstrap = false;
    try {
        $bootstrapStatement = newsroom_db()->query(
            'SELECT
                (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "context_entities") AS context_table_count,
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "sources" AND COLUMN_NAME = "auto_publish_allowed") AS source_column_count,
                (SELECT COUNT(*) FROM sources WHERE slug = "wareham-media-recordings") AS media_source_count'
        );
        $bootstrapState = $bootstrapStatement ? $bootstrapStatement->fetch() : false;
        $contextTableCount = 0;
        if ($bootstrapState) {
            $contextTableCount = (int) ($bootstrapState['context_table_count'] ?? 0);
            $needsContextBootstrap = $contextTableCount === 0
                || (int) ($bootstrapState['source_column_count'] ?? 0) === 0
                || (int) ($bootstrapState['media_source_count'] ?? 0) === 0;
        }
        if (!$needsContextBootstrap && $contextTableCount > 0) {
            $leakStatement = newsroom_db()->query(
                'SELECT
                    (SELECT COUNT(*)
                     FROM source_observations so
                     INNER JOIN context_entities ce ON ce.id = so.entity_id
                     WHERE so.observation_type IN ("meeting_recording", "posted_minutes", "posted_agenda")
                       AND ce.entity_type <> "meeting"
                       AND so.is_public_context = 1) AS leaked_followthrough_count,
                    (SELECT COUNT(*)
                     FROM source_observations so
                     INNER JOIN context_entities ce ON ce.id = so.entity_id
                     WHERE ce.entity_type = "address"
                       AND ce.normalized_key LIKE "%-cran-highway"
                       AND so.is_public_context = 1) AS legacy_cran_highway_count'
            );
            $leakState = $leakStatement ? $leakStatement->fetch() : false;
            if (
                $leakState
                && (
                    (int) ($leakState['leaked_followthrough_count'] ?? 0) > 0
                    || (int) ($leakState['legacy_cran_highway_count'] ?? 0) > 0
                )
            ) {
                $needsContextBootstrap = true;
            }
        }
    } catch (Throwable $exception) {
        $needsContextBootstrap = false;
    }

    // Regenerate stored stories after a publishing update, even during the usual refresh interval.
    $publisherPath = $root . DIRECTORY_SEPARATOR . 'worker' . DIRECTORY_SEPARATOR . 'newsroom' . DIRECTORY_SEPARATOR . 'publish.py';
    $publisherUpdatedAt = is_file($publisherPath) ? filemtime($publisherPath) : false;
    $publisherChanged = is_int($publisherUpdatedAt) && is_int($startedAt) && $publisherUpdatedAt > $startedAt;
    if ($runStatus === 'completed' && !$needsContextBootstrap && !$publisherChanged
        && is_int($finishedAt) && $finishedAt > ($now - 43200)) {
        return;
    }

    $kickFile = $logsDir . DIRECTORY_SEPARATOR . 'worker-kick.txt';
    if (!$needsContextBootstrap && is_file($kickFile)) {
        $lastKick = @filemtime($kickFile);
        if (is_int($lastKick) && $lastKick > ($now - 1800)) {
            return;
        }
    }

    @file_put_contents($kickFile, (string) $now, LOCK_EX);

    $envParts = [
        'PYTHONPATH=' . escapeshellarg($root . DIRECTORY_SEPARATOR . 'worker'),
        'PYTHONUSERBASE=' . escapeshellarg($root . DIRECTORY_SEPARATOR . '.pyuser'),
        'NEWSROOM_DB_HOST=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_HOST', 'localhost')),
        'NEWSROOM_DB_PORT=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_PORT', '3306')),
        'NEWSROOM_DB_NAME=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_NAME', 'bricoo10_newsroom')),
        'NEWSROOM_DB_USER=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_USER', '')),
        'NEWSROOM_DB_PASSWORD=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_PASSWORD', '')),
        'NEWSROOM_DB_UNIX_SOCKET=' . escapeshellarg((string) newsroom_env('NEWSROOM_DB_UNIX_SOCKET', '/run/mysqld/mysqld.sock')),
        'NEWSROOM_SOURCE_DISCOVERY_ENABLED=' . escapeshellarg((string) newsroom_env('NEWSROOM_SOURCE_DISCOVERY_ENABLED', '1')),
    ];

    $hostRunner = $root . DIRECTORY_SEPARATOR . 'worker' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'run_daily_host.sh';
    $command = is_file($hostRunner)
        ? sprintf(
            'cd %s || exit 1; nohup env %s sh %s </dev/null >> %s 2>&1 &',
            escapeshellarg($root),
            implode(' ', $envParts),
            escapeshellarg($hostRunner),
            escapeshellarg($logsDir . DIRECTORY_SEPARATOR . 'run_daily.log')
        )
        : sprintf(
            'cd %s || exit 1; nohup env %s python3 worker/scripts/run_daily.py </dev/null >> %s 2>&1 &',
            escapeshellarg($root),
            implode(' ', $envParts),
            escapeshellarg($logsDir . DIRECTORY_SEPARATOR . 'run_daily.log')
        );

    if (function_exists('exec')) {
        @exec($command);
        return;
    }

    if (function_exists('shell_exec')) {
        @shell_exec($command);
    }
}

function newsroom_truncate_text(string $value, int $limit = 220): string
{
    $value = trim(preg_replace('/\s+/', ' ', $value));
    if ($value === '' || strlen($value) <= $limit) {
        return $value;
    }

    $truncated = substr($value, 0, $limit + 1);
    $lastSpace = strrpos($truncated, ' ');
    if ($lastSpace !== false) {
        $truncated = substr($truncated, 0, $lastSpace);
    }
    return rtrim($truncated, " ,.;:-") . '...';
}

function newsroom_public_text(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = str_replace(["\r", "\n", "\t", "\xc2\xa0"], ' ', $value);
    $value = newsroom_fix_source_artifacts($value);
    $value = preg_replace('/\s+/', ' ', $value);
    $value = preg_replace('/\s+([,.;:!?])/', '$1', (string) $value);
    $value = preg_replace('/,([^\s\d])/', ', $1', (string) $value);
    $value = preg_replace('/\s+-\s+/', ' - ', (string) $value);
    $value = preg_replace('/\s+%/', '%', (string) $value);

    return trim((string) $value, " \t\n\r\0\x0B,.;:");
}

function newsroom_fix_source_artifacts(string $value): string
{
    $replacements = [
        'Andlessthan100%ofworkordersunder' => 'less than 100% of work orders under',
        'andlessthan100%ofworkordersunder' => 'less than 100% of work orders under',
        'lessthan100%ofworkordersunder' => 'less than 100% of work orders under',
        'reviewarecorrectly' => 'review are correctly',
        'created,trackedandreported' => 'created, tracked and reported',
        'trackedandreported' => 'tracked and reported',
        'Notallrequested' => 'Not all requested',
        'notallrequested' => 'not all requested',
        'thetotalamount' => 'the total amount',
        'inthisaccountwillbebasedontheapproved' => 'in this account will be based on the approved',
        'salariesrepresenting' => 'salaries representing',
        "thestate'sfair" => "the state's fair",
        'workorders' => 'work orders',
        'School Choice 2026 -27' => 'School Choice 2026-2027',
        'School Choice 2026-27' => 'School Choice 2026-2027',
        'School Choice 2026-2027-VOTE' => 'School Choice 2026-2027 vote',
        'The ART of CANVA' => 'The Art of Canva',
        'ART of CANVA' => 'Art of Canva',
        'CRAN Highway' => 'Cranberry Highway',
        'CRAN Hwy' => 'Cranberry Highway',
        'Cran Hwy' => 'Cranberry Highway',
        'Cran Highway' => 'Cranberry Highway',
        'Large Scale Ground Mounted' => 'Large-Scale Ground-Mounted',
        'large scale ground mounted' => 'large-scale ground-mounted',
        'Vs. Hyannis' => 'vs. Hyannis',
    ];
    $value = str_replace(array_keys($replacements), array_values($replacements), $value);

    $patterns = [
        '/\b(?:And)?less\s*than\s*100%\s*of\s*work\s*orders\s*under\b/i' => 'less than 100% of work orders under',
        '/\bJoin the public meeting from PC\.?/i' => '',
        '/\bJoin the public meeting from a PC\.?/i' => '',
        '/\bJoin the public meeting from your computer, tablet or smartphone\.?/i' => '',
        '/\bless than 100% of work orders under review are correctly created, tracked and reported\b/i' => 'work order tracking',
        '/\bCorrective Action:Not all requested worko\b/i' => 'corrective action for requested work orders',
        '/\btherefore, the total amount approved in this account will be based on the approved budgeted salaries representing the state\'s fair share\.?\s*4541:Employee Benefits\b/i' => 'employee benefits',
        '/\bDiscussion with affordable housing trust funding\b/i' => 'affordable housing trust funding',
        '/\bRatify vote taken on 5\/13 for purchase of 6 banners\b/i' => 'ratifying the May 13 vote to purchase six banners',
        '/\bsite plan review involving 26\s*-\s*17\s*0\s*Route 25\s*-\s*Special Permit\b/i' => 'site plan review involving Route 25',
        '/\b26\s*-\s*17\s*0\s*route 25\s*-\s*special permit Site Plan Review\b/i' => 'Route 25 Site Plan Review',
        '/\b26\s*-\s*17\s*0\s*Route 25\s*-\s*Special Permit\b/i' => 'Route 25',
        '/\b0\s+Route 25\b/i' => 'Route 25',
        '/\bto Discuss Discussion with\b/i' => 'to Discuss',
        '/\bBoard of sewer Commissioners\b/i' => 'Board of Sewer Commissioners',
        '/\bBoard of Sewer Commissioners Strategy Session\b/i' => 'Sewer Commissioners Strategy Session',
        '/\bBoard of Sewer Commissioners Workshop Agenda\s+\d{2}-\d{2}-\d{4}\b/i' => 'Sewer Commissioners Workshop',
        '/\bRoom\s+(\d+)\b/i' => 'Room $1',
        '/\s+([A-Z][a-z]+)\s+,(\s*[A-Z]{2}\b)/' => ' $1,$2',
    ];
    $value = (string) preg_replace(array_keys($patterns), array_values($patterns), $value);

    return (string) preg_replace('/\s+/', ' ', $value);
}

function newsroom_public_headline(string $value): string
{
    $headline = newsroom_public_text($value);
    if ($headline === '') {
        return '';
    }

    $lowered = strtolower($headline);
    if (
        strpos($lowered, 'wareham housing authority') !== false
        && (strpos($lowered, 'work orders') !== false || strpos($lowered, 'work order tracking') !== false)
    ) {
        return 'Wareham Housing Authority to Review Work Order Tracking';
    }
    if (preg_match('/^Sewer Commissioners to Discuss Board of Sewer Commissioners$/i', $headline)) {
        return 'Sewer Commissioners to Meet';
    }
    if (preg_match('/^Zoning Board of Appeals to Hear Route 25 Site Plan Review$/i', $headline)) {
        return 'Zoning Board of Appeals to Hear Route 25 Site Plan Review';
    }
    if (preg_match('/^Community Preservation Committee to Discuss affordable housing trust funding$/i', $headline)) {
        return 'Community Preservation Committee to Discuss Affordable Housing Trust Funding';
    }

    $headline = preg_replace('/\bto Discuss affordable housing trust funding\b/i', 'to Discuss Affordable Housing Trust Funding', $headline);
    $headline = preg_replace('/\broute 25\b/i', 'Route 25', (string) $headline);
    $headline = preg_replace('/\bsite plan review\b/i', 'Site Plan Review', (string) $headline);
    $headline = preg_replace('/\bspecial permit\b/i', 'Special Permit', (string) $headline);
    $headline = preg_replace('/\bTrex Project Update\b/i', 'TREX Project Update', (string) $headline);

    return trim((string) $headline);
}

function newsroom_public_summary(string $value): string
{
    $summary = newsroom_public_text($value);
    if ($summary === '') {
        return '';
    }

    $lowered = strtolower($summary);
    if (
        (strpos($lowered, 'work orders') !== false || strpos($lowered, 'work order tracking') !== false)
        && strpos($lowered, 'employee benefits') !== false
    ) {
        return 'The agenda is expected to focus on work order tracking and employee benefits.';
    }
    if (preg_match('/^The agenda is expected to focus on Board of Sewer Commissioners\.?$/i', $summary)) {
        return 'The Sewer Commissioners are scheduled to meet.';
    }

    $summary = preg_replace('/\s+(?:and\s+)?\.?$/', '.', (string) $summary);
    $summary = preg_replace('/\s+and\s+\./', '.', (string) $summary);
    $summary = preg_replace('/\bpolicy review and\s*$/i', 'policy review', (string) $summary);
    $summary = preg_replace('/\baffordable housing trust funding and ratifying\b/i', 'affordable housing trust funding and ratifying', (string) $summary);
    $summary = preg_replace('/\bRoute 25 - Special Permit\b/i', 'Route 25', (string) $summary);
    $summary = preg_replace('/\bTrex project update\b/i', 'TREX project update', (string) $summary);

    if (substr($summary, -1) !== '.') {
        $summary .= '.';
    }

    return trim((string) preg_replace('/\s+/', ' ', $summary));
}

function newsroom_public_body_name(string $value): string
{
    $body = newsroom_public_text($value);
    if ($body === '') {
        return '';
    }

    $body = preg_replace('/^\*+\s*(AMENDED|POSTPONED|CANCEL(?:LED)?)(?:\s*-\s*NO QUORUM)?\s*\**/i', '', $body);
    $body = preg_replace('/^(AMENDED|POSTPONED|CANCEL(?:LED)?)(?:\s*-\s*NO QUORUM)?\s+/i', '', (string) $body);
    $body = preg_replace('/\s+(?:Meeting|Agenda)\s+\d{1,2}-\d{1,2}-\d{4}.*$/i', '', (string) $body);
    $body = preg_replace('/\s+\d{1,2}-\d{1,2}-\d{4}$/', '', (string) $body);
    $body = preg_replace('/\bALL BOARDS\b/', 'All Boards', (string) $body);
    $body = preg_replace('/\bsewer Commissioners\b/', 'Sewer Commissioners', (string) $body);

    return trim((string) preg_replace('/\s+/', ' ', $body), " *\t\n\r\0\x0B,.;:-");
}

function newsroom_public_location(string $value): string
{
    $location = newsroom_public_text($value);
    if ($location === '') {
        return '';
    }
    if (strtolower($location) === 'online') {
        return 'Online';
    }

    $location = preg_replace('/\s+Searching\s+.+?\s+will take yo(?:u)?\s+/i', ', ', $location);
    $location = preg_replace('/\b(Wareham)\s+,(\s*MA\b)/', '$1,$2', (string) $location);
    $location = preg_replace('/\b(East Wareham|West Wareham)\s+,(\s*MA\b)/', '$1,$2', (string) $location);
    $location = preg_replace('/\b(Spillane Field|Whitlock\'s Landing|Follo-Beecher Woods)\s+(\d)/i', '$1, $2', (string) $location);
    $location = preg_replace('/\s+/', ' ', (string) $location);

    return trim((string) $location, " ,.;:-");
}

function newsroom_public_html(string $html): string
{
    if (trim($html) === '') {
        return '';
    }

    $html = newsroom_fix_source_artifacts($html);
    $html = preg_replace('/\s+and\s+<\/p>/', '</p>', (string) $html);
    return (string) $html;
}

function newsroom_sentence_list(array $items): string
{
    $items = array_values(array_filter(array_map(static function ($item): string {
        return trim((string) $item);
    }, $items)));

    $count = count($items);
    if ($count === 0) {
        return '';
    }
    if ($count === 1) {
        return $items[0];
    }
    if ($count === 2) {
        return $items[0] . ' and ' . $items[1];
    }

    $last = array_pop($items);
    return implode(', ', $items) . ', and ' . $last;
}

function newsroom_editorial_datetime(string $value): string
{
    $stamp = strtotime($value);
    if ($stamp === false) {
        return $value;
    }
    if (date('H:i:s', $stamp) === '00:00:00') {
        return date('F j, Y', $stamp);
    }
    return date('F j, Y g:i A', $stamp);
}

function newsroom_slugify(string $value, string $fallback = 'item'): string
{
    $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
    return $slug !== '' ? $slug : $fallback;
}

function newsroom_topic_url(string $slug): string
{
    return '/topics/' . rawurlencode(trim($slug));
}

function newsroom_workflow_options(): array
{
    return [
        'monitor' => 'Monitor',
        'preview_published' => 'Preview published',
        'watch_live' => 'Watch live',
        'recap_needed' => 'Recap needed',
        'minutes_reconcile' => 'Minutes reconcile',
        'follow_up_story' => 'Follow-up story',
        'draft' => 'Draft in progress',
        'assigned' => 'Assigned',
        'done' => 'Done',
    ];
}

function newsroom_normalize_workflow_status(?string $status, array $item = []): string
{
    $raw = trim((string) $status);
    if ($raw === 'watch') {
        return 'monitor';
    }
    if ($raw === 'follow_up') {
        return 'follow_up_story';
    }
    if ($raw === 'published') {
        if (($item['entity_type'] ?? '') === 'story' && ($item['item_type'] ?? '') === 'meeting_preview') {
            return 'preview_published';
        }
        return 'done';
    }
    if ($raw === '') {
        return ($item['entity_type'] ?? '') === 'community_event' ? 'monitor' : 'done';
    }
    return $raw;
}

function newsroom_workflow_label(string $status): string
{
    $options = newsroom_workflow_options();
    return $options[$status] ?? ucwords(str_replace('_', ' ', $status));
}

function newsroom_workflow_next_action(array $item): string
{
    $status = newsroom_normalize_workflow_status((string) ($item['workflow_status'] ?? ''), $item);
    switch ($status) {
        case 'monitor':
            return 'Keep this item on the desk and watch for a stronger reporting trigger.';
        case 'preview_published':
            return 'The preview is live. The next step is to watch the meeting and prepare a recap.';
        case 'watch_live':
            return 'This item is flagged for live monitoring or attendance.';
        case 'recap_needed':
            return 'Publish a quick post-meeting recap or decision brief.';
        case 'minutes_reconcile':
            return 'Compare the published coverage against posted minutes or the official record.';
        case 'follow_up_story':
            return 'A second-day or explanatory follow-up story is likely warranted.';
        case 'draft':
            return 'A draft is in progress and needs review or publication.';
        case 'assigned':
            return 'Reporting responsibility has been assigned.';
        case 'done':
        default:
            return 'No immediate desk action is queued.';
    }
}

function newsroom_editorial_queue_summary(array $items): array
{
    $summary = [
        'watch_live' => 0,
        'recap_needed' => 0,
        'minutes_reconcile' => 0,
        'follow_up_story' => 0,
        'must_cover' => 0,
    ];

    foreach ($items as $item) {
        $workflow = newsroom_normalize_workflow_status((string) ($item['workflow_status'] ?? ''), $item);
        if (!empty($item['watch_live'])) {
            $summary['watch_live']++;
        }
        if (isset($summary[$workflow])) {
            $summary[$workflow]++;
        }
        if ((string) ($item['effective_coverage_mode'] ?? '') === 'must_cover') {
            $summary['must_cover']++;
        }
    }

    return $summary;
}

function newsroom_editorial_queue_presets(): array
{
    return [
        'watch_live' => [
            'label' => 'Watch Live',
            'description' => 'Meetings and events flagged for live attendance or monitoring.',
            'filters' => [
                'watch_live' => 'watching',
                'sort' => 'date_asc',
            ],
        ],
        'recap_needed' => [
            'label' => 'Recap Needed',
            'description' => 'Items that have likely happened and need a fast post-meeting story or brief.',
            'filters' => [
                'workflow' => 'recap_needed',
                'sort' => 'date_desc',
            ],
        ],
        'minutes_reconcile' => [
            'label' => 'Minutes Reconcile',
            'description' => 'Published items that should be checked against posted minutes or the official record.',
            'filters' => [
                'workflow' => 'minutes_reconcile',
                'sort' => 'date_desc',
            ],
        ],
        'follow_up_story' => [
            'label' => 'Follow-Up Story',
            'description' => 'Items likely to need a second-day or explanatory story.',
            'filters' => [
                'workflow' => 'follow_up_story',
                'sort' => 'score_desc',
            ],
        ],
        'must_cover' => [
            'label' => 'Must Cover',
            'description' => 'Items currently marked for the strongest level of editorial attention.',
            'filters' => [
                'coverage' => 'must_cover',
                'sort' => 'date_asc',
            ],
        ],
    ];
}

function newsroom_editorial_methodology(): array
{
    return [
        'score_bands' => [
            ['label' => 'Must-cover range', 'range' => '75-100', 'meaning' => 'Usually strong enough for a full story or high editorial attention.'],
            ['label' => 'Brief range', 'range' => '45-74', 'meaning' => 'Often suitable for a short preview, brief, or prominent listing.'],
            ['label' => 'Calendar-only range', 'range' => '0-44', 'meaning' => 'Usually useful as a listing unless other signals push it higher.'],
        ],
        'story_rules' => [
            ['signal' => 'Public hearing', 'weight' => '+28', 'note' => 'Formal public-hearing items get a strong civic-impact boost.'],
            ['signal' => 'Town Meeting matter', 'weight' => '+22', 'note' => 'Town Meeting articles and warrant items score high.'],
            ['signal' => 'Wastewater / sewer', 'weight' => '+22 / +18', 'note' => 'Infrastructure planning and utility items are elevated.'],
            ['signal' => 'Budget / appropriation', 'weight' => '+20', 'note' => 'Money and spending items rank higher.'],
            ['signal' => 'School choice / policy review', 'weight' => '+20 / +18', 'note' => 'School-governance issues are boosted.'],
            ['signal' => 'Tobacco violation', 'weight' => '+18', 'note' => 'Public-health enforcement issues are elevated.'],
            ['signal' => 'High-interest governing body', 'weight' => '+3 to +5', 'note' => 'Select Board, Planning Board, School Committee, and similar bodies get a body-priority bump.'],
            ['signal' => 'Why-it-matters context', 'weight' => '+4', 'note' => 'Stories with stronger framing get a modest context bonus.'],
            ['signal' => 'Appointment-only penalty', 'weight' => '-8', 'note' => 'Pure appointment agendas are pushed down unless they also carry stronger civic issues.'],
        ],
        'community_rules' => [
            ['signal' => 'Annual / recurring tradition', 'weight' => '+24 to +26', 'note' => 'Recurring local traditions are intentionally elevated.'],
            ['signal' => 'Contest / festival / concert / performance', 'weight' => '+16 to +24', 'note' => 'High-interest community and cultural events score better.'],
            ['signal' => 'Public hearing / vote / budget / zoning', 'weight' => '+22 to +32', 'note' => 'Civic-impact signals still apply to public-calendar events.'],
            ['signal' => 'Timeliness bonus', 'weight' => '+3 to +10', 'note' => 'Events happening soon score higher.'],
            ['signal' => 'Public-interest bonus', 'weight' => '+5 to +6', 'note' => 'Family, cultural, or broad-attendance cues lift the score.'],
            ['signal' => 'Routine official meeting penalty', 'weight' => '-10 to -18', 'note' => 'Routine recurring meetings get pushed down unless the agenda is notable.'],
            ['signal' => 'Recurring board meeting penalty', 'weight' => '-8', 'note' => 'Low-signal committee meetings do not automatically outrank community events.'],
        ],
        'workflow' => [
            ['status' => 'Monitor', 'note' => 'Keep on the desk and watch for a stronger reporting trigger.'],
            ['status' => 'Preview published', 'note' => 'The advance story is live; the next likely step is live monitoring or recap coverage.'],
            ['status' => 'Watch live', 'note' => 'Flagged for live attendance, Zoom observation, or recording review.'],
            ['status' => 'Recap needed', 'note' => 'The meeting or event likely happened and now needs a post-event write-up.'],
            ['status' => 'Minutes reconcile', 'note' => 'Published coverage should be checked against minutes or the official record.'],
            ['status' => 'Follow-up story', 'note' => 'A second-day, explanatory, or accountability story may be warranted.'],
            ['status' => 'Done', 'note' => 'No immediate desk action is queued.'],
        ],
    ];
}

function newsroom_editorial_score_band(int $score): array
{
    if ($score >= 75) {
        return ['label' => 'Must Cover', 'class' => 'must-cover'];
    }
    if ($score >= 60) {
        return ['label' => 'High Brief', 'class' => 'high-brief'];
    }
    if ($score >= 45) {
        return ['label' => 'Brief', 'class' => 'brief'];
    }
    return ['label' => 'Calendar', 'class' => 'calendar'];
}

function newsroom_story_url_from_slug(string $slug): string
{
    return '/stories/' . rawurlencode($slug);
}

function newsroom_story_url(array $story): string
{
    if (newsroom_story_is_opinion($story)) {
        return newsroom_opinion_url_from_slug((string) ($story['slug'] ?? ''));
    }
    return newsroom_story_url_from_slug((string) ($story['slug'] ?? ''));
}

function newsroom_opinion_url_from_slug(string $slug): string
{
    return '/opinion/' . rawurlencode($slug);
}

function newsroom_body_url(string $slug): string
{
    return '/bodies/' . rawurlencode($slug);
}

function newsroom_story_is_opinion(array $story): bool
{
    return in_array((string) ($story['story_type'] ?? ''), ['editorial', 'column', 'letter'], true);
}

function newsroom_community_event_url_from_parts(int $id, string $slug): string
{
    $slug = trim($slug);
    if ($slug === '') {
        return '/events/' . $id;
    }
    return '/events/' . $id . '/' . rawurlencode($slug);
}

function newsroom_community_event_url(array $event): string
{
    return newsroom_community_event_url_from_parts((int) ($event['id'] ?? 0), (string) ($event['slug'] ?? ''));
}

function newsroom_format_story_type(string $storyType): string
{
    return ucwords(str_replace('_', ' ', $storyType));
}

function newsroom_story_label(array $story): string
{
    $custom = trim((string) ($story['public_label'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }

    switch ((string) ($story['story_type'] ?? '')) {
        case 'editorial':
            return 'Editorial';
        case 'column':
            return 'Column';
        case 'letter':
            return 'Letter';
        case 'brief':
            return 'Brief';
        case 'meeting_preview':
            return 'Preview';
        case 'minutes_recap':
            return 'Recap';
        default:
            return 'Local Report';
    }
}

function newsroom_story_byline(array $story): array
{
    $name = trim((string) ($story['byline_name'] ?? ''));
    $title = trim((string) ($story['byline_title'] ?? ''));

    return [
        'name' => $name !== '' ? $name : 'Wareham Times News Desk',
        'title' => $title !== '' ? $title : (newsroom_story_is_opinion($story) ? 'Opinion' : 'Civic coverage'),
    ];
}

function newsroom_event_tier_data(array $event): array
{
    $stored = trim((string) ($event['event_tier'] ?? ''));
    $mode = trim((string) ($event['effective_coverage_mode'] ?? $event['suggested_coverage_mode'] ?? 'calendar_only'));
    $score = (int) ($event['effective_score'] ?? $event['editorial_score'] ?? 0);

    $tier = $stored;
    if ($tier === '') {
        if ($mode === 'full_story' && $score >= 80) {
            $tier = 'spotlight';
        } elseif ($mode === 'full_story') {
            $tier = 'feature_brief';
        } elseif ($mode === 'brief') {
            $tier = 'community_brief';
        } else {
            $tier = 'listing';
        }
    }

    $map = [
        'spotlight' => ['label' => 'Event Spotlight', 'summary' => 'A high-interest local event with broad community appeal.'],
        'feature_brief' => ['label' => 'Event Brief', 'summary' => 'A community event with enough local interest for a short preview.'],
        'community_brief' => ['label' => 'Community Brief', 'summary' => 'A useful local listing with timely community value.'],
        'listing' => ['label' => 'Calendar Listing', 'summary' => 'A public listing included for readers tracking local dates.'],
    ];

    return array_merge(['key' => $tier], $map[$tier] ?? $map['listing']);
}

function newsroom_event_label(array $event): string
{
    $custom = trim((string) ($event['public_label'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }

    $tier = newsroom_event_tier_data($event);
    return (string) $tier['label'];
}

function newsroom_event_byline(array $event): array
{
    $name = trim((string) ($event['byline_name'] ?? ''));
    $title = trim((string) ($event['byline_title'] ?? ''));

    return [
        'name' => $name !== '' ? $name : 'Wareham Times News Desk',
        'title' => $title !== '' ? $title : 'Community and civic listings',
    ];
}

function newsroom_topic_intro_text(string $slug, string $label, array $bundle = []): string
{
    $map = [
        'wastewater' => 'Wastewater coverage follows sewer expansion, financing, regulatory pressure, and the long-running decisions that shape where Wareham can grow.',
        'sewer' => 'Sewer coverage tracks bills, infrastructure planning, neighborhood impacts, and the routine governance decisions behind wastewater service.',
        'town-meeting' => 'Town Meeting coverage follows warrant articles, spending requests, bylaw changes, and the debates that shape the town’s formal decisions.',
        'budget' => 'Budget coverage tracks how Wareham plans to spend money, where departments make their case, and which votes move public dollars.',
        'policy' => 'Policy coverage tracks the rules, revisions, and governance changes that quietly reshape how town and school bodies operate.',
        'schools' => 'Schools coverage follows School Committee votes, district planning, policy changes, and the recurring issues that affect Wareham students and families.',
        'development' => 'Development coverage follows site plans, permits, and board reviews tied to new construction, redevelopment, and land-use change.',
        'zoning' => 'Zoning coverage follows permit requests, appeals, variances, and the regulatory decisions that determine what can be built where.',
        'housing' => 'Housing coverage follows affordable-housing plans, redevelopment, town-owned parcels, and public decisions that affect where people can live.',
        'public-health' => 'Public Health coverage tracks Board of Health hearings, enforcement actions, septic and tobacco cases, and other health-related local decisions.',
        'environment' => 'Environment coverage follows conservation hearings, stormwater issues, open-space decisions, and projects that affect Wareham’s land and water.',
        'community-life' => 'Community Life coverage highlights the local events, traditions, and civic gatherings that shape Wareham outside formal government meetings.',
        'arts-culture' => 'Arts & Culture coverage follows performances, festivals, and public programs that give Wareham’s civic life some texture.',
    ];

    if (isset($map[$slug])) {
        return $map[$slug];
    }

    return newsroom_topic_overview(['label' => $label, 'slug' => $slug], $bundle);
}

function newsroom_display_location(?string $locationName): ?string
{
    $location = newsroom_public_location((string) $locationName);
    if ($location === '') {
        return null;
    }

    if (strtoupper($location) === $location) {
        $location = ucwords(strtolower($location));
        $location = str_replace(['Ma ', 'Rm ', 'Po Box '], ['MA ', 'Rm. ', 'PO Box '], $location);
        $location = preg_replace('/\bMa\b/', 'MA', $location);
        $location = preg_replace('/\bFy(\d+)/', 'FY$1', $location);
    }

    return newsroom_normalize_street_types((string) preg_replace('/\s+/', ' ', $location));
}

function newsroom_normalize_street_types(string $value): string
{
    $value = trim(preg_replace('/\s+/', ' ', $value));
    if ($value === '') {
        return '';
    }

    $patterns = [
        '/\bRd\.?(?=\s|,|$)/i' => 'Road',
        '/\bAve\.?(?=\s|,|$)/i' => 'Avenue',
        '/\bHwy\.?(?=\s|,|$)/i' => 'Highway',
        '/\bLn\.?(?=\s|,|$)/i' => 'Lane',
        '/\bBlvd\.?(?=\s|,|$)/i' => 'Boulevard',
        // Keep saint names in venue names such as St. Margaret's Parish Hall.
        "/\\bSt\\.?\\s+[\\p{L}’'-]+\\s+(?:Church|Parish|Chapel|Cathedral)\\b(*SKIP)(*F)|\\bSt\\.?(?=\\s|,|$)/iu" => 'Street',
        '/\bDr\.?(?=\s|,|$)/i' => 'Drive',
    ];

    $value = (string) preg_replace(array_keys($patterns), array_values($patterns), $value);
    $value = (string) preg_replace('/\b(Road|Avenue|Highway|Lane|Boulevard|Street|Drive)\.(?=\s|,|$)/i', '$1', $value);
    return trim($value, " ,.;:-");
}

function newsroom_format_meeting_datetime(?string $date, ?string $time, string $fallback = ''): string
{
    if (!$date) {
        return $fallback;
    }

    $stamp = trim($date . ' ' . ($time ?: '00:00:00'));
    $parsed = strtotime($stamp);
    if ($parsed === false) {
        return $fallback ?: $date;
    }

    if ($time && $time !== '00:00:00') {
        return date('F j, Y g:i A', $parsed);
    }

    return date('F j, Y', $parsed);
}

function newsroom_google_maps_url(?string $locationName): ?string
{
    $location = trim((string) $locationName);
    if ($location === '') {
        return null;
    }

    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($location);
}

function newsroom_remote_details(array $structured): array
{
    $sourceMeta = isset($structured['source_meta']) && is_array($structured['source_meta'])
        ? $structured['source_meta']
        : [];
    foreach (['remote_join_url', 'remote_webinar_id', 'remote_passcode', 'remote_phone_numbers'] as $key) {
        if ((!isset($sourceMeta[$key]) || $sourceMeta[$key] === '') && isset($structured[$key])) {
            $sourceMeta[$key] = $structured[$key];
        }
    }

    $phones = isset($sourceMeta['remote_phone_numbers']) && is_array($sourceMeta['remote_phone_numbers'])
        ? array_values(array_filter(array_map('strval', $sourceMeta['remote_phone_numbers'])))
        : [];

    $joinUrl = !empty($sourceMeta['remote_join_url']) ? (string) $sourceMeta['remote_join_url'] : null;
    $webinarId = !empty($sourceMeta['remote_webinar_id']) ? (string) $sourceMeta['remote_webinar_id'] : null;
    $passcode = !empty($sourceMeta['remote_passcode']) ? (string) $sourceMeta['remote_passcode'] : null;
    $hasActionable = $joinUrl !== null || $webinarId !== null || !empty($phones);

    return [
        'join_url' => $joinUrl,
        'webinar_id' => $webinarId,
        'passcode' => $hasActionable ? $passcode : null,
        'phones' => $phones,
    ];
}

function newsroom_public_agenda_url(?string $url): ?string
{
    // The December 16 Conservation packet includes the amendment and the original notice.
    if ($url === 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/941?fileID=2134') {
        return 'https://www.wareham.gov/AgendaCenter/ViewFile/Agenda/_12162026-1550?packet=true';
    }
    return $url;
}

function newsroom_story_meta_presenter(array $row): array
{
    $row = newsroom_publication_reviewed_story($row);
    $bodyName = (string) ($row['body_name'] ?? $row['governing_body'] ?? '');
    $signal = newsroom_body_signal($bodyName);
    $storyType = (string) ($row['story_type'] ?? '');
    if (in_array($storyType, ['editorial', 'column', 'letter'], true)) {
        $opinionSignal = newsroom_body_signal('Opinion');
        return [
            'body_name' => 'Opinion',
            'body_signal' => $opinionSignal,
            'story_type_label' => newsroom_format_story_type($storyType),
            'meeting_datetime' => newsroom_editorial_datetime((string) ($row['display_date'] ?? $row['published_at'] ?? '')),
            'location_name' => null,
            'location_map_url' => null,
            'agenda_url' => null,
            'minutes_url' => null,
            'summary_text' => newsroom_public_summary((string) ($row['summary'] ?? $row['dek'] ?? '')),
            'dek_text' => newsroom_public_summary((string) ($row['dek'] ?? '')),
            'remote' => ['join_url' => null, 'webinar_id' => null, 'passcode' => null, 'phones' => []],
        ];
    }

    $meetingDate = isset($row['meeting_date']) ? (string) $row['meeting_date'] : null;
    $meetingTime = isset($row['meeting_time']) ? (string) $row['meeting_time'] : null;
    $locationName = newsroom_display_location(isset($row['location_name']) ? (string) $row['location_name'] : null);
    $correction = newsroom_correction_find($storyType === 'meeting_preview' ? newsroom_correction_target('meeting_location', $row) : null);
    if ($correction && $locationName === $correction['old_value']) {
        $locationName = newsroom_display_location($correction['new_value']);
    }
    $structured = newsroom_parse_json($row['artifact_structured_json'] ?? null);
    $sourceMeta = newsroom_parse_json($row['agenda_source_meta_json'] ?? null);
    if ($sourceMeta) {
        $structured['source_meta'] = array_merge(
            isset($structured['source_meta']) && is_array($structured['source_meta']) ? $structured['source_meta'] : [],
            $sourceMeta
        );
    }
    $remote = newsroom_remote_details($structured);

    return [
        'body_name' => $signal['name'],
        'body_signal' => $signal,
        'story_type_label' => newsroom_format_story_type($storyType),
        'meeting_datetime' => newsroom_format_meeting_datetime($meetingDate, $meetingTime, (string) ($row['display_date'] ?? $row['published_at'] ?? '')),
        'location_name' => $locationName,
        'location_map_url' => $storyType === 'meeting_preview' ? newsroom_google_maps_url($locationName) : null,
        'agenda_url' => newsroom_public_agenda_url(!empty($row['agenda_url']) ? (string) $row['agenda_url'] : null),
        'minutes_url' => !empty($row['minutes_url']) ? (string) $row['minutes_url'] : null,
        'summary_text' => newsroom_public_summary((string) ($row['summary'] ?? $row['dek'] ?? '')),
        'dek_text' => newsroom_public_summary((string) ($row['dek'] ?? '')),
        'remote' => $remote,
    ];
}

function newsroom_event_presenter(array $row): array
{
    if (newsroom_correction_source((string) ($row['agenda_url'] ?? ''), 'meeting_location') === 'agenda:930:2089'
        && stripos((string) ($row['story_summary'] ?? ''), 'possible vote') !== false) {
        $copy = newsroom_verified_preview_correction('affordable-housing-trust-to-discuss-discussion-and-and-possible-vote');
        if ($copy !== null) {
            $row['story_summary'] = $copy['summary'];
            $row['story_dek'] = $copy['dek'];
        }
    }
    if (newsroom_correction_source((string) ($row['agenda_url'] ?? ''), 'meeting_location') === 'agenda:933:2122') {
        $copy = newsroom_verified_preview_correction('zoning-board-of-appeals-to-hear-5-tow-road-special-permit');
        if ($copy !== null) {
            $row['story_summary'] = $copy['summary'];
            $row['story_dek'] = $copy['dek'];
        }
    }
    if (newsroom_correction_source((string) ($row['agenda_url'] ?? ''), 'meeting_location') === 'agenda:931:2120') {
        $copy = newsroom_verified_preview_correction('community-events-committee-to-discuss-matt-stanton-s-wareham-veterans-day-organization-inc-veterans-day-parade-5-000-00');
        if ($copy !== null) {
            $row['story_summary'] = $copy['summary'];
            $row['story_dek'] = $copy['dek'];
        }
    }
    $previewByAgenda = [
        'agenda:954:2148' => 'conservation-commission-to-meet-and-consider-lanlois-15-eighth-ave-noi-203-the-proposed-work-consists-of-improvements-to-an-existing-single-family-dwelling',
        'agenda:952:2146' => 'school-committee-to-hear-1-call-the-joint-public-hearing-to-order',
        'agenda:950:2144' => 'council-on-aging-to-discuss-friends-of-coa-report-2027-01-07',
        'agenda:944:2138' => 'wareham-veterans-council-to-discuss-november-23-2026-next-meeting-date-jan-11-202-7-future-meetings-second-monday-of-month-attested',
        'agenda:938:2131' => 'cultural-council-to-review-continue-process-of-voting-due-to-not-being-able-to-complete-in-previous-meeting-council-to-review-deliberate-and-vot',
        'agenda:939:2132' => 'planning-board-to-review-5-tow-road-r-j-motto-inc-requesting-to-construct-50-x100-structure-with-4-contractor-bays-and-associated-parking-lot-site-plan',
        'agenda:940:2133' => 'select-board-to-discuss-comprehensive-zoning-bylaw-review-and-revision-steering-committee-seat',
        'agenda:941:2134' => 'conservation-commission-to-hear-notice-of-public-hearing-2026-12-16',
        'agenda:935:2128' => 'sewer-commissioners-to-discuss-narrows-flow-progress-and-grant-application-anastasia-rudenko',
        'agenda:937:2130' => 'comprehensive-zoning-bylaw-review-and-revision-steering-committee-to-consider-a-recommendation-for-reappointment-of-the-following-members-jane-gleason',
    ];
    $agendaKey = newsroom_correction_source((string) ($row['agenda_url'] ?? ''), 'meeting_location');
    if (isset($previewByAgenda[$agendaKey])) {
        $edition = newsroom_verified_preview_correction($previewByAgenda[$agendaKey]);
        if ($edition !== null) {
            $row['location_name'] = $edition['location_name'] ?? $row['location_name'] ?? null;
            $row['story_summary'] = $edition['summary'];
            $row['story_dek'] = $edition['dek'];
        }
    }
    $bodyName = (string) ($row['body_name'] ?? '');
    $signal = newsroom_body_signal($bodyName);
    $structured = newsroom_parse_json($row['agenda_structured_json'] ?? null);
    $sourceMeta = newsroom_parse_json($row['agenda_source_meta_json'] ?? null);
    if ($sourceMeta) {
        $structured['source_meta'] = array_merge(
            isset($structured['source_meta']) && is_array($structured['source_meta']) ? $structured['source_meta'] : [],
            $sourceMeta
        );
    }
    $remote = newsroom_remote_details($structured);
    if (isset($edition) && !empty($remote['join_url'])) {
        [$remote] = newsroom_correction_preview_zoom(
            array_merge($row, ['story_type' => 'meeting_preview']), $remote, ''
        );
    }
    $locationName = newsroom_display_location(isset($row['location_name']) ? (string) $row['location_name'] : null);
    $correction = newsroom_correction_find(newsroom_correction_target('meeting_location', $row));
    if ($correction && $locationName === $correction['old_value']) {
        $locationName = newsroom_display_location($correction['new_value']);
    }
    return [
        'id' => $row['id'],
        'title' => newsroom_public_headline((string) $row['title']),
        'starts_at' => (string) $row['starts_at'],
        'body_name' => $signal['name'],
        'body_signal' => $signal,
        'location_name' => $locationName,
        'location_map_url' => newsroom_google_maps_url($locationName),
        'agenda_url' => newsroom_public_agenda_url(!empty($row['agenda_url']) ? (string) $row['agenda_url'] : (string) ($row['source_url'] ?? '')),
        'minutes_url' => !empty($row['minutes_url']) ? (string) $row['minutes_url'] : null,
        'remote' => $remote,
        'summary_text' => newsroom_public_summary((string) ($row['story_summary'] ?? $row['story_dek'] ?? $row['description'] ?? '')),
        'dek_text' => newsroom_public_summary((string) ($row['story_dek'] ?? '')),
    ];
}

/**
 * Serve the verified edition while the host worker regenerates the stored preview.
 * Always defer to revised agendas, reviewed stories, and newer stored copy.
 */
function newsroom_verified_preview_correction(string $slug): ?array
{
    $communitySlug = 'community-events-committee-to-discuss-matt-stanton-s-wareham-veterans-day-organization-inc-veterans-day-parade-5-000-00';
    $verified = [
        'conservation-commission-to-meet-and-consider-lanlois-15-eighth-ave-noi-203-the-proposed-work-consists-of-improvements-to-an-existing-single-family-dwelling' => [
            'date' => '2027-01-06',
            'source' => 'agenda:954:2148',
            'original' => 'Conservation Commission to Meet and Consider Lanlois, 15 Eighth Ave - NOI - 203 - The proposed work consists of improvements to an existing single - family dwelling',
            'headline' => 'Conservation Commission to hear plans for Hamilton Beach and Cranberry Highway gas station',
            'summary' => 'The January 6 agenda includes a continued hearing on adding sand at Hamilton Beach and a proposal for new drainage and a store expansion at 2889 Cranberry Highway.',
            'details' => 'The Hamilton Beach Association proposes placing sand between Turner and Glen avenues. The gas station application calls for a 10-by-34-foot addition and a 2,000-gallon oil and grit separator. Other hearings cover a second-floor addition at 15 Eighth Avenue and a plunge pool at 4 Onset Avenue.',
            'next_step' => 'The hearings begin Wednesday, January 6, at 6 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom.',
        ],
        'school-committee-to-hear-1-call-the-joint-public-hearing-to-order' => [
            'date' => '2027-01-07',
            'source' => 'agenda:952:2146',
            'original' => 'School Committee to Hear 1. Call the Joint Public Hearing to Order',
            'headline' => 'Wareham sets January 7 public hearing on the fiscal 2028 school budget',
            'summary' => 'The School Committee, Select Board and Finance Committee will meet Thursday, January 7, in Room 520 of the Multi-Service Center, 48 Marion Road. The joint meeting starts at 6:30 p.m., with the school budget hearing scheduled for 6:35.',
            'details' => 'Residents can comment on the proposed fiscal 2028 school budget at the joint hearing. The posted agenda schedules the hearing after roll call and the pledge of allegiance.',
            'next_step' => 'The budget hearing is scheduled for 6:35 p.m.',
        ],
        'council-on-aging-to-discuss-friends-of-coa-report-2027-01-07' => [
            'date' => '2027-01-07',
            'source' => 'agenda:950:2144',
            'original' => 'Council on Aging to Discuss FRIENDS Of COA REPORT',
            'headline' => 'Council on Aging to discuss veterans parking and board recruitment',
            'summary' => 'The Council on Aging board will meet Thursday, January 7, at 10 a.m. in Room 520 of the Multi-Service Center, 48 Marion Road. Veterans parking and recruitment of associate board members are on the agenda.',
            'details' => 'Residents may speak for up to two minutes about matters outside the posted agenda. The board will also consider minutes from earlier meetings and hear reports from the chair, the director and the Friends of the Council on Aging.',
            'next_step' => 'The board lists veterans parking under old business and associate member recruitment under new business.',
        ],
        'wareham-veterans-council-to-discuss-november-23-2026-next-meeting-date-jan-11-202-7-future-meetings-second-monday-of-month-attested' => [
            'date' => '2027-01-04',
            'source' => 'agenda:944:2138',
            'original' => 'Wareham Veterans Council to Discuss November 23, 2026 Next meeting date - Jan 11, 202 7, Future Meetings Second Monday of Month Attested __________________',
            'headline' => 'Veterans Council to discuss Purple Heart signs and family banners',
            'summary' => 'The Wareham Veterans Council will discuss Purple Heart community signs and hear a family banner presentation on Monday, January 4, at 3:30 p.m. in Room 328 of the Multi-Service Center.',
            'details' => 'The agenda also calls for forming a committee to plan a veterans memorial project at Town Hall with help from the parade committee. The posted agenda gives 46 Marion Road for the Multi-Service Center. The town calendar gives 48 Marion Road. Both specify Room 328.',
            'next_step' => 'The council may approve four sets of previous minutes. Its agenda lists January 11 as the following meeting.',
            'location' => 'Multi-Service Center, Room 328, Wareham, MA',
            'incorrect_context' => '6 Marion Road',
        ],
        'cultural-council-to-review-continue-process-of-voting-due-to-not-being-able-to-complete-in-previous-meeting-council-to-review-deliberate-and-vot' => [
            'date' => '2026-12-15',
            'source' => 'agenda:938:2131',
            'original' => 'Cultural Council to Review Continue process of voting due to not being able to complete in previous meeting: Council to review, deliberate, and vot',
            'headline' => 'Cultural Council to resume grant votes with $13,400 spending cap',
            'summary' => 'The Wareham Cultural Council will resume voting on fiscal 2027 grants on Tuesday, December 15, at 5:30 p.m. in Room 24 at Town Hall, 54 Marion Road.',
            'details' => 'The council did not finish voting at its previous meeting. The $13,400 limit applies to all awards combined. Members will weigh applications against local funding priorities and guidelines.',
            'next_step' => 'The agenda does not list individual applicants or award amounts. The council’s votes will determine which projects receive funding.',
        ],
        'planning-board-to-review-5-tow-road-r-j-motto-inc-requesting-to-construct-50-x100-structure-with-4-contractor-bays-and-associated-parking-lot-site-plan' => [
            'date' => '2026-12-14',
            'source' => 'agenda:939:2132',
            'original' => 'Planning Board to Review 5 Tow Road - R.J. Motto Inc. Requesting To Construct 50\' X100\' Structure With 4 Contractor Bays And Associated Parking Lot Site Plan',
            'headline' => 'Planning Board to review Onset Avenue store and Tow Road contractor bays',
            'summary' => 'A drive-through convenience store at 447 Onset Avenue and four contractor bays at 5 Tow Road are on the Planning Board’s agenda for Monday, December 14, at 6 p.m.',
            'details' => 'The Onset Avenue proposal calls for a 3,845-square-foot store, four fuel dispensers and a separate diesel dispenser. R.J. Motto Inc. proposes a 50-by-100-foot building and parking at 5 Tow Road. The board meets in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom.',
            'next_step' => 'The board also has a request to postpone the solar hearing for 320 County Road. The Conservation Commission has a separate hearing on 447 Onset Avenue on December 16.',
        ],
        'select-board-to-discuss-comprehensive-zoning-bylaw-review-and-revision-steering-committee-seat' => [
            'date' => '2026-12-15',
            'source' => 'agenda:940:2133',
            'original' => 'Select Board to Discuss Comprehensive Zoning Bylaw Review And Revision Steering Committee Seat',
            'headline' => 'Select Board to consider vendor fees and $1,500 for senior center flooring',
            'summary' => 'The Wareham Select Board may vote Tuesday, December 15, on vendor fees and whether to accept a $1,500 donation from Salerno’s for flooring at the Council on Aging.',
            'details' => 'The board also plans to interview Elizabeth Arone for the zoning bylaw steering committee and consider six reappointments. The meeting starts at 7 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, with Zoom access.',
            'next_step' => 'The agenda gives no proposed fee amounts. The zoning committee terms under consideration would run through December 31, 2027.',
        ],
        'conservation-commission-to-hear-notice-of-public-hearing-2026-12-16' => [
            'date' => '2026-12-16',
            'source' => 'agenda:941:2134',
            'original' => 'Conservation Commission to Hear Notice of Public Hearing',
            'headline' => 'Conservation Commission to revisit Hamilton Beach and Onset Avenue plans',
            'summary' => 'The Conservation Commission will resume hearings Wednesday, December 16, on replacing sand at Hamilton Beach and building a convenience store and fuel station at 447 Onset Avenue.',
            'details' => 'The Hamilton Beach Association proposes adding sand to eroded areas between Turner and Glen avenues. The Onset Avenue plan includes a drive-through and separate diesel fueling area. The commission meets at 6 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom.',
            'next_step' => 'The amended agenda adds a request for a certificate of compliance at 192 Swifts Beach Road. The Hamilton Beach and Onset Avenue hearings remain on the agenda.',
        ],
        'comprehensive-zoning-bylaw-review-and-revision-steering-committee-to-consider-a-recommendation-for-reappointment-of-the-following-members-jane-gleason' => [
            'date' => '2026-12-14',
            'source' => 'agenda:937:2130',
            'next_step' => 'The Select Board’s December 15 agenda calls for an interview with Elizabeth Arone and possible votes on her appointment and six reappointments. That meeting is scheduled for 7 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road.',
            'original' => 'Comprehensive Zoning Bylaw Review and Revision Steering Committee to Consider a. Recommendation for reappointment of the following members: Jane Gleason',
            'headline' => 'Zoning bylaw committee to hear revision update and weigh membership recommendations',
            'summary' => 'The zoning bylaw steering committee will hear Judi Barrett’s report on the revision and its next steps on Monday, December 14, at 2 p.m.',
            'details' => 'The committee will consider recommending six members for reappointment and Elizabeth Arone for appointment. It meets in Room 24 of Memorial Town Hall, 54 Marion Road, and on Zoom, webinar ID 991 5146 7489.',
        ],
        'sewer-commissioners-to-discuss-narrows-flow-progress-and-grant-application-anastasia-rudenko' => [
            'date' => '2026-12-10',
            'source' => 'agenda:935:2128',
            'original' => 'Sewer Commissioners to Discuss Narrows Flow Progress and Grant application – Anastasia Rudenko',
            'headline' => 'Sewer commissioners to consider two lift station upgrades before Narrows workshop',
            'summary' => 'Sewer commissioners will consider upgrades to the Riverside and North Street lift stations at 2 p.m. Thursday, December 10. A separate 2:30 p.m. workshop covers Narrows flow and a grant application.',
            'details' => 'Both sessions take place in Room 520 of the Multi-Service Center, 48 Marion Road. The 2 p.m. agenda also lists the abatement policy, a waterline update and an agreement for the second phase of water pollution control facility improvements.',
        ],
    ];
    $verifiedCopy = $verified[$slug] ?? null;
    $isCommunity = $slug === $communitySlug;
    $isZoning = $slug === 'zoning-board-of-appeals-to-hear-5-tow-road-special-permit';
    if (!$verifiedCopy && !$isCommunity && !$isZoning && $slug !== 'affordable-housing-trust-to-discuss-discussion-and-and-possible-vote') {
        return null;
    }
    static $editions = [];
    if (array_key_exists($slug, $editions)) {
        return $editions[$slug];
    }
    $rows = newsroom_db_read(
        'SELECT s.headline, COALESCE(d.document_url, ma.source_url) AS agenda_url
           FROM stories s
           JOIN meetings m ON m.id = s.meeting_id
           JOIN meeting_artifacts ma ON ma.meeting_id = m.id AND ma.artifact_type = "agenda"
           LEFT JOIN documents d ON d.id = ma.document_id
          WHERE s.slug = :slug AND s.story_type = "meeting_preview" AND s.publish_status = "published"
            AND m.meeting_date = :meeting_date
            AND NOT EXISTS (SELECT 1 FROM publication_reviews pr WHERE pr.story_id = s.id)
          ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC LIMIT 1',
        [':slug' => $slug, ':meeting_date' => $verifiedCopy['date'] ?? ($isCommunity ? '2026-12-07' : ($isZoning ? '2026-12-09' : '2026-12-08'))]
    );
    $editions[$slug] = null;
    $record = $rows[0] ?? [];
    if ($verifiedCopy !== null) {
        $acceptedHeadlines = [$verifiedCopy['original']];
        if (isset($verifiedCopy['incorrect_context'])) {
            $acceptedHeadlines[] = $verifiedCopy['headline'];
        }
        if (newsroom_correction_source((string) ($record['agenda_url'] ?? ''), 'meeting_location') !== $verifiedCopy['source']
            || !in_array(newsroom_public_headline((string) ($record['headline'] ?? '')), $acceptedHeadlines, true)) {
            return null;
        }
        $edition = [
            'headline' => $verifiedCopy['headline'], 'dek' => $verifiedCopy['summary'],
            'next_step' => $verifiedCopy['next_step'] ?? null,
            'summary' => $verifiedCopy['summary'], 'body_html' => '<p>' . htmlspecialchars($verifiedCopy['details']) . '</p>',
        ];
        if (isset($verifiedCopy['location'])) {
            $edition['location_name'] = $verifiedCopy['location'];
            $edition['incorrect_context'] = $verifiedCopy['incorrect_context'];
            $edition['correction'] = newsroom_correction_note([
                'note' => 'An earlier version misstated the meeting location and treated a date from the minutes as an agenda item. The meeting is in Room 328 of the Multi-Service Center.',
                'evidence_url' => $record['agenda_url'], 'created_at' => '2026-12-15',
            ]);
        }
        if ($verifiedCopy['source'] === 'agenda:935:2128') {
            $edition['correction'] = newsroom_correction_note([
                'note' => 'An earlier version placed the Narrows grant application on the 2 p.m. agenda. It appears on the separate 2:30 p.m. workshop agenda.',
                'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Agenda/_12102026-1544?packet=true', 'created_at' => '2026-12-10',
            ]);
        }
        return $editions[$slug] = $edition;
    }
    if ($isZoning) {
        if (newsroom_correction_source((string) ($record['agenda_url'] ?? ''), 'meeting_location') !== 'agenda:933:2122'
            || $record['headline'] !== 'Zoning Board of Appeals to Hear 5 Tow Road Special Permit') {
            return null;
        }
        return $editions[$slug] = [
            'headline' => 'Zoning board to hear three requests on December 9',
            'dek' => 'The Zoning Board of Appeals will hear a variance request for 12 Old Onset Road and special permit requests for 5 Tow Road and 32 North Carver Road.',
            'summary' => 'The Zoning Board of Appeals will hear a variance request for 12 Old Onset Road and special permit requests for 5 Tow Road and 32 North Carver Road.',
            'body_html' => '<p>The hearings begin at 6:30 p.m. Wednesday, December 9, in Room 520 of the Multi-Service Center, 48 Marion Road. The town also offers a Zoom connection.</p><p>The 12 Old Onset Road hearing is case 26-61. The 5 Tow Road and 32 North Carver Road hearings are cases 26-62 and 26-63. Members will also consider the 2027 public hearing schedule.</p>',
            'correction' => newsroom_correction_note([
                'note' => 'An earlier version mixed entries from the board’s future hearing schedule into the December 9 agenda.',
                'evidence_url' => $record['agenda_url'], 'created_at' => '2026-12-08',
            ]),
        ];
    }
    if ($isCommunity) {
        if (newsroom_correction_source((string) ($record['agenda_url'] ?? ''), 'meeting_location') !== 'agenda:931:2120'
            || stripos((string) ($record['headline'] ?? ''), 'MATT STANTON') === false) {
            return null;
        }
        return $editions[$slug] = [
            'headline' => 'Community Events Committee to review parade reimbursement and senior luncheon requests',
            'dek' => 'The committee meets Monday, December 7, at 6 p.m. in Room 24 at Town Hall, 54 Marion Road.',
            'summary' => 'Members may vote on requests for two Council on Aging luncheons and on reimbursements for the Veterans Day parade and a craft fair.',
            'body_html' => '<p>Friends of Wareham COA seeks $175 for a January luncheon and $305 for a Valentine’s Day luncheon. The group also requests $1,196.25 in reimbursement for a craft fair and bake sale.</p><p>The posted agenda lists the same $5,000 Veterans Day parade reimbursement twice. It does not say whether the entries represent separate expenses.</p>',
        ];
    }
    if (newsroom_correction_source((string) ($record['agenda_url'] ?? ''), 'meeting_location') !== 'agenda:930:2089'
        || stripos((string) ($record['headline'] ?? ''), 'possible vote') === false) {
        return null;
    }
    $copy = [
        'headline' => 'Affordable Housing Trust to hear Cranberry Manor and Cromesett Landing proposals',
        'dek' => 'Two housing projects are on the agenda for the trust’s December 8 meeting.',
        'summary' => 'The trust has scheduled presentations on the second phase of Cranberry Manor and on Cromesett Landing at 28 Nicolas Drive. The agenda allows for a vote after each presentation.',
        'body_html' => '<p>Noelle Humphries is scheduled to present the second phase of Cranberry Manor. Carol Marine of CHAPA is scheduled to present Cromesett Landing. The agenda does not specify what action the trust might take on either request.</p>'
            . '<p>Members will also discuss town properties that could be developed for affordable housing and receive an update on 6 Chapel Lane.</p>'
            . '<p>The meeting is scheduled for 9 a.m. Tuesday, December 8, in Room 27 at Town Hall, 54 Marion Road.</p>',
        'correction' => newsroom_correction_note([
            'note' => 'An earlier version omitted the names of the two project requests.',
            'evidence_url' => $record['agenda_url'],
            'created_at' => '2026-12-04',
        ]),
    ];
    return $editions[$slug] = $copy;
}

function newsroom_recent_story_presenter(array $row): array
{
    $row = array_replace($row, newsroom_verified_preview_correction((string) ($row['slug'] ?? '')) ?? []);
    $row['headline'] = newsroom_public_headline((string) ($row['headline'] ?? ''));
    $row['dek'] = newsroom_public_summary((string) ($row['dek'] ?? ''));
    $row['summary'] = newsroom_public_summary((string) ($row['summary'] ?? ''));
    $row['body_name'] = newsroom_public_body_name((string) ($row['body_name'] ?? ''));

    return array_merge($row, [
        'meta' => newsroom_story_meta_presenter($row),
        'topics' => newsroom_parse_topics($row['topic_tags_json'] ?? null),
        'label' => newsroom_story_label($row),
        'byline' => newsroom_story_byline($row),
    ]);
}

function newsroom_corrected_event_description(array $row, string $description): array
{
    $correction = newsroom_correction_find(newsroom_correction_target('event_zoom', $row));
    $correctionNote = $remoteJoinUrl = null;
    if ($correction && newsroom_correction_zoom_valid($correction['new_value'])) {
        $corrected = newsroom_correction_replace_link($description, $correction['old_value'], $correction['new_value']);
        if ($corrected !== $description || newsroom_correction_replace_link($corrected, $correction['new_value'], '') !== $corrected) {
            $remoteJoinUrl = $correction['new_value'];
        }
        if ($corrected !== $description) {
            $description = $corrected;
            $correctionNote = newsroom_correction_note($correction);
        }
    }

    return [$description, $remoteJoinUrl, $correctionNote];
}

/** Match the one town listing whose heading conflicts with its attached agenda. */
function newsroom_school_council_correction(array $row): ?array
{
    $target = newsroom_correction_target('event_zoom', $row);
    if (($target['target'] ?? '') !== '257009:2026-12-03'
        || ($target['source_key'] ?? '') !== 'calendar:2066'
        || ($row['starts_at'] ?? '') !== '2026-12-03 17:00:00'
        || ($row['title'] ?? '') !== 'Middle School Council Meeting Agenda 12-08-26'
        || !in_array(newsroom_display_location((string) ($row['address_text'] ?? $row['location_name'] ?? '')),
            ['Google Meet Meeting See Agenda for Details Wareham, MA 02571'], true)
        || preg_match('~https?://|meet\.google\.com~i', (string) ($row['description'] ?? ''))) {
        return null;
    }
    return [
        'title' => 'Wareham Middle School Council Meeting, December 3',
        'summary' => 'The Wareham Middle School Council meets virtually on Thursday, December 3, 2026 at 5:00 PM.',
        'join_url' => 'https://meet.google.com/jgt-nadg-xue',
        'note' => newsroom_correction_note([
            'note' => 'The title previously said December 8. The town calendar and school agenda confirm December 3 at 5 p.m. The agenda provides the Google Meet link.',
            'evidence_url' => 'https://www.wareham.gov/DocumentCenter/View/9404',
            'created_at' => '2026-12-02',
        ]),
    ];
}

/** Match the imported Upper Cape Tech listing whose venue disagrees with the official agenda. */
function newsroom_upper_cape_venue_correction(array $row): ?array
{
    $target = newsroom_correction_target('event_zoom', $row);
    $old = '220 Sandwich Road Canalside Dining room Wareham, MA 02571';
    if (($target['target'] ?? '') !== '258187:2026-12-10'
        || ($target['source_key'] ?? '') !== 'calendar:2072'
        || ($row['starts_at'] ?? '') !== '2026-12-10 18:15:00'
        || strcasecmp(newsroom_display_location((string) ($row['address_text'] ?? $row['location_name'] ?? '')), $old) !== 0) {
        return null;
    }
    return [
        'old' => $old,
        'location' => 'Canalside Dining Room, 220 Sandwich Road, Bourne, MA 02532',
        'note' => newsroom_correction_note([
            'note' => 'The listing previously gave Wareham as the town. The official agenda places the meeting in Bourne.',
            'evidence_url' => 'https://www.bourne-ma.gov/AgendaCenter/ViewFile/Agenda/_12102026-1544?packet=true',
            'created_at' => '2026-12-03',
        ]),
    ];
}

/** Verified against Wareham's calendar listings and linked agendas. Defer to changed source copy or dates. */
function newsroom_verified_event_copy(array $row, string $description): ?array
{
    $editions = [
        '2107' => [
            'start' => '2027-02-06 17:30:00',
            'source_title' => 'Onset Bay Association Chili Contest',
            'digest' => '4c356866747cbd8029b0fdcbf06f8726d136590f885415721ace032b9c26dec3',
            'title' => 'Onset Bay Association seeks entries for February 6 chili contest',
            'summary' => 'The Onset Bay Association lists its chili contest for Saturday, February 6, at 5:30 p.m. at Stone Path Malt, 11 Kendrick Road. The entry fee for cooks is $25.',
            'details' => 'Entrants may bring two helpers at no extra charge. The association provides a table and serving supplies for each entry. Spectator tickets will be announced separately.',
        ],
        '2110' => [
            'start' => '2027-01-06 18:00:00',
            'source_title' => 'Conservation Commission Notice of Public Hearing Meeting Agenda 1-6-2027',
            'digest' => 'f969b0979c80e450c4c05e44a4e1fb7e27fcbcc33b56de52323140a4b37b61d6',
            'title' => 'Conservation hearings scheduled for January 6',
            'summary' => 'The January 6 agenda includes a continued hearing on adding sand at Hamilton Beach and a proposal for new drainage and a store expansion at 2889 Cranberry Highway.',
            'details' => 'The hearings begin at 6 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road. Remote attendees can use Zoom meeting ID 853 8740 2955 and passcode 042547.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9538',
            'zoom_url' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT09',
            'location' => 'Multi-Service Center, Room 520, 48 Marion Road, Wareham, MA',
        ],
        '2111' => [
            'start' => '2027-01-07 18:30:00',
            'source_title' => 'Select Board Joint Meeting with School and Finance Committee Agenda 01-7-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Three boards to convene for January 7 school budget hearing',
            'summary' => 'The Select Board, School Committee and Finance Committee meet at 6:30 p.m. Thursday, January 7, in Room 520 of the Multi-Service Center, 48 Marion Road.',
            'details' => 'The School Committee schedules the public hearing on the fiscal 2028 school budget for 6:35 p.m.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9539',
        ],
        '2112' => [
            'start' => '2027-01-04 17:30:00',
            'source_title' => 'Wareham Board of Water Commissioners Meeting Agenda 01-04-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Water commissioners to consider Glen Charlie tank inspection and cleaning',
            'summary' => 'The water commissioners will consider a purchase order for inspection and interior cleaning of the Glen Charlie tank on Monday, January 4, at 5:30 p.m. at 2550 Cranberry Highway.',
            'details' => 'The agenda also lists the quarterly hazard mitigation grant report and a request for a flooring quote for the Water Department office.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9541',
        ],
        '2113' => [
            'start' => '2027-01-05 19:00:00',
            'source_title' => 'Select Board Meeting Agenda 1-5-2027',
            'digest' => 'e9f1ae401dc4c1715887138daf365bf39b2c3acea47139969e2d6a6006ded5f5',
            'title' => 'Select Board to consider town meeting article on a data center moratorium',
            'summary' => 'The Select Board will consider whether to put a data center moratorium before a spring or fall Town Meeting. The board meets Tuesday, January 5, at 7 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom.',
            'details' => 'The agenda also lists a possible vote on the plastic bag ban and renewal of an agreement to use the Lakeville Animal Shelter.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9545',
            'zoom_url' => 'https://us02web.zoom.us/j/83258925070?pwd=dzh3SmlzTzBLaG1teEJmakpZb2lsZz09',
            'location' => 'Multi-Service Center, Room 520, 48 Marion Road, Wareham, MA',
        ],
        '2109' => [
            'start' => '2026-12-29 10:00:00',
            'digest' => '81ece826fc507f76c50d9e310c605f42462664e4026da664c6507c3f09d2cb13',
            'title' => 'Library foundation listed two days of mini golf at Wareham Free Library',
            'summary' => 'The Wareham Library Foundation scheduled an 18-hole mini golf course inside the library at 59 Marion Road for December 28 and 29. The foundation listed a donation of $5 per person per round.',
            'details' => 'The posted hours were 5 to 7 p.m. Monday and 10 a.m. to 2 p.m. Tuesday. Families and businesses could sponsor a hole for $100 and design an obstacle.',
        ],
        '2105' => [
            'start' => '2026-12-30 10:00:00',
            'source_title' => 'Wareham Fire District Board of Engineers Meeting Agenda 12-30-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Call firefighter and EMT stipend on December 30 fire district agenda',
            'summary' => 'The December 30 agenda listed a stipend for call firefighters and EMTs. The Wareham Fire District Board of Engineers scheduled the meeting for 10 a.m. at 273 Main Street.',
            'details' => 'The agenda gave no proposed dollar amount. It also listed approval of minutes and member reports.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9530',
        ],
        '2106' => [
            'start' => '2027-01-07 17:00:00',
            'source_title' => 'Wareham Middle School Council Meeting Agenda 1-7-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Middle School Council to review attendance and the fiscal 2028 budget',
            'summary' => 'The Wareham Middle School Council meets Thursday, January 7, at 5 p.m. on Google Meet. The agenda includes enrollment, student attendance, midyear discipline data and a fiscal 2028 budget update.',
            'details' => 'The council will also discuss family communication and a fourth-grade tour of the middle school. The agenda lists March 4 as the next council meeting.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9531',
            'meet_url' => 'https://meet.google.com/ycu-xoqo-one',
        ],
        '2108' => [
            'start' => '2026-12-30 14:00:00',
            'source_title' => 'Board of Sewer Commissioners Meeting Agenda 12-30-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'December 30 sewer board meeting notice',
            'summary' => 'The Board of Sewer Commissioners scheduled its December 30 meeting for 2 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road.',
            'details' => 'The notice listed WCTV coverage on Comcast channel 26 and Verizon channel 29. The board lists its next meeting and workshop for January 14 at 2 p.m. in the same room.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9533',
        ],
        '2104' => [
            'start' => '2027-01-07 18:30:00',
            'source_title' => 'School Committee Meeting and Joint Public Hearing Agenda 01/07/2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Wareham sets January 7 public hearing on the fiscal 2028 school budget',
            'summary' => 'The School Committee, Select Board and Finance Committee will meet Thursday, January 7, in Room 520 of the Multi-Service Center, 48 Marion Road. The joint meeting starts at 6:30 p.m., with the school budget hearing scheduled for 6:35.',
            'details' => 'Residents can comment on the proposed fiscal 2028 school budget at the joint hearing. The posted agenda schedules the hearing after roll call and the pledge of allegiance.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9522',
        ],
        '2103' => [
            'start' => '2027-01-07 10:00:00',
            'source_title' => 'Council on Aging Board Meeting Agenda 01-07-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Council on Aging to discuss veterans parking and board recruitment',
            'summary' => 'The Council on Aging board will meet Thursday, January 7, at 10 a.m. in Room 520 of the Multi-Service Center, 48 Marion Road. Veterans parking and recruitment of associate board members are on the agenda.',
            'details' => 'Residents may speak for up to two minutes about matters outside the posted agenda. The board will also consider minutes from earlier meetings and hear reports from the chair, the director and the Friends of the Council on Aging.',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9521',
        ],
        '2076' => [
            'start' => '2026-12-12 09:00:00',
            'source_title' => "St. Margaret's Christmas Fair",
            'source_location' => "St. Margaret's Church 141 Main Street Buzzards Bay, MA 02532",
            'location' => "St. Margaret's Parish Hall, 141 Main Street, Buzzards Bay, MA 02532",
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'summary' => 'The Christmas fair runs from 9 a.m. to 3 p.m. Saturday, December 12, at St. Margaret’s Parish Hall, 141 Main Street in Buzzards Bay.',
            'details' => 'The parish lists a bake sale, food court and music with a DJ. Proceeds benefit St. Margaret’s and St. Mary’s churches.',
        ],
        '2089' => [
            'start' => '2026-12-15 17:30:00',
            'source_title' => 'Cultural Council Meeting Agenda 12-15-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Cultural Council to resume grant votes with $13,400 spending cap',
            'summary' => 'The Wareham Cultural Council will resume voting on fiscal 2027 grants on Tuesday, December 15, at 5:30 p.m. in Room 24 at Town Hall, 54 Marion Road.',
            'details' => 'The council did not finish voting at its previous meeting. The $13,400 limit applies to all awards combined. Members will weigh applications against local funding priorities and guidelines.',
        ],
        '2090' => [
            'start' => '2026-12-17 16:00:00',
            'source_title' => 'Onset Fire District Office of the Prudential Committee Meeting Agenda 12-17-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Onset Fire District committee to discuss 5–9 East Central Avenue',
            'summary' => 'The Onset Fire District’s Prudential Committee may vote on 5–9 East Central Avenue when it meets Thursday, December 17, at 4 p.m. at 15 Sand Pond Road in Onset.',
            'details' => 'The agenda gives no details about the proposed action. The committee will also hear reports from the fire chief and clerk-treasurer and review minutes from the November 19 tax classification hearing.',
        ],
        '2091' => [
            'start' => '2026-12-14 18:00:00',
            'source_title' => 'Planning Board Meeting Agenda 12-14-2026',
            'digest' => 'db6a54b288249dcef9e3a40587ce7b2bcd8388cf32e71bd66f2f7c9edcfc3ac3',
            'title' => 'Planning Board to review Onset Avenue store and Tow Road contractor bays',
            'summary' => 'A drive-through convenience store at 447 Onset Avenue and four contractor bays at 5 Tow Road are on the Planning Board’s agenda for Monday, December 14, at 6 p.m.',
            'details' => 'The Onset Avenue proposal calls for a 3,845-square-foot store, four fuel dispensers and a separate diesel dispenser. R.J. Motto Inc. proposes a 50-by-100-foot building and parking at 5 Tow Road. The board meets in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom.',
            'zoom_url' => 'https://us02web.zoom.us/j/87405894165?pwd=UTBWRFN1UHFTSHc4Ui9tWGw4bllxQT09',
        ],
        '2092' => [
            'start' => '2026-12-15 19:00:00',
            'source_title' => 'Select Board Meeting Agenda December 15, 2026',
            'digest' => 'e9f1ae401dc4c1715887138daf365bf39b2c3acea47139969e2d6a6006ded5f5',
            'title' => 'Select Board to consider vendor fees and $1,500 for senior center flooring',
            'summary' => 'The Wareham Select Board may vote Tuesday, December 15, on vendor fees and whether to accept a $1,500 donation from Salerno’s for flooring at the Council on Aging.',
            'details' => 'The board also plans to interview Elizabeth Arone for the zoning bylaw steering committee and consider six reappointments. The meeting starts at 7 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, with Zoom access.',
            'zoom_url' => 'https://us02web.zoom.us/j/83258925070?pwd=dzh3SmlzTzBLaG1teEJmakpZb2lsZz09',
        ],
        '2094' => [
            'start' => '2026-12-04 15:30:00',
            'source_title' => 'Veterans Council Meeting Agenda 01-04-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Date correction for the January 4 Veterans Council meeting',
            'summary' => 'The Wareham Veterans Council will discuss Purple Heart community signs and hear a family banner presentation on Monday, January 4, at 3:30 p.m. in Room 328 of the Multi-Service Center.',
            'details' => 'The town calendar dates this entry December 4. Its attached agenda and a second town calendar entry both give January 4 for the same meeting. The agenda gives 46 Marion Road and both calendar entries give 48. All identify Room 328.',
            'corrected_start' => '2027-01-04 15:30:00',
            'location' => 'Multi-Service Center, Room 328, Wareham, MA',
        ],
        '2095' => [
            'start' => '2027-01-04 15:30:00',
            'source_title' => 'Veterans Council Meeting Agenda 01-04-2027',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Veterans Council to discuss Purple Heart signs and family banners',
            'summary' => 'The Wareham Veterans Council will discuss Purple Heart community signs and hear a family banner presentation on Monday, January 4, at 3:30 p.m. in Room 328 of the Multi-Service Center.',
            'details' => 'The agenda also calls for forming a committee to plan a veterans memorial project at Town Hall with help from the parade committee. The posted agenda gives 46 Marion Road for the Multi-Service Center. The town calendar gives 48 Marion Road. Both specify Room 328.',
            'location' => 'Multi-Service Center, Room 328, Wareham, MA',
        ],
        '2097' => [
            'start' => '2026-12-17 17:00:00',
            'source_title' => 'Board of Assessors Meeting Agenda 12-17-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Assessors to review October minutes and hear director’s report',
            'summary' => 'The Board of Assessors meets Thursday, December 17, at 5 p.m. in Room 24 at 54 Marion Road.',
            'details' => 'The agenda includes the director’s report and the October 22 minutes. It also allows for review of motor vehicle and boat excise abatements if any come before the board.',
        ],
        '2099' => [
            'start' => '2026-12-16 18:00:00',
            'source_title' => '***Amended*** Wareham Fire District Prudential Committee Meeting Agenda 12-16-26',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Wareham Fire District committee to discuss policies and vote on bills',
            'summary' => 'The Wareham Fire District Prudential Committee meets Wednesday, December 16, at 6 p.m. at 2550 Cranberry Highway.',
            'details' => 'The amended agenda includes a report from Fire Chief John Kelley, discussion of committee policies, a vote on bills and purchase orders, and public comment. The committee plans to end the evening in executive session.',
        ],
        '637' => [
            'start' => '2026-12-25 00:00:00',
            'source_title' => 'Christmas Day',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Christmas week in Wareham: town office closures and recycling days',
            'summary' => 'Wareham’s Christmas schedule listed a Town Hall closure and an open Recycling Center on December 23, town office closures on December 24 and 25, and a Recycling Center closure on December 26.',
            'details' => 'For New Year’s week, the town lists the Recycling Center as open and the Department of Natural Resources as closed on Wednesday, December 30. Town Hall closes December 31, all town offices close January 1, and the Recycling Center closes January 2.',
            'location' => '',
            'public_source' => 'https://www.wareham.gov/AlertCenter.aspx#alertHeader_168',
            'all_day' => true,
        ],
        '632' => [
            'start' => '2027-01-01 00:00:00',
            'source_title' => 'New Year\'s Day',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Wareham posts New Year’s office closures and recycling days',
            'summary' => 'Wareham’s Department of Natural Resources is closed Wednesday, December 30. The Recycling Center is open that day and closed Saturday, January 2.',
            'details' => 'Town Hall closes Thursday, December 31. All town offices close Friday, January 1.',
            'location' => '',
            'public_source' => 'https://www.wareham.gov/AlertCenter.aspx#alertHeader_168',
            'all_day' => true,
        ],
        '2102' => [
            'start' => '2026-12-21 17:30:00',
            'source_title' => '***Revised*** Board of Water Commissioners Meeting Agenda 12-21-2026',
            'public_source' => 'https://www.wareham.gov/DocumentCenter/View/9511',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Draft budget and drinking-water report on December 21 water board agenda',
            'summary' => 'The December 21 agenda listed the water commissioners’ draft budget and draft Consumer Confidence Report for review. The meeting was scheduled for 5:30 p.m. at the Water Department office, 2550 Cranberry Highway.',
            'details' => 'The agenda lists a proposal to rescind an Aaxiom Concrete Sawing purchase order and a John Hoadley & Sons order for meter pits. The revised agenda lists the next meetings for Monday, January 4, and Tuesday, January 19, 2027, both at 5:30 p.m.',
        ],
        '2073' => [
            'start' => '2027-01-01 11:00:00',
            'source_title' => 'Onset Bay Polar Plunge',
            'digest' => '31f81c8c73cc35520677c2bf3b213d698e9b93dde54bea07affb53bedc114198',
            'title' => 'Onset Bay Polar Plunge starts at noon on New Year’s Day',
            'summary' => 'Check-in for the Onset Bay Polar Plunge runs from 11 to 11:45 a.m. Friday, January 1, at the Onset Bay Center, 186 Onset Avenue. The group enters the water at noon.',
            'details' => 'Participants must complete a waiver before the plunge. Spectators can watch from the beach or the pier. Music and food vendors stay until 1 p.m. The Onset Bay Center and Onset Bay Association welcome individuals and groups, and fundraising is optional.',
        ],
        '2101' => [
            'start' => '2026-12-19 13:00:00',
            'source_title' => '12 annual Christmas Dinner for the Seniors Veterans and those in need',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'December 19 Christmas dinner for seniors, veterans and neighbors in need',
            'summary' => 'The town calendar listed the 12th annual Christmas dinner for Saturday, December 19, from 1 to 3 p.m. at the Wareham Multi-Service Center, 48 Marion Road.',
            'details' => 'Organizers planned a hot meal and live Christmas music for local seniors, veterans and neighbors in need.',
        ],
        '2098' => [
            'start' => '2026-12-17 18:00:00',
            'source_title' => 'School Committee Executive Session and Meeting Agenda 12-17-2026',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Wareham schools outline $42.94 million budget to maintain current services',
            'summary' => 'Wareham Public Schools estimates it would cost $42.94 million to maintain staffing and services in fiscal 2028, up 4.04% from the approved fiscal 2027 budget. The district’s December 17 meeting packet lists a public budget hearing for January 7, 2027.',
            'details' => 'The district expects about $4.10 million in offsets, including grants and special education reimbursements, down from $4.64 million. That leaves $38.84 million to be covered by the town appropriation, an increase of $2.21 million, or 6.02%. The preliminary figures include existing contractual obligations. Additional raises for three employee bargaining units are still subject to negotiation.',
            'public_source' => 'https://drive.google.com/file/d/1hOdDD3KBe-pseQijXO9x_gT72iibSvHx/view',
        ],
        '2093' => [
            'start' => '2026-12-16 18:00:00',
            'source_title' => '***Amended*** Conservation Commission Public Hearing Meeting Agenda 12/16/2026',
            'digest' => 'a8b4b55f61f9d9eb1cf06617a598da879431484c338bc2a936ecc8b2a55a91c3',
            'title' => 'Conservation Commission to revisit Hamilton Beach and Onset Avenue plans',
            'summary' => 'The Conservation Commission will resume hearings Wednesday, December 16, on replacing sand at Hamilton Beach and building a convenience store and fuel station at 447 Onset Avenue.',
            'details' => 'The Hamilton Beach Association proposes adding sand to eroded areas between Turner and Glen avenues. The Onset Avenue plan includes a drive-through and separate diesel fueling area. The commission meets at 6 p.m. in Room 520 of the Multi-Service Center, 48 Marion Road, and on Zoom. The amended agenda adds a request for a certificate of compliance at 192 Swifts Beach Road.',
            'zoom_url' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT09',
        ],
        '2087' => [
            'start' => '2026-12-10 14:00:00',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Sewer commissioners to consider Riverside and North Street lift station upgrades',
            'summary' => 'Sewer commissioners meet at 2 p.m. Thursday, December 10, in Room 520 of the Multi-Service Center, 48 Marion Road.',
            'details' => 'The agenda also includes an abatement policy, a waterline update and an agreement for water pollution control facility improvements.',
        ],
        '2086' => [
            'start' => '2026-12-10 14:30:00',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Sewer workshop to cover Narrows flow and grant application',
            'summary' => 'Sewer commissioners will discuss Narrows flow and a grant application at a 2:30 p.m. workshop on Thursday, December 10.',
            'details' => 'The workshop follows the regular meeting in Room 520 of the Multi-Service Center, 48 Marion Road. The agenda also lists wastewater planning responsibilities and environmental justice.',
        ],
        '2088' => [
            'source_title' => 'Comprehensive Zoning Bylaw Review and Revision Steering Committee Meeting Agenda 12-14-2026',
            'source_location' => '54 Marion Road Room 24 and via Webinar Wareham, MA 02571',
            'location' => 'Memorial Town Hall, Room 24, 54 Marion Road, Wareham, MA',
            'start' => '2026-12-14 14:00:00',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'title' => 'Zoning bylaw committee to hear revision update and weigh membership recommendations',
            'summary' => 'The zoning bylaw steering committee will hear Judi Barrett’s report on the revision and its next steps on Monday, December 14, at 2 p.m.',
            'details' => 'The committee will consider recommending six members for reappointment and Elizabeth Arone for appointment. It meets in Room 24 of Memorial Town Hall, 54 Marion Road, and on Zoom, webinar ID 991 5146 7489.',
        ],
        '2078' => [
            'start' => '2026-12-10 09:00:00',
            'digest' => '21af0988c33d44c72b87645255de24e9776c88e263f2f8e2dfa057c731f52c99',
            'title' => 'Redevelopment Authority posts amended notice for December 10',
            'summary' => 'The town lists a 9 a.m. meeting Thursday, December 10, in Room 27 at Town Hall, 54 Marion Road, with Zoom access.',
            'details' => 'The packet contains a December 10 agenda and an attachment marked amended that is dated September 10. The two documents list different business. The December agenda lists storefront grants and festival funding.',
            'zoom_url' => 'https://zoom.us/j/93021432259?pwd=rRzPqyakvdKrmSKgII3C2iVH5PC05y.1',
            'source_title' => '***Amended*** Redevelopment Authority Meeting Agenda 12-10-2026',
        ],
        // Town agenda documents 9430, 9436 and 9452, checked December 7.
        '2085' => [
            'start' => '2026-12-09 18:30:00',
            'digest' => '18731fe0f40c06062b9f017bc5fbdbdd99093ee70ac2ba78db7a0c098996e9aa',
            'summary' => 'The Zoning Board of Appeals will hear a variance request for 12 Old Onset Road and special permit requests for 5 Tow Road and 32 North Carver Road.',
            'details' => 'The hearings begin at 6:30 p.m. Wednesday, December 9, in Room 520 of the Multi-Service Center, 48 Marion Road. The town also offers a Zoom connection.',
            'zoom_url' => 'https://us02web.zoom.us/j/86703244033?pwd=emZTQnlRZERybWpLY085LzJpWjRMQT09',
        ],
        '2075' => [
            'start' => '2026-12-07 17:30:00',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'summary' => 'The Board of Water Commissioners will discuss tank inspections and a preconstruction meeting for a hazard mitigation grant on Monday, December 7.',
            'details' => 'The board meets at 5:30 p.m. at 2550 Cranberry Highway. The agenda also lists Water Management Act tracking, monthly finances and public comments.',
        ],
        '2079' => [
            'start' => '2026-12-08 19:00:00',
            'digest' => '64ac9149436c059ae7a3c3bfbd8e07eee445c744bcbb4c119da89d3bf30a98e5',
            'summary' => 'The School Council will review student course requests and the timeline for new high school electives on Tuesday, December 8, at 7 p.m. via Google Meet.',
            'details' => 'The agenda also lists updates on the fiscal 2028 budget, the school improvement plan, clubs and athletics.',
            'meet_url' => 'https://meet.google.com/vvr-ixaw-bvs',
        ],
        '2083' => [
            'start' => '2026-12-07 18:00:00',
            'digest' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'summary' => 'The Community Events Committee meets at 6 p.m. Monday, December 7, in Room 24 at Town Hall to consider funding for senior luncheons and event reimbursements.',
            'details' => 'Friends of Wareham COA seeks $175 for a January luncheon, $305 for a Valentine’s Day luncheon and $1,196.25 for a craft fair and bake sale. The agenda lists the same $5,000 Veterans Day parade reimbursement twice.',
        ],
        '1992' => [
            'start' => '2026-12-07 19:00:00',
            'digest' => '92fc98c3344715cd714bb4a08e62877e6ea4fd4847f243c271a2e1edc4a289eb',
            'summary' => 'Irish harpist Áine Minogue brings winter solstice music and stories to Wareham Free Library on Monday, December 7, from 7 to 8 p.m.',
            'details' => 'The concert is free and open to adults ages 19 and up. No registration is required. The library closes at 5 p.m. and reopens for the concert at 6:30 p.m. in the Community Room, 59 Marion Road.',
        ],
        '2004' => [
            'start' => '2026-12-12 12:00:00',
            'digest' => 'bac38c7f92e227dd4d5dd396ec1f365faf9ab49d65bfff8622515671619443ca',
            'summary' => 'Christmas in the Village runs from noon to 4 p.m. Saturday, December 12, in Onset. The Glen Cove Hotel and Onset Bay Center will host vendor markets.',
            'details' => 'The Onset Bay Association lists a visit from Santa, face painting and balloon art. A free trolley will run during the event. Free parking is available at the Town Pier, 186 Onset Avenue, the Temple Lot on Union Avenue and the Hynes Lot, 248 Onset Avenue.',
        ],
        '2062' => [
            'start' => '2026-12-14 18:30:00',
            'source_title' => 'Charles Dickens - A Christmas Carol - Performance',
            'title' => 'Wareham Free Library hosts A Christmas Carol as a live radio play',
            'digest' => '26209133c0ed5bd64f28552ab3ced84d4a1b56a9f5bd6210223c46e1a4872e1b',
            'summary' => 'WatermelonAlligator Theatre Company performs A Christmas Carol as a radio play with music and live sound effects at Wareham Free Library on Monday, December 14, at 6:30 p.m.',
            'details' => 'Admission is free and no registration is required. The library closes at 5 p.m. and opens its doors for the performance at 6 p.m., at 59 Marion Road. The town calendar lists an 8 p.m. finish.',
        ],
    ];
    $url = parse_url((string) ($row['source_url'] ?? ''));
    if (!in_array(strtolower((string) ($url['host'] ?? '')), ['wareham.gov', 'www.wareham.gov'], true)
        || strtolower((string) ($url['path'] ?? '')) !== '/calendar.aspx') {
        return null;
    }
    parse_str($url['query'] ?? '', $params);
    $id = $params['EID'] ?? null;
    if (is_string($id) && preg_match('/^cancelled\\b|^canceled\\b/i', trim((string) ($row['title'] ?? '')))) {
        $start = strtotime((string) ($row['starts_at'] ?? ''));
        if ($start !== false) {
            return [
                'cancelled' => true,
                'summary' => 'The town has cancelled this event, originally scheduled for ' . date('l, F j \\a\\t g:i a', $start) . '.',
                'details' => $description !== '' ? $description : 'The town calendar carries the cancellation notice.',
            ];
        }
    }
    $edition = is_string($id) ? ($editions[$id] ?? null) : null;
    if (!$edition || ($row['starts_at'] ?? '') !== $edition['start']
        || (isset($edition['source_title']) && ($row['title'] ?? '') !== $edition['source_title'])
        || (isset($edition['source_location']) && newsroom_display_location($row['address_text'] ?? $row['location_name'] ?? null) !== $edition['source_location'])
        || hash('sha256', $description) !== $edition['digest']) {
        return null;
    }
    return $edition;
}

function newsroom_community_event_presenter(array $row): array
{
    $sourceType = trim((string) ($row['source_type'] ?? 'community_event'));
    $bodyName = trim((string) ($row['body_name'] ?? ''));
    $signal = newsroom_body_signal($bodyName !== '' ? $bodyName : ucwords(str_replace('_', ' ', $sourceType)));
    $locationName = newsroom_display_location((string) ($row['address_text'] ?? $row['location_name'] ?? ''));

    [$description, $remoteJoinUrl, $correctionNote] = newsroom_corrected_event_description(
        $row, newsroom_public_summary((string) ($row['description'] ?? ''))
    );
    $upperCape = newsroom_upper_cape_venue_correction($row);
    if ($upperCape !== null) {
        $locationName = $upperCape['location'];
        $description = str_ireplace($upperCape['old'], $upperCape['location'], $description);
        $correctionNote = $upperCape['note'];
    }
    $schoolCouncil = $remoteJoinUrl === null ? newsroom_school_council_correction($row) : null;
    if ($schoolCouncil !== null) {
        $locationName = 'Virtual via Google Meet';
        $description = $schoolCouncil['summary'];
        $remoteJoinUrl = $schoolCouncil['join_url'];
        $correctionNote = $schoolCouncil['note'];
    }

    $edition = newsroom_verified_event_copy($row, $description);
    $locationName = $edition['location'] ?? $locationName;
    $meetUrl = $edition['meet_url'] ?? ($schoolCouncil['join_url'] ?? null);
    if (!empty($edition['cancelled'])) {
        $locationName = '';
        $remoteJoinUrl = null;
        $meetUrl = null;
    }
    if ($meetUrl !== null) {
        $locationName = 'Virtual via Google Meet';
    }
    return [
        'id' => (int) $row['id'],
        'title' => $schoolCouncil['title'] ?? $edition['title'] ?? newsroom_public_headline((string) $row['title']),
        'slug' => (string) ($row['slug'] ?? ''),
        'local_url' => newsroom_community_event_url($row),
        'starts_at' => $edition['corrected_start'] ?? (string) $row['starts_at'],
        'ends_at' => isset($edition['corrected_start']) ? '' : (string) ($row['ends_at'] ?? ''),
        'location_name' => $locationName,
        'location_map_url' => $meetUrl === null ? newsroom_google_maps_url($locationName) : null,
        'source_url' => $edition['public_source'] ?? (string) $row['source_url'],
        'all_day' => !empty($edition['all_day']),
        'source_category' => (string) ($row['source_category'] ?? ''),
        'source_type' => $sourceType,
        'body_name' => newsroom_public_body_name($bodyName),
        'body_signal' => $signal,
        'description' => $edition['summary'] ?? $description,
        'verified_details' => $edition['details'] ?? null,
        'remote_join_url' => $meetUrl ?? $edition['zoom_url'] ?? $remoteJoinUrl,
        'cancelled' => !empty($edition['cancelled']),
        'remote_join_label' => $meetUrl === null ? 'Join on Zoom' : 'Join on Google Meet',
        'correction' => $correctionNote,
        'editorial_score' => (int) ($row['editorial_score'] ?? 0),
        'effective_score' => isset($row['effective_score']) ? (int) $row['effective_score'] : (int) ($row['score_override'] ?? $row['editorial_score'] ?? 0),
        'suggested_coverage_mode' => (string) ($row['suggested_coverage_mode'] ?? 'calendar_only'),
        'effective_coverage_mode' => (string) ($row['effective_coverage_mode'] ?? ($row['coverage_override'] ?? $row['suggested_coverage_mode'] ?? 'calendar_only')),
        'signal_summary' => newsroom_signal_summary($row['editorial_signals_json'] ?? null),
        'editorial_signals_json' => (string) ($row['editorial_signals_json'] ?? ''),
        'topics' => newsroom_parse_topics($row['topic_tags_json'] ?? null),
        'score_override' => isset($row['score_override']) ? (int) $row['score_override'] : null,
        'coverage_override' => (string) ($row['coverage_override'] ?? ''),
        'admin_notes' => (string) ($row['admin_notes'] ?? ''),
        'is_hidden' => !empty($row['is_hidden']),
        'label' => newsroom_event_label($row),
        'byline' => newsroom_event_byline($row),
        'event_tier' => newsroom_event_tier_data($row),
        'live_prep_notes' => (string) ($row['live_prep_notes'] ?? ''),
    ];
}

function newsroom_community_event_story_meta(array $event): array
{
    $parts = [];
    if (!empty($event['source_type'])) {
        $parts[] = ucwords(str_replace('_', ' ', (string) $event['source_type']));
    }
    if (!empty($event['source_category'])) {
        $parts[] = (string) $event['source_category'];
    }
    return $parts;
}

function newsroom_event_date_label(array $event, string $dateFormat = 'F j, Y'): string
{
    $timestamp = strtotime((string) ($event['starts_at'] ?? $event['occurs_at'] ?? ''));
    if ($timestamp === false) {
        return '';
    }
    $time = !empty($event['all_day']) ? 'All day' : date('g:i A', $timestamp);
    return $dateFormat === '' ? $time : date($dateFormat, $timestamp) . ' ' . $time;
}

function newsroom_community_event_summary(array $event): string
{
    if (!empty($event['verified_details'])) {
        return $event['description'];
    }
    $description = trim((string) ($event['description'] ?? ''));
    if ($description !== '') {
        $description = newsroom_truncate_text($description, 220);
        $startsAt = strtotime((string) ($event['starts_at'] ?? ''));
        if ($startsAt !== false) {
            return $description . ' The event is scheduled for ' . date('F j, Y \a\t g:i A', $startsAt) . '.';
        }
        return $description;
    }

    $startsAt = strtotime((string) ($event['starts_at'] ?? ''));
    if ($startsAt === false) {
        return '';
    }

    $title = trim((string) ($event['title'] ?? 'The event'));
    $location = trim((string) ($event['location_name'] ?? ''));
    $summary = $title . ' is scheduled for ' . date('F j, Y \a\t g:i A', $startsAt) . '.';
    if ($location !== '') {
        $summary .= ' It is listed for ' . $location . '.';
    }
    return $summary;
}

function newsroom_community_event_focus(array $event): string
{
    $description = trim((string) ($event['description'] ?? ''));
    if ($description !== '') {
        return newsroom_truncate_text($description, 320);
    }

    $title = trim((string) ($event['title'] ?? 'The event'));
    $startsAt = strtotime((string) ($event['starts_at'] ?? ''));
    $location = trim((string) ($event['location_name'] ?? ''));
    $parts = [];
    if ($startsAt !== false) {
        $parts[] = 'is scheduled for ' . date('F j, Y \a\t g:i A', $startsAt);
    }
    if ($location !== '') {
        $parts[] = 'will take place at ' . $location;
    }
    return $title . ($parts ? ' ' . newsroom_sentence_list($parts) . '.' : '.');
}

function newsroom_community_event_signal_items(array $event, int $limit = 4): array
{
    $signals = newsroom_sorted_signals($event['editorial_signals_json'] ?? null);
    $items = [];
    foreach ($signals as $signal) {
        $weight = (int) ($signal['weight'] ?? 0);
        $reason = trim((string) ($signal['reason'] ?? ''));
        if ($weight <= 0 || $reason === '') {
            continue;
        }
        $items[] = [
            'reason' => $reason,
            'weight' => $weight,
        ];
    }

    usort($items, static function (array $a, array $b): int {
        return $b['weight'] <=> $a['weight'];
    });

    return array_slice($items, 0, $limit);
}

function newsroom_community_event_brief_intro(array $event): string
{
    $title = trim((string) ($event['title'] ?? 'This event'));
    $startsAt = strtotime((string) ($event['starts_at'] ?? ''));
    $location = trim((string) ($event['location_name'] ?? ''));
    $lead = $title;

    if ($startsAt !== false) {
        $lead .= ' is scheduled for ' . date('F j, Y \a\t g:i A', $startsAt);
    }
    if ($location !== '') {
        $lead .= ' at ' . $location;
    }

    $focus = trim((string) ($event['description'] ?? ''));
    if ($focus !== '') {
        return $lead . '. ' . newsroom_truncate_text($focus, 240);
    }

    return $lead . '.';
}

function newsroom_public_event_reason(string $reason, array $event): ?string
{
    $clean = strtolower(trim($reason));
    $sourceType = strtolower((string) ($event['source_type'] ?? ''));
    $text = strtolower(trim((string) ($event['title'] ?? '') . ' ' . (string) ($event['description'] ?? '')));
    $map = [
        'annual local event' => 'an annual local tradition',
        'recurring local tradition' => 'a recurring local tradition',
        'competitive community event' => 'a competitive community event',
        'food-focused community draw' => 'a food-focused community draw',
        'live performance' => 'a live performance',
        'public performance' => 'a public performance',
        'public outdoor event' => 'an outdoor public program',
        'public educational event' => 'an educational public program',
        'community fundraiser or library event' => 'a community fundraiser or library program',
        'festival-style public event' => 'a festival-style public event',
        'formal public hearing' => 'a formal public hearing',
        'likely vote or formal action' => 'possible formal action',
        'budget-related public matter' => 'a budget matter',
        'land-use or zoning matter' => 'a land-use or zoning matter',
        'development review' => 'development review',
        'permit review' => 'permit review',
        'housing-related public matter' => 'a housing matter',
        'town meeting matter' => 'a Town Meeting connection',
        'public-policy matter' => 'a public-policy angle',
        'public-policy forum' => 'a public-policy forum',
        'community event' => 'a community gathering',
        'regional public meeting' => 'a regional public meeting',
        'holiday listing' => 'a holiday listing',
        'strong public or cultural appeal' => 'broad public or cultural appeal',
        'upcoming soon' => 'a timely date',
        'likely public attendance window' => 'an accessible public-attendance window',
    ];

    if ($clean === 'policy matter' && $sourceType === 'community_event' && strpos($text, 'policy') === false) {
        return null;
    }

    return $map[$clean] ?? ($clean !== '' ? $clean : null);
}

function newsroom_community_event_editorial_note(array $event): string
{
    if (($event['source_type'] ?? '') === 'official_meeting') {
        return 'This is a public meeting. See the official listing for attendance details.';
    }

    $text = strtolower(trim((string) ($event['title'] ?? '') . ' ' . (string) ($event['description'] ?? '')));
    if (preg_match('/\b(butterfly|trail|land trust|wildlife|conservation)\b/', $text)) {
        return 'This event stands out as a seasonal outdoor program tied to local land, wildlife, and conservation.';
    }

    if (preg_match('/\b(chili|cook[- ]?off|contest)\b/', $text)) {
        return 'This event stands out as a community gathering built around local food, competition, and public participation.';
    }

    if (preg_match('/\b(concert|orchestra|performance|festival)\b/', $text)) {
        return 'This event stands out for its public arts, culture, or festival appeal.';
    }

    $signals = newsroom_community_event_signal_items($event, 8);
    $reasons = [];
    foreach ($signals as $signal) {
        $publicReason = newsroom_public_event_reason((string) ($signal['reason'] ?? ''), $event);
        if ($publicReason !== null && !in_array($publicReason, $reasons, true)) {
            $reasons[] = $publicReason;
        }
        if (count($reasons) >= 3) {
            break;
        }
    }

    if (!$reasons) {
        return 'This listing stands out as a local item worth watching.';
    }

    return 'This event stands out because it combines ' . newsroom_sentence_list($reasons) . '.';
}

function newsroom_topic_overview(array $topic, array $bundle): string
{
    $storyCount = count($bundle['stories'] ?? []);
    $eventCount = count($bundle['events'] ?? []);
    $label = (string) ($topic['label'] ?? 'This topic');

    $parts = [];
    if ($storyCount > 0) {
        $parts[] = $storyCount . ' recent story' . ($storyCount === 1 ? '' : 'ies');
    }
    if ($eventCount > 0) {
        $parts[] = $eventCount . ' upcoming event' . ($eventCount === 1 ? '' : 's');
    }

    if ($parts) {
        return $label . ' coverage currently includes ' . newsroom_sentence_list($parts) . '.';
    }

    return $label . ' is tracked as a recurring local coverage area.';
}

function newsroom_story_next_steps(array $story): string
{
    $storyType = (string) ($story['story_type'] ?? '');
    $meetingDate = trim((string) ($story['meeting_date'] ?? ''));
    $meetingTime = trim((string) ($story['meeting_time'] ?? ''));
    $bodyName = trim((string) ($story['meta']['body_name'] ?? $story['body_name'] ?? 'the board'));
    $when = newsroom_format_meeting_datetime($meetingDate !== '' ? $meetingDate : null, $meetingTime !== '' ? $meetingTime : null, '');

    if ($storyType === 'meeting_preview') {
        $today = new DateTimeImmutable('today', new DateTimeZone('America/New_York'));
        if ($meetingDate !== '' && $meetingDate < $today->format('Y-m-d')) {
            return 'This preview describes the posted agenda. See the meeting record for any votes or decisions.';
        }
        if (!empty($story['next_step'])) {
            return $story['next_step'];
        }
        if ($when !== '') {
            return 'The meeting is scheduled for ' . $when . '. Check the official agenda for changes.';
        }
        return 'Check the official agenda for meeting details and any changes.';
    }

    if ($storyType === 'minutes_recap') {
        return 'The next step is to watch for follow-up votes, implementation steps, or agenda items that bring the issue back before ' . $bodyName . '.';
    }

    return 'The next step is to watch for follow-up actions, later agenda items, or posted records that advance the issue.';
}

function newsroom_story_related_bundle(array $story, int $storyLimit = 4, int $eventLimit = 4): array
{
    $topics = newsroom_parse_topics($story['topic_tags_json'] ?? null);
    if (!$topics || !newsroom_db_available()) {
        return ['topic' => null, 'stories' => [], 'events' => []];
    }

    $primaryTopic = $topics[0];
    $bundle = newsroom_topic_bundle((string) $primaryTopic['slug'], $storyLimit + 1, $eventLimit);
    $relatedStories = array_values(array_filter($bundle['stories'], static function (array $candidate) use ($story): bool {
        return (int) ($candidate['id'] ?? 0) !== (int) ($story['id'] ?? 0);
    }));

    return [
        'topic' => $primaryTopic,
        'stories' => array_slice($relatedStories, 0, $storyLimit),
        'events' => array_slice($bundle['events'], 0, $eventLimit),
    ];
}

function newsroom_event_related_bundle(array $event, int $storyLimit = 4, int $eventLimit = 4): array
{
    $topics = newsroom_parse_topics($event['topic_tags_json'] ?? null);
    if (!$topics || !newsroom_db_available()) {
        return ['topic' => null, 'stories' => [], 'events' => []];
    }

    $primaryTopic = $topics[0];
    $bundle = newsroom_topic_bundle((string) $primaryTopic['slug'], $storyLimit, $eventLimit + 1);
    $relatedEvents = array_values(array_filter($bundle['events'], static function (array $candidate) use ($event): bool {
        return (int) ($candidate['id'] ?? 0) !== (int) ($event['id'] ?? 0);
    }));

    return [
        'topic' => $primaryTopic,
        'stories' => array_slice($bundle['stories'], 0, $storyLimit),
        'events' => array_slice($relatedEvents, 0, $eventLimit),
    ];
}

function newsroom_story_is_homepage_eligible(array $row): bool
{
    $storyType = (string) ($row['story_type'] ?? '');
    if (in_array($storyType, ['editorial', 'column', 'letter'], true)) {
        return false;
    }

    $score = (int) ($row['score_override'] ?? $row['editorial_score'] ?? 0);
    $text = strtolower((string) ($row['headline'] ?? '') . ' ' . (string) ($row['summary'] ?? '') . ' ' . (string) ($row['dek'] ?? ''));
    $lowSignal = [
        'chair\'s report',
        'directors report',
        'director\'s report',
        'call meeting to order',
        'approval of minutes',
        'approve minutes',
        'any other business',
    ];
    foreach ($lowSignal as $needle) {
        if (strpos($text, $needle) !== false && $score < 60) {
            return false;
        }
    }

    return true;
}

/** The database stores meeting schedules in Wareham wall time and worker timestamps in UTC. */
function newsroom_local_now_sql(): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone('America/New_York'));
    return "'" . $now->format('Y-m-d H:i:s') . "'";
}

function newsroom_latest_stories(int $limit = 8): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    newsroom_schedule_worker_refresh();

    $baseSelect = 'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.headline,
            s.dek,
            s.summary,
            s.topic_tags_json,
            s.editorial_score,
            s.published_at,
            s.display_date,
            s.sort_date,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS artifact_structured_json,
            (
                SELECT si.raw_meta_json
                FROM meeting_artifacts ma
                INNER JOIN source_items si ON si.id = ma.source_item_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_source_meta_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = :status AND ' . newsroom_publication_visibility_sql('s') . '
           AND s.story_type NOT IN ("editorial", "column", "letter")
           AND (s.story_type <> "meeting_preview" OR m.meeting_date >= DATE(' . newsroom_local_now_sql() . '))';

    $orderedTail = '
         ORDER BY
            CASE
                WHEN COALESCE(s.score_override, s.editorial_score) >= 45 THEN 0
                ELSE 1
            END ASC,
            CASE
                WHEN s.story_type = "meeting_preview" AND m.meeting_date IS NOT NULL AND TIMESTAMP(m.meeting_date, COALESCE(m.meeting_time, "00:00:00")) >= ' . newsroom_local_now_sql() . ' THEN 0
                ELSE 1
            END ASC,
            CASE
                WHEN s.story_type = "meeting_preview" AND m.meeting_date IS NOT NULL AND TIMESTAMP(m.meeting_date, COALESCE(m.meeting_time, "00:00:00")) >= ' . newsroom_local_now_sql() . '
                THEN TIMESTAMP(m.meeting_date, COALESCE(m.meeting_time, "00:00:00"))
                ELSE NULL
            END ASC,
            COALESCE(s.sort_date, s.display_date, s.published_at, TIMESTAMP(m.meeting_date, COALESCE(m.meeting_time, "00:00:00"))) DESC,
            s.id DESC
         LIMIT :limit';

    $parameters = [':status' => 'published', ':limit' => $limit * 3];
    $rows = newsroom_db_read($baseSelect . $orderedTail, $parameters);
    $rows = array_slice(array_values(array_filter($rows, 'newsroom_story_is_homepage_eligible')), 0, $limit);
    return array_map('newsroom_recent_story_presenter', $rows);
}

function newsroom_story_by_slug(string $slug): ?array
{
    if (!newsroom_db_available()) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.headline,
            s.dek,
            s.summary,
            s.body_html,
            EXISTS(SELECT 1 FROM publication_reviews pr WHERE pr.story_id = s.id) AS has_publisher_review,
            s.topic_tags_json,
            s.published_at,
            s.display_date,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id
                  AND ma.artifact_type = CASE WHEN s.story_type = "minutes_recap" THEN "minutes" ELSE "agenda" END
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS artifact_structured_json
            ,
            (
                SELECT si.raw_meta_json
                FROM meeting_artifacts ma
                INNER JOIN source_items si ON si.id = ma.source_item_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_source_meta_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.slug = :slug AND s.publish_status = :status AND ' . newsroom_publication_visibility_sql('s') . '
         LIMIT 1'
    );
    $statement->execute([
        ':slug' => $slug,
        ':status' => 'published',
    ]);

    $story = $statement->fetch();
    if (!$story) {
        return null;
    }

    $story = array_replace($story, newsroom_verified_preview_correction($slug) ?? []);
    $story['headline'] = newsroom_public_headline((string) ($story['headline'] ?? ''));
    $story['dek'] = newsroom_public_summary((string) ($story['dek'] ?? ''));
    $story['summary'] = newsroom_public_summary((string) ($story['summary'] ?? ''));
    $story['body_html'] = newsroom_public_html((string) ($story['body_html'] ?? ''));
    $story['body_name'] = newsroom_public_body_name((string) ($story['body_name'] ?? ''));
    // Already-reviewed stories deliberately receive no post-approval prose changes.
    $target = $story['story_type'] === 'meeting_preview' && empty($story['has_publisher_review'])
        ? newsroom_correction_target('meeting_location', $story)
        : null;
    $correction = newsroom_correction_find($target);
    if ($correction) {
        $correctedBody = newsroom_correction_story_match($story['body_html'], $correction);
        if ($correctedBody !== $story['body_html']) {
            $story['body_html'] = $correctedBody;
            $story['correction'] = newsroom_correction_note($correction);
        }
    }
    $story['meta'] = newsroom_story_meta_presenter($story);
    [$story['meta']['remote'], $story['body_html'], $remoteNote] = newsroom_correction_preview_zoom(
        $story, $story['meta']['remote'], $story['body_html']
    );
    if ($remoteNote !== null) {
        $story['correction'] = $remoteNote;
    }
    $story['topics'] = newsroom_parse_topics($story['topic_tags_json'] ?? null);
    $story['label'] = newsroom_story_label($story);
    $story['byline'] = newsroom_story_byline($story);
    return $story;
}

function newsroom_story_citations(int $storyId): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT citation_number, label, source_url, quote_text, note_text
         FROM story_citations
         WHERE story_id = :story_id AND EXISTS (SELECT 1 FROM stories s WHERE s.id = story_citations.story_id AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . ')
         ORDER BY citation_number ASC'
    );
    $statement->execute([':story_id' => $storyId]);

    return $statement->fetchAll();
}

function newsroom_public_observation_label(string $type): string
{
    $labels = [
        'permit_report' => 'Permit report',
        'town_meeting_record' => 'Town Meeting record',
        'bid_or_rfp' => 'Bid or RFP',
        'environment_context' => 'Environmental context',
        'posted_agenda' => 'Posted agenda',
        'posted_minutes' => 'Posted minutes',
        'meeting_recording' => 'Meeting recording',
        'meeting_record' => 'Meeting record',
        'public_record' => 'Public record',
    ];
    return $labels[$type] ?? ucwords(str_replace('_', ' ', $type));
}

function newsroom_context_observation_value(array $observation, array $details): string
{
    $type = (string) ($observation['observation_type'] ?? '');
    $value = newsroom_public_text((string) ($observation['observation_value'] ?? ''));

    if ($type === 'meeting_recording') {
        return $value !== '' ? $value : 'Wareham Media posted a recording for this meeting.';
    }
    if ($type === 'posted_minutes') {
        return $value !== '' ? $value : 'Posted minutes are available for this meeting.';
    }
    if ($type === 'posted_agenda') {
        return $value !== '' ? $value : 'Posted agenda is available for this meeting.';
    }
    if ($type !== 'permit_report') {
        return newsroom_truncate_text($value, 320);
    }

    $parts = [];
    $permitType = newsroom_public_text((string) ($details['permit_type'] ?? ''));
    if ($permitType !== '') {
        $parts[] = $permitType . (stripos($permitType, 'permit') === false ? ' permit' : '');
    }
    $status = newsroom_public_text((string) ($details['status'] ?? ''));
    if ($status !== '') {
        $parts[] = ucfirst(strtolower($status));
    }
    $numbers = isset($details['permit_numbers']) && is_array($details['permit_numbers'])
        ? array_values(array_filter(array_map('strval', $details['permit_numbers'])))
        : [];
    if ($numbers) {
        $parts[] = 'Permit ' . $numbers[0];
    }
    $dates = isset($details['dates']) && is_array($details['dates'])
        ? array_values(array_filter(array_map('strval', $details['dates'])))
        : [];
    if ($dates) {
        $stamp = strtotime($dates[0]);
        $parts[] = $stamp !== false ? date('F j, Y', $stamp) : $dates[0];
    }

    $description = newsroom_public_text((string) ($details['description'] ?? ''));
    if ($description === '') {
        $description = $value;
    }
    $description = newsroom_truncate_text($description, 320);

    if ($parts && $description !== '') {
        return implode(', ', $parts) . '. ' . $description;
    }
    if ($parts) {
        return implode(', ', $parts) . '.';
    }
    return $description;
}

function newsroom_context_observation_key(array $observation, array $details, string $displayName): string
{
    $type = (string) ($observation['observation_type'] ?? '');
    $value = newsroom_public_text((string) ($observation['observation_value'] ?? ''));

    if ($type === 'permit_report') {
        $numbers = isset($details['permit_numbers']) && is_array($details['permit_numbers'])
            ? implode('|', array_map('strval', $details['permit_numbers']))
            : '';
        $descriptionFingerprint = (string) ($details['description'] ?? ($value !== '' ? $value : $displayName));
        $fingerprint = implode('|', [
            $type,
            (string) ($details['permit_type'] ?? ''),
            (string) ($details['status'] ?? ''),
            $numbers,
            newsroom_truncate_text($descriptionFingerprint, 160),
        ]);
    } else {
        $fingerprint = implode('|', [
            $type,
            $value !== '' ? $value : (string) ($observation['observation_label'] ?? ''),
        ]);
    }

    $key = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $fingerprint));
    return trim($key, '-') ?: strtolower($type ?: 'observation');
}

function newsroom_group_context_observations(array $observations, int $limit, string $displayName): array
{
    $groups = [];
    foreach ($observations as $observation) {
        $details = newsroom_parse_json($observation['observation_json'] ?? null);
        $key = newsroom_context_observation_key($observation, $details, $displayName);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'type' => (string) ($observation['observation_type'] ?? ''),
                'type_label' => newsroom_public_observation_label((string) ($observation['observation_type'] ?? '')),
                'label' => newsroom_public_text((string) ($observation['observation_label'] ?? '')),
                'value' => newsroom_context_observation_value($observation, $details),
                'observed_at' => (string) ($observation['observed_at'] ?? ''),
                'source_url' => (string) ($observation['source_url'] ?? ''),
                'source_name' => (string) ($observation['source_name'] ?? ''),
                'authority_tier' => (string) ($observation['authority_tier'] ?? ''),
                'source_count' => 0,
                'sources' => [],
                'details' => $details,
                '_source_keys' => [],
            ];
        }

        $sourceUrl = (string) ($observation['source_url'] ?? '');
        $sourceName = (string) ($observation['source_name'] ?? '');
        $sourceKey = $sourceUrl !== '' ? $sourceUrl : $sourceName;
        if ($sourceKey !== '' && !isset($groups[$key]['_source_keys'][$sourceKey])) {
            $groups[$key]['_source_keys'][$sourceKey] = true;
            $groups[$key]['sources'][] = [
                'url' => $sourceUrl,
                'name' => $sourceName !== '' ? $sourceName : 'Source',
            ];
        }
    }

    $clean = [];
    foreach ($groups as $group) {
        $group['source_count'] = count($group['sources']);
        unset($group['_source_keys']);
        if ($group['source_count'] > 1 && (string) $group['type'] === 'permit_report') {
            $group['value'] = 'Appears in ' . $group['source_count'] . ' Wareham permit reports. ' . $group['value'];
        }
        $clean[] = $group;
    }

    return array_slice($clean, 0, max(1, $limit));
}

function newsroom_story_context_heading(array $story, array $bundle = []): string
{
    $topics = newsroom_parse_topics($story['topic_tags_json'] ?? null);
    $topicSlugs = array_map(static function (array $topic): string {
        return strtolower((string) ($topic['slug'] ?? ''));
    }, $topics);
    $body = strtolower((string) ($story['meta']['body_name'] ?? $story['body_name'] ?? ''));
    $types = [];
    foreach ($bundle as $entity) {
        foreach (($entity['observations'] ?? []) as $observation) {
            $types[] = (string) ($observation['type'] ?? '');
        }
    }

    if (
        array_intersect($topicSlugs, ['development', 'zoning', 'housing'])
        || preg_match('/\b(planning|zoning|conservation)\b/', $body)
        || in_array('permit_report', $types, true)
    ) {
        return 'Land-Use Record Context';
    }
    if (in_array('town-meeting', $topicSlugs, true) || in_array('town_meeting_record', $types, true)) {
        return 'Town Meeting Record Context';
    }
    if (in_array('environment', $topicSlugs, true) || in_array('environment_context', $types, true)) {
        return 'Environmental Record Context';
    }
    if (
        array_intersect($topicSlugs, ['budget', 'sewer', 'wastewater', 'infrastructure'])
        || in_array('bid_or_rfp', $types, true)
    ) {
        return 'Budget and Procurement Context';
    }
    if (array_intersect($types, ['posted_agenda', 'posted_minutes', 'meeting_recording'])) {
        return 'Meeting Follow-Through';
    }
    return 'Public Record Context';
}

function newsroom_story_context_bundle(int $storyId, int $entityLimit = 4, int $observationLimit = 4): array
{
    if (!newsroom_db_available() || $storyId <= 0) {
        return [];
    }

    try {
        newsroom_publication_schema();
        $review = newsroom_db()->prepare('SELECT story_id FROM publication_reviews WHERE story_id = :id');
        $review->execute([':id' => $storyId]);
        if ($review->fetch()) {
            return [];
        }
        $entityStatement = newsroom_db()->prepare(
            'SELECT
                ce.id,
                ce.entity_type,
                ce.display_name,
                ce.meta_json,
                scl.relevance_score,
                scl.context_reason,
                story.slug AS story_slug,
                (
                    SELECT COUNT(*)
                    FROM source_observations so_count
                    WHERE so_count.entity_id = ce.id
                      AND so_count.is_public_context = 1
                ) AS public_observation_count
             FROM story_context_links scl
             INNER JOIN stories story ON story.id = scl.story_id
             INNER JOIN context_entities ce ON ce.id = scl.entity_id
             WHERE scl.story_id = :story_id
             ORDER BY scl.relevance_score DESC, public_observation_count DESC, ce.entity_type ASC, ce.display_name ASC
             LIMIT :limit'
        );
        $entityStatement->bindValue(':story_id', $storyId, PDO::PARAM_INT);
        $entityStatement->bindValue(':limit', $entityLimit, PDO::PARAM_INT);
        $entityStatement->execute();
        $entities = $entityStatement->fetchAll();
    } catch (Throwable $exception) {
        return [];
    }

    if (!$entities) {
        return [];
    }

    $bundle = [];
    $observationStatement = newsroom_db()->prepare(
        'SELECT
            so.observation_type,
            so.observation_label,
            so.observation_value,
            so.observation_json,
            so.observed_at,
            so.source_url,
            s.name AS source_name,
            s.authority_tier
         FROM source_observations so
         INNER JOIN source_items si ON si.id = so.source_item_id
         INNER JOIN sources s ON s.id = si.source_id
         WHERE so.entity_id = :entity_id
           AND so.is_public_context = 1
           AND NOT EXISTS (SELECT 1 FROM meeting_artifacts pma INNER JOIN stories pms ON pms.meeting_id = pma.meeting_id
               WHERE pma.source_item_id = so.source_item_id AND NOT (' . newsroom_publication_visibility_sql('pms') . '))
         ORDER BY
            CASE so.observation_type
                WHEN "permit_report" THEN 0
                WHEN "town_meeting_record" THEN 1
                WHEN "bid_or_rfp" THEN 2
                WHEN "environment_context" THEN 3
                ELSE 4
            END,
            COALESCE(so.observed_at, so.updated_at) DESC,
            so.id DESC
         LIMIT :limit'
    );

    $edition = newsroom_verified_preview_correction((string) $entities[0]['story_slug']);
    $seenContextDisplayKeys = [];
    foreach ($entities as $entity) {
        $displayName = newsroom_public_text((string) ($entity['display_name'] ?? ''));
        if ($entity['entity_type'] === 'address' && ($edition['incorrect_context'] ?? null) === $displayName) {
            continue;
        }
        $displayKey = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $displayName));
        if ($displayKey !== '' && isset($seenContextDisplayKeys[$displayKey])) {
            continue;
        }
        if ($displayKey !== '') {
            $seenContextDisplayKeys[$displayKey] = true;
        }

        $observationStatement->bindValue(':entity_id', (int) $entity['id'], PDO::PARAM_INT);
        $observationStatement->bindValue(':limit', max(12, $observationLimit * 5), PDO::PARAM_INT);
        $observationStatement->execute();
        $observations = $observationStatement->fetchAll();
        if (!$observations && (string) ($entity['entity_type'] ?? '') !== 'address') {
            continue;
        }

        $meta = newsroom_parse_json($entity['meta_json'] ?? null);
        $cleanObservations = newsroom_group_context_observations($observations, $observationLimit, $displayName);

        $bundle[] = [
            'id' => (int) $entity['id'],
            'entity_type' => (string) ($entity['entity_type'] ?? ''),
            'display_name' => $displayName,
            'context_reason' => newsroom_public_text((string) ($entity['context_reason'] ?? '')),
            'assessor_search_url' => (string) ($meta['assessor_search_url'] ?? ''),
            'observations' => $cleanObservations,
        ];
    }

    return $bundle;
}

function newsroom_upcoming_events(int $limit = 10): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    newsroom_schedule_worker_refresh();

    $rows = newsroom_db_read(
        'SELECT
            ce.id,
            ce.title,
            ce.starts_at,
            ce.location_name,
            ce.body_name,
            ce.source_url,
            ce.description,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = ce.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = ce.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT s.dek
                FROM stories s
                WHERE s.meeting_id = ce.meeting_id AND s.story_type = "meeting_preview" AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
                LIMIT 1
            ) AS story_dek,
            (
                SELECT s.summary
                FROM stories s
                WHERE s.meeting_id = ce.meeting_id AND s.story_type = "meeting_preview" AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
                LIMIT 1
            ) AS story_summary,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = ce.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_structured_json
            ,
            (
                SELECT si.raw_meta_json
                FROM meeting_artifacts ma
                INNER JOIN source_items si ON si.id = ma.source_item_id
                WHERE ma.meeting_id = ce.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_source_meta_json
         FROM calendar_events ce
         WHERE ce.starts_at >= ' . newsroom_local_now_sql() . ' AND ce.status = :status
           AND ' . newsroom_publication_meeting_visibility_sql('ce.meeting_id') . '
         ORDER BY ce.starts_at ASC
         LIMIT :limit',
        [':status' => 'scheduled', ':limit' => $limit]
    );

    return array_map('newsroom_event_presenter', $rows);
}

// The town removed calendar entry 2100. Its December 17 meeting still has an active listing.
function newsroom_school_listing_alias_sql(): string
{
    return '(ce.id = 274632 AND ce.starts_at = "2026-12-17 18:00:00"
        AND EXISTS (SELECT 1 FROM community_events canonical
                    WHERE canonical.id = 273409 AND canonical.is_hidden = 0
                    AND canonical.starts_at = ce.starts_at))';
}

function newsroom_storyworthy_community_events(int $limit = 6): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $rows = newsroom_db_read(
        'SELECT
            ce.*,
            COALESCE(ce.score_override, ce.editorial_score) AS effective_score,
            COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) AS effective_coverage_mode
         FROM community_events ce
         WHERE ce.is_hidden = 0 AND NOT ' . newsroom_school_listing_alias_sql() . '
           AND (ce.starts_at >= ' . newsroom_local_now_sql() . ' OR ce.ends_at > ' . newsroom_local_now_sql() . ')
           AND COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) IN ("brief", "full_story")
         ORDER BY COALESCE(ce.score_override, ce.editorial_score) DESC, ce.starts_at ASC
         LIMIT :limit',
        [':limit' => $limit]
    );

    return array_map('newsroom_community_event_presenter', $rows);
}

function newsroom_upcoming_community_events(int $limit = 20): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $rows = newsroom_db_read(
        'SELECT
            ce.*,
            COALESCE(ce.score_override, ce.editorial_score) AS effective_score,
            COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) AS effective_coverage_mode
         FROM community_events ce
         WHERE ce.is_hidden = 0 AND NOT ' . newsroom_school_listing_alias_sql() . '
           AND (ce.starts_at >= ' . newsroom_local_now_sql() . ' OR ce.ends_at > ' . newsroom_local_now_sql() . ')
         ORDER BY ce.starts_at ASC, COALESCE(ce.score_override, ce.editorial_score) DESC
         LIMIT :limit',
        [':limit' => $limit]
    );

    return array_map('newsroom_community_event_presenter', $rows);
}

function newsroom_community_event_by_id(int $id): ?array
{
    if (!newsroom_db_available() || $id <= 0) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            ce.*, ' . newsroom_school_listing_alias_sql() . ' AS is_school_alias,
            COALESCE(ce.score_override, ce.editorial_score) AS effective_score,
            COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) AS effective_coverage_mode
         FROM community_events ce
         WHERE ce.id = :id AND ce.is_hidden = 0
         LIMIT 1'
    );
    $statement->execute([':id' => $id]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }

    if (!empty($row['is_school_alias'])) {
        return newsroom_community_event_by_id(273409);
    }
    return newsroom_community_event_presenter($row);
}

function newsroom_recent_meeting_recaps(int $limit = 12): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $rows = newsroom_db_read(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.headline,
            s.dek,
            s.summary,
            s.published_at,
            s.display_date,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS artifact_structured_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . ' AND s.story_type = "minutes_recap"
         ORDER BY COALESCE(s.sort_date, s.display_date, s.published_at) DESC, s.id DESC
         LIMIT :limit',
        [':limit' => $limit]
    );

    return array_map('newsroom_recent_story_presenter', $rows);
}

function newsroom_recent_runs(int $limit = 20): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT id, started_at, finished_at, run_status, items_discovered, documents_fetched, extractions_created, meetings_normalized, stories_published, stories_updated, events_created, events_updated
         FROM generation_runs
         ORDER BY started_at DESC, id DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function newsroom_context_status(): array
{
    if (!newsroom_db_available()) {
        return ['available' => false, 'summary' => [], 'types' => [], 'modes' => []];
    }

    try {
        $tableStatement = newsroom_db()->query(
            'SELECT
                (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "context_entities") AS entity_table_count,
                (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "source_observations") AS observation_table_count,
                (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "story_context_links") AS link_table_count'
        );
        $tables = $tableStatement ? $tableStatement->fetch() : false;
        if (
            !$tables
            || (int) ($tables['entity_table_count'] ?? 0) === 0
            || (int) ($tables['observation_table_count'] ?? 0) === 0
            || (int) ($tables['link_table_count'] ?? 0) === 0
        ) {
            return ['available' => false, 'summary' => [], 'types' => [], 'modes' => []];
        }

        $summaryStatement = newsroom_db()->query(
            'SELECT
                (SELECT COUNT(*) FROM context_entities) AS entity_count,
                (SELECT COUNT(*) FROM source_observations) AS observation_count,
                (SELECT COUNT(*) FROM source_observations WHERE is_public_context = 1) AS public_observation_count,
                (SELECT COUNT(*) FROM source_observations WHERE is_public_context = 0) AS guarded_observation_count,
                (SELECT COUNT(*) FROM story_context_links) AS story_link_count,
                (SELECT COUNT(*) FROM sources WHERE context_enabled = 1) AS context_source_count,
                (SELECT COUNT(*) FROM source_items si INNER JOIN sources s ON s.id = si.source_id WHERE s.slug = "wareham-media-recordings") AS recording_item_count'
        );
        $summary = $summaryStatement ? $summaryStatement->fetch() : [];

        $typeStatement = newsroom_db()->query(
            'SELECT observation_type, COUNT(*) AS count_all
             FROM source_observations
             WHERE is_public_context = 1
             GROUP BY observation_type
             ORDER BY count_all DESC, observation_type ASC
             LIMIT 8'
        );
        $types = $typeStatement ? $typeStatement->fetchAll() : [];

        $modeStatement = newsroom_db()->query(
            'SELECT COALESCE(automation_mode, "auto_publish") AS automation_mode, COUNT(*) AS source_count
             FROM sources
             WHERE context_enabled = 1
             GROUP BY COALESCE(automation_mode, "auto_publish")
             ORDER BY source_count DESC, automation_mode ASC'
        );
        $modes = $modeStatement ? $modeStatement->fetchAll() : [];

        return [
            'available' => true,
            'summary' => is_array($summary) ? $summary : [],
            'types' => $types,
            'modes' => $modes,
        ];
    } catch (Throwable $exception) {
        return [
            'available' => false,
            'summary' => [],
            'types' => [],
            'modes' => [],
            'error' => $exception->getMessage(),
        ];
    }
}

function newsroom_diagnostic_items(int $limit = 20): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            si.id,
            si.title,
            si.canonical_url,
            si.status,
            MAX(de.confidence_score) AS confidence_score,
            MAX(de.warnings_json) AS warnings_json,
            MAX(de.structured_json) AS structured_json
         FROM source_items si
         LEFT JOIN documents d ON d.source_item_id = si.id
         LEFT JOIN document_extractions de ON de.document_id = d.id
         WHERE (
                si.status IN ("needs_review", "extracted")
                OR (de.confidence_score IS NOT NULL AND de.confidence_score < 0.60)
           )
           AND LOWER(COALESCE(si.title, "")) NOT LIKE "%packet%"
           AND LOWER(COALESCE(si.title, "")) NOT LIKE "%previous version%"
           AND LOWER(COALESCE(si.title, "")) NOT LIKE "%html%"
           AND LOWER(COALESCE(si.title, "")) NOT IN ("notify meÂ®", "notify me", "rss")
           AND LOWER(COALESCE(si.canonical_url, "")) NOT LIKE "%/list.aspx#agendacenter%"
           AND LOWER(COALESCE(si.canonical_url, "")) NOT LIKE "%/rss.aspx#agendacenter%"
         GROUP BY si.id, si.title, si.canonical_url, si.status
         ORDER BY si.updated_at DESC, si.id DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function newsroom_editorial_items(int $limit = 120): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT * FROM (
            SELECT
                "story" AS entity_type,
                s.id AS entity_id,
                s.headline AS title,
                s.story_type AS item_type,
                COALESCE(gb.normalized_name, m.governing_body, "") AS body_name,
                COALESCE(s.sort_date, s.display_date, s.published_at) AS occurs_at,
                s.editorial_score,
                s.editorial_signals_json,
            s.suggested_coverage_mode,
            s.score_override,
            s.coverage_override,
            s.admin_notes,
            s.workflow_status,
            s.watch_live,
            s.follow_up_needed,
            s.topic_tags_json,
            0 AS is_hidden,
                s.publish_status AS status_label,
                s.slug AS public_slug,
                "" AS public_url
            FROM stories s
            LEFT JOIN meetings m ON m.id = s.meeting_id
            LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
            UNION ALL
            SELECT
                "community_event" AS entity_type,
                ce.id AS entity_id,
                ce.title AS title,
                ce.source_type AS item_type,
                COALESCE(ce.body_name, ce.source_category, "") AS body_name,
                ce.starts_at AS occurs_at,
                ce.editorial_score,
                ce.editorial_signals_json,
                ce.suggested_coverage_mode,
                ce.score_override,
                ce.coverage_override,
                ce.admin_notes,
                ce.workflow_status,
                ce.watch_live,
                ce.follow_up_needed,
                ce.topic_tags_json,
                ce.is_hidden AS is_hidden,
                ce.source_category AS status_label,
                ce.slug AS public_slug,
                ce.source_url AS public_url
            FROM community_events ce
        ) editorial_items
        ORDER BY COALESCE(score_override, editorial_score) DESC, occurs_at ASC, entity_type ASC
        LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        if ((string) ($row['entity_type'] ?? '') === 'story' && !empty($row['public_slug'])) {
            $row['public_url'] = newsroom_story_url_from_slug((string) $row['public_slug']);
        }
        if ((string) ($row['entity_type'] ?? '') === 'community_event') {
            $row['public_url'] = newsroom_community_event_url_from_parts((int) ($row['entity_id'] ?? 0), (string) ($row['public_slug'] ?? ''));
        }
        $row['effective_score'] = isset($row['score_override']) && $row['score_override'] !== null
            ? (int) $row['score_override']
            : (int) $row['editorial_score'];
        $row['effective_coverage_mode'] = trim((string) ($row['coverage_override'] ?? '')) !== ''
            ? (string) $row['coverage_override']
            : (string) $row['suggested_coverage_mode'];
        $row['workflow_status'] = newsroom_normalize_workflow_status((string) ($row['workflow_status'] ?? ''), $row);
        $row['workflow_label'] = newsroom_workflow_label((string) $row['workflow_status']);
        $row['next_action'] = newsroom_workflow_next_action($row);
        $row['signal_summary'] = newsroom_signal_summary($row['editorial_signals_json'] ?? null);
    }
    unset($row);

    return $rows;
}

function newsroom_recap_queue_items(int $limit = 60): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            s.id,
            s.slug,
            s.headline,
            s.summary,
            s.draft_headline,
            s.draft_dek,
            s.draft_body,
            s.draft_updated_at,
            s.story_type,
            s.workflow_status,
            s.watch_live,
            s.follow_up_needed,
            s.admin_notes,
            s.display_date,
            s.published_at,
            COALESCE(s.sort_date, s.display_date, s.published_at) AS occurs_at,
            COALESCE(gb.normalized_name, m.governing_body, "") AS body_name,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_structured_json,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_structured_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
           AND s.workflow_status IN ("recap_needed", "minutes_reconcile")
         ORDER BY
            CASE s.workflow_status
                WHEN "recap_needed" THEN 0
                WHEN "minutes_reconcile" THEN 1
                ELSE 2
            END,
            COALESCE(s.sort_date, s.display_date, s.published_at) DESC,
            s.id DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['public_url'] = newsroom_story_url_from_slug((string) ($row['slug'] ?? ''));
        $row['workflow_status'] = newsroom_normalize_workflow_status((string) ($row['workflow_status'] ?? ''), [
            'entity_type' => 'story',
            'item_type' => (string) ($row['story_type'] ?? ''),
        ]);
        $row['workflow_label'] = newsroom_workflow_label((string) $row['workflow_status']);
        $row['next_action'] = newsroom_workflow_next_action($row);
        $row['recap_scaffold'] = newsroom_recap_scaffold($row);
    }
    unset($row);

    return $rows;
}

function newsroom_recap_queue_item(int $id): ?array
{
    if (!newsroom_db_available() || $id <= 0) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            s.id,
            s.slug,
            s.headline,
            s.summary,
            s.draft_headline,
            s.draft_dek,
            s.draft_body,
            s.draft_updated_at,
            s.story_type,
            s.workflow_status,
            s.watch_live,
            s.follow_up_needed,
            s.admin_notes,
            s.display_date,
            s.published_at,
            COALESCE(s.sort_date, s.display_date, s.published_at) AS occurs_at,
            COALESCE(gb.normalized_name, m.governing_body, "") AS body_name,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_structured_json,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "minutes"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS minutes_structured_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.id = :id AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
         LIMIT 1'
    );
    $statement->bindValue(':id', $id, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }

    $row['public_url'] = newsroom_story_url_from_slug((string) ($row['slug'] ?? ''));
    $row['workflow_status'] = newsroom_normalize_workflow_status((string) ($row['workflow_status'] ?? ''), [
        'entity_type' => 'story',
        'item_type' => (string) ($row['story_type'] ?? ''),
    ]);
    $row['workflow_label'] = newsroom_workflow_label((string) $row['workflow_status']);
    $row['next_action'] = newsroom_workflow_next_action($row);
    $row['recap_scaffold'] = newsroom_recap_scaffold($row);
    $row['draft_workspace'] = newsroom_recap_draft_workspace($row);

    return $row;
}

function newsroom_recap_scaffold(array $row): array
{
    $agendaStructured = newsroom_parse_json($row['agenda_structured_json'] ?? null);
    $minutesStructured = newsroom_parse_json($row['minutes_structured_json'] ?? null);
    $agendaHighlights = [];
    foreach ((array) ($agendaStructured['agenda_highlights'] ?? []) as $item) {
        $text = trim((string) $item);
        if ($text !== '') {
            $agendaHighlights[] = $text;
        }
    }

    $minutesHighlights = [];
    foreach ((array) ($minutesStructured['agenda_highlights'] ?? []) as $item) {
        $text = trim((string) $item);
        if ($text !== '') {
            $minutesHighlights[] = $text;
        }
    }

    $agendaSections = [];
    foreach ((array) ($agendaStructured['agenda_sections'] ?? []) as $section) {
        if (!is_array($section)) {
            continue;
        }
        $title = trim((string) ($section['title'] ?? ''));
        $items = [];
        foreach ((array) ($section['items'] ?? []) as $item) {
            $text = trim((string) $item);
            if ($text !== '') {
                $items[] = $text;
            }
        }
        if ($title !== '' || $items) {
            $agendaSections[] = ['title' => $title, 'items' => $items];
        }
    }

    $minutesSections = [];
    foreach ((array) ($minutesStructured['agenda_sections'] ?? []) as $section) {
        if (!is_array($section)) {
            continue;
        }
        $title = trim((string) ($section['title'] ?? ''));
        $items = [];
        foreach ((array) ($section['items'] ?? []) as $item) {
            $text = trim((string) $item);
            if ($text !== '') {
                $items[] = $text;
            }
        }
        if ($title !== '' || $items) {
            $minutesSections[] = ['title' => $title, 'items' => $items];
        }
    }

    $leadItems = array_slice($minutesHighlights ?: $agendaHighlights, 0, 3);
    $bodyName = trim((string) ($row['body_name'] ?? 'The board'));
    $meetingDate = trim((string) ($row['meeting_date'] ?? ''));
    $meetingTime = trim((string) ($row['meeting_time'] ?? ''));
    $location = trim((string) ($row['location_name'] ?? ''));

    $timePhrase = '';
    if ($meetingDate !== '') {
        $stamp = strtotime($meetingDate . ($meetingTime !== '' ? ' ' . $meetingTime : ''));
        if ($stamp !== false) {
            $timePhrase = date($meetingTime !== '' ? 'F j, Y \a\t g:i A' : 'F j, Y', $stamp);
        }
    }

    $workflow = (string) ($row['workflow_status'] ?? '');
    $lede = '';
    if ($workflow === 'minutes_reconcile' && $minutesHighlights) {
        $lede = $bodyName . ' minutes indicate discussion or action on ' . newsroom_sentence_list(array_map(static function (string $item): string {
            return strtolower($item);
        }, array_slice($minutesHighlights, 0, 2))) . '.';
    } elseif ($leadItems) {
        $lede = $bodyName . ' is expected to focus on ' . newsroom_sentence_list(array_map(static function (string $item): string {
            return strtolower($item);
        }, array_slice($leadItems, 0, 2))) . '.';
    } elseif ($timePhrase !== '') {
        $lede = $bodyName . ' is scheduled to meet ' . $timePhrase . '.';
    } else {
        $lede = $bodyName . ' remains in the recap queue and needs a post-meeting summary.';
    }

    $verification = [];
    if ($workflow === 'recap_needed') {
        $verification[] = 'Confirm whether any votes or decisions actually happened.';
        $verification[] = 'Check whether the top agenda items were discussed, continued, or amended.';
    } else {
        $verification[] = 'Compare the published story against the posted minutes.';
        $verification[] = 'Check whether any motions, votes, or attendance details need correction.';
    }
    if ($location !== '') {
        $verification[] = 'Verify location details remain correct: ' . $location . '.';
    }

    $angle = '';
    if ($workflow === 'minutes_reconcile' && $minutesHighlights) {
        $angle = 'Lead with the clearest confirmed action from the minutes: ' . $minutesHighlights[0] . '.';
    } elseif ($leadItems) {
        $angle = 'Start with the most consequential item: ' . $leadItems[0] . '.';
    } else {
        $angle = 'Use the official record to identify the most consequential action taken.';
    }

    $publishPlan = [];
    if ($workflow === 'recap_needed') {
        $publishPlan[] = 'Open with the clearest confirmed action or outcome, not the meeting schedule.';
        $publishPlan[] = 'If no vote occurred, say the board discussed or continued the matter rather than implying action.';
        $publishPlan[] = 'Keep one paragraph focused on what happens next: a continued hearing, future vote, or implementation step.';
    } else {
        $publishPlan[] = 'Use the minutes to confirm whether the current public story needs a factual correction or only a wording update.';
        $publishPlan[] = 'If the minutes confirm a major vote or decision, update the story lede and dek before marking the item done.';
        $publishPlan[] = 'If the minutes materially expand the story, queue a follow-up rather than silently revising the preview.';
    }

    $recordStatus = [
        'agenda_available' => !empty($row['agenda_url']),
        'minutes_available' => !empty($row['minutes_url']),
        'agenda_highlight_count' => count($agendaHighlights),
        'minutes_highlight_count' => count($minutesHighlights),
    ];

    return [
        'lede' => $lede,
        'angle' => $angle,
        'highlights' => $leadItems,
        'verification' => $verification,
        'agenda_highlights' => array_slice($agendaHighlights, 0, 6),
        'minutes_highlights' => array_slice($minutesHighlights, 0, 6),
        'agenda_sections' => array_slice($agendaSections, 0, 4),
        'minutes_sections' => array_slice($minutesSections, 0, 4),
        'publish_plan' => $publishPlan,
        'record_status' => $recordStatus,
    ];
}

function newsroom_recap_draft_workspace(array $row): array
{
    $scaffold = $row['recap_scaffold'] ?? newsroom_recap_scaffold($row);
    $bodyName = trim((string) ($row['body_name'] ?? 'Board'));
    $meetingDate = trim((string) ($row['meeting_date'] ?? ''));
    $meetingTime = trim((string) ($row['meeting_time'] ?? ''));
    $location = trim((string) ($row['location_name'] ?? ''));

    $datetimeLine = '';
    if ($meetingDate !== '') {
        $stamp = strtotime($meetingDate . ($meetingTime !== '' ? ' ' . $meetingTime : ''));
        if ($stamp !== false) {
            $datetimeLine = date($meetingTime !== '' ? 'F j, Y \a\t g:i A' : 'F j, Y', $stamp);
        }
    }

    $headline = trim((string) ($row['headline'] ?? ''));
    if (!empty($scaffold['minutes_highlights'][0])) {
        $headline = $bodyName . ' recap: ' . (string) $scaffold['minutes_highlights'][0];
    } elseif ($headline !== '') {
        $headline = preg_replace('/\bto (Discuss|Review|Hear|Meet and Consider|Consider)\b/i', 'holds', $headline) ?: $headline;
    }
    if ($headline === '') {
        $headline = $bodyName . ' meeting recap';
    }

    $dekParts = [];
    if (!empty($scaffold['minutes_highlights'])) {
        $dekParts[] = newsroom_sentence_list(array_slice((array) $scaffold['minutes_highlights'], 0, 2));
    } elseif ($datetimeLine !== '') {
        $dekParts[] = $bodyName . ' met ' . strtolower($datetimeLine);
    }
    if ($location !== '') {
        $dekParts[] = 'at ' . $location;
    }
    $dek = ucfirst(trim(implode(' ', $dekParts))) . '.';
    if ($dek === '.') {
        $dek = 'Use the official record to confirm the key outcome from this meeting.';
    }

    $bodySections = [];
    $bodySections[] = "Lede\n" . trim((string) ($scaffold['lede'] ?? ''));
    $bodySections[] = "Reporting Angle\n" . trim((string) ($scaffold['angle'] ?? ''));
    $bodySections[] = "What happened\n- Confirm the main action taken.\n- Note whether the board voted, continued the matter, or only discussed it.";
    if (!empty($scaffold['highlights'])) {
        $bodySections[] = "Top items to cover\n- " . implode("\n- ", array_map('strval', (array) $scaffold['highlights']));
    }
    if (!empty($scaffold['minutes_highlights'])) {
        $bodySections[] = "What the minutes appear to confirm\n- " . implode("\n- ", array_map('strval', (array) $scaffold['minutes_highlights']));
    }
    if (!empty($scaffold['verification'])) {
        $bodySections[] = "What to verify\n- " . implode("\n- ", array_map('strval', (array) $scaffold['verification']));
    }
    if (!empty($scaffold['publish_plan'])) {
        $bodySections[] = "Publish plan\n- " . implode("\n- ", array_map('strval', (array) $scaffold['publish_plan']));
    }
    $bodySections[] = "What happens next\n- Note any continued hearing, follow-up vote, future meeting date, or implementation step.";

    return [
        'headline' => $headline,
        'dek' => $dek,
        'body' => implode("\n\n", $bodySections),
    ];
}

function newsroom_update_recap_draft(int $storyId, string $headline, string $dek, string $body): void
{
    if (!newsroom_db_available() || $storyId <= 0) {
        return;
    }

    $statement = newsroom_db()->prepare(
        'UPDATE stories
         SET draft_headline = :headline,
             draft_dek = :dek,
             draft_body = :body,
             draft_updated_at = NOW()
         WHERE id = :id'
    );
    $statement->bindValue(':headline', trim($headline) !== '' ? trim($headline) : null, trim($headline) !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $statement->bindValue(':dek', trim($dek) !== '' ? trim($dek) : null, trim($dek) !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $statement->bindValue(':body', trim($body) !== '' ? trim($body) : null, trim($body) !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $statement->bindValue(':id', $storyId, PDO::PARAM_INT);
    $statement->execute();
}

function newsroom_update_editorial_override(array $payload): void
{
    if (!newsroom_db_available()) {
        return;
    }

    $entityType = (string) ($payload['entity_type'] ?? '');
    $entityId = (int) ($payload['entity_id'] ?? 0);
    $scoreOverrideRaw = trim((string) ($payload['score_override'] ?? ''));
    $coverageOverride = trim((string) ($payload['coverage_override'] ?? ''));
    $adminNotes = trim((string) ($payload['admin_notes'] ?? ''));
    $isHidden = !empty($payload['is_hidden']) ? 1 : 0;
    $workflowStatus = trim((string) ($payload['workflow_status'] ?? ''));
    $watchLive = !empty($payload['watch_live']) ? 1 : 0;
    $followUpNeeded = !empty($payload['follow_up_needed']) ? 1 : 0;
    $scoreOverride = $scoreOverrideRaw === '' ? null : (int) $scoreOverrideRaw;

    if ($entityId <= 0) {
        return;
    }

    if ($entityType === 'story') {
        $statement = newsroom_db()->prepare(
            'UPDATE stories
             SET score_override = :score_override,
                 coverage_override = :coverage_override,
                 admin_notes = :admin_notes,
                 workflow_status = :workflow_status,
                 watch_live = :watch_live,
                 follow_up_needed = :follow_up_needed
             WHERE id = :id'
        );
        $statement->bindValue(':score_override', $scoreOverride, $scoreOverride === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':coverage_override', $coverageOverride !== '' ? $coverageOverride : null, $coverageOverride !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue(':admin_notes', $adminNotes !== '' ? $adminNotes : null, $adminNotes !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue(':workflow_status', $workflowStatus !== '' ? $workflowStatus : 'done', PDO::PARAM_STR);
        $statement->bindValue(':watch_live', $watchLive, PDO::PARAM_INT);
        $statement->bindValue(':follow_up_needed', $followUpNeeded, PDO::PARAM_INT);
        $statement->bindValue(':id', $entityId, PDO::PARAM_INT);
        $statement->execute();
        return;
    }

    if ($entityType === 'community_event') {
        $statement = newsroom_db()->prepare(
            'UPDATE community_events
             SET score_override = :score_override,
                 coverage_override = :coverage_override,
                 admin_notes = :admin_notes,
                 workflow_status = :workflow_status,
                 watch_live = :watch_live,
                 follow_up_needed = :follow_up_needed,
                 is_hidden = :is_hidden
             WHERE id = :id'
        );
        $statement->bindValue(':score_override', $scoreOverride, $scoreOverride === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(':coverage_override', $coverageOverride !== '' ? $coverageOverride : null, $coverageOverride !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue(':admin_notes', $adminNotes !== '' ? $adminNotes : null, $adminNotes !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue(':workflow_status', $workflowStatus !== '' ? $workflowStatus : 'monitor', PDO::PARAM_STR);
        $statement->bindValue(':watch_live', $watchLive, PDO::PARAM_INT);
        $statement->bindValue(':follow_up_needed', $followUpNeeded, PDO::PARAM_INT);
        $statement->bindValue(':is_hidden', $isHidden, PDO::PARAM_INT);
        $statement->bindValue(':id', $entityId, PDO::PARAM_INT);
        $statement->execute();
    }
}

function newsroom_topics_index(int $limit = 40): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $rows = newsroom_db_read(
        'SELECT "story" AS entity_type, topic_tags_json FROM stories s WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
         UNION ALL
         SELECT "community_event" AS entity_type, topic_tags_json FROM community_events WHERE is_hidden = 0',
        []);

    $counts = [];
    foreach ($rows as $row) {
        foreach (newsroom_parse_topics($row['topic_tags_json'] ?? null) as $topic) {
            $slug = $topic['slug'];
            if (!isset($counts[$slug])) {
                $counts[$slug] = ['slug' => $slug, 'label' => $topic['label'], 'count' => 0, 'story_count' => 0, 'event_count' => 0];
            }
            $counts[$slug]['count']++;
            if (($row['entity_type'] ?? '') === 'community_event') {
                $counts[$slug]['event_count']++;
            } else {
                $counts[$slug]['story_count']++;
            }
        }
    }

    usort($counts, static function (array $a, array $b): int {
        if ($a['count'] === $b['count']) {
            return strcmp($a['label'], $b['label']);
        }
        return $b['count'] <=> $a['count'];
    });

    return array_slice($counts, 0, $limit);
}

function newsroom_topic_bundle(string $slug, int $storyLimit = 20, int $eventLimit = 20): array
{
    if (!newsroom_db_available()) {
        return ['topic' => null, 'stories' => [], 'events' => []];
    }

    $normalizedNeedle = '%"slug":"' . str_replace(['%', '_'], ['\\%', '\\_'], $slug) . '"%';

    $storyRows = newsroom_db_read(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.headline,
            s.dek,
            s.summary,
            s.topic_tags_json,
            s.published_at,
            s.display_date,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
           AND REPLACE(CAST(s.topic_tags_json AS CHAR(4000)), " ", "") LIKE :needle
         ORDER BY COALESCE(s.sort_date, s.display_date, s.published_at) DESC
         LIMIT :limit',
        [':needle' => $normalizedNeedle, ':limit' => $storyLimit]
    );
    $stories = array_map('newsroom_recent_story_presenter', $storyRows);

    $eventRows = newsroom_db_read(
        'SELECT
            ce.*,
            COALESCE(ce.score_override, ce.editorial_score) AS effective_score,
            COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) AS effective_coverage_mode
         FROM community_events ce
         WHERE ce.is_hidden = 0 AND NOT ' . newsroom_school_listing_alias_sql() . '
           AND REPLACE(CAST(ce.topic_tags_json AS CHAR(4000)), " ", "") LIKE :needle
         ORDER BY ce.starts_at ASC, COALESCE(ce.score_override, ce.editorial_score) DESC
         LIMIT :limit',
        [':needle' => $normalizedNeedle, ':limit' => $eventLimit]
    );
    $events = array_map('newsroom_community_event_presenter', $eventRows);

    $topic = null;
    if ($stories) {
        foreach ($stories[0]['topics'] as $candidate) {
            if ($candidate['slug'] === $slug) {
                $topic = $candidate;
                break;
            }
        }
    }
    if ($topic === null && $events) {
        foreach ($events[0]['topics'] as $candidate) {
            if ($candidate['slug'] === $slug) {
                $topic = $candidate;
                break;
            }
        }
    }
    if ($topic === null) {
        foreach (newsroom_topics_index() as $candidate) {
            if ((string) ($candidate['slug'] ?? '') === $slug) {
                $topic = [
                    'slug' => (string) $candidate['slug'],
                    'label' => (string) $candidate['label'],
                ];
                break;
            }
        }
    }

    return ['topic' => $topic, 'stories' => $stories, 'events' => $events];
}

function newsroom_topic_story_groups(array $stories): array
{
    $leadId = isset($stories[0]['id']) ? (int) $stories[0]['id'] : 0;
    $upcoming = [];
    $recent = [];
    foreach ($stories as $story) {
        if ($leadId > 0 && (int) ($story['id'] ?? 0) === $leadId) {
            continue;
        }
        $type = (string) ($story['story_type'] ?? '');
        if ($type === 'meeting_preview') {
            $upcoming[] = $story;
        } else {
            $recent[] = $story;
        }
    }

    return [
        'upcoming' => array_slice($upcoming, 0, 4),
        'recent' => array_slice($recent, 0, 4),
        'all' => $stories,
    ];
}

function newsroom_topic_key_bodies(array $bundle, int $limit = 4): array
{
    $counts = [];
    foreach (($bundle['stories'] ?? []) as $story) {
        $body = trim((string) ($story['meta']['body_name'] ?? $story['body_name'] ?? ''));
        if ($body === '') {
            continue;
        }
        if (!isset($counts[$body])) {
            $counts[$body] = 0;
        }
        $counts[$body]++;
    }
    foreach (($bundle['events'] ?? []) as $event) {
        $body = trim((string) ($event['body_name'] ?? ''));
        if ($body === '') {
            continue;
        }
        if (!isset($counts[$body])) {
            $counts[$body] = 0;
        }
        $counts[$body]++;
    }

    arsort($counts);
    $result = [];
    foreach (array_slice($counts, 0, $limit, true) as $body => $count) {
        $result[] = ['body' => $body, 'count' => $count];
    }
    return $result;
}

function newsroom_topic_watch_text(array $topic, array $bundle): string
{
    $upcomingStories = newsroom_topic_story_groups($bundle['stories'] ?? [])['upcoming'];
    $upcomingEvents = array_slice($bundle['events'] ?? [], 0, 2);
    $parts = [];
    if ($upcomingStories) {
        $parts[] = count($upcomingStories) . ' upcoming meeting preview' . (count($upcomingStories) === 1 ? '' : 's');
    }
    if ($upcomingEvents) {
        $parts[] = count($upcomingEvents) . ' related event' . (count($upcomingEvents) === 1 ? '' : 's');
    }
    if (!$parts) {
        return 'There are no immediate upcoming items tagged to this beat, but the archive below tracks the ongoing issue.';
    }
    return 'What to watch next: ' . newsroom_sentence_list($parts) . '.';
}

function newsroom_homepage_priority_stories(int $limit = 4): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $rows = newsroom_db_read(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.headline,
            s.dek,
            s.summary,
            s.topic_tags_json,
            s.editorial_score,
            s.score_override,
            s.coverage_override,
            s.suggested_coverage_mode,
            s.workflow_status,
            s.watch_live,
            s.follow_up_needed,
            s.published_at,
            s.display_date,
            s.sort_date,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
           AND (s.story_type <> "meeting_preview" OR m.meeting_date >= DATE(' . newsroom_local_now_sql() . '))
           AND (
                s.watch_live = 1
                OR s.follow_up_needed = 1
                OR COALESCE(s.score_override, s.editorial_score) >= 72
           )
         ORDER BY
            CASE WHEN s.watch_live = 1 THEN 0 ELSE 1 END,
            CASE WHEN s.follow_up_needed = 1 THEN 0 ELSE 1 END,
            COALESCE(s.score_override, s.editorial_score) DESC,
            COALESCE(s.sort_date, s.display_date, s.published_at) DESC
         LIMIT :limit',
        [':limit' => $limit]
    );

    return array_map('newsroom_recent_story_presenter', $rows);
}

function newsroom_topic_spotlights(int $limit = 6): array
{
    $topics = newsroom_topics_index($limit);
    foreach ($topics as &$topic) {
        $bundle = newsroom_topic_bundle((string) $topic['slug'], 1, 1);
        $topic['intro'] = newsroom_topic_intro_text((string) $topic['slug'], (string) $topic['label'], $bundle);
    }
    unset($topic);

    return array_slice($topics, 0, $limit);
}

function newsroom_archive_filter_options(): array
{
    $topics = newsroom_topics_index();
    $topicOptions = [];
    foreach ($topics as $topic) {
        $topicOptions[(string) $topic['slug']] = (string) $topic['label'];
    }
    asort($topicOptions);

    $bodyOptions = [];
    if (newsroom_db_available()) {
        $statement = newsroom_db()->query(
            'SELECT body_name FROM (
                SELECT COALESCE(gb.normalized_name, m.governing_body, "") AS body_name
                FROM stories s
                LEFT JOIN meetings m ON m.id = s.meeting_id
                LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
                WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
                UNION
                SELECT COALESCE(body_name, source_category, "") AS body_name
                FROM community_events
                WHERE is_hidden = 0
            ) options
            WHERE body_name <> ""
            ORDER BY body_name ASC'
        );
        $bodyOptionsByLabel = [];
        foreach ($statement->fetchAll() as $row) {
            $rawBody = (string) $row['body_name'];
            $label = newsroom_public_body_name($rawBody);
            if ($label === '') {
                continue;
            }
            if (!isset($bodyOptionsByLabel[$label]) || $rawBody === $label) {
                $bodyOptionsByLabel[$label] = $rawBody;
            }
        }
        ksort($bodyOptionsByLabel);
        foreach ($bodyOptionsByLabel as $label => $rawBody) {
            $bodyOptions[$rawBody] = $label;
        }
    }

    return [
        'topics' => $topicOptions,
        'bodies' => $bodyOptions,
        'story_types' => [
            'meeting_preview' => 'Meeting preview',
            'minutes_recap' => 'Minutes recap',
            'brief' => 'Brief',
            'editorial' => 'Editorial',
            'column' => 'Column',
            'letter' => 'Letter',
            'community_event' => 'Community event',
        ],
    ];
}

function newsroom_archive_results(array $filters = [], int $limit = 100): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $query = trim((string) ($filters['q'] ?? ''));
    $entity = trim((string) ($filters['entity'] ?? 'all'));
    $topic = trim((string) ($filters['topic'] ?? 'all'));
    $body = trim((string) ($filters['body'] ?? 'all'));
    $storyType = trim((string) ($filters['story_type'] ?? 'all'));

    $sql = '
        SELECT * FROM (
            SELECT
                "story" AS entity_type,
                s.id AS entity_id,
                s.slug AS slug,
                s.headline AS title,
                s.story_type AS item_type,
                s.public_label,
                s.byline_name,
                s.byline_title,
                s.summary AS summary_text, NULL AS source_url, NULL AS source_type, NULL AS address_text,
                COALESCE(gb.normalized_name, m.governing_body, "") AS body_name,
                COALESCE(s.sort_date, s.display_date, s.published_at) AS occurs_at,
                s.topic_tags_json,
                s.editorial_score,
                s.score_override,
                COALESCE(NULLIF(s.coverage_override, ""), s.suggested_coverage_mode) AS effective_coverage_mode
            FROM stories s
            LEFT JOIN meetings m ON m.id = s.meeting_id
            LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
            WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
            UNION ALL
            SELECT
                "community_event" AS entity_type,
                ce.id AS entity_id,
                ce.slug AS slug,
                ce.title AS title,
                "community_event" AS item_type,
                ce.public_label,
                ce.byline_name,
                ce.byline_title,
                ce.description AS summary_text, ce.source_url, ce.source_type, ce.address_text,
                COALESCE(ce.body_name, ce.source_category, "") AS body_name,
                ce.starts_at AS occurs_at,
                ce.topic_tags_json,
                ce.editorial_score,
                ce.score_override,
                COALESCE(NULLIF(ce.coverage_override, ""), ce.suggested_coverage_mode) AS effective_coverage_mode
            FROM community_events ce
            WHERE ce.is_hidden = 0 AND NOT ' . newsroom_school_listing_alias_sql() . '
        ) archive_items
        WHERE 1 = 1';

    $params = [];
    if ($entity !== 'all') {
        $sql .= ' AND entity_type = :entity';
        $params[':entity'] = $entity;
    }
    if ($storyType !== 'all') {
        if ($storyType === 'community_event') {
            $sql .= ' AND entity_type = "community_event"';
        } else {
            $sql .= ' AND item_type = :story_type';
            $params[':story_type'] = $storyType;
        }
    }
    if ($body !== 'all') {
        $sql .= ' AND body_name = :body';
        $params[':body'] = $body;
    }
    if ($topic !== 'all') {
        $sql .= ' AND REPLACE(CAST(topic_tags_json AS CHAR(4000)), " ", "") LIKE :topic';
        $params[':topic'] = '%"slug":"' . str_replace(['%', '_'], ['\\%', '\\_'], $topic) . '"%';
    }
    if ($query !== '') {
        $sql .= ' AND (title LIKE :query OR summary_text LIKE :query OR body_name LIKE :query)';
        $params[':query'] = '%' . $query . '%';
    }

    $sql .= ' ORDER BY occurs_at DESC, COALESCE(score_override, editorial_score) DESC LIMIT :limit';
    $statement = newsroom_db()->prepare($sql);
    foreach ($params as $key => $value) {
        $statement->bindValue($key, $value, PDO::PARAM_STR);
    }
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $copy = $row['entity_type'] === 'story' ? newsroom_verified_preview_correction((string) $row['slug']) : null;
        if ($copy !== null) {
            $row['title'] = $copy['headline'];
            $row['summary_text'] = $copy['summary'];
        }
        $row['title'] = newsroom_public_headline((string) ($row['title'] ?? ''));
        $row['summary_text'] = newsroom_public_summary((string) ($row['summary_text'] ?? ''));
        if ($row['entity_type'] === 'community_event') {
            $source = [
                'id' => $row['entity_id'], 'starts_at' => $row['occurs_at'], 'title' => $row['title'],
                'source_url' => $row['source_url'], 'source_type' => $row['source_type'],
                'address_text' => $row['address_text'], 'description' => $row['summary_text'],
            ];
            [$row['summary_text']] = newsroom_corrected_event_description($source, $row['summary_text']);
            $edition = newsroom_verified_event_copy($source, $row['summary_text']);
            $row['all_day'] = !empty($edition['all_day']);
            $row['occurs_at'] = $edition['corrected_start'] ?? $row['occurs_at'];
            $row['title'] = $edition['title'] ?? $row['title'];
            $row['summary_text'] = $edition['summary'] ?? $row['summary_text'];
            $upperCape = newsroom_upper_cape_venue_correction($source);
            if ($upperCape !== null) {
                $row['summary_text'] = str_ireplace($upperCape['old'], $upperCape['location'], $row['summary_text']);
            }
            $schoolCouncil = newsroom_school_council_correction($source);
            if ($schoolCouncil !== null) {
                $row['title'] = $schoolCouncil['title'];
                $row['summary_text'] = $schoolCouncil['summary'];
            }
        }
        $row['body_name'] = newsroom_public_body_name((string) ($row['body_name'] ?? ''));
        $row['effective_score'] = isset($row['score_override']) && $row['score_override'] !== null ? (int) $row['score_override'] : (int) $row['editorial_score'];
        $row['topics'] = newsroom_parse_topics($row['topic_tags_json'] ?? null);
        $rank = $row['effective_score'];
        $occursAt = strtotime((string) ($row['occurs_at'] ?? ''));
        if ($occursAt !== false) {
            $daysOld = max(0, (time() - $occursAt) / 86400);
            $rank += max(0, 24 - min(24, $daysOld * 1.1));
        }
        if ((string) ($row['entity_type'] ?? '') === 'story') {
            $rank += 12;
        }
        if ((string) ($row['item_type'] ?? '') === 'minutes_recap') {
            $rank += 6;
        }
        if ((string) ($row['item_type'] ?? '') === 'meeting_preview') {
            $rank += 4;
        }
        if ($query !== '') {
            $haystacks = [
                strtolower((string) ($row['title'] ?? '')),
                strtolower((string) ($row['summary_text'] ?? '')),
                strtolower((string) ($row['body_name'] ?? '')),
            ];
            $queryNeedle = strtolower($query);
            foreach ($haystacks as $haystack) {
                if ($haystack === '') {
                    continue;
                }
                if (strpos($haystack, $queryNeedle) !== false) {
                    $rank += 18;
                    break;
                }
            }
        }
        $row['editorial_rank'] = $rank;
        if ((string) $row['entity_type'] === 'story') {
            $row['public_url'] = newsroom_story_url_from_slug((string) $row['slug']);
            $row['label'] = newsroom_story_label($row);
            $row['byline'] = newsroom_story_byline($row);
        } else {
            $row['public_url'] = newsroom_community_event_url_from_parts((int) $row['entity_id'], (string) $row['slug']);
            $row['label'] = newsroom_event_label($row);
            $row['byline'] = newsroom_event_byline($row);
            $row['event_tier'] = newsroom_event_tier_data($row);
        }
    }
    unset($row);

    usort($rows, static function (array $a, array $b): int {
        $rankCompare = ((float) ($b['editorial_rank'] ?? 0)) <=> ((float) ($a['editorial_rank'] ?? 0));
        if ($rankCompare !== 0) {
            return $rankCompare;
        }
        return strcmp((string) ($b['occurs_at'] ?? ''), (string) ($a['occurs_at'] ?? ''));
    });

    return $rows;
}

function newsroom_follow_up_slug(string $title, int $id = 0): string
{
    $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
    if ($slug === '') {
        $slug = 'follow-up';
    }
    return $id > 0 ? $slug . '-' . $id : $slug;
}

function newsroom_source_lead_slug(string $title, int $sourceItemId = 0): string
{
    $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
    if ($slug === '') {
        $slug = 'source-lead';
    }
    return $sourceItemId > 0 ? $slug . '-' . $sourceItemId : $slug;
}

function newsroom_source_lead_workflow_options(): array
{
    return [
        'monitor' => 'Monitor',
        'assigned' => 'Assigned',
        'draft' => 'Draft in progress',
        'done' => 'Done',
    ];
}

function newsroom_source_lead_type_label(string $type): string
{
    $labels = [
        'public_safety' => 'Public Safety',
        'environment' => 'Environment',
        'community_context' => 'Community Context',
        'source_lead' => 'Source Lead',
    ];
    return $labels[$type] ?? ucwords(str_replace('_', ' ', $type));
}

function newsroom_source_lead_score(array $item): array
{
    $signals = [];
    $score = 0;
    $sourceSlug = (string) ($item['source_slug'] ?? '');
    $title = strtolower((string) ($item['title'] ?? ''));
    $publishedAt = (string) ($item['published_at'] ?? '');
    $rawMeta = newsroom_parse_json($item['raw_meta_json'] ?? null);

    if ($sourceSlug === 'wareham-police-logs') {
        $score += 34;
        $signals[] = ['reason' => 'Official public-safety record', 'weight' => 34];
        $score -= 10;
        $signals[] = ['reason' => 'Routine daily log unless elevated later', 'weight' => -10];
    } elseif ($sourceSlug === 'buzzards-bay-coalition-news') {
        $score += 28;
        $signals[] = ['reason' => 'Strong regional context source', 'weight' => 28];
        if (strpos($title, 'wareham') !== false || strpos($title, 'buzzards bay') !== false) {
            $score += 8;
            $signals[] = ['reason' => 'Direct regional or Wareham relevance', 'weight' => 8];
        }
    }

    if ($publishedAt !== '') {
        $publishedStamp = strtotime($publishedAt);
        if ($publishedStamp !== false) {
            $daysOld = (time() - $publishedStamp) / 86400;
            if ($daysOld <= 2) {
                $score += 18;
                $signals[] = ['reason' => 'Very recent', 'weight' => 18];
            } elseif ($daysOld <= 7) {
                $score += 12;
                $signals[] = ['reason' => 'Recent', 'weight' => 12];
            } elseif ($daysOld <= 30) {
                $score += 6;
                $signals[] = ['reason' => 'Still timely', 'weight' => 6];
            } elseif ($daysOld > 180) {
                $score -= 12;
                $signals[] = ['reason' => 'Older archival lead', 'weight' => -12];
            }
        }
    }

    if ($sourceSlug === 'buzzards-bay-coalition-news') {
        $excerpt = strtolower((string) ($rawMeta['excerpt'] ?? ''));
        foreach (['restoration', 'pollution', 'water quality', 'watershed', 'dam removal', 'bog restoration'] as $needle) {
            if (strpos($title . ' ' . $excerpt, $needle) !== false) {
                $score += 10;
                $signals[] = ['reason' => 'Clear environmental-policy angle', 'weight' => 10];
                break;
            }
        }
    }

    $leadType = 'source_lead';
    if ($sourceSlug === 'wareham-police-logs') {
        $leadType = 'public_safety';
    } elseif ($sourceSlug === 'buzzards-bay-coalition-news') {
        $leadType = 'environment';
    }

    return [
        'score' => max(0, min(100, $score)),
        'signals' => $signals,
        'lead_type' => $leadType,
    ];
}

function newsroom_ensure_source_lead(int $sourceItemId): ?array
{
    if (!newsroom_db_available() || $sourceItemId <= 0) {
        return null;
    }

    $lookup = newsroom_db()->prepare(
        'SELECT sl.*
         FROM source_leads sl
         WHERE sl.source_item_id = :id
         LIMIT 1'
    );
    $lookup->execute([':id' => $sourceItemId]);
    $existing = $lookup->fetch();
    if ($existing) {
        return $existing;
    }

    $sourceStatement = newsroom_db()->prepare(
        'SELECT si.id, si.title, si.published_at, si.raw_meta_json, si.canonical_url, s.slug AS source_slug, s.name AS source_name
         FROM source_items si
         INNER JOIN sources s ON s.id = si.source_id
         WHERE si.id = :id
         LIMIT 1'
    );
    $sourceStatement->execute([':id' => $sourceItemId]);
    $sourceItem = $sourceStatement->fetch();
    if (!$sourceItem) {
        return null;
    }

    $scoring = newsroom_source_lead_score($sourceItem);
    $title = trim((string) ($sourceItem['title'] ?? ''));
    $insert = newsroom_db()->prepare(
        'INSERT INTO source_leads (
            source_item_id,
            title,
            slug,
            lead_type,
            workflow_status,
            priority,
            editorial_score,
            editorial_signals_json
        ) VALUES (
            :source_item_id,
            :title,
            :slug,
            :lead_type,
            "monitor",
            "normal",
            :editorial_score,
            :editorial_signals_json
        )'
    );
    $insert->execute([
        ':source_item_id' => $sourceItemId,
        ':title' => $title !== '' ? $title : 'Source lead',
        ':slug' => newsroom_source_lead_slug($title !== '' ? $title : 'Source lead', $sourceItemId),
        ':lead_type' => $scoring['lead_type'],
        ':editorial_score' => (int) $scoring['score'],
        ':editorial_signals_json' => json_encode($scoring['signals']),
    ]);

    $lookup->execute([':id' => $sourceItemId]);
    return $lookup->fetch() ?: null;
}

function newsroom_source_leads(int $limit = 120): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            si.id AS source_item_id,
            si.title,
            si.canonical_url,
            si.published_at,
            si.raw_meta_json,
            s.slug AS source_slug,
            s.name AS source_name,
            sl.workflow_status,
            sl.priority,
            sl.notes,
            sl.reported_angle,
            sl.editorial_score,
            sl.editorial_signals_json,
            sl.lead_type
         FROM source_items si
         INNER JOIN sources s ON s.id = si.source_id
         LEFT JOIN source_leads sl ON sl.source_item_id = si.id
         WHERE s.slug IN ("wareham-police-logs", "buzzards-bay-coalition-news")
         ORDER BY COALESCE(sl.updated_at, si.published_at, si.updated_at, si.created_at) DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();

    foreach ($rows as &$row) {
        $scoring = newsroom_source_lead_score($row);
        $row['lead_type'] = (string) ($row['lead_type'] ?? $scoring['lead_type']);
        $row['effective_score'] = isset($row['editorial_score']) && $row['editorial_score'] !== null
            ? (int) $row['editorial_score']
            : (int) $scoring['score'];
        $row['signals'] = newsroom_sorted_signals($row['editorial_signals_json'] ?? json_encode($scoring['signals']));
        $row['workflow_status'] = (string) ($row['workflow_status'] ?: 'monitor');
        $row['priority'] = (string) ($row['priority'] ?: 'normal');
        $row['public_url'] = (string) ($row['canonical_url'] ?? '');
        $row['published_label'] = newsroom_editorial_datetime((string) ($row['published_at'] ?? ''));
    }
    unset($row);

    usort($rows, static function (array $a, array $b): int {
        $scoreCompare = ((int) ($b['effective_score'] ?? 0)) <=> ((int) ($a['effective_score'] ?? 0));
        if ($scoreCompare !== 0) {
            return $scoreCompare;
        }
        return strcmp((string) ($b['published_at'] ?? ''), (string) ($a['published_at'] ?? ''));
    });

    return $rows;
}

function newsroom_source_lead_item(int $sourceItemId): ?array
{
    if (!newsroom_db_available() || $sourceItemId <= 0) {
        return null;
    }

    newsroom_ensure_source_lead($sourceItemId);

    $statement = newsroom_db()->prepare(
        'SELECT
            si.id AS source_item_id,
            si.title,
            si.canonical_url,
            si.published_at,
            si.raw_meta_json,
            s.slug AS source_slug,
            s.name AS source_name,
            sl.*
         FROM source_items si
         INNER JOIN sources s ON s.id = si.source_id
         INNER JOIN source_leads sl ON sl.source_item_id = si.id
         WHERE si.id = :id
         LIMIT 1'
    );
    $statement->execute([':id' => $sourceItemId]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }

    $scoring = newsroom_source_lead_score($row);
    $row['lead_type'] = (string) ($row['lead_type'] ?? $scoring['lead_type']);
    $row['effective_score'] = isset($row['editorial_score']) && $row['editorial_score'] !== null
        ? (int) $row['editorial_score']
        : (int) $scoring['score'];
    $row['signals'] = newsroom_sorted_signals($row['editorial_signals_json'] ?? json_encode($scoring['signals']));
    $row['raw_meta'] = newsroom_parse_json($row['raw_meta_json'] ?? null);
    return $row;
}

function newsroom_save_source_lead(int $sourceItemId, array $payload): void
{
    if (!newsroom_db_available() || $sourceItemId <= 0) {
        return;
    }
    newsroom_ensure_source_lead($sourceItemId);

    $title = trim((string) ($payload['title'] ?? ''));
    $workflowStatus = trim((string) ($payload['workflow_status'] ?? 'monitor'));
    $priority = trim((string) ($payload['priority'] ?? 'normal'));
    $notes = trim((string) ($payload['notes'] ?? ''));
    $reportedAngle = trim((string) ($payload['reported_angle'] ?? ''));
    $draftHeadline = trim((string) ($payload['draft_headline'] ?? ''));
    $draftDek = trim((string) ($payload['draft_dek'] ?? ''));
    $draftBody = trim((string) ($payload['draft_body'] ?? ''));
    $questionsToAnswer = trim((string) ($payload['questions_to_answer'] ?? ''));
    $factCheckNotes = trim((string) ($payload['fact_check_notes'] ?? ''));
    $nextStepsNotes = trim((string) ($payload['next_steps_notes'] ?? ''));

    $statement = newsroom_db()->prepare(
        'UPDATE source_leads
         SET title = :title,
             slug = :slug,
             workflow_status = :workflow_status,
             priority = :priority,
             notes = :notes,
             reported_angle = :reported_angle,
             draft_headline = :draft_headline,
             draft_dek = :draft_dek,
             draft_body = :draft_body,
             questions_to_answer = :questions_to_answer,
             fact_check_notes = :fact_check_notes,
             next_steps_notes = :next_steps_notes
         WHERE source_item_id = :source_item_id'
    );
    $statement->execute([
        ':title' => $title !== '' ? $title : 'Source lead',
        ':slug' => newsroom_source_lead_slug($title !== '' ? $title : 'Source lead', $sourceItemId),
        ':workflow_status' => $workflowStatus !== '' ? $workflowStatus : 'monitor',
        ':priority' => $priority !== '' ? $priority : 'normal',
        ':notes' => $notes !== '' ? $notes : null,
        ':reported_angle' => $reportedAngle !== '' ? $reportedAngle : null,
        ':draft_headline' => $draftHeadline !== '' ? $draftHeadline : null,
        ':draft_dek' => $draftDek !== '' ? $draftDek : null,
        ':draft_body' => $draftBody !== '' ? $draftBody : null,
        ':questions_to_answer' => $questionsToAnswer !== '' ? $questionsToAnswer : null,
        ':fact_check_notes' => $factCheckNotes !== '' ? $factCheckNotes : null,
        ':next_steps_notes' => $nextStepsNotes !== '' ? $nextStepsNotes : null,
        ':source_item_id' => $sourceItemId,
    ]);
}

function newsroom_follow_up_source_types(): array
{
    return [
        'official' => 'Official record',
        'local' => 'Local source',
        'state' => 'State / regional source',
        'background' => 'Background / archive',
        'other' => 'Other',
    ];
}

function newsroom_follow_up_source_priorities(): array
{
    return [
        'primary' => 'Primary',
        'supporting' => 'Supporting',
        'reference' => 'Reference',
    ];
}

function newsroom_follow_up_outreach_statuses(): array
{
    return [
        'not_started' => 'Not started',
        'ready' => 'Ready to contact',
        'queued' => 'Queued',
        'sent' => 'Sent',
        'responded' => 'Responded',
        'declined' => 'Declined',
        'closed' => 'Closed',
    ];
}

function newsroom_follow_up_quote_statuses(): array
{
    return [
        'not_requested' => 'Not requested',
        'requested' => 'Requested',
        'received' => 'Received',
        'usable' => 'Usable',
        'declined' => 'Declined',
    ];
}

function newsroom_follow_up_sources(int $followUpId): array
{
    if (!newsroom_db_available() || $followUpId <= 0) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT *
         FROM follow_up_sources
         WHERE follow_up_id = :id
         ORDER BY
            CASE priority
                WHEN "primary" THEN 0
                WHEN "supporting" THEN 1
                ELSE 2
            END,
            id ASC'
    );
    $statement->execute([':id' => $followUpId]);
    return $statement->fetchAll() ?: [];
}

function newsroom_follow_up_contacts(int $followUpId): array
{
    if (!newsroom_db_available() || $followUpId <= 0) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT *
         FROM follow_up_contacts
         WHERE follow_up_id = :id
         ORDER BY
            CASE outreach_status
                WHEN "responded" THEN 0
                WHEN "sent" THEN 1
                WHEN "queued" THEN 2
                WHEN "ready" THEN 3
                ELSE 4
            END,
            id ASC'
    );
    $statement->execute([':id' => $followUpId]);
    return $statement->fetchAll() ?: [];
}

function newsroom_follow_up_empty_source_row(): array
{
    return [
        'source_type' => 'official',
        'title' => '',
        'source_url' => '',
        'publisher' => '',
        'priority' => 'supporting',
        'notes' => '',
    ];
}

function newsroom_follow_up_empty_contact_row(): array
{
    return [
        'full_name' => '',
        'role_title' => '',
        'organization' => '',
        'email' => '',
        'outreach_status' => 'not_started',
        'quote_status' => 'not_requested',
        'quote_text' => '',
        'notes' => '',
    ];
}

function newsroom_prepare_follow_up_sources(array $payload): array
{
    $sourceTypes = newsroom_follow_up_source_types();
    $priorities = newsroom_follow_up_source_priorities();
    $rows = [];
    $count = max(
        count($payload['source_title'] ?? []),
        count($payload['source_url'] ?? []),
        count($payload['source_notes'] ?? []),
        count($payload['source_type'] ?? []),
        count($payload['source_priority'] ?? [])
    );

    for ($index = 0; $index < $count; $index++) {
        $title = trim((string) (($payload['source_title'][$index] ?? '')));
        $url = trim((string) (($payload['source_url'][$index] ?? '')));
        $publisher = trim((string) (($payload['source_publisher'][$index] ?? '')));
        $notes = trim((string) (($payload['source_notes'][$index] ?? '')));
        if ($title === '' && $url === '' && $publisher === '' && $notes === '') {
            continue;
        }

        $type = trim((string) (($payload['source_type'][$index] ?? 'official')));
        if (!isset($sourceTypes[$type])) {
            $type = 'other';
        }

        $priority = trim((string) (($payload['source_priority'][$index] ?? 'supporting')));
        if (!isset($priorities[$priority])) {
            $priority = 'supporting';
        }

        $rows[] = [
            'source_type' => $type,
            'title' => $title !== '' ? $title : null,
            'source_url' => $url !== '' ? $url : null,
            'publisher' => $publisher !== '' ? $publisher : null,
            'priority' => $priority,
            'notes' => $notes !== '' ? $notes : null,
        ];
    }

    return $rows;
}

function newsroom_prepare_follow_up_contacts(array $payload): array
{
    $outreachStatuses = newsroom_follow_up_outreach_statuses();
    $quoteStatuses = newsroom_follow_up_quote_statuses();
    $rows = [];
    $count = max(
        count($payload['contact_name'] ?? []),
        count($payload['contact_email'] ?? []),
        count($payload['contact_notes'] ?? []),
        count($payload['contact_outreach_status'] ?? []),
        count($payload['contact_quote_status'] ?? [])
    );

    for ($index = 0; $index < $count; $index++) {
        $fullName = trim((string) (($payload['contact_name'][$index] ?? '')));
        $roleTitle = trim((string) (($payload['contact_role_title'][$index] ?? '')));
        $organization = trim((string) (($payload['contact_organization'][$index] ?? '')));
        $email = trim((string) (($payload['contact_email'][$index] ?? '')));
        $quoteText = trim((string) (($payload['contact_quote_text'][$index] ?? '')));
        $notes = trim((string) (($payload['contact_notes'][$index] ?? '')));
        if ($fullName === '' && $roleTitle === '' && $organization === '' && $email === '' && $quoteText === '' && $notes === '') {
            continue;
        }

        $outreachStatus = trim((string) (($payload['contact_outreach_status'][$index] ?? 'not_started')));
        if (!isset($outreachStatuses[$outreachStatus])) {
            $outreachStatus = 'not_started';
        }

        $quoteStatus = trim((string) (($payload['contact_quote_status'][$index] ?? 'not_requested')));
        if (!isset($quoteStatuses[$quoteStatus])) {
            $quoteStatus = 'not_requested';
        }

        $rows[] = [
            'full_name' => $fullName !== '' ? $fullName : null,
            'role_title' => $roleTitle !== '' ? $roleTitle : null,
            'organization' => $organization !== '' ? $organization : null,
            'email' => $email !== '' ? $email : null,
            'outreach_status' => $outreachStatus,
            'quote_status' => $quoteStatus,
            'quote_text' => $quoteText !== '' ? $quoteText : null,
            'notes' => $notes !== '' ? $notes : null,
        ];
    }

    return $rows;
}

function newsroom_upsert_follow_up_from_story(int $storyId, string $priority = 'normal'): ?int
{
    if (!newsroom_db_available() || $storyId <= 0) {
        return null;
    }

    $check = newsroom_db()->prepare(
        'SELECT id FROM follow_up_items
         WHERE source_story_id = :story_id
           AND workflow_status <> "done"
         ORDER BY id DESC
         LIMIT 1'
    );
    $check->execute([':story_id' => $storyId]);
    $existing = $check->fetch();
    if ($existing) {
        return (int) $existing['id'];
    }

    $story = newsroom_recap_queue_item($storyId);
    if (!$story) {
        $storyStatement = newsroom_db()->prepare(
            'SELECT id, slug, headline, topic_tags_json FROM stories WHERE id = :id LIMIT 1'
        );
        $storyStatement->execute([':id' => $storyId]);
        $story = $storyStatement->fetch() ?: null;
    }
    if (!$story) {
        return null;
    }

    $title = trim((string) ($story['headline'] ?? '')) . ' follow-up';
    $topicTagsJson = isset($story['topic_tags_json']) ? (string) $story['topic_tags_json'] : json_encode($story['topics'] ?? []);

    $insert = newsroom_db()->prepare(
        'INSERT INTO follow_up_items (
            source_story_id,
            source_story_slug,
            title,
            slug,
            topic_tags_json,
            workflow_status,
            priority,
            notes,
            draft_headline,
            draft_body
        ) VALUES (
            :source_story_id,
            :source_story_slug,
            :title,
            :slug,
            :topic_tags_json,
            "draft",
            :priority,
            :notes,
            :draft_headline,
            :draft_body
        )'
    );
    $insert->execute([
        ':source_story_id' => $storyId,
        ':source_story_slug' => (string) ($story['slug'] ?? ''),
        ':title' => $title,
        ':slug' => newsroom_follow_up_slug($title),
        ':topic_tags_json' => $topicTagsJson ?: json_encode([]),
        ':priority' => $priority,
        ':notes' => 'Generated from recap workspace.',
        ':draft_headline' => $title,
        ':draft_body' => "Follow-up angle\n- What changed after the meeting?\n- Who is affected?\n- What comes next?\n",
    ]);

    return (int) newsroom_db()->lastInsertId();
}

function newsroom_follow_up_items(int $limit = 60): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            fu.*,
            s.headline AS source_headline,
            s.slug AS source_slug,
            s.summary AS source_summary,
            s.workflow_status AS source_workflow_status,
            (SELECT COUNT(*) FROM follow_up_sources fs WHERE fs.follow_up_id = fu.id) AS source_count,
            (SELECT COUNT(*) FROM follow_up_contacts fc WHERE fc.follow_up_id = fu.id) AS contact_count
         FROM follow_up_items fu
         INNER JOIN stories s ON s.id = fu.source_story_id
         ORDER BY
            CASE fu.workflow_status
                WHEN "watch_live" THEN 0
                WHEN "assigned" THEN 1
                WHEN "draft" THEN 2
                WHEN "done" THEN 4
                ELSE 3
            END,
            CASE fu.priority
                WHEN "must_cover" THEN 0
                WHEN "high" THEN 1
                ELSE 2
            END,
            fu.updated_at DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['public_url'] = newsroom_story_url_from_slug((string) ($row['source_slug'] ?? ''));
        $row['topics'] = newsroom_parse_topics($row['topic_tags_json'] ?? null);
    }
    unset($row);

    return $rows;
}

function newsroom_follow_up_item(int $id): ?array
{
    if (!newsroom_db_available() || $id <= 0) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            fu.*,
            s.headline AS source_headline,
            s.slug AS source_slug,
            s.summary AS source_summary,
            s.workflow_status AS source_workflow_status,
            s.summary AS source_summary,
            (SELECT COUNT(*) FROM follow_up_sources fs WHERE fs.follow_up_id = fu.id) AS source_count,
            (SELECT COUNT(*) FROM follow_up_contacts fc WHERE fc.follow_up_id = fu.id) AS contact_count
         FROM follow_up_items fu
         INNER JOIN stories s ON s.id = fu.source_story_id
         WHERE fu.id = :id
         LIMIT 1'
    );
    $statement->execute([':id' => $id]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }
    $row['public_url'] = newsroom_story_url_from_slug((string) ($row['source_slug'] ?? ''));
    $row['topics'] = newsroom_parse_topics($row['topic_tags_json'] ?? null);
    $row['sources'] = newsroom_follow_up_sources($id);
    $row['contacts'] = newsroom_follow_up_contacts($id);
    $row['sources'][] = newsroom_follow_up_empty_source_row();
    $row['contacts'][] = newsroom_follow_up_empty_contact_row();
    return $row;
}

function newsroom_save_follow_up_item(int $id, array $payload): void
{
    if (!newsroom_db_available() || $id <= 0) {
        return;
    }

    $title = trim((string) ($payload['title'] ?? ''));
    $status = trim((string) ($payload['workflow_status'] ?? 'draft'));
    $priority = trim((string) ($payload['priority'] ?? 'normal'));
    $notes = trim((string) ($payload['notes'] ?? ''));
    $draftHeadline = trim((string) ($payload['draft_headline'] ?? ''));
    $draftDek = trim((string) ($payload['draft_dek'] ?? ''));
    $reportedAngle = trim((string) ($payload['reported_angle'] ?? ''));
    $questionsToAnswer = trim((string) ($payload['questions_to_answer'] ?? ''));
    $factCheckNotes = trim((string) ($payload['fact_check_notes'] ?? ''));
    $nextStepsNotes = trim((string) ($payload['next_steps_notes'] ?? ''));
    $draftBody = trim((string) ($payload['draft_body'] ?? ''));
    $sources = newsroom_prepare_follow_up_sources($payload);
    $contacts = newsroom_prepare_follow_up_contacts($payload);

    newsroom_db()->beginTransaction();
    try {
        $statement = newsroom_db()->prepare(
            'UPDATE follow_up_items
             SET title = :title,
                 slug = :slug,
                 workflow_status = :workflow_status,
                 priority = :priority,
                 notes = :notes,
                 draft_headline = :draft_headline,
                 draft_dek = :draft_dek,
                 reported_angle = :reported_angle,
                 questions_to_answer = :questions_to_answer,
                 fact_check_notes = :fact_check_notes,
                 next_steps_notes = :next_steps_notes,
                 draft_body = :draft_body
             WHERE id = :id'
        );
        $statement->execute([
            ':title' => $title !== '' ? $title : 'Follow-up story',
            ':slug' => newsroom_follow_up_slug($title !== '' ? $title : 'Follow-up story', $id),
            ':workflow_status' => $status !== '' ? $status : 'draft',
            ':priority' => $priority !== '' ? $priority : 'normal',
            ':notes' => $notes !== '' ? $notes : null,
            ':draft_headline' => $draftHeadline !== '' ? $draftHeadline : null,
            ':draft_dek' => $draftDek !== '' ? $draftDek : null,
            ':reported_angle' => $reportedAngle !== '' ? $reportedAngle : null,
            ':questions_to_answer' => $questionsToAnswer !== '' ? $questionsToAnswer : null,
            ':fact_check_notes' => $factCheckNotes !== '' ? $factCheckNotes : null,
            ':next_steps_notes' => $nextStepsNotes !== '' ? $nextStepsNotes : null,
            ':draft_body' => $draftBody !== '' ? $draftBody : null,
            ':id' => $id,
        ]);

        newsroom_db()->prepare('DELETE FROM follow_up_sources WHERE follow_up_id = :id')->execute([':id' => $id]);
        newsroom_db()->prepare('DELETE FROM follow_up_contacts WHERE follow_up_id = :id')->execute([':id' => $id]);

        if ($sources) {
            $insertSource = newsroom_db()->prepare(
                'INSERT INTO follow_up_sources (
                    follow_up_id,
                    source_type,
                    title,
                    source_url,
                    publisher,
                    priority,
                    notes
                ) VALUES (
                    :follow_up_id,
                    :source_type,
                    :title,
                    :source_url,
                    :publisher,
                    :priority,
                    :notes
                )'
            );
            foreach ($sources as $source) {
                $insertSource->execute([
                    ':follow_up_id' => $id,
                    ':source_type' => $source['source_type'],
                    ':title' => $source['title'],
                    ':source_url' => $source['source_url'],
                    ':publisher' => $source['publisher'],
                    ':priority' => $source['priority'],
                    ':notes' => $source['notes'],
                ]);
            }
        }

        if ($contacts) {
            $insertContact = newsroom_db()->prepare(
                'INSERT INTO follow_up_contacts (
                    follow_up_id,
                    full_name,
                    role_title,
                    organization,
                    email,
                    outreach_status,
                    quote_status,
                    quote_text,
                    notes
                ) VALUES (
                    :follow_up_id,
                    :full_name,
                    :role_title,
                    :organization,
                    :email,
                    :outreach_status,
                    :quote_status,
                    :quote_text,
                    :notes
                )'
            );
            foreach ($contacts as $contact) {
                $insertContact->execute([
                    ':follow_up_id' => $id,
                    ':full_name' => $contact['full_name'],
                    ':role_title' => $contact['role_title'],
                    ':organization' => $contact['organization'],
                    ':email' => $contact['email'],
                    ':outreach_status' => $contact['outreach_status'],
                    ':quote_status' => $contact['quote_status'],
                    ':quote_text' => $contact['quote_text'],
                    ':notes' => $contact['notes'],
                ]);
            }
        }

        newsroom_db()->commit();
    } catch (Throwable $exception) {
        if (newsroom_db()->inTransaction()) {
            newsroom_db()->rollBack();
        }
        throw $exception;
    }
}

function newsroom_apply_recap_action(int $storyId, string $action): ?int
{
    if (!newsroom_db_available() || $storyId <= 0) {
        return null;
    }

    switch ($action) {
        case 'mark_done':
            newsroom_db()->prepare(
                'UPDATE stories
                 SET workflow_status = "done", follow_up_needed = 0
                 WHERE id = :id'
            )->execute([':id' => $storyId]);
            return null;
        case 'minutes_reconciled':
            newsroom_db()->prepare(
                'UPDATE stories
                 SET workflow_status = "done"
                 WHERE id = :id'
            )->execute([':id' => $storyId]);
            return null;
        case 'queue_watch':
            newsroom_db()->prepare(
                'UPDATE stories
                 SET watch_live = 1,
                     follow_up_needed = 1,
                     workflow_status = "follow_up_story"
                 WHERE id = :id'
            )->execute([':id' => $storyId]);
            return newsroom_upsert_follow_up_from_story($storyId, 'must_cover');
        case 'create_follow_up':
            newsroom_db()->prepare(
                'UPDATE stories
                 SET follow_up_needed = 1,
                     workflow_status = "follow_up_story"
                 WHERE id = :id'
            )->execute([':id' => $storyId]);
            return newsroom_upsert_follow_up_from_story($storyId, 'high');
        default:
            return null;
    }
}

function newsroom_live_watch_queue(int $limit = 40): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            s.id,
            s.slug,
            s.headline,
            s.summary,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.live_prep_notes,
            s.workflow_status,
            s.watch_live,
            s.follow_up_needed,
            m.meeting_date,
            TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name,
            (
                SELECT COALESCE(d.document_url, ma.source_url)
                FROM meeting_artifacts ma
                LEFT JOIN documents d ON d.id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_url,
            (
                SELECT de.structured_json
                FROM meeting_artifacts ma
                INNER JOIN (
                    SELECT de1.*
                    FROM document_extractions de1
                    INNER JOIN (
                        SELECT document_id, MAX(id) AS max_id
                        FROM document_extractions
                        GROUP BY document_id
                    ) latest_extraction ON latest_extraction.max_id = de1.id
                ) de ON de.document_id = ma.document_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_structured_json,
            (
                SELECT si.raw_meta_json
                FROM meeting_artifacts ma
                INNER JOIN source_items si ON si.id = ma.source_item_id
                WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
                ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC
                LIMIT 1
            ) AS agenda_source_meta_json
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
           AND s.watch_live = 1
         ORDER BY m.meeting_date ASC, m.meeting_time ASC, s.id DESC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    $rows = array_map('newsroom_recent_story_presenter', $statement->fetchAll());
    foreach ($rows as &$row) {
        $row['live_prep'] = newsroom_live_watch_prep($row);
    }
    unset($row);
    return $rows;
}

function newsroom_live_watch_prep(array $story): array
{
    $remote = $story['meta']['remote'] ?? [];
    $location = trim((string) ($story['meta']['location_name'] ?? ''));
    $sourceType = 'Official website';
    if (!empty($remote['join_url'])) {
        $sourceType = 'Zoom';
    } elseif (!empty($story['meta']['agenda_url']) && stripos((string) $story['meta']['agenda_url'], 'youtube') !== false) {
        $sourceType = 'YouTube';
    }

    $checks = [
        'Verify the meeting start time and any room or venue change.',
        'Open the agenda before the meeting starts and note the top issues.',
        'Watch for motions, votes, continuances, and explicit next steps.',
    ];
    if (!empty($remote['join_url'])) {
        $checks[] = 'Join the public Zoom a few minutes early and confirm the posted ID and passcode work.';
    }
    if ($location !== '') {
        $checks[] = 'Confirm whether the meeting is hybrid and whether the posted location still matches the agenda.';
    }

    return [
        'source_type' => $sourceType,
        'checklist' => $checks,
    ];
}

function newsroom_save_live_prep_notes(string $entityType, int $id, string $notes): void
{
    if (!newsroom_db_available() || $id <= 0) {
        return;
    }

    if ($entityType === 'story') {
        $statement = newsroom_db()->prepare('UPDATE stories SET live_prep_notes = :notes WHERE id = :id');
        $statement->execute([':notes' => trim($notes) !== '' ? trim($notes) : null, ':id' => $id]);
        return;
    }

    if ($entityType === 'community_event') {
        $statement = newsroom_db()->prepare('UPDATE community_events SET live_prep_notes = :notes WHERE id = :id');
        $statement->execute([':notes' => trim($notes) !== '' ? trim($notes) : null, ':id' => $id]);
    }
}

function newsroom_latest_run_status(): ?array
{
    if (!newsroom_db_available()) {
        return null;
    }

    $rows = newsroom_db_read(
        'SELECT id, started_at, finished_at, run_status, items_discovered, stories_published, stories_updated, events_created, events_updated
         FROM generation_runs
         ORDER BY id DESC
         LIMIT 1',
        []);
    $row = $rows[0] ?? null;
    if (!$row) {
        return null;
    }

    if ($row['run_status'] !== 'completed' || empty($row['finished_at'])) {
        $completed = newsroom_db_read(
            "SELECT MAX(finished_at) AS last_completed_at FROM generation_runs WHERE run_status = 'completed'",
            []
        );
        $row['last_completed_at'] = $completed[0]['last_completed_at'] ?? null;
    }

    $status = strtolower(trim((string) $row['run_status']));
    $timestamp = $row['finished_at'] ?: $row['started_at'];
    $stamp = $timestamp ? strtotime($timestamp . ' UTC') : false;
    $age = $stamp === false ? null : max(0, time() - $stamp);
    $row['age_hours'] = $age === null ? null : round($age / 3600, 1);
    $row['health_label'] = match ($status) {
        'running' => $age !== null && $age < 7200 ? 'Running' : 'Overdue',
        'failed' => 'Failed',
        'completed' => $row['finished_at'] && $age !== null && $age <= 86400 ? 'Fresh' : 'Stale',
        default => 'Unknown',
    };
    $row['is_stale'] = !in_array($row['health_label'], ['Running', 'Fresh'], true);
    return $row;
}

function newsroom_unique_story_slug(string $headline, int $ignoreId = 0): string
{
    $base = newsroom_slugify($headline, 'story');
    $slug = $base;
    $suffix = 2;

    while (newsroom_db_available()) {
        $statement = newsroom_db()->prepare(
            'SELECT id FROM stories WHERE slug = :slug AND id <> :ignore_id LIMIT 1'
        );
        $statement->execute([':slug' => $slug, ':ignore_id' => $ignoreId]);
        if (!$statement->fetch()) {
            return $slug;
        }
        $slug = $base . '-' . $suffix;
        $suffix++;
    }

    return $slug;
}

function newsroom_body_html_from_text(string $body): string
{
    $body = trim($body);
    if ($body === '') {
        return '<p></p>';
    }

    if (stripos($body, '<p') !== false || stripos($body, '<ul') !== false || stripos($body, '<h3') !== false) {
        return $body;
    }

    $blocks = preg_split('/\R{2,}/', $body) ?: [];
    $html = [];
    foreach ($blocks as $block) {
        $block = trim($block);
        if ($block === '') {
            continue;
        }
        $html[] = '<p>' . nl2br(htmlspecialchars($block), false) . '</p>';
    }

    return implode("\n", $html);
}

function newsroom_opinion_items(int $limit = 60, bool $includeDrafts = false): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statusSql = $includeDrafts ? 's.publish_status IN ("draft", "published")' : 's.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '';
    $rows = newsroom_db_read(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.headline,
            s.dek,
            s.summary,
            s.topic_tags_json,
            s.publish_status,
            s.published_at,
            s.display_date,
            s.body_html
         FROM stories s
         WHERE s.story_type IN ("editorial", "column", "letter")
           AND ' . $statusSql . '
         ORDER BY COALESCE(s.display_date, s.published_at, s.updated_at) DESC, s.id DESC
         LIMIT :limit',
        [':limit' => $limit]
    );
    return array_map('newsroom_recent_story_presenter', $rows);
}

function newsroom_opinion_item(int $id): ?array
{
    if (!newsroom_db_available() || $id <= 0) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            s.id,
            s.slug,
            s.story_type,
            s.public_label,
            s.byline_name,
            s.byline_title,
            s.headline,
            s.dek,
            s.summary,
            s.body_html,
            s.body_text,
            s.topic_tags_json,
            s.publish_status,
            s.published_at,
            s.display_date
         FROM stories s
         WHERE s.id = :id AND s.story_type IN ("editorial", "column", "letter")
         LIMIT 1'
    );
    $statement->execute([':id' => $id]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }
    return newsroom_recent_story_presenter($row);
}

function newsroom_create_opinion_item(): int
{
    if (!newsroom_db_available()) {
        return 0;
    }

    $headline = 'Untitled Editorial';
    $slug = newsroom_unique_story_slug($headline);
    $statement = newsroom_db()->prepare(
        'INSERT INTO stories (
            story_type, public_label, slug, headline, dek, summary, body_html, body_text,
            tone_profile, publish_status, byline_name, byline_title, display_date, sort_date
        ) VALUES (
            "editorial", "Opinion", :slug, :headline, "", "", "<p></p>", "",
            "opinion", "draft", "Wareham Times Editorial Board", "Opinion", NOW(), NOW()
        )'
    );
    $statement->execute([':slug' => $slug, ':headline' => $headline]);
    return (int) newsroom_db()->lastInsertId();
}

function newsroom_save_opinion_item(int $id, array $payload): void
{
    if (!newsroom_db_available() || $id <= 0) {
        return;
    }

    $storyType = trim((string) ($payload['story_type'] ?? 'editorial'));
    if (!in_array($storyType, ['editorial', 'column', 'letter'], true)) {
        $storyType = 'editorial';
    }
    $headline = trim((string) ($payload['headline'] ?? 'Untitled Editorial'));
    $dek = trim((string) ($payload['dek'] ?? ''));
    $summary = trim((string) ($payload['summary'] ?? $dek));
    $bodyText = trim((string) ($payload['body_text'] ?? ''));
    $bodyHtml = newsroom_body_html_from_text($bodyText);
    $publishStatus = trim((string) ($payload['publish_status'] ?? 'draft'));
    if (!in_array($publishStatus, ['draft', 'published'], true)) {
        $publishStatus = 'draft';
    }
    $bylineName = trim((string) ($payload['byline_name'] ?? 'Wareham Times Editorial Board'));
    $bylineTitle = trim((string) ($payload['byline_title'] ?? 'Opinion'));
    $displayDate = trim((string) ($payload['display_date'] ?? ''));
    $publishedAt = $publishStatus === 'published' ? ($displayDate !== '' ? $displayDate : date('Y-m-d H:i:s')) : null;
    $slug = newsroom_unique_story_slug($headline !== '' ? $headline : 'Untitled Editorial', $id);

    newsroom_publication_schema();
    newsroom_db()->beginTransaction();
    try {
    $lock = newsroom_db()->prepare('SELECT id FROM stories WHERE id = :id FOR UPDATE');
    $lock->execute([':id' => $id]);
    $publishStatus = 'draft'; // Publishing is exclusively a revision-bound queue decision.
    $statement = newsroom_db()->prepare(
        'UPDATE stories
         SET story_type = :story_type,
             public_label = :public_label,
             slug = :slug,
             headline = :headline,
             dek = :dek,
             summary = :summary,
             body_html = :body_html,
             body_text = :body_text,
             tone_profile = "opinion",
             publish_status = :publish_status,
             byline_name = :byline_name,
             byline_title = :byline_title,
             published_at = :published_at,
             display_date = :display_date,
             sort_date = :display_date
         WHERE id = :id'
    );
    $statement->execute([
        ':story_type' => $storyType,
        ':public_label' => newsroom_story_label(['story_type' => $storyType]),
        ':slug' => $slug,
        ':headline' => $headline !== '' ? $headline : 'Untitled Editorial',
        ':dek' => $dek !== '' ? $dek : null,
        ':summary' => $summary !== '' ? $summary : null,
        ':body_html' => $bodyHtml,
        ':body_text' => $bodyText !== '' ? $bodyText : null,
        ':publish_status' => $publishStatus,
        ':byline_name' => $bylineName !== '' ? $bylineName : 'Wareham Times Editorial Board',
        ':byline_title' => $bylineTitle !== '' ? $bylineTitle : 'Opinion',
        ':published_at' => $publishedAt,
        ':display_date' => $displayDate !== '' ? $displayDate : date('Y-m-d H:i:s'),
        ':id' => $id,
    ]);
    // A manual edit invalidates approval; never clear a hold or withdrawal.
    newsroom_db()->prepare('UPDATE publication_reviews SET state = CASE WHEN state = "withdrawn" THEN "withdrawn" ELSE "hold" END,
        approved_hash = NULL, reason = "Story edited; publisher review is required.", updated_at = CURRENT_TIMESTAMP WHERE story_id = :id')->execute([':id' => $id]);
    newsroom_db()->commit();
    } catch (Throwable $exception) {
        if (newsroom_db()->inTransaction()) { newsroom_db()->rollBack(); }
        throw $exception;
    }
}

function newsroom_ad_slots(): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    try {
        $statement = newsroom_db()->query(
            'SELECT * FROM ad_slots WHERE is_active = 1 ORDER BY placement ASC, label ASC'
        );
        return $statement ? $statement->fetchAll() : [];
    } catch (Throwable $exception) {
        return [];
    }
}

function newsroom_active_ads(string $slotSlug, int $limit = 1): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    try {
        $rows = newsroom_db_read(
            'SELECT ac.*, ads.slug AS slot_slug, ads.label AS slot_label
             FROM ad_campaigns ac
             INNER JOIN ad_slots ads ON ads.id = ac.slot_id
             WHERE ads.slug = :slot
               AND ads.is_active = 1
               AND ac.status = "active"
               AND (ac.starts_at IS NULL OR ac.starts_at <= NOW())
               AND (ac.ends_at IS NULL OR ac.ends_at >= NOW())
             ORDER BY ac.updated_at DESC, ac.id DESC
             LIMIT :limit',
            [':slot' => $slotSlug, ':limit' => $limit]
        );
        return $rows;
    } catch (Throwable $exception) {
        return [];
    }
}

function newsroom_ad_campaigns(int $limit = 80): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    try {
        $statement = newsroom_db()->prepare(
            'SELECT ac.*, ads.slug AS slot_slug, ads.label AS slot_label
             FROM ad_campaigns ac
             INNER JOIN ad_slots ads ON ads.id = ac.slot_id
             ORDER BY
                CASE ac.status WHEN "active" THEN 0 WHEN "draft" THEN 1 ELSE 2 END,
                ac.updated_at DESC
             LIMIT :limit'
        );
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    } catch (Throwable $exception) {
        return [];
    }
}

function newsroom_ad_campaign(int $id): ?array
{
    if (!newsroom_db_available() || $id <= 0) {
        return null;
    }

    $statement = newsroom_db()->prepare(
        'SELECT ac.*, ads.slug AS slot_slug, ads.label AS slot_label
         FROM ad_campaigns ac
         INNER JOIN ad_slots ads ON ads.id = ac.slot_id
         WHERE ac.id = :id
         LIMIT 1'
    );
    $statement->execute([':id' => $id]);
    $row = $statement->fetch();
    return $row ?: null;
}

function newsroom_create_ad_campaign(): int
{
    if (!newsroom_db_available()) {
        return 0;
    }

    $slot = newsroom_db()->query('SELECT id FROM ad_slots ORDER BY id ASC LIMIT 1')->fetch();
    if (!$slot) {
        return 0;
    }

    $statement = newsroom_db()->prepare(
        'INSERT INTO ad_campaigns (slot_id, advertiser_name, headline, body_text, status)
         VALUES (:slot_id, "Local Sponsor", "Your message here", "Local sponsor space is available.", "draft")'
    );
    $statement->execute([':slot_id' => (int) $slot['id']]);
    return (int) newsroom_db()->lastInsertId();
}

function newsroom_save_ad_campaign(int $id, array $payload): void
{
    if (!newsroom_db_available() || $id <= 0) {
        return;
    }

    $status = trim((string) ($payload['status'] ?? 'draft'));
    if (!in_array($status, ['draft', 'active', 'paused', 'ended'], true)) {
        $status = 'draft';
    }

    $statement = newsroom_db()->prepare(
        'UPDATE ad_campaigns
         SET slot_id = :slot_id,
             advertiser_name = :advertiser_name,
             headline = :headline,
             body_text = :body_text,
             destination_url = :destination_url,
             label = :label,
             starts_at = :starts_at,
             ends_at = :ends_at,
             status = :status,
             notes = :notes
         WHERE id = :id'
    );
    $statement->execute([
        ':slot_id' => (int) ($payload['slot_id'] ?? 0),
        ':advertiser_name' => trim((string) ($payload['advertiser_name'] ?? '')) ?: 'Local Sponsor',
        ':headline' => trim((string) ($payload['headline'] ?? '')) ?: 'Sponsor message',
        ':body_text' => trim((string) ($payload['body_text'] ?? '')) ?: null,
        ':destination_url' => trim((string) ($payload['destination_url'] ?? '')) ?: null,
        ':label' => trim((string) ($payload['label'] ?? 'Advertisement')) ?: 'Advertisement',
        ':starts_at' => trim((string) ($payload['starts_at'] ?? '')) ?: null,
        ':ends_at' => trim((string) ($payload['ends_at'] ?? '')) ?: null,
        ':status' => $status,
        ':notes' => trim((string) ($payload['notes'] ?? '')) ?: null,
        ':id' => $id,
    ]);
}

function newsroom_governing_bodies_index(int $limit = 120): array
{
    if (!newsroom_db_available()) {
        return [];
    }

    $statement = newsroom_db()->prepare(
        'SELECT
            gb.*,
            (SELECT COUNT(*) FROM stories s WHERE s.governing_body_id = gb.id AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . ') AS story_count,
            (SELECT COUNT(*) FROM calendar_events ce WHERE ce.governing_body_id = gb.id AND ce.starts_at >= ' . newsroom_local_now_sql() . ' AND ce.status = "scheduled" AND ' . newsroom_publication_meeting_visibility_sql('ce.meeting_id') . ') AS upcoming_count
         FROM governing_bodies gb
         WHERE gb.is_active = 1
         ORDER BY story_count DESC, gb.normalized_name ASC
         LIMIT :limit'
    );
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['normalized_name'] = newsroom_public_body_name((string) ($row['normalized_name'] ?? ''));
        $row['meeting_schedule_text'] = newsroom_public_text((string) ($row['meeting_schedule_text'] ?? ''));
        $row['meeting_location_text'] = newsroom_public_location((string) ($row['meeting_location_text'] ?? ''));
        $row['description'] = newsroom_public_summary((string) ($row['description'] ?? ''));
    }
    unset($row);

    return $rows;
}

function newsroom_governing_body_bundle(string $slug): ?array
{
    if (!newsroom_db_available()) {
        return null;
    }

    $bodyStatement = newsroom_db()->prepare(
        'SELECT * FROM governing_bodies WHERE slug = :slug LIMIT 1'
    );
    $bodyStatement->execute([':slug' => $slug]);
    $body = $bodyStatement->fetch();
    if (!$body) {
        return null;
    }
    $body['normalized_name'] = newsroom_public_body_name((string) ($body['normalized_name'] ?? ''));
    $body['meeting_schedule_text'] = newsroom_public_text((string) ($body['meeting_schedule_text'] ?? ''));
    $body['meeting_location_text'] = newsroom_public_location((string) ($body['meeting_location_text'] ?? ''));
    $body['description'] = newsroom_public_summary((string) ($body['description'] ?? ''));

    $storiesStatement = newsroom_db()->prepare(
        'SELECT
            s.id, s.slug, s.story_type, s.public_label, s.byline_name, s.byline_title,
            s.headline, s.dek, s.summary, s.topic_tags_json, s.published_at, s.display_date,
            m.meeting_date, TIME_FORMAT(m.meeting_time, "%H:%i:%s") AS meeting_time,
            m.location_name, gb.normalized_name AS body_name
         FROM stories s
         LEFT JOIN meetings m ON m.id = s.meeting_id
         LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
         WHERE s.governing_body_id = :id AND s.publish_status = "published" AND ' . newsroom_publication_visibility_sql('s') . '
         ORDER BY COALESCE(s.sort_date, s.display_date, s.published_at) DESC, s.id DESC
         LIMIT 12'
    );
    $storiesStatement->execute([':id' => (int) $body['id']]);

    $eventsStatement = newsroom_db()->prepare(
        'SELECT id, title, starts_at, location_name, body_name, source_url, description,
            (SELECT COALESCE(d.document_url, ma.source_url)
             FROM meeting_artifacts ma LEFT JOIN documents d ON d.id = ma.document_id
             WHERE ma.meeting_id = ce.meeting_id AND ma.artifact_type = "agenda"
             ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC LIMIT 1) AS agenda_url
         FROM calendar_events ce
         WHERE ce.governing_body_id = :id AND ce.starts_at >= ' . newsroom_local_now_sql() . ' AND ce.status = "scheduled"
           AND ' . newsroom_publication_meeting_visibility_sql('ce.meeting_id') . '
         ORDER BY starts_at ASC
         LIMIT 8'
    );
    $eventsStatement->execute([':id' => (int) $body['id']]);

    return [
        'body' => $body,
        'stories' => array_map('newsroom_recent_story_presenter', $storiesStatement->fetchAll()),
        'events' => array_map('newsroom_event_presenter', $eventsStatement->fetchAll()),
    ];
}

function newsroom_promote_source_lead_to_brief(int $sourceItemId): ?int
{
    if (!newsroom_db_available() || $sourceItemId <= 0) {
        return null;
    }

    $item = newsroom_source_lead_item($sourceItemId);
    if (!$item) {
        return null;
    }
    if (!empty($item['promoted_story_id'])) {
        return (int) $item['promoted_story_id'];
    }

    $headline = trim((string) ($item['draft_headline'] ?? ''));
    if ($headline === '') {
        $headline = trim((string) ($item['title'] ?? 'Source brief'));
    }
    $dek = trim((string) ($item['draft_dek'] ?? $item['reported_angle'] ?? ''));
    $body = trim((string) ($item['draft_body'] ?? ''));
    if ($body === '') {
        $body = "Reporting brief\n\nSource: " . (string) ($item['canonical_url'] ?? '') . "\n\nQuestions to answer:\n" . trim((string) ($item['questions_to_answer'] ?? ''));
    }

    $slug = newsroom_unique_story_slug($headline);
    newsroom_db()->beginTransaction();
    try {
        $insert = newsroom_db()->prepare(
            'INSERT INTO stories (
                story_type, public_label, slug, headline, dek, summary, body_html, body_text,
                tone_profile, publish_status, published_at, display_date, sort_date,
                byline_name, byline_title, source_basis_json
            ) VALUES (
                "brief", "Brief", :slug, :headline, :dek, :summary, :body_html, :body_text,
                "straight_civic", "draft", NULL, NOW(), NOW(),
                "Wareham Times News Desk", "Reporting brief", :source_basis_json
            )'
        );
        $insert->execute([
            ':slug' => $slug,
            ':headline' => $headline,
            ':dek' => $dek !== '' ? $dek : null,
            ':summary' => $dek !== '' ? $dek : trim((string) ($item['reported_angle'] ?? '')),
            ':body_html' => newsroom_body_html_from_text($body),
            ':body_text' => $body,
            ':source_basis_json' => json_encode([
                'source_lead_id' => (int) ($item['id'] ?? 0),
                'source_item_id' => $sourceItemId,
                'source_url' => (string) ($item['canonical_url'] ?? ''),
            ]),
        ]);
        $storyId = (int) newsroom_db()->lastInsertId();
        newsroom_db()->prepare(
            'UPDATE source_leads SET promoted_story_id = :story_id, workflow_status = "draft" WHERE source_item_id = :source_item_id'
        )->execute([':story_id' => $storyId, ':source_item_id' => $sourceItemId]);

        if (!empty($item['canonical_url'])) {
            $citation = newsroom_db()->prepare(
                'INSERT INTO story_citations (story_id, citation_number, label, source_url, note_text)
                 VALUES (:story_id, 1, :label, :source_url, "Source lead")'
            );
            $citation->execute([
                ':story_id' => $storyId,
                ':label' => (string) ($item['source_name'] ?? 'Source'),
                ':source_url' => (string) $item['canonical_url'],
            ]);
        }

        newsroom_db()->commit();
        return $storyId;
    } catch (Throwable $exception) {
        if (newsroom_db()->inTransaction()) {
            newsroom_db()->rollBack();
        }
        throw $exception;
    }
}
