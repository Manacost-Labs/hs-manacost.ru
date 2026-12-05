# Battlegrounds videos page

`wordpress/mu-plugins/hs-bg-video.php` serves `/battleground/video/`: Battlegrounds videos
of the Manacost YouTube channel (`youtube.com/@ManacostRu`) with an inline player, a
playlist, chapters from the description timecodes and credits for the original video of
a dub. New videos appear by themselves within half an hour of publication.

- A quiet heading (title, one line about the page, «Подписаться на канал», a link to
  `/battleground/games/`); the covers carry the colour, the frame around them stays plain.
- The newest video on the stage: its cover with a play button, the title (a trailing
  «| Поля сражений» is dropped — the whole page is about the mode), one meta line with
  «Новое» for three days, date, views, «Оригинал: Author» (from the «Оригинальный
  разбор/автор — Name:» and «Оригинал видео — URL» lines) and «Смотреть на YouTube», the
  first paragraph of the description and «Таймкоды» (`00:00 — …` lines; at least two,
  starting at zero).
- «Все ролики»: every stored video; the shown one has a gold ring and «Смотрите сейчас».
  A click shows that video on the stage and starts it; `#video-{id}` links open one video
  without playback.

Without JavaScript every cover, playlist entry and chapter is a plain YouTube link. With
it (`video.js`), YouTube is contacted only after a click: the cover becomes a
`youtube-nocookie.com/embed` iframe with `autoplay=1` (and `start=` for a chapter).

The page is indexable once it lists a video (self canonical on `.ru`; the mirror keeps its
global `noindex`), prints an `ItemList` of `VideoObject` and uses the newest cover as the
share image. An empty list is `noindex, follow`.

## Data flow

1. WP-Cron `hs_bg_video_sync` (every 30 minutes) reads
   `https://www.youtube.com/feeds/videos.xml?playlist_id=UULF4lGxBUu6EoVtzeE1q2lI1g` — the
   channel's long videos only (`UULF` playlist: no Shorts, no live streams); 8 s timeout,
   1 MB cap. The feed lists the newest 15 videos.
2. A video qualifies when its title or description names the mode («Поля/Полей/Полях
   сражений», `#ПоляСражений`, «Battlegrounds»). Records keep the title without hashtags,
   the first paragraph, chapters, credits, publication time and views, newest first, at
   most 200, in `hs_bg_video_feed` (not autoloaded).
3. Listed videos are refreshed on every reading (views quietly; title, summary or chapters
   count as a change). A reading covers the time from its oldest entry on: a stored video
   inside that window but missing from three readings in a row (deleted or hidden on
   YouTube) is dropped together with its local cover files. Videos older than a reading are
   never judged by it, so a short or glitchy reading cannot delete the archive. Stored
   records are normalised on read; damaged entries are skipped instead of breaking the page.
4. Covers: `maxresdefault`, then `sddefault`, then `hqdefault` from `i.ytimg.com`, cropped
   to 16:9 (letterbox bars removed) and saved as WebP (JPEG without WebP support) in
   1280/640/320 widths the source can fill, as
   `wp-content/uploads/hs-bg-video/{id}-{sha256 prefix}-{width}.webp`. At most three covers
   per run; a failed copy is retried after 30 minutes, then twice as long each time, at most
   a day apart, without giving up. Until a copy exists the page shows a local gradient
   placeholder — readers' browsers never load images from YouTube (only the share image and
   `VideoObject.thumbnailUrl` fall back to `i.ytimg.com`, for crawlers). A day after
   publication the cover is taken once more (custom covers and HD processing finish late);
   an unchanged image is kept as is. The Object Storage worker
   moves these files like other uploads and nginx serves them from there afterwards.
5. When the list or a cover changes, or a video loses the «Новое» mark (three days), WP
   Rocket copies of the page are purged on the primary host and the mirror — both, whichever
   host the cron run came through (`MANACOST_PRIMARY_HOST`, `MANACOST_MIRROR_HOST`; staging
   purges only itself). A failed, empty (`empty`), malformed (`malformed`, e.g. a consent
   page) or rejected (`http_429`, `http_error`) reading keeps the stored list and records
   the code in `hs_bg_video_feed.error`. Every run fires `hs_bg_video_sync_result`.

Page views only read the stored option; they never call YouTube.

## Operations

- Manual run: `wp eval 'print_r( HS_BG_Video_Sync::run() );'`.
- State: `wp option get hs_bg_video_feed --format=json | jq '{updated, checked, error, videos: [.videos[] | {id, title, thumb: .thumb.source}]}'`.
- Switch off the page and the import without a deploy: `wp option update hs_bg_video_disabled 1`
  (cached copies are purged, the route falls back to WordPress and the cron event is cleared);
  delete the option to restore. Cover files of the old list stay in uploads/Object Storage.
- Reset: `wp option delete hs_bg_video_feed` (the next run refills it from the 15 newest videos).
- Another channel or topic: `HS_BG_Video_Feed::FEED_URL` (the `UULF` + channel id without its
  `UC` prefix) and `HS_BG_Video_Feed::TOPIC`.

## Verification

```bash
python3 -m unittest tests.test_bg_video -v
bash ops/integration/bg-video.sh
```

The unit fixture runs on a real copy of the channel feed: parsing, topic filter, chapters,
credits, merge and removal rules, provider failures (429, 500, timeout, consent HTML, empty
feed), covers (crop, widths, WebP/JPEG, bounded attempts, second look), markup escaping,
routing and SEO. The integration run seeds two videos in the Newspaper theme and checks the
route, SEO tags, the click-to-play path with YouTube blocked at the network layer, playlist
switching, chapters, keyboard focus and 320–1440 px layouts.
