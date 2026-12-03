"""
video_make.py - a short video WITH its sound (voices, effects, music, in sync) from a prompt (provider local_video;
ai_runLocalModel in includes/ai_functions.php runs it). LTX-2.5 (Lightricks) on this server's graphics card; free for
us (its license charges only companies over $10M a year). Its own Python (AI_VIDEO_PYTHON: LTX's own); its models in
<models>/<model> (the Hugging Face layout of Lightricks/LTX-2.5) and the add-ons in <models>/<add-on> (ADDONS). A 12 GB
card needs the transformer shrunk on the fly (fp8) and parked in the server's memory between steps (offload cpu): LTX's
own advice for small cards.

  python video_make.py <prompt file> <out json> --model ltx-2.5 --models-dir <folder> --options <json file> [--progress <file>]

What each run uses (the installed ltx_pipelines CLIs, packages/ltx-pipelines/src/ltx_pipelines):
  make     distilled.py (fast, 8 + 3 steps): text, a first picture (--image P 0 1.0) and a last picture
           (--image P <last frame> 1.0 guide), a LoRA (Living photo), long clips in windows (--chunked)
  avoid    ti2vid_two_stages.py: the same with a negative prompt; needs the full model (add-on "dev")
  voice    a2vid_two_stage.py: made to a given sound, lips and all (the sound is kept as it is); needs "dev".
           Without "dev": made by "make" and the sound laid over it (no lip-sync)
  face     ic_lora.py with the Ingredients IC-LoRA (add-on "face"): a reference sheet of a person's face kept in the
           video (a still video of the sheet as --video-conditioning); with a sound it is frozen in (--audio-path)
  retake   retake.py: a stretch [start, end] of a video made again, the rest kept (both picture and sound)
  extend   "make" from the last frame of a video, then joined on (ffmpeg)

options: {"video_out": where to write the .mp4, "seconds": 5-20, "width"/"height" (default 1024 x 576),
          "seed": a take to use again (none: a new one), "image": first picture, "last_image": last picture,
          "avoid": what not to show, "audio": a sound to make it to, "sheet": a reference sheet (face),
          "motion": "still" (Living photo), "mode": make | retake | extend, "source": the video to retake or extend,
          "start"/"end": the stretch to retake (seconds), "dry_run": true = only say what would run}
Writes JSON {"file", "seconds", "seed", "pipeline"} and prints one JSON line: {"seconds": <length>}. With dry_run it
writes {"dry_run": true, "steps": [[the command], ...]} and runs nothing.
"""
import argparse
import json
import os
import random
import re
import shutil
import subprocess
import sys
import tempfile
import time

if os.name == "nt":     # below normal priority, its LTX and ffmpeg runs too (they inherit it): the server stays usable
    import ctypes
    _k = ctypes.windll.kernel32
    _k.GetCurrentProcess.restype = ctypes.c_void_p          # a 64-bit handle (the default int one is refused)
    _k.SetPriorityClass.argtypes = [ctypes.c_void_p, ctypes.c_uint32]
    _k.SetPriorityClass(_k.GetCurrentProcess(), 0x4000)

FPS = 24
FILES = {          # LTX-2.5's files (the fast pipeline's set)
    "--transformer-path": "diffusion_models/ltx-2.5-22b-distilled-transformer-bf16.safetensors",
    "--text-encoder-path": "text_encoders/gemma4-12b-with-proj-ltx-2.5-bf16.safetensors",
    "--video-vae-path": "vae/ltx-2.5-video-vae-conv-bf16.safetensors",       # the light decoder (the other needs Linux to be quick)
    "--audio-vae-path": "vae/ltx-2.5-audio-vae-bf16.safetensors",
}
UPSAMPLER = "latent_upscale_models/ltx-2.5-latent-spatial-upscaler-x2-bf16-1.0.safetensors"
ADDONS = {         # add-on => its folder in <models> and its files there
    "dev": ("ltx-2.5-dev", {"transformer": "diffusion_models/ltx-2.5-22b-dev-transformer-bf16.safetensors",
                            "distilled_lora": "loras/ltx-2.5-22b-distilled-lora-450-bf16.safetensors"}),
    "face": ("ingredients", {"lora": "ltx-2.5-22b-ic-lora-ingredients-0.9.safetensors"}),
    "still": ("cinemagraph", {"lora": "ltx-2.5-22b-lora-cinemagraph-0.9.safetensors"}),
}
STILL_STRENGTH = "1.2"                # the Living photo LoRA (its model card: 1.0-1.2; 1.0 still moved the subject)
STILL_WORD = "CINEMAGRAPH_MOTION, tripod locked-off static camera, zero camera movement, seamless natural loop"     # the Living photo LoRA's trigger word and its model card's camera words
STILL_GUIDE = ["--num-inference-steps", "30", "--video-cfg-guidance-scale", "4.0",      # its model card: 30 steps, guidance 4,
               "--video-stg-guidance-scale", "1.0", "--video-stg-blocks", "29"]            # STG 1.0 on block 29 (the full model)
STILL_AVOID = "camera movement, pan, zoom, the subject moving, worst quality, inconsistent motion, blurry, jittery, distorted"
FACE_SIZES = {"wide": (768, 448), "tall": (448, 768), "square": (576, 576)}   # the Ingredients IC-LoRA's trained size (768 x 448), turned
FACE_TEXT = "Reference sheet: one panel, a photo of the person who is in the video.\n\nGenerated video: "
SECONDS_MAX = 20
WINDOW_FRAMES = 241   # longer clips are made in overlapping windows (--chunked)
QUANT = ["--quantization", "fp8-cast", "--offload", "cpu"]

p = argparse.ArgumentParser()
p.add_argument("prompt")
p.add_argument("out")
p.add_argument("--model", default="ltx-2.5")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
prompt = open(a.prompt, encoding="utf-8").read().strip()
dest = os.path.abspath(opt.get("video_out") or "")
dry = bool(opt.get("dry_run"))
if not prompt or not opt.get("video_out"):
    raise SystemExit("needs a prompt and video_out")
root = os.path.join(a.models_dir, a.model)
missing = [f for f in list(FILES.values()) + [UPSAMPLER] if not os.path.isfile(os.path.join(root, f))]
if missing and not dry:
    raise SystemExit("LTX-2.5 is not downloaded yet (missing " + ", ".join(missing) + ")")


def addon(name, part):
    """The path of an add-on's file, or None when it is not downloaded."""
    folder, files = ADDONS[name]
    f = os.path.join(a.models_dir, folder, files[part])
    return f if os.path.isfile(f) else None


def has(name):
    return all(addon(name, k) for k in ADDONS[name][1])


def given(key):
    """A file option that is there (or, in a dry run, named)."""
    f = opt.get(key) or ""
    return f if f and (dry or os.path.isfile(f)) else ""


steps = []          # what runs, in order (a dry run only lists them)
work = tempfile.mkdtemp(prefix="ltx")
ltx_root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(sys.executable))))     # LTX's own folder (V:/LTX)


# ---------- progress: model loading, then each denoising bar (tqdm "n/total"), then writing the file ----------
class Progress:
    def __init__(self, path, bars):
        self.path, self.bars, self.done, self.last, self.t0 = path, max(1, bars), 0, -1, time.time()
        self.cur = 0.0

    def write(self, pct):
        pct = int(max(0, min(99, pct)))
        if self.path and pct != self.last:
            self.last = pct
            try:
                open(self.path, "w").write(str(pct))
            except OSError:
                pass

    def bar(self, n, total):
        if n < self.cur * total - 0.5:      # a new bar began
            self.done += 1
        self.cur = n / max(1, total)
        self.write(15 + 80 * min(1.0, (self.done + self.cur) / self.bars))

    def waiting(self):                      # loading: creeps toward 15 % over about 4 minutes
        if self.done == 0 and self.cur == 0:
            self.write(15 * min(1.0, (time.time() - self.t0) / 240))


def run_ltx(cmd, bars):
    """Runs an LTX CLI, reading its tqdm bars into the progress file. Raises on failure."""
    steps.append(cmd)
    if dry:
        return
    prog = Progress(a.progress, bars)
    proc = subprocess.Popen(cmd, cwd=ltx_root, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, bufsize=1, errors="replace")
    tail, buf = [], ""
    while True:
        ch = proc.stdout.read(1)
        if ch == "":
            break
        if ch in "\r\n":
            line, buf = buf.strip(), ""
            if not line:
                continue
            m = re.search(r"(\d+)/(\d+) \[", line)
            if m:
                prog.bar(int(m.group(1)), int(m.group(2)))
            else:
                prog.waiting()
            if not re.search(r"leaked (function|instance|type)|nanobind:", line):   # nanobind's exit noise hides the real error
                tail = (tail + [line])[-12:]
        else:
            buf += ch
    proc.wait()
    if proc.returncode != 0:
        raise SystemExit("LTX failed: " + " | ".join(tail)[-700:])


def ffmpeg(args):
    cmd = ["ffmpeg", "-v", "error", "-y"] + args
    steps.append(cmd)
    if not dry:
        subprocess.run(cmd, check=True, capture_output=True)


def probe(path, entries, stream="v:0"):
    if dry and not os.path.isfile(path):
        return {}
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", stream, "-show_entries", entries, "-of", "json", path], capture_output=True, text=True).stdout
    j = json.loads(out or "{}")
    return (j.get("streams") or [{}])[0] if "stream=" in entries else j.get("format", {})


def length_of(path):
    return float(probe(path, "format=duration").get("duration") or 0)


def has_audio(path):
    return bool(probe(path, "stream=codec_type", "a:0"))


def snap64(x):
    return max(256, int(x) // 64 * 64)


def frames_for(seconds):
    return int(round(seconds * FPS)) // 8 * 8 + 1        # LTX wants 8k+1 frames: 121 = 5 s, 241 = 10 s


def model_args(transformer=None):
    out = []
    for flag, f in FILES.items():
        out += [flag, transformer if (flag == "--transformer-path" and transformer) else os.path.join(root, f)]
    return out


def generate(text, out, seconds, width, height, seed, image="", last="", avoid="", audio="", sheet="", motion=""):
    """One new clip; returns the pipeline's name."""
    frames = frames_for(seconds)
    images, loras = [], []
    if image:      # Living photo: the start picture at the LoRA's model card strength (0.8)
        images += ["--image", image, "0", "0.8" if motion == "still" and has("still") else "1.0"]
    if last:
        images += ["--image", last, str(frames - 1), "1.0", "guide"]
    if motion == "still" and has("still"):
        loras += ["--lora", addon("still", "lora"), STILL_STRENGTH]
        text = STILL_WORD + ", " + text
    size = ["--num-frames", str(frames), "--frame-rate", str(FPS), "--width", str(width), "--height", str(height), "--seed", str(seed)]
    chunk = ["--chunked"] if frames > WINDOW_FRAMES else []
    base = ["--output-path", out, "--spatial-upsampler-path", os.path.join(root, UPSAMPLER)] + size + images + loras + chunk + QUANT
    bars = 2 * (1 + (frames - 1) // 96 if chunk else 1)
    if sheet and has("face"):              # Put us in it: their face from the reference sheet
        ref = os.path.join(work, "sheet.mp4")
        ffmpeg(["-loop", "1", "-i", sheet, "-t", "%.3f" % (max(frames, 121) / FPS + 0.2), "-r", str(FPS),
                "-vf", "scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d" % (width, height, width, height),   # fills the frame: black edges came out as black bars
                "-pix_fmt", "yuv420p", "-c:v", "libx264", "-crf", "12", ref])
        cmd = [sys.executable, "-m", "ltx_pipelines.ic_lora", "--prompt", FACE_TEXT + text] + model_args() + base \
            + ["--lora", addon("face", "lora"), "1.0", "--video-conditioning", ref, "1.0"] \
            + (["--audio-path", audio, "--no-refine-audio"] if audio else [])
        run_ltx(cmd, bars)
        return "face"
    if motion == "still" and has("still") and has("dev") and not audio:     # Living photo: the full model, its model card's settings
        cmd = [sys.executable, "-m", "ltx_pipelines.ti2vid_two_stages", "--prompt", text] + model_args(addon("dev", "transformer")) + base             + ["--distilled-lora", addon("dev", "distilled_lora"), "1.0", "--negative-prompt", avoid or STILL_AVOID] + STILL_GUIDE
        run_ltx(cmd, bars)
        return "living photo"
    if (audio or avoid) and has("dev"):    # guided: the full model, with a negative prompt and / or made to the sound
        mod = "ltx_pipelines.a2vid_two_stage" if audio else "ltx_pipelines.ti2vid_two_stages"
        cmd = [sys.executable, "-m", mod, "--prompt", text] + model_args(addon("dev", "transformer")) + base \
            + ["--distilled-lora", addon("dev", "distilled_lora"), "1.0"] + (["--negative-prompt", avoid] if avoid else []) \
            + (["--audio-path", audio] if audio else [])
        run_ltx(cmd, bars)
        return "voice" if audio else "avoid"
    cmd = [sys.executable, "-m", "ltx_pipelines.distilled", "--prompt", text] + model_args() + base
    run_ltx(cmd, bars)
    if audio:                              # no full model: its own sound swapped for the voice (no lip-sync)
        laid = out[:-4] + "-voice.mp4"
        ffmpeg(["-i", out, "-i", audio, "-map", "0:v", "-map", "1:a", "-c:v", "copy", "-c:a", "aac", "-b:a", "192k", "-t", "%.3f" % (frames / FPS), laid])
        if not dry:
            os.replace(laid, out)
        return "voice over"
    return "make"


def pad_sound(audio, seconds):
    """The voice as a wav exactly $seconds long (silence after it), what the sound-driven pipelines read."""
    wav = os.path.join(work, "voice.wav")
    ffmpeg(["-i", audio, "-af", "apad", "-t", "%.3f" % seconds, "-ac", "2", "-ar", "48000", wav])
    return wav


try:
    mode = opt.get("mode") or "make"
    seed = int(opt["seed"]) if str(opt.get("seed") or "").lstrip("-").isdigit() else random.randint(1, 2 ** 31 - 1)
    width, height = snap64(opt.get("width") or 1024), snap64(opt.get("height") or 576)
    seconds = max(1.0, min(SECONDS_MAX, float(opt.get("seconds") or 5)))
    avoid = (opt.get("avoid") or "").strip()
    if not dry:
        os.makedirs(os.path.dirname(dest), exist_ok=True)
    pipeline = mode
    if mode == "retake":
        src = given("source")
        if not src:
            raise SystemExit("retake needs the source video")
        info = probe(src, "stream=width,height,nb_frames,r_frame_rate")
        n = int(info.get("nb_frames") or frames_for(length_of(src)))
        w, h = int(info.get("width") or width) // 32 * 32, int(info.get("height") or height) // 32 * 32
        fit = os.path.join(work, "source.mp4")              # retake wants 8k+1 frames and sides divisible by 32
        ffmpeg(["-i", src, "-frames:v", str((n - 1) // 8 * 8 + 1), "-vf", "scale=%d:%d" % (w, h), "-c:v", "libx264", "-crf", "14", "-c:a", "aac", "-b:a", "192k", fit])
        start, end = float(opt.get("start") or 0), float(opt.get("end") or 0)
        if end <= start:
            raise SystemExit("retake needs a start before its end")
        cmd = [sys.executable, "-m", "ltx_pipelines.retake", "--prompt", prompt, "--output-path", dest, "--video-path", fit,
               "--start-time", "%.3f" % start, "--end-time", "%.3f" % end, "--seed", str(seed)] + model_args() + QUANT
        run_ltx(cmd, 1)
    elif mode == "extend":
        src = given("source")
        if not src:
            raise SystemExit("extend needs the source video")
        info = probe(src, "stream=width,height")
        w, h = snap64(info.get("width") or width), snap64(info.get("height") or height)
        last = os.path.join(work, "last.png")
        ffmpeg(["-sseof", "-0.2", "-i", src, "-update", "1", "-frames:v", "1", last])
        more = os.path.join(work, "more.mp4")
        pipeline = "extend · " + generate(prompt, more, seconds, w, h, seed, image=last, avoid=avoid)
        silent = "anullsrc=r=48000:cl=stereo"
        ins = ["-i", src, "-i", more]
        a0 = "[0:a]" if (dry or has_audio(src)) else "[s0]"
        a1 = "[1:a]" if (dry or has_audio(more)) else "[s1]"
        pre = ("[2:a]atrim=end=%.3f[s0];" % length_of(src) if a0 == "[s0]" else "") + ("[3:a]atrim=end=%.3f[s1];" % seconds if a1 == "[s1]" else "")
        if a0 == "[s0]" or a1 == "[s1]":
            ins += ["-f", "lavfi", "-i", silent, "-f", "lavfi", "-i", silent]
        # the new clip's first frame is the old one's last: dropped, so the join does not stutter
        fc = pre + "[0:v]scale=%d:%d,setsar=1,fps=%d[v0];[1:v]trim=start_frame=1,setpts=PTS-STARTPTS,scale=%d:%d,setsar=1,fps=%d[v1];" % (w, h, FPS, w, h, FPS) \
            + "%satrim=start=%.4f,asetpts=PTS-STARTPTS[a1];[v0]%s[v1][a1]concat=n=2:v=1:a=1[v][a]" % (a1, 1.0 / FPS, a0)
        ffmpeg(ins + ["-filter_complex", fc, "-map", "[v]", "-map", "[a]", "-c:v", "libx264", "-crf", "18", "-pix_fmt", "yuv420p", "-c:a", "aac", "-b:a", "192k", dest])
    else:
        audio = given("audio")
        if audio:      # the video is at least as long as what is said
            seconds = min(SECONDS_MAX, max(seconds, -(-(length_of(audio) + 0.5) // 1) if not dry else seconds))
            audio = pad_sound(audio, frames_for(seconds) / FPS)
        sheet = given("sheet")
        if sheet and has("face"):
            shape = "wide" if width > height else "tall" if height > width else "square"
            width, height = FACE_SIZES[shape]
        pipeline = generate(prompt, dest, seconds, width, height, seed, image=given("image"), last=given("last_image"), avoid=avoid,
                            audio=audio, sheet=sheet, motion=opt.get("motion") or "")
    if dry:
        json.dump({"dry_run": True, "pipeline": pipeline, "seed": seed, "steps": steps}, open(a.out, "w", encoding="utf-8"))
        print(json.dumps({"seconds": 0}))
        sys.exit(0)
    if not os.path.isfile(dest):
        raise SystemExit("LTX made no file")
    # its index (moov) moved to the front, nothing re-encoded: a player shows the first frame from the first piece it
    # gets, not after asking for the file's end too (owner 2026-12-02: the Video page slow on a phone)
    fast = os.path.join(work, "fast.mp4")
    ffmpeg(["-i", dest, "-map", "0", "-c", "copy", "-movflags", "+faststart", fast])
    shutil.move(fast, dest)      # work may be on another drive
    length = length_of(dest)
    if a.progress:
        open(a.progress, "w").write("100")
    json.dump({"file": dest, "seconds": round(length, 1), "seed": seed, "pipeline": pipeline}, open(a.out, "w", encoding="utf-8"))
    print(json.dumps({"seconds": round(length, 1)}))
finally:
    shutil.rmtree(work, ignore_errors=True)
