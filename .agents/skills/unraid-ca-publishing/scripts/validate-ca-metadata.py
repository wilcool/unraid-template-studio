#!/usr/bin/env python3
"""Local static checks for CA repository metadata. No network requests or file writes."""
from pathlib import Path
import argparse
import re
import sys
import xml.etree.ElementTree as ET

# Explicit starter tokens only: a bare "your user templates" in prose is not a
# placeholder, and matching it produced a false positive on ca_profile.xml.
PLACEHOLDERS = re.compile(
    r"(example\.com|YOUR_GITHUB_USERNAME|YOUR_REPO_NAME|YOUR_PLUGIN_REPO|"
    r"YOUR_SUPPORT_TOPIC|YOUR_USERNAME|TODO|REPLACE_ME|placeholder)",
    re.I,
)

def parse(path, errors):
    if not path.is_file():
        errors.append(f"Missing file: {path}")
        return None
    try:
        return ET.parse(path).getroot()
    except ET.ParseError as exc:
        errors.append(f"Invalid XML in {path}: {exc}")
        return None

def child_text(root, name):
    if root is None:
        return ""
    node = root.find(name)
    return (node.text or "").strip() if node is not None else ""

def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("repo", nargs="?", default=".", help="Repository root")
    ap.add_argument("--plugin-xml", default="plugins/template-studio.xml")
    ap.add_argument("--profile-xml", default="ca_profile.xml")
    args = ap.parse_args()
    repo = Path(args.repo).resolve()
    errors, warnings = [], []

    profile_path = repo / args.profile_xml
    profile = parse(profile_path, errors)
    if profile is not None:
        if profile.tag != "CommunityApplications":
            errors.append(f"{profile_path}: root must be CommunityApplications")
        if not child_text(profile, "Profile"):
            errors.append(f"{profile_path}: Profile must be non-empty")
        webpage = child_text(profile, "WebPage")
        if webpage and not webpage.startswith("https://"):
            warnings.append("WebPage is not an HTTPS URL")

    plugin_path = repo / args.plugin_xml
    plugin = parse(plugin_path, errors)
    if plugin is not None:
        if plugin.tag != "Plugin":
            errors.append(f"{plugin_path}: root must be Plugin")
        required = ("Name", "PluginURL", "Support", "Project", "Overview", "Category")
        for field in required:
            value = child_text(plugin, field)
            if not value:
                errors.append(f"{plugin_path}: missing/empty {field}")
            elif PLACEHOLDERS.search(value):
                errors.append(f"{plugin_path}: placeholder text in {field}")
        plugin_url = child_text(plugin, "PluginURL")
        if plugin_url and not plugin_url.startswith("https://raw.githubusercontent.com/"):
            warnings.append("PluginURL does not look like a GitHub raw-content URL")
        icon = child_text(plugin, "Icon")
        if icon:
            warnings.append("Icon field is present; confirm it is accepted by the current CA XML field reference")

    for path in (profile_path, plugin_path):
        if path.is_file():
            text = path.read_text(encoding="utf-8")
            if PLACEHOLDERS.search(text):
                errors.append(f"Placeholder marker found in {path}")

    for msg in warnings:
        print(f"WARN: {msg}")
    for msg in errors:
        print(f"ERROR: {msg}")
    if errors:
        print(f"FAILED: {len(errors)} error(s), {len(warnings)} warning(s)")
        return 1
    print(f"PASS: local XML/static checks completed ({len(warnings)} warning(s))")
    print("NOTE: This does not run CA Validate/Scan or verify URL reachability.")
    return 0

if __name__ == "__main__":
    sys.exit(main())
