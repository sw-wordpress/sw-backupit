"""Throw-away FTP server for the FTP storage tests (pyftpdlib, pyOpenSSL for TLS).

Usage: python ftp-server.py <plain|tls|nomlsd> <root> [certfile keyfile]
Listens on 127.0.0.1 with a random port, prints "port <n>" once ready. User "swbi", password "swbi-secret".
"""
import sys

from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import FTPHandler
from pyftpdlib.servers import FTPServer

mode, root = sys.argv[1], sys.argv[2]
authorizer = DummyAuthorizer()
authorizer.add_user("swbi", "swbi-secret", root, perm="elradfmwMT")

if mode == "tls":
    from pyftpdlib.handlers import TLS_FTPHandler

    class Handler(TLS_FTPHandler):
        pass

    Handler.certfile = sys.argv[3]
    Handler.keyfile = sys.argv[4]
    Handler.tls_control_required = True
    Handler.tls_data_required = True
else:
    class Handler(FTPHandler):
        pass

    if mode == "nomlsd":
        # An older server: no MLSD/MLST and no SIZE, the client has to parse LIST.
        Handler.proto_cmds = {k: v for k, v in FTPHandler.proto_cmds.items() if k not in ("MLSD", "MLST", "SIZE")}

Handler.authorizer = authorizer
Handler.banner = "swbi test server"
Handler.auth_failed_timeout = 0.1
server = FTPServer(("127.0.0.1", 0), Handler)
print("port %d" % server.socket.getsockname()[1], flush=True)
server.serve_forever()
