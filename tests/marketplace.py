import hashlib
import sys
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from marketplace import REQUIRED, check_paths, validate, verify


class PackageTests(unittest.TestCase):
    def test_partner_uri(self):
        installer = (Path(__file__).resolve().parents[1] / 'install/index.php').read_bytes()
        validate('install/index.php', installer)
        with self.assertRaisesRegex(ValueError, 'PARTNER_URI'):
            validate('install/index.php', installer.replace(b'https://github.com/TRUEPiero', b''))

    def test_release_paths(self):
        check_paths(REQUIRED)
        for path in ['admin/debug.log', 'lib/.env', 'tools/transfer.php', 'tests/a.php',
                     'include/../secret', 'lib/iiko/sync.php', 'INCLUDE.PHP']:
            with self.assertRaises(ValueError):
                check_paths([*REQUIRED, path])

    def test_missing_translation(self):
        with TemporaryDirectory() as folder:
            path = Path(folder) / 'candidate.zip'
            with ZipFile(path, 'w') as archive:
                archive.writestr('.last_version/lang/ru/options.php', b'<?php')
            with self.assertRaisesRegex(ValueError, 'Locale mismatch'):
                verify(path, {'lang/ru/options.php': hashlib.sha256(b'<?php').hexdigest()})

    def test_bad_content(self):
        for value in [b'/rest/42/abcdefghijklmnop/', b'client_secret = "abcdefghijklmnop"',
                      b'restaurant.booking', b'iiko', b'r_keeper']:
            with self.assertRaises(ValueError):
                validate('include.php', value)
        with self.assertRaises(ValueError):
            validate('install/index.php', b'class another_module {}')

    def test_invalid_archive(self):
        hashes = {'include.php': hashlib.sha256(b'<?php').hexdigest()}
        with TemporaryDirectory() as folder:
            path = Path(folder) / 'candidate.zip'
            for entries in [{}, {'include.php': b'changed'}, {'include.php': b'<?php', 'logs.txt': b'log'}]:
                with ZipFile(path, 'w') as archive:
                    for name, value in entries.items():
                        archive.writestr('.last_version/' + name, value)
                with self.assertRaises(ValueError):
                    verify(path, hashes)


if __name__ == '__main__':
    unittest.main()
