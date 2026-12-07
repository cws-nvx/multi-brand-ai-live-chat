"""
Local receipt reader (phase 6). A tiny HTTP service on the INTERNAL Docker
network only (no port is published to the host or the internet).

  POST /read   body = image bytes (JPEG / PNG / WebP, max 6 MB)
               -> {"lines": [{"text", "confidence", "box"}], "ms"}
  GET  /health -> {"ok": true}

Privacy: the image and the text read from it are never written to disk or to
the log - only sizes and timings. Our backend is the only caller.
"""
import json
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from rapidocr_onnxruntime import RapidOCR

MAX_BYTES = 6 * 1024 * 1024
ENGINE = RapidOCR()


def read_image(data: bytes) -> list:
    result, _elapsed = ENGINE(data)
    lines = []
    for box, text, confidence in result or []:
        lines.append({
            "text": str(text),
            "confidence": round(float(confidence), 4),
            "box": [[round(float(x), 1), round(float(y), 1)] for x, y in box],
        })
    return lines


class Handler(BaseHTTPRequestHandler):
    server_version = "receipt-reader"

    def _send(self, status: int, payload: dict) -> None:
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):  # noqa: N802
        if self.path == "/health":
            self._send(200, {"ok": True})
        else:
            self._send(404, {"error": "not found"})

    def do_POST(self):  # noqa: N802
        if self.path != "/read":
            self._send(404, {"error": "not found"})
            return
        length = int(self.headers.get("Content-Length") or 0)
        if length <= 0 or length > MAX_BYTES:
            self._send(413, {"error": "image missing or too large"})
            return
        data = self.rfile.read(length)
        started = time.monotonic()
        try:
            lines = read_image(data)
        except Exception as exc:  # never echo the image or its text
            self._send(422, {"error": "could not read the image", "kind": type(exc).__name__})
            return
        self._send(200, {"lines": lines, "ms": int((time.monotonic() - started) * 1000)})

    def log_message(self, fmt, *args):
        # Sizes and timings only - never content.
        sys.stderr.write("%s %s\n" % (self.command, self.path))


def self_test() -> None:
    """Build-time check: the models are inside the image and can read text."""
    import numpy as np
    import cv2

    canvas = np.full((80, 420, 3), 255, dtype=np.uint8)
    cv2.putText(canvas, "AMOUNT RM 200.00", (10, 52), cv2.FONT_HERSHEY_SIMPLEX, 1.1, (0, 0, 0), 2)
    ok, png = cv2.imencode(".png", canvas)
    lines = read_image(png.tobytes())
    text = " ".join(line["text"] for line in lines)
    if "200" not in text:
        raise SystemExit("self-test failed: could not read the test line (got: %r)" % text)
    print("self-test ok: %r" % text)


if __name__ == "__main__":
    if "--self-test" in sys.argv:
        self_test()
        sys.exit(0)
    ThreadingHTTPServer(("0.0.0.0", 8090), Handler).serve_forever()
