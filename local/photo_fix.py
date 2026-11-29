"""
photo_fix.py - an old photo made new (provider local_photo_fix; ai_runLocalModel in includes/ai_functions.php runs it), on
this server's graphics card; free, nothing leaves the server. In order:
  1. scratches, dust and tears found (Microsoft's old-photo scratch finder, "Bringing Old Photos Back to Life", MIT) and
     filled in (LaMa, Apache-2.0);
  2. fading lifted (levels and colour balance stretched, gently);
  3. optional: a black and white photo coloured (DDColor, Apache-2.0);
  4. made bigger and sharper (Real-ESRGAN x2 / x4, BSD-3);
  5. faces restored (CodeFormer, S-Lab licence: non-commercial use; faces found by OpenCV's YuNet, MIT).
Its Python: the picture tools' (AICORE_PICTURE_PYTHON; spandrel loads the models). The models in <models>/<model>:
  RealESRGAN_x2plus.pth, RealESRGAN_x4plus.pth, codeformer.pth, big-lama.pt, ddcolor/pytorch_model.bin,
  yunet/face_detection_yunet_2023mar.onnx, scratch/FT_Epoch_latest.pt and scratch/code (the finder's own code).

  python photo_fix.py <photo> <out json> --model photo-restore --models-dir <folder> --options <json file>

options: {"photo_out": where to write the .jpg, "colorize": false, "scale": 2 or 4, "scratches": true, "faces": true,
          "max_side": 4096 (the result's longest side at most)}
Writes JSON {"file", "width", "height", "faces", "scratches"} and prints one JSON line: {"count": <faces restored>}.
"""
import argparse
import json
import os
import sys

import cv2
import numpy as np
import torch
from PIL import Image, ImageOps

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import restore_common as rc
from progress_file import write as progress

SCRATCH_LOOK = 1024        # scratches are looked for with the photo this big (its longest side)
SCRATCH_SURE = 0.4         # the finder's own threshold
FILL_MAX = 1536            # scratches are filled in with the photo at most this big, then only the filled parts are put back

p = argparse.ArgumentParser()
p.add_argument("photo")
p.add_argument("out")
p.add_argument("--model", default="photo-restore")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
dest = opt.get("photo_out") or ""
if not dest:
    raise SystemExit("options need photo_out")
root = os.path.join(a.models_dir, a.model)
scale = 4 if int(opt.get("scale") or 2) >= 4 else 2
max_side = int(opt.get("max_side") or 4096)

img = np.array(ImageOps.exif_transpose(Image.open(a.photo)).convert("RGB"))
H, W = img.shape[:2]


def resized(im, longest):
    k = longest / max(im.shape[:2])
    return cv2.resize(im, (max(8, round(im.shape[1] * k)), max(8, round(im.shape[0] * k))), interpolation=cv2.INTER_AREA if k < 1 else cv2.INTER_CUBIC)


# 1. scratches: found on a grey copy, filled in by LaMa, only the filled parts put back at the photo's own size
scratched = 0.0
if opt.get("scratches", True):
    progress(a.progress, 5, "Scratches")
    sys.path.insert(0, os.path.join(root, "scratch", "code", "Global"))
    import types
    sync = types.ModuleType("detection_models.sync_batchnorm")      # the finder's code imports this for training on many cards only (not in its repository)
    sync.DataParallelWithCallback = lambda m: m
    sys.modules["detection_models.sync_batchnorm"] = sync
    from detection_models import networks
    finder = networks.UNet(in_channels=1, out_channels=1, depth=4, conv_num=2, wf=6, padding=True, batch_norm=True,
                           up_mode="upsample", with_tanh=False, sync_bn=True, antialiasing=True)
    finder.load_state_dict(torch.load(os.path.join(root, "scratch", "FT_Epoch_latest.pt"), map_location="cpu", weights_only=False)["model_state"])
    finder.to(rc.DEV).eval()
    look = resized(cv2.cvtColor(img, cv2.COLOR_RGB2GRAY)[..., None].repeat(3, 2), min(SCRATCH_LOOK, max(H, W)))[..., 0]
    lh, lw = (look.shape[0] // 16) * 16, (look.shape[1] // 16) * 16
    g = cv2.resize(look, (lw, lh), interpolation=cv2.INTER_AREA)
    with torch.inference_mode():
        x = (torch.from_numpy(g).float().to(rc.DEV)[None, None] / 255.0 - 0.5) / 0.5
        found = (torch.sigmoid(finder(x)) >= SCRATCH_SURE).float()[0, 0].cpu().numpy()
    del finder
    torch.cuda.empty_cache()
    scratched = float(found.mean())
    if scratched > 0:
        fill = resized(img, min(FILL_MAX, max(H, W)))
        fh, fw = fill.shape[:2]
        mask = cv2.resize(found, (fw, fh), interpolation=cv2.INTER_NEAREST)
        mask = cv2.dilate(mask, np.ones((5, 5), np.uint8))
        ph, pw = (-fh) % 8, (-fw) % 8
        lama = rc.load(os.path.join(root, "big-lama.pt"), half=False)
        with torch.inference_mode():
            t = rc.to_tensor(np.pad(fill, ((0, ph), (0, pw), (0, 0)), mode="reflect"), False)
            m = torch.from_numpy(np.pad(mask, ((0, ph), (0, pw)))).to(rc.DEV)[None, None].float()
            filled = rc.to_image(lama(t, m))[:fh, :fw]
        del lama
        torch.cuda.empty_cache()
        big_fill = cv2.resize(filled, (W, H), interpolation=cv2.INTER_CUBIC)
        big_mask = cv2.GaussianBlur(cv2.resize(mask, (W, H), interpolation=cv2.INTER_LINEAR), (5, 5), 0)[..., None]
        img = (img * (1 - big_mask) + big_fill * big_mask).astype(np.uint8)

progress(a.progress, 25, "Fading")
# 2. fading: the light stretched to full range (L of Lab), each colour's range evened a little (a faded colour cast)
lab = cv2.cvtColor(img, cv2.COLOR_RGB2LAB).astype(np.float32)
lo, hi = np.percentile(lab[..., 0], (0.5, 99.5))
if hi - lo > 20:
    lab[..., 0] = np.clip((lab[..., 0] - lo) * 255.0 / (hi - lo), 0, 255)
for c in (1, 2):           # the colour cast pulled halfway back toward neutral
    lab[..., c] = 128 + (lab[..., c] - 128) - (np.median(lab[..., c]) - 128) * 0.5
img = cv2.cvtColor(np.clip(lab, 0, 255).astype(np.uint8), cv2.COLOR_LAB2RGB)

# 3. colour (a grey copy coloured; the photo's own light kept, at its own size)
if opt.get("colorize"):
    progress(a.progress, 30, "Colour")
    dd = rc.load(os.path.join(root, "ddcolor", "pytorch_model.bin"), half=False)
    with torch.inference_mode():
        grey = torch.from_numpy(cv2.cvtColor(img, cv2.COLOR_RGB2GRAY)).float().to(rc.DEV)[None, None] / 255.0
        img = rc.to_image(dd(grey))
    del dd
    torch.cuda.empty_cache()

# 4. bigger and sharper: a photo already big is sharpened at its own size (made bigger, then back down)
progress(a.progress, 40, "Bigger")
up = rc.load(os.path.join(root, f"RealESRGAN_x{scale}plus.pth"))
big = rc.upscale(up, img if max(H, W) * 2 <= max_side else resized(img, max_side / scale))
del up
torch.cuda.empty_cache()
target = min(max_side, max(H, W) * scale) if max(H, W) * 2 <= max_side else min(max_side, max(H, W))
if max(big.shape[:2]) != target:
    big = resized(big, target)

# 5. faces
faces = 0
if opt.get("faces", True):
    progress(a.progress, 80, "Faces")
    f = rc.Faces(os.path.join(root, "yunet", "face_detection_yunet_2023mar.onnx"), os.path.join(root, "codeformer.pth"), float(opt.get("fidelity") or 0.7))
    big, faces = f.restore(big)

progress(a.progress, 98, "Saving")
os.makedirs(os.path.dirname(os.path.abspath(dest)), exist_ok=True)
Image.fromarray(big).save(dest, "JPEG", quality=94, subsampling=0)
json.dump({"file": dest, "width": big.shape[1], "height": big.shape[0], "faces": faces, "scratches": round(scratched, 4)}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"count": faces}))
