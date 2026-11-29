"""
voice_swap.py - a song's singing turned into another person's voice (provider local_swap; ai_runLocalModel in
includes/ai_functions.php runs it). Free, on this server's graphics card, nothing leaves the server. Its own Python
(AI_SWAP_PYTHON in config.php): a virtual environment inside Seed-VC's own code folder (<code>/.venv, which also has
demucs), so the code folder is the Python's grandparent; Seed-VC finds its models in <code>/checkpoints. The models
folder (--models-dir) keeps the Hugging Face cache (<models>/hf, where demucs' htdemucs is too); Torch's is
<models>/../demucs.

  python voice_swap.py <song> <out json> --model seed-vc-sing --models-dir <folder> --options <json file>

  1. the song split into its singing and the rest (AI Central's stem_split.py, demucs htdemucs)
  2. the singing turned into the voice of options.target (a recording of the person talking, 5-25 s; Seed-VC's
     singing model, 44.1 kHz with pitch)
  3. the rest and the new singing mixed back together
options: {"target": the voice recording, "audio_out": .mp3 or .wav, "semitones": a whole number, or "auto" (default):
the key moved toward the person's own range (their recording's middle pitch against the singer's), at most SHIFT_MAX
either way; the music moves with it (less any whole octaves) so they stay in tune; "steps": diffusion steps (default 50)}.
Writes JSON {"file": audio_out, "seconds", "semitones"}. Prints one JSON line: {"seconds": <length>}.
"""
import argparse
import glob
import json
import math
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CODE_DIR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(sys.executable))))    # <code>/.venv/Scripts/python.exe
SHIFT_MAX = 12              # semitones the key moves at most (an octave)
RATE = 44100


def run(cmd, **kw):
    """A step; when it fails, its own last words are the error."""
    r = subprocess.run(cmd, capture_output=True, text=True, errors="replace", **kw)
    if r.returncode != 0:
        lines = [l for l in (r.stderr + r.stdout).replace(chr(13), chr(10)).splitlines() if l.strip() and "it/s" not in l]
        raise SystemExit(f"{os.path.basename(cmd[1])} failed: " + " ".join(lines[-4:]))
    return r


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-v", "error", "-y", *args], check=True)


def seconds(path):
    import soundfile as sf
    i = sf.info(path)
    return round(i.frames / i.samplerate, 2)


def progress(pct):
    """The percent done, for whoever watches (--progress)."""
    if PROGRESS:
        try:
            open(PROGRESS, "w").write(str(int(pct)))
        except OSError:
            pass


def split(song, work):
    """[voice.wav, music.wav] of the song: AI Central's one split (stem_split.py, demucs htdemucs; its models are found
    through HF_HOME set below, next to Seed-VC's, and TORCH_HOME = <models folder>/../demucs)."""
    voice, music, out = (os.path.join(work, n) for n in ("vocals.wav", "no_vocals.wav", "split.json"))
    opts = os.path.join(work, "split-options.json")
    json.dump({"vocals_out": voice, "music_out": music}, open(opts, "w", encoding="utf-8"))
    run([sys.executable, os.path.join(HERE, "stem_split.py"), song, out, "--model", "htdemucs",
                    "--models-dir", os.environ["TORCH_HOME"], "--options", opts])
    return voice, music


def middle_pitch(path):
    """The middle (median) pitch of the voiced parts of a recording, Hz (Seed-VC's own pitch model, RMVPE)."""
    import librosa
    import numpy as np
    sys.path.insert(0, CODE_DIR)
    from hf_utils import load_custom_model_from_hf
    from modules.rmvpe import RMVPE
    rmvpe = RMVPE(load_custom_model_from_hf("lj1995/VoiceConversionWebUI", "rmvpe.pt", None), is_half=False)
    f0 = rmvpe.infer_from_audio(librosa.load(path, sr=16000)[0], thred=0.03)
    f0 = f0[f0 > 1]
    return float(np.median(f0)) if len(f0) else 0.0


def shift_for(target, voice):
    """Semitones that move the singer's middle pitch to the person's, whole, within SHIFT_MAX."""
    a, b = middle_pitch(target), middle_pitch(voice)
    if a <= 0 or b <= 0:
        return 0
    return max(-SHIFT_MAX, min(SHIFT_MAX, round(12 * math.log2(a / b))))


def swap(song, opt, work):
    progress(2)
    voice, music = split(song, work)
    progress(30)
    semis = opt.get("semitones", "auto")
    semis = shift_for(opt["target"], voice) if semis in (None, "", "auto") else max(-SHIFT_MAX, min(SHIFT_MAX, int(semis)))
    target = os.path.join(work, "target.wav")
    ffmpeg("-i", opt["target"], "-ac", "1", "-ar", str(RATE), "-t", "25", target)
    out = os.path.join(work, "vc")
    run([sys.executable, "inference.py", "--source", voice, "--target", target, "--output", out,
                    "--diffusion-steps", str(int(opt.get("steps") or 50)), "--f0-condition", "True", "--auto-f0-adjust", "False",
                    "--semi-tone-shift", str(semis), "--fp16", "True"], cwd=CODE_DIR)
    progress(90)
    sung = glob.glob(os.path.join(out, "vc_*.wav"))[0]
    key = (semis + 6) % 12 - 6      # the music to the new key too, so voice and music stay in tune; whole octaves are in tune already
    if key:
        moved = os.path.join(work, "music-moved.wav")
        ffmpeg("-i", music, "-af", f"rubberband=pitch={2 ** (key / 12):.6f}", moved)
        music = moved
    dest = opt["audio_out"]
    ffmpeg("-i", sung, "-i", music, "-filter_complex",
           "[0:a]aresample=44100,aformat=channel_layouts=stereo[v];[1:a]aresample=44100[m];[v][m]amix=inputs=2:duration=longest:normalize=0[o]",
           "-map", "[o]", *(["-b:a", "192k"] if dest.lower().endswith(".mp3") else []), dest)
    return {"file": dest, "seconds": seconds(dest), "semitones": semis}


p = argparse.ArgumentParser()
p.add_argument("audio")
p.add_argument("out")
p.add_argument("--model", default="seed-vc-sing")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", default="")
p.add_argument("--progress", default="")
a = p.parse_args()
OUT = os.path.abspath(a.out) if a.out else ""     # before any change of folder
PROGRESS = os.path.abspath(a.progress) if a.progress else ""
opt = json.load(open(a.options, encoding="utf-8")) if a.options else {}
models = os.path.abspath(a.models_dir)
os.environ["HF_HOME"] = os.path.join(models, "hf")                                     # the download caches on the models drive
os.environ["TORCH_HOME"] = os.path.join(os.path.dirname(models), "demucs")
os.environ["HF_HUB_OFFLINE"] = "1"                                                      # everything is here already: no downloads
song = os.path.abspath(a.audio)
for k in ("target", "audio_out"):
    if opt.get(k):
        opt[k] = os.path.abspath(opt[k])
os.chdir(CODE_DIR)           # Seed-VC finds its models from its own folder (./checkpoints)
work = tempfile.mkdtemp(prefix="swap")
try:
    if not opt.get("target") or not opt.get("audio_out"):
        raise SystemExit("options need target and audio_out")
    res = swap(song, opt, work)
finally:
    shutil.rmtree(work, ignore_errors=True)
progress(100)
json.dump(res, open(OUT, "w", encoding="utf-8"))
print(json.dumps({"seconds": res["seconds"]}))
