"""
progress_file.py - a local model's progress for its caller (ai_runLocalModel's --progress <file>): the file holds the
share done (0-100) on its first line and what it is doing now on its second ("Scratches", "Faces" ...). Written whole
each time, so a reader never sees half a line. Nothing happens without a file.
"""
import os


def write(path, pct, stage=""):
    if not path:
        return
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(f"{int(max(0, min(100, pct)))}\n{stage}\n")
    os.replace(tmp, path)
