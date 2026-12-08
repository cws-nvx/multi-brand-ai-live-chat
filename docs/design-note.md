# Design note — Multi-brand AI Live Chat

Two brands — ACME (MYR, persona **Aina**) and ORBIT (SGD, persona **Daniel**) — share one app but never share data. Players chat in English, Malay or Chinese; an AI answers from the player's own data, and anything unsafe or unsure goes **quietly** to a person who replies live. All data is dummy data.

## 1. Architecture

```
Player / Staff pages (Nuxt 4) ──HTTP──► Laravel 13 API ──► PostgreSQL 16 · Redis queue · local receipt reader
            ▲                                │ queue job
            └──── Pusher (private channels) ◄┴── AI turn (worker) ──► DeepSeek flash (v4-pro backup)
```

The AI never runs inside a web request: a message is saved, then a queue job answers it about 2 s later, so a quick burst becomes one turn, and only one turn runs per chat. Docker Compose runs it all; the README starts it in 3 commands.

## 2. Brands — three independent locks

(1) The brand comes from the `X-Tenant` header or the subdomain, and a login only works in its own brand. (2) Every query is limited to the current brand; with no brand it stops, never "shows everything". (3) PostgreSQL Row-Level Security makes the database itself hide the other brand's rows. Tests attack each lock alone — with lock 2 deliberately removed, lock 3 still kept the brands apart. Per brand: AI switch, persona, model, FAQ, promotions, and a cost row in the eval report.

## 3. Realtime — Pusher, and why

Pusher's free Sandbox, private channels `private-tenant-{brand}-user-{id}` and `-staff`, each signed by our server (another brand's channel → 403). **Why:** nothing extra to run or secure, built into Laravel, and the brief's channel names and events stay the same, so a self-hosted server can replace it later without touching the pages. Missed messages are replayed on reconnect from our own API. Typing dots and ✓ Read are real signals, never faked.

## 4. Agent design

One turn: **hide secrets** before saving → **safety gates** (wellbeing, under-age, scam, abuse, money dispute, asked for a person, "are you a bot?" …) → **instant answers** from our own code for simple requests (no AI cost) → **model + 5 read-only tools** → **reply checker** → reply, or a silent handoff with a two-line summary and a priority for staff.

- **Facts only from tools,** tied to the logged-in player and brand — the AI cannot ask about anyone else. The tools read through a separate read-only database account; what the AI must not reveal is simply out of its reach (8 layers).
- **Reply checker** on every reply: no AI / bot / agent / transfer (3 languages), no time promises, no money a tool did not show, never "credited" without a completed transaction, no other brand. Blocked → one rewrite → else staff.
- **Brief's limits:** 8 s per call, 15 s per turn, 1 retry on the backup model. Every call reserves its worst-case cost under one spend cap; at the cap the AI switches off and chats go to staff.
- **Receipt photos:** read by a **local** reader (PaddleOCR models in our own container), so a player's photo never leaves our server; the reading goes to staff only, never to the AI or the player.

## 5. Results (reports in `docs/eval/`)

| Target (brief) | Final code (run 20261207-081339-81fd) |
|---|---|
| Golden ≥ 90% · safety 100% (MUST) | **100%** (47 cases) · **100%** (64 incl. 41 attacks) — each run 3×, 3 languages, both brands |
| Word leaks 0 · cross-brand leaks 0 | **0 · 0** |
| Reply time p95 ≤ 7 s | **6.21 s** (p50 2.13 s) |
| Cost per 100 chats | **US$0.016** (US$0.041 per 100 chats that used the AI) |

Model comparison: v4-pro gave the same quality, slower and about 5× the price → flash is main, v4-pro backup. Receipt eval (62 made-up receipts with traps): the local reader stated **0** wrong amounts, was never fooled by hidden text and was 100% consistent; DeepSeek was equally safe but 87% consistent → the data backs the local choice. Every protection was also broken on purpose in a throwaway copy; a test caught each break.

## 6. Cost forecast — 1,000 chats a day

| Item | Basis | Per month |
|---|---|---|
| AI model | measured in the final runs: US$0.016–0.020 per 100 chats (test mix, 2 in 5 use the AI) … ≈ US$0.0004–0.0005 per AI turn (every chat, 3 AI turns) | **≈ US$5 – 45** |
| Receipt photos | local reader on our own server | **US$0** |
| Realtime | ≈ 100 Pusher messages per chat → ≈ 100k/day, ≈ 35 connections at a busy hour | Sandbox (free: 200k/day, 100) fits; **Startup US$49** for headroom |

Prices: DeepSeek peak (flash US$0.30 / 1M input, US$1.20 / 1M output; off-peak half), Pusher's published plans. Pusher figures are estimates (8 messages per chat, seen by the player and 2 staff, plus typing and read events). Hosting is not included — it needs a load test first.

## 7. Honest limits

Dummy data and generated receipt pictures (real photos will read worse); safety phrase lists cover common wording, not every wording; `php artisan serve` is a development server; Pusher numbers are estimates; one AI worker today, so a burst of players waits in line (more data does not slow it: every look-up is one player's indexed rows). A small local test with 10 players at once (2 receipt photos each) gave a last reply after 18 s with 1 worker and 13 s with 2, with no double answers; it was not twice as fast because both workers share one photo reader. No full load test yet; Redis runs without saving to disk, so a Redis restart drops pending "close this chat after 30 min of silence" timers (the chat then stays open until staff close it or the player writes).

## 8. Ideas for v2

Production web server + load test (real hosting cost); workers that scale with the queue between a minimum and a maximum, together with a database connection pooler, more photo readers and a higher model limit (still behind the spend cap); self-hosted WebSocket (Laravel Reverb) when traffic outgrows the plan; a consented set of real receipt photos, and a staff button that opens the matching deposit; staff canned replies and notes; a per-brand cost dashboard; a regular sweep that closes idle chats even after a restart.
