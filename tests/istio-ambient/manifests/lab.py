"""The stand-in of the lab: `serve` answers HTTP and TCP with what it sees of the caller, `watch` keeps calling targets
and prints when one stops and starts to answer."""
import http.server
import json
import os
import socket
import sys
import threading
import time
import urllib.error
import urllib.request

NAME = os.environ.get("HOSTNAME", "")


class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    # One segment per answer: without both, Nagle and the delayed ACK add 40 ms.
    disable_nagle_algorithm = True
    wbufsize = -1

    def do_GET(self):
        body = json.dumps({"pod": NAME, "peer": self.client_address[0], "xff": self.headers.get("X-Forwarded-For")}).encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


def greet(connection, address):
    # The server speaks first, as PostgreSQL and SMTP servers may.
    with connection:
        connection.sendall(f"{NAME} {address[0]}\n".encode())
        while data := connection.recv(1024):
            connection.sendall(data)


def serve():
    listener = socket.create_server(("", 9000), backlog=128)

    def accept():
        while True:
            threading.Thread(target=greet, args=listener.accept(), daemon=True).start()

    threading.Thread(target=accept, daemon=True).start()
    http.server.ThreadingHTTPServer(("", 8080), Handler).serve_forever()


def say(*words):
    # One write per line, or the lines of the threads mix.
    sys.stdout.write(" ".join(str(word) for word in (int(time.time() * 1000), *words)) + "\n")
    sys.stdout.flush()


def new_connection(target):
    host, _, path = target.partition("/")
    try:
        urllib.request.urlopen(f"http://{host}/{path}", timeout=1).read()
    except urllib.error.HTTPError as error:
        # Traefik answers 502 to 504 when it does not reach the pod.
        if error.code >= 500:
            raise


class Held:
    """One connection that stays open, as a database session does."""

    def __init__(self):
        self.connection = None

    def __call__(self, target):
        try:
            if self.connection is None:
                host, _, port = target.partition(":")
                self.connection = socket.create_connection((host, int(port)), timeout=1)
                self.connection.recv(1024)
            self.connection.settimeout(3)
            self.connection.sendall(b"ping\n")
            if not self.connection.recv(1024):
                raise ConnectionError("closed by the peer")
        except OSError:
            if self.connection:
                self.connection.close()
            self.connection = None
            raise


def watch(name, kind, target):
    # An outage lasts from the start of the first call that fails, or that takes a second, to the end of the first that
    # succeeds: no timeout covers a name lookup, which may hang and then answer.
    call = Held() if kind == "held" else new_connection
    down = None
    while True:
        began = int(time.time() * 1000)
        try:
            call(target)
            if not down and int(time.time() * 1000) - began >= 1000:
                down = began
                say(name, "down", "slow")
            if down:
                say(name, "up", int(time.time() * 1000) - down)
                down = None
        except Exception as error:
            if not down:
                down = began
                say(name, "down", repr(error)[:120])
        time.sleep(0.2)


if sys.argv[1] == "serve":
    serve()
for argument in sys.argv[2:]:
    threading.Thread(target=watch, args=argument.split("="), daemon=True).start()
say("watch", "started", *(argument.split("=")[0] for argument in sys.argv[2:]))
threading.Event().wait()
