"""
stem_split.py - a song split into its music and its singing (provider local_stems; ai_runLocalModel in
includes/ai_functions.php runs it). Demucs (Meta, MIT) on this server's graphics card; free, nothing leaves the server.
Its own Python (AI_STEMS_PYTHON in config.php: one that has demucs); the models are downloaded once into the models
folder (<models>/hf).

  python stem_split.py <audio or video file> <out json> --model htdemucs_ft --models-dir <folder> --options <json file>

options: {"music_out": where the music without the singing goes, "vocals_out": where the singing alone goes (either may
be left out; .mp3, .wav or .m4a by its extension)}. Writes JSON {"music", "vocals", "seconds"} and prints one JSON
line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import tempfile

p = argparse.ArgumentParser()
p.add_argument("audio")
p.add_argument("out")
p.add_argument("--model", default="htdemucs_ft")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
music_out, vocals_out = opt.get("music_out") or "", opt.get("vocals_out") or ""
if not music_out and not vocals_out:
    raise SystemExit("options need music_out or vocals_out")
os.environ["TORCH_HOME"] = a.models_dir          # the model files are kept in the models folder, never the user's cache
os.environ["HF_HUB_CACHE"] = os.path.join(a.models_dir, "hf")      # (this demucs fetches them from Hugging Face)

import numpy as np
import soundfile as sf
import torch
from demucs.api import Separator

work = tempfile.mkdtemp(prefix="stems")
try:
    # every input the same way: 44.1 kHz stereo (the model's own), whatever the file (a video's sound too)
    src = os.path.join(work, "in.wav")
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", a.audio, "-vn", "-ac", "2", "-ar", "44100", "-c:a", "pcm_f32le", src], check=True)
    data, sr = sf.read(src, dtype="float32", always_2d=True)
    seconds = round(len(data) / sr, 1)
    sep = Separator(model=a.model, device="cuda" if torch.cuda.is_available() else "cpu", segment=None, progress=False)
    _, stems = sep.separate_tensor(torch.from_numpy(data.T.copy()), sr)
    vocals = stems["vocals"].cpu().numpy()
    music = sum(v for k, v in stems.items() if k != "vocals").cpu().numpy()

    def save(wave, dest):
        os.makedirs(os.path.dirname(os.path.abspath(dest)), exist_ok=True)
        peak = float(np.abs(wave).max()) or 1.0
        tmp = os.path.join(work, "part.wav")
        sf.write(tmp, (wave / max(1.0, peak)).T, sep.samplerate, subtype="FLOAT")
        ext = os.path.splitext(dest)[1].lower()
        codec = {".mp3": ["-c:a", "libmp3lame", "-q:a", "2"], ".m4a": ["-c:a", "aac", "-b:a", "192k"]}.get(ext, ["-c:a", "pcm_s16le"])
        subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", tmp] + codec + [dest], check=True)
        return dest

    result = {"music": save(music, music_out) if music_out else None, "vocals": save(vocals, vocals_out) if vocals_out else None, "seconds": seconds}
finally:
    for f in os.listdir(work):
        os.remove(os.path.join(work, f))
    os.rmdir(work)
json.dump(result, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": seconds}))
