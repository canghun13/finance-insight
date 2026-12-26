import importlib.util
import os
from pathlib import Path
import sqlite3
import tempfile
import time
import unittest
from contextlib import closing

spec = importlib.util.spec_from_file_location('backup_snapshot', Path(__file__).parents[2] / 'scripts' / 'backup-snapshot.py')
snapshot = importlib.util.module_from_spec(spec)
spec.loader.exec_module(snapshot)


class SnapshotTest(unittest.TestCase):
    def test_online_snapshot_preserves_data_and_does_not_overwrite(self):
        with tempfile.TemporaryDirectory() as directory:
            source = os.path.join(directory, 'source.sqlite')
            target = os.path.join(directory, 'backup.sqlite')
            with closing(sqlite3.connect(source)) as db:
                db.execute('create table fixture (value text)')
                db.execute('insert into fixture values (?)', ('preserved',))
                db.commit()
            snapshot.snapshot_sqlite(source, target, time.monotonic() + 10)
            with closing(sqlite3.connect(target)) as db:
                self.assertEqual([('preserved',)], db.execute('select * from fixture').fetchall())
            with self.assertRaises(FileExistsError):
                snapshot.snapshot_sqlite(source, target, time.monotonic() + 10)
            with closing(sqlite3.connect(source)) as db:
                self.assertEqual([('preserved',)], db.execute('select * from fixture').fetchall())

    def test_expired_operation_removes_partial_output(self):
        with tempfile.TemporaryDirectory() as directory:
            source = os.path.join(directory, 'source.sqlite')
            target = os.path.join(directory, 'backup.sqlite')
            with closing(sqlite3.connect(source)) as db:
                db.execute('create table fixture (value text)')
            with self.assertRaises(TimeoutError):
                snapshot.snapshot_sqlite(source, target, time.monotonic() - 1)
            self.assertFalse(os.path.exists(target))


if __name__ == '__main__':
    unittest.main()
