#!/usr/bin/env python3
"""Discover and install immutable chim releases on a managed Linux host."""

import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile

REPOSITORY = "Dwemer-Dynamics/CHIM"
RELEASE_REPOSITORY = f"github.com/{REPOSITORY}"
PACKAGE = "chim-server.tar.gz"
STABLE_TAG = re.compile(r"v(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})")
SHA256 = re.compile(r"sha256:([a-f0-9]{64})")
MAX_PACKAGE_BYTES = 512 * 1024 * 1024
MAX_EXPANDED_BYTES = 2 * 1024 * 1024 * 1024
MAX_PACKAGE_ENTRIES = 50_000


def run(*command, capture=False):
    """Run a fixed command without shell interpretation."""
    return subprocess.run(
        command, check=True, text=True, stdout=subprocess.PIPE if capture else None,
    ).stdout


def identity(root):
    """Read the health identity declarations without executing packaged code."""
    source = (root / "lib/ServerBuild.php").read_text(encoding="utf-8")
    fields = {"version": "unknown"}
    for field, pattern in (
        ("product_version", r"PRODUCT_VERSION = '([0-9.]+)'"),
        ("protocol", r"PROTOCOL = ([0-9]{1,7})"),
        ("min_client_protocol", r"MIN_CLIENT_PROTOCOL = ([0-9]{1,7})"),
    ):
        match = re.search(r"^    public const " + pattern + ";$", source, re.MULTILINE)
        if match is None:
            raise ValueError(f"Missing packaged server identity field {field}")
        fields[field] = match[1] if field == "product_version" else int(match[1])
    stamp = root / "build-info.json"
    if stamp.is_file() and stamp.stat().st_size <= 4096:
        try:
            value = json.loads(stamp.read_text(encoding="utf-8"))
        except ValueError:
            value = None
        if isinstance(value, dict):
            fields["version"] = value.get("version", "unknown")
    return fields


def discover(pages, installed):
    """Select by stable SemVer, independently of publication date or build SHA."""
    current = STABLE_TAG.fullmatch("v" + installed)
    if current is None:
        raise ValueError("Installed product version is invalid")
    current_version = tuple(map(int, current.groups()))
    candidates = {}
    for page in pages:
        for release in page:
            if release.get("draft") is not False or release.get("prerelease") is not False:
                continue
            tag = release.get("tag_name")
            match = STABLE_TAG.fullmatch(tag or "")
            if match is None:
                continue
            version = tuple(map(int, match.groups()))
            if version > current_version:
                if version in candidates:
                    raise ValueError(f"Duplicate stable release {tag}")
                candidates[version] = release
    if not candidates:
        return None
    release = candidates[max(candidates)]
    assets = [asset for asset in release.get("assets", []) if asset.get("name") == PACKAGE]
    if release.get("immutable") is not True or len(assets) != 1:
        raise ValueError("Newest stable release requires an immutable release and one server package")
    digest = SHA256.fullmatch(assets[0].get("digest") or "")
    size = assets[0].get("size")
    if digest is None or type(size) is not int or not 0 < size <= MAX_PACKAGE_BYTES:
        raise ValueError("Official server package has invalid integrity metadata")
    return release["tag_name"], digest[1], size


def find_release(installed):
    """Read all release pages from the pinned repository."""
    pages = run(
        "gh", "api", "--hostname", "github.com",
        f"repos/{REPOSITORY}/releases?per_page=100", "--paginate", "--slurp",
        capture=True,
    )
    return discover(json.loads(pages), installed)


def extract_package(archive, stage, expected_digest, expected_size):
    """Verify the compressed bytes before extracting regular files and directories."""
    if archive.stat().st_size != expected_size:
        raise ValueError("Downloaded package size differs from the official release")
    with archive.open("rb") as stream:
        if hashlib.file_digest(stream, "sha256").hexdigest() != expected_digest:
            raise ValueError("Downloaded package SHA-256 differs from the official release")
    total = 0
    with tarfile.open(archive, "r:gz") as package:
        for count, member in enumerate(package, 1):
            if count > MAX_PACKAGE_ENTRIES:
                raise ValueError("Server package contains too many entries")
            if member.name in (".", "./") and member.isdir():
                continue
            parts = Path(member.name).parts
            if (
                not parts or member.name.startswith("/") or ".." in parts
                or any(part == ".git" for part in parts)
                or member.issparse()
                or not (member.isdir() or member.isreg())
            ):
                raise ValueError("Server package contains an unsafe entry")
            total += member.size
            if total > MAX_EXPANDED_BYTES:
                raise ValueError("Server package exceeds the expanded size limit")
            package.extract(member, stage, filter="data")


def switch(active, target, temporary):
    """Atomically replace the live symlink without touching either version tree."""
    link = temporary / "switch"
    link.symlink_to(target, target_is_directory=True)
    os.replace(link, active)
    sync_directory(active.parent)


def sync_directory(directory):
    """Persist directory changes that the recovery record depends on."""
    fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def install(active, current, hook, release, client_protocol, min_server_protocol):
    """Keep the old release and a database snapshot until the candidate is healthy."""
    tag, digest, size = release
    root = active.parent.resolve()
    recovery = root / ".chim-update-recovery"
    if recovery.exists():
        raise ValueError(f"Resolve the interrupted server update recorded in {recovery} first")

    with tempfile.TemporaryDirectory(prefix=".chim-stage-", dir=root) as work:
        temporary = Path(work)
        commit = run("gh", "api", "--hostname", "github.com",
                     f"repos/{REPOSITORY}/commits/refs%2Ftags%2F{tag}",
                     "--jq", ".sha", capture=True).strip()
        if not re.fullmatch(r"[a-f0-9]{40}", commit):
            raise ValueError("Official release tag did not resolve to a commit")
        run("gh", "release", "download", tag, "--repo", RELEASE_REPOSITORY,
            "--pattern", PACKAGE, "--dir", work)
        run("gh", "release", "verify-asset", tag, str(temporary / PACKAGE),
            "--repo", RELEASE_REPOSITORY)
        stage = temporary / "package"
        stage.mkdir()
        extract_package(temporary / PACKAGE, stage, digest, size)
        candidate_identity = identity(stage)
        if candidate_identity["product_version"] != tag[1:]:
            raise ValueError("Packaged product version differs from the release tag")
        protocol = candidate_identity["protocol"]
        minimum = candidate_identity["min_client_protocol"]
        if not 1 <= minimum <= protocol <= 1_000_000 or (
            protocol < min_server_protocol or minimum > client_protocol
        ):
            raise ValueError("Packaged server protocol is incompatible with the configured client")
        if candidate_identity["version"] != f"git-{commit}":
            raise ValueError("Packaged build stamp differs from the official tagged commit")

        candidate = Path(tempfile.mkdtemp(prefix=f".chim-{tag}-", dir=root))
        candidate.rmdir()
        stage.rename(candidate)
        # The host hook owns service credentials, shared state and the database snapshot.
        snapshot = Path(tempfile.mkdtemp(prefix=".chim-snapshot-", dir=root))

        snapshot_ready = False

        def lifecycle(action, expected, journal=True):
            # Record rollback inputs before the hook can change the installation.
            if journal:
                draft = temporary / "recovery"
                with draft.open("w", encoding="utf-8") as record:
                    json.dump({"previous": str(current), "candidate": str(candidate),
                               "snapshot": str(snapshot), "phase": action,
                               "snapshot_ready": snapshot_ready,
                               "expected": str(expected)}, record)
                    record.flush()
                    os.fsync(record.fileno())
                os.replace(draft, recovery)
                sync_directory(root)
            try:
                run(str(hook), action, str(active), str(current), str(candidate),
                    str(snapshot), str(expected))
            except (OSError, subprocess.CalledProcessError) as error:
                raise RuntimeError(f"Lifecycle action {action} failed: {error}") from error

        try:
            lifecycle("prepare", candidate, journal=False)
        except Exception:
            shutil.rmtree(candidate, ignore_errors=True)
            shutil.rmtree(snapshot, ignore_errors=True)
            raise

        try:
            lifecycle("stop", current)
            lifecycle("backup", current)
            snapshot_ready = True
            lifecycle("migrate", candidate)
            switch(active, candidate, temporary)
            lifecycle("start", candidate)
            lifecycle("verify", candidate)
        except Exception as failure:
            try:
                # A failed start or verification can leave candidate writers running.
                if active.resolve() == candidate:
                    lifecycle("stop", candidate)
                    switch(active, current, temporary)
                if snapshot_ready:
                    lifecycle("restore", current)
                lifecycle("start", current)
                lifecycle("verify", current)
                lifecycle("resume", current)
            except Exception as rollback:
                raise RuntimeError(
                    f"{failure}. Rollback failed: {rollback}. Use {recovery}"
                ) from rollback
            recovery.unlink(missing_ok=True)
            raise RuntimeError(
                f"{failure}. Previous release restored. Candidate and snapshot kept "
                f"at {candidate} and {snapshot}"
            ) from failure

        # Once traffic can return, new writes must not be rolled back to the snapshot.
        try:
            lifecycle("resume", candidate)
        except Exception as failure:
            raise RuntimeError(
                f"Candidate verified but reopening traffic failed: {failure}. Use {recovery}"
            ) from failure
        recovery.unlink()
        sync_directory(root)
        print(f"Installed chim {tag[1:]}. Previous release and snapshot kept at {current} and {snapshot}.")


def main():
    """Separate discovery from explicit changes to a locked managed installation."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("check", "apply"))
    parser.add_argument("--channel", choices=("stable",), default="stable")
    parser.add_argument("--current", type=Path, required=True, help="Installation path")
    parser.add_argument("--lifecycle", type=Path, help="Host lifecycle executable required for apply")
    parser.add_argument("--client-protocol", type=int, default=1)
    parser.add_argument("--min-server-protocol", type=int, default=1)
    args = parser.parse_args()
    if not 1 <= args.min_server_protocol <= args.client_protocol <= 1_000_000:
        parser.error("invalid client protocol range")

    active = args.current.parent.resolve(strict=True) / args.current.name
    current = active.resolve(strict=True)
    if args.action == "check":
        recovery = active.parent / ".chim-update-recovery"
        if recovery.exists():
            raise ValueError(f"Resolve the interrupted server update recorded in {recovery} first")
        installed = identity(current)["product_version"]
        release = find_release(installed)
        print(f"Update available {release[0]}" if release else f"chim {installed} is current on stable")
        return

    if not active.is_symlink() or current.parent != active.parent.resolve():
        parser.error("apply requires a managed symlink to a sibling release directory")
    if not args.lifecycle or not args.lifecycle.is_file() or not os.access(args.lifecycle, os.X_OK):
        parser.error("apply requires a host lifecycle executable")
    if not hasattr(tarfile, "data_filter"):
        parser.error("apply requires Python with the tarfile data extraction filter")
    hook = args.lifecycle.resolve()
    lock_path = active.parent / ".chim-update.lock"
    with lock_path.open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        recovery = active.parent / ".chim-update-recovery"
        if recovery.exists():
            raise ValueError(f"Resolve the interrupted server update recorded in {recovery} first")
        current = active.resolve(strict=True)
        if not active.is_symlink() or current.parent != active.parent.resolve():
            raise ValueError("Managed installation changed while acquiring the update lock")
        installed = identity(current)["product_version"]
        release = find_release(installed)
        if release:
            install(active, current, hook, release, args.client_protocol, args.min_server_protocol)
        else:
            print(f"chim {installed} is current on stable")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, RuntimeError, subprocess.CalledProcessError, tarfile.TarError) as error:
        sys.exit(f"chim update failed: {error}")
