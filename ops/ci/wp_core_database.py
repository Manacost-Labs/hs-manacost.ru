"""Database maintenance boundary for the root-installed 7.1.5 core release helper."""

import contextlib
import gzip
import hashlib
import json
import os
import re
import secrets
import shutil
import stat
import subprocess
import time
from pathlib import Path

RECOVERY = Path("/var/backups/hs-manacost-core-upgrades")
PACKAGE = Path("/var/cache/hs-manacost-core-packages/7.1.5")
SOCKET = "/run/mysqld/mysqld.sock"
ADMIN_DEFAULTS = Path("/root/.my.cnf")
IMAGE = "mariadb@sha256:8020e05c4c498d06c87f0a1db010eb79bd6f8fb30e9b763d4690c34ce1e61008"
# Each site is bound to the digest of its case-sensitive database identifier.
SITES = {
    "production": (
        "hs-manacost.ru",
        "b8aab5819d58611e1c9b388b9cc8d5932bfb29abdf9ae7c817bf877e22f2201b",
    ),
    "staging": (
        "test-hs-manacost-wordpress",
        "9756de5f16358e0875ec81240bd15ea4fed4cf9184eb9d53b581fa0568eca4d3",
    ),
}
DUMP_ARGS = [
    "--lock-tables",
    "--quick",
    "--routines",
    "--events",
    "--triggers",
    "--hex-blob",
    "--skip-comments",
    "--order-by-primary",
    "--no-tablespaces",
]
STATES = {"locking", "locked", "migrating", "restoring", "restored", "committed"}
GIB = 1024**3


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def identifier(value):
    require(
        isinstance(value, str) and re.fullmatch(r"[A-Za-z0-9_]{1,64}", value),
        "Unsupported SQL identifier",
    )
    return value


def private_dir(path):
    s = path.lstat()
    require(
        stat.S_ISDIR(s.st_mode) and s.st_uid == 0 and not s.st_mode & 0o077,
        "Recovery directory must be real and root-private",
    )


def boundary(env, directory):
    require(
        env in SITES and os.geteuid() == 0,
        "Unknown environment or unprivileged process",
    )
    p = Path(directory)
    require(
        p.parent == RECOVERY / env and re.fullmatch("[a-f0-9]{40}-[a-f0-9]{32}", p.name),
        "Unexpected core recovery directory",
    )
    for d in (RECOVERY, p.parent, p):
        private_dir(d)
    return p


def fsync_dir(directory):
    fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def journal(directory, data):
    tmp = directory / ("db-journal-" + secrets.token_hex(8))
    with tmp.open("x") as out:
        os.fchmod(out.fileno(), 0o600)
        json.dump(data, out)
        out.flush()
        os.fsync(out.fileno())
    tmp.replace(directory / "database.json")
    fsync_dir(directory)


def _operator_client(binary):
    # The operator provisions this fixed file. Validate metadata without reading any
    # credential into Python and without following symlinks in its path.
    path = ADMIN_DEFAULTS
    require(path.is_absolute() and ".." not in path.parts, "Invalid MariaDB operator config path")
    acl = {"system.posix_acl_access", "system.posix_acl_default"}
    for directory in reversed(path.parents):
        st = directory.lstat()
        require(
            stat.S_ISDIR(st.st_mode)
            and st.st_uid == 0
            and st.st_gid == 0
            and not st.st_mode & 0o022
            and acl.isdisjoint(os.listxattr(directory, follow_symlinks=False)),
            "Untrusted MariaDB operator config directory",
        )
    st = path.lstat()
    require(
        stat.S_ISREG(st.st_mode)
        and st.st_uid == 0
        and st.st_gid == 0
        and stat.S_IMODE(st.st_mode) == 0o600
        and st.st_nlink == 1
        and acl.isdisjoint(os.listxattr(path, follow_symlinks=False)),
        "MariaDB operator config must be a root-private regular file",
    )
    return [
        binary,
        "--defaults-file=" + str(path),
        "--protocol=socket",
        "--socket=" + SOCKET,
        "-uroot",
    ]


def sql(stmt, container=None):
    if container:
        args = [
            "docker",
            "exec",
            "-i",
            container,
            "mariadb",
            "--no-defaults",
            "--protocol=socket",
            "-uroot",
        ]
    else:
        args = _operator_client("mariadb")
    proc = subprocess.run(
        args
        + [
            "--skip-reconnect",
            "--binary-mode",
            "--local-infile=0",
            "--batch",
            "--skip-column-names",
        ],
        input=stmt,
        check=False,
        text=True,
        capture_output=True,
        timeout=180,
    )
    require(not proc.returncode, "MariaDB operation failed; account state must be verified")
    return proc.stdout.rstrip("\n")


def _source_configuration(env):
    site, _ = SITES[env]
    path = Path("/var/www/koloda/data/www", site, "wp-config.php")
    require(path.is_file() and not path.is_symlink(), "Missing WordPress DB configuration")
    return path.read_text()


def _constant(data, key, allow_empty=False):
    chars = "[a-zA-Z0-9_]*" if allow_empty else "[a-zA-Z0-9_]+"
    pattern = (
        r"""^\s*define\s*\(\s*['"]"""
        + key
        + r"""['"]\s*,\s*['"]("""
        + chars
        + r""")['"]\s*\)\s*;"""
    )
    found = re.findall(pattern, data, re.MULTILINE)
    require(len(found) == 1, "Expected one literal site database setting")
    return found[0]


def _validate_socket(data):
    start = r"""\bdefine\s*\(\s*['"]DB_HOST['"]\s*,"""
    code = re.sub(r"/\*.*?\*/", "", data, flags=re.DOTALL)
    literal = re.findall(
        r"^\s*" + start + r"""\s*['"]([^'"\s]+)['"]\s*\)\s*;""", code, re.MULTILINE
    )
    require(
        len(literal) == 1 and len(re.findall(start, data)) == 1,
        "Expected one literal DB_HOST for the local MariaDB socket",
    )
    target = Path(SOCKET)
    require(stat.S_ISSOCK(target.stat().st_mode), "Configured maintenance endpoint is not a socket")
    if literal[0] == "localhost":
        # Both PHP installations serve this WordPress. Read the effective php.ini using
        # an unprivileged process that loads no site PHP and cannot use a caller php.ini.
        for binary in ("/opt/php84/bin/php", "/opt/php81/bin/php"):
            configured = subprocess.check_output(
                [
                    "setpriv",
                    "--reuid=nobody",
                    "--regid=nogroup",
                    "--clear-groups",
                    binary,
                    "-d",
                    "auto_prepend_file=",
                    "-d",
                    "auto_append_file=",
                    "-r",
                    'echo ini_get("mysqli.default_socket");',
                ],
                env={"PATH": "/usr/bin:/bin"},
                text=True,
                timeout=10,
            )
            require(
                Path(configured).is_absolute() and target.samefile(configured),
                "PHP default socket differs from maintenance endpoint",
            )
    else:
        require(
            literal[0] in ("localhost:" + SOCKET, "localhost:/var/run/mysqld/mysqld.sock")
            and target.samefile(literal[0].removeprefix("localhost:")),
            "WordPress is configured for a different database endpoint",
        )


def _matches_schema(env, db):
    return hashlib.sha256(identifier(db).encode("ascii")).hexdigest() == SITES[env][1]


def _config(env):
    data = _source_configuration(env)
    _validate_socket(data)
    db = _constant(data, "DB_NAME")
    require(_matches_schema(env, db), "Unexpected site DB")
    prefix = re.findall(
        r"""^\s*\$table_prefix\s*=\s*['"]([a-zA-Z0-9_]+)['"]\s*;""", data, re.MULTILINE
    )
    require(len(prefix) == 1, "Expected one literal table prefix")
    return db, identifier(_constant(data, "DB_USER")), identifier(prefix[0])


def _encoding(env):
    data = _source_configuration(env)
    charset = _constant(data, "DB_CHARSET")
    collation = _constant(data, "DB_COLLATE", True)
    require(
        charset in ("utf8", "utf8mb3", "utf8mb4"),
        "Unsupported WP database character set",
    )
    if collation:
        identifier(collation)
    return charset, collation


def version(db, prefix, container=None):
    value = sql(
        f"SELECT option_value FROM `{identifier(db)}`.`{identifier(prefix + 'options')}` "
        "WHERE option_name='db_version'",
        container,
    )
    require(value.isdecimal(), "Missing or ambiguous WordPress database version")
    return int(value)


def database_state(environment):
    db, _, prefix = _config(environment)
    return version(db, prefix)


def _locked(user):
    value = sql(
        f"SELECT COALESCE(JSON_VALUE(Priv,'$.account_locked'),0) "
        f"FROM mysql.global_priv WHERE User='{identifier(user)}' AND Host='localhost'"
    )
    require(value in ("0", "1", "true", "false"), "Unknown MariaDB account lock state")
    return value in ("1", "true")


def _drain(user, timeout=125):
    user = identifier(user)
    deadline = time.monotonic() + timeout
    while True:
        n = sql(f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{user}'")
        if n == "0":
            return
        if time.monotonic() >= deadline:
            raise RuntimeError("Existing database sessions did not drain before deadline")
        time.sleep(1)


def _review_definers(db, user):
    # The only eligible foreign definitions are inert copies of legacy production
    # procedures. Never invoke, rewrite or provision an owner for any stored object.
    for table, field in [("TRIGGERS", "TRIGGER_SCHEMA"), ("EVENTS", "EVENT_SCHEMA")]:
        require(
            sql(
                f"SELECT COUNT(*) FROM information_schema.{table} WHERE {field}='{db}' "
                f"AND BINARY DEFINER<>BINARY '{user}@localhost'"
            )
            == "0",
            "Unreviewed SQL object definer",
        )
    target = f"BINARY r.db=BINARY '{db}' AND BINARY r.definer<>BINARY '{user}@localhost'"
    if _matches_schema("production", db):
        production, owner = db, user
    else:
        require(_matches_schema("staging", db), "Unexpected routine schema")
        # Do not open the production configuration for ordinary staging objects, or
        # for foreign owners that are active or cannot represent a legacy procedure.
        counts = sql(f"""SELECT COUNT(*), COUNT(CASE WHEN r.type='PROCEDURE' AND r.security_type='DEFINER'
            AND RIGHT(r.definer,2)='@%' AND NOT EXISTS (SELECT 1 FROM mysql.global_priv g
              WHERE BINARY CONCAT(g.User,'@',g.Host)=BINARY r.definer) THEN 1 END)
            FROM mysql.proc r WHERE {target}""").split("\t")
        require(
            len(counts) == 2 and counts[0].isdecimal() and counts[0] == counts[1],
            "Unreviewed SQL object definer",
        )
        if counts[0] == "0":
            return
        production, owner, _ = _config("production")
    # Server-side binary comparisons preserve identifier casing, parameters and
    # body whitespace. No procedure source or user data leaves the DB client.
    rejected = sql(f"""SELECT COUNT(*) FROM mysql.proc r WHERE {target} AND NOT (
        r.type='PROCEDURE' AND r.security_type='DEFINER' AND BINARY r.definer=BINARY '{owner}@%'
        AND NOT EXISTS (SELECT 1 FROM mysql.global_priv WHERE BINARY User=BINARY '{owner}' AND Host='%')
        AND EXISTS (SELECT 1 FROM mysql.proc p WHERE BINARY p.db=BINARY '{production}'
            AND BINARY p.name=BINARY r.name AND p.type=r.type AND p.security_type=r.security_type
            AND BINARY p.definer=BINARY r.definer AND BINARY p.param_list=BINARY r.param_list
            AND BINARY p.body=BINARY r.body AND p.sql_mode=r.sql_mode
            AND p.is_deterministic=r.is_deterministic AND p.sql_data_access=r.sql_data_access))""")
    require(rejected == "0", "Unreviewed SQL object definer or inherited procedure definition")


def _preflight(db, user):
    identifier(db)
    identifier(user)
    require(not _locked(user), "Application account already locked")
    require(
        sql(f"SELECT Host FROM mysql.global_priv WHERE User='{user}'") == "localhost",
        "Account has another host alias",
    )
    require(
        sql(f"SELECT COUNT(*) FROM mysql.roles_mapping WHERE User='{user}'") == "0",
        "Cannot fence roles or shared accounts",
    )
    require(
        sql(
            f"SELECT PRIVILEGE_TYPE FROM information_schema.USER_PRIVILEGES WHERE "
            f"GRANTEE=CONCAT(QUOTE('{user}'),'@',QUOTE('localhost'))"
        )
        == "USAGE",
        "Application principal has global rights",
    )
    require(
        sql(f"SELECT COUNT(*) FROM mysql.proxies_priv WHERE User='{user}' OR Proxied_user='{user}'")
        == "0",
        "Proxy grants could bypass the dedicated application identity",
    )
    schemas = sql(
        f"SELECT DISTINCT s.SCHEMA_NAME FROM information_schema.SCHEMATA s JOIN mysql.db d "
        f"ON s.SCHEMA_NAME LIKE d.Db WHERE d.User='{user}'"
    )
    require(schemas == db, "Application principal is not dedicated to this database")
    require(
        sql(f"SELECT COUNT(*) FROM mysql.db WHERE '{db}' LIKE Db AND User<>'{user}'") == "0",
        "Another non-administrative schema principal is configured",
    )
    for table in ("tables_priv", "columns_priv", "procs_priv"):
        require(
            sql(
                f"SELECT COUNT(*) FROM mysql.{table} WHERE "
                f"(Db='{db}' AND User<>'{user}') OR (User='{user}' AND Db<>'{db}')"
            )
            == "0",
            "Unexpected object-level privilege",
        )
    require(
        sql(
            f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' "
            "AND (TABLE_TYPE<>'BASE TABLE' OR ENGINE NOT IN ('InnoDB','MyISAM','MEMORY'))"
        )
        == "0",
        "Unknown view, table type or storage engine",
    )
    require(
        sql(
            f"SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='{db}' "
            "AND STATUS<>'DISABLED'"
        )
        == "0",
        "Enabled DB event must be quiesced",
    )
    _review_definers(db, user)
    require(
        sql("SELECT COUNT(*) FROM mysql.global_priv WHERE User=''") == "0",
        "Anonymous DB account could bypass maintenance authentication",
    )


def _schema(db):
    value = sql(
        f"SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM "
        f"information_schema.SCHEMATA WHERE SCHEMA_NAME='{identifier(db)}'"
    )
    cs, coll = value.split("\t")
    return identifier(cs), identifier(coll)


def _active_other_clients(db):
    return int(
        sql(
            f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB='{identifier(db)}' "
            "AND ID<>CONNECTION_ID()"
        )
    )


def _dump(db, target):
    args = [*_operator_client("mariadb-dump"), *DUMP_ARGS, db]
    with (
        target.open("xb") as f,
        subprocess.Popen(args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as p,
    ):
        os.fchmod(f.fileno(), 0o600)
        with gzip.GzipFile(fileobj=f, mode="wb", compresslevel=1, mtime=0) as zipped:
            shutil.copyfileobj(p.stdout, zipped, 1024 * 1024)
        require(p.wait() == 0, "Database dump failed")
        f.flush()
        os.fsync(f.fileno())
    fsync_dir(target.parent)


def _digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def _restore_in_container(db, cs, coll, archive, container):
    # This helper has no path for importing into production or replacing a database.
    require(re.fullmatch("[a-f0-9]{64}", container or ""), "Invalid disposable container")
    for item in (db, cs, coll):
        identifier(item)
    sql(f"CREATE DATABASE `{db}` CHARACTER SET {cs} COLLATE {coll}", container)
    command = [
        "docker",
        "exec",
        "-i",
        container,
        "mariadb",
        "--no-defaults",
        "--protocol=socket",
        "-uroot",
    ]
    with (
        gzip.open(archive, "rb") as f,
        subprocess.Popen(
            command + ["--skip-reconnect", "--binary-mode", "--local-infile=0", db],
            stdin=subprocess.PIPE,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        ) as p,
    ):
        shutil.copyfileobj(f, p.stdin, 1024 * 1024)
        p.stdin.close()
        require(p.wait() == 0, "Import failed; preserve recovery files and keep app locked")


def fingerprint(db, container=None):
    """Compare every table payload + exact object definitions, without logging any content."""

    def query(stmt):
        return sql(stmt, container)

    output = hashlib.sha256()

    def add(tag, value):
        b = (tag + "\0" + value).encode()
        output.update(len(b).to_bytes(8, "big"))
        output.update(b)

    for name in query(
        f"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' "
        "ORDER BY BINARY TABLE_NAME"
    ).splitlines():
        name = identifier(name)
        add("table", query(f"SHOW CREATE TABLE `{db}`.`{name}`"))
        checksum = query(f"CHECKSUM TABLE `{db}`.`{name}` EXTENDED").split("\t")
        require(len(checksum) == 2 and checksum[1].isdecimal(), "Missing table checksum")
        add("check", checksum[1])
        add("count", query(f"SELECT COUNT(*) FROM `{db}`.`{name}`"))
    for table, field, kind, namefield in [
        ("ROUTINES", "ROUTINE_SCHEMA", "ROUTINE_TYPE", "ROUTINE_NAME"),
        ("TRIGGERS", "TRIGGER_SCHEMA", "'TRIGGER'", "TRIGGER_NAME"),
        ("EVENTS", "EVENT_SCHEMA", "'EVENT'", "EVENT_NAME"),
    ]:
        rows = query(
            f"SELECT {kind},{namefield} FROM information_schema.{table} WHERE {field}='{db}' "
            f"ORDER BY 1,BINARY {namefield}"
        ).splitlines()
        for row in rows:
            typ, name = row.split("\t")
            require(
                typ in ["FUNCTION", "PROCEDURE", "TRIGGER", "EVENT"],
                "Unknown object type",
            )
            ddl = query(f"SHOW CREATE {typ} `{db}`.`{identifier(name)}`")
            # SHOW CREATE TRIGGER adds the reconstruction timestamp as its final column.
            if typ == "TRIGGER":
                ddl = ddl.rsplit("\t", 1)[0]
            add(typ, ddl)
    return output.hexdigest()


def _verify_snapshot(s, archive):
    db = s["database"]
    tag = identifier(s["nonce"])
    name = "hs-core-drill-" + tag
    # Only the disposable container owns this anonymous Docker volume.
    proc = subprocess.run(
        [
            "docker",
            "run",
            "--rm",
            "--detach",
            "--pull=never",
            "--network=none",
            "--name",
            name,
            "--label",
            "org.manacost.core.drill=" + tag,
            "--env",
            "MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1",
            IMAGE,
            "--event-scheduler=OFF",
        ],
        capture_output=True,
        check=False,
        text=True,
        timeout=60,
    )
    require(
        proc.returncode == 0 and re.fullmatch("[a-f0-9]{64}", proc.stdout.strip()),
        "Could not start restore container",
    )
    cid = proc.stdout.strip()
    try:
        for i in range(90):
            try:
                if (
                    subprocess.check_output(
                        ["docker", "exec", cid, "cat", "/proc/1/comm"], text=True
                    ).strip()
                    == "mariadbd"
                    and sql("SELECT 1", cid) == "1"
                ):
                    break
            except RuntimeError:
                pass
            time.sleep(1)
        else:
            raise RuntimeError("Restore container did not become ready")
        _restore_in_container(db, s["charset"], s["collation"], archive, cid)
        require(
            version(db, s["prefix"], cid) == s["old_version"]
            and fingerprint(db, cid) == s["fingerprint"],
            "Isolated restore does not reproduce original database",
        )
    finally:
        subprocess.run(
            ["docker", "rm", "-f", "-v", cid],
            check=True,
            capture_output=True,
            timeout=60,
        )


def _cleanup_interrupted_drill(nonce):
    # The generation was persisted before Docker started. Query only its unique label.
    require(re.fullmatch("[a-f0-9]{24}", nonce), "Invalid database generation")
    ids = subprocess.check_output(
        [
            "docker",
            "ps",
            "-aq",
            "--no-trunc",
            "--filter",
            "label=org.manacost.core.drill=" + nonce,
        ],
        text=True,
    ).splitlines()
    require(len(ids) <= 1, "Ambiguous restore drill ownership")
    for cid in ids:
        require(re.fullmatch("[a-f0-9]{64}", cid), "Invalid restore container")
        spec = subprocess.check_output(
            ["docker", "inspect", "--format", "{{.Name}} {{.Config.Image}}", cid],
            text=True,
        ).strip()
        require(
            spec == "/hs-core-drill-" + nonce + " " + IMAGE,
            "Unexpected restore container identity",
        )
        subprocess.run(
            ["docker", "rm", "-f", "-v", cid],
            check=True,
            capture_output=True,
            timeout=60,
        )


def _state(directory):
    return json.loads((directory / "database.json").read_text())


def recovery_status(environment, recovery_dir):
    directory = boundary(environment, recovery_dir)
    if not (directory / "database.json").exists():
        return "unstarted"
    s = _state(directory)
    require(
        s["environment"] == environment
        and _matches_schema(environment, s["database"])
        and s["phase"] in STATES,
        "Invalid database recovery record",
    )
    return s["phase"]


class DatabaseMaintenance:
    def __init__(self, env, directory, state):
        self.env = env
        self.directory = directory
        self.state = state
        self.retain = False

    def phase(self, value):
        self.state["phase"] = value
        journal(self.directory, self.state)

    def keep_locked(self):
        self.retain = True

    def _migration_account(self):
        nonce = self.state["nonce"]
        require(re.fullmatch("[a-f0-9]{24}", nonce), "Invalid database generation")
        return "hscore_" + nonce

    def _stop_migration_unit(self):
        unit = "hs-core-migrate-" + self.state["nonce"] + ".service"

        def status():
            raw = subprocess.check_output(
                [
                    "systemctl",
                    "show",
                    unit,
                    "--no-pager",
                    "--property=LoadState,ActiveState,Transient,Description",
                ],
                text=True,
                timeout=10,
            )
            return dict(row.split("=", 1) for row in raw.splitlines())

        def gone(s):
            return s.get("LoadState") == "not-found" and s.get("ActiveState") == "inactive"

        details = status()
        if gone(details):
            return
        require(
            details.get("Transient") == "yes"
            and details.get("Description") == "HS core migration " + self.directory.name,
            "Refusing to stop a foreign migration unit",
        )
        stopped = subprocess.run(
            ["systemctl", "stop", unit], capture_output=True, timeout=45, check=False
        )
        details = status()
        require(
            gone(details)
            or (
                not stopped.returncode
                and details.get("ActiveState") == "inactive"
                and details.get("Transient") == "yes"
                and details.get("Description") == "HS core migration " + self.directory.name
            ),
            "Could not stop the owned migration unit",
        )

    def _remove_migrator(self):
        require(self._owns_fence(), "Application fence belongs to another or unknown generation")
        user = self._migration_account()
        # Even if the service manager cannot stop the unit, revoke its ability to write.
        try:
            self._stop_migration_unit()
        finally:
            self._revoke_migration_login(user)

    def _revoke_migration_login(self, user):
        require(_locked(self.state["user"]), "Application login fence was lost")
        hosts = sql(f"SELECT Host FROM mysql.global_priv WHERE User='{user}'")
        require(hosts in ("", "localhost"), "Unexpected migration login alias")
        if hosts:
            sql(f"ALTER USER '{user}'@'localhost' ACCOUNT LOCK")
        # A detached client survives both ACCOUNT LOCK and DROP USER on MariaDB.
        sessions = f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{user}'"
        if sql(sessions) != "0":
            try:
                sql(f"KILL USER '{user}'@'localhost'")
            except RuntimeError:
                if sql(sessions) != "0":
                    raise
        _drain(user, 10)
        sql(f"DROP USER IF EXISTS '{user}'@'localhost'")
        require(
            sql(f"SELECT COUNT(*) FROM mysql.global_priv WHERE User='{user}'") == "0",
            "Migration login still exists",
        )
        (self.directory / "migration.php").unlink(missing_ok=True)
        fsync_dir(self.directory)

    def _owner(self):
        return self.directory.parent / "database-fence-owner"

    def _owns_fence(self):
        owner = self._owner()
        return owner.is_file() and owner.read_text() == self.directory.name

    def _claim(self):
        with self._owner().open("x") as out:
            os.fchmod(out.fileno(), 0o600)
            out.write(self.directory.name)
            out.flush()
            os.fsync(out.fileno())
        fsync_dir(self.directory.parent)

    def _clear_claim(self):
        if self._owns_fence():
            self._owner().unlink()
            fsync_dir(self.directory.parent)

    def _prove_lock(self):
        require(self._owns_fence(), "DB fence belongs to another or unknown generation")
        s = self.state
        require(_locked(s["user"]), "Application login fence was lost; refuse restore")
        _drain(s["user"])
        require(
            _active_other_clients(s["database"]) == 0,
            "Unexpected client on protected database",
        )

    def begin(self):
        s = self.state
        db = s["database"]
        user = s["user"]
        require(
            sql("SELECT VERSION()").startswith("10.11."),
            "Source MariaDB version differs from restore image series",
        )
        _preflight(db, user)
        s["wp_charset"], s["wp_collate"] = _encoding(self.env)
        size = int(
            sql(
                f"SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM "
                f"information_schema.TABLES WHERE TABLE_SCHEMA='{db}'"
            )
        )
        docker_root = Path(
            subprocess.check_output(
                ["docker", "info", "--format", "{{.DockerRootDir}}"], text=True
            ).strip()
        )
        require(
            shutil.disk_usage(self.directory).free > 20 * GIB + 2 * size
            and shutil.disk_usage(docker_root).free > 20 * GIB + 2 * size,
            "Insufficient space for dump and proof",
        )
        self.phase("locking")
        self._claim()
        sql(f"ALTER USER '{user}'@'localhost' ACCOUNT LOCK")
        self.phase("locked")
        self._prove_lock()
        require(
            sql(
                f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' "
                f"AND TABLE_NAME='{identifier(s['prefix'] + 'blogs')}'"
            )
            == "0",
            "Multisite needs its own migration path",
        )
        s["old_version"] = version(db, s["prefix"])
        require(
            s["old_version"] == 60717,
            "This release supports only the proven 6.9 source schema",
        )
        s["charset"], s["collation"] = _schema(db)
        s["fingerprint"] = fingerprint(db)
        archive = self.directory / "wordpress.sql.gz"
        _dump(db, archive)
        s["dump_sha256"] = _digest(archive)
        _verify_snapshot(s, archive)
        self._prove_lock()
        require(
            fingerprint(db) == s["fingerprint"],
            "Source changed during recovery verification",
        )
        self.phase("locked")

    def migrate(self, verified_core_path):
        require(Path(verified_core_path) == PACKAGE, "Unexpected core source")
        s = self.state
        db = s["database"]
        user = self._migration_account()
        self._prove_lock()
        require(s.get("dump_sha256") and s.get("fingerprint"), "Missing verified snapshot")
        require(
            sql(f"SELECT COUNT(*) FROM mysql.global_priv WHERE User='{user}'") == "0",
            "Unexpected pre-existing migration principal",
        )
        pw = secrets.token_hex(32)
        self.phase("migrating")
        grant_db = db.replace("_", r"\_")
        php = self.directory / "migration.php"
        try:
            sql(
                f"CREATE USER '{user}'@'localhost' IDENTIFIED BY '{pw}'; "
                f"GRANT SELECT,INSERT,UPDATE,DELETE,CREATE,ALTER,INDEX ON `{grant_db}`.* TO '{user}'@'localhost'"
            )
            with php.open("x") as f:
                os.fchmod(f.fileno(), 0o600)
                f.write(_migration_php(db, s["prefix"], user, pw, s["wp_charset"], s["wp_collate"]))
            cmd = [
                "systemd-run",
                "--quiet",
                "--wait",
                "--collect",
                "--unit=hs-core-migrate-" + s["nonce"],
                "--description=HS core migration " + self.directory.name,
                "-p",
                "KillMode=control-group",
                "-p",
                "TimeoutStopSec=15",
                "-p",
                "DynamicUser=yes",
                "-p",
                "PrivateTmp=yes",
                "-p",
                "PrivateNetwork=yes",
                "-p",
                "ProtectSystem=strict",
                "-p",
                "ProtectHome=yes",
                "-p",
                "NoNewPrivileges=yes",
                "-p",
                "RestrictAddressFamilies=AF_UNIX",
                "-p",
                "RuntimeMaxSec=600",
                "-p",
                "StandardOutput=null",
                "-p",
                "StandardError=null",
                "-p",
                "LoadCredential=migration.php:" + str(php),
                "/opt/php84/bin/php",
                "-d",
                "auto_prepend_file=",
                "-d",
                "auto_append_file=",
                "-r",
                'require getenv("CREDENTIALS_DIRECTORY") . "/migration.php";',
            ]
            require(
                not subprocess.run(cmd, capture_output=True, timeout=650, check=False).returncode,
                "Isolated WordPress schema migration failed",
            )
            require(
                version(db, s["prefix"]) == 61833,
                "Wrong database version after migration",
            )
        finally:
            self._remove_migrator()

    def release(self, terminal):
        s = self.state
        u = identifier(s["user"])
        if s.get("released"):
            self._clear_claim()
            return
        require(self._owns_fence(), "Will not unlock another generation")
        self.phase(terminal)
        if _locked(u):
            sql(f"ALTER USER '{u}'@'localhost' ACCOUNT UNLOCK")
        s["released"] = True
        self.phase(terminal)
        self._clear_claim()

    def rollback(self):
        s = self.state
        phase = s["phase"]
        if phase in ("committed", "restored"):
            self.release(phase)
            return
        if phase == "locking":
            raise RuntimeError(
                "Interrupted while acquiring account fence; verify ownership manually"
            )
        require(self._owns_fence() and _locked(s["user"]), "Application fence was lost")
        if phase in ("migrating", "restoring"):
            self._remove_migrator()
            raise RuntimeError(
                "Potentially changed database: leave application locked for operator recovery"
            )
        self.release("restored")


def _migration_php(db, prefix, user, pw, charset, collation):
    for value in (db, user, prefix, charset):
        identifier(value)
    if collation:
        identifier(collation)
    require(re.fullmatch("[a-f0-9]{64}", pw), "Invalid generated credential")
    return f"""<?php
define('DB_NAME', '{db}'); define('DB_USER', '{user}'); define('DB_PASSWORD', '{pw}');
define('DB_HOST', 'localhost:{SOCKET}'); define('DB_CHARSET','{charset}'); define('DB_COLLATE','{collation}');
$table_prefix='{prefix}';
define('ABSPATH','{PACKAGE}/'); define('WP_CONTENT_DIR','/nonexistent-hs-core-content');
define('WP_INSTALLING',true); define('DISABLE_WP_CRON',true); define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISALLOW_FILE_MODS',true); define('WP_CACHE',false);
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/';
require ABSPATH . 'wp-settings.php'; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; wp_upgrade();
if (!empty($GLOBALS['EZSQL_ERROR'])) {{ exit(74); }}
"""


@contextlib.contextmanager
def maintenance_database(environment, recovery_dir):
    directory = boundary(environment, recovery_dir)
    require(
        recovery_status(environment, directory) == "unstarted",
        "Database maintenance already started",
    )
    db, user, prefix = _config(environment)
    state = {
        "environment": environment,
        "database": db,
        "user": user,
        "prefix": prefix,
        "nonce": secrets.token_hex(12),
    }
    hold = DatabaseMaintenance(environment, directory, state)
    try:
        hold.begin()
        yield hold
    except BaseException:
        if not hold.retain and state.get("phase") in (
            "locked",
            "migrating",
            "restoring",
        ):
            hold.rollback()
        raise
    else:
        require(
            state.get("phase") == "migrating",
            "Refusing to commit a generation without migration",
        )
        hold._prove_lock()
        hold.release("committed")


def recover_database(environment, recovery_dir):
    directory = boundary(environment, recovery_dir)
    phase = recovery_status(environment, directory)
    if phase == "unstarted":
        return
    s = _state(directory)
    db, user, prefix = _config(environment)
    require(
        (s["database"], s["user"], s["prefix"]) == (db, user, prefix),
        "Recovery target identity changed",
    )
    if phase == "locked":
        _cleanup_interrupted_drill(s["nonce"])
    DatabaseMaintenance(environment, directory, s).rollback()


def quiesce_interrupted_migration(environment, recovery_dir):
    directory = boundary(environment, recovery_dir)
    require(
        recovery_status(environment, directory) in ("migrating", "restoring"),
        "No interrupted migration to quiesce",
    )
    s = _state(directory)
    require(
        _config(environment) == (s["database"], s["user"], s["prefix"]),
        "Recovery target identity changed",
    )
    hold = DatabaseMaintenance(environment, directory, s)
    hold._remove_migrator()
    hold._prove_lock()


def verify_recovery_fence(environment, recovery_dir):
    directory = boundary(environment, recovery_dir)
    require(
        recovery_status(environment, directory) in ("locked", "migrating", "restoring"),
        "No owned active recovery fence",
    )
    s = _state(directory)
    require(
        _config(environment) == (s["database"], s["user"], s["prefix"]),
        "Application configuration changed",
    )
    DatabaseMaintenance(environment, directory, s)._prove_lock()
