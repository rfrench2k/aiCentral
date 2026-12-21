"""
voice_clone.py - speaks text in the voice of a short recording (provider local_tts; ai_runLocalModel in
includes/ai_functions.php runs it). Qwen3-TTS Base on this server's graphics card through faster-qwen3-tts (the same
model, its decode steps replayed as CUDA graphs: ~2 s for a sentence instead of ~13): a voice copied from 5-15 s of one
person talking, no training; free, nothing leaves the server. Its own Python (AI_TTS_PYTHON in config.php); the model
is the feature's model row (model_code = its folder in the models folder, e.g. Qwen3-TTS-12Hz-1.7B-Base).

The voice service runs only while it is used (owner 2026-11-28: "I don't want the service to be running all the time
... it'll get kicked off when you start ... keep the service running until it's not used and shut it down"):
  python voice_clone.py --serve --models-dir <folder> [--model <code>]      the service (task TASK, as SYSTEM, started
        on demand, never at start-up): loads the model, then answers only this computer (127.0.0.1:PORT), one request
        at a time; after IDLE_MINUTES unused it ends, so the graphics card and the memory are free again
  python voice_clone.py --state | --start | --stop --models-dir <folder>   is it ready (prints ready / starting / off) |
        start it (the task; AI Central's ai_localService calls these, e.g. as Say it opens)
  python voice_clone.py <voice sample> <out json> --model <code> --models-dir <folder> --options <json file>
        what AI Central runs for a clip: hands it to the service, starting it first when it is off (about 20 s); when
        it cannot be started, does it here (slower: the model loads each time)
options: {"text": what to say, "ref_text": exactly the words said in the sample, "audio_out": where to write the
speech (.mp3 or .wav), "language": "English" (default)}. Writes JSON {"file": audio_out, "seconds": its length} and
prints one JSON line: {"seconds": <length of the speech made>}.

Voice design (the model Qwen3-TTS-12Hz-1.7B-VoiceDesign, a feature of its own): a voice made up from a description, no
recording. The input file is then a text file holding the description ("a gruff old pirate, deep and raspy, slow");
options: {"text": the words to say in it, "audio_out", "language"}; no ref_text. The same command and the same service
(it loads whichever model the request names, letting the one before go first). The text is said in one go, not a
sentence at a time: each call makes the voice up afresh, so pieces would not sound like one voice. A kept result is
then a recording like any other, so later clips clone it and sound the same every time.

Drift (a long line wandering, "like he was going to start crying"): the text is said a sentence at a time (short
sentences kept together), each with a cap on its length so it cannot run on, joined with short pauses.
"""
import argparse
import json
import os
import re
import subprocess
import sys

import local_service        # the on-demand service pattern (shared with voice_feel.py)

PORT = local_service.PORTS["voice"]     # the voice service, on this computer only
TASK = "AI Central - Voice service"     # the scheduled task that starts it (as SYSTEM; the website may run it)
IDLE_MINUTES = 10           # the service ends after this long unused
GIVE_WAY = (local_service.PORTS["sfx"],)     # services that end before this one starts (two big models never share the card)
START_WAIT = 90             # seconds a clip waits for the service to be ready after starting it
PAUSE = 0.25                # seconds of quiet between sentences
CHARS_PER_SECOND = 14       # usual speaking speed, for the length cap
FRAMES_PER_SECOND = 12      # the model makes 12 sound steps a second
PIECE_MIN = 40              # a sentence shorter than this is said together with the next one


def pieces(text):
    """The text in sentences, short ones kept with the next."""
    out = []
    for s in re.split(r'(?<=[.!?])\s+', text.strip()):
        if out and len(out[-1]) < PIECE_MIN:
            out[-1] += ' ' + s
        else:
            out.append(s)
    return [p for p in out if p.strip()]


def speak(model, ref_audio, ref_text, text, language):
    """The whole text spoken in the sample's voice: (samples, rate)."""
    import numpy as np
    parts, rate = [], 24000
    for p in pieces(text):
        cap = int(FRAMES_PER_SECOND * (2 * len(p) / CHARS_PER_SECOND + 3))       # twice the usual length, at least 3 s
        wavs, rate = model.generate_voice_clone(text=p, language=language, ref_audio=ref_audio, ref_text=ref_text,
                                                max_new_tokens=cap, append_silence=False)
        parts += [np.asarray(wavs[0], dtype=np.float32), np.zeros(int(PAUSE * rate), dtype=np.float32)]
    return np.concatenate(parts[:-1]) if parts else np.zeros(1, dtype=np.float32), rate


def design(model, instruct, text, language):
    """The text said once in a voice made up from the description: (samples, rate)."""
    import numpy as np
    cap = int(FRAMES_PER_SECOND * (2 * len(text) / CHARS_PER_SECOND + 3))       # twice the usual length, at least 3 s
    wavs, rate = model.generate_voice_design(text=text, instruct=instruct, language=language, max_new_tokens=cap)
    return np.asarray(wavs[0], dtype=np.float32), rate


def is_design(model):
    """True for the voice design model (a voice from words, not from a recording)."""
    return getattr(model.model.model, "tts_model_type", "") == "voice_design"


def free_gpu():
    """Lets go of a model no longer held (two do not fit on the graphics card at once)."""
    import gc
    import torch
    gc.collect()
    if torch.cuda.is_available():
        torch.cuda.empty_cache()


def write(dest, wav, rate):
    import soundfile as sf
    if dest.lower().endswith(".mp3"):
        tmp = dest[:-4] + ".wav"
        sf.write(tmp, wav, rate)
        try:
            subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", tmp, "-b:a", "192k", dest], check=True)
        finally:
            os.remove(tmp)
    else:
        sf.write(dest, wav, rate)
    return round(len(wav) / rate, 1)


def load(models_dir, model):
    from faster_qwen3_tts import FasterQwen3TTS
    return FasterQwen3TTS.from_pretrained(os.path.join(models_dir, model), local_files_only=True)


def job(m, j):
    language = j.get("language") or "English"
    if is_design(m):        # the input is the description
        instruct = open(j["ref_audio"], encoding="utf-8").read().strip()
        if not instruct:
            raise ValueError("the description is empty")
        wav, rate = design(m, instruct, j["text"], language)
    else:
        if not j["ref_text"]:
            raise ValueError("options need ref_text (exactly the words said in the sample)")
        wav, rate = speak(m, j["ref_audio"], j["ref_text"], j["text"], language)
    return {"file": j["audio_out"], "seconds": write(j["audio_out"], wav, rate)}


def serve(models_dir, default_model):
    state = {"model": load(models_dir, default_model), "name": default_model}     # ready before it answers

    def handle(j):
        name = j.get("model") or default_model
        if state["model"] is None or state["name"] != name:
            state["model"] = None          # the one before goes first: two do not fit on the graphics card
            free_gpu()
            state["model"], state["name"] = load(models_dir, name), name
        return job(state["model"], j)

    local_service.serve(PORT, IDLE_MINUTES, handle)


p = argparse.ArgumentParser()
p.add_argument("audio", nargs="?")
p.add_argument("out", nargs="?")
p.add_argument("--model", default="Qwen3-TTS-12Hz-1.7B-Base")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", default="")
p.add_argument("--progress", default="")
p.add_argument("--serve", action="store_true")
p.add_argument("--state", action="store_true")
p.add_argument("--start", action="store_true")
p.add_argument("--stop", action="store_true")
p.add_argument("--keep-dictation", action="store_true")     # with --start: dictation stays loaded beside it (a talk)
a = p.parse_args()
if a.serve:
    serve(a.models_dir, a.model)
    sys.exit(0)
if a.stop:
    print(local_service.stop(PORT))
    sys.exit(0)
if a.state or a.start:
    print(local_service.state(TASK, PORT, a.start, GIVE_WAY, a.keep_dictation))
    sys.exit(0)

opt = json.load(open(a.options, encoding="utf-8"))
j = {"ref_audio": os.path.abspath(a.audio), "ref_text": (opt.get("ref_text") or "").strip(), "text": (opt.get("text") or "").strip(),
     "audio_out": opt.get("audio_out") or "", "language": opt.get("language") or "English", "model": a.model}
if not j["text"] or not j["audio_out"]:
    raise SystemExit("options need text and audio_out")
res = local_service.call(PORT, TASK, j, START_WAIT, give_way=GIVE_WAY)      # the service (started first when it is off: about 20 s)
if res is None:
    res = job(load(a.models_dir, a.model), j)      # no service: here, loading the model first (slower)
json.dump(res, open(a.out, "w", encoding="utf-8"))
print(json.dumps({"seconds": res["seconds"]}))
