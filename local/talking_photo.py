"""
talking_photo.py - a photo of a face that speaks a sound clip, lips and head moving with it (provider local_talking;
ai_runLocalModel in includes/ai_functions.php runs it). Ditto (Ant Group, Apache-2.0; its face parts come from
LivePortrait and InsightFace, free for non-commercial use) on this server's graphics card, its PyTorch models; free,
nothing leaves the server. Its Python: the picture tools' (AICORE_PICTURE_PYTHON; mediapipe, onnxruntime, librosa).
In <models>/<model>: code (Ditto's own code, github antgroup/ditto-talkinghead) and checkpoints (ditto_pytorch, ditto_cfg).

  python talking_photo.py <photo> <out json> --model ditto --models-dir <folder> --options <json file>

options: {"audio": the sound file it says, "video_out": where to write the .mp4, "max_seconds": 120}
Writes JSON {"file", "seconds"} and prints one JSON line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import sys
import tempfile
import types

import numpy as np

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from progress_file import write as progress

p = argparse.ArgumentParser()
p.add_argument("photo")
p.add_argument("out")
p.add_argument("--model", default="ditto")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
dest, audio = opt.get("video_out") or "", opt.get("audio") or ""
if not dest or not os.path.isfile(audio):
    raise SystemExit("options need video_out and audio")
root = os.path.join(a.models_dir, a.model)
photo, dest = os.path.abspath(a.photo), os.path.abspath(dest)

# the sound: at most max_seconds, as 16 kHz wav (what the model reads; the video keeps this sound)
work = tempfile.mkdtemp(prefix="talk")
wav = os.path.join(work, "said.wav")
subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", audio, "-t", str(float(opt.get("max_seconds") or 120)), "-ac", "1", "-ar", "16000", wav], check=True)

# Ditto blends the moving face back into the photo with a small C extension built on the fly (needs a C compiler):
# the same blend in numpy instead
blend = types.ModuleType("core.utils.blend")


def blend_images_cy(mask_warped, frame_warped, frame_rgb, result):
    m = mask_warped[..., None]
    np.copyto(result, np.clip(m * frame_warped + (1 - m) * frame_rgb, 0, 255).astype(np.uint8))


blend.blend_images_cy = blend_images_cy
sys.modules["core.utils.blend"] = blend

progress(a.progress, 5, "Loading")
import onnxruntime
onnxruntime.preload_dlls()
code = os.path.join(root, "code")
sys.path.insert(0, code)
os.chdir(code)
from stream_pipeline_offline import StreamSDK
import inference

sdk = StreamSDK(os.path.join(root, "checkpoints", "ditto_cfg", "v0.4_hubert_cfg_pytorch.pkl"), os.path.join(root, "checkpoints", "ditto_pytorch"))
os.makedirs(os.path.dirname(dest), exist_ok=True)
progress(a.progress, 20, "Moving")
inference.run(sdk, wav, photo, dest)
progress(a.progress, 98, "Saving")
for f in os.listdir(work):
    os.remove(os.path.join(work, f))
os.rmdir(work)
if not os.path.isfile(dest):
    raise SystemExit("the video could not be made")
length = float(subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", dest], capture_output=True, text=True).stdout.strip() or 0)
json.dump({"file": dest, "seconds": round(length, 1)}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": round(length, 1)}))
