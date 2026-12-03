# Multi-brand AI Live Chat

One app, two brands (ACME and ORBIT). Players chat in English, Malay or Chinese
with each brand's persona; unsafe or unsure questions go quietly to staff.

> **Status:** phase 5 (eval) in progress — live chat with realtime (Pusher),
> staff inbox, the assistant (safety checks, instant answers from real data,
> DeepSeek with read-only tools, reply checker, quiet handoff to staff, spend
> cap) and the eval `php artisan chat:eval`.

## Eval (real AI calls — costs money, asks first)
```powershell
docker compose exec backend php artisan chat:eval --dry-run
docker compose exec backend php artisan chat:eval
```
`--dry-run` shows the cases, the expected cost and the time, and sends nothing.
`--model=deepseek-v4-pro` runs a model comparison (every brand answers with that model only,
usual models put back afterwards); `--compare=<run A>,<run B>` writes the side-by-side table.
The full run asks before sending, pauses at its own spend limit, and writes the
report to `docs/eval/`. The cases: `docs/golden-set.md`.

## Requirements
- Docker Desktop (running)
- Nothing else — PHP, Composer, Node and the databases all run in containers.

## Start (Windows PowerShell)
```powershell
powershell -ExecutionPolicy Bypass -File scripts\setup-env.ps1
docker compose up -d --build
docker compose exec backend php artisan migrate --seed
```
macOS / Linux: use `sh scripts/setup-env.sh` for the first step.
The first `up` also installs PHP and Node packages inside Docker (a few minutes once).
Demo data: 2 brands × 5 players + 2 staff — see `docs/seed-data.md`.

Then open:
- ACME player page: http://acme.localhost:3000
- ORBIT player page: http://orbit.localhost:3000
- Staff inbox: http://acme.localhost:3000/staff (and orbit…/staff)
- Backend health check: http://localhost:8000/up

(`*.localhost` addresses work in Chrome and Edge without any setup.)

## Tests
```powershell
docker compose run --rm backend php artisan test
docker compose run --rm --no-deps frontend npm test
```
Tests use a separate database, get empty API keys and cannot call the internet.

## Secrets
`scripts/setup-env` creates `.env` (never committed) with a random app key and
database password. Pusher and DeepSeek keys are added by hand in later phases.
