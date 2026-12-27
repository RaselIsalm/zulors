# Story viewer gesture QA

## Expected behavior

- Tap the left 30% of the active story to show its previous frame. At the first frame, open the previous creator's last frame.
- Tap the remaining 70% to show the next frame. At the last frame, open the next creator's first frame; at the final creator, close the viewer.
- Swipe left/right switches creator groups and always starts on the destination creator's first frame.
- A downward drag follows the pointer. A short release returns to the exact active frame and progress position. A drag of about 140 px, or a downward flick of at least 40 px at 0.65 px/ms, closes the viewer.
- A 250 ms hold pauses progress and video; release resumes only if the story was playing before the hold.
- Inputs, buttons, menus, links, content, reply/reaction controls, and teleported dialogs do not start viewer gestures.

## Automated coverage in this change

| Case | Unit | Chromium browser fixture |
| --- | --- | --- |
| 30/70 tap zones and invalid viewport | Yes | Yes |
| Reply control excluded | Yes | Yes |
| Long press pauses, then resumes without navigation | — | Yes |
| Swipe left/right changes creator group and resets to first frame | Yes | Yes |
| Tap across frame and creator boundaries; edge groups do not wrap | — | Yes |
| Partial down drag snaps back | Yes | Yes |
| Full down drag dismisses | Yes | Yes |
| Fast flick threshold and diagonal/axis lock | Yes | Threshold/axis unit checks |
| Emulated Android touch path and no navigation reload | — | Yes |
| Image/video element lifecycle and readiness | Existing story media unit tests | Vite compile |

Run the automated checks:

```sh
node --test tests/node/story-gestures.test.mjs tests/node/story-media-presentation.test.mjs tests/node/story-video-readiness.test.mjs
MESSENGER_E2E_BASE_URL=http://127.0.0.1:5177 PLAYWRIGHT_STORY_GESTURE_FIXTURE=1 PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" PLAYWRIGHT_RECORD_VIDEO=off npx playwright test tests/browser/story-gestures.spec.js --project=chromium
npm run build:vite
```

For the browser command, start Vite in another terminal with `npx vite --host 127.0.0.1 --port 5177`.

## Device verification matrix

| Device/browser | Coverage | Status |
| --- | --- | --- |
| Chromium desktop | Tap, reply exclusion, hold, horizontal groups, partial/full dismiss | Automated fixture |
| Chromium Android emulation | Touch pointer down-drag dismiss and URL stability | Automated fixture |
| iOS Safari | Tap, hold, swipe, drag, pull-to-refresh prevention, image/video close | Requires a real iPhone/iPad run |
| iOS Chrome/WebView | Same iOS gesture cases and native media pause | Requires a real iPhone/iPad run |
| Android Chrome | Tap, hold, group swipes, partial/full/flick dismiss, image/video cleanup | Requires a real Android run |
| Android app WebView | Same Android cases plus app pause/resume and bundled shell | Requires installed app build |
| Desktop touch/trackpad | Group swipe, drag close, buttons/Escape, pointer cancellation | Requires device/emulator run |

At each real-device pass, include first frame/first creator and last frame/last creator, a mixed image/video creator group, reply and reaction controls, an open menu, orientation change during a partial drag, and a canceled/multitouch gesture. Confirm the viewer returns to the originating route and scroll position, or Home for a direct URL.
