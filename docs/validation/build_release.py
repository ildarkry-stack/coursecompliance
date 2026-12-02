"""Build and validate a Moodle-installable release ZIP from tracked source files."""
import argparse
from pathlib import Path, PurePosixPath
import re
import subprocess
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = "coursecompliance"
EXCLUDED = {".git", ".github", "__pycache__", "dist", "node_modules", ".idea", ".vscode"}


def included(path):
    parts = PurePosixPath(path).parts
    return (bool(parts) and not any(p.startswith(".") or p in EXCLUDED for p in parts)
            and not path.startswith("docs/validation/") and not path.endswith((".zip", ".pyc")))


def validate_archive(output):
    """Reject invalid roots, paths, duplicates and missing runtime files."""
    with ZipFile(output) as archive:
        names = archive.namelist()
        if len(names) != len(set(names)) or archive.testzip() is not None:
            raise ValueError("Duplicate or corrupt ZIP entries")
        for name in names:
            parts = name.split("/")
            if len(parts) < 2 or parts[0] != PLUGIN or any(p in {"", ".", ".."} for p in parts) or "\\" in name:
                raise ValueError(f"Invalid archive path: {name}")
            if not included("/".join(parts[1:])):
                raise ValueError(f"Unexpected development file: {name}")
        required = ["version.php", "db/install.xml", "lang/en/tool_coursecompliance.php",
                    "lang/ru/tool_coursecompliance.php", "LICENSE"]
        required += [f"amd/{directory}/{module}{suffix}" for module in
                     ("availability_filter", "course_indicator", "course_selector")
                     for directory, suffix in (("src", ".js"), ("build", ".min.js"), ("build", ".min.js.map"))]
        missing = {f"{PLUGIN}/{p}" for p in required} - set(names)
        if missing:
            raise ValueError(f"Missing runtime files: {sorted(missing)}")
        version = archive.read(f"{PLUGIN}/version.php").decode("utf-8")
        if not re.search(r"\$plugin->component\s*=\s*'tool_coursecompliance'\s*;", version):
            raise ValueError("Unexpected Frankenstyle component")


def build(root, output):
    """Use tracked paths and working-tree bytes (including rebuilt AMD assets)."""
    root, output = root.resolve(), output.resolve()
    tracked = subprocess.check_output(["git", "-C", str(root), "ls-files", "-z"]).decode("utf-8").split("\0")
    paths = sorted(p for p in tracked if p and included(p))
    output.parent.mkdir(parents=True, exist_ok=True)
    # A stable timestamp and file mode make repeated builds of the same files reproducible.
    temporary = output.with_name(output.name + ".tmp")
    try:
        with ZipFile(temporary, "w", compression=ZIP_DEFLATED) as archive:
            for path in paths:
                source = root / path
                if source.is_symlink() or not source.is_file() or root not in source.resolve().parents:
                    raise ValueError(f"Not a regular source file: {path}")
                if source.resolve() in {output, temporary}:
                    raise ValueError("Output must not overwrite an included source file")
                info = ZipInfo(f"{PLUGIN}/{path}", date_time=(1980, 1, 1, 0, 0, 0))
                info.create_system = 3
                info.external_attr = 0o100644 << 16
                archive.writestr(info, source.read_bytes(), compress_type=ZIP_DEFLATED)
        validate_archive(temporary)
        temporary.replace(output)
    finally:
        temporary.unlink(missing_ok=True)
    return output


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=ROOT)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    print(build(args.root, args.output))


if __name__ == "__main__":
    main()
