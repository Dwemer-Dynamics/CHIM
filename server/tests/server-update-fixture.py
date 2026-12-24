"""Exercise stable discovery and staged updates with local archives and a fake host."""

from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch
import hashlib
import json
import runpy
import tarfile

repo = Path(__file__).resolve().parents[1]
updater = runpy.run_path(str(repo / "bin/server-update.py"))
updater_globals = updater["install"].__globals__
assert updater["identity"](repo)["product_version"] == "4.0.0"
with TemporaryDirectory() as name:
    root = Path(name)
    old, active, source = (root / path for path in ("old", "current", "source"))
    old.mkdir()
    active.symlink_to(old)
    (root / "alias").symlink_to(root)
    active = root / "alias" / "current"
    (source / "lib").mkdir(parents=True)
    (source / "lib/ServerBuild.php").write_text((repo / "lib/ServerBuild.php").read_text().replace("'4.0.0'", "'4.10.0'"))
    sha = "a" * 40
    (source / "build-info.json").write_text('{"version":"git-' + sha + '"}')
    archive = root / "payload"
    with tarfile.open(archive, "w:gz") as package:
        package.add(source / "lib", arcname="lib")
        package.add(source / "build-info.json", arcname="build-info.json")
    data = archive.read_bytes()
    digest = hashlib.sha256(data).hexdigest()
    release = {"tag_name":"v4.10.0","draft":False,"prerelease":False,"immutable":True,
               "assets":[{"name":updater["PACKAGE"],"digest":"sha256:"+digest,"size":len(data)}]}
    found = updater["discover"]([[dict(release, tag_name="v4.9.9"), dict(release, tag_name="v9.0.0", prerelease=True)], [release]], "4.0.0")
    assert found == ("v4.10.0", digest, len(data))
    assert updater["discover"]([[release]], "4.10.0") is None
    def rejects(error, call):
        """Confirm the fixture exercised the expected failure path."""
        try:
            call()
        except error as exc:
            return str(exc)
        raise AssertionError("Expected " + error.__name__)
    rejects(ValueError, lambda: updater["discover"]([[dict(release, immutable=False)]], "4.0.0"))
    rejects(ValueError, lambda: updater["extract_package"](archive, source, "b"*64, len(data)))
    calls, real_run = [], updater["run"]
    failing_phase = "verify"
    def run(*cmd, capture=False):
        """Use a local archive and record host actions instead of executing them."""
        if cmd[:3] == ("gh", "release", "download"):
            (Path(cmd[-1]) / updater["PACKAGE"]).write_bytes(data)
        elif cmd[:3] == ("gh", "release", "verify-asset"):
            assert Path(cmd[4]).read_bytes() == data
        elif cmd[:2] == ("gh", "api"):
            return sha
        elif cmd[0] == "/fixture-hook":
            calls.append(cmd[1])
            if cmd[1] == failing_phase and (cmd[1] == "migrate" or active.resolve() != old):
                raise RuntimeError("fixture startup failure")
        else:
            return real_run(*cmd, capture=capture)
    with patch.dict(updater_globals, run=run):
        rejects(ValueError, lambda: updater["install"](active, old, Path("/fixture-hook"), found, 1, 2))
        assert calls == []
        assert "Previous release restored" in rejects(RuntimeError, lambda: updater["install"](active, old, Path("/fixture-hook"), found, 1, 1))
        assert calls == ["prepare","stop","backup","migrate","start","verify","stop","restore","start","verify","resume"]
        assert active.resolve() == old and not (root / ".chim-update-recovery").exists()
        failing_phase = "migrate"
        calls.clear()
        assert "Previous release restored" in rejects(RuntimeError, lambda: updater["install"](active, old, Path("/fixture-hook"), found, 1, 1))
        assert calls == ["prepare","stop","backup","migrate","restore","start","verify","resume"]
        assert active.resolve() == old
        failing_phase = "resume"
        calls.clear()
        assert "reopening traffic failed" in rejects(RuntimeError, lambda: updater["install"](active, old, Path("/fixture-hook"), found, 1, 1))
        record = root / ".chim-update-recovery"
        journal = json.loads(record.read_text())
        assert journal["phase"] == "resume" and journal["snapshot_ready"] is True
        assert active.resolve() == Path(journal["expected"]) != old
        assert "restore" not in calls
        record.unlink()
        active.unlink()
        active.symlink_to(old)
        failing_phase = ""
        calls.clear()
        updater["install"](active, old, Path("/fixture-hook"), found, 1, 1)
        assert updater["identity"](active.resolve())["product_version"] == "4.10.0" and old.is_dir()
        assert calls == ["prepare","stop","backup","migrate","start","verify","resume"]
print("PASS health identity, SemVer and channel selection, immutability, integrity, protocol, staged promotion and rollback")
