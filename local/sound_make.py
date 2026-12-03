"""
sound_make.py - a sound effect (provider local_sfx; ai_runLocalModel in includes/ai_functions.php runs it): from words
("thunder rolling far away"), or made to match a video (Foley: steps, doors, splashes where they are seen), with
optional words to steer it. Woosh (Sony AI; code MIT / Apache-2.0, weights CC-BY-NC 4.0: non-commercial use) on this
server's graphics card; free, nothing leaves the server. Its own Python (AI_SFX_PYTHON in config.php: the Woosh
folder's own); the models folder is the Woosh folder itself (its code and checkpoints/<model>).

On demand, like voice_clone.py (the one service pattern: local_service.py), so the model loads once for many sounds in
a row (owner 2026-11-29: "it NEEDS to be loaded and a person needs to be able to use it multiple times in a row"):
  python sound_make.py --serve --models-dir <folder> [--model <code>]   the service (task TASK, as SYSTEM, started on
        demand): loads the model (minutes from a slow disk), then answers only 127.0.0.1:PORT; it loads whichever model
        a request names, letting the one before go first; ends after IDLE_MINUTES unused. The voice services end before
        it starts, and it ends before they start (GIVE_WAY); heavy Studio jobs end it first (ai_localServiceStop).
  python sound_make.py --state | --start | --stop --models-dir <folder>   ready / starting / off | start it | end it now
  python sound_make.py <words file> <out json> --model Woosh-Flow|Woosh-VFlow-8s --models-dir <folder> --options <json file>
        one sound: handed to the service (started first when off); when it cannot be started, made here (the model
        loads first)

<words file>: what it should sound like (may be empty for a video). options: {"audio_out": where it goes (.wav, 48 kHz),
"seconds": length from words (1-10), "video": a video to make the sound for (the VFlow model; the whole video,
8 seconds at a time, joined smoothly), "seed": a number (optional)}. --progress <file>: the share done, and "Loading"
while the model loads (progress_file.py). Writes JSON {"file", "seconds"} and prints one JSON line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import sys
import tempfile

import local_service        # the on-demand service pattern (shared with voice_clone.py, voice_feel.py)
import progress_file

PORT = local_service.PORTS["sfx"]       # the sound effects service, on this computer only
TASK = "AI Central - Sound effects service"     # the scheduled task that starts it (as SYSTEM; the website may run it)
IDLE_MINUTES = 10           # the service ends after this long unused
GIVE_WAY = local_service.VOICES         # services that end before this one starts (two big models never share the card)
START_WAIT = 400            # seconds a sound waits for the service to be ready after starting it (the model loads from a slow disk)
LOADING = "Loading"         # the progress file's stage while the model loads (Studio shows it)
RATE, LATENT_RATE, WINDOW, FADE = 48000, 100, 8.0, 0.5      # the model's sound rate, its steps a second, the video model's window, the join between windows


def load(models_dir, model):
    """The model (and for a video model, its picture reader), on the graphics card."""
    os.environ.setdefault("HF_HOME", os.path.join(models_dir, "hf"))      # the text and video helpers it downloads once
    os.chdir(models_dir)                                                  # the checkpoints are named from here
    import torch
    from woosh.components.base import LoadConfig
    device = "cuda" if torch.cuda.is_available() else "cpu"
    m = {"name": model, "device": device}
    with torch.inference_mode():
        if "VFlow" in model:
            from woosh.model.video_kontext import VideoKontext
            from woosh.utils.video import SynchformerProcessor
            m["ldm"] = VideoKontext(LoadConfig(path="checkpoints/" + model)).eval().to(device)
            m["sync"] = SynchformerProcessor(frame_rate=24).eval().to(device)
        else:
            from woosh.model.ldm import LatentDiffusionModel
            m["ldm"] = LatentDiffusionModel(LoadConfig(path="checkpoints/" + model)).eval().to(device)
    return m


def free_gpu():
    import gc
    import torch
    gc.collect()
    if torch.cuda.is_available():
        torch.cuda.empty_cache()


def integrate(m, cond, frames):
    import torch
    from woosh.inference.flowmatching_sampler import flowmatching_integrate
    noise = torch.randn(1, 128, frames).to(m["device"])
    x, _ = flowmatching_integrate(m["ldm"], noise=noise, cond=cond, cfg=4.5, atol=1e-3, rtol=1e-3, return_steps=True, device=m["device"], dtype=torch.float64)
    return m["ldm"].autoencoder.inverse(x)[0].float().cpu().numpy()       # [channels, samples]


def probe(path):
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path], capture_output=True, text=True)
    return float(r.stdout.strip() or 0)


def make(m, j):
    """One sound with the loaded model m: j = {words, audio_out, seconds, video, seed, progress}. Returns {file, seconds}."""
    import numpy as np
    import soundfile as sf
    import torch
    from woosh.utils.videoio import extract_video_frames
    words, dest, video, prog = j.get("words") or "", j["audio_out"], j.get("video") or "", j.get("progress") or ""
    progress_file.write(prog, 1)        # the model is loaded: making
    if j.get("seed") is not None:
        torch.manual_seed(int(j["seed"]))
    ldm, device = m["ldm"], m["device"]
    work = tempfile.mkdtemp(prefix="sfx")
    try:
        with torch.inference_mode():
            if not video:
                seconds = max(1.0, min(10.0, float(j.get("seconds") or 5)))
                cond = ldm.get_cond({"audio": None, "description": [words]}, no_dropout=True, device=device)
                wave = integrate(m, cond, int(seconds * LATENT_RATE) + 1)[:, :int(seconds * RATE)]
            else:
                seconds = probe(video)
                if seconds <= 0:
                    raise ValueError("could not read the video")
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
                    feats = m["sync"](frames.to(device), rate)
                    cond = ldm.get_cond({"audio": None, "description": [words], "synch_out": feats["synch_out"]}, no_dropout=True, device=device)
                    w = integrate(m, cond, int(WINDOW * LATENT_RATE) + 1)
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
                    progress_file.write(prog, (n + 1) * 100 / len(starts))
                wave = mix / np.maximum(weight, 1e-3)
        peak = float(np.abs(wave).max()) or 1.0
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        sf.write(dest, (wave / max(1.0, peak)).T, RATE, subtype="PCM_16")
    finally:
        for f in os.listdir(work):
            os.remove(os.path.join(work, f))
        os.rmdir(work)
    return {"file": dest, "seconds": round(wave.shape[1] / RATE, 1)}


def serve(models_dir, default_model):
    state = {"m": load(models_dir, default_model)}      # ready before it answers

    def handle(j):
        name = j.get("model") or default_model
        if state["m"] is None or state["m"]["name"] != name:
            progress_file.write(j.get("progress") or "", 0, LOADING)
            state["m"] = None          # the one before goes first: two do not fit on the graphics card
            free_gpu()
            state["m"] = load(models_dir, name)
        return make(state["m"], j)

    local_service.serve(PORT, IDLE_MINUTES, handle)


p = argparse.ArgumentParser()
p.add_argument("words", nargs="?")
p.add_argument("out", nargs="?")
p.add_argument("--model", default="Woosh-Flow")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", default="")
p.add_argument("--progress", default="")
p.add_argument("--serve", action="store_true")
p.add_argument("--state", action="store_true")
p.add_argument("--start", action="store_true")
p.add_argument("--stop", action="store_true")
a = p.parse_args()
if a.serve:
    serve(a.models_dir, a.model)
    sys.exit(0)
if a.stop:
    print(local_service.stop(PORT))
    sys.exit(0)
if a.state or a.start:
    print(local_service.state(TASK, PORT, a.start, GIVE_WAY))
    sys.exit(0)

opt = json.load(open(a.options, encoding="utf-8"))
words = open(a.words, encoding="utf-8").read().strip()
if not opt.get("audio_out") or (not words and not opt.get("video")):
    raise SystemExit("options need audio_out, and words or a video")
prog = os.path.abspath(a.progress) if a.progress else ""
j = {"words": words, "audio_out": os.path.abspath(opt["audio_out"]), "seconds": opt.get("seconds"), "seed": opt.get("seed"),
     "video": os.path.abspath(opt["video"]) if opt.get("video") else "", "model": a.model, "progress": prog}
out_json = os.path.abspath(a.out)
if not local_service.listening(PORT):
    progress_file.write(prog, 0, LOADING)           # the service starts: its model loads first
res = local_service.call(PORT, TASK, j, START_WAIT, give_way=GIVE_WAY)
if res is None:
    if local_service.task_running(TASK):            # still loading: a second copy here would not fit on the card
        raise SystemExit(f"service: not ready in {START_WAIT} s")
    progress_file.write(prog, 0, LOADING)
    res = make(load(a.models_dir, a.model), j)      # no service: here, loading the model first (slower)
json.dump(res, open(out_json, "w", encoding="utf-8"))
print(json.dumps({"seconds": res["seconds"]}))
