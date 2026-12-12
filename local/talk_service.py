"""
talk_service.py - Talk: spoken conversations with Claude (owner 2026-12-11, plan https://claude.ai/artifact/RNpg9EzZgDAbBiDb4SwANB).
Keeps one Claude CLI session open for each talk (streaming JSON in and out), so a turn starts answering in about a
second instead of starting the CLI again, and the session remembers everything said. No model of its own: nothing on
the graphics card. Standard library only.

AI Central decides how the CLI runs (includes/talk.php ai_talkOpen builds the command line and the environment through
ClaudeCliRunner.php: the owner's subscription only, never the API); this service only holds the processes. It answers
this computer only (127.0.0.1:PORT), several requests at once (a Stop must reach a talk while its turn streams).

    POST {"do": "open", "talk": <id>, "cmd": <command line>, "env": {..}, "cwd": <folder>}  -> {"talk": <id>}
    POST {"do": "turn", "talk": <id>, "text": <what was said>}               -> the answer as it is written, one JSON
         per line: {"type": "text", "text": <words>} | {"type": "tool", "name", "input"} | {"type": "done", "result"}
         | {"type": "error", "error"}
    POST {"do": "stop", "talk": <id>}     the turn being answered ends now (the person started talking)
    POST {"do": "close", "talk": <id>}    the talk ends: its CLI process ends
    POST {"stop": true}                   the service ends

    python talk_service.py --serve | --state | --start | --stop
The scheduled task TASK (as SYSTEM, started on demand, never at start-up) runs --serve; with no talk open for
IDLE_MINUTES it ends. A talk with no turn for TALK_IDLE_MINUTES is closed.
"""
import argparse
import json
import os
import queue
import subprocess
import sys
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import local_service  # noqa: E402

PORT = local_service.PORTS["talk"]
TASK = "AI Central - Talk service"     # the scheduled task that starts it (as SYSTEM; the website may run it)
IDLE_MINUTES = 30                       # the service ends after this long with no talk open
TALK_IDLE_MINUTES = 60                  # a talk with no turn this long is closed (the app went away)
TURN_SECONDS = 300                      # a turn that has not finished by then is given up

talks = {}
talks_lock = threading.Lock()
last_used = [time.time()]


class Talk:
    def __init__(self, cmd, env, cwd):
        self.p = subprocess.Popen(cmd, shell=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                  env=env, cwd=cwd or None)
        self.events = queue.Queue()
        self.turn_lock = threading.Lock()       # one turn at a time
        self.used = time.time()
        threading.Thread(target=self._read, daemon=True).start()

    def _read(self):
        for raw in self.p.stdout:
            try:
                self.events.put(json.loads(raw))
            except ValueError:
                pass
        self.events.put(None)                   # the process ended

    def _send(self, obj):
        self.p.stdin.write((json.dumps(obj) + "\n").encode())
        self.p.stdin.flush()

    def turn(self, text):
        """Yields the answer's events until it is done."""
        with self.turn_lock:
            self.used = time.time()
            while not self.events.empty():      # what is left of an interrupted turn
                self.events.get_nowait()
            self._send({"type": "user", "message": {"role": "user", "content": text}})
            end = time.time() + TURN_SECONDS
            while True:
                try:
                    ev = self.events.get(timeout=max(1, end - time.time()))
                except queue.Empty:
                    yield {"type": "error", "error": "No answer in time"}
                    return
                if ev is None:
                    yield {"type": "error", "error": "The conversation ended"}
                    return
                if ev.get("type") == "stream_event":
                    e = ev.get("event") or {}
                    if e.get("type") == "content_block_delta" and (e.get("delta") or {}).get("type") == "text_delta":
                        yield {"type": "text", "text": e["delta"]["text"]}
                elif ev.get("type") == "assistant":
                    for block in (ev.get("message") or {}).get("content") or []:
                        if block.get("type") == "tool_use":
                            yield {"type": "tool", "name": block.get("name"), "input": block.get("input")}
                elif ev.get("type") == "result":
                    self.used = time.time()
                    yield {"type": "done", "result": ev.get("result"), "error": ev.get("is_error", False), "usage": ev.get("usage") or {}, "ms": ev.get("duration_ms")}
                    return

    def interrupt(self):
        try:
            self._send({"type": "control_request", "request_id": uuid.uuid4().hex, "request": {"subtype": "interrupt"}})
        except OSError:
            pass

    def close(self):
        try:
            self.p.stdin.close()
            self.p.wait(timeout=10)
        except Exception:
            self.p.kill()


def get(talk_id):
    with talks_lock:
        t = talks.get(talk_id)
    if not t:
        raise ValueError("No such talk (it ended)")
    return t


def watch():
    while True:
        time.sleep(30)
        with talks_lock:
            for k, t in list(talks.items()):
                if t.p.poll() is not None or (time.time() - t.used > TALK_IDLE_MINUTES * 60 and not t.turn_lock.locked()):
                    t.close()
                    del talks[k]
            if talks:
                last_used[0] = time.time()
            elif time.time() - last_used[0] > IDLE_MINUTES * 60:
                os._exit(0)


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _json(self, out, code=200):
        body = json.dumps(out).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        try:
            j = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0))) or b"{}")
            last_used[0] = time.time()
            if j.get("stop") is True:
                self._json({})
                with talks_lock:
                    for t in talks.values():
                        t.close()
                os._exit(0)
            do = j.get("do")
            if do == "open":
                t = Talk(j["cmd"], j.get("env") or None, j.get("cwd"))
                talk_id = str(j.get("talk") or uuid.uuid4().hex)     # the caller's id (its files are named with it)
                with talks_lock:
                    talks[talk_id] = t
                return self._json({"talk": talk_id})
            if do == "turn":
                t = get(j.get("talk"))
                self.send_response(200)
                self.send_header("Content-Type", "application/x-ndjson")
                self.end_headers()
                for ev in t.turn(str(j.get("text") or "")):
                    self.wfile.write((json.dumps(ev) + "\n").encode())
                    self.wfile.flush()
                return
            if do == "stop":
                get(j.get("talk")).interrupt()
                return self._json({})
            if do == "close":
                with talks_lock:
                    t = talks.pop(j.get("talk"), None)
                if t:
                    t.close()
                return self._json({})
            raise ValueError("Unknown request")
        except (BrokenPipeError, ConnectionResetError):
            pass        # the caller went away mid-answer
        except Exception as e:
            try:
                self._json({"error": str(e)}, 500)
            except OSError:
                pass


def serve():
    threading.Thread(target=watch, daemon=True).start()
    ThreadingHTTPServer(("127.0.0.1", PORT), Handler).serve_forever()


p = argparse.ArgumentParser()
p.add_argument("--serve", action="store_true")
p.add_argument("--state", action="store_true")
p.add_argument("--start", action="store_true")
p.add_argument("--stop", action="store_true")
p.add_argument("--models-dir", default="")      # not used (no model); accepted like the other services
a = p.parse_args()
if a.serve:
    serve()
elif a.stop:
    print(local_service.stop(PORT))
elif a.start or a.state:
    print(local_service.state(TASK, PORT, start_it=a.start))
else:
    p.print_help()
