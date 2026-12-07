# Phase 6: the LOCAL receipt reader (P6-01, user 2026-12-03: no outside AI
# may read private data - receipts never leave our server).
#
# RapidOCR runs PaddleOCR's text-reading models (detection + recognition,
# Chinese + English letters, which also covers Malay) through ONNX Runtime on
# the CPU: no graphics card, no key, no account, no internet after the build.
# The model files ship inside the pinned Python package, and the build reads
# a test line once, so a broken or missing model fails the BUILD, not a chat.
#
# Licences: rapidocr-onnxruntime Apache-2.0, onnxruntime MIT.
FROM python:3.12-slim-bookworm

# OpenCV (used by RapidOCR) needs these two system libraries.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libgl1 libglib2.0-0 \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN useradd --create-home --uid 10001 ocr
WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir --disable-pip-version-check -r requirements.txt

COPY server.py .
# Fail the build if the reading models are not inside the image.
RUN python server.py --self-test

USER ocr
EXPOSE 8090
CMD ["python", "server.py"]
