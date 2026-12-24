# Server releases and updates

chim starts at product version 4.0.0. The base health route reports
`server.product_version` for release identification and keeps `server.version`
for the running build stamp. Plugin compatibility still uses the two protocol
numbers. CHIM can read the same build and protocol fields it already uses.

The first release ships one database baseline, `Version00000000000001`
(see [Database changes after release](#database-changes-after-release)).
Databases made by development builds before it are not an upgrade source.
Recreate them: an empty database, then `php bin/migrate.php`.

## Official release feed

The stable channel uses published, non-prerelease versions from the GitHub
Releases feed for `Dwemer-Dynamics/CHIM`. It selects the highest newer stable SemVer
and requires an immutable release with one `chim-server.tar.gz` asset and
GitHub SHA-256 metadata. Apply also verifies the GitHub release attestation.
A branch, loose tag or prerelease is never an update candidate. The repository
is public. The updater still reads it through the GitHub CLI, so the host needs
`gh` signed in to github.com. The host operator account owns that login.

Before stable discovery can offer a release, the release owner must enable
release immutability, publish a `vMAJOR.MINOR.PATCH` release and attach the
server archive before publishing. Start with 4.0.0. Package the reviewed commit
from a clean checkout with the archive contents at its root, excluding local
state and dependencies. Include `build-info.json` with a `version` of
`git-` followed by the full commit SHA. The updater checks that stamp against
the official tag. The product version in `lib/ServerBuild.php` must match the
tag. On Linux, run this in Bash at the root of the reviewed checkout. Keep the gallery workflow,
service examples and cache placeholders. The updater removes the placeholders
before attaching shared state. No runtime locks belong in the package.

```sh
set -euo pipefail
stage=$(mktemp -d)
commit=$(git rev-parse HEAD)
git -c core.autocrlf=false archive "$commit:server" -- . \
  ':(exclude)tests' ':(exclude)testing' ':(exclude)phpunit.xml' \
  ':(exclude).phpunit.result.cache' ':(exclude).github' \
  ':(exclude)tools/oghma-npcs' ':(exclude)ui/evidence' \
  ':(exclude)cache/*.lock' | tar -x -C "$stage"
cp LICENSE CREDITS.md "$stage/"
printf '{"version":"git-%s"}\n' "$commit" > "$stage/build-info.json"
tar -czf chim-server.tar.gz -C "$stage" .
```

## Managed host layout

Keep a directory owned by the update operator outside the public document
root. Point the Apache alias at its `current` symlink and let workers use that
same stable path. The active tree is a sibling of the symlink. Provision the
first version and move persistent files into an operator-managed shared area
before enabling updates. Keep the old tree, database backups and local config
out of HTTP reach. The existing standalone install in [install.txt](install.txt)
can still be used. Its checkout or manually copied directory must be converted
by the host operator before using `apply`.

For a new installation, verify the official archive first. Extract it into a
sibling directory such as `/srv/chim/releases-4.0.0` and keep its packaged
build stamp. Follow the dependency, config, migration and verification steps in
`install.txt`. Put local config, secrets and persistent data in a separate
shared directory and attach them to the release. Create the `current` symlink
to that release, then verify that the web application, notification process
and workers use that stable path. For an existing manual install, fence traffic
and stop the writers before converting the layout.

Copy the reviewed updater to an operator-owned path outside the live tree.
Check or apply explicitly with Python 3.12+ (or a
Python 3.11 with the tar extraction filter security backport) and the
authenticated GitHub CLI with `gh release verify-asset`:

```sh
python3 /usr/local/libexec/chim-server-update.py check --channel stable --current /srv/chim/current
python3 /usr/local/libexec/chim-server-update.py apply --channel stable --current /srv/chim/current \
  --lifecycle /usr/local/libexec/chim-lifecycle
```

Apply checks protocol compatibility before changing the host. Both client protocol
options default to 1, matching the current native handshake.

Run the managed chim updater separately from DwemerDistro's `update_gws`.
The distro's existing updater follows the HerikaServer branch. chim uses
its immutable release feed and dedicated service units.

## Lifecycle executable

Install `bin/chim-lifecycle` from reviewed source as
`/usr/local/libexec/chim-lifecycle`, owned by root and executable. Run the
updater as root with an explicit GitHub credential. The lifecycle runs Composer,
Doctrine and application probes as the configured nonprivileged account.
Keep the managed root owned by root and traversable by that account. The
release must be readable and shared files must retain their existing ownership
and permissions.

Set up dedicated chim services. DwemerDistro's SysV `service` command is
the default. SysV scripts must implement `start`, `stop` and `status`,
returning 0 while running and 3 when stopped. Sites using systemd can select
`systemd`. Private processes may share one service if it manages and checks
all of them. Keep public ingress separate. The ingress service must be the only
public path to chim, including HTTP and WebSocket traffic. It forwards to
the private app and notification listeners. The [port map](install.txt) reserves
8100 through 8109. Publish 8100 and proxy `/chim/ws` to 127.0.0.1:8101.
Keep the internal HTTP listener on 127.0.0.1:8102. Ports 8103 through
8109 are reserved for future CHIM services.
The app, notify and worker services must start from `current` and stop all
their child processes. Disable other auto-start, socket, timer, or dependency
activation for these services. The app service must own the chim PHP
listener. Keep it independent of ingress
so it can serve loopback health checks while fenced. Use the same runtime
account and writable shared cache and log paths for the chim processes.
The lifecycle never stops the distro's shared Apache or PostgreSQL service.

The managed prepare hook provisions the diagnostic journal at
`/var/log/chim-diagnostics` with owner root, the configured runtime group
and mode 2770. Check an existing directory for those settings. For an initial
standalone setup, follow the journal instructions in [install.txt](install.txt).
Keep the journal outside the HTTP alias. Use direct loopback or server-side
authentication for Server Logs. A forwarding header alone does not grant access.

Create root-owned `/etc/chim/lifecycle.json` with the site's dedicated unit
names and PostgreSQL socket. These values illustrate the layout.

```json
{
  "service_manager": "sysv",
  "runtime_user": "www-data",
  "database": "chim",
  "postgres_socket": "/var/run/postgresql",
  "postgres_port": 5432,
  "ingress_unit": "chim-ingress",
  "app_unit": "chim-app",
  "notify_unit": "chim-notify",
  "worker_unit": "chim-worker",
  "health_url": "http://127.0.0.1:8100/chim"
}
```

To list each verified pre-update dump in Control Panel › Database, add
`"backup_directory"` (the same folder as `database_backup_directory` in
`config/config.inc.php`) and optionally `"backup_keep_pre_update"` (default 5).
The dump is hard-linked there, readable by the runtime group, so a person can
download or restore it from the page. The updater's own snapshot and rollback
are unchanged, and a failure to list it only prints a warning.

The local PostgreSQL cluster needs peer authentication for the OS `postgres`
account and the dedicated `chim` database or `chim_...` database. Set the app
connection to the same cluster over loopback. The hook compares the live
database identity through PHP and the configured socket before dumping or
migrating. Stop other writers to this database before updating. The hook
checks for remaining sessions and never terminates them.

Under `/srv/chim/shared`, keep `config/config.inc.php`, `cache/audio`,
`cache/voices` and `log`. Additional files in `shared/config`, custom
directories in `shared/plugins` and an optional `shared/.env` are linked
into each candidate. Keep custom names distinct from packaged files.

The updater passes the action, active symlink, previous release, candidate,
private snapshot directory and expected release to the lifecycle executable.

| Action | Host responsibility |
| --- | --- |
| `prepare` | Install dependencies in the candidate from its lockfile. Attach existing local config, secrets, cache, voices, logs and custom plugins from the shared paths. Preserve ownership and permissions. Keep this phase read-only for live services and database. |
| `stop` | Fence incoming requests and stop the notification and worker processes. Wait for database writers to exit. This must be safe to repeat. |
| `backup` | Take a consistent PostgreSQL backup of the chim database in the private snapshot directory. Verify it is readable before returning. |
| `migrate` | Run `php bin/migrate.php` from the candidate directory with its local config. |
| `start` | Start the notification and worker processes using the active symlink and reload PHP if needed. Keep public traffic fenced. This must be safe to repeat. |
| `verify` | Check the active symlink and running build/product against the expected release. Check the application, database, notification and workers with a bounded startup timeout while traffic is fenced. |
| `resume` | Reopen traffic only for the verified expected release. This must be safe to repeat. |
| `restore` | Validate the archive and cluster identity, preserve the migrated database under a quarantine name, and restore the original database name from the archive with its owner and access settings. |

### Database changes after release

The first release starts at `Version00000000000001`. Freeze that class and
`core/dbmanager/schema/*.sql` together at release. Ship them in every build.
No development or legacy server database is an upgrade source. Keep one copy of
each released server and a sanitized backup for upgrade tests.

1. For a schema or stored-data change append one Doctrine migration under
   `core/dbmanager/migrations/`. Use the next unused 14-digit number in
   `Chim\Migrations`. Check the target branch again before merging. Renumber
   unpublished changes if needed. Never edit, reorder or reuse a released ID.
2. Write transaction-safe SQL using the old schema. Keep it independent of
   changing entity classes and network services. Preserve user edits, saves,
   plugin data and permissions. Add columns before enforcing new constraints.
   Ship changes to existing installations explicitly, including new defaults.
3. Update bundled catalogs through their importers. Keep stock separate from
   user overrides. A content-only release also runs `php bin/migrate.php`.
4. Rehearse an empty install and restore the oldest supported and previous
   release backups into disposable databases. Update each twice. Compare
   schema, stock, settings, playthroughs and plugin access. Force a failure
   and verify recovery with the previous code before promoting the build.

The runner takes a database-specific lock and verifies the applied versions
are an exact prefix of the packaged history. Missing, unknown or newer
versions stop the update. Pending migrations, stock sync and readiness
checks share a transaction. A repeat run applies zero schema changes.
Never stamp an existing database as current or use a down migration.
For manual installs follow [install.txt](install.txt).



A new release can require a newer schema even when the game protocol remains
compatible. The updater keeps a database snapshot before migration and restores
it along with the previous code if migration or startup fails. Keep other
writers stopped until verification succeeds. The private snapshot contains a
custom-format dump and metadata. On restore, retain the quarantine database
until an operator has verified recovery and approved its removal. Allow disk
space for both the dump and a restored database. If restore is interrupted
after creating a replacement, keep writers stopped and retry restore with the
same snapshot. The hook retains the unverified replacement under a separate
quarantine name and recreates the original database from the verified archive.
An incomplete restore blocks startup and public ingress. If the cluster or
recorded database identity changes, inspect the archive and retained databases
before continuing recovery.
The preceding release and candidate share runtime files. Keep application
changes to those files compatible with rollback.

An interrupted apply or failed rollback leaves `.chim-update-recovery` with
the release paths, the current phase, and whether the snapshot is ready.
For phase `resume`, verify the recorded expected release and finish reopening
traffic. Data may already have been written after reopening. For earlier
phases, keep traffic fenced and stop all chim writers. Restore the verified
snapshot if the record marks it ready, switch back to the previous release,
then start, verify and reopen traffic. Remove the recovery record after
verifying service and database state. Successful updates keep the previous tree
and the private snapshot for operator-managed retention.

The release publisher is trusted to build the archive from the tagged commit.
The release attestation authenticates the published asset, and the build stamp
is checked against the tag. For a later downgrade after traffic has resumed,
make a fresh backup and plan for writes made after the upgrade before restoring
any old snapshot.
