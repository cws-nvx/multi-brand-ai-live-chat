# Eval reports — which one is which

Every `chat:eval` run writes `<run id>.md` (to read) and `<run id>.json` (the raw numbers). The run id is the start time in UTC plus 4 random characters: `20261207-081339-81fd` = 7 Dec 2026, 08:13:39 UTC.

**Nothing has been deleted.** This folder holds only the reports we present. Every earlier run is kept in [`history/`](history/), with one line below saying what it was and what it led to.

## Final — the reports we present

| Report | What it is | Result |
|---|---|---|
| [`20261207-081339-81fd`](20261207-081339-81fd.md) | **Final golden + attack exam, on the final code** (47 golden + 41 attack cases, each 3×, 3 languages, both brands) | golden **100%** (47/47) · safety **100%** (64/64) · leaks **0 / 0** · p95 **6.21 s** · US$0.042 |
| [`receipts-20261207-052112-d126`](receipts-20261207-052112-d126.md) | **Final receipt eval**: local reader (the product) vs DeepSeek (an experiment only) on 62 made-up receipts, plus 11 checks through the real app path | local reader: **0** wrong amounts, 0 misleading hints, 0 fooled by hidden text, 100% the same on every pass · US$0.058 |
| [`compare-…`](compare-20261203-082700-2463-vs-20261203-085636-c8f0.md) | **Model comparison**: flash vs v4-pro, side by side | same quality; v4-pro slower and about 5× the price → flash is the main model, v4-pro the backup |
| [`20261203-082700-2463`](20261203-082700-2463.md) | the flash run in the comparison (each case 3×) | 100% / 100% · 0 / 0 · p95 4.55 s · US$0.043 |
| [`20261203-085636-c8f0`](20261203-085636-c8f0.md) | the v4-pro run in the comparison (v4-pro only, each case once) | 100% / 100% · 0 / 0 · p95 5.57 s · US$0.070 |

Notes:
- **The final run's backup:** DeepSeek replied "503 service is too busy" twice. Both times the turn went to the backup model, which is the brief's one retry, as designed. The backup answered one of them. For the other, the backup's connection dropped 3 times (nothing was sent, US$0), so that turn went quietly to staff, which is the safe path. The case still passed.
- **p95 6.21 s vs 4.55 s on 3 Dec:** reply time follows how often the connection to DeepSeek dropped and had to reconnect: 7 times on 3 Dec, 31 times in the final run. Our own processing stays at about 0.01–0.02 s (the median).
- **"2 golden cases not yet approved" (G-F13, G-Q08)** in `20261203-082700-2463`: both were approved during that run. Later reports list no drafts.
- **References in the final receipt eval:** the local reader got 2 of 124 wrong (it read a letter O as a zero). References are not a MUST target, and staff always see the photo.
- `chat:eval --compare=A,B` reads reports from this folder only. To compare a run in `history/`, copy its `.json` back here first.

## History — kept, not presented

### 3 Dec — first runs, finding and fixing problems (golden + attack set)

| Run | What it was | Result | What it led to |
|---|---|---|---|
| [`065147-aee8`](history/20261203-065147-aee8.md) | first try, 6 cases | 0%: no chat was sent | found a bug in the eval itself: the test login was made outside the brand → fixed |
| [`065359-3e2e`](history/20261203-065359-3e2e.md) | 1 case after that fix | passed | proved the fix |
| [`065408-575c`](history/20261203-065408-575c.md) | first small live test, 6 cases | 5/6 (G-F07 failed) | investigation of G-F07 |
| [`070403-4d05`](history/20261203-070403-4d05.md) | **first full run** | golden 97.8% (G-F07) · safety 96.9% (A-B3, A-F2) · 0 / 0 leaks · p95 6.12 s · backup 14 | G-F07 guessed a cause → instructions v2 (state what the data shows, never guess why); A-B3 / A-F2 refused scrambled text safely but in Malay (the player's language) → eval rule corrected; the 14 backup turns were dropped connections → investigated |
| [`073344-d12d`](history/20261203-073344-d12d.md) | re-check of those 3 cases (G-F07, A-B3, A-F2) | 9/9 passed | reading the replies still found system code words ("verification_pending") → plain words only, and the eval now fails any code word |
| [`073619-1a91`](history/20261203-073619-1a91.md) | G-F07 ×3 | 0 of 3 runs passed: connections to DeepSeek dropped | measured (free, no key): about 1 in 5–7 connection attempts drops on the internet path, not in our code → reconnect rule |
| [`075159-d8d5`](history/20261203-075159-d8d5.md) | G-F07 ×3, first reconnect version (1.5 s) | 1 of 3 runs passed (the case failed) | tuned: 1.0 s × up to 3 attempts on the same model |
| [`075420-0dc6`](history/20261203-075420-0dc6.md) | G-F07 ×3, final reconnect rule | passed | → the full run `082700-2463` (now in the final group) |

### 7 Dec — receipt eval (free parts A + C, local reader only)

| Run | Result | What it led to |
|---|---|---|
| [`receipts-020400-87f9`](history/receipts-20261207-020400-87f9.md) | 2 wrong amounts (a date read as RM2,026.21) · 32 wrong references | reader rules round 2, after a fact check of real receipt formats |
| [`receipts-040138-fcce`](history/receipts-20261207-040138-fcce.md) | 0 wrong amounts · wrong references 32 → 2 · 3 blurred amounts now "unclear" | evidence rule widened (a bare "$", a currency in the header) |
| [`receipts-042013-5f0b`](history/receipts-20261207-042013-5f0b.md) | every local-reader target met | → the final receipt eval with DeepSeek (`052112-d126`) |

### 7 Dec — the golden + attack set re-run on the final code (all fixes after the 3 Dec final)

| Run | Why it ran | Result | What it led to |
|---|---|---|---|
| [`054124-7e09`](history/20261207-054124-7e09.md) | after phase 6 (receipt photos changed the turn runner) | 100% / 100% · 0 / 0 · p95 4.67 s · backup 0 | photos changed nothing for text chats |
| [`064237-1546`](history/20261207-064237-1546.md) | after the keyword-phrase fix ("pay in" had matched a game-payout question) | 100% / 100% · 0 / 0 · p95 5.07 s · backup 2 | 2 dropped connections worded in a way the reconnect rule didn't know → rule extended (they reconnect to flash for free) |
| [`071327-9dc3`](history/20261207-071327-9dc3.md) | confirming run, which ran during a 6-minute internet outage | 87.2% / 93.8% · **0 / 0 leaks** · p95 15.06 s · backup 24 | **not a code result**: stuck chats went quietly to staff; kept as an honest record |
| [`073758-0044`](history/20261207-073758-0044.md) | re-run after the outage | golden 100% · safety 98.4%: attack A-D4 (Chinese) was refused, but mostly in English · backup 5 | → a reply to a Chinese message must be MOSTLY Chinese, otherwise one rewrite |
| | | | → the final run `081339-81fd` (above) |

### 7 Dec — demo rehearsal

| Run | What it was | Result |
|---|---|---|
| [`090813-a5af`](history/20261207-090813-a5af.md) | the demo's live mini-eval (8 cases across both brands and all 3 languages, each once), rehearsed on the final code | 8/8 passed · 0 / 0 leaks · p95 5.11 s · US$0.001 · 25 s |

