"""
dictation_service.py - speech to text for dictation, kept loaded on this server's graphics card (feature
dictation_local; api/dictation.php hands each recording to it). faster-whisper with the same model and graphics-card
settings as whisper_transcribe.py; free, the audio never leaves the server.

Unlike the other on-demand services (local_service.py) it does not end when unused: dictation is used often, so it
stays loaded until something else needs the graphics card. Then it gives way: every other service ends it before it
starts (local_service.start; not when a talk starts the voice), and every local model job ends it first (ai_runLocalModel). While the card is taken,
api/dictation.php sends dictation to Groq; the first dictation after the card is free starts this service again.

  python dictation_service.py --serve --models-dir <folder> [--model large-v3]     the service (task TASK, as SYSTEM,
        started on demand, never at start-up): loads the model, then answers only this computer (127.0.0.1:PORT), one
        request at a time
  python dictation_service.py --state | --start | --stop --models-dir <folder>    ready / starting / off | start it |
        end it now

Request (JSON): {"audio": the recording's file, "language": "en" ("" = detected), "prompt": words likely heard}
Answer: {"text": the words, "seconds": the recording's length, "language": the language heard}
"""
import argparse
import os
import sys

import local_service        # the on-demand service pattern (shared with the other local models)

PORT = local_service.PORTS["dictation"]     # on this computer only
TASK = "AI Central - Dictation service"     # the scheduled task that starts it (as SYSTEM; the website may run it)
NEVER = float("inf")                        # idle minutes: it is not ended for being unused


def serve(models_dir, model_code):
    import torch
    os.add_dll_directory(os.path.join(os.path.dirname(torch.__file__), "lib"))   # CUDA/cuDNN for faster-whisper
    from faster_whisper import WhisperModel
    model = WhisperModel(model_code, device="cuda", compute_type="float16", download_root=models_dir)     # ready before it answers

    def handle(j):
        # not conditioned on the previous text: a long recording otherwise can get stuck repeating one word
        segments, info = model.transcribe(j["audio"], language=j.get("language") or None, initial_prompt=j.get("prompt") or None,
                                          vad_filter=True, condition_on_previous_text=False)
        return {"text": " ".join(s.text.strip() for s in segments).strip(), "seconds": round(info.duration, 3), "language": info.language}

    local_service.serve(PORT, NEVER, handle)


p = argparse.ArgumentParser()
p.add_argument("--model", default="large-v3")
p.add_argument("--models-dir", required=True)
p.add_argument("--serve", action="store_true")
p.add_argument("--state", action="store_true")
p.add_argument("--start", action="store_true")
p.add_argument("--stop", action="store_true")
a = p.parse_args()
if a.serve:
    serve(a.models_dir, a.model)
elif a.stop:
    print(local_service.stop(PORT))
elif a.state or a.start:
    print(local_service.state(TASK, PORT, a.start))       # it never ends another service
sys.exit(0)
