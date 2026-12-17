"""Build an isolated Marketplace candidate from the reviewed main revision."""
import argparse
import hashlib
import re
from contextlib import contextmanager
from uuid import uuid4
import json
import subprocess
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

ROOT = Path(__file__).resolve().parents[1]
OUTPUT = ROOT / 'dist' / 'truepiero.booking'
SEEDS = {'install/seed/starter-hall.json', 'install/seed/starter-garden-hall.json'}
REQUIRED = SEEDS | {
    'include.php', 'options.php', 'install/index.php', 'install/version.php',
    'install/files.php', 'install/remove.php', 'install/db/mysql/install.sql',
    'install/db/mysql/uninstall.sql', 'include/konva.LICENSE.txt', 'include/vue.LICENSE.txt',
    'lib/integrations/amocrm/sync.php', 'lib/integrations/bitrix24/sync.php',
    *(f'install/components/table.booking/templates/{name}/template.php'
      for name in ('.default', 'map-modal', 'one-screen')),
}


def check_paths(files):
    if not REQUIRED.issubset(files) or len(set(name.casefold() for name in files)) != len(files):
        raise ValueError('Missing required files or conflicting names')
    for name in files:
        if (not re.fullmatch(r'[A-Za-z0-9_./-]+', name)
                or any(part in ('', '.', '..') for part in name.split('/'))
                or name.split('/')[0] not in {'admin', 'include', 'install', 'lang', 'lib',
                                               'include.php', 'option.php', 'options.php', 'default_option.php'}
                or re.search(r'(?i)iiko|r[_-]?keeper|\.env|\.log$|\.ini$|\.bak$|/(?:tests|tools)/', name)):
            raise ValueError('Forbidden release path: ' + name)


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT)


def release_bytes(name, data):
    if name.endswith('.png'):
        return data
    text = data.decode('utf-8').replace('\r\n', '\n')
    # Preserve the Unicode character class in Konva when SiteUpdate converts the package.
    if name == 'include/js/konva.min.js':
        text = text.encode('cp1251', 'backslashreplace').decode('cp1251')
    return text.encode('utf-8')


def validate(name, data):
    if name.endswith('.png'):
        return
    text = data.decode('utf-8')
    try:
        text.encode('cp1251')
    except UnicodeEncodeError:
        raise ValueError('Not representable in CP1251: ' + name) from None
    if name in SEEDS:
        json.loads(text)
    if name == 'install/index.php':
        if 'class truepiero_booking extends CModule' not in text or '$this->MODULE_ID = "truepiero.booking"' not in text:
            raise ValueError('Unexpected module ID')
        if not re.search(r"""^\s*\$this->PARTNER_URI\s*=\s*(['"])https://github\.com/TRUEPiero\1\s*;""", text, re.M):
            raise ValueError('Missing or unexpected PARTNER_URI in install/index.php')
        text = text.replace("IsModuleInstalled('restaurant.booking')", '')
    if name == 'lib/integrations/bitrix24/fieldmapper.php':
        text = text.replace("ORIGINATOR = 'restaurant.booking'", '')
    if 'restaurant.booking' in text or re.search(r'(?i)r[_-]?keeper|iiko', '\n'.join(
            line for line in text.splitlines() if not line.lstrip().startswith('//'))):
        raise ValueError('Unexpected module reference: ' + name)
    if re.search(r'(?i)-----BEGIN [\w ]*PRIVATE KEY-----|/rest/\d+/[a-z0-9]{12,}/|'
                 r'cn532456\.tw1\.ru|(?:password|client_secret|access_token)["\x27]?\s*[:=]\s*["\x27][\w.-]{12,}["\x27]', text):
        raise ValueError('Possible credential or staging URL: ' + name)


def verify(path, hashes):
    with ZipFile(path) as package:
        expected = {'.last_version/' + name for name in hashes}
        if set(package.namelist()) != expected or len(package.namelist()) != len(expected):
            raise ValueError('Unexpected archive contents')
        for name, digest in hashes.items():
            data = package.read('.last_version/' + name)
            validate(name, data)
            if '/lang/ru/' in '/' + name or '/lang/en/' in '/' + name:
                other = re.sub(r'(^|/)lang/(ru|en)/', lambda m: m[1] + 'lang/' +
                               ('ru' if m[2] == 'en' else 'en') + '/', name)
                pattern = rb'''\$MESS\s*\[\s*['"]([^'"]+)'''
                if other not in hashes or set(re.findall(pattern, data)) != set(
                        re.findall(pattern, package.read('.last_version/' + other))):
                    raise ValueError('Locale mismatch: ' + name)
            if hashlib.sha256(data).hexdigest() != digest:
                raise ValueError(name)


@contextmanager
def temporary_archive(destination):
    # On Windows a moved ZIP retains the private temporary directory's ACL.
    path = destination.with_name(f'{destination.name}.{uuid4().hex}.tmp')
    with path.open('xb'):
        pass
    try:
        yield path
        path.replace(destination)
    finally:
        path.unlink(missing_ok=True)


def build(workspace=False):
    revision = git('rev-parse', 'main').decode().strip()
    if workspace and git('branch', '--show-current').strip() != b'main':
        raise ValueError('Use main for the release candidate')
    listing = 'tools/marketplace-files.txt'
    files = ((ROOT / listing).read_bytes() if workspace else git('show', revision + ':' + listing)).decode().splitlines()
    check_paths(files)
    modes = {line.split('\t', 1)[1]: line.split(' ', 1)[0]
             for line in git('ls-tree', '-r', revision).decode().splitlines()}
    hashes = {}
    OUTPUT.mkdir(parents=True, exist_ok=True)
    archive = OUTPUT / '.last_version.zip'
    with temporary_archive(archive) as temporary:
        with ZipFile(temporary, 'w') as package:
            for name in files:
                source = ROOT / name
                if ((workspace and source.resolve() != source) or
                        (not workspace and modes.get(name) not in ('100644', '100755'))):
                    raise ValueError(name)
                data = source.read_bytes() if workspace else git('show', revision + ':' + name)
                data = release_bytes(name, data)
                entry = ZipInfo('.last_version/' + name)
                entry.external_attr = 0o100644 << 16
                package.writestr(entry, data, compress_type=ZIP_DEFLATED)
                hashes[name] = hashlib.sha256(data).hexdigest()
        verify(temporary, hashes)
    manifest = dict(revision=revision, workspace=workspace, sha256=hashlib.sha256(archive.read_bytes()).hexdigest(), files=hashes)
    (OUTPUT / 'manifest.json').write_text(json.dumps(manifest, indent=2), encoding='utf-8')
    print(len(hashes), manifest['sha256'])


def bundle():
    docs = ROOT / 'docs/marketplace'
    files = ['card.md', 'description.md', 'installation.md', 'booking-135.png',
             'checklist.md', 'release.md', 'dependencies.md', 'testing.md', 'transfer.md',
             'screenshots/01-map.jpg', 'screenshots/02-table.jpg',
             'screenshots/03-date.jpg', 'screenshots/04-workspace.jpg']
    manifest = json.loads((OUTPUT / 'manifest.json').read_text(encoding='utf-8'))
    if manifest['sha256'] not in (docs / 'release.md').read_text(encoding='utf-8'):
        raise ValueError('Update release evidence for this build before packaging')
    with temporary_archive(docs / 'truepiero.booking-card.zip') as target:
        with ZipFile(target, 'w', ZIP_DEFLATED) as package:
            for name in files:
                package.write(docs / name, name)
            for name in ['.last_version.zip', 'manifest.json']:
                package.write(OUTPUT / name, name)
        with ZipFile(target) as package:
            if package.testzip() or hashlib.sha256(package.read('.last_version.zip')).hexdigest() != manifest['sha256']:
                raise ValueError('Card archive verification failed')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--workspace', action='store_true', help='Build a candidate from local changes on main')
    parser.add_argument('--bundle', action='store_true', help='Bundle the verified candidate and private release notes')
    args = parser.parse_args()
    build(args.workspace)
    if args.bundle:
        bundle()
