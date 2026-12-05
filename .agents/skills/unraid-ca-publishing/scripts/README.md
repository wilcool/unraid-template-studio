# Local scripts (unraid-ca-publishing)

Run from the repository root:

```bash
python3 .agents/skills/unraid-ca-publishing/scripts/validate-ca-metadata.py .
python3 .agents/skills/unraid-ca-publishing/scripts/check-release-consistency.py .
```

From the skill directory itself the same scripts take the repository root as
their first argument: `python3 scripts/<name>.py /path/to/unraid-template-studio`.

These scripts are deliberately conservative and offline:
- They parse XML and check a few required/non-empty fields.
- They do not know the full CA schema.
- They do not contact GitHub or CA.
- They do not prove that raw URLs exist.
- They do not prove that a PLG can be installed.
- They do not submit anything.

The release checker uses heuristic version-token detection. Review its output manually.
