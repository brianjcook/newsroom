<?php
declare(strict_types=1);

// Pure rendering fixtures: no database, production data, network, or writes.
putenv('NEWSROOM_DB_HOST=127.0.0.1');
putenv('NEWSROOM_DB_PORT=1');
require_once __DIR__ . '/../web/lib/content.php';
function confirm_correction(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
$old = '44 Thirteenth Street, Wareham, MA, Room 24';
$new = 'Memorial Town Hall, Room 24, 54 Marion Road, Wareham, MA';
$row = [
    'id' => 0, 'title' => 'Historical Commission Meeting', 'body_name' => 'Historical Commission',
    'agenda_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/923?fileID=2082',
    'location_name' => $old, 'story_type' => 'meeting_preview', 'meeting_date' => '2026-12-02',
    'starts_at' => '2026-12-02 18:30:00',
];
$correction = newsroom_correction_find(newsroom_correction_target('meeting_location', $row));
confirm_correction(newsroom_story_meta_presenter($row)['location_name'] === $new, 'Story metadata not corrected');
confirm_correction(newsroom_event_presenter($row)['location_name'] === $new, 'Upcoming meeting venue not corrected');
$html = '<p>Historical Commission meets at ' . $old . ', according to the posted agenda.</p>'
    . '<ul><li>44 Thirteenth Street, Wareham, MA 02571</li></ul>';
$body = newsroom_correction_story_match($html, $correction);
confirm_correction(strpos($body, $new) !== false, 'Generated venue prose not corrected');
confirm_correction(strpos($body, '<li>44 Thirteenth Street, Wareham, MA 02571</li>') !== false, 'Hearing property was rewritten');
confirm_correction(newsroom_correction_story_match($html . $html, $correction) === $html . $html, 'Ambiguous venue prose changed');
foreach ([
    ['agenda_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/923?fileID=2083'],
    ['agenda_url' => 'https://www.wareham.gov.example.org/AgendaCenter/ViewFile/Item/923?fileID=2082'],
    ['meeting_date' => '2026-12-03', 'starts_at' => '2026-12-03 18:30:00'], ['body_name' => 'Another Historical Commission'],
    ['location_name' => 'New official venue'],
] as $override) {
    $amended = array_replace($row, $override);
    confirm_correction(newsroom_event_presenter($amended)['location_name'] === $amended['location_name'], 'Correction applied to different source, record or old value');
}
$oldZoom = 'https://us02web.zoom.us/j/83258925070pwd=dzh3SmlzTzBLaG1teEJmakpZb2lsZz09';
$zoom = str_replace('pwd=', '?pwd=', $oldZoom);
$eventRow = [
    'id' => 250605, 'title' => 'December 1 Select Board', 'body_name' => 'Select Board',
    'starts_at' => '2026-12-01 19:00:00', 'source_type' => 'official_meeting',
    'source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2065&calType=0&day=30&month=12&year=2026',
    'description' => 'To Join Remotely: ' . $oldZoom . ' Webinar ID: 832 5892 5070',
];
$event = newsroom_community_event_presenter($eventRow);
confirm_correction($event['remote_join_url'] === $zoom, 'Clickable corrected Zoom URL missing');
confirm_correction(strpos($event['description'], $zoom) !== false && strpos($event['description'], $oldZoom) === false, 'Community calendar summary still broken');
confirm_correction(!empty($event['correction']['evidence_url']), 'Source-backed public correction note missing');
foreach ([['id' => 250606], ['source_type' => 'community_event'], ['starts_at' => '2026-12-02 19:00:00'],
    ['source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2066'],
    ['description' => 'A different Zoom link is now listed: https://us02web.zoom.us/j/11111111111.']] as $override) {
    $amended = newsroom_community_event_presenter(array_replace($eventRow, $override));
    confirm_correction($amended['remote_join_url'] === null && $amended['correction'] === null, 'Correction applied outside its scope');
}
confirm_correction(newsroom_correction_replace_link('x' . $oldZoom, $oldZoom, $zoom) === 'x' . $oldZoom, 'Partial URL replaced');
confirm_correction(newsroom_correction_replace_link($oldZoom . 'suffix', $oldZoom, $zoom) === $oldZoom . 'suffix', 'Longer URL replaced');
confirm_correction(!newsroom_correction_zoom_valid('https://zoom.us.example.org/j/83258925070'), 'Untrusted link accepted');
echo "Meeting correction fixtures passed: scoped venue, preserved agenda item, correct Zoom href, changed-source abstention.\n";
