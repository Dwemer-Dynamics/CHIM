"""Build the CHIM installer with theme choices. It ships no chim.ini: chim.dll writes one on the first start."""

import argparse
import json
import subprocess
import xml.etree.ElementTree as ET
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

INSTALLER = Path(__file__).resolve().parent
OVERRIDE = "PrismaUI/views/CHIM/theme/override.css"
# Folder key: (FOMOD label, description). Each palette is CHIM's own style, labelled by the interface it is made to sit beside.
THEMES = {
    "Classic": ("Classic", "CHIM's own look: dark panels, a thin silver frame and gold accents in three columns. "
                           "Pick this for the default Skyrim menus or if you are not sure."),
    "Silver": ("SkyUI", "Matches the SkyUI look: two columns of compact rows, condensed lettering and silver highlights. "
                        "Pick this if you use SkyUI with its default skin."),
    "Frosthold": ("Nordic UI", "Matches the Nordic UI look: three columns of angular steel-framed buttons with bold capitals. "
                               "Pick this if you use Nordic UI."),
    "Parchment": ("Dear Diary Paper", "Matches the Dear Diary Paper look: an open journal page with red ink in two columns. "
                                      "Pick this if you use Dear Diary Paper."),
    "Candlelight": ("Dear Diary Dark Mode", "Matches the Dear Diary Dark Mode look: amber lettering on a dark journal page "
                                            "in two columns. Pick this if you use Dear Diary Dark Mode."),
    "Glass": ("Untarnished UI", "Matches the Untarnished UI look: four columns of icons over labels on a flat translucent "
                                "panel. Pick this if you use Untarnished UI."),
    "Gilded": ("Edge UI", "Matches the Edge UI look: three columns with diamond icons and fine gold rules. "
                          "Pick this if you use Edge UI."),
}
# The optional Spell Wheel VR preset ships from client/optional, outside the Core folder.
SPELL_WHEEL_VR = INSTALLER.parent / "optional/Spell Wheel VR/SKSE/Plugins/SpellWheelVR_CustomKeypress_CHIM.ini"
LEGACY_NOTE = "Disable or remove CHIM (Legacy) / AIAgent first. Install CHIM as a new mod, never into a CHIM (Legacy) folder."
# chim.ini is left out so a reinstall or update in a mod manager never replaces the player's settings.
SETTINGS_NOTE = (
    "CHIM writes its settings file, SKSE/Plugins/chim.ini, the first time the game starts, and adds new settings "
    "after an update without changing yours. In MO2 it appears in the Overwrite folder; you can move it into its "
    "own mod, such as CHIM Settings. Set the server address (ApiUrl) in CHIM Settings in game or in chim.ini."
)


def check_release(core: Path, skqe_w: Path, data: Path) -> None:
    """Refuse a package whose CHIM.esp or scripts skqe-w finds broken.

    The plugin may have no error or warning. Script and other asset findings of tier 3
    (serious) or 4 (critical) refuse it; tier 2 findings are listed and allowed.
    """
    plugin = subprocess.run([str(skqe_w), "check", str(core / "CHIM.esp"), "--data", str(data), "--validation", "warning",
                             "--json"], capture_output=True, text=True, encoding="utf-8")
    report = json.loads(plugin.stdout)
    if plugin.returncode or report["findings"] or report["skipped"]:
        raise SystemExit(f"skqe-w check refused CHIM.esp:\n{plugin.stdout}{plugin.stderr}")
    print(f"skqe-w check: CHIM.esp, {report['records']} records, no findings")

    assets = subprocess.run([str(skqe_w), "check-assets", str(core), "--data", str(data), "--tier", "2-4", "--strict",
                             "--json"], capture_output=True, text=True, encoding="utf-8")
    report = json.loads(assets.stdout)
    serious = [finding for finding in report["findings"] if finding["tier"] >= 3]
    for finding in report["findings"]:
        print(f"skqe-w check-assets: tier {finding['tier']} {finding['id']} {finding['file']}: {finding['detail']}")
    if assets.returncode or serious or report["errors"]:
        raise SystemExit(f"skqe-w check-assets refused the package:\n{assets.stdout}{assets.stderr}")
    print(f"skqe-w check-assets: {report['checked']['loose_files']} files, nothing serious")


def package(core: Path, archive: Path, version: str) -> None:
    # The loose deploy can omit compiled scripts. The full installer cannot.
    required = ["CHIM.esp", "SKSE/Plugins/chim.dll", OVERRIDE, "LICENSE", "CREDITS.md",
                "THIRD_PARTY_NOTICES.md"]
    for script in (INSTALLER.parent / "papyrus/Source").glob("*.psc"):
        required.append(f"Scripts/{script.stem}.pex")
    for path in required:
        if not (core / path).is_file() or not (core / path).stat().st_size:
            raise FileNotFoundError(f"Missing required installer file: {path}")
    if not SPELL_WHEEL_VR.is_file():
        raise FileNotFoundError(f"Missing Spell Wheel VR preset: {SPELL_WHEEL_VR}")

    info = ET.Element("fomod")
    ET.SubElement(info, "Name").text = "CHIM"
    ET.SubElement(info, "Author").text = "Dwemer Dynamics"
    ET.SubElement(info, "Version").text = version
    ET.SubElement(info, "Description").text = (
        f"CHIM is a new mod, not an update of CHIM (Legacy). {LEGACY_NOTE} {SETTINGS_NOTE} "
        "Licensed under GPL-3.0. See LICENSE."
    )
    # Mod managers read the FOMOD version from this attribute. Without it they validate against 1.0 and reject installSteps.
    config = ET.Element("config", {
        "{http://www.w3.org/2001/XMLSchema-instance}noNamespaceSchemaLocation": "http://qconsulting.ca/fo3/ModConfig5.0.xsd",
    })
    ET.SubElement(config, "moduleName").text = "CHIM"
    files = ET.SubElement(config, "requiredInstallFiles")
    ET.SubElement(files, "folder", source="Core", destination="")
    steps = ET.SubElement(config, "installSteps", order="Explicit")
    step = ET.SubElement(steps, "installStep", name="CHIM Appearance")
    groups = ET.SubElement(step, "optionalFileGroups", order="Explicit")
    group = ET.SubElement(groups, "group", name="Choose One Interface Theme", type="SelectExactlyOne")
    theme_choices = ET.SubElement(group, "plugins", order="Explicit")

    step = ET.SubElement(steps, "installStep", name="VR Controls")
    groups = ET.SubElement(step, "optionalFileGroups", order="Explicit")
    group = ET.SubElement(groups, "group", name="VR Controls", type="SelectAny")
    choices = ET.SubElement(group, "plugins", order="Explicit")
    preset = ET.SubElement(choices, "plugin", name="Spell Wheel VR Preset (VR Only)")
    ET.SubElement(preset, "description").text = (
        "Only for Skyrim VR with Spell Wheel VR. Adds CHIM quick actions to the wheel and reserves F13 through F23. "
        "VR is not tested in this beta."
    )
    ET.SubElement(ET.SubElement(preset, "files"), "folder", source="Optional/SpellWheelVR", destination="")
    ET.SubElement(ET.SubElement(preset, "typeDescriptor"), "type", name="Optional")

    # Each option owns the same destination, including Classic on reinstalls.
    shared = (INSTALLER / "themes/shared.css").read_bytes()
    temporary = archive.with_suffix(".tmp")
    try:
        with ZipFile(temporary, "w", ZIP_DEFLATED) as output:
            for path in sorted(core.rglob("*")):
                relative = path.relative_to(core).as_posix()
                # Captured local maps and terrain belong to the player.
                if relative.casefold().startswith("prismaui/views/chim/cache/"):
                    continue
                if path.is_file() and relative != OVERRIDE and path.name.casefold() != "chim.ini":
                    output.write(path, f"Core/{relative}")

            output.write(SPELL_WHEEL_VR, f"Optional/SpellWheelVR/SKSE/Plugins/{SPELL_WHEEL_VR.name}")

            for name, (label, description) in THEMES.items():
                preview = f"fomod/previews/{name}.jpg"
                source = f"Themes/{name}/override.css"
                output.write(INSTALLER / "previews" / f"{name}.jpg", preview)
                if name == "Classic":
                    output.write(core / OVERRIDE, source)
                else:
                    palette = (INSTALLER / "themes" / f"{name}.css").read_bytes()
                    output.writestr(source, shared + b"\n" + palette)

                if name != "Classic":
                    description += (f" This is CHIM's own style, made to fit {label}. CHIM is not affiliated with {label}, "
                                    f"which is not included or required.")
                choice = ET.SubElement(theme_choices, "plugin", name=label)
                ET.SubElement(choice, "description").text = description
                ET.SubElement(choice, "image", path=preview)
                files = ET.SubElement(choice, "files")
                ET.SubElement(files, "folder", source=f"Themes/{name}", destination="PrismaUI/views/CHIM/theme")
                descriptor = ET.SubElement(choice, "typeDescriptor")
                ET.SubElement(descriptor, "type", name="Recommended" if name == "Classic" else "Optional")

            # Some mod managers strip only a double-quoted encoding before re-reading the file as UTF-16, so
            # ElementTree's single-quoted declaration makes them fail at line 1, position 39.
            for filename, root in [("info.xml", info), ("ModuleConfig.xml", config)]:
                xml = '<?xml version="1.0" encoding="utf-8"?>\n' + ET.tostring(root, encoding="unicode")
                output.writestr(f"fomod/{filename}", xml.encode("utf-8"))
        temporary.replace(archive)
    finally:
        temporary.unlink(missing_ok=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("core", type=Path)
    parser.add_argument("archive", type=Path)
    parser.add_argument("version")
    parser.add_argument("--config", default="Release", help="CMake build configuration (default: Release)")
    parser.add_argument("--skqe-w", type=Path, help="skqe-w.exe, required for Release installers")
    parser.add_argument("--data", type=Path, help="the Skyrim Data folder with CHIM.esp's masters, for --skqe-w")
    args = parser.parse_args()
    if args.config.casefold() == "release" and not args.skqe_w:
        parser.error("Release installers require -DCHIM_SKQE_W=<path to skqe-w.exe> or --skqe-w and --data")
    if args.skqe_w:
        if not args.data:
            parser.error("--skqe-w needs --data")
        check_release(args.core, args.skqe_w, args.data)
    package(args.core, args.archive, args.version)
