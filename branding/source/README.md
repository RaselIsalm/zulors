# Branding assets from main/logo.png

`main/logo.png` is the immutable supplied master (SHA256 recorded in `branding/generated-assets.json`).
`master-clean.png` removes only corner-connected green matte. All PNG variants preserve the gold rounded square and black Z; light/dark files intentionally use identical artwork, with a transparent 4% margin.

- `logo-black.png` and `logo-white.png`: 500px, light/dark uploader files, each below 1 MiB.
- `favicon-upload.png`: 512px, full square artwork with transparent corners. Admin uploader now contains rather than circle-crops.
- `app-icon-round.png`: 512px reference with 66% artwork footprint; complete mark fits circle mask.
- `watermark.png`: 64px full mark with transparency.
- Legacy `favicon.jpg` is retained as historical reference, not the new icon source.

Regenerate deterministically with `scripts/branding/generate-brand-assets.py` using Pillow. Do not redraw or invert the supplied logo. Native Android foregrounds have separate safe-area padding. Notification/badge glyph is the same Z extracted as white alpha silhouette because small notification icons use monochrome alpha.
