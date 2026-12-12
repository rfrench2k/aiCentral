"""
object_detect.py - local person / animal finding for AI Central (provider local_detect; ai_runLocalModel in
includes/ai_functions.php runs it). Finds people, dogs and cats in a video (a few frames spread over it) or in one
picture, with a YOLO object detector (Ultralytics, COCO classes) on this server's graphics card; free, nothing leaves
the server. Made for the house cameras' spotter (Our House monitors: skip a clip with nobody in it before an AI reads it).

  python object_detect.py <video or picture> <out json> --model <model code, e.g. yolo11m> --models-dir <folder>
                          --options <json file> [--progress <file>]

options: {"frames": 12, "min_score": 0.4, "classes": ["person", "dog", "cat"], "grid": [4, 3]}
         frames = how many frames of a video, spread evenly; grid = a picture that is a sheet of frames (columns, rows):
         each tile is looked at on its own.
out:     {"counts": {"person": <most seen in one frame>, "dog": ..., "cat": ...},
          "frames": [{"time": <sec>, "found": [[class, score, x, y, w, h], ...]}, ...]}   x, y, w, h as parts of the frame (0-1)
Prints one JSON line: {"seconds": <video length>, "count": <frames looked at>}.
"""
import argparse
import json
import os

import cv2
from ultralytics import YOLO

p = argparse.ArgumentParser()
p.add_argument("media")
p.add_argument("out")
p.add_argument("--model", required=True)
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
want = list(opt.get("classes") or ["person", "dog", "cat"])
min_score = float(opt.get("min_score", 0.4))

model = YOLO(os.path.join(a.models_dir, a.model, a.model + ".pt"))
ids = [i for i, n in model.names.items() if n in want]


def frames_of(path):
    """[(time, image)]: a video's frames spread evenly, a sheet's tiles, or the one picture."""
    img = cv2.imread(path) if os.path.splitext(path)[1].lower() in (".jpg", ".jpeg", ".png", ".webp", ".bmp") else None
    if img is not None:
        grid = opt.get("grid")
        if not grid:
            return [(0.0, img)], 0.0
        cols, rows = int(grid[0]), int(grid[1])
        h, w = img.shape[:2]
        tw, th = w // cols, h // rows
        return [(0.0, img[r * th:(r + 1) * th, c * tw:(c + 1) * tw]) for r in range(rows) for c in range(cols)], 0.0
    cap = cv2.VideoCapture(path)
    total = int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0)
    fps = cap.get(cv2.CAP_PROP_FPS) or 25.0
    n = max(1, int(opt.get("frames", 12)))
    out = []
    for k in range(n):
        idx = int((k + 0.5) * total / n) if total else k
        cap.set(cv2.CAP_PROP_POS_FRAMES, idx)
        ok, frame = cap.read()
        if ok:
            out.append((round(idx / fps, 2), frame))
    cap.release()
    return out, round(total / fps, 1) if total else 0.0


pictures, length = frames_of(a.media)
counts = {n: 0 for n in want}
frames = []
for i, (t, img) in enumerate(pictures):
    h, w = img.shape[:2]
    r = model.predict(img, conf=min_score, classes=ids, verbose=False)[0]
    found, here = [], {n: 0 for n in want}
    for b in r.boxes:
        name = model.names[int(b.cls)]
        x1, y1, x2, y2 = (float(v) for v in b.xyxy[0])
        found.append([name, round(float(b.conf), 3), round(x1 / w, 4), round(y1 / h, 4), round((x2 - x1) / w, 4), round((y2 - y1) / h, 4)])
        here[name] += 1
    for n in want:
        counts[n] = max(counts[n], here[n])
    frames.append({"time": t, "found": found})
    if a.progress:
        open(a.progress, "w").write(str(int(100 * (i + 1) / len(pictures))))

json.dump({"counts": counts, "frames": frames}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": length, "count": len(frames)}))
