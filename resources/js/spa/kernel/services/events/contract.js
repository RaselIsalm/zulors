export const createEventUuid = () => {
    if(globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
    const bytes = new Uint8Array(16);
    globalThis.crypto?.getRandomValues?.(bytes);
    if(! bytes.some(Boolean)) bytes.forEach((_, index) => { bytes[index] = Math.floor(Math.random() * 256); });
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
};

export const normalizeLegacyEvent = (event = {}, options = {}) => {
    const uuid = options.uuid || createEventUuid;
    const now = options.now || (() => new Date());
    const oldName = String(event.event_type || event.event_name || '');
    const eventName = ({
        post_impression: 'impression',
        post_dwell: 'view_start',
        post_quick_skip: 'view_start',
        post_not_interested: 'hide',
        post_hide: 'hide',
        video_play: 'view_start',
        video_watch: 'view_start',
        video_skip: 'view_start',
        video_complete: 'completion',
        video_loop: 'completion',
    })[oldName] || oldName;
    const metadata = { ...(event.metadata || {}) };

    for(const [key, value] of Object.entries(event)) {
        if(! ['event_type', 'event_name', 'post_id', 'object_id', 'object_type', 'surface', 'session_id', 'idempotency_key', 'event_id'].includes(key)
            && value !== undefined) {
            metadata[key] = value;
        }
    }
    metadata.legacy_event_type = oldName;

    const occurredAt = now().toISOString();

    return {
        event_id: event.event_id || uuid(),
        idempotency_key: event.idempotency_key || uuid(),
        event_name: eventName,
        object_type: event.object_type || 'post',
        object_id: String(event.object_id || event.post_id || ''),
        surface: event.surface || event.feed_type || event.source || 'feed',
        session_id: event.session_id || null,
        occurred_at: occurredAt,
        client_event_time: occurredAt,
        payload_version: 1,
        model_version: event.model_version || null,
        experiment_id: event.experiment_id || null,
        consent_state: event.consent_state || 'unknown',
        metadata,
        _queued_at: Date.now(),
    };
};
