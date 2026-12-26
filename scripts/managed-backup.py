#!/usr/bin/env python3
"""Create one managed snapshot, then invoke the existing verified compressor."""
import ctypes
import importlib.util
import json
import os
import signal
import sys
import time

parent = os.getppid()
if not sys.platform.startswith('linux') or parent == 1 or ctypes.CDLL(None, use_errno=True).prctl(1, signal.SIGKILL, 0, 0, 0) != 0 or os.getppid() != parent:
    sys.exit('parent protection unavailable')

def load(name, filename):
    spec = importlib.util.spec_from_file_location(name, os.path.join(os.path.dirname(__file__), filename))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

try:
    request = json.load(sys.stdin)
    snapshot = load('snapshot', 'backup-snapshot.py')
    path = request['path']
    if request['driver'] == 'sqlite':
        snapshot.snapshot_sqlite(request['database'], path, time.monotonic() + request['timeout'], request['max_bytes'])
    elif request['driver'] == 'mysql':
        snapshot.snapshot_mariadb(path, request['connection'], request['max_bytes'], request['timeout'])
    else:
        raise ValueError('unsupported driver')
    load('compress', 'compress-backup.py').compress(path)
except Exception:
    sys.exit('managed backup failed')
