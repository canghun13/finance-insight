import gzip
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile
import unittest


class ManagedBackupTest(unittest.TestCase):
    def test_sqlite_snapshot_is_compressed_and_restorable(self):
        with tempfile.TemporaryDirectory() as directory:
            source = os.path.join(directory, 'source.sqlite')
            output = os.path.join(directory, 'managed.sqlite')
            db = sqlite3.connect(source)
            db.execute('create table fixture (value integer)')
            db.execute('insert into fixture values (42)')
            db.commit()
            db.close()
            worker = Path(__file__).parents[2] / 'scripts' / 'managed-backup.py'
            request = {'path': output, 'driver': 'sqlite', 'database': source, 'timeout': 30, 'max_bytes': 1048576}
            result = subprocess.run(['python3', str(worker)], input=json.dumps(request), text=True, capture_output=True, timeout=40)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertFalse(os.path.exists(output))
            restored = os.path.join(directory, 'restore.sqlite')
            with gzip.open(output + '.gz', 'rb') as stream, open(restored, 'wb') as copy:
                copy.write(stream.read())
            db = sqlite3.connect(restored)
            try:
                self.assertEqual((42,), db.execute('select value from fixture').fetchone())
            finally:
                db.close()


if __name__ == '__main__':
    unittest.main()
