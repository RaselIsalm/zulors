# Adaptive video playback and HLS processing

Post video publication queues FFmpeg optimization after the verified R2 upload.
The worker archives an exact original in R2, creates an H.264/AAC MP4 and
thumbnail, then queues HLS. When HLS processing is enabled,
`GeneratePostVideoHls` uses the exact archived upload when it is available, so
adaptive renditions do not re-encode the already lossy playback MP4. If an
archive is unavailable, it falls back to the playable MP4. The job creates a
master playlist plus 180p, 240p, 360p, 480p, 720p and 1080p renditions. Renditions are
capped at the source short edge, except a source within 1% of 720p is normalized
to a 720p rung to account for small camera/crop dimension offsets. It preserves
source aspect ratio and frame rate. Each master
variant reports its encoded resolution, frame rate, codecs, measured average
bandwidth and segment-measured peak bandwidth. The initial HLS rung follows the
estimated network profile, then ABR can move through the full ladder, including
below the startup rung when measured throughput requires it. Two-second
segments begin with aligned keyframes to reduce the initial download and wait
for a segment boundary. The master playlist is published only after its
segments are uploaded. The HLS encoding version changes whenever rendition
settings change; `--rebuild --limit=200` queues existing outputs for re-encoding
from their original archive. The current ready playlist remains available while
the replacement is encoded and uploaded.

The production media pipeline serves these public R2 objects through the
Cloudflare cached custom domain (`media.zulors.com`). Playlists and segments
receive `public, max-age=31536000, immutable` cache headers. R2 serves byte
ranges for direct MP4 requests; the service worker passes range requests through
instead of storing incomplete media responses. The web and mobile feed players
prefer HLS.js whenever Media Source Extensions are available so the startup
level and adaptive startup selection apply even when the browser also advertises native HLS. Native
HLS is used when HLS.js is unavailable; the player falls back to MP4 if adaptive
playback cannot start.

The final bucket (`zulors-media-final`) must allow cross-origin `GET` and
`HEAD` playback from the website origins and allow the `Range` request header.
Apply `deploy/r2-final-playback-cors.json` at Cloudflare Dashboard → R2 →
`zulors-media-final` → Settings → CORS Policy, then purge the
`media.zulors.com` cache so cached objects receive the updated CORS headers.
`deploy/check-r2-playback-cors.php`
creates and deletes a no-store probe object while checking preflight, playlist
reads, HEAD requests, byte ranges, and exposed `Content-Range` headers. Live
deployments run this check before promoting a release.

Feed cards render the thumbnail first and mount players within 1200 pixels of
the viewport. The service worker caches app-origin media and HLS objects from the
allowlisted `media.zulors.com` origin in its bounded media cache. Feed prefetch
warms the current video and up to two upcoming HLS videos on normal connections,
or one upcoming video on slow connections. Reels uses the same one/two-video
lookahead. It fetches the network-appropriate starting rendition and first
segment. Immutable cached playlists and segments are served without an extra
revalidation request. It skips network
prefetch while offline or using Data Saver; direct MP4 sources are never
downloaded in full just to warm the cache.
Native playback uses metadata preloading. Reels keep upcoming rendition and
buffer lengths bounded. Startup follows the network estimate and can use 180p
on a very slow connection. HLS.js adapts using measured segment
throughput and is not held above an HD bitrate floor. Reel players do not cap HLS by their CSS box dimensions, which can be smaller than
the video's intended HD resolution. Off-screen feed players pause and stop HLS downloads while keeping
their attached source and decoded frame. Reels keep loaded nearby sources and
release them outside the preload window. The feed playback arbiter allows one
visible video to play at a time. Feed-to-Reels entry primes the tapped post
before route navigation and transfers the active HLS.js controller and buffered
MediaSource when available. Without a transferable HLS session, the primed
post, poster, and prefetched HLS objects provide the fallback path. HLS.js waits for the master
manifest, selects a network-appropriate startup rendition before segment loading, then
continues adaptive switching as real throughput is measured. These changes shorten startup when
the prefetched response is available, but cannot guarantee zero delay on slow
or unavailable networks.

Home feeds and profile timelines window their rendered post cards after 30
items. Measured card heights maintain scroll spacers while only the viewport
and three nearby cards on either side stay mounted. The complete paginated
post data remains in the timeline store.

## Rollout controls

```env
MEDIA_REELS_HLS_ENABLED=true
MEDIA_REELS_HLS_TIMEOUT_SECONDS=21600
MEDIA_REELS_HLS_STALE_AFTER_MINUTES=120
MEDIA_STORIES_HLS_ENABLED=false
MEDIA_VIDEO_CANONICAL_READY_GLOBALLY=false
MEDIA_VIDEO_CANONICAL_READY_USER_IDS=
```

Story HLS generation is independently gated and disabled by default. In staging,
enable `MEDIA_STORIES_HLS_ENABLED`, then verify HLS playback, poster retention,
MP4 fallback, retry behavior, and queue capacity before enabling it in production.
The scheduled reconciler includes Story video rows only while this flag is on.

For post videos, set `MEDIA_VIDEO_CANONICAL_READY_USER_IDS` to a comma-separated
owner-ID canary. Those owners' posts stay visible with their poster while the
verified H.264/yuv420p MP4 is encoded; playback starts only after the canonical
MP4 passes FFprobe checks. Once the mobile WebView canary and production stall
metrics pass, set `MEDIA_VIDEO_CANONICAL_READY_GLOBALLY=true`. The global policy
applies to R2 post videos; stories and other media types keep their own pipeline.
Clear the canary list after global activation. Keep the original R2 object for
retry/reprocessing; do not expose it as a fallback when strict processing fails.

The Redis `retry_after` value is derived to exceed the HLS job timeout by five
minutes. Keep that margin if the timeout is changed so Redis cannot reserve a
long-running encode for a second worker while the first worker is still active.

FFmpeg with `libx264` and AAC support must be available to the Horizon workers
consuming `media-video-high` (new MP4 optimization) and the configured normal
video queue (HLS; live legacy alias `media-video`). Post MP4 optimization runs
for newly published R2 post videos. The HLS flag
controls rendition generation and HLS URL exposure for all viewers. Turning
the flag off immediately makes
R2 playback use the MP4 again; Cloudflare Stream media keeps its existing
playback path. Previously uploaded MP4s are not batch-transcoded by deploy;
they remain playable and can be queued in bounded batches with
`--missing-only --limit=200`. This mode queues only post videos whose HLS state
is missing or failed, and skips rows already queued or processing. Use
`--rebuild --limit=200` separately when an encoding version change requires
reprocessing older HLS output.

The additive `MediaResource` metadata reports `playback_state`,
`background_processing_state`, and `metadata.playback.hls_state` with rendition
readiness. The R2 MP4 `source_url` remains available for legacy clients. The
Reels feed rollout also includes a media lookup index and the JSON resume
endpoint described in [Reels rollout](reels-rollout.md).

## Recovery and observation

The scheduler runs `media:reconcile-reel-hls` every five minutes. It requeues
R2 jobs whose heartbeat is older than the configured stale limit. Terminally
failed jobs remain MP4-playable and can be explicitly requeued with:

```bash
php artisan media:reconcile-reel-hls --retry-failed
```

Preview the missing or failed HLS output and start an approved backfill with ten videos.

```bash
php artisan media:reconcile-reel-hls --missing-only --limit=10 --dry-run
php artisan media:reconcile-reel-hls --missing-only --limit=10
```

Repeat the missing-only command until it reports no remaining eligible videos
to queue. This includes processed post video on the final R2 disk with legacy
or absent provider metadata. Check the existing source, the new low and high
renditions, queue age and active swap I/O before increasing batch size. Inspect
historical failed jobs and their source assets before requeuing individual media
IDs. The normal Horizon supervisor consumes the configured queue and both
`media-video` and `media-video-normal` so older jobs can drain.

Queue outdated renditions in bounded batches after deploying an encoding
version change:

```bash
php artisan media:reconcile-reel-hls --rebuild --limit=200
```

The worker logs queue age, encode duration, rendition count and completion
outcome to the performance log. Client performance events include play
requests, first-frame duration, stalls, successful recoveries, selected
rendition and terminal playback failures. Those events contain only route,
client variant and coarse network/device classes; they do not include media
URLs or user, post, media or persistent device IDs.

Monitor first-frame duration, stall count and duration, recovery rates, processing queue age,
HLS rendition readiness and MP4 fallback rate after rollout. Encoding increases
worker CPU use and adds HLS objects to R2 storage; each newly processed video
also retains its original upload, increasing storage use.
