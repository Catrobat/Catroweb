import io
import os

import numpy as np
from flask import Flask, request, jsonify
from nudenet import NudeDetector
from PIL import Image, UnidentifiedImageError
from transformers import pipeline

from flatten import flatten

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 10 * 1024 * 1024  # 10 MB
classifier = pipeline("image-classification", model="Falconsai/nsfw_image_detection")

# Second opinion: NudeNet detects exposed body parts. The classifier alone scores drawn game and anime art as high
# as real nudity; the app flags an image only when both agree. It runs only from this classifier score on, so
# ordinary images cost nothing extra. 0.9 is the lowest threshold the app uses (avatars in production).
detector = NudeDetector(model_path=os.path.join(os.path.dirname(__file__), "640m.onnx"), inference_resolution=640)
CONFIRM_FLOOR = float(os.environ.get("NSFW_CONFIRM_FLOOR", "0.9"))
EXPOSED = {"FEMALE_BREAST_EXPOSED", "FEMALE_GENITALIA_EXPOSED", "MALE_GENITALIA_EXPOSED", "ANUS_EXPOSED", "BUTTOCKS_EXPOSED"}


def exposed_score(image):
    """Highest score of an "exposed" detection, 0 when there is none. NudeNet reads BGR arrays like cv2.imread."""
    detections = detector.detect(np.array(image)[:, :, ::-1].copy())
    return max((d["score"] for d in detections if d["class"] in EXPOSED), default=0.0)


@app.route("/health", methods=["GET"])
def health():
    return jsonify({"status": "ok"})


@app.route("/scan", methods=["POST"])
def scan():
    if not request.data:
        return jsonify({"error": "No image data provided"}), 400

    try:
        image = flatten(Image.open(io.BytesIO(request.data)))
    except (UnidentifiedImageError, OSError, ValueError):
        return jsonify({"error": "Invalid image data"}), 400

    results = classifier(image)

    # Find the "nsfw" and "normal" scores
    scores = {r["label"]: r["score"] for r in results}
    nsfw_score = scores.get("nsfw", 0.0)
    safe_score = scores.get("normal", 0.0)

    exposed = None  # null: the second model did not run (below the floor) or failed; the app then decides as before
    if nsfw_score >= CONFIRM_FLOOR:
        try:
            exposed = round(exposed_score(image), 4)
        except Exception:
            app.logger.exception("NudeNet failed")

    return jsonify(
        {
            "safe": nsfw_score < 0.5,
            "nsfw_score": round(nsfw_score, 4),
            "safe_score": round(safe_score, 4),
            "label": "nsfw" if nsfw_score >= 0.5 else "safe",
            "exposed_score": exposed,
        }
    )


if __name__ == "__main__":
    raise RuntimeError(
        "Do not run with Flask's built-in server in production. "
        "Start this app with gunicorn instead."
    )
