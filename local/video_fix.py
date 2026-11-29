"""
video_fix.py - an old home video made better (provider local_video_fix; ai_runLocalModel in includes/ai_functions.php
runs it): a MiniDV / VHS / camcorder transfer, on this server's graphics card; free, nothing leaves the server.
  ffmpeg (first): deinterlaced (bwdif), square pixels, optionally steadied (vidstab, two passes), noise cleaned (hqdn3d);
  then each frame made sharper and bigger (Real-ESRGAN general x4v3, BSD-3; the result is brought to 2x), optionally the
  motion smoothed (RIFE, MIT: a new frame between every two, so twice the frames a second); the sound kept as it was.
Its Python: the picture tools' (AICORE_PICTURE_PYTHON). The models in <models>/<model>: realesr-general-x4v3.pth,
rife/flownet.safetensors + rife/interpolation_model.py.

  python video_fix.py <video> <out json> --model video-restore --models-dir <folder> --options <json file> [--progress <file>]

options: {"video_out": where to write the .mp4, "start": seconds (optional), "end": seconds (optional), "steady": true,
          "smooth": false, "scale": 2 (1 = cleaned only, the same size), "max_height": 1440}
Writes JSON {"file", "seconds", "width", "height", "fps"} and prints one JSON line: {"seconds": <length>}.
--progress: a file the share done (0-100) is written to as it goes.
"""
import argparse
import json
import os
import subprocess
import sys
import tempfile

import cv2
import numpy as np
import torch
import torch.nn.functional as F

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import restore_common as rc
from progress_file import write as progress

p = argparse.ArgumentParser()
p.add_argument("video")
p.add_argument("out")
p.add_argument("--model", default="video-restore")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
dest = opt.get("video_out") or ""
if not dest:
    raise SystemExit("options need video_out")
root = os.path.join(a.models_dir, a.model)
src = os.path.abspath(a.video)


def probe(path):
    r = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "v:0", "-show_entries",
                        "stream=width,height,r_frame_rate,field_order,sample_aspect_ratio:format=duration", "-of", "json", path], capture_output=True, text=True)
    d = json.loads(r.stdout or "{}")
    s = (d.get("streams") or [{}])[0]
    n, dd = (s.get("r_frame_rate") or "30/1").split("/")
    return s, float(n) / float(dd or 1), float((d.get("format") or {}).get("duration") or 0)


info, fps, total = probe(src)
start = max(0.0, float(opt.get("start") or 0))
end = min(total, float(opt.get("end") or total)) if total else float(opt.get("end") or 0)
seconds = max(0.1, (end or total) - start)
cut = ["-ss", f"{start:.3f}"] + (["-t", f"{seconds:.3f}"] if end else [])
interlaced = (info.get("field_order") or "progressive") not in ("progressive", "unknown") or int(info.get("height") or 0) <= 576
chain = (["bwdif=mode=send_frame:deint=all"] if interlaced else []) + ["scale=trunc(iw*sar/2)*2:ih:flags=lanczos", "setsar=1"]
work = tempfile.mkdtemp(prefix="vfix")

if opt.get("steady", True):          # pass 1: how the camera shook, written next to the work (a relative name: no Windows drive in the filter)
    progress(a.progress, 1, "Steadying")
    subprocess.run(["ffmpeg", "-v", "error", "-y"] + cut + ["-i", src, "-vf", ",".join(chain + ["vidstabdetect=shakiness=6:accuracy=12:result=shake.trf"]), "-f", "null", "-"],
                   cwd=work, check=True)
    chain += ["vidstabtransform=input=shake.trf:smoothing=20:zoom=1:optzoom=0", "unsharp=5:5:0.4:3:3:0"]
chain += ["hqdn3d=2:1.5:4:4"]

# the cleaned frames' size (the filters keep the height; square pixels may change the width)
sar = info.get("sample_aspect_ratio") or "1:1"
sn, sd = (int(x) for x in sar.split(":")) if ":" in sar and "0" not in sar.split(":") else (1, 1)
w0, h0 = int(int(info["width"]) * sn / sd) // 2 * 2, int(info["height"])
scale = 1 if int(opt.get("scale") if opt.get("scale") is not None else 2) <= 1 else 2
max_h = int(opt.get("max_height") or 1440)
out_h = min(h0 * scale, max(h0, max_h)) // 2 * 2
out_w = round(w0 * out_h / h0) // 2 * 2
smooth = bool(opt.get("smooth"))
out_fps = fps * 2 if smooth else fps

reader = subprocess.Popen(["ffmpeg", "-v", "error"] + cut + ["-i", src, "-vf", ",".join(chain), "-f", "rawvideo", "-pix_fmt", "rgb24", "-"],
                          cwd=work, stdout=subprocess.PIPE, stdin=subprocess.DEVNULL)
os.makedirs(os.path.dirname(os.path.abspath(dest)), exist_ok=True)
writer = subprocess.Popen(["ffmpeg", "-v", "error", "-y", "-f", "rawvideo", "-pix_fmt", "rgb24", "-s", f"{out_w}x{out_h}", "-r", f"{out_fps:.5f}", "-i", "-"]
                          + cut + ["-i", src, "-map", "0:v", "-map", "1:a?", "-c:v", "libx264", "-preset", "medium", "-crf", "18", "-pix_fmt", "yuv420p",
                                   "-c:a", "aac", "-b:a", "192k", "-shortest", "-movflags", "+faststart", dest], stdin=subprocess.PIPE)

up = rc.load(os.path.join(root, "realesr-general-x4v3.pth")) if scale > 1 else None
rife = None
if smooth:
    sys.path.insert(0, os.path.join(root, "rife"))
    from safetensors.torch import load_file
    from interpolation_model import IFNet
    rife = IFNet()
    rife.load_state_dict(load_file(os.path.join(root, "rife", "flownet.safetensors")))
    rife.to(rc.DEV).half().eval()


@torch.inference_mode()
def between(f0, f1):
    """The frame halfway between two (RIFE; sizes padded to 32)."""
    t = torch.cat([rc.to_tensor(f0, True), rc.to_tensor(f1, True)], 1)
    h, w = f0.shape[:2]
    t = F.pad(t, (0, (-w) % 32, 0, (-h) % 32), mode="replicate")
    return rc.to_image(rife(t)[:, :, :h, :w])


def send(frame):
    if up is not None:
        frame = rc.upscale(up, frame, tile=1024)
    if frame.shape[0] != out_h or frame.shape[1] != out_w:
        frame = cv2.resize(frame, (out_w, out_h), interpolation=cv2.INTER_AREA)
    writer.stdin.write(frame.tobytes())


size = w0 * h0 * 3
expected, done, prev = max(1, int(seconds * fps)), 0, None
while True:
    buf = reader.stdout.read(size)
    if len(buf) < size:
        break
    frame = np.frombuffer(buf, np.uint8).reshape(h0, w0, 3)
    if prev is not None:
        send(prev)
        if rife is not None:
            send(between(prev, frame))
    prev = frame
    done += 1
    if done % 25 == 0:
        progress(a.progress, 5 + min(94, done * 94 // expected), "Frames")
if prev is not None:
    send(prev)
    if rife is not None:
        send(prev)              # the last frame twice, so the length stays the same
reader.wait()
writer.stdin.close()
writer.wait()
for f in os.listdir(work):
    os.remove(os.path.join(work, f))
os.rmdir(work)
if writer.returncode != 0 or not os.path.isfile(dest) or not done:
    raise SystemExit("the video could not be made")
_, _, length = probe(dest)
json.dump({"file": dest, "seconds": round(length, 1), "width": out_w, "height": out_h, "fps": round(out_fps, 3)}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": round(length, 1)}))
