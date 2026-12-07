# Multi-brand AI Live Chat

One app, two brands (ACME and ORBIT). Players chat in English, Malay or Chinese
with each brand's persona (Aina / Daniel); an AI answers from the player's own
data, and unsafe or unsure questions go quietly to staff, who reply live.

**Read first:** `docs/design-note.md` (2 pages: architecture, choices, results,
cost forecast, limits, v2).

## Requirements
- Docker Desktop (running)
- Nothing else — PHP, Composer, Node and the databases all run in containers.

## Start (Windows PowerShell) — 3 commands
```powershell
powershell -ExecutionPolicy Bypass -File scripts\setup-env.ps1
docker compose up -d --build
docker compose exec backend php artisan migrate --seed
```
macOS / Linux: use `sh scripts/setup-env.sh` for the first step.
The first `up` builds the images and installs PHP and Node packages inside Docker
(several minutes once; the local receipt reader image alone is about 850 MB).
Demo data: 2 brands × 5 players + 2 staff each — see `docs/seed-data.md`.

Then open:
- ACME player page: http://acme.localhost:3000
- ORBIT player page: http://orbit.localhost:3000
- Staff inbox: http://acme.localhost:3000/staff (and orbit…/staff)
- Backend health check: http://localhost:8000/up

(`*.localhost` addresses work in Chrome and Edge without any setup.)

## Keys (optional, added by you)
`scripts/setup-env` creates `.env` (never committed) with a random app key and
database password. To switch on the live parts, add your own keys to `.env`, then
run `docker compose up -d` again:
- **Pusher** (free Sandbox app): `PUSHER_APP_ID`, `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`,
  `PUSHER_APP_CLUSTER`, and `BROADCAST_CONNECTION=pusher` → messages, typing and ✓ Read live.
- **DeepSeek**: `DEEPSEEK_API_KEY` and a spend cap `AI_SPEND_CAP_USD` (e.g. `2`) → AI answers.

Without keys the app still runs: instant answers, safety checks and the staff
inbox work; AI turns go quietly to staff. Check the AI setup without any call:
`docker compose exec backend php artisan agent:status`.

## Eval (real AI calls — costs money, always asks first)
```powershell
docker compose exec backend php artisan chat:eval --dry-run
docker compose exec backend php artisan chat:eval
docker compose exec backend php artisan chat:eval --set=receipts --dry-run
```
- `chat:eval` — 47 golden + 41 attack cases, each 3×, as real chats; prints pass rate,
  handoffs, leaks, p50/p95, tokens and cost per brand; report in `docs/eval/`.
- `--set=receipts` — the receipt-photo eval: our local reader vs DeepSeek on 62 made-up
  receipts (`--parts=A,C` = the free parts only).
- `--dry-run` shows the plan and the expected cost and sends nothing. A run pauses at its
  own spend limit (`--max-spend`) and never runs into the global cap.

The cases: `docs/golden-set.md`.

## Tests
```powershell
docker compose run --rm backend php artisan test
docker compose run --rm --no-deps frontend npm test
```
Tests use a separate database, get empty API keys and cannot call the internet.

## Documentation
- `docs/design-note.md` — the 2-page design note
- `docs/eval/` — eval reports (start with `docs/eval/README.md`)
- Dummy receipts are generated with `docker compose --profile tools run --rm receipt-tools`.
