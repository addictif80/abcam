"""Accès base de données : MariaDB par socket Unix en production (PyMySQL, compte `nvr-core` aux droits limités), SQLite en test.
Placeholders `?` partout (convertis en %s pour MariaDB). Dates stockées en UTC « AAAA-MM-JJ HH:MM:SS.mmm »."""
import sqlite3
import threading
from datetime import datetime, timezone

FMT = "%Y-%m-%d %H:%M:%S.%f"


def to_db(dt: datetime) -> str:
    return dt.astimezone(timezone.utc).strftime(FMT)[:-3]


def from_db(v) -> datetime:
    if isinstance(v, datetime):
        return v.replace(tzinfo=timezone.utc)
    return datetime.strptime(str(v)[:23].ljust(23, "0") if "." in str(v) else str(v) + ".000", FMT[:-1] + "f").replace(tzinfo=timezone.utc)


class Db:
    def __init__(self, dsn: str):
        self.lock = threading.RLock()
        self.dsn = dsn
        if dsn.startswith("sqlite:"):
            self.kind = "sqlite"
            self.conn = sqlite3.connect(dsn[7:], check_same_thread=False, isolation_level=None, timeout=30)
            self.conn.row_factory = sqlite3.Row
            self.conn.execute("PRAGMA foreign_keys=ON")
            self.conn.execute("PRAGMA journal_mode=WAL")
        elif dsn.startswith("mysql:"):
            self.kind = "mysql"
            self.opts = dict(p.split("=", 1) for p in dsn[6:].split(","))
            self.conn = None
            self._connect()
        else:
            raise ValueError("DSN inconnu")

    def _connect(self):
        import pymysql
        # `password` n'existe que pour les essais ; en production : authentification par utilisateur système (plugin unix_socket), sans mot de passe.
        self.conn = pymysql.connect(unix_socket=self.opts["socket"], user=self.opts["user"], password=self.opts.get("password", ""), database=self.opts["db"], autocommit=True,
                                    charset="utf8mb4", cursorclass=pymysql.cursors.DictCursor, connect_timeout=5, read_timeout=30)

    def _alive(self):
        try:
            self.conn.ping(reconnect=False)
        except Exception:  # noqa: BLE001 — connexion perdue (redémarrage de MariaDB) : on se reconnecte
            self._connect()

    def _prep(self, sql: str) -> str:
        return sql.replace("?", "%s") if self.kind == "mysql" else sql

    def execute(self, sql: str, params=()) -> int:
        with self.lock:
            if self.kind == "mysql":
                self._alive()
                with self.conn.cursor() as c:
                    c.execute(self._prep(sql), params)
                    return c.lastrowid or 0
            cur = self.conn.execute(sql, params)
            return cur.lastrowid or 0

    def query(self, sql: str, params=()) -> list[dict]:
        with self.lock:
            if self.kind == "mysql":
                self._alive()
                with self.conn.cursor() as c:
                    c.execute(self._prep(sql), params)
                    return list(c.fetchall())
            return [dict(r) for r in self.conn.execute(sql, params).fetchall()]

    def one(self, sql: str, params=()):
        r = self.query(sql, params)
        return r[0] if r else None

    def setting(self, key: str, default=None):
        r = self.one("SELECT value FROM settings WHERE `key` = ?" if self.kind == "mysql" else 'SELECT value FROM settings WHERE "key" = ?', (key,))
        return r["value"] if r and r["value"] is not None else default
