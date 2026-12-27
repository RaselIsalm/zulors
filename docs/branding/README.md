# Zulors master logo rollout

Master supplied: `main/logo.png` (1254×1254, immutable). The original file is above the 1 MiB admin upload limit, so upload-ready variants have been generated without changing the artwork. Only the green matte outside the rounded square is removed; gold gradients, highlights, black Z, and aspect ratio are preserved.

- `branding/generated-assets.json`: exact generation parameters, dimensions, bytes and SHA256 for 31 PNG outputs.
- `branding/source/logo-black.png` / `logo-white.png`: identical 500px artwork for light/dark, transparent margins, 122,592 bytes each.
- `branding/source/favicon-upload.png`: 512px, 128,635 bytes.
- `branding/source/watermark.png`: 64px, 4,592 bytes.
- Original corners are not circle-cropped. Native round/adaptive launchers use safe-area padding, while notification small icons derive a white Z silhouette from the same master.
- Mobile header now uses the shared theme image. Pull-to-refresh also uses the versioned shared image URL.
- Admin favicon uploader uses contain + margins, and icon manifest hash updates are persisted.
- Native Android resources require APK/AAB rebuild and an installed app update. A website deploy alone cannot change launcher/splash resources in an existing installed binary.

## Tracking files

[Excel tracker](Zulors-Logo-Inventory.xlsx), [structural JSON](logo-inventory.json), [baseline live snapshot](logo-live-snapshot.json).

The live snapshot is the pre-replacement baseline. Final deployment/browser checks and Android build status are recorded in `master-logo-verification.json`. The website deploy and mobile browser checks passed; Android release build passed, but it has not been installed on a device or published to Play. Preserve any manually edited workbook before regeneration; the generator rebuilds those cells from the source map.

## Boundaries

The map includes pre-existing uncommitted packaged-shell work, which copies public light/dark PNGs into APK static assets when built. These unrelated changes are preserved separately. Third-party logos and user-owned profile avatars are not global brand assets. External Play/App Store listing artwork and OAuth/social console logos require separate authorized access; APK resources and live website files do not prove those external surfaces changed. No native iOS project exists in this repository inventory.

Existing media retain their baked-in old watermark; new processing uses the replacement source. Backup/reference assets are kept for rollback. Email headers currently use app-name text rather than an image; no new email design was introduced.

## Regenerate

Use Pillow for deterministic asset resizing and openpyxl for the tracker:

```sh
python3 -m venv /tmp/zulors-logo-audit-venv
/tmp/zulors-logo-audit-venv/bin/pip install pillow openpyxl
/tmp/zulors-logo-audit-venv/bin/python3 scripts/branding/generate-brand-assets.py
/tmp/zulors-logo-audit-venv/bin/python3 scripts/branding/build-logo-inventory.py
```

The original master SHA256 is checked against the generation report during QA. Generator changes should never redraw or invert the artwork.
