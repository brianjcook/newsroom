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

$wrappedPrefix = 'https://us02web.zoom.us/j/85387402955?pwd=NzFNc0NsUzVvQ2JZa1N5cHVxUmZKUT';
$fullConservationUrl = $wrappedPrefix . '09';
$conservationEvent = [
    'id' => 257006, 'title' => 'Conservation Commission Public Hearing',
    'body_name' => 'Conservation Commission', 'starts_at' => '2026-12-02 18:00:00',
    'source_type' => 'official_meeting', 'source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2068',
    'description' => 'To join remotely: ' . $wrappedPrefix . ' 09 Meeting ID: 853 8740 2955',
];
$presented = newsroom_community_event_presenter($conservationEvent);
confirm_correction($presented['remote_join_url'] === $fullConservationUrl, 'Wrapped event link was not restored');
confirm_correction(str_contains($presented['description'], $fullConservationUrl . ' Meeting ID'), 'Event description still contains a split token');
confirm_correction(!empty($presented['correction']['evidence_url']), 'Event correction note missing');
confirm_correction(!str_contains(newsroom_community_event_editorial_note($presented), 'outdoor'), 'Public hearing called an outdoor program');
$preview = [
    'story_type' => 'meeting_preview', 'meeting_date' => '2026-12-02',
    'body_name' => 'Conservation Commission', 'agenda_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/926?fileID=2085',
];
$remote = ['join_url' => $wrappedPrefix, 'passcode' => '042547'];
$html = '<p>Join via Zoom: <a href="' . $wrappedPrefix . '">' . $wrappedPrefix . '</a><br>Meeting ID</p>';
[$correctRemote, $correctHtml, $correctNote] = newsroom_correction_preview_zoom($preview, $remote, $html);
confirm_correction($correctRemote['join_url'] === $fullConservationUrl && $correctRemote['passcode'] === '042547', 'Preview metadata wrong');
confirm_correction(str_contains($correctHtml, 'href="' . $fullConservationUrl . '"') && !empty($correctNote['evidence_url']), 'Preview body or note wrong');
foreach ([['has_publisher_review' => true], ['story_type' => 'minutes_recap'], ['meeting_date' => '2026-12-03'], ['agenda_url' => 'https://www.wareham.gov/AgendaCenter/ViewFile/Item/926?fileID=2086']] as $override) {
    confirm_correction(newsroom_correction_preview_zoom(array_replace($preview, $override), $remote, $html) === [$remote, $html, null],
        'Preview correction applied outside its source, date, or publication eligibility');
}

$school = [
    'id' => 257009, 'title' => 'Middle School Council Meeting Agenda 12-08-26',
    'body_name' => 'Middle School Council', 'starts_at' => '2026-12-03 17:00:00',
    'source_type' => 'official_meeting', 'source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2066',
    'address_text' => 'Google Meet Meeting See Agenda for Details Wareham, MA 02571',
];
$event = newsroom_community_event_presenter($school);
confirm_correction($event['title'] === 'Wareham Middle School Council Meeting, December 3'
    && $event['starts_at'] === $school['starts_at']
    && $event['location_name'] === 'Virtual via Google Meet' && $event['location_map_url'] === null,
    'Wrong school council title, time, or virtual venue');
confirm_correction($event['remote_join_url'] === 'https://meet.google.com/jgt-nadg-xue'
    && $event['remote_join_label'] === 'Join on Google Meet'
    && $event['correction']['evidence_url'] === 'https://www.wareham.gov/DocumentCenter/View/9404',
    'School council join link or evidence missing');
foreach ([['id' => 257010], ['source_type' => 'community_event'], ['starts_at' => '2026-12-03 18:00:00'],
    ['title' => 'Updated notice'], ['source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2067'],
    ['address_text' => 'New official location'], ['description' => 'Use https://meet.google.com/new-meet-url']] as $override) {
    $event = newsroom_community_event_presenter(array_replace($school, $override));
    confirm_correction($event['correction'] === null && $event['remote_join_url'] === null,
        'School council correction applied to updated or different source data');
}

$upperCape = [
    'id' => 258187, 'title' => 'Upper Cape Cod Regional Technical School Meeting Agenda 12-10-2026',
    'starts_at' => '2026-12-10 18:15:00', 'source_type' => 'official_meeting',
    'source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2072&month=12&year=2026&day=3&calType=0',
    'address_text' => '220 Sandwich Road Canalside Dining room Wareham, MA 02571',
    'description' => 'The meeting is at 220 Sandwich Road Canalside Dining room Wareham, MA 02571.',
];
$bournesite = 'Canalside Dining Room, 220 Sandwich Road, Bourne, MA 02532';
$event = newsroom_community_event_presenter($upperCape);
confirm_correction($event['location_name'] === $bournesite
    && $event['location_map_url'] === newsroom_google_maps_url($bournesite)
    && $event['starts_at'] === $upperCape['starts_at']
    && $event['title'] === $upperCape['title'],
    'Upper Cape correction must fix the location and map without changing title or time');
confirm_correction(strpos($event['description'], $bournesite) !== false
    && strpos($event['description'], 'Wareham, MA 02571') === false
    && $event['correction']['evidence_url'] === 'https://www.bourne-ma.gov/AgendaCenter/ViewFile/Agenda/_12102026-1544?packet=true',
    'Upper Cape correction must fix the description and link the official agenda');
foreach ([['id' => 258291], ['source_type' => 'community_event'], ['starts_at' => '2026-12-10 19:00:00'],
    ['source_url' => 'https://www.wareham.gov/Calendar.aspx?EID=2073'],
    ['address_text' => $bournesite]] as $override) {
    confirm_correction(newsroom_upper_cape_venue_correction(array_replace($upperCape, $override)) === null,
        'Upper Cape correction applied to updated or different source data');
}

echo "Meeting correction fixtures passed: scoped venue, Zoom and Meet access, changed-source abstention.\n";