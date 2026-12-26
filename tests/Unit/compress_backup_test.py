import gzip
import importlib.util
import pathlib
import tempfile
import unittest
from unittest import mock

spec = importlib.util.spec_from_file_location('compress_backup', pathlib.Path(__file__).resolve().parents[2] / 'scripts' / 'compress-backup.py')
backup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(backup)


class CompressBackupTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = pathlib.Path(self.directory.name) / 'backup.sql'
        self.content = b'isolated backup\n' * 2048
        self.path.write_bytes(self.content)

    def test_round_trip_and_permissions(self):
        backup.compress(str(self.path))
        archive = pathlib.Path(str(self.path) + '.gz')
        self.assertFalse(self.path.exists())
        self.assertEqual(gzip.decompress(archive.read_bytes()), self.content)
        self.assertEqual(archive.stat().st_mode & 0o077, 0)

    def test_existing_archive_preserves_both_files(self):
        archive = pathlib.Path(str(self.path) + '.gz')
        archive.write_bytes(b'existing')
        with self.assertRaises(OSError):
            backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)
        self.assertEqual(archive.read_bytes(), b'existing')

    def test_failed_verification_preserves_original_and_cleans_temporary(self):
        with mock.patch.object(backup, 'digest', side_effect=[b'a', b'b']):
            with self.assertRaises(ValueError):
                backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)
        self.assertFalse(list(self.path.parent.rglob('archive.tmp')))

    def test_low_disk_preserves_original(self):
        with mock.patch.object(backup.shutil, 'disk_usage', return_value=type('Space', (), {'free': 0})()):
            with self.assertRaises(OSError):
                backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)

    def test_hardlinked_file_is_not_processed(self):
        other = self.path.parent / 'other.sql'
        try:
            other.hardlink_to(self.path)
        except (OSError, NotImplementedError):
            self.skipTest('hard links unavailable')
        with self.assertRaises(ValueError):
            backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)
        self.assertEqual(other.read_bytes(), self.content)

    def test_matching_existing_archive_recovers_and_reruns_safely(self):
        archive = pathlib.Path(str(self.path) + '.gz')
        archive.write_bytes(gzip.compress(self.content))
        backup.compress(str(self.path))
        self.assertFalse(self.path.exists())
        self.assertEqual(gzip.decompress(archive.read_bytes()), self.content)
        backup.compress(str(self.path))

    def test_valid_but_different_archive_preserves_both(self):
        archive = pathlib.Path(str(self.path) + '.gz')
        data = gzip.compress(b'different')
        archive.write_bytes(data)
        with self.assertRaises(ValueError):
            backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)
        self.assertEqual(archive.read_bytes(), data)

    def test_missing_original_requires_completion_proof(self):
        archive = pathlib.Path(str(self.path) + '.gz')
        archive.write_bytes(gzip.compress(self.content))
        self.path.unlink()
        with self.assertRaises(FileNotFoundError):
            backup.compress(str(self.path))
        self.assertTrue(archive.exists())

    def test_interrupted_marker_initialization_recovers(self):
        import hashlib
        work = self.path.parent / ('.backup-compress-' + hashlib.sha256(self.path.name.encode()).hexdigest())
        work.mkdir(mode=0o700)
        (work / 'marker').write_bytes(backup.MARKER[:5])
        backup.compress(str(self.path))
        self.assertEqual(gzip.decompress(pathlib.Path(str(self.path) + '.gz').read_bytes()), self.content)

    def test_unrecognized_recovery_directory_is_never_cleaned(self):
        import hashlib
        work = self.path.parent / ('.backup-compress-' + hashlib.sha256(self.path.name.encode()).hexdigest())
        work.mkdir(mode=0o700)
        (work / 'marker').write_bytes(b'unrecognized')
        (work / 'archive.tmp').write_bytes(b'keep')
        with self.assertRaises(ValueError):
            backup.compress(str(self.path))
        self.assertEqual((work / 'archive.tmp').read_bytes(), b'keep')
        self.assertEqual(self.path.read_bytes(), self.content)

    def test_write_failure_leaves_original_and_no_partial_archive(self):
        with mock.patch.object(backup.shutil, 'copyfileobj', side_effect=OSError('disk full')):
            with self.assertRaises(OSError):
                backup.compress(str(self.path))
        self.assertEqual(self.path.read_bytes(), self.content)
        self.assertFalse(pathlib.Path(str(self.path) + '.gz').exists())
        self.assertFalse(list(self.path.parent.rglob('archive.tmp')))

    def test_locked_recovery_directory_prevents_concurrent_cleanup(self):
        backup.compress(str(self.path))
        self.path.write_bytes(self.content)
        work = next(self.path.parent.glob('.backup-compress-*'))
        temporary = work / 'archive.tmp'
        temporary.write_bytes(b'active')
        import fcntl
        with (work / 'lock').open('r+b') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(BlockingIOError):
                backup.compress(str(self.path))
            self.assertEqual(temporary.read_bytes(), b'active')

    def test_sigkill_at_each_commit_stage_can_be_retried(self):
        import os
        import signal
        for stage in ('directory_created', 'writing', 'linked', 'before_unlink', 'after_unlink'):
            with self.subTest(stage=stage), tempfile.TemporaryDirectory() as directory:
                path = pathlib.Path(directory) / 'fixture.sql'
                path.write_bytes(self.content)
                pid = os.fork()
                if pid == 0:
                    kill = lambda: os.kill(os.getpid(), signal.SIGKILL)
                    if stage == 'directory_created':
                        original_mkdir = backup.os.mkdir
                        def interrupted_mkdir(*args, **kwargs):
                            original_mkdir(*args, **kwargs)
                            kill()
                        backup.os.mkdir = interrupted_mkdir
                    elif stage == 'writing':
                        def interrupted_copy(source, output, length):
                            output.write(source.read(16))
                            kill()
                        backup.shutil.copyfileobj = interrupted_copy
                    elif stage == 'linked':
                        original_link = backup.os.link
                        def interrupted_link(*args, **kwargs):
                            original_link(*args, **kwargs)
                            kill()
                        backup.os.link = interrupted_link
                    else:
                        original_unlink = backup.os.unlink
                        def interrupted_unlink(name, *args, **kwargs):
                            if str(name) == str(path):
                                if stage == 'after_unlink': original_unlink(name, *args, **kwargs)
                                kill()
                            return original_unlink(name, *args, **kwargs)
                        backup.os.unlink = interrupted_unlink
                    backup.compress(str(path))
                    os._exit(1)
                _, status = os.waitpid(pid, 0)
                self.assertTrue(os.WIFSIGNALED(status))
                self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
                if path.exists(): self.assertEqual(path.read_bytes(), self.content)
                backup.compress(str(path))
                self.assertFalse(path.exists())
                self.assertEqual(gzip.decompress(pathlib.Path(str(path) + '.gz').read_bytes()), self.content)
                self.assertFalse(list(path.parent.rglob('archive.tmp')))


if __name__ == '__main__':
    unittest.main()
