"""Annuaire LDAP en LECTURE SEULE (bind + search, rien d'autre : aucune écriture n'existe dans ce module).

Pourquoi ici et pas dans PHP : le réglage TLS de libldap (extension PHP) est global au processus et ne peut pas être changé une fois la première
connexion TLS ouverte (un même processus ne peut donc pas passer de « vérifier » à « ignorer » le certificat). Ici chaque connexion a son propre contexte TLS.

- LDAPS ou StartTLS obligatoire (jamais de mot de passe en clair). Certificat vérifié (chaîne ET nom du serveur) sauf réglage explicite.
- Le compte de service ne sert qu'à chercher l'utilisateur et ses groupes ; le mot de passe de la personne est vérifié par un bind à son nom.
- Mot de passe vide refusé AVANT tout appel réseau : un bind LDAP à mot de passe vide réussit comme bind « anonyme ».
- Tout ce qui entre dans un filtre passe par escape_filter_chars ; l'identifiant est en plus limité à un jeu de caractères sûr.
"""
import re
import ssl
from dataclasses import dataclass

from ldap3 import NONE, SIMPLE, SUBTREE, Connection, Server, Tls
from ldap3.core.exceptions import LDAPException
from ldap3.utils.conv import escape_filter_chars

LOGIN_RE = re.compile(r"^[A-Za-z0-9._@-]{1,64}\Z")
ATTR_RE = re.compile(r"^[A-Za-z][A-Za-z0-9-]{0,31}\Z")
ROLES = ("admin", "user", "viewer")        # du plus au moins privilégié


class Refused(Exception):
    """Identifiants refusés ou aucun groupe autorisé (jamais précisé à l'utilisateur)."""


class Unavailable(Exception):
    """Annuaire injoignable ou mal configuré : message destiné à l'administrateur."""


@dataclass
class Cfg:
    host: str
    port: int
    security: str
    verify: bool
    base_dn: str
    bind_dn: str
    bind_password: str
    user_base: str
    user_filter: str
    group_base: str
    groups: dict
    attr_mail: str
    attr_name: str

    @staticmethod
    def parse(raw) -> "Cfg":
        try:
            g = raw["groups"]
            c = Cfg(str(raw["host"]), int(raw["port"]), str(raw["security"]), bool(raw["verify"]), str(raw["base_dn"]), str(raw["bind_dn"]), str(raw.get("bind_password") or ""),
                    str(raw.get("user_base") or "") or "cn=users," + str(raw["base_dn"]), str(raw["user_filter"]), str(raw.get("group_base") or "") or "cn=groups," + str(raw["base_dn"]),
                    {r: str(g[r]) for r in ROLES}, str(raw["attr_mail"]), str(raw["attr_name"]))
        except (KeyError, TypeError, ValueError) as e:
            raise ValueError("configuration LDAP invalide") from e
        if (not c.host or not re.fullmatch(r"[A-Za-z0-9.:\-\[\]]{1,253}", c.host) or not 1 <= c.port <= 65535 or c.security not in ("ldaps", "starttls")
                or c.user_filter.count("{login}") != 1 or c.user_filter.count("(") != c.user_filter.count(")") or not c.user_filter.startswith("(")
                or not ATTR_RE.match(c.attr_mail) or not ATTR_RE.match(c.attr_name) or any(not v for v in c.groups.values())):
            raise ValueError("configuration LDAP invalide")
        return c


def _tls_hint(cfg: Cfg, err: Exception) -> str:
    msg = f"{type(err).__name__} : {str(err)[:160]}"
    if cfg.verify:
        msg += " — si le serveur utilise un certificat auto-signé (cas du Serveur LDAP Synology par défaut), décochez « Vérifier le certificat » (réseau privé / Tailscale uniquement)."
    return msg


def _server(cfg: Cfg) -> Server:
    tls = Tls(validate=ssl.CERT_REQUIRED if cfg.verify else ssl.CERT_NONE, valid_names=[cfg.host.strip("[]")] if cfg.verify else None)
    return Server(cfg.host.strip("[]"), port=cfg.port, use_ssl=cfg.security == "ldaps", tls=tls, get_info=NONE, connect_timeout=5)


def _open(cfg: Cfg, user: str | None = None, password: str | None = None) -> Connection:
    """Connexion TLS (LDAPS ou StartTLS) puis bind. Lève Unavailable si le serveur / TLS échoue ; renvoie une connexion non liée si user est None."""
    try:
        c = Connection(_server(cfg), user=user, password=password, authentication=SIMPLE, receive_timeout=8, raise_exceptions=False, auto_bind=False)
        c.open()
        if cfg.security == "starttls" and not c.start_tls():
            raise Unavailable(f"StartTLS impossible : {c.result.get('description') if c.result else 'refusé'}"
                              + (" — si le serveur utilise un certificat auto-signé, décochez « Vérifier le certificat » (réseau privé / Tailscale uniquement)." if cfg.verify else ""))
    except Unavailable:
        raise
    except (LDAPException, OSError, ssl.SSLError) as e:
        raise Unavailable(f"Connexion {'StartTLS' if cfg.security == 'starttls' else 'LDAPS'} impossible : {_tls_hint(cfg, e)}") from e
    return c


def _service(cfg: Cfg) -> Connection:
    if not cfg.bind_password:
        raise Unavailable("Aucun mot de passe n'est enregistré pour le compte de service.")
    c = _open(cfg, user=cfg.bind_dn, password=cfg.bind_password)
    try:
        ok = c.bind()
    except (LDAPException, OSError, ssl.SSLError) as e:
        raise Unavailable(f"Connexion LDAP impossible : {_tls_hint(cfg, e)}") from e
    if not ok:
        raise Unavailable(f"Le compte de service est refusé : {(c.result or {}).get('description', 'erreur')}.")
    return c


def _attr(entry: dict, name: str):
    for k, v in entry.get("attributes", {}).items():
        if k.lower() == name.lower():
            v = v[0] if isinstance(v, list) and v else v
            return str(v) if v not in (None, "", []) else None
    return None


def _find_user(c: Connection, cfg: Cfg, login: str):
    flt = cfg.user_filter.replace("{login}", escape_filter_chars(login))
    if not c.search(cfg.user_base, flt, search_scope=SUBTREE, attributes=["uid", cfg.attr_mail, cfg.attr_name], size_limit=2, time_limit=8):
        if c.result and c.result.get("result") not in (0, 4):           # 4 = sizeLimitExceeded : plusieurs entrées, traité plus bas
            raise Unavailable(f"Recherche d'utilisateur impossible : {c.result.get('description')}")
    entries = [e for e in c.response or [] if e.get("type") == "searchResEntry"]
    if len(entries) != 1:                                                  # aucun, ou plusieurs : jamais d'ambiguïté sur qui se connecte
        raise Refused("refusé")
    return entries[0]["dn"], entries[0]


def _identity(c: Connection, cfg: Cfg, login: str, dn: str, entry: dict):
    uid = (_attr(entry, "uid") or login).lower()
    esc_uid, esc_dn = escape_filter_chars(uid), escape_filter_chars(dn)
    flt = (f"(|(&(objectClass=posixGroup)(memberUid={esc_uid}))"
           f"(&(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames))(|(member={esc_dn})(uniqueMember={esc_dn}))))")
    if not c.search(cfg.group_base, flt, search_scope=SUBTREE, attributes=["cn"], size_limit=200, time_limit=8) and c.result and c.result.get("result") not in (0, 4):
        raise Unavailable(f"Recherche des groupes impossible : {c.result.get('description')}")
    have = {(_attr(e, "cn") or "").lower() for e in c.response or [] if e.get("type") == "searchResEntry"}
    groups, role = [], None
    for r in ROLES:
        if cfg.groups[r].lower() in have:
            groups.append(cfg.groups[r])
            role = role or r
    if role is None:
        return None
    return {"login": uid, "dn": dn, "email": _attr(entry, cfg.attr_mail), "name": (_attr(entry, cfg.attr_name) or uid)[:120], "role": role, "groups": groups}


def authenticate(cfg: Cfg, login: str, password: str) -> dict:
    login = login.lower()
    if not password or "\x00" in password or len(password) > 1000 or not LOGIN_RE.match(login):
        raise Refused("refusé")
    svc = _service(cfg)
    try:
        dn, entry = _find_user(svc, cfg, login)
        user = _open(cfg, user=dn, password=password)
        try:
            ok = user.bind()
        except (LDAPException, OSError, ssl.SSLError) as e:
            raise Unavailable(f"Connexion LDAP impossible : {_tls_hint(cfg, e)}") from e
        finally:
            if user.bound:
                user.unbind()
        if not ok:
            raise Refused("refusé")
        return _identity(svc, cfg, login, dn, entry) or (_ for _ in ()).throw(Refused("aucun groupe autorisé"))
    finally:
        svc.unbind()


def lookup(cfg: Cfg, login: str) -> dict | None:
    login = login.lower()
    if not LOGIN_RE.match(login):
        return None
    svc = _service(cfg)
    try:
        try:
            dn, entry = _find_user(svc, cfg, login)
        except Refused:
            return None
        return _identity(svc, cfg, login, dn, entry)
    finally:
        svc.unbind()


MAIL_RE = __import__("re").compile(r"[a-z0-9._%+'\-]{1,64}@[a-z0-9.\-]{1,190}\.[a-z]{2,24}")


def find_by_mail(cfg: Cfg, mail: str) -> dict | None:
    """Retrouve un compte de l'annuaire par son ADRESSE E-MAIL (lecture seule, compte de service). Sert à vérifier une invitation : on ne crée ni ne modifie rien dans l'annuaire.
    @return None = aucun compte ; {"ambiguous": True} = plusieurs comptes (jamais de choix au hasard) ; sinon identité, avec "authorized": False si le compte n'est dans aucun groupe NVR."""
    mail = (mail or "").strip().lower()
    if len(mail) > 254 or not MAIL_RE.fullmatch(mail):
        return None
    svc = _service(cfg)
    try:
        flt = f"(&{cfg.user_filter.replace('{login}', '*')}({cfg.attr_mail}={escape_filter_chars(mail)}))"
        if not svc.search(cfg.user_base, flt, search_scope=SUBTREE, attributes=["uid", cfg.attr_mail, cfg.attr_name], size_limit=3, time_limit=8):
            if svc.result and svc.result.get("result") not in (0, 4):
                raise Unavailable(f"Recherche par adresse impossible : {svc.result.get('description')}")
        entries = [e for e in svc.response or [] if e.get("type") == "searchResEntry"]
        if not entries:
            return None
        if len(entries) > 1:
            return {"ambiguous": True}
        e = entries[0]
        uid = (_attr(e, "uid") or "").lower()
        if not LOGIN_RE.match(uid):
            return None
        got = _attr(e, cfg.attr_mail)
        if not got or got.strip().lower() != mail:                              # le filtre a répondu mais l'adresse exacte ne correspond pas : on ne devine pas
            return None
        ident = _identity(svc, cfg, uid, e["dn"], e)
        if ident is None:
            return {"found": True, "authorized": False, "login": uid, "name": (_attr(e, cfg.attr_name) or uid)[:120], "email": got, "role": None, "groups": []}
        return {**ident, "found": True, "authorized": True}
    finally:
        svc.unbind()


def self_test(cfg: Cfg) -> list[str]:
    """Connexion TLS + bind du compte de service + lecture des bases + présence des trois groupes."""
    c = _service(cfg)
    steps = [("StartTLS" if cfg.security == "starttls" else "LDAPS") + " établi" + (" (certificat vérifié)" if cfg.verify else " (certificat NON vérifié, par choix)"), "compte de service accepté"]
    try:
        if not c.search(cfg.user_base, "(objectClass=*)", search_scope=SUBTREE, attributes=["dn"], size_limit=1, time_limit=5) and c.result and c.result.get("result") not in (0, 4):
            raise Unavailable(f"Base des utilisateurs illisible : {c.result.get('description')}")
        steps.append("base des utilisateurs lisible")
        for r in ROLES:
            c.search(cfg.group_base, f"(cn={escape_filter_chars(cfg.groups[r])})", search_scope=SUBTREE, attributes=["cn"], size_limit=1, time_limit=5)
            found = any(e.get("type") == "searchResEntry" for e in c.response or [])
            steps.append(f"groupe « {cfg.groups[r]} » {'trouvé' if found else 'INTROUVABLE'}")
    finally:
        c.unbind()
    return steps
