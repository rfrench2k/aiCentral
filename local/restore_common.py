"""
restore_common.py - shared by the picture runners (photo_fix.py, video_fix.py): load an image model (spandrel: Real-ESRGAN,
CodeFormer, DDColor, LaMa ...), run it on a picture in tiles (any size, little memory), find faces (OpenCV YuNet) and
restore each one (CodeFormer) back into the picture. Pictures are numpy RGB uint8 (H, W, 3).
"""
import cv2
import numpy as np
import torch
import spandrel
import spandrel_extra_arches

spandrel_extra_arches.install()           # CodeFormer, DDColor (their licenses: non-commercial / Apache-2.0)
DEV = "cuda" if torch.cuda.is_available() else "cpu"
# where the eyes, nose and mouth corners sit in a 512 x 512 face (FFHQ; the face restorers are trained on it)
FFHQ_512 = np.array([[192.98138, 239.94708], [318.90277, 240.1936], [256.63416, 314.01935], [201.26117, 371.41043], [313.08905, 371.15118]], np.float32)
# how much of a restored 512 face goes back into the photo: an oval around the face, fading out softly (no box edge)
FACE_MASK = cv2.GaussianBlur(cv2.ellipse(np.zeros((512, 512), np.float32), (256, 290), (170, 205), 0, 0, 360, 1.0, -1), (0, 0), 24)


def load(path, half=True):
    """A model file as a spandrel descriptor on the graphics card (half precision when the model allows it)."""
    m = spandrel.ModelLoader(device=DEV).load_from_file(path)
    m.eval()
    if half and DEV == "cuda" and m.supports_half:
        m.half()
    return m


def to_tensor(img, half):
    t = torch.from_numpy(np.ascontiguousarray(img)).to(DEV).permute(2, 0, 1).unsqueeze(0).float() / 255.0
    return t.half() if half else t


def to_image(t):
    return (t.squeeze(0).float().clamp(0, 1).permute(1, 2, 0).cpu().numpy() * 255.0 + 0.5).astype(np.uint8)


@torch.inference_mode()
def upscale(model, img, tile=512, pad=16):
    """img made model.scale times bigger, tile by tile (each with a margin, so no seams)."""
    s, half = model.scale, next(model.model.parameters()).dtype == torch.float16
    h, w = img.shape[:2]
    out = np.zeros((h * s, w * s, 3), np.uint8)
    for y in range(0, h, tile):
        for x in range(0, w, tile):
            y0, x0, y1, x1 = max(0, y - pad), max(0, x - pad), min(h, y + tile + pad), min(w, x + tile + pad)
            r = to_image(model(to_tensor(img[y0:y1, x0:x1], half)))
            ty, tx = min(tile, h - y), min(tile, w - x)
            out[y * s:(y + ty) * s, x * s:(x + tx) * s] = r[(y - y0) * s:(y - y0 + ty) * s, (x - x0) * s:(x - x0 + tx) * s]
    return out


class Faces:
    """Faces found (YuNet) and restored (CodeFormer; fidelity 0 = most made up, 1 = closest to the photo)."""

    def __init__(self, yunet_path, codeformer_path, fidelity=0.7, min_score=0.7):
        self.det = cv2.FaceDetectorYN.create(yunet_path, "", (320, 320), min_score, 0.3, 50)
        self.cf = load(codeformer_path, half=False)
        self.fidelity = fidelity

    def find(self, img, look=1600):
        """[(5 x 2 points of eyes, nose, mouth corners, face width)] in img's pixels."""
        k = min(1.0, look / max(img.shape[:2]))
        small = cv2.resize(img, None, fx=k, fy=k, interpolation=cv2.INTER_AREA) if k < 1 else img
        self.det.setInputSize((small.shape[1], small.shape[0]))
        _, found = self.det.detect(cv2.cvtColor(small, cv2.COLOR_RGB2BGR))
        return [(f[4:14].reshape(5, 2) / k, f[2] / k) for f in (found if found is not None else [])]

    @torch.inference_mode()
    def restore(self, img, min_width=24):
        """img with every face (at least min_width pixels wide) restored; returns (picture, faces restored)."""
        out, n = img.astype(np.float32), 0
        h, w = img.shape[:2]
        for pts, fw in self.find(img):
            if fw < min_width:
                continue
            M = cv2.estimateAffinePartial2D(pts.astype(np.float32), FFHQ_512, method=cv2.LMEDS)[0]
            if M is None:
                continue
            face = cv2.warpAffine(img, M, (512, 512), flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_REFLECT)
            t = to_tensor(face, False) * 2 - 1
            fixed = to_image((self.cf.model(t, weight=self.fidelity)[0] + 1) / 2)
            inv = cv2.invertAffineTransform(M)
            back = cv2.warpAffine(fixed, inv, (w, h), flags=cv2.INTER_LANCZOS4)
            mask = cv2.warpAffine(FACE_MASK, inv, (w, h))[..., None]
            out = out * (1 - mask) + back.astype(np.float32) * mask
            n += 1
        return np.clip(out, 0, 255).astype(np.uint8), n
