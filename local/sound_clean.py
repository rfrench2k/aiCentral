"""
sound_clean.py - speech made clear (provider local_clean; ai_runLocalModel in includes/ai_functions.php runs it): hiss,
hum, crackle, crowd and room sound taken out from around the voices of a recording. ClearerVoice-Studio (Alibaba,
Apache-2.0; e.g. MossFormer2_SE_48K) on this server's graphics card; free, nothing leaves the server. Its own Python
(AI_CLEAN_PYTHON in config.php); the model is downloaded once into the models folder (<models>/checkpoints/<model>).

  python sound_clean.py <audio or video file> <out json> --model MossFormer2_SE_48K --models-dir <folder> --options <json file>

options: {"audio_out": where the cleaned sound goes (.wav, 48 kHz mono)}. Plain filters (level, low rumble) are the
caller's; this does only the model. Writes JSON {"file", "seconds"} and prints one JSON line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import tempfile

p = argparse.ArgumentParser()
p.add_argument("audio")
p.add_argument("out")
p.add_argument("--model", default="MossFormer2_SE_48K")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
dest = opt.get("audio_out") or ""
if not dest:
    raise SystemExit("options need audio_out")
rate = 48000 if a.model.endswith("48K") else 16000
src_file = os.path.abspath(a.audio)
dest = os.path.abspath(dest)
os.makedirs(a.models_dir, exist_ok=True)
os.chdir(a.models_dir)                 # ClearVoice keeps its model files under ./checkpoints

import numpy as np
import soundfile as sf
from clearvoice import ClearVoice

work = tempfile.mkdtemp(prefix="clean")
try:
    src = os.path.join(work, "in.wav")
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", src_file, "-vn", "-ac", "1", "-ar", str(rate), "-c:a", "pcm_f32le", src], check=True)
    audio, sr = sf.read(src, dtype="float32")
    seconds = round(len(audio) / sr, 1)
    cv = ClearVoice(task="speech_enhancement", model_names=[a.model])
    out = cv(audio.reshape(1, -1).astype(np.float32), False)
    wave = np.asarray(out, dtype=np.float32).reshape(-1)
    peak = float(np.abs(wave).max()) or 1.0
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    sf.write(dest, wave / max(1.0, peak), rate, subtype="PCM_16")
finally:
    for f in os.listdir(work):
        os.remove(os.path.join(work, f))
    os.rmdir(work)
json.dump({"file": dest, "seconds": seconds}, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": seconds}))
