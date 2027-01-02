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
$stories = newsroom_latest_stories();
$events = newsroom_upcoming_events();
$communityEvents = newsroom_storyworthy_community_events(4);
$topics = newsroom_topic_spotlights(6);
$priorityStories = newsroom_homepage_priority_stories(4);
$recentRecaps = newsroom_recent_meeting_recaps(3);
$opinionItems = newsroom_opinion_items(3);
$sponsorStrip = newsroom_active_ads('homepage-sponsor-strip', 1)[0] ?? null;
$railAd = newsroom_active_ads('homepage-rail', 1)[0] ?? null;
$workerStatus = newsroom_latest_run_status();
function newsroom_homepage_refresh_time(?string $timestamp): ?string
{
    if (empty($timestamp)) {
        return null;
    }
    $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp, new DateTimeZone('UTC'));
    return $time ? $time->setTimezone(new DateTimeZone('America/New_York'))->format('F j, Y g:i A T') : null;
}

$refreshTime = null;
$lastCompletedTime = newsroom_homepage_refresh_time($workerStatus['last_completed_at'] ?? null);
$refreshLabel = 'Source check started';
if ($workerStatus) {
    $finished = !empty($workerStatus['finished_at']);
    $timestamp = $finished ? $workerStatus['finished_at'] : ($workerStatus['started_at'] ?? '');
    $refreshTime = newsroom_homepage_refresh_time($timestamp);
    if ($workerStatus['health_label'] === 'Overdue') {
        $refreshLabel = 'Source check overdue. Last start';
    }
    if ($finished) {
        $refreshLabel = match ($workerStatus['run_status']) {
            'completed' => 'Latest source check completed',
            'failed' => 'Latest source check failed',
            default => 'Latest source check ended',
        };
    }
}
$lead = $stories[0] ?? null;
$secondaryStories = array_slice($stories, 1);
$calendarHighlights = $secondaryStories ? [] : newsroom_upcoming_community_events(3);
$spotlightEvent = $communityEvents[0] ?? null;
$communityBriefs = array_slice($communityEvents, 1);

function newsroom_pill_style(array $signal): string
{
    return sprintf(
        '--pill-bg:%s; --pill-fg:%s; --pill-border:%s;',
        $signal['bg'] ?? '#ece4d8',
        $signal['fg'] ?? '#47362b',
        $signal['border'] ?? '#a98767'
    );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($config['site_name']) ?></title>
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
            <h1 class="masthead__title">The Wareham Times</h1>
            <div class="masthead__tagline">Civic reporting, meeting coverage, and the public record.</div>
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

    <section class="rail-story" id="shellfishing-notice" aria-labelledby="shellfishing-heading">
        <h2 id="shellfishing-heading">State lifts storm closure for six Wareham-area shellfishing zones</h2>
        <p>At sunrise Friday, January 1, the state lifted its storm closure for Stony Point Dike (BB33), Little Harbor/Bourne Cove (BB37), Sunset Cove (BB41), the East River system (BB42), Fisherman Cove (BB43) and Buttermilk Bay (BB44). The December 31 order restores each area’s prior status, subject to its management plan and local restrictions.</p>
        <p>Wareham River (BB36), Onset Bay (BB40) and the other unlisted areas remain under the storm closure. Wareham says the Broad Marsh River and Millers Cove rainfall areas remain closed pending water tests. Prohibited beds stay closed, and seasonal and other local harvest restrictions still apply.</p>
        <p>The town alert prints “32” where the state order names BB42. Check the town’s shellfish map and local restrictions before harvesting.</p>
        <p><a href="https://www.bourne-ma.gov/DocumentCenter/View/13879/Emergency-Storm-Partial-Reopening-BB33-37-41-44_12-31-2026?bidId=">December 31 DMF order</a> · <a href="https://www.wareham.gov/AlertCenter.aspx?AID=176">Town update</a> · <a href="https://wareham.gov/261/Shellfish-Map-and-Information">Town map and restrictions</a></p>
    </section>

    <?php if ($sponsorStrip): ?>
        <section class="ad-unit ad-unit--strip">
            <div class="ad-unit__label"><?= htmlspecialchars((string) $sponsorStrip['label']) ?></div>
            <strong><?= htmlspecialchars((string) $sponsorStrip['headline']) ?></strong>
            <?php if (!empty($sponsorStrip['body_text'])): ?><span><?= htmlspecialchars((string) $sponsorStrip['body_text']) ?></span><?php endif; ?>
            <?php if (!empty($sponsorStrip['destination_url'])): ?><a href="<?= htmlspecialchars((string) $sponsorStrip['destination_url']) ?>">Learn more</a><?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="front-page">
        <article class="lead-story">
            <div class="eyebrow">Lead Story</div>
            <?php if ($lead): ?>
                <h2><a href="<?= htmlspecialchars(newsroom_story_url($lead)) ?>"><?= htmlspecialchars($lead['headline']) ?></a></h2>
                <div class="story-byline story-byline--compact">By <?= htmlspecialchars((string) $lead['byline']['name']) ?></div>
                <div class="story-meta-row">
                    <span class="signal-pill"><?= htmlspecialchars((string) $lead['label']) ?></span>
                    <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($lead['meta']['body_signal'])) ?>"><?= htmlspecialchars($lead['meta']['body_name']) ?></span>
                    <span class="story-meta-row__date"><?= htmlspecialchars($lead['meta']['meeting_datetime']) ?></span>
                </div>
                <p class="lead-story__summary"><?= htmlspecialchars((string) ($lead['meta']['summary_text'] ?? $lead['summary'] ?? $lead['dek'] ?? '')) ?></p>
                <div class="story-link-row">
                    <?php if (!empty($lead['meta']['agenda_url'])): ?>
                        <a href="<?= htmlspecialchars($lead['meta']['agenda_url']) ?>">Agenda</a>
                    <?php elseif (!empty($lead['meta']['minutes_url'])): ?>
                        <a href="<?= htmlspecialchars($lead['meta']['minutes_url']) ?>">Minutes</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <h2><a href="/calendar">Wareham community calendar</a></h2>
                <p class="empty-state">Browse local meetings, agendas and community events.</p>
            <?php endif; ?>
        </article>

        <section class="news-rail">
            <h2 class="section-heading section-heading--tight"><?= $secondaryStories ? 'Latest Coverage' : 'On the Calendar' ?></h2>
            <?php if ($secondaryStories): ?>
                <?php foreach (array_slice($secondaryStories, 0, 3) as $story): ?>
                    <article class="rail-story">
                        <h3><a href="<?= htmlspecialchars(newsroom_story_url($story)) ?>"><?= htmlspecialchars($story['headline']) ?></a></h3>
                        <div class="story-meta-row story-meta-row--compact">
                            <span class="signal-pill"><?= htmlspecialchars((string) $story['label']) ?></span>
                            <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($story['meta']['body_signal'])) ?>"><?= htmlspecialchars($story['meta']['body_name']) ?></span>
                            <span class="story-card__meta"><?= htmlspecialchars($story['meta']['meeting_datetime']) ?></span>
                        </div>
                        <p><?= htmlspecialchars((string) ($story['meta']['summary_text'] ?? $story['summary'] ?? $story['dek'] ?? '')) ?></p>
                    </article>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($calendarHighlights as $event): ?>
                    <article class="rail-story">
                        <h3><a href="<?= htmlspecialchars($event['local_url']) ?>"><?= htmlspecialchars($event['title']) ?></a></h3>
                        <p><?= htmlspecialchars(newsroom_community_event_summary($event)) ?></p>
                    </article>
                <?php endforeach; ?>
                <a href="/calendar">Full calendar</a>
            <?php endif; ?>
        </section>

        <aside class="agenda-ledger">
            <h2 class="section-heading section-heading--tight">Upcoming Meetings</h2>
            <?php if ($railAd): ?>
                <section class="ad-unit ad-unit--rail">
                    <div class="ad-unit__label"><?= htmlspecialchars((string) $railAd['label']) ?></div>
                    <strong><?= htmlspecialchars((string) $railAd['headline']) ?></strong>
                    <?php if (!empty($railAd['body_text'])): ?><p><?= htmlspecialchars((string) $railAd['body_text']) ?></p><?php endif; ?>
                    <?php if (!empty($railAd['destination_url'])): ?><a href="<?= htmlspecialchars((string) $railAd['destination_url']) ?>">Learn more</a><?php endif; ?>
                </section>
            <?php endif; ?>
            <div class="event-list">
                <?php if ($events): ?>
                    <?php foreach ($events as $event): ?>
                        <article class="event-item">
                            <strong><?= htmlspecialchars($event['title']) ?></strong>
                            <div class="story-meta-row story-meta-row--compact">
                                <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($event['body_signal'])) ?>"><?= htmlspecialchars($event['body_name']) ?></span>
                            </div>
                            <p class="event-item__datetime"><?= htmlspecialchars(newsroom_event_date_label($event, 'M. j, Y')) ?></p>
                            <?php if (!empty($event['location_name'])): ?>
                                <p><?= htmlspecialchars((string) $event['location_name']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($event['remote']['join_url'])): ?>
                                <p><a href="<?= htmlspecialchars((string) $event['remote']['join_url']) ?>">Zoom</a><?php if (!empty($event['remote']['webinar_id'])): ?> · ID <?= htmlspecialchars((string) $event['remote']['webinar_id']) ?><?php endif; ?></p>
                            <?php endif; ?>
                            <?php if (!empty($event['summary_text'])): ?>
                                <p class="event-item__summary"><?= htmlspecialchars((string) $event['summary_text']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($event['agenda_url'])): ?>
                                <p><a href="<?= htmlspecialchars((string) $event['agenda_url']) ?>">Agenda</a></p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="empty-state">No calendar entries yet.</p>
                <?php endif; ?>
            </div>
        </aside>
    </section>

    <section class="rail-story" id="storm-damage-reports" aria-labelledby="storm-damage-heading">
        <h2 id="storm-damage-heading">Wareham residents and businesses have until January 6 to report storm damage</h2>
        <p>Wareham residents and business owners whose properties were damaged in the December 24–29 storms can report the damage to the Massachusetts Emergency Management Agency. The state’s survey is available until Wednesday, January 6, according to the flyer posted by the town.</p>
        <p>The reports help the state assess whether Massachusetts qualifies for federal disaster assistance. Residents and businesses must apply separately if aid becomes available. Reporting damage does not guarantee payment. For help completing the form in another language or format, call Mass211 at 2-1-1.</p>
        <p><a href="https://survey123.arcgis.com/share/c112a918e33a475d84992844963517cc">Report storm damage to MEMA</a> · <a href="https://www.wareham.gov/AlertCenter.aspx?AID=December-2429-Storm-Damage-Report-187">Wareham notice and flyer</a></p>
    </section>

    <section class="rail-story" id="bill-payment-change" aria-labelledby="bill-payment-heading">
        <h2 id="bill-payment-heading">Wareham changes online bill payments January 1</h2>
        <p>Wareham announced a January 1, 2027, switch from City Hall Systems to Point &amp; Pay for real estate, personal property and excise taxes and for sewer and trash bills, according to a December 30 town notice.</p>
        <p>Automatic bill notifications from City Hall Systems will stop. The town says residents must register with Point &amp; Pay to continue notifications. At 8:43 a.m. January 2, the town’s payment directory still linked these bills to City Hall Systems. The notice also gives an updated mailing address for tax payments sent through a bank’s bill-pay service.</p>
        <p><a href="https://www.wareham.gov/DocumentCenter/View/9542">Read the town notice</a> · <a href="https://www.wareham.gov/484/Pay">Town payment page</a></p>
    </section>

    <?php if ($priorityStories): ?>
    <h2 class="section-heading">Local Priorities</h2>
    <section class="story-masonry story-masonry--tight">
        <?php foreach ($priorityStories as $story): ?>
            <article class="story-tease">
                <div class="story-meta-row story-meta-row--compact">
                    <span class="signal-pill"><?= htmlspecialchars((string) $story['label']) ?></span>
                    <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($story['meta']['body_signal'])) ?>"><?= htmlspecialchars($story['meta']['body_name']) ?></span>
                </div>
                <h3><a href="<?= htmlspecialchars(newsroom_story_url($story)) ?>"><?= htmlspecialchars($story['headline']) ?></a></h3>
                <p class="archive-result__byline">By <?= htmlspecialchars((string) $story['byline']['name']) ?></p>
                <p><?= htmlspecialchars((string) ($story['meta']['summary_text'] ?? $story['summary'] ?? $story['dek'] ?? '')) ?></p>
            </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($recentRecaps): ?>
    <h2 class="section-heading">Recent Recaps</h2>
    <section class="story-masonry story-masonry--tight">
        <?php foreach ($recentRecaps as $story): ?>
            <article class="story-tease">
                <div class="story-meta-row story-meta-row--compact">
                    <span class="signal-pill"><?= htmlspecialchars((string) $story['label']) ?></span>
                    <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($story['meta']['body_signal'])) ?>"><?= htmlspecialchars($story['meta']['body_name']) ?></span>
                </div>
                <h3><a href="<?= htmlspecialchars(newsroom_story_url($story)) ?>"><?= htmlspecialchars($story['headline']) ?></a></h3>
                <p><?= htmlspecialchars((string) ($story['meta']['summary_text'] ?? $story['summary'] ?? '')) ?></p>
            </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($secondaryStories): ?>
    <h2 class="section-heading">More Meeting Coverage</h2>
    <p class="section-intro">Recent automated coverage drawn from Wareham agendas, minutes, and other town meeting records.</p>
    <section class="story-masonry">
            <?php foreach ($secondaryStories as $story): ?>
                <article class="story-tease">
                    <h3><a href="<?= htmlspecialchars(newsroom_story_url($story)) ?>"><?= htmlspecialchars($story['headline']) ?></a></h3>
                    <div class="story-meta-row story-meta-row--compact">
                        <span class="signal-pill"><?= htmlspecialchars((string) $story['label']) ?></span>
                        <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($story['meta']['body_signal'])) ?>"><?= htmlspecialchars($story['meta']['body_name']) ?></span>
                        <span class="story-card__meta"><?= htmlspecialchars($story['meta']['meeting_datetime']) ?></span>
                    </div>
                    <p><?= htmlspecialchars((string) ($story['meta']['summary_text'] ?? $story['summary'] ?? $story['dek'] ?? '')) ?></p>
                </article>
            <?php endforeach; ?>

    </section>
    <?php endif; ?>

    <h2 class="section-heading">Around Town</h2>
    <p class="section-intro">Notable public-calendar events and community listings that may be useful, timely, or broadly interesting.</p>
    <section class="front-page front-page--community">
        <?php if ($spotlightEvent): ?>
            <article class="lead-story">
                <div class="eyebrow"><?= htmlspecialchars((string) $spotlightEvent['label']) ?></div>
                <h2><a href="<?= htmlspecialchars($spotlightEvent['local_url']) ?>"><?= htmlspecialchars($spotlightEvent['title']) ?></a></h2>
                <div class="story-byline story-byline--compact">By <?= htmlspecialchars((string) $spotlightEvent['byline']['name']) ?></div>
                <div class="story-meta-row">
                    <span class="signal-pill"><?= htmlspecialchars((string) $spotlightEvent['event_tier']['label']) ?></span>
                    <span class="signal-pill" style="<?= htmlspecialchars(newsroom_pill_style($spotlightEvent['body_signal'])) ?>"><?= htmlspecialchars($spotlightEvent['source_type'] === 'community_event' ? 'Community Event' : ucwords(str_replace('_', ' ', $spotlightEvent['source_type']))) ?></span>
                    <span class="story-meta-row__date"><?= htmlspecialchars(newsroom_event_date_label($spotlightEvent, 'F j, Y')) ?></span>
                </div>
                <p class="lead-story__summary"><?= htmlspecialchars((string) newsroom_community_event_summary($spotlightEvent)) ?></p>
            </article>
            <?php if ($communityBriefs): ?>
            <section class="news-rail">
                <h2 class="section-heading section-heading--tight">Community Briefs</h2>
                <?php foreach ($communityBriefs as $event): ?>
                    <article class="rail-story">
                        <h3><a href="<?= htmlspecialchars($event['local_url']) ?>"><?= htmlspecialchars($event['title']) ?></a></h3>
                        <div class="story-meta-row story-meta-row--compact">
                            <span class="signal-pill"><?= htmlspecialchars((string) $event['label']) ?></span>
                            <span class="story-card__meta"><?= htmlspecialchars(newsroom_event_date_label($event, 'M. j, Y')) ?></span>
                        </div>
                        <p><?= htmlspecialchars((string) newsroom_truncate_text((string) ($event['description'] ?? ''), 180)) ?></p>
                    </article>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
            <aside class="agenda-ledger">
                <h2 class="section-heading section-heading--tight">Plan your visit</h2>
                <article class="event-item">
                    <p><?= htmlspecialchars((string) ($spotlightEvent['verified_details'] ?? $spotlightEvent['location_name'] ?? '')) ?></p>
                    <p><a href="<?= htmlspecialchars((string) $spotlightEvent['source_url']) ?>" target="_blank" rel="noopener noreferrer">Official listing</a></p>
                </article>
            </aside>
        <?php else: ?>
            <article class="story-tease">
                <h3>No community events listed yet</h3>
                <p class="empty-state">Notable public-calendar events will appear here once the calendar sync runs.</p>
            </article>
        <?php endif; ?>
    </section>

    <h2 class="section-heading">Opinion</h2>
    <section class="story-masonry story-masonry--tight">
        <?php if ($opinionItems): ?>
            <?php foreach ($opinionItems as $item): ?>
                <article class="story-tease">
                    <div class="story-meta-row story-meta-row--compact">
                        <span class="signal-pill"><?= htmlspecialchars((string) $item['label']) ?></span>
                        <span class="story-card__meta"><?= htmlspecialchars(newsroom_editorial_datetime((string) ($item['display_date'] ?? $item['published_at'] ?? ''))) ?></span>
                    </div>
                    <h3><a href="<?= htmlspecialchars(newsroom_opinion_url_from_slug((string) $item['slug'])) ?>"><?= htmlspecialchars((string) $item['headline']) ?></a></h3>
                    <p class="archive-result__byline">By <?= htmlspecialchars((string) $item['byline']['name']) ?></p>
                    <?php if (!empty($item['summary'])): ?><p><?= htmlspecialchars(newsroom_truncate_text((string) $item['summary'], 180)) ?></p><?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <article class="story-tease">
                <h3>Opinion coming soon</h3>
                <p class="empty-state">Editorials and columns will appear here once published.</p>
            </article>
        <?php endif; ?>
    </section>

    <h2 class="section-heading">Topics</h2>
    <section class="story-masonry">
        <?php foreach ($topics as $topic): ?>
            <article class="story-tease">
                <h3><a href="<?= htmlspecialchars(newsroom_topic_url((string) $topic['slug'])) ?>"><?= htmlspecialchars((string) $topic['label']) ?></a></h3>
                <p><?= htmlspecialchars((string) ($topic['intro'] ?? '')) ?></p>
                <p><?= htmlspecialchars((string) $topic['count']) ?> tagged items, including <?= htmlspecialchars((string) ($topic['story_count'] ?? 0)) ?> stories and <?= htmlspecialchars((string) ($topic['event_count'] ?? 0)) ?> events.</p>
            </article>
        <?php endforeach; ?>
    </section>

    <?php if ($refreshTime !== null): ?>
        <footer class="site-footer">
            <span><?= htmlspecialchars($refreshLabel . ' ' . $refreshTime) ?></span>
            <?php if ($lastCompletedTime !== null): ?>
                <span>Last completed source check <?= htmlspecialchars($lastCompletedTime) ?></span>
            <?php endif; ?>
        </footer>
    <?php endif; ?>
</div>
</body>
</html>
