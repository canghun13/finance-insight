#!/usr/bin/env python3
"""Create a consistent SQLite snapshot for the backup orchestration layer."""
import os
import sqlite3
import stat
import time
import subprocess
from contextlib import closing
from urllib.parse import quote


def snapshot_sqlite(source, destination, deadline, max_bytes=None):
    """Copy via SQLite's online backup API; never overwrite an existing file."""
    if not os.path.isabs(source) or os.path.realpath(source) != source:
        raise ValueError('unsafe_source')
    info = os.lstat(source)
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError('unsafe_source')
    directory = os.path.dirname(destination)
    if not os.path.isabs(destination) or os.path.realpath(directory) != directory or source == destination:
        raise ValueError('unsafe_destination')
    fd = os.open(destination, os.O_CREAT | os.O_EXCL | os.O_WRONLY | getattr(os, 'O_NOFOLLOW', 0), 0o600)
    os.close(fd)
    try:
        with closing(sqlite3.connect('file:' + quote(source, safe='/') + '?mode=ro', uri=True)) as original:
            with closing(sqlite3.connect(destination)) as copy:
                def progress(_status, _remaining, _total):
                    if time.monotonic() >= deadline:
                        raise TimeoutError('backup_timeout')
                    if max_bytes is not None and os.path.getsize(destination) > max_bytes:
                        raise OSError('backup_size_limit')
                original.backup(copy, pages=128, progress=progress, sleep=0.05)
                if copy.execute('PRAGMA integrity_check').fetchone() != ('ok',):
                    raise ValueError('snapshot_integrity')
        with open(destination, 'rb') as stream:
            os.fsync(stream.fileno())
    except BaseException:
        os.unlink(destination)
        raise


def snapshot_mariadb(destination, connection, max_bytes, timeout):
    """Dump a caller-validated transactional schema without exposing its password in argv."""
    import resource
    import ctypes
    import signal
    directory = os.path.dirname(destination)
    if not os.path.isabs(destination) or os.path.realpath(directory) != directory:
        raise ValueError('unsafe_destination')
    if not isinstance(max_bytes, int) or max_bytes < 1 or timeout <= 0:
        raise ValueError('invalid_limit')
    database = connection['database']
    if not database or not all(c.isascii() and (c.isalnum() or c in '_$-') for c in database):
        raise ValueError('invalid_database')
    args = ['mariadb-dump', '--no-defaults', '--single-transaction', '--quick',
            '--skip-lock-tables', '--skip-add-locks', '--no-tablespaces',
            '--host=' + connection['host'], '--port=' + str(connection['port']),
            '--user=' + connection['username'], '--', database]
    environment = os.environ.copy()
    environment['MYSQL_PWD'] = connection['password']
    fd = os.open(destination, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, 'wb') as output:
            def protect_child():
                parent = os.getppid()
                if parent == 1 or ctypes.CDLL(None, use_errno=True).prctl(1, signal.SIGKILL, 0, 0, 0) != 0 or os.getppid() != parent:
                    os._exit(127)
                resource.setrlimit(resource.RLIMIT_FSIZE, (max_bytes, max_bytes))
            result = subprocess.run(args, stdout=output, stderr=subprocess.DEVNULL, env=environment,
                                    timeout=timeout, check=False, preexec_fn=protect_child)
            if result.returncode != 0:
                raise RuntimeError('database_dump_failed')
            output.flush()
            os.fsync(output.fileno())
    except BaseException:
        os.unlink(destination)
        raise
