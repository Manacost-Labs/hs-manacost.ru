"""Root-only, opt-in. Exercises a pair of disposable MariaDB instances, never site databases."""

import argparse
import contextlib
import hashlib
import importlib.util
import os
import re
import secrets
import shutil
import signal
import subprocess
import tempfile
import time
from pathlib import Path
from unittest.mock import patch

MODULE = Path(__file__).resolve().parents[1] / "ops/ci/wp_core_database.py"
spec = importlib.util.spec_from_file_location("core_db_fixture", MODULE)
db = importlib.util.module_from_spec(spec)
spec.loader.exec_module(db)


def extract(archive, target):
    target.mkdir(mode=0o755)
    subprocess.run(
        ["tar", "-xzf", str(archive), "--strip-components=1", "-C", str(target)],
        check=True,
    )


def check_operator_config(directory):
    path = directory / ".my.cnf"

    def rejected(candidate):
        with patch.object(db, "ADMIN_DEFAULTS", candidate):
            try:
                db._operator_client("mariadb")
            except (OSError, RuntimeError):
                return
            raise AssertionError("Unsafe operator config was accepted")

    rejected(path)
    path.touch(mode=0o600)
    link = directory / "link"
    link.symlink_to(path)
    rejected(link)
    link.unlink()
    link.hardlink_to(path)
    rejected(path)
    link.unlink()
    path.chmod(0o640)
    rejected(path)
    path.chmod(0o600)
    os.chown(path, 65534, 65534)
    rejected(path)
    os.chown(path, 0, 0)
    subprocess.run(["setfacl", "-m", "u:nobody:---", str(path)], check=True)
    assert path.stat().st_mode & 0o777 == 0o600
    rejected(path)
    subprocess.run(["setfacl", "-b", str(path)], check=True)
    bad = directory / "parent"
    bad.mkdir(mode=0o700)
    (bad / ".my.cnf").touch(mode=0o600)
    bad.chmod(0o777)
    rejected(bad / ".my.cnf")
    bad.chmod(0o700)
    link.symlink_to(bad, target_is_directory=True)
    rejected(link / ".my.cnf")
    link.unlink()
    with patch.object(db, "ADMIN_DEFAULTS", path):
        for client in ("mariadb", "mariadb-dump"):
            assert db._operator_client(client)[:2] == [client, "--defaults-file=" + str(path)]
    return path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--old-core", type=Path, required=True)
    parser.add_argument("--new-core", type=Path, required=True)
    args = parser.parse_args()
    expected = [
        (
            args.old_core,
            "9a3c0b04cb05186f6b2cad955bd6b0d709ea21985476c8ace425ffd336fcb513",
        ),
        (
            args.new_core,
            "053857d980eaee8702c617c685948becb9be2523ba0dcbc98e4dbb2300367c79",
        ),
    ]
    for archive, digest in expected:
        with archive.open("rb") as f:
            if hashlib.file_digest(f, "sha256").hexdigest() != digest:
                raise ValueError("Untrusted core archive")
    assert os.geteuid() == 0
    with tempfile.TemporaryDirectory(prefix="hs-core-db-test.", dir="/tmp") as tmp:
        base = Path(tmp)
        base.chmod(0o711)
        sock = base / "socket"
        sock.mkdir(mode=0o755)
        name = "hs-core-db-test-" + secrets.token_hex(10)
        subprocess.run(
            [
                "docker",
                "run",
                "--rm",
                "--detach",
                "--pull=never",
                "--network=none",
                "--tmpfs",
                "/var/lib/mysql:size=650m",
                "--name",
                name,
                "--mount",
                f"type=bind,source={sock},target=/run/mysqld",
                "-e",
                "MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1",
                db.IMAGE,
            ],
            check=True,
            stdout=subprocess.DEVNULL,
        )
        try:
            with tempfile.TemporaryDirectory(
                prefix="hs-core-test-client.", dir="/run"
            ) as clientdir:
                cnf = check_operator_config(Path(clientdir))
                sandbox(base, sock, name, args, cnf)
        finally:
            subprocess.run(
                ["docker", "rm", "-f", "-v", name],
                check=True,
                stdout=subprocess.DEVNULL,
            )


def check_inherited_procedures(schema, app, production, prod_app):
    owner = f"'{prod_app}'@'%'"

    def reject(create, drop):
        db.sql(f"USE {schema}; " + create)
        try:
            try:
                db._review_definers(schema, app)
            except RuntimeError as err:
                assert "Unreviewed SQL object" in str(err)
            else:
                raise AssertionError("Unexpected stored object accepted")
        finally:
            db.sql(f"USE {schema}; " + drop)

    with patch.object(
        db, "_config", side_effect=AssertionError("Unexpected canonical config read")
    ):
        db._review_definers(schema, app)
        reject(
            "CREATE DEFINER='does_not_exist'@'%' PROCEDURE outsider() SQL SECURITY INVOKER SELECT 1",
            "DROP PROCEDURE outsider",
        )
    identical = f"CREATE DEFINER={owner} PROCEDURE legacy(IN n INT) SQL SECURITY DEFINER SELECT n+1"
    db.sql(f"USE {production}; " + identical)
    for item in (
        identical.replace("n+1", "n+2"),
        identical.replace("IN n INT", "IN n BIGINT"),
        identical.replace("legacy", "renamed"),
        identical.replace("SECURITY DEFINER", "SECURITY INVOKER"),
        identical.replace(owner, f"'{prod_app}'@'localhost'"),
        identical.replace(owner, f"'{app}'@'%'"),
    ):
        name = "renamed" if "renamed" in item else "legacy"
        reject(item, "DROP PROCEDURE " + name)
    reject(
        f"CREATE DEFINER={owner} TRIGGER orphan AFTER INSERT ON mem FOR EACH ROW SET @dummy=1",
        "DROP TRIGGER orphan",
    )
    reject(
        f"CREATE DEFINER={owner} EVENT orphan ON SCHEDULE EVERY 1 YEAR DISABLE DO SELECT 1",
        "DROP EVENT orphan",
    )
    reject(
        f"CREATE DEFINER={owner} FUNCTION legacy() RETURNS INT DETERMINISTIC RETURN 1",
        "DROP FUNCTION legacy",
    )
    db.sql(f"USE {schema}; " + identical)
    # Only the disposable negative fixture creates an active account with the same name.
    db.sql(f"CREATE USER {owner}")
    try:
        for site, user in ((schema, app), (production, prod_app)):
            try:
                db._review_definers(site, user)
            except RuntimeError as err:
                assert "Unreviewed SQL object" in str(err)
            else:
                raise AssertionError("Existing wildcard owner accepted")
    finally:
        db.sql(f"DROP USER {owner}")
    db._review_definers(production, prod_app)
    db._review_definers(schema, app)
    assert (
        db.sql(f"SELECT COUNT(*) FROM mysql.global_priv WHERE User='{prod_app}' AND Host='%'")
        == "0"
    )
    print(
        "Exact legacy DEFINER procedure accepted. Changed body, signature, name, security, principal and other object types rejected.",
        flush=True,
    )


def exercise_object_cache(base, package, source, run):
    """Use a private Redis socket and the committed real WP/MariaDB fixture."""
    site = base / "cached-site"
    shutil.copytree(package, site)
    content = site / "wp-content"
    content.mkdir()
    root = MODULE.parents[2]
    shutil.copy(
        root / "wordpress/plugins/redis-cache/includes/object-cache.php",
        content / "object-cache.php",
    )
    worker = base / "cache-worker.php"
    shutil.copy(root / "ops/ci/wp_core_object_cache.php", worker)
    (site / ".maintenance").write_text("<?php $upgrading=time();")
    rd = base / "private-redis"
    rd.mkdir()
    os.chown(rd, 65534, 65534)
    sock = rd / "redis.sock"
    privilege = ["setpriv", "--reuid=nobody", "--regid=nogroup", "--clear-groups", "--no-new-privs"]
    server = subprocess.Popen(
        privilege
        + [
            "redis-server",
            "--port",
            "0",
            "--unixsocket",
            str(sock),
            "--unixsocketperm",
            "700",
            "--dir",
            str(rd),
            "--save",
            "",
            "--appendonly",
            "no",
        ],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    try:
        for _ in range(40):
            if sock.is_socket():
                break
            assert server.poll() is None
            time.sleep(0.1)
        else:
            raise RuntimeError("Test Redis socket unavailable")
        client = ["redis-cli", "-s", str(sock), "--raw"]

        def cli(*command):
            return run(
                client + list(command), capture_output=True, check=True, text=True
            ).stdout.strip()

        original_cfg = (source / "wp-config.php").read_text()
        common = privilege + [
            "/opt/php84/bin/php",
            "-d",
            "auto_prepend_file=",
            "-d",
            "auto_append_file=",
        ]

        for dbnum, salt in ((0, ""), (3, "fixture:")):
            settings = f"define('WP_REDIS_SCHEME','unix');define('WP_REDIS_PATH','{sock}');"
            if salt:
                settings += (
                    f"define('WP_REDIS_PREFIX','{salt}');define('WP_REDIS_DATABASE',{dbnum});"
                )
            (site / "wp-config.php").write_text(
                original_cfg.replace("<?php", "<?php\n" + settings, 1)
            )
            ns = salt + "wp:"
            scope = hashlib.sha256(
                "\n".join(
                    [
                        str(dbnum),
                        ns + "options:alloptions",
                        ns + "user_meta:1",
                        ns + "transient:wp_core_block_css_files",
                    ]
                ).encode()
            ).hexdigest()
            def action(op, pin=scope):
                return run(
                    common + [str(worker), op, str(site), "localhost.invalid", pin],
                    text=True,
                    capture_output=True,
                    check=False,
                )

            seed = """define('SHORTINIT',true);define('WP_INSTALLING',true);require $argv[1].'/wp-load.php';wp_installing(false);
                wp_cache_set('alloptions',['db_version'=>'60717','other'=>'old'],'options');
                wp_cache_set('db_version','60717','options');wp_cache_set('non_autoloaded','old','options');
                wp_cache_set(7,['admin_color'=>['fresh']],'user_meta');wp_cache_set('wp_core_block_css_files','old','transient');
                exit(get_option('db_version')==='60717'?0:1);"""
            run(common + ["-r", seed, str(site)], check=True, stdout=subprocess.DEVNULL)
            stale = action("verify")
            assert stale.returncode == 4 and stale.stdout == "HS_CORE_CACHE_STALE\n"
            assert action("purge", "0" * 64).returncode == 3, "Foreign namespace accepted"
            assert action("verify").returncode == 4
            adjacent = "neighbor:" + ns + "options:alloptions"
            cli("-n", str(dbnum), "SET", adjacent, "keep")
            cli("-n", str(dbnum), "SET", ns + "other:x", "keep")
            cli("-n", str(dbnum), "SET", ns + "transient:other", "keep")
            cli("-n", "6", "SET", ns + "options:alloptions", "keep")
            cleared = action("purge")
            assert cleared.returncode == 0 and cleared.stdout == "HS_CORE_CACHE_OK\n"
            for name in (
                "options:alloptions",
                "options:db_version",
                "options:non_autoloaded",
                "user_meta:7",
                "transient:wp_core_block_css_files",
            ):
                assert cli("-n", str(dbnum), "EXISTS", ns + name) == "0"
            assert cli("-n", str(dbnum), "GET", adjacent) == "keep"
            assert (
                cli("-n", str(dbnum), "GET", ns + "other:x") == "keep"
                and cli("-n", str(dbnum), "GET", ns + "transient:other") == "keep"
            )
            assert cli("-n", "6", "GET", ns + "options:alloptions") == "keep"
            result = action("verify")
            assert result.returncode == 0 and result.stdout == "HS_CORE_CACHE_OK\n"
            assert action("purge").returncode == 0 and action("purge").returncode == 0
        print(
            "Actual WP/Redis stale normal options reproduced; target options, usermeta and CSS transient invalidated under app UID, other namespaces and DB retain values. PASS",
            flush=True,
        )
    finally:
        server.terminate()
        server.wait(timeout=10)


def sandbox(base, sock, name, args, cnf):
    app = "fixtureapp"
    schema = "wpfixture"
    production = "prodreference"
    prod_app = "prodrefapp"
    prefix = "wp_"
    env = "staging"
    source = base / "old"
    package = base / "new"
    recovery = base / "proof"
    recovery.mkdir(mode=0o700)
    (recovery / env).mkdir(mode=0o700)

    def generation():
        p = recovery / env / ("0" * 40 + "-" + secrets.token_hex(16))
        p.mkdir(mode=0o700)
        return p

    extract(args.old_core, source)
    extract(args.new_core, package)
    shutil.rmtree(package / "wp-content")
    assert (
        subprocess.run(
            ["docker", "inspect", "--format", "{{.HostConfig.NetworkMode}}", name],
            capture_output=True,
            text=True,
            check=True,
        ).stdout.strip()
        == "none"
    )
    real_run = subprocess.run

    def run(argv, *a, **kw):
        if argv[0] == "systemd-run":
            # Production has regular /run and /var/cache paths; bridge only these temporary
            # fixture paths through systemd's private /tmp, preserving DynamicUser etc.
            argv = [argv[0], "-p", f"BindReadOnlyPaths={package} {sock}", *argv[1:]]
        return real_run(argv, *a, **kw)

    with contextlib.ExitStack() as stack:
        for attr, value in [
            ("SOCKET", str(sock / "mysqld.sock")),
            ("ADMIN_DEFAULTS", cnf),
            ("RECOVERY", recovery),
            ("PACKAGE", package),
            (
                "SITES",
                {
                    env: ("fixture", hashlib.sha256(schema.encode()).hexdigest()),
                    "production": ("reference", hashlib.sha256(production.encode()).hexdigest()),
                },
            ),
        ]:
            stack.enter_context(patch.object(db, attr, value))
        stack.enter_context(
            patch.object(
                db,
                "_source_configuration",
                side_effect=lambda env: (
                    (source / "wp-config.php").read_text()
                    if env == "staging"
                    else (source / "reference-config.php").read_text()
                ),
            )
        )
        stack.enter_context(patch.object(db.subprocess, "run", side_effect=run))
        for i in range(90):
            try:
                if (
                    subprocess.check_output(
                        ["docker", "exec", name, "cat", "/proc/1/comm"], text=True
                    ).strip()
                    == "mariadbd"
                    and db.sql("SELECT 1", name) == "1"
                ):
                    break
            except RuntimeError:
                pass
            time.sleep(0.5)
        else:
            raise RuntimeError("Fixture unavailable")
        # The source fixture root has its own generated credential. The proof container keeps
        # --no-defaults and never sees this host-side file.
        fixture_password = secrets.token_hex(32)
        cnf.write_text("[client]\npassword=" + fixture_password + "\n")
        db.sql(f"ALTER USER 'root'@'localhost' IDENTIFIED BY '{fixture_password}'", name)
        denied = real_run(
            [
                "mariadb",
                "--no-defaults",
                "--protocol=socket",
                "--socket=" + db.SOCKET,
                "-uroot",
                "-e",
                "SELECT 1",
            ],
            capture_output=True,
            check=False,
            text=True,
        )
        assert denied.returncode and "1045" in denied.stderr
        assert db.sql("SELECT CURRENT_USER()") == "root@localhost"
        db.sql(
            f"CREATE DATABASE {schema};CREATE USER '{app}'@'localhost';"
            f"GRANT ALL ON {schema}.* TO '{app}'@'localhost'"
        )
        (source / "wp-content" / "uploads").mkdir(exist_ok=True)
        os.chown(source / "wp-content" / "uploads", 65534, 65534)
        cfg = source / "wp-config.php"
        cfg.write_text(f"""<?php
define('DB_NAME','{schema}');
define('DB_USER','{app}');
define('DB_PASSWORD','');
define('DB_HOST','localhost:{db.SOCKET}');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HTTP_BLOCK_EXTERNAL',true);define('DISABLE_WP_CRON',true);
$table_prefix='{prefix}';
if(!defined('ABSPATH'))define('ABSPATH',__DIR__.'/');require ABSPATH.'wp-settings.php';""")
        (source / "reference-config.php").write_text(
            cfg.read_text()
            .replace("'" + schema + "'", "'" + production + "'")
            .replace("'" + app + "'", "'" + prod_app + "'")
        )
        db.sql(
            f"CREATE DATABASE {production}; CREATE USER '{prod_app}'@'localhost'; GRANT ALL ON {production}.* TO '{prod_app}'@'localhost'"
        )
        wrong = cfg.read_text().replace("'" + schema + "'", "'" + production + "'")
        with patch.object(db, "_source_configuration", return_value=wrong):
            try:
                db._config(env)
            except RuntimeError as err:
                assert "Unexpected site DB" in str(err)
            else:
                raise AssertionError("Cross-environment database name accepted")
        bad_record = generation()
        db.journal(bad_record, {"environment": env, "database": production, "phase": "migrating"})
        try:
            db.recovery_status(env, bad_record)
        except RuntimeError as err:
            assert "Invalid database recovery record" in str(err)
        else:
            raise AssertionError("Cross-environment recovery journal accepted")
        cfg.chmod(0o644)
        real_run(
            [
                "setpriv",
                "--reuid=nobody",
                "--regid=nogroup",
                "--clear-groups",
                "/opt/php84/bin/php",
                "/usr/local/bin/wp",
                "--path=" + str(source),
                "core",
                "install",
                "--url=http://localhost.invalid",
                "--title=fixture",
                "--admin_user=fixtureadmin",
                "--admin_password=unused-fixture-secret",
                "--admin_email=fixture@example.invalid",
                "--skip-email",
                "--skip-plugins",
                "--skip-themes",
            ],
            check=True,
            stdout=subprocess.DEVNULL,
        )
        for invalid in (
            "",
            "define('DB_HOST',getenv('HOST'));",
            "define('DB_HOST','host.example.invalid');",
            "define('DB_HOST','127.0.0.1');",
            "/*\ndefine('DB_HOST','localhost');\n*/",
            "define('DB_HOST','localhost');\nif ($x) define('DB_HOST',getenv('HOST'));",
        ):
            try:
                db._validate_socket(invalid)
            except RuntimeError:
                pass
            else:
                raise AssertionError("Ambiguous DB endpoint accepted")
        with patch.object(db.subprocess, "check_output", return_value=db.SOCKET) as php_socket:
            db._validate_socket("define('DB_HOST','localhost');")
            assert php_socket.call_count == 2
        assert db.database_state(env) == 60717
        db.sql(f"""USE {schema};
CREATE TABLE my(n int) ENGINE=MyISAM; CREATE TABLE mem(n int) ENGINE=MEMORY;
INSERT INTO my VALUES(1); INSERT INTO mem VALUES(2);
CREATE DEFINER='{app}'@'localhost' TRIGGER t AFTER INSERT ON my FOR EACH ROW INSERT INTO mem VALUES(NEW.n);
CREATE DEFINER='{app}'@'localhost' PROCEDURE qa() SQL SECURITY INVOKER SELECT COUNT(*) FROM {schema}.my;
CREATE DEFINER='{app}'@'localhost' EVENT ev ON SCHEDULE EVERY 1 YEAR DISABLE DO INSERT INTO my VALUES(100);
""")
        check_inherited_procedures(schema, app, production, prod_app)
        client = [
            "mariadb",
            "--no-defaults",
            "--socket=" + db.SOCKET,
            "-u" + app,
            "-NB",
            "--unbuffered",
        ]
        with subprocess.Popen(
            client, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True
        ) as held:
            held.stdin.write("SELECT CONNECTION_ID();\n")
            held.stdin.flush()
            assert held.stdout.readline().strip().isdecimal()
            db.sql(f"ALTER USER '{app}'@'localhost' ACCOUNT LOCK")
            denied = real_run(
                client + ["-e", "SELECT 1"], capture_output=True, check=False, text=True
            )
            assert denied.returncode and "4151" in denied.stderr
            held.stdin.write(f"INSERT INTO {schema}.mem VALUES(9); SELECT ROW_COUNT();\n")
            held.stdin.flush()
            assert held.stdout.readline().strip() == "1"
            try:
                db._drain(app, timeout=0)
            except RuntimeError as err:
                assert "did not drain" in str(err)
            else:
                raise AssertionError("Locked login still had an active session")
            held.stdin.close()
            held.wait(timeout=5)
        db._drain(app, timeout=1)
        db.sql(f"ALTER USER '{app}'@'localhost' ACCOUNT UNLOCK; DELETE FROM {schema}.mem WHERE n=9")
        old = db.fingerprint(schema)
        first = generation()

        class Injected(Exception):
            pass

        try:
            with db.maintenance_database(env, first) as hold:
                assert db.recovery_status(env, first) == "locked" and db._locked(app)
                db.verify_recovery_fence(env, first)
                raise Injected()
        except Injected:
            pass
        assert db.recovery_status(env, first) == "restored" and not db._locked(app)
        assert db.database_state(env) == 60717 and db.fingerprint(schema) == old
        db.recover_database(env, first)
        print(
            "Pre-migration error releases the fence; confirmed equivalent restore of all data/engines, routines, trigger and event on the isolated same-name DB.",
            flush=True,
        )
        second = generation()
        with db.maintenance_database(env, second) as hold:
            hold.migrate(package)
        assert (
            db.database_state(env) == 61833
            and db.recovery_status(env, second) == "committed"
            and not db._locked(app)
        )
        db.sql(f"USE {schema};INSERT INTO my VALUES(5);")
        db.recover_database(env, second)
        assert db.sql(f"SELECT COUNT(*) FROM {schema}.mem") == "2"
        print(
            "Committed generation preserves post-migration writes on repeated recovery.",
            flush=True,
        )
        exercise_object_cache(base, package, source, real_run)
        # Restart from the old version number only within this disposable fixture. Kill
        # the Python orchestrator after an actual migration-unit SQL write has committed.
        third = generation()
        foreign = generation()
        db.sql(
            f"UPDATE {schema}.wp_options SET option_value='60717' WHERE option_name='db_version'"
        )
        loader = db._migration_php

        def blocking_loader(*args):
            pause = (
                f"$fixture=new mysqli('localhost',DB_USER,DB_PASSWORD,DB_NAME,0,'{db.SOCKET}'); "
                "$fixture->query('INSERT INTO my VALUES(7)'); sleep(120); "
            )
            return loader(*args).replace("require ABSPATH", pause + "require ABSPATH", 1)

        worker = os.fork()
        if worker == 0:
            try:
                with (
                    patch.object(db, "_migration_php", side_effect=blocking_loader),
                    db.maintenance_database(env, third) as hold,
                ):
                    hold.migrate(package)
            finally:
                os._exit(51)
        try:
            for i in range(240):
                assert os.waitpid(worker, os.WNOHANG)[0] == 0, (
                    "Fixture migration exited before interruption"
                )
                if db.sql(f"SELECT COUNT(*) FROM {schema}.my WHERE n=7") == "1":
                    break
                time.sleep(0.5)
            else:
                raise RuntimeError("Fixture migration did not reach first write")
            os.kill(worker, signal.SIGKILL)
            os.waitpid(worker, 0)
            worker = None
            s = db._state(third)
            account = "hscore_" + s["nonce"]
            cred = third / "migration.php"
            assert s["phase"] == "migrating" and cred.is_file() and db._locked(app)
            db.recover_database(env, second)
            db.journal(foreign, dict(s))
            try:
                db.quiesce_interrupted_migration(env, foreign)
            except RuntimeError as err:
                assert "another" in str(err)
            else:
                raise AssertionError("Foreign generation stopped a live migrator")
            assert (
                db.sql(
                    f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{account}'"
                )
                == "1"
            )
            assert db._locked(app) and cred.is_file()
            passwd = re.search(
                r"define\('DB_PASSWORD', '([a-f0-9]{64})'\)", cred.read_text()
            ).group(1)
            cnf = third / "orphan-client.cnf"
            with cnf.open("x") as out:
                os.fchmod(out.fileno(), 0o600)
                out.write("[client]\npassword=" + passwd + "\n")
            argv = [
                "mariadb",
                "--defaults-file=" + str(cnf),
                "--protocol=socket",
                "--socket=" + db.SOCKET,
                "-u" + account,
                "--skip-reconnect",
                "--unbuffered",
                "-NB",
            ]
            with subprocess.Popen(
                argv, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True
            ) as orphan:
                orphan.stdin.write("SELECT CONNECTION_ID();\n")
                orphan.stdin.flush()
                assert orphan.stdout.readline().strip().isdecimal()
                cnf.unlink()
                assert (
                    db.sql(
                        f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{account}'"
                    )
                    == "2"
                )
                db.quiesce_interrupted_migration(env, third)
                orphan.stdin.close()
                orphan.wait(timeout=5)
            db.quiesce_interrupted_migration(env, third)
            try:
                db.recover_database(env, third)
            except RuntimeError as err:
                assert "operator recovery" in str(err)
            else:
                raise AssertionError("Indeterminate migration must require operator attention")
            assert (
                db.sql(
                    f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{account}'"
                )
                == "0"
            )
            assert db.sql(f"SELECT COUNT(*) FROM mysql.global_priv WHERE User='{account}'") == "0"
            assert (
                not cred.exists()
                and db._locked(app)
                and db.sql(f"SELECT COUNT(*) FROM {schema}.mem") == "3"
            )
            # A service-manager error still retires this known principal and its file.
            db.sql(f"CREATE USER '{account}'@'localhost' ACCOUNT LOCK")
            cred.touch(mode=0o600)
            with patch.object(
                db.DatabaseMaintenance,
                "_stop_migration_unit",
                side_effect=RuntimeError("injected stop error"),
            ):
                try:
                    db.quiesce_interrupted_migration(env, third)
                except RuntimeError as err:
                    assert "injected stop error" in str(err)
                else:
                    raise AssertionError("Service-manager error was hidden")
            assert (
                not cred.exists()
                and db.sql(f"SELECT COUNT(*) FROM mysql.global_priv WHERE User='{account}'") == "0"
            )
            assert (
                db.recovery_status(env, third) == "migrating"
                and (third / "wordpress.sql.gz").exists()
            )
            print(
                "Killed orchestrator: stopped owned worker, disconnected independent client, removed temporary credential and login. Current writes, snapshot and application fence survived. Foreign generation rejected. PASS",
                flush=True,
            )
        finally:
            if worker:
                try:
                    os.kill(worker, signal.SIGKILL)
                    os.waitpid(worker, 0)
                except ProcessLookupError:
                    pass
            if (third / "database.json").is_file():
                worker_unit = "hs-core-migrate-" + db._state(third)["nonce"] + ".service"
                subprocess.run(
                    ["systemctl", "stop", worker_unit], capture_output=True, check=False, timeout=45
                )


if __name__ == "__main__":
    main()
