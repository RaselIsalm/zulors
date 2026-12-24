import { computed, onMounted, onUnmounted, watch } from 'vue';
import { createEventUuid } from '@/kernel/services/events/contract.js';
import { ingestTimelineTelemetryEvents, flushEventQueue } from '@/kernel/services/events/index.js';
import { currentFeedViewerKey, markFeedPostSeen } from '@/kernel/services/cache/feed-cache.js';

const impressionDelayMs = 800;
const minDwellMs = 500;

function unwrap(value) {
    return value && typeof value === 'object' && 'value' in value ? value.value : value;
}

function enqueueTelemetryEvent(eventData) {
    // The ingestion outbox persists synchronously and batches network delivery itself.
    ingestTimelineTelemetryEvents([eventData]);
}

function flushTelemetryQueue() {
    void flushEventQueue();
}

export function useFeedPostTelemetry(options = {}) {
    const targetRef = options.targetRef;
    const postData = options.postData;
    const feedSessionId = options.feedSessionId;
    const feedType = options.feedType;
    const position = options.position;
    const source = options.source;
    const refreshReason = options.refreshReason;

    let exposureId = createEventUuid();
    let observer = null;
    let visibleStartedAt = null;
    let visibleMs = 0;
    let impressionTimer = null;
    let impressionSent = false;
    let lastViewportRatio = 0;

    const currentPost = computed(() => unwrap(postData) || {});
    let exposurePostId = currentPost.value?.id;
    const trackingEnabled = computed(() => {
        return Boolean(
            currentPost.value?.id &&
            unwrap(feedSessionId) &&
            ! currentPost.value?.meta?.is_optimistic
        );
    });

    const payload = function(eventType, extra = {}) {
        return {
            event_type: eventType,
            exposure_id: exposureId,
            post_id: exposurePostId,
            session_id: unwrap(feedSessionId),
            feed_type: unwrap(feedType) || 'for_you',
            source: unwrap(source) || 'timeline',
            position: Number(unwrap(position) || 0),
            refresh_reason: unwrap(refreshReason) || null,
            viewport_ratio: Math.round(lastViewportRatio * 1000) / 1000,
            ...extra
        };
    };

    const sendEvent = function(eventType, extra = {}) {
        if(! trackingEnabled.value) {
            return;
        }

        enqueueTelemetryEvent(payload(eventType, extra));
        if(['post_impression', 'post_dwell', 'post_quick_skip', 'post_not_interested', 'post_hide'].includes(eventType)) {
            markFeedPostSeen(currentFeedViewerKey(), exposurePostId);
        }
    };

    const clearImpressionTimer = function() {
        if(impressionTimer) {
            window.clearTimeout(impressionTimer);
            impressionTimer = null;
        }
    };

    const collectVisibleTime = function() {
        if(visibleStartedAt) {
            visibleMs += Date.now() - visibleStartedAt;
            visibleStartedAt = null;
        }
    };

    const scheduleImpression = function() {
        clearImpressionTimer();

        impressionTimer = window.setTimeout(() => {
            if(visibleStartedAt && ! impressionSent) {
                impressionSent = true;
                sendEvent('post_impression', {
                    visible_ms: Date.now() - visibleStartedAt
                });
            }
        }, impressionDelayMs);
    };

    const startVisibility = function() {
        if(visibleStartedAt || ! trackingEnabled.value) {
            return;
        }

        visibleStartedAt = Date.now();
        scheduleImpression();
    };

    const stopVisibility = function() {
        collectVisibleTime();
        clearImpressionTimer();

        if(visibleMs < minDwellMs || ! trackingEnabled.value) {
            visibleMs = 0;
            return;
        }

        const dwellSeconds = Math.round((visibleMs / 1000) * 10) / 10;

        sendEvent(dwellSeconds < 2 ? 'post_quick_skip' : 'post_dwell', {
            dwell_time_seconds: dwellSeconds,
            visible_ms: Math.round(visibleMs)
        });

        visibleMs = 0;
    };

    const disconnectObserver = function() {
        if(observer) {
            observer.disconnect();
            observer = null;
        }
    };

    const observeTarget = function() {
        disconnectObserver();

        if(! targetRef?.value || ! trackingEnabled.value) {
            return;
        }

        observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                lastViewportRatio = entry.intersectionRatio || 0;

                if(entry.isIntersecting && entry.intersectionRatio >= 0.5) {
                    startVisibility();
                }
                else {
                    stopVisibility();
                }
            });
        }, {
            threshold: [0, 0.5, 0.75],
            rootMargin: '0px'
        });

        observer.observe(targetRef.value);
    };

    const resetPostState = function() {
        stopVisibility();
        clearImpressionTimer();
        visibleStartedAt = null;
        visibleMs = 0;
        impressionSent = false;
        exposureId = createEventUuid();
        lastViewportRatio = 0;
    };

    const handleVisibilityChange = function() {
        if(document.visibilityState === 'hidden') {
            stopVisibility();
            flushTelemetryQueue();
        }
    };

    onMounted(() => {
        observeTarget();
        document.addEventListener('visibilitychange', handleVisibilityChange);
    });

    onUnmounted(() => {
        stopVisibility();
        flushTelemetryQueue();
        clearImpressionTimer();
        disconnectObserver();
        document.removeEventListener('visibilitychange', handleVisibilityChange);
    });

    watch(() => currentPost.value?.id, () => {
        resetPostState();
        exposurePostId = currentPost.value?.id;
        observeTarget();
    });

    return {
        flushTelemetryQueue
    };
}
