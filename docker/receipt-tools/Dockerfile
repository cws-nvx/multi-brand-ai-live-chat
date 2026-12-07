# Phase 6: developer-only tool that DRAWS the dummy test receipts
# (scripts/receipts/generate.py). Not part of the running app: the compose
# service uses the "tools" profile, so it never starts with `docker compose up`,
# and it runs with no network at all.
#
# Fonts: DejaVu (Latin, incl. a monospace font for ATM slips) and Noto Sans CJK
# (Chinese) - both free licences (Bitstream Vera / SIL OFL), from Debian.
FROM python:3.12-slim-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends fonts-dejavu-core fonts-noto-cjk \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN pip install --no-cache-dir --disable-pip-version-check pillow==13.0.0

RUN useradd --create-home --uid 10001 tools
USER tools
WORKDIR /work
