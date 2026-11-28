#!/usr/bin/env python3
"""Packages the production WordPress plugin into dist/wp-media-collections.zip."""

import os
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DIST_DIR = os.path.join(ROOT, "dist")
OUT_ZIP = os.path.join(DIST_DIR, "wp-media-collections.zip")

INCLUDE_FILES = ["wp-media-collections.php", "README.md", "LICENSE"]
INCLUDE_DIRS = ["includes", "build"]


def main() -> None:
    os.makedirs(DIST_DIR, exist_ok=True)
    with zipfile.ZipFile(OUT_ZIP, "w", zipfile.ZIP_DEFLATED) as zf:
        for rel_file in INCLUDE_FILES:
            full_path = os.path.join(ROOT, rel_file)
            if os.path.exists(full_path):
                zf.write(full_path, os.path.join("wp-media-collections", rel_file))

        for rel_dir in INCLUDE_DIRS:
            dir_path = os.path.join(ROOT, rel_dir)
            for dirpath, _, filenames in os.walk(dir_path):
                for filename in sorted(filenames):
                    full_path = os.path.join(dirpath, filename)
                    rel_path = os.path.relpath(full_path, ROOT)
                    zf.write(full_path, os.path.join("wp-media-collections", rel_path))

    print(f"Created {OUT_ZIP} ({os.path.getsize(OUT_ZIP)} bytes)")


if __name__ == "__main__":
    main()
