import { readCacheEntry } from '@/kernel/services/cache/index.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { normalizeLegacyEvent } from '@/kernel/services/events/contract.js';

const storagePrefix = 'zulors.event_ingestion.v1';
const maxQueueSize = 500;
const maxBatchSize = 25;
const maxEventAgeMs = 7 * 24 * 60 * 60 * 1000;
const flushDelayMs = 1200;

let flushTimer = null;
let retryTimer = null;
let isFlushing = false;
let retryAttempt = 0;
let memoryQueue = [];

const viewerId = () => {
    const bootUserId = typeof window !== 'undefined'
        ? window.__zulorsBoot?.authUserId ?? window.__zulorsBoot?.serverAuthUserId
        : null;
    if(bootUserId !== undefined && bootUserId !== null) return String(bootUserId);

    for(const key of ['colibri.mobile.bootstrap.v1', 'colibri.desktop.bootstrap.v1']) {
        const id = readCacheEntry(key)?.data?.auth?.user?.id;
        if(id !== undefined && id !== null) return String(id);
    }
    return '';
};

const queueStorageKey = () => `${storagePrefix}.${viewerId() || 'guest'}`;

const readQueue = () => {
    if(typeof window === 'undefined') return memoryQueue;
    try {
        const stored = JSON.parse(window.localStorage.getItem(queueStorageKey()) || '[]');
        memoryQueue = Array.isArray(stored) ? stored.filter((event) => Date.now() - Number(event._queued_at || 0) < maxEventAgeMs) : [];
    } catch {
        // Private browsing and storage quota errors use the in-memory queue.
    }
    return memoryQueue;
};

const writeQueue = (events) => {
    memoryQueue = events;
    if(typeof window === 'undefined') return;
    try {
        window.localStorage.setItem(queueStorageKey(), JSON.stringify(events));
    } catch {
        // Telemetry must never block feed or reel playback.
    }
};

const scheduleFlush = (delay = flushDelayMs) => {
    if(typeof window === 'undefined' || flushTimer || retryTimer) return;
    flushTimer = window.setTimeout(() => {
        flushTimer = null;
        flushEventQueue();
    }, delay);
};

export async function flushEventQueue() {
    if(isFlushing) return;
    const queued = readQueue();
    if(! queued.length || typeof window === 'undefined' || ! window.navigator?.onLine) return;

    isFlushing = true;
    const batch = queued.slice(0, maxBatchSize);

    try {
        const response = await colibriAPI().eventIngestion().with({
            events: batch.map(({ _queued_at, ...event }) => event)
        }).sendTo('events');
        const result = response?.data?.data || response?.data || {};
        const acknowledged = new Set([
            ...(result.accepted || []),
            ...(result.duplicates || []),
            ...(result.rejected || []).map((item) => item?.event_id).filter(Boolean),
        ]);
        const rejectedIndexes = new Set((result.rejected || []).map((item) => Number(item?.index)).filter(Number.isInteger));
        const batchIds = new Set(batch.map((event) => event.event_id));
        const rejectedIds = new Set([...rejectedIndexes].map((index) => batch[index]?.event_id).filter(Boolean));
        const next = readQueue().filter((event) => {
            if(! batchIds.has(event.event_id)) return true;
            return ! acknowledged.has(event.event_id) && ! rejectedIds.has(event.event_id);
        });
        writeQueue(next);
        retryAttempt = 0;
    } catch {
        retryAttempt += 1;
        const backoff = Math.min(30000, 1000 * (2 ** Math.min(retryAttempt, 5)));
        retryTimer = window.setTimeout(() => {
            retryTimer = null;
            flushEventQueue();
        }, backoff);
    } finally {
        isFlushing = false;
        if(readQueue().length) scheduleFlush();
    }
}

export function ingestTimelineTelemetryEvents(events = []) {
    const viewer = viewerId();
    if(! viewer || ! Array.isArray(events) || ! events.length) return;

    const existing = readQueue();
    const next = [...existing, ...events.map(normalizeLegacyEvent)];
    if(next.length > maxQueueSize) {
        const overflow = next.length - maxQueueSize;
        let removed = 0;
        const trimmed = next.filter((event) => {
            const lowPriority = ['impression', 'view_start'].includes(event.event_name);
            if(lowPriority && removed < overflow) {
                removed += 1;
                return false;
            }
            return true;
        });
        writeQueue(trimmed.slice(-maxQueueSize));
    } else {
        writeQueue(next);
    }

    if(readQueue().length >= maxBatchSize) flushEventQueue();
    else scheduleFlush();
}

if(typeof window !== 'undefined') {
    if(viewerId()) scheduleFlush(250);

    window.addEventListener('online', () => flushEventQueue());
    document.addEventListener('visibilitychange', () => {
        if(document.visibilityState === 'hidden') flushEventQueue();
    });
    window.addEventListener('zulors:account-scope-changed', () => {
        if(flushTimer) window.clearTimeout(flushTimer);
        flushTimer = null;
        scheduleFlush(50);
    });
}

export const __eventIngestionTestUtils = {
    normalizeLegacyEvent,
    readQueue,
    writeQueue,
    reset() {
        memoryQueue = [];
        isFlushing = false;
        retryAttempt = 0;
        if(typeof window !== 'undefined') {
            if(flushTimer) window.clearTimeout(flushTimer);
            if(retryTimer) window.clearTimeout(retryTimer);
        }
        flushTimer = null;
        retryTimer = null;
    },
    queueStorageKey,
};
