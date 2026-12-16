<?php

declare(strict_types=1);

$bootstrapPath = file_exists(__DIR__ . '/../bootstrap.php')
    ? __DIR__ . '/../bootstrap.php'
    : __DIR__ . '/bootstrap.php';
$contentPath = file_exists(__DIR__ . '/../lib/content.php')
    ? __DIR__ . '/../lib/content.php'
    : __DIR__ . '/lib/content.php';

require_once $bootstrapPath;
require_once $contentPath;

$config = newsroom_config();
$requestPath = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
$eventId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($eventId <= 0 && strpos($requestPath, 'events/') === 0) {
    $parts = explode('/', $requestPath);
    if (isset($parts[1]) && ctype_digit($parts[1])) {
        $eventId = (int) $parts[1];
    }
}

$event = $eventId > 0 ? newsroom_community_event_by_id($eventId) : null;
if ($event && (int) $event['id'] !== $eventId) {
    header('Location: ' . $event['local_url'], true, 302);
    exit;
}
$metaBits = $event ? newsroom_community_event_story_meta($event) : [];
$summary = $event ? newsroom_community_event_summary($event) : '';
$focus = $event ? newsroom_community_event_focus($event) : '';
$briefIntro = $event ? newsroom_community_event_brief_intro($event) : '';
$editorialNote = $event ? newsroom_community_event_editorial_note($event) : '';
$relatedBundle = $event ? newsroom_event_related_bundle($event) : ['topic' => null, 'stories' => [], 'events' => []];

http_response_code($event ? 200 : 404);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($event['title'] ?? 'Event not found') ?> | <?= htmlspecialchars($config['site_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Datatype:wght@400;500;700&family=Fira+Code:wght@400;500;700&family=Manufacturing+Consent&family=Merriweather:wght@300;400;700&family=Roboto+Condensed:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/styles.css">
</head>
<body>
<div class="page">
    <header class="masthead">
        <div class="masthead__rail">
            <div class="masthead__meta">Wareham, Massachusetts</div>
            <div class="masthead__meta"><?= date('l, F j, Y') ?></div>
        </div>
        <div class="masthead__core">
            <h1 class="masthead__title"><a href="/" class="masthead__home-link">The Wareham Times</a></h1>
            <div class="masthead__tagline">Community happenings, civic coverage, and the public record.</div>
        </div>
    </header>

    <nav class="nav">
        <a href="/">Home</a>
        <a href="/calendar">Calendar</a>
        <a href="/topics">Topics</a>
        <a href="/opinion">Opinion</a>
        <a href="/bodies">Bodies</a>
        <a href="/archive">Archive</a>
    </nav>

    <div class="story-layout">
        <article class="story-body">
            <?php if ($event): ?>
                <div class="eyebrow">Community Event</div>
                <div class="story-filed-meta"><?= htmlspecialchars(date('F j, Y g:i A', strtotime((string) $event['starts_at']))) ?></div>
                <h2 class="story-headline"><?= htmlspecialchars($event['title']) ?></h2>
                <div class="story-byline">By <?= htmlspecialchars((string) ($event['byline']['name'] ?? 'Wareham Times News Desk')) ?><?php if (!empty($event['byline']['title'])): ?> <span><?= htmlspecialchars((string) $event['byline']['title']) ?></span><?php endif; ?></div>
                <div class="story-meta-row story-meta-row--story">
                    <span class="signal-pill"><?= htmlspecialchars((string) ($event['label'] ?? 'Community Event')) ?></span>
                    <span class="signal-pill" style="<?= htmlspecialchars(sprintf('--pill-bg:%s; --pill-fg:%s; --pill-border:%s;', $event['body_signal']['bg'], $event['body_signal']['fg'], $event['body_signal']['border'])) ?>"><?= htmlspecialchars($event['source_type'] === 'community_event' ? 'Community Event' : ucwords(str_replace('_', ' ', $event['source_type']))) ?></span>
                </div>
                <div class="story-dek"><?= htmlspecialchars($summary) ?></div>
                <?php if (!empty($event['topics'])): ?>
                    <div class="topic-chip-row topic-chip-row--story">
                        <?php foreach ($event['topics'] as $topic): ?>
                            <a class="topic-chip" href="<?= htmlspecialchars(newsroom_topic_url((string) $topic['slug'])) ?>"><?= htmlspecialchars((string) $topic['label']) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="story-information">
                    <div class="story-information__row">
                        <span class="story-information__label"><?= !empty($event['cancelled']) ? 'Originally scheduled' : 'Date &amp; Time' ?></span>
                        <span class="story-information__value"><?= htmlspecialchars(date('F j, Y g:i A', strtotime((string) $event['starts_at']))) ?></span>
                    </div>
                    <?php if (!empty($event['location_name'])): ?>
                        <div class="story-information__row">
                            <span class="story-information__label">Location</span>
                            <span class="story-information__value">
                                <?php if (!empty($event['location_map_url'])): ?>
                                    <a href="<?= htmlspecialchars((string) $event['location_map_url']) ?>"><?= htmlspecialchars((string) $event['location_name']) ?></a>
                                <?php else: ?>
                                    <?= htmlspecialchars((string) $event['location_name']) ?>
                                <?php endif; ?>
                            </span>
                        </div>
                    <?php endif; ?>
                    <?php if ($metaBits): ?>
                        <div class="story-information__row">
                            <span class="story-information__label">Listing</span>
                            <span class="story-information__stack">
                                <span><?= htmlspecialchars((string) ($event['event_tier']['label'] ?? 'Calendar Listing')) ?></span>
                                <?php foreach ($metaBits as $bit): ?>
                                    <span><?= htmlspecialchars((string) $bit) ?></span>
                                <?php endforeach; ?>
                            </span>
                        </div>
                    <?php endif; ?>
                    <div class="story-information__row">
                        <span class="story-information__label">Source</span>
                        <span class="story-information__value"><a href="<?= htmlspecialchars((string) $event['source_url']) ?>" target="_blank" rel="noopener noreferrer">View official event listing</a></span>
                    </div>
                    <?php if (!empty($event['remote_join_url'])): ?>
                        <div class="story-information__row">
                            <span class="story-information__label">Remote attendance</span>
                            <span class="story-information__value"><a href="<?= htmlspecialchars($event['remote_join_url']) ?>"><?= htmlspecialchars($event['remote_join_label']) ?></a></span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($event['verified_details'])): ?>
                    <p><?= htmlspecialchars($event['verified_details']) ?></p>
                <?php else: ?>
                    <p><?= htmlspecialchars($briefIntro) ?></p>
                <?php endif; ?>
                <?php if (!empty($event['correction'])): ?>
                    <p class="story-update"><strong>Correction, <?= htmlspecialchars($event['correction']['date']) ?>:</strong>
                        <?= htmlspecialchars($event['correction']['note']) ?>
                        <a href="<?= htmlspecialchars($event['correction']['evidence_url']) ?>">Official agenda</a>
                    </p>
                <?php endif; ?>
                <?php if (empty($event['verified_details']) && $focus !== ''): ?>
                    <h3>What to Know</h3>
                    <p><?= htmlspecialchars($focus) ?></p>
                <?php endif; ?>
                <?php if (empty($event['verified_details']) && $editorialNote !== ''): ?>
                    <h3>Why It Stands Out</h3>
                    <p><?= htmlspecialchars($editorialNote) ?></p>
                <?php endif; ?>
                <?php if (empty($event['verified_details']) && !empty($event['description'])): ?>
                    <h3>Event Details</h3>
                    <p><?= htmlspecialchars((string) $event['description']) ?></p>
                <?php endif; ?>
                <?php if (!empty($relatedBundle['topic']) && (!empty($relatedBundle['stories']) || !empty($relatedBundle['events']))): ?>
                    <h3>Related Coverage</h3>
                    <p>This item is also part of <a href="<?= htmlspecialchars(newsroom_topic_url((string) $relatedBundle['topic']['slug'])) ?>"><?= htmlspecialchars((string) $relatedBundle['topic']['label']) ?></a> coverage.</p>
                    <?php if (!empty($relatedBundle['stories'])): ?>
                        <ul class="related-list">
                            <?php foreach ($relatedBundle['stories'] as $relatedStory): ?>
                                <li><a href="<?= htmlspecialchars(newsroom_story_url($relatedStory)) ?>"><?= htmlspecialchars((string) $relatedStory['headline']) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($relatedBundle['events'])): ?>
                        <h3>More on This Topic</h3>
                        <ul class="related-list">
                            <?php foreach ($relatedBundle['events'] as $relatedEvent): ?>
                                <li><a href="<?= htmlspecialchars((string) $relatedEvent['local_url']) ?>"><?= htmlspecialchars((string) $relatedEvent['title']) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <h2 class="story-headline">Event not found</h2>
                <p class="empty-state">The requested event could not be found or is no longer available.</p>
            <?php endif; ?>
        </article>

        <aside class="footnotes">
            <div class="eyebrow">You might also like</div>
            <?php if ($event): ?>
                <?php if (!empty($relatedBundle['stories']) || !empty($relatedBundle['events'])): ?>
                    <ol>
                        <?php foreach (array_slice($relatedBundle['stories'], 0, 3) as $relatedStory): ?>
                            <li class="footnotes__item">
                                <a href="<?= htmlspecialchars(newsroom_story_url($relatedStory)) ?>"><?= htmlspecialchars((string) $relatedStory['headline']) ?></a>
                            </li>
                        <?php endforeach; ?>
                        <?php foreach (array_slice($relatedBundle['events'], 0, 3) as $relatedEvent): ?>
                            <li class="footnotes__item">
                                <a href="<?= htmlspecialchars((string) $relatedEvent['local_url']) ?>"><?= htmlspecialchars((string) $relatedEvent['title']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php else: ?>
                    <p class="empty-state">Browse more <a href="/calendar">upcoming events</a> or explore coverage by <a href="/topics">topic</a>.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="empty-state">Related events and stories will appear here when a listing is available.</p>
            <?php endif; ?>
        </aside>
    </div>
</div>
</body>
</html>
