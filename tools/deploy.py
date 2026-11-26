"""Manual FTP deployment from the Git working tree.

Run only when a deployment is intended: python tools/deploy.py --upload
The VS Code FTP profile is used for credentials; no automatic sync is enabled.
"""

import argparse
import ftplib
import json
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
MODULE_DIRS = ("admin", "include", "install", "lang", "lib")
MODULE_FILES = ("include.php", "option.php")


def files_to_upload(remote_module):
    for name in MODULE_DIRS:
        for file in (ROOT / name).rglob("*"):
            if file.is_file():
                relative = file.relative_to(ROOT).as_posix()
                yield file, f"{remote_module}/{relative}"
    for name in MODULE_FILES:
        yield ROOT / name, f"{remote_module}/{name}"

    site_root = remote_module.removesuffix("/local/modules/restaurant.booking")
    for file in (ROOT / "install/components").rglob("*"):
        if file.is_file():
            relative = file.relative_to(ROOT / "install/components").as_posix()
            yield file, f"{site_root}/local/components/restaurant/{relative}"
    for file in (ROOT / "include/js").rglob("*"):
        if file.is_file():
            relative = file.relative_to(ROOT / "include/js").as_posix()
            yield file, f"{site_root}/bitrix/js/restaurant.booking/{relative}"
    for file in (ROOT / "install/admin").rglob("*"):
        if file.is_file():
            yield file, f"{site_root}/bitrix/admin/{file.name}"


def ensure_directory(ftp, directory, created):
    if directory in created:
        return
    parent = directory.rsplit("/", 1)[0]
    if parent:
        ensure_directory(ftp, parent, created)
    try:
        ftp.mkd(directory)
    except ftplib.error_perm as error:
        if not str(error).startswith("550"):
            raise
    created.add(directory)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--upload", action="store_true", help="Actually send files")
    parser.add_argument("--path", action="append", default=[], help="Only send this repository path")
    args = parser.parse_args()
    config = json.loads((ROOT / ".vscode/sftp.json").read_text(encoding="utf-8"))[0]
    if config["protocol"] != "ftp":
        raise SystemExit("This script supports the configured FTP profile only.")
    remote_module = config["remotePath"].rstrip("/")
    if not remote_module.endswith("/local/modules/restaurant.booking"):
        raise SystemExit("Unexpected module remote path; deployment stopped.")
    paths = list(files_to_upload(remote_module))
    if args.path:
        selected = [(ROOT / value).resolve() for value in args.path]
        paths = [(source, target) for source, target in paths
                 if any(source.resolve() == item or (item.is_dir() and item in source.resolve().parents)
                        for item in selected)]
        if not paths:
            raise SystemExit("No deployable files matched --path.")
    print(f"Files: {len(paths)}; bytes: {sum(p.stat().st_size for p, _ in paths)}", flush=True)
    if not args.upload:
        print("Dry run. Pass --upload to send files.", flush=True)
        return

    ftp = ftplib.FTP()
    ftp.connect(config["host"], config.get("port") or 21, timeout=30)
    ftp.login(config["username"], config["password"])
    ftp.set_pasv(True)
    created = {"", "/"}
    try:
        for index, (source, target) in enumerate(paths, 1):
            ensure_directory(ftp, target.rsplit("/", 1)[0], created)
            with source.open("rb") as stream:
                ftp.storbinary(f"STOR {target}", stream, blocksize=256 * 1024)
            if index % 100 == 0 or index == len(paths):
                print(f"Uploaded {index}/{len(paths)}", flush=True)
    finally:
        ftp.quit()


if __name__ == "__main__":
    main()
