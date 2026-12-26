#!/usr/bin/env python3
"""Compress a backup with a per-backup recovery directory and lock (Linux)."""
import fcntl
import gzip
import hashlib
import os
import shutil
import stat
import sys

MARKER = b'finance-insight-backup-compress-v1\n'


def digest(stream):
    result = hashlib.sha256()
    for chunk in iter(lambda: stream.read(1024 * 1024), b''):
        result.update(chunk)
    return result.digest()


def identity(info):
    return info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns


def regular(path, links=1):
    info = os.lstat(path)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_nlink != links:
        raise ValueError('unsafe file: ' + os.path.basename(path))
    return info


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def open_verified(path):
    before = regular(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    stream = os.fdopen(fd, 'rb')
    if identity(os.fstat(fd)) != identity(before):
        stream.close()
        raise OSError('file changed')
    return stream, before


def matching_archive(path, destination, original):
    source, source_info = open_verified(path)
    compressed, archive_info = open_verified(destination)
    with source, compressed:
        if identity(source_info) != identity(original):
            raise OSError('backup changed')
        with gzip.GzipFile(fileobj=compressed, mode='rb') as archive:
            source_hash = digest(source)
            if source_hash != digest(archive):
                raise ValueError('archive does not match backup')
        if identity(os.fstat(source.fileno())) != identity(source_info) or identity(os.fstat(compressed.fileno())) != identity(archive_info):
            raise OSError('backup or archive changed')
    if identity(regular(path)) != identity(original):
        raise OSError('backup changed')
    if identity(regular(destination)) != identity(archive_info):
        raise OSError('archive changed')
    return source_hash.hex()


def write_completion(work, value):
    temporary = os.path.join(work, 'completion.tmp')
    target = os.path.join(work, 'completion')
    if os.path.lexists(temporary):
        regular(temporary)
        os.unlink(temporary)
    fd = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'wb') as stream:
        stream.write((value + '\n').encode('ascii'))
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(temporary, target)
    sync_directory(work)


def compress(path):
    path = os.path.abspath(path)
    directory = os.path.dirname(path)
    if os.path.realpath(directory) != directory or os.path.basename(path) in ('', '.', '..'):
        raise ValueError('unsafe backup path')
    destination = path + '.gz'
    key = hashlib.sha256(os.fsencode(os.path.basename(path))).hexdigest()
    work = os.path.join(directory, '.backup-compress-' + key)
    try:
        os.mkdir(work, 0o700)
    except FileExistsError:
        pass
    info = os.lstat(work)
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o700:
        raise ValueError('unsafe recovery directory')
    lock_path = os.path.join(work, 'lock')
    lock_fd = os.open(lock_path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    try:
        lock_info = os.fstat(lock_fd)
        if not stat.S_ISREG(lock_info.st_mode) or lock_info.st_uid != os.geteuid() or lock_info.st_nlink != 1:
            raise ValueError('unsafe recovery lock')
        fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        marker = os.path.join(work, 'marker')
        if not os.path.lexists(marker):
            if set(os.listdir(work)) != {'lock'}:
                raise ValueError('unknown recovery directory')
            fd = os.open(marker, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            os.close(fd)
        with open_verified(marker)[0] as stream:
            content = stream.read(128)
        if content != MARKER:
            if not MARKER.startswith(content) or set(os.listdir(work)) != {'marker', 'lock'}:
                raise ValueError('unknown recovery directory')
            fd = os.open(marker, os.O_WRONLY | os.O_TRUNC | os.O_NOFOLLOW)
            with os.fdopen(fd, 'wb') as out:
                out.write(MARKER)
                out.flush()
                os.fsync(out.fileno())
            sync_directory(work)
        temporary = os.path.join(work, 'archive.tmp')
        if os.path.lexists(temporary):
            temp_info = os.lstat(temporary)
            links = temp_info.st_nlink
            if links == 2:
                dest_info = os.lstat(destination)
                if (temp_info.st_dev, temp_info.st_ino) != (dest_info.st_dev, dest_info.st_ino):
                    raise ValueError('unknown temporary archive')
            elif links != 1:
                raise ValueError('unknown temporary archive')
            regular(temporary, links)
            os.unlink(temporary)
            sync_directory(work)
        if not os.path.lexists(path):
            if not os.path.lexists(destination):
                raise FileNotFoundError('original backup and archive are missing')
            with open_verified(os.path.join(work, 'completion'))[0] as proof:
                expected = proof.read(128).strip()
            if len(expected) != 64 or any(c not in b'0123456789abcdef' for c in expected):
                raise ValueError('invalid completion proof')
            with open_verified(destination)[0] as compressed:
                with gzip.GzipFile(fileobj=compressed, mode='rb') as archive:
                    if digest(archive).hex().encode('ascii') != expected:
                        raise ValueError('archive does not match completion proof')
            print('Original already removed; archive matches completion proof:', os.path.basename(destination))
            return
        original = regular(path)
        if os.path.realpath(path) != path:
            raise ValueError('unsafe backup path')
        if os.path.lexists(destination):
            matching_archive(path, destination, original)
        else:
            if shutil.disk_usage(directory).free < original.st_size + 1024 * 1024:
                raise OSError('insufficient free space for a temporary archive')
            fd = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            try:
                with os.fdopen(fd, 'wb') as output, open_verified(path)[0] as source:
                    with gzip.GzipFile(fileobj=output, mode='wb', mtime=0) as archive:
                        shutil.copyfileobj(source, archive, 1024 * 1024)
                    output.flush()
                    os.fsync(output.fileno())
                matching_archive(path, temporary, original)
                os.link(temporary, destination, follow_symlinks=False)
                sync_directory(directory)
                os.unlink(temporary)
                sync_directory(work)
            finally:
                if os.path.lexists(temporary):
                    os.unlink(temporary)
        # Verify again before deleting the source, including on a resumed execution.
        verified = matching_archive(path, destination, original)
        write_completion(work, verified)
        matching_archive(path, destination, original)
        os.unlink(path)
        sync_directory(directory)
        print('Compressed and verified:', os.path.basename(path))
    finally:
        os.close(lock_fd)


if __name__ == '__main__':
    if not sys.platform.startswith('linux'):
        sys.exit('Linux parent-death protection is required')
    import ctypes
    import signal
    parent = os.getppid()
    libc = ctypes.CDLL(None, use_errno=True)
    if parent == 1 or libc.prctl(1, signal.SIGKILL, 0, 0, 0) != 0 or os.getppid() != parent:
        sys.exit('parent-death protection unavailable')
    if len(sys.argv) != 2:
        sys.exit('Usage: compress-backup.py BACKUP')
    try:
        compress(sys.argv[1])
    except (OSError, ValueError, EOFError) as error:
        sys.exit(str(error))
