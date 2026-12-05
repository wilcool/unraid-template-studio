#!/usr/bin/env python3
"""Best-effort local consistency checks for a Template Studio release."""
from pathlib import Path
import argparse
import re
import sys
import xml.etree.ElementTree as ET

def text(root, name):
    node = root.find(name) if root is not None else None
    return (node.text or "").strip() if node is not None else ""

def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("repo", nargs="?", default=".")
    ap.add_argument("--plg", default="plugin/template-studio.plg")
    ap.add_argument("--metadata", default="plugins/template-studio.xml")
    args = ap.parse_args()
    repo = Path(args.repo).resolve()
    plg = repo / args.plg
    meta = repo / args.metadata
    errors, notes = [], []

    if not plg.is_file():
        errors.append(f"PLG not found: {plg}")
    if not meta.is_file():
        errors.append(f"Plugin metadata XML not found: {meta}")

    metadata_url = ""
    if meta.is_file():
        try:
            root = ET.parse(meta).getroot()
            metadata_url = text(root, "PluginURL")
        except ET.ParseError as exc:
            errors.append(f"Metadata XML parse error: {exc}")

    if metadata_url:
        expected_suffix = "/" + args.plg.replace("\\", "/")
        if not metadata_url.endswith(expected_suffix):
            errors.append(f"PluginURL path does not match --plg path ({expected_suffix})")
        else:
            notes.append("PluginURL path suffix matches local PLG path")

    if plg.is_file():
        content = plg.read_text(encoding="utf-8", errors="replace")
        # Heuristic only: PLG formats vary; do not treat this as a full manifest parser.
        version_patterns = [
            r"<PLUGIN_VERSION>\s*([^<]+)\s*</PLUGIN_VERSION>",
            r"pluginVersion\s*=\s*['\"]([^'\"]+)['\"]",
            r"version\s*=\s*['\"]([^'\"]+)['\"]",
        ]
        versions = []
        for pattern in version_patterns:
            versions.extend(re.findall(pattern, content, re.I))
        if versions:
            notes.append("Possible PLG version token(s): " + ", ".join(dict.fromkeys(v.strip() for v in versions)))
        else:
            notes.append("No recognized PLG version token found; inspect version metadata manually")

    for note in notes:
        print(f"INFO: {note}")
    for error in errors:
        print(f"ERROR: {error}")
    if errors:
        print(f"FAILED: {len(errors)} error(s)")
        return 1
    print("PASS: basic local release consistency checks completed")
    print("NOTE: This is heuristic; compare app version, PLG, changelog, tag and built artifact manually.")
    return 0

if __name__ == "__main__":
    sys.exit(main())
