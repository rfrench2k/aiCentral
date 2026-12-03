"""
song_make.py - a song from a description and/or lyrics (provider local_song; ai_runLocalModel in includes/ai_functions.php
runs it). ACE-Step 1.5 on this server's graphics card; free, nothing leaves the server. Its own Python (AI_SONG_PYTHON
in config.php: V:/AceStep's); its models in the models folder (ACE-Step's own layout, e.g. <models>/ace-step).

  python song_make.py <words file> <out json> --model acestep-v15-turbo --models-dir <folder> --options <json file>

<words file>: the lyrics (empty = an instrumental; the caller writes lyrics from a description first, with a text model:
ACE-Step's own writer gave a garbled mix of languages for an English request). options: {"description": how it sounds
(used when there is no style), "style": the sound (genre, instruments, voice), "voice_audio": a
recording of a voice to steer the singer toward (optional; a likeness, not a copy), "seconds": length (0 = the model
picks), "audio_out": where to write it (.mp3), "bpm": tempo (30-300; none = the model picks), "key": e.g. "A minor"
(none = the model picks), "seed": a take to make again (none = a new take), "src_audio" + "repaint_start" +
"repaint_end": make only that range of an earlier song again, keeping the rest (an end past the song's length adds
that much at the end: extend), "src_audio" + "cover_strength" (0-1): a remix of that song instead (ACE-Step's cover: the
same tune in the style given; 1 = its structure kept strictly, lower = looser), "language": the code the words are sung
in (e.g. "es"; one of ACE-Step's VALID_LANGUAGES, default "en")}. One take a run. Writes JSON {"file", "seconds", "lyrics", "style", "seed"} and prints
one JSON line: {"seconds": <length>}.
"""
import argparse
import json
import os
import subprocess
import sys

ACE = "V:/AceStep"          # ACE-Step's own folder (its code; it reads its .env from there)
p = argparse.ArgumentParser()
p.add_argument("words")
p.add_argument("out")
p.add_argument("--model", default="acestep-v15-turbo")
p.add_argument("--models-dir", required=True)
p.add_argument("--options", required=True)
p.add_argument("--progress", default="")
a = p.parse_args()
opt = json.load(open(a.options, encoding="utf-8"))
words_file, out_json = os.path.abspath(a.words), os.path.abspath(a.out)
lyrics = open(words_file, encoding="utf-8").read().strip()
description, style = (opt.get("description") or "").strip(), (opt.get("style") or "").strip()
voice, dest, seconds = opt.get("voice_audio") or None, opt.get("audio_out") or "", float(opt.get("seconds") or 0)
src = opt.get("src_audio") or None
bpm = int(opt["bpm"]) if opt.get("bpm") else None
key = (opt.get("key") or "").strip()
seed = int(opt["seed"]) if str(opt.get("seed", "")).strip().lstrip("-").isdigit() else -1
if src and not os.path.isfile(src):
    raise SystemExit("src_audio is missing")
if not dest or not (lyrics or description or style):
    raise SystemExit("options need audio_out and lyrics, a description or a style")

os.environ["ACESTEP_CHECKPOINTS_DIR"] = a.models_dir
sys.path.insert(0, ACE)
os.chdir(ACE)
from acestep.handler import AceStepHandler
from acestep.llm_inference import LLMHandler
from acestep.inference import GenerationParams, GenerationConfig, generate_music
import random
import torch

# The take: a new one gets its seed picked here, and torch is seeded with it, so the whole take can be made again
# ("seed"): ACE-Step seeds its DiT from the seed, but its 5Hz LM (the song's plan / audio codes) only in batch mode
if seed < 0:
    seed = random.randint(0, 2**32 - 1)
torch.manual_seed(seed)
torch.cuda.manual_seed_all(seed)

_done = [0]
def progress(value=0, desc=None, **kw):
    """--progress: 0-100 in the file (loading the models 0-15, then ACE-Step's own 0-1 as 15-98); never goes back."""
    if not a.progress:
        return
    try:
        pct = int(value) if value > 1 else int(15 + 83 * float(value))
    except (TypeError, ValueError):
        return
    if pct > _done[0]:
        _done[0] = min(99, pct)
        open(a.progress, "w").write(str(_done[0]))


progress(2)
dit = AceStepHandler()
dit.initialize_service(project_root=ACE, config_path=a.model, device="cuda")
lm = LLMHandler()
lm.initialize(checkpoint_dir=a.models_dir, lm_model_path=os.environ.get("ACESTEP_LM_MODEL_PATH", "acestep-5Hz-lm-1.7B"), backend="pt", device="cuda")

progress(15)
style = style or description
from acestep.constants import VALID_LANGUAGES
vocal_language = str(opt.get("language") or "en").lower()
if vocal_language not in VALID_LANGUAGES:
    vocal_language = "en"
params =GenerationParams(caption=style[:512], lyrics=lyrics or "[Instrumental]", instrumental=not lyrics or lyrics.strip() == "[Instrumental]",
                          vocal_language=vocal_language, duration=seconds if seconds > 0 else -1, shift=3.0 if "turbo" in a.model else 1.0,
                          reference_audio=voice, bpm=bpm if bpm and 30 <= bpm <= 300 else None, keyscale=key, seed=seed)
if src and opt.get("cover_strength") is not None:      # Remix: the earlier song's tune in the new style (its length kept)
    params.task_type, params.src_audio = "cover", src
    params.audio_cover_strength = max(0.0, min(1.0, float(opt["cover_strength"])))
    params.duration = -1
elif src:      # Redo a part / Extend: the earlier song kept outside the range
    params.task_type, params.src_audio, params.chunk_mask_mode = "repaint", src, "explicit"
    params.repainting_start, params.repainting_end = float(opt.get("repaint_start") or 0), float(opt.get("repaint_end") or -1)
    params.duration = -1
os.makedirs(os.path.dirname(dest), exist_ok=True)
tmp = os.path.join(os.path.dirname(dest), "_song_tmp")
r = generate_music(dit, lm, params, GenerationConfig(batch_size=1, audio_format="mp3", use_random_seed=False, seeds=[seed]), save_dir=tmp, progress=progress)
if not r.success:
    raise SystemExit("could not make the song: " + str(r.error))
made = r.audios[0]["path"]
used = r.audios[0].get("params", {}).get("seed")
os.replace(made, dest)
try:
    os.rmdir(tmp)
except OSError:
    pass
length = float(subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", dest], capture_output=True, text=True).stdout.strip() or 0)
json.dump({"file": dest, "seconds": round(length, 1), "lyrics": lyrics, "style": style, "seed": int(used) if str(used).lstrip("-").isdigit() else None}, open(out_json, "w", encoding="utf-8"))
print(json.dumps({"seconds": round(length, 1)}))
