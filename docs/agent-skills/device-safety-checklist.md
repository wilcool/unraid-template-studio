# Unraid Device Safety Checklist

## Default mode: READ ONLY

Allowed by default, when relevant:
- read Unraid version and system information;
- list plugin directories and file metadata;
- read PLG/PHP/config files;
- inspect logs;
- run read-only syntax/XML checks on copied files.

## Actions requiring explicit approval

- install, upgrade or uninstall a plugin;
- restart Docker, WebGUI, networking or any service;
- reboot or shut down the host;
- write, overwrite, move or delete files on the NAS;
- alter Docker templates, container settings or shares;
- restore backups or resolve import conflicts by overwriting;
- write to `/boot/config/`, `/boot/config/plugins/`, `/mnt/user/`, Docker data directories or flash storage;
- run an installer, migration or cleanup script.

## Approval request must specify

1. Exact command or operation.
2. Exact target files/directories/services.
3. Expected changes.
4. Potential impact/downtime/data-loss risk.
5. Backup/rollback method.
6. Whether the operation is reversible.

Do not treat broad approval for “testing” as authorization for every possible mutation. Ask separately when scope changes.
