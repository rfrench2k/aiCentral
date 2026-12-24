"""
object_detect.py - local person / animal finding for AI Central (provider local_detect; ai_runLocalModel in
includes/ai_functions.php runs it). Finds people, dogs and cats in a video (a few frames spread over it) or in one
picture, with a YOLO object detector (Ultralytics, COCO classes) on this server's graphics card; free, nothing leaves
the server. Made for the house cameras' spotter (Our House monitors: skip a clip with nobody in it before an AI reads it).

  python object_detect.py <video or picture> <out json> --model <model code, e.g. yolo11m> --models-dir <folder>
                          --options <json file> [--progress <file>]

options: {"frames": 12, "min_score": 0.4, "classes": ["person", "dog", "cat"], "grid": [4, 3],
          "closeups": {"class": "person", "dir": "<folder>", "max": 100, "least": 340, "size": 320, "grid": [5, 5], "after": 10},
          "places": [{"name": "the fridge", "box": [x, y, w, h], "ref": "<picture>", "least": 5}]}
         frames = how many frames of a video, spread evenly; grid = a picture that is a sheet of frames (columns, rows):
         each tile is looked at on its own; closeups = also cut a square around each one of that class found (at least
         "least" pixels of the frame wide), "size" pixels each, numbered from 1 in time order, as sheets of "grid"
         (columns, rows) in "dir", and each one on its own (no number, "each"); more than "max" are thinned out evenly. places = parts of the frame (box: x, y, w, h
         as parts of "ref", the camera picture it was drawn on) where it matters how long someone stays. The camera's
         view can move (a pan-tilt camera, or bumped), so each clip is first matched to ref (SIFT features, a RANSAC
         homography) and the box carried over; too few matches = not measured (aligned false). A person is there when
         the middle of the bottom of their box (their feet, or where the counter hides them) is inside it; each frame
         counts for its whole second. A stay of "least" seconds or more is kept, and with closeups each second of it
         adds a close-up of the place itself joined with whoever stands there (its name on it), chosen before the
         people's close-ups (at most PLACE_MOST a place, all thinned evenly to "max" if more); and for closeups "after" seconds after each
         stay ends, the one who left is followed (from where they last stood, the nearest each second to where they
         were the second before) and shown in close-ups marked "after <name>" (at most AFTER_MOST a place, spread over
         its stays), also kept: what someone carries away from the place.
         A video with fewer than FRAMES_LEAST of its frames readable fails (exit 1): it is damaged, and a clip
         read that little would count too few. A few frames that cannot be read are left out.
out:     {"counts": {"person": <most seen in one frame>, "dog": ..., "cat": ...},
          "frames": [{"time": <sec>, "found": [[class, score, x, y, w, h], ...]}, ...],
          "closeups": {"files": [...], "times": [<sec of close-up 1>, ...], "each": [<close-up 1 on its own>, ...]},
          "places": [{"name": ..., "aligned": bool, "box": [x, y, w, h] in this clip, "longest": [start, end] or null,
                      "stays": [[<start sec>, <end sec>], ...]}, ...]}   x, y, w, h as parts of the frame (0-1)
Prints one JSON line: {"seconds": <video length>, "count": <frames looked at>}.
"""
import argparse
import json
import os
import sys

import cv2
import numpy as np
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

PLACE_GAP = 2.5     # seconds a person may be missed inside a stay (turned away, hidden by the door) before it ends
PLACE_MOST = 30     # close-ups of one place kept, spread evenly over its stays
PLACE_MATCH = 15    # the fewest matching points between a clip and a place's picture to trust where the place is now
FRAMES_LEAST = 0.5  # the share of a video's frames that must be readable; under it the clip is damaged (owner 2026-12-22: one unreadable frame of 110 no longer fails a clip)
AFTER_MOST = 8      # close-ups of the one who left a place, over all its stays, spread evenly

model = YOLO(os.path.join(a.models_dir, a.model, a.model + ".pt"))
ids = [i for i, n in model.names.items() if n in want]


def frames_of(path):
    """[(time, image)]: a video's frames spread evenly, a sheet's tiles, or the one picture."""
    img = cv2.imread(path) if os.path.splitext(path)[1].lower() in (".jpg", ".jpeg", ".png", ".webp", ".bmp") else None
    if img is not None:
        grid = opt.get("grid")
        if not grid:
            return [(0.0, img)], 0.0, 1
        cols, rows = int(grid[0]), int(grid[1])
        h, w = img.shape[:2]
        tw, th = w // cols, h // rows
        return [(0.0, img[r * th:(r + 1) * th, c * tw:(c + 1) * tw]) for r in range(rows) for c in range(cols)], 0.0, cols * rows
    cap = cv2.VideoCapture(path)
    total = int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0)
    fps = cap.get(cv2.CAP_PROP_FPS) or 25.0
    n = max(1, int(opt.get("frames", 12)))
    out = []
    prev = -1                         # the frame taken last: a retry never goes back to it or before
    for k in range(n):
        idx = int((k + 0.5) * total / n) if total else k
        # the frame count is the file's own estimate, a little high in some files: a frame past the real end is taken
        # from up to a second before it (after the one taken last); a frame that cannot be read there either is left
        # out (each frame carries its own time, so the rest are used as they are)
        for back in (0, int(fps / 2), int(fps)):
            at = idx - back
            if at <= prev:
                break
            cap.set(cv2.CAP_PROP_POS_FRAMES, at)
            ok, frame = cap.read()
            if ok:
                out.append((round(at / fps, 2), frame))
                prev = at
                break
    cap.release()
    if len(out) < max(1, n * FRAMES_LEAST):          # a damaged clip
        sys.exit(f"only {len(out)} of the {n} frames asked for could be read")
    return out, round(total / fps, 1) if total else 0.0, n


def closeup(img, x1, y1, x2, y2):
    """A square around a box, kept inside the frame."""
    h, w = img.shape[:2]
    side = int(min(max(close.get("least", 340), 1.15 * max(x2 - x1, y2 - y1)), h, w))
    x = int(min(max((x1 + x2 - side) / 2, 0), w - side))
    y = int(min(max((y1 + y2 - side) / 2, 0), h - side))
    size = int(close.get("size", 320))
    return cv2.resize(img[y:y + side, x:x + side], (size, size), interpolation=cv2.INTER_AREA if side > size else cv2.INTER_CUBIC)


def align_places(path):
    """Carries each place's box over to this clip's view (see places above): sets pl["now"] = [x, y, w, h] or None."""
    if not places:
        return
    cap = cv2.VideoCapture(path)
    total = int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0)
    shots = []
    for f in (0.1, 0.5, 0.9):                       # three moments: someone in front of the camera spoils one at most
        cap.set(cv2.CAP_PROP_POS_FRAMES, int(f * total))
        ok, img = cap.read()
        if ok:
            shots.append(img)
    cap.release()
    sift = cv2.SIFT_create(3000)
    prep = lambda img: cv2.createCLAHE(2.0, (8, 8)).apply(cv2.cvtColor(cv2.resize(img, (960, 540)), cv2.COLOR_BGR2GRAY))
    clip_feats = [sift.detectAndCompute(prep(img), None) for img in shots]
    for pl in places:
        pl["now"] = None
        ref = cv2.imread(pl.get("ref") or "")
        if ref is None:
            continue
        k1, d1 = sift.detectAndCompute(prep(ref), None)
        best = None
        for k2, d2 in clip_feats:
            if d1 is None or d2 is None or len(d2) < 2:
                continue
            good = [m[0] for m in cv2.BFMatcher().knnMatch(d1, d2, k=2) if len(m) == 2 and m[0].distance < 0.75 * m[1].distance]
            if len(good) < PLACE_MATCH:
                continue
            H, mask = cv2.findHomography(np.float32([k1[m.queryIdx].pt for m in good]), np.float32([k2[m.trainIdx].pt for m in good]), cv2.RANSAC, 5.0)
            if H is not None and int(mask.sum()) >= PLACE_MATCH and (best is None or int(mask.sum()) > best[0]):
                best = (int(mask.sum()), H)
        if best:
            x, y, w, h = pl["box"]
            q = cv2.perspectiveTransform((np.float32([[x, y], [x + w, y], [x + w, y + h], [x, y + h]]) * [960, 540]).reshape(-1, 1, 2), best[1]).reshape(-1, 2) / [960, 540]
            x1, y1 = max(0.0, float(q[:, 0].min())), max(0.0, float(q[:, 1].min()))
            x2, y2 = min(1.0, float(q[:, 0].max())), min(1.0, float(q[:, 1].max()))
            if x2 - x1 > 0.01 and y2 - y1 > 0.01:
                pl["now"] = [round(x1, 4), round(y1, 4), round(x2 - x1, 4), round(y2 - y1, 4)]


def place_view(img, box, name, people):
    """A place's part of the frame with a margin, joined with the boxes of the people standing there (people: [(x1, y1,
    x2, y2)] in pixels; the place box is where their feet are), whole (not cropped to a square: black bars), its name
    written on it."""
    h, w = img.shape[:2]
    x, y, bw, bh = box
    m = 0.2
    x1, y1 = int(max(0, (x - bw * m) * w)), int(max(0, (y - bh * m) * h))
    x2, y2 = int(min(w, (x + bw * (1 + m)) * w)), int(min(h, (y + bh * (1 + m)) * h))
    for px1, py1, px2, py2 in people:
        x1, y1, x2, y2 = min(x1, int(max(0, px1))), min(y1, int(max(0, py1))), max(x2, int(min(w, px2))), max(y2, int(min(h, py2)))
    part = img[y1:y2, x1:x2]
    size = int(close.get("size", 320))
    scale = size / max(part.shape[:2])
    part = cv2.resize(part, (max(1, int(part.shape[1] * scale)), max(1, int(part.shape[0] * scale))), interpolation=cv2.INTER_AREA if scale < 1 else cv2.INTER_CUBIC)
    out = np.zeros((size, size, 3), np.uint8)
    out[:part.shape[0], (size - part.shape[1]) // 2:(size - part.shape[1]) // 2 + part.shape[1]] = part
    for color, thick in (((0, 0, 0), 5), ((255, 255, 255), 2)):
        cv2.putText(out, name, (6, size - 12), cv2.FONT_HERSHEY_SIMPLEX, 0.7, color, thick, cv2.LINE_AA)
    return out


def marked(img, text):
    """A copy of a close-up with text written along its bottom."""
    out = img.copy()
    for color, thick in (((0, 0, 0), 5), ((255, 255, 255), 2)):
        cv2.putText(out, text, (6, out.shape[0] - 12), cv2.FONT_HERSHEY_SIMPLEX, 0.7, color, thick, cv2.LINE_AA)
    return out


def runs_of(times, step):
    """Runs of seconds someone was in a place (a miss of up to PLACE_GAP inside one), each frame counting for its own
    step (one second): [[start, end]]."""
    runs = []
    for t in times:
        if runs and t - runs[-1][1] <= PLACE_GAP + step:
            runs[-1][1] = round(t + step, 2)
        else:
            runs.append([t, round(t + step, 2)])
    return runs


def closeup_sheets(tiles, kept=()):
    """Writes the close-ups [(time, image)] as numbered sheets, in time order; kept = the places' close-ups, which come
    first: the people's fill what is left of "max", and the places' are thinned evenly over time only when they alone
    are more than "max"; each close-up also on its own, without its number (the pictures that prove what an event
    says). Returns {"files", "times", "each"}."""
    total = int(close.get("max", 100))
    kept = sorted(kept, key=lambda v: v[0])
    if len(kept) > total:
        kept = [kept[int(k * len(kept) / total)] for k in range(total)]
    most = max(0, total - len(kept))
    if len(tiles) > most:
        tiles = [tiles[int(k * len(tiles) / most)] for k in range(most)]
    tiles = sorted(list(tiles) + list(kept), key=lambda v: v[0])
    cols, rows = (int(v) for v in close.get("grid") or [5, 5])
    size = int(close.get("size", 320))
    files, each = [], []
    for n, (_, img) in enumerate(tiles):
        each.append(os.path.join(close["dir"], f"closeup-{n + 1}.jpg"))
        if not cv2.imwrite(each[-1], img, [cv2.IMWRITE_JPEG_QUALITY, 90]):
            raise RuntimeError("could not write " + each[-1])
    for s in range(0, len(tiles), cols * rows):
        part = tiles[s:s + cols * rows]
        sheet = np.zeros(((len(part) + cols - 1) // cols * size, cols * size, 3), np.uint8)
        for k, (_, img) in enumerate(part):
            r, c = divmod(k, cols)
            sheet[r * size:(r + 1) * size, c * size:(c + 1) * size] = img
            for color, thick in (((0, 0, 0), 5), ((255, 255, 255), 2)):
                cv2.putText(sheet, str(s + k + 1), (c * size + 6, r * size + 26), cv2.FONT_HERSHEY_SIMPLEX, 0.8, color, thick, cv2.LINE_AA)
        files.append(os.path.join(close["dir"], f"closeups-{len(files) + 1}.jpg"))
        if not cv2.imwrite(files[-1], sheet, [cv2.IMWRITE_JPEG_QUALITY, 90]):
            raise RuntimeError("could not write " + files[-1])
    return {"files": files, "times": [t for t, _ in tiles], "each": each}


close = opt.get("closeups")
places = opt.get("places") or []
after_secs = float(close.get("after") or 0) if close else 0.0   # for how long after a stay the one who left is shown
tiles = []
at_place = [[] for _ in places]       # per place: [(time, its view or None, [feet (x, y) of each one there])] for each frame someone was there
people = []                           # the people's close-ups [(time, image, feet x, feet y)], for what they carry away from a place
if places and not os.path.splitext(a.media)[1].lower() in (".jpg", ".jpeg", ".png", ".webp", ".bmp"):
    align_places(a.media)
pictures, length, asked = frames_of(a.media)   # asked: how many frames were asked for (a few may be left out)
counts = {n: 0 for n in want}
frames = []
for i, (t, img) in enumerate(pictures):
    h, w = img.shape[:2]
    r = model.predict(img, conf=min_score, classes=ids, verbose=False)[0]
    found, here, persons = [], {n: 0 for n in want}, []
    for b in r.boxes:
        name = model.names[int(b.cls)]
        x1, y1, x2, y2 = (float(v) for v in b.xyxy[0])
        found.append([name, round(float(b.conf), 3), round(x1 / w, 4), round(y1 / h, 4), round((x2 - x1) / w, 4), round((y2 - y1) / h, 4)])
        here[name] += 1
        if close and name == close.get("class", "person"):
            tiles.append((t, closeup(img, x1, y1, x2, y2)))
            if places and name == "person":
                people.append((t, tiles[-1][1], (x1 + x2) / 2 / w, y2 / h))
        if name == "person":
            persons.append((x1, y1, x2, y2))
    for k, pl in enumerate(places):
        if not pl.get("now"):
            continue
        px, py, pw, ph = pl["now"]
        there = [p for p in persons if px <= (p[0] + p[2]) / 2 / w <= px + pw and py <= p[3] / h <= py + ph]
        if there:
            at_place[k].append((t, place_view(img, pl["now"], pl["name"], there) if close else None, [((p[0] + p[2]) / 2 / w, p[3] / h) for p in there]))
    for n in want:
        counts[n] = max(counts[n], here[n])
    frames.append({"time": t, "found": found})
    if a.progress:
        open(a.progress, "w").write(str(int(100 * (i + 1) / len(pictures))))

place_out, kept = [], []
step = length / asked if length else 1.0     # the time between frames as asked for, also when a few could not be read
seen_at = {}                          # time => the people's close-ups then [(image, feet x, feet y)]
for t, v, fx, fy in people:
    seen_at.setdefault(t, []).append((v, fx, fy))
for k, pl in enumerate(places):
    runs = runs_of([t for t, _, _ in at_place[k]], step)
    stays = [r for r in runs if round(r[1] - r[0]) >= float(pl.get("least", 5))]   # in whole seconds, as the AI is told them
    longest = max(runs, key=lambda r: r[1] - r[0]) if runs else None
    place_out.append({"name": pl["name"], "aligned": bool(pl.get("now")), "box": pl.get("now"), "longest": longest, "stays": stays})
    views = [(t, v) for t, v, _ in at_place[k] if v is not None and any(s0 <= t <= s1 for s0, s1 in stays)]
    if len(views) > PLACE_MOST:
        views = [views[int(j * len(views) / PLACE_MOST)] for j in range(PLACE_MOST)]
    kept += views
    after = []
    for s0, s1 in stays:
        # the one who left: from where they stood last in the stay (of several there, the nearest the middle of the
        # place), then each second the one nearest to where they were the second before
        last = [feet for t, _, feet in at_place[k] if s0 <= t <= s1]
        if not last or after_secs <= 0:
            continue
        cx, cy = pl["now"][0] + pl["now"][2] / 2, pl["now"][1] + pl["now"][3] / 2
        prev = min(last[-1], key=lambda f: (f[0] - cx) ** 2 + (f[1] - cy) ** 2)
        for t in sorted(seen_at):
            if s1 - step < t <= s1 + after_secs:
                v, fx, fy = min(seen_at[t], key=lambda p: (p[1] - prev[0]) ** 2 + (p[2] - prev[1]) ** 2)
                after.append((t, v))
                prev = (fx, fy)
    if len(after) > AFTER_MOST:
        after = [after[int(j * len(after) / AFTER_MOST)] for j in range(AFTER_MOST)]
    kept += [(t, marked(v, "after " + pl["name"])) for t, v in after]
    shown = {id(v) for _, v in after}
    tiles = [(t, v) for t, v in tiles if id(v) not in shown]      # shown marked, not twice
out = {"counts": counts, "frames": frames}
if close:
    out["closeups"] = closeup_sheets(tiles, kept)
if places:
    out["places"] = place_out
json.dump(out, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": length, "count": len(frames)}))
