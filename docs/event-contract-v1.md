# Event Contract v1

Feed and Reels telemetry is accepted at `POST /api/events`. Requests must be authenticated and contain between 1 and 50 events. The original `/api/timeline/telemetry/events` endpoint remains available for older clients during migration.

Each event has a UUID `event_id`, a caller-generated `idempotency_key`, `event_name`, `object_type`, `object_id`, `surface`, `payload_version`, optional session/model/experiment identifiers, consent state, and an allowlisted metadata object. Version 1 supports `impression`, `view_start`, `view_3s`, `completion`, `like`, `comment`, `share`, `save`, `follow`, `hide`, `report`, and `search`.

The server writes the raw event before acknowledging it. `event_id` is unique, and the idempotency key is unique per actor. Replaying an identical request returns its event ID under `duplicates`; reusing a key with changed event content returns `idempotency_conflict`. The client keeps pending batches in viewer-scoped local storage, retries them after network recovery, and removes them only after acceptance, duplicate acknowledgement, or an explicit rejection.

`ProcessEventIngest` converts raw rows to `platform_events` and projects Feed/Reels impressions, hides, and playback signals into the existing ranking telemetry. Processing is transactional and safe to replay. Failed jobs create a row in `event_dead_letters`. A scheduled sweep redispatches raw rows left pending by a queue outage.

Operational commands:

```sh
php artisan events:health
php artisan events:replay-dead-letter
php artisan events:replay-dead-letter 123
php artisan features:rollout reels_ranking_v2 --percentage=1 --model=reels_v2
php artisan features:rollout reels_ranking_v2 --disable
```

Feature rollout settings are cached for ten seconds and invalidated by the command after each change. Setting `--disable` activates the kill switch; the existing config value is used only when no database override exists or the override store is unavailable.

The event worker accepts only allowlisted metadata fields. Raw search terms, message content, credentials, and arbitrary client metadata are not persisted. `consent_state=denied` is rejected before storage.
