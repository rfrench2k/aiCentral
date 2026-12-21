"""
local_service.py - the one on-demand service pattern of the local models that keep their model loaded between uses
(voice_clone.py, voice_feel.py, sound_make.py). Standard library only, so any model's own Python can use it.

A service runs only while it is used: a scheduled task (as SYSTEM, no start-up trigger) starts "<script> --serve"; it
loads its model, then answers only this computer (127.0.0.1:<port>), one request at a time; after idle_minutes unused it
ends, so the graphics card and the memory are free again. AI Central asks "--state" / "--start" (ai_localService), and
the script's normal run hands its request to the service, starting it first.

Two big models never share the graphics card: a service that starts first ends the ones it must not share it with
(give_way: their ports, from PORTS), each after the request it is on. The dictation service (dictation_service.py) is
the exception that stays loaded while unused: every other service ends it first, and never the other way round. Only a
talk keeps it beside the voice (keep_dictation: the two fit, includes/talk.php).

    listening(port)                        is it answering
    task_running(task)                     the task runs (loading the model, not answering yet)
    start(task, port, give_way)            runs the task unless it is answering (the give_way services end first)
    state(task, port, start_it, give_way)  'ready' | 'starting' | 'off' (what --state / --start print)
    serve(port, idle_minutes, handle)      the service: handle(request dict) -> answer dict, one at a time
    stop(port)                             asks it to end now (after the request it is on, or once its model has loaded), e.g. before a heavy job
                                           needs the whole graphics card ("--stop")
    call(port, task, request, wait, timeout, give_way)   a request to the service, starting it first; None when it
                                           cannot be reached
"""
import json
import os
import socket
import subprocess
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORTS = {"voice": 8765, "feel": 8766, "sfx": 8767, "dictation": 8768, "talk": 8769}      # each service's port, on this computer only (also AI_LOCAL_SERVICE_PORTS in includes/config.php)
TASKS = {       # the scheduled task that starts each (as SYSTEM; the website may run it)
    PORTS["voice"]: "AI Central - Voice service",
    PORTS["feel"]: "AI Central - Feeling voice service",
    PORTS["sfx"]: "AI Central - Sound effects service",
    PORTS["dictation"]: "AI Central - Dictation service",
    PORTS["talk"]: "AI Central - Talk service",             # also AI_TALK_TASK in includes/config.php
}
LOAD_MAX = 420          # seconds a model may take to load (sound effects, from a slow disk, take the longest: up to 400); after that it hangs
VOICES = (PORTS["voice"], PORTS["feel"])                # the voice services (they may share the card with each other)


def listening(port):
    try:
        socket.create_connection(("127.0.0.1", port), timeout=0.2).close()
        return True
    except OSError:
        return False


def task_running(task):
    r = subprocess.run(["schtasks", "/query", "/tn", task, "/fo", "csv", "/nh"], capture_output=True, text=True)
    return "Running" in r.stdout


def start(task, port, give_way=(), keep_dictation=False):
    if not listening(port):
        for p in tuple(give_way) + ((PORTS["dictation"],) if port != PORTS["dictation"] and not keep_dictation else ()):     # dictation gives way to every other service
            stop(p)
        subprocess.run(["schtasks", "/run", "/tn", task], capture_output=True)


def state(task, port, start_it=False, give_way=(), keep_dictation=False):
    if start_it:
        start(task, port, give_way, keep_dictation)
    return "ready" if listening(port) else ("starting" if start_it or task_running(task) else "off")


def serve(port, idle_minutes, handle):
    """Answers POSTed JSON requests with handle(request) (called one at a time); ends after idle_minutes unused."""
    lock = threading.Lock()
    used = [time.time()]

    def idle_watch():
        while True:
            time.sleep(30)
            with lock:
                if time.time() - used[0] > idle_minutes * 60:
                    os._exit(0)          # unused: the service ends, the graphics card and memory are free

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *a):
            pass

        def do_POST(self):
            try:
                j = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0))) or b"{}")
                if j.get("keep"):           # still wanted (a talk is open): the unused time starts again
                    used[0] = time.time()
                    self.send_response(200)
                    self.send_header("Content-Length", "0")
                    self.end_headers()
                    return
                if j.get("stop"):
                    with lock:          # after the request it is on
                        self.send_response(200)
                        self.end_headers()
                        os._exit(0)
                with lock:
                    try:
                        out = handle(j)
                    finally:
                        used[0] = time.time()
                body, code = json.dumps(out).encode(), 200
            except Exception as e:
                body, code = json.dumps({"error": str(e)}).encode(), 500
            self.send_response(code)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

    threading.Thread(target=idle_watch, daemon=True).start()
    ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()


def stop(port):
    end = time.time() + LOAD_MAX
    while not listening(port):
        if not task_running(TASKS[port]):
            return "off"
        if time.time() > end:           # it hangs: ended from outside, so the graphics card is free
            subprocess.run(["schtasks", "/end", "/tn", TASKS[port]], capture_output=True)
            return "starting" if task_running(TASKS[port]) else "off"
        time.sleep(1)                   # still loading its model: it can only be asked once it answers
    try:
        urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{port}/", data=b'{"stop": true}', headers={"Content-Type": "application/json"}), timeout=600).read()
    except (urllib.error.URLError, ConnectionError, TimeoutError, OSError):
        pass        # it ended before answering
    return "off" if not listening(port) else "ready"


def call(port, task, request, wait=90, timeout=600, give_way=()):
    """The service's answer to one request, starting it first (waiting up to `wait` s); None when it cannot be reached.
    The service's own error stops the script (SystemExit with its message)."""
    if not listening(port):
        start(task, port, give_way)
        for _ in range(wait):
            if listening(port):
                break
            time.sleep(1)
    try:
        req = urllib.request.Request(f"http://127.0.0.1:{port}/", data=json.dumps(request).encode(), headers={"Content-Type": "application/json"})
        return json.loads(urllib.request.urlopen(req, timeout=timeout).read())
    except urllib.error.HTTPError as e:
        raise SystemExit("service: " + json.loads(e.read() or b"{}").get("error", str(e)))
    except TimeoutError:        # it is there but busy: loading a second copy of the model here would only make it worse
        raise SystemExit(f"service: no answer in {timeout} s")
    except (urllib.error.URLError, ConnectionError):
        return None
