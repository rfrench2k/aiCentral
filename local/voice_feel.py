"""
voice_feel.py - speaks text in the voice of a short recording, with a feeling, a speed and (for dubbing) a length to fit
(provider local_feel; ai_runLocalModel in includes/ai_functions.php runs it). IndexTTS-2.5 on this server's graphics
card: the voice copied from 5-15 s of one person talking, no training; the feeling from an emotion vector; free,
nothing leaves the server. Its own Python (AI_FEEL_PYTHON in config.php): a virtual environment inside IndexTTS's own
code folder (<code>/.venv), so the code folder is the Python's grandparent. The model is the feature's model row
(model_code = its folder in the models folder, e.g. indextts-2.5, holding config.yaml and its helper models in hf_cache).

On demand, like voice_clone.py (the one service pattern: local_service.py):
  python voice_feel.py --serve --models-dir <folder> [--model <code>]   the service (task TASK, as SYSTEM, started on
        demand): loads the model (about 15 s), then answers only 127.0.0.1:PORT; ends after IDLE_MINUTES unused
  python voice_feel.py --state | --start | --stop --models-dir <folder>   ready / starting / off | start it | end it now
  python voice_feel.py <voice sample> <out json> --model <code> --models-dir <folder> --options <json file>
        one clip: handed to the service (started first when off); when it cannot be started, done here (slower)
options: {"text": what to say, "audio_out": .mp3 or .wav, "language": "English" | "Spanish" (or EN / ES / ZH / JA),
"emotion": [happy, angry, sad, afraid, disgusted, melancholic, surprised, calm] (each 0-1; none = the voice's own
way), "strength": 0-1 (scales the emotion), "speed": duration factor 0.5-2.0 (above 1 = slower; default 1),
"fit_seconds": the clip must not be longer than this (dubbing a timed line: made again slower or faster to fit)}.
Writes JSON {"file": audio_out, "seconds": its length, "speed": the duration factor used} and prints {"seconds": ...}.
"""
import argparse
import json
import os
import subprocess
import sys

import local_service        # the on-demand service pattern (shared with voice_clone.py)

PORT = local_service.PORTS["feel"]     # the feeling voice service, on this computer only
TASK = "AI Central - Feeling voice service"     # the scheduled task that starts it (as SYSTEM; the website may run it)
IDLE_MINUTES = 10           # the service ends after this long unused
GIVE_WAY = (local_service.PORTS["sfx"],)     # services that end before this one starts (two big models never share the card)
START_WAIT = 120            # seconds a clip waits for the service to be ready after starting it
SPEED_MIN, SPEED_MAX = 0.5, 2.0     # the model's duration factor range
FIT_SLACK = 1.04            # a fitted clip may be this much longer than its slot before it is made again
LANGS = {"english": "EN", "spanish": "ES", "chinese": "ZH", "japanese": "JA", "en": "EN", "es": "ES", "zh": "ZH", "ja": "JA"}
CODE_DIR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(sys.executable))))    # <code>/.venv/Scripts/python.exe


def load(models_dir, model):
    os.chdir(CODE_DIR)       # IndexTTS finds its own files from its folder
    sys.path.insert(0, CODE_DIR)
    from indextts.infer_v2_5 import IndexTTS2
    d = os.path.join(models_dir, model)
    return IndexTTS2(cfg_path=os.path.join(d, "config.yaml"), model_dir=d, use_bf16=True, use_qwen_emo=False)


def length(path):
    import soundfile as sf
    i = sf.info(path)
    return i.frames / i.samplerate


def say(m, j, speed, wav):
    emo = j.get("emotion")
    m.infer(spk_audio_prompt=j["ref_audio"], text=j["text"], output_path=wav, lang=j["lang"],
            emo_vector=emo if emo and any(emo) else None, emo_alpha=float(j.get("strength") or 1.0),
            duration_factor=speed, interval_silence=150, verbose=False)
    return length(wav)


def job(m, j):
    j["lang"] = LANGS.get(str(j.get("language") or "English").lower(), "EN")
    dest = j["audio_out"]
    wav = dest[:-4] + ".tmp.wav"
    speed = min(SPEED_MAX, max(SPEED_MIN, float(j.get("speed") or 1.0)))
    secs = say(m, j, speed, wav)
    fit = float(j.get("fit_seconds") or 0)
    if fit > 0 and secs > fit * FIT_SLACK and speed > SPEED_MIN:      # too long for its slot: once more, faster
        speed = max(SPEED_MIN, speed * fit / secs)
        secs = say(m, j, speed, wav)
    if dest.lower().endswith(".mp3"):
        try:
            subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", wav, "-b:a", "192k", dest], check=True)
        finally:
            os.remove(wav)
    else:
        os.replace(wav, dest)
    return {"file": dest, "seconds": round(secs, 2), "speed": round(speed, 3)}


def serve(models_dir, model):
    m = load(models_dir, model)      # ready before it answers
    local_service.serve(PORT, IDLE_MINUTES, lambda j: job(m, j))


p = argparse.ArgumentParser()
p.add_argument("audio", nargs="?")
p.add_argument("out", nargs="?")
p.add_argument("--model", default="indextts-2.5")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", default="")
p.add_argument("--progress", default="")
p.add_argument("--serve", action="store_true")
p.add_argument("--state", action="store_true")
p.add_argument("--start", action="store_true")
p.add_argument("--stop", action="store_true")
a = p.parse_args()
OUT = os.path.abspath(a.out) if a.out else ""     # before any change of folder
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
j = {"ref_audio": os.path.abspath(a.audio), "text": (opt.get("text") or "").strip(), "audio_out": os.path.abspath(opt.get("audio_out") or "") if opt.get("audio_out") else "",
     "language": opt.get("language") or "English", "emotion": opt.get("emotion"), "strength": opt.get("strength"),
     "speed": opt.get("speed"), "fit_seconds": opt.get("fit_seconds")}
if not j["text"] or not j["audio_out"]:
    raise SystemExit("options need text and audio_out")
res = local_service.call(PORT, TASK, j, START_WAIT, give_way=GIVE_WAY)
if res is None:
    res = job(load(a.models_dir, a.model), j)      # no service: here, loading the model first (slower)
json.dump(res, open(OUT, "w", encoding="utf-8"))
print(json.dumps({"seconds": res["seconds"]}))
