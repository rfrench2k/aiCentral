"""
picture_make.py - a picture from words, or a picture changed by words ("make it sunset", "take out the person on the
left") (provider local_picture; ai_runLocalModel in includes/ai_functions.php runs it). FLUX.2 [klein] 4B (Black Forest
Labs, Apache-2.0: one model both makes and edits) on this server's graphics card; free, nothing leaves the server. Its
Python: the picture tools' (AICORE_PICTURE_PYTHON; diffusers). The model in <models>/<model> (the Hugging Face layout of
black-forest-labs/FLUX.2-klein-4B). A 12 GB card: each part is moved onto the card only while it works (cpu offload).

  python picture_make.py <words file> <out json> --model flux.2-klein-4b --models-dir <folder> --options <json file>

options: {"picture_out": where to write the .png, "image": a picture to change (optional), "width" / "height" (a new
          picture; default 1024 x 1024; an edit keeps the picture's shape), "steps": 4, "seed": number}
Writes JSON {"file", "width", "height", "seed"} and prints one JSON line: {"count": 1}.
"""
import argparse
import json
import os
import random

import torch
from progress_file import write as progress
from PIL import Image, ImageOps

AREA = 1024 * 1024         # an edit is made at about this many pixels, in the picture's own shape

p = argparse.ArgumentParser()
p.add_argument("words")
p.add_argument("out")
p.add_argument("--model", default="flux.2-klein-4b")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
prompt = open(a.words, encoding="utf-8").read().strip()
dest = opt.get("picture_out") or ""
if not prompt or not dest:
    raise SystemExit("needs words and picture_out")
root = os.path.join(a.models_dir, a.model)
if not os.path.isfile(os.path.join(root, "model_index.json")):
    raise SystemExit("FLUX.2 klein is not downloaded yet")

progress(a.progress, 2, "Loading")
os.environ.setdefault("HF_HUB_OFFLINE", "1")          # everything is in the model's folder: never ask the Hub
from diffusers import Flux2KleinPipeline

pipe = Flux2KleinPipeline.from_pretrained(root, torch_dtype=torch.bfloat16)
pipe.enable_model_cpu_offload()
seed = int(opt.get("seed") or random.randint(1, 2**31 - 1))
args = {"prompt": prompt, "num_inference_steps": int(opt.get("steps") or 4), "generator": torch.Generator("cpu").manual_seed(seed)}
if opt.get("image"):
    src = ImageOps.exif_transpose(Image.open(opt["image"])).convert("RGB")
    k = (AREA / (src.width * src.height)) ** 0.5
    w, h = max(256, int(src.width * k) // 16 * 16), max(256, int(src.height * k) // 16 * 16)
    args["image"] = [src.resize((w, h), Image.LANCZOS)]
else:
    w, h = int(opt.get("width") or 1024) // 16 * 16, int(opt.get("height") or 1024) // 16 * 16
args.update(width=w, height=h)
steps = args["num_inference_steps"]
args["callback_on_step_end"] = lambda p, i, t, kw: (progress(a.progress, 20 + (i + 1) * 75 // steps, "Drawing"), kw)[1]
progress(a.progress, 15, "Drawing")
img = pipe(**args).images[0]
os.makedirs(os.path.dirname(os.path.abspath(dest)), exist_ok=True)
img.save(dest, "PNG")
json.dump({"file": dest, "width": img.width, "height": img.height, "seed": seed}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"count": 1}))
