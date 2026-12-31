<?php

declare(strict_types=1);

require_once __DIR__ . '/publication.php';

/** A correction is scoped to a specific official source, record identity and old value. */
function newsroom_correction_source(string $url, string $kind): string
{
    $parts = parse_url(trim($url));
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https'
        || !in_array(strtolower($parts['host'] ?? ''), ['wareham.gov', 'www.wareham.gov'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return '';
    }
    parse_str($parts['query'] ?? '', $query);
    $path = $parts['path'] ?? '';
    if (in_array($kind, ['meeting_location', 'meeting_zoom'], true) && preg_match('~^/AgendaCenter/ViewFile/Item/([0-9]+)$~iD', $path, $matches)
        && isset($query['fileID']) && is_string($query['fileID']) && ctype_digit($query['fileID'])) {
        return 'agenda:' . $matches[1] . ':' . $query['fileID'];
    }
    if ($kind === 'event_zoom' && strcasecmp($path, '/Calendar.aspx') === 0
        && isset($query['EID']) && is_string($query['EID']) && ctype_digit($query['EID'])) {
        return 'calendar:' . $query['EID'];
    }
    return '';
}

function newsroom_correction_target(string $kind, array $row): ?array
{
    if (in_array($kind, ['meeting_location', 'meeting_zoom'], true)) {
        $body = strtolower(newsroom_public_body_name((string) ($row['body_name'] ?? '')));
        $day = substr((string) ($row['meeting_date'] ?? $row['starts_at'] ?? ''), 0, 10);
        $sourceUrl = (string) ($row['agenda_url'] ?? '');
        $key = $body . ':' . $day;
        if ($body === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            return null;
        }
    } elseif ($kind === 'event_zoom' && ($row['source_type'] ?? '') === 'official_meeting') {
        $id = (int) ($row['id'] ?? 0);
        $day = substr((string) ($row['starts_at'] ?? ''), 0, 10);
        $sourceUrl = (string) ($row['source_url'] ?? '');
        $key = $id . ':' . $day;
        if ($id <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            return null;
        }
    } else {
        return null;
    }
    $source = newsroom_correction_source($sourceUrl, $kind);
    return $source === '' ? null : ['kind' => $kind, 'target' => $key, 'source_key' => $source, 'source_url' => $sourceUrl];
}

/** Immediate, source-verified corrections shipped in Git; newsroom edits can supersede them. */
function newsroom_correction_seed(array $target): ?array
{
    $key = $target['kind'] . '|' . $target['target'] . '|' . $target['source_key'];
    $seeds = [
        'meeting_zoom|conservation commission:2027-01-06|agenda:954:2148' => [
            'old_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT',
            'new_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT09',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/954?fileID=2148',
            'note' => 'The Zoom link now includes the full passcode from the posted agenda.',
            'created_at' => '2026-12-31',
        ],
        'meeting_location|comprehensive zoning bylaw review and revision steering committee:2026-12-14|agenda:937:2130' => [
            'old_value' => 'Wareham Memorial Town Hall, Room 24, and via Zoom',
            'new_value' => 'Memorial Town Hall, Room 24, 54 Marion Road, Wareham, MA',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/937?fileID=2130',
            'note' => 'The map now uses the Town Hall street address. The town also lists Zoom webinar ID 991 5146 7489.',
            'created_at' => '2026-12-14',
        ],
        'meeting_location|historical commission:2026-12-02|agenda:923:2082' => [
            'old_value' => '44 Thirteenth Street, Wareham, MA, Room 24',
            'new_value' => 'Memorial Town Hall, Room 24, 54 Marion Road, Wareham, MA',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/923?fileID=2082',
            'note' => 'An earlier version incorrectly gave the property discussed at the hearing as the meeting location. The meeting is at Memorial Town Hall.',
            'created_at' => '2026-11-30',
        ],
        'event_zoom|250605:2026-12-01|calendar:2065' => [
            'old_value' => 'https://us02web.zoom.us/j/83258925070pwd=dzh3SmlzTzBLaG1teEJmakpZb2lsZz09',
            'new_value' => 'https://us02web.zoom.us/j/83258925070?pwd=dzh3SmlzTzBLaG1teEJmakpZb2lsZz09',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/924?fileID=2083',
            'note' => 'The remote-attendance link has been corrected to match the official agenda.',
            'created_at' => '2026-11-30',
        ],
        'event_zoom|257006:2026-12-02|calendar:2068' => [
            'old_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT 09',
            'new_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT09',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/926?fileID=2085',
            'note' => 'The remote-attendance link has been corrected to match the official agenda.',
            'created_at' => '2026-12-02',
        ],
        'meeting_zoom|conservation commission:2026-12-02|agenda:926:2085' => [
            'old_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT',
            'new_value' => 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT09',
            'evidence_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/926?fileID=2085',
            'note' => 'The remote-attendance link has been corrected to match the official agenda.',
            'created_at' => '2026-12-02',
        ],
    ];
    return $seeds[$key] ?? null;
}

function newsroom_correction_schema(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS editorial_meeting_corrections (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(32) NOT NULL,
        target VARCHAR(191) NOT NULL,
        source_key VARCHAR(64) NOT NULL,
        old_value VARCHAR(512) NOT NULL,
        new_value VARCHAR(512) NOT NULL,
        evidence_url VARCHAR(1024) NOT NULL,
        note VARCHAR(512) NOT NULL,
        actor VARCHAR(128) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_correction_target (kind, target, source_key, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** Public reads cannot create tables. A missing table is normal until first desk use. */
function newsroom_correction_find(?array $target): ?array
{
    if ($target === null) {
        return null;
    }
    static $index = null;
    if ($index === null) {
        $index = [];
        if (newsroom_db_available()) {
            try {
                $rows = newsroom_db_read('SELECT c.kind, c.target, c.source_key, c.old_value, c.new_value,
                        c.evidence_url, c.note, c.created_at
                    FROM editorial_meeting_corrections c
                    INNER JOIN (SELECT MAX(id) AS id FROM editorial_meeting_corrections
                        GROUP BY kind, target, source_key) latest ON latest.id = c.id', []);
                foreach ($rows as $row) {
                    $index[implode('|', [$row['kind'], $row['target'], $row['source_key']])] = $row;
                }
            } catch (PDOException $exception) {
                if (($exception->errorInfo[0] ?? $exception->getCode()) !== '42S02') {
                    error_log('Newsroom meeting corrections unavailable.');
                }
            }
        }
    }
    $key = implode('|', [$target['kind'], $target['target'], $target['source_key']]);
    return $index[$key] ?? newsroom_correction_seed($target);
}

function newsroom_correction_replace_link(string $text, string $old, string $new): string
{
    if ($old === '') { return $text; }
    return (string) preg_replace_callback('~(?<!\S)' . preg_quote($old, '~') . '(?![a-z0-9_/?=&%#-])~i',
        static function () use ($new): string { return $new; }, $text);
}

function newsroom_correction_zoom_valid(string $url): bool
{
    return (bool) preg_match('~^https://(?:[a-z0-9-]+\.)?zoom\.us/j/[0-9]{9,12}(?:\?pwd=[a-zA-Z0-9._%\~-]+)?$~D', $url);
}

function newsroom_correction_story_match(string $html, array $correction): string
{
    // Only generated venue prose is eligible, never the agenda item or assessor reference.
    $old = htmlspecialchars($correction['old_value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $new = htmlspecialchars($correction['new_value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $needle = ' at ' . $old . ', according to the posted agenda.';
    if (substr_count($html, $needle) !== 1) {
        return $html;
    }
    return str_replace($needle, ' at ' . $new . ', according to the posted agenda.', $html);
}

/** Leave publisher-reviewed copies and changed agenda sources untouched. */
function newsroom_correction_preview_zoom(array $row, array $remote, string $html): array
{
    $target = ($row['story_type'] ?? '') === 'meeting_preview' && empty($row['has_publisher_review'])
        ? newsroom_correction_target('meeting_zoom', $row)
        : null;
    $correction = newsroom_correction_find($target);
    $note = null;
    if ($correction && newsroom_correction_zoom_valid($correction['new_value'])) {
        if (($remote['join_url'] ?? null) === $correction['old_value']) {
            $remote['join_url'] = $correction['new_value'];
            $note = newsroom_correction_note($correction);
        }
        $old = htmlspecialchars($correction['old_value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $new = htmlspecialchars($correction['new_value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $needle = 'Join via Zoom: <a href="' . $old . '">' . $old . '</a>';
        if (substr_count($html, $needle) === 1) {
            $html = str_replace($needle, 'Join via Zoom: <a href="' . $new . '">' . $new . '</a>', $html);
            $note = newsroom_correction_note($correction);
        }
    }
    return [$remote, $html, $note];
}

function newsroom_correction_note(array $correction): array
{
    return ['note' => $correction['note'], 'evidence_url' => $correction['evidence_url'], 'date' => substr($correction['created_at'], 0, 10)];
}

/** Fetch a fresh source-bound snapshot; callers must authenticate before accessing it. */
function newsroom_correction_snapshot(PDO $db, string $kind, string $selector, bool $lock = false): ?array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    if ($kind === 'meeting_location' && preg_match('/^[a-z0-9-]{1,200}$/D', $selector)) {
        $statement = $db->prepare('SELECT s.headline AS title, s.body_html, m.meeting_date, m.location_name,
            COALESCE(gb.normalized_name, m.governing_body) AS body_name,
            (SELECT COALESCE(d.document_url, ma.source_url)
             FROM meeting_artifacts ma LEFT JOIN documents d ON d.id = ma.document_id
             WHERE ma.meeting_id = s.meeting_id AND ma.artifact_type = "agenda"
             ORDER BY ma.is_primary DESC, ma.posted_at DESC, ma.id DESC LIMIT 1) AS agenda_url
            FROM stories s
            JOIN meetings m ON m.id = s.meeting_id
            LEFT JOIN governing_bodies gb ON gb.id = s.governing_body_id
            WHERE s.slug = ? AND s.publish_status = "published" AND s.story_type = "meeting_preview"
            AND NOT EXISTS (SELECT 1 FROM publication_reviews pr WHERE pr.story_id = s.id)
            LIMIT 1' . $suffix);
    } elseif ($kind === 'event_zoom' && ctype_digit($selector) && (int) $selector > 0) {
        $statement = $db->prepare('SELECT id, title, starts_at, source_url, source_type, description
            FROM community_events WHERE id = ? AND is_hidden = 0 AND source_type = "official_meeting"
            LIMIT 1' . $suffix);
    } else {
        return null;
    }
    $statement->execute([$selector]);
    $row = $statement->fetch();
    $target = $row ? newsroom_correction_target($kind, $row) : null;
    if (!$row || !$target) {
        return null;
    }
    $value = $kind === 'meeting_location'
        ? (string) newsroom_display_location($row['location_name'] ?? null)
        : newsroom_public_summary((string) ($row['description'] ?? ''));
    $history = $db->prepare('SELECT id, old_value, new_value, evidence_url, note, actor, created_at
       FROM editorial_meeting_corrections
       WHERE kind = ? AND target = ? AND source_key = ? ORDER BY id DESC LIMIT 12');
    $history->execute([$kind, $target['target'], $target['source_key']]);
    $entries = $history->fetchAll();
    $active = $entries[0] ?? newsroom_correction_seed($target);
    $version = hash('sha256', serialize([$row, $target, $entries[0]['id'] ?? 0]));
    return ['title' => $row['title'], 'value' => $value, 'target' => $target,
        'version' => $version, 'entries' => $entries, 'active' => $active];
}

function newsroom_correction_record(PDO $db, string $kind, string $selector, string $version,
    string $old, string $new, string $evidence, string $note, string $actor): void
{
    foreach ([$old, $new, $note] as $text) {
        if ($text === '' || strlen($text) > 512 || preg_match('/[<>\x00-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Enter the old value, replacement and correction note as plain text (512 bytes maximum each).');
        }
    }
    if ($old === $new || strlen($evidence) > 1024 || newsroom_correction_source($evidence, 'meeting_location') === '') {
        throw new InvalidArgumentException('Provide a changed value and the primary Town of Wareham agenda PDF URL.');
    }
    if ($kind === 'event_zoom' && !newsroom_correction_zoom_valid($new)) {
        throw new InvalidArgumentException('Enter a valid HTTPS Zoom meeting link.');
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $db->beginTransaction();
    try {
        $snapshot = newsroom_correction_snapshot($db, $kind, $selector, true);
        if (!$snapshot || !hash_equals($snapshot['version'], $version)) {
            throw new RuntimeException('This item changed or is no longer eligible. Reload it before saving.');
        }
        $target = $snapshot['target'];
        if ($kind === 'meeting_location') {
            if ($snapshot['value'] !== $old || newsroom_display_location($new) !== $new
                || newsroom_correction_source($evidence, 'meeting_location') !== $target['source_key']) {
                throw new InvalidArgumentException('Match the current location exactly, use a plain-text replacement, and cite the linked agenda.');
            }
        } elseif ($kind === 'event_zoom') {
            if (!preg_match('~^https://(?:[a-z0-9-]+\.)?zoom\.us/\S+$~iD', $old)
                || newsroom_correction_replace_link($snapshot['value'], $old, $new) === $snapshot['value']) {
                throw new InvalidArgumentException('Match the Zoom link exactly as it appears in the current listing.');
            }
        }
        $insert = $db->prepare('INSERT INTO editorial_meeting_corrections
            (kind, target, source_key, old_value, new_value, evidence_url, note, actor)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([$kind, $target['target'], $target['source_key'], $old, $new, $evidence, $note, $actor]);
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}
