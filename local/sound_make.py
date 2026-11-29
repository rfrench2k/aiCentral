"""
sound_make.py - a sound effect (provider local_sfx; ai_runLocalModel in includes/ai_functions.php runs it): from words
("thunder rolling far away"), or made to match a video (Foley: steps, doors, splashes where they are seen), with
optional words to steer it. Woosh (Sony AI; code MIT / Apache-2.0, weights CC-BY-NC 4.0: non-commercial use) on this
server's graphics card; free, nothing leaves the server. Its own Python (AI_SFX_PYTHON in config.php: the Woosh
folder's own); the models folder is the Woosh folder itself (its code and checkpoints/<model>).

  python sound_make.py <words file> <out json> --model Woosh-Flow|Woosh-VFlow-8s --models-dir <folder> --options <json file>

<words file>: what it should sound like (may be empty for a video). options: {"audio_out": where it goes (.wav, 48 kHz),
"seconds": length from words (1-10), "video": a video to make the sound for (the VFlow model; the whole video,
8 seconds at a time, joined smoothly), "seed": a number (optional)}. Writes JSON {"file", "seconds"} and prints one
JSON line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import tempfile

p = argparse.ArgumentParser()
p.add_argument("words")
p.add_argument("out")
p.add_argument("--model", required=True)
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
words = open(a.words, encoding="utf-8").read().strip()
dest, video = os.path.abspath(opt.get("audio_out") or "."), opt.get("video") or ""
if not opt.get("audio_out") or (not words and not video):
    raise SystemExit("options need audio_out, and words or a video")
video = os.path.abspath(video) if video else ""
out_json = os.path.abspath(a.out)
RATE, LATENT_RATE, WINDOW, FADE = 48000, 100, 8.0, 0.5      # the model's sound rate, its steps a second, the video model's window, the join between windows

os.environ.setdefault("HF_HOME", os.path.join(a.models_dir, "hf"))      # the text and video helpers it downloads once
os.chdir(a.models_dir)                                                  # the checkpoints are named from here
import numpy as np
import soundfile as sf
import torch
from woosh.components.base import LoadConfig
from woosh.inference.flowmatching_sampler import flowmatching_integrate

device = "cuda" if torch.cuda.is_available() else "cpu"
if opt.get("seed") is not None:
    torch.manual_seed(int(opt["seed"]))


def integrate(ldm, cond, frames):
    noise = torch.randn(1, 128, frames).to(device)
    x, _ = flowmatching_integrate(ldm, noise=noise, cond=cond, cfg=4.5, atol=1e-3, rtol=1e-3, return_steps=True, device=device, dtype=torch.float64)
    return ldm.autoencoder.inverse(x)[0].float().cpu().numpy()       # [channels, samples]


def probe(path):
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path], capture_output=True, text=True)
    return float(r.stdout.strip() or 0)


work = tempfile.mkdtemp(prefix="sfx")
try:
    with torch.inference_mode():
        if not video:
            from woosh.model.ldm import LatentDiffusionModel
            seconds = max(1.0, min(10.0, float(opt.get("seconds") or 5)))
            ldm = LatentDiffusionModel(LoadConfig(path="checkpoints/" + a.model)).eval().to(device)
            cond = ldm.get_cond({"audio": None, "description": [words]}, no_dropout=True, device=device)
            wave = integrate(ldm, cond, int(seconds * LATENT_RATE) + 1)[:, :int(seconds * RATE)]
        else:
            from woosh.model.video_kontext import VideoKontext
            from woosh.utils.video import SynchformerProcessor
            from woosh.utils.videoio import extract_video_frames
            seconds = probe(video)
            if seconds <= 0:
                raise SystemExit("could not read the video")
            ldm = VideoKontext(LoadConfig(path="checkpoints/" + a.model)).eval().to(device)
            sync = SynchformerProcessor(frame_rate=24).eval().to(device)
            # windows of WINDOW seconds, each overlapping the one before by about a second; the last one ends at the end
            starts, s = [], 0.0
            while True:
                starts.append(max(0.0, min(s, seconds - WINDOW)))
                if s + WINDOW >= seconds:
                    break
                s += WINDOW - 1.0
            total = int(round(seconds * RATE))
            mix, weight = None, np.zeros(total, dtype=np.float32)
            for n, start in enumerate(starts):
                part = os.path.join(work, "w%d.mp4" % n)          # this window as 24 fps, WINDOW long (a short video: its last picture held)
                subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", "%.3f" % start, "-i", video, "-t", "%.3f" % WINDOW, "-an",
                                "-vf", "fps=24,scale=-2:360,tpad=stop_mode=clone:stop_duration=%.1f" % WINDOW, "-t", "%.3f" % WINDOW,
                                "-c:v", "libx264", "-preset", "veryfast", "-crf", "23", part], check=True)
                frames, rate, _ = extract_video_frames(part, start_time=0, end_time=WINDOW)
                feats = sync(frames.to(device), rate)
                cond = ldm.get_cond({"audio": None, "description": [words], "synch_out": feats["synch_out"]}, no_dropout=True, device=device)
                w = integrate(ldm, cond, int(WINDOW * LATENT_RATE) + 1)
                a0 = int(round(start * RATE))
                w = w[:, :max(0, min(w.shape[1], total - a0))]
                env = np.ones(w.shape[1], dtype=np.float32)
                f = min(int(FADE * RATE), w.shape[1] // 2)
                if n > 0 and f:
                    env[:f] = np.linspace(0, 1, f, dtype=np.float32)
                if n < len(starts) - 1 and f:
                    env[-f:] = np.linspace(1, 0, f, dtype=np.float32)
                if mix is None:
                    mix = np.zeros((w.shape[0], total), dtype=np.float32)
                mix[:, a0:a0 + w.shape[1]] += w * env
                weight[a0:a0 + w.shape[1]] += env
                if a.progress:
                    open(a.progress, "w").write(str(round((n + 1) * 100 / len(starts))))
            wave = mix / np.maximum(weight, 1e-3)
    peak = float(np.abs(wave).max()) or 1.0
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    sf.write(dest, (wave / max(1.0, peak)).T, RATE, subtype="PCM_16")
finally:
    for f in os.listdir(work):
        os.remove(os.path.join(work, f))
    os.rmdir(work)
length = round(wave.shape[1] / RATE, 1)
json.dump({"file": dest, "seconds": length}, open(out_json, "w", encoding="utf-8"))
print(json.dumps({"seconds": length}))
