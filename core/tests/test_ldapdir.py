"""Annuaire LDAP contre un VRAI OpenLDAP (tools/ldap/slapd.sh start <dossier>) : exécuté seulement si NVR_TEST_LDAP=1.
ldap://127.0.0.1:3890 (StartTLS) et ldaps://127.0.0.1:6360, certificat AUTO-SIGNÉ."""
import os

import pytest

from nvr_core import ldapdir
from nvr_core.ldapdir import Cfg, Refused, Unavailable

pytestmark = pytest.mark.skipif(os.environ.get("NVR_TEST_LDAP") != "1", reason="annuaire de test absent (NVR_TEST_LDAP=1)")


def cfg(**o):
    raw = {"host": "127.0.0.1", "port": 6360, "security": "ldaps", "verify": False, "base_dn": "dc=test,dc=local", "bind_dn": "uid=svc,cn=users,dc=test,dc=local", "bind_password": "svcpw",
           "user_base": "", "user_filter": "(&(objectClass=posixAccount)(uid={login}))", "group_base": "", "groups": {"admin": "nvr_admins", "user": "nvr_users", "viewer": "nvr_viewers"},
           "attr_mail": "mail", "attr_name": "cn"}
    raw.update(o)
    return Cfg.parse(raw)


def test_authentifie_par_bind_role_du_groupe_le_plus_eleve():
    a = ldapdir.authenticate(cfg(), "alice", "alicepw")
    assert a == {"login": "alice", "dn": "uid=alice,cn=users,dc=test,dc=local", "email": "alice@example.com", "name": "Alice Admin", "role": "admin", "groups": ["nvr_admins"]}
    assert ldapdir.authenticate(cfg(), "bob", "bobpw")["role"] == "user" and ldapdir.authenticate(cfg(), "dave", "davepw")["role"] == "viewer"
    assert ldapdir.authenticate(cfg(), "ALICE", "alicepw")["login"] == "alice"                    # casse ignorée


@pytest.mark.parametrize("login,pw", [("alice", "faux"), ("alice", ""), ("alice", "alicepw\x00"), ("inconnu", "x"), ("carol", "carolpw"), ("bob", "alicepw"), ("alice", "x" * 1001)])
def test_refus(login, pw):
    with pytest.raises(Refused):
        ldapdir.authenticate(cfg(), login, pw)


def test_mot_de_passe_vide_sans_aucun_appel_reseau():
    with pytest.raises(Refused):
        ldapdir.authenticate(cfg(host="203.0.113.1"), "alice", "")      # adresse injoignable : une tentative de connexion donnerait Unavailable


@pytest.mark.parametrize("login", ["*", "alice)(uid=*", "alice)(|(uid=*", "*)(uid=*))(|(uid=*", "ali*", "alice,cn=users", "a\\2a", "alice\n", "x", "a" * 65])
def test_injection_dans_l_identifiant(login):
    with pytest.raises(Refused):
        ldapdir.authenticate(cfg(), login, "alicepw")
    assert ldapdir.lookup(cfg(), login) is None


def test_filtre_qui_renverrait_plusieurs_entrees_est_refuse():
    with pytest.raises(Refused):
        ldapdir.authenticate(cfg(user_filter="(&(objectClass=posixAccount)(uid=*)(cn={login}))"), "x", "x")


def test_lookup_sans_mot_de_passe():
    assert ldapdir.lookup(cfg(), "bob")["role"] == "user"
    assert ldapdir.lookup(cfg(), "carol") is None and ldapdir.lookup(cfg(), "personne") is None


def test_starttls():
    assert ldapdir.authenticate(cfg(port=3890, security="starttls"), "bob", "bobpw")["role"] == "user"


def test_certificat_auto_signe_refuse_si_verifie_et_accepte_sinon_dans_le_meme_processus():
    """Régression réelle : avec libldap (PHP) le premier mode TLS d'un processus restait figé. Ici, chaque connexion a son contexte."""
    for verify in (True, False, True, False, False, True):
        if verify:
            with pytest.raises(Unavailable) as e:
                ldapdir.authenticate(cfg(verify=True), "alice", "alicepw")
            assert "Vérifier le certificat" in str(e.value)
            with pytest.raises(Unavailable):
                ldapdir.authenticate(cfg(verify=True, port=3890, security="starttls"), "alice", "alicepw")
        else:
            assert ldapdir.authenticate(cfg(verify=False), "alice", "alicepw")["role"] == "admin"


def test_compte_de_service_refuse_ou_sans_mot_de_passe_est_indisponible_pas_refuse():
    with pytest.raises(Unavailable, match="compte de service"):
        ldapdir.authenticate(cfg(bind_password="mauvais"), "alice", "alicepw")
    with pytest.raises(Unavailable):
        ldapdir.authenticate(cfg(bind_password=""), "alice", "alicepw")


def test_serveur_injoignable():
    with pytest.raises(Unavailable):
        ldapdir.authenticate(cfg(port=6399), "alice", "alicepw")


def test_self_test_etapes_et_groupes():
    steps = ldapdir.self_test(cfg())
    assert "compte de service accepté" in steps and "groupe « nvr_admins » trouvé" in steps and any("certificat NON vérifié" in s for s in steps)
    assert "groupe « nvr_inexistant » INTROUVABLE" in ldapdir.self_test(cfg(groups={"admin": "nvr_admins", "user": "nvr_users", "viewer": "nvr_inexistant"}))


@pytest.mark.parametrize("bad", [{"host": ""}, {"port": 0}, {"port": 70000}, {"security": "none"}, {"user_filter": "(uid=*)"}, {"user_filter": "uid={login}"}, {"user_filter": "(&(uid={login})"},
                                  {"attr_mail": "mail)(x"}, {"groups": {"admin": "", "user": "u", "viewer": "v"}}, {"host": "a b"}])
def test_configuration_invalide_refusee_par_le_service_aussi(bad):
    with pytest.raises(ValueError):
        cfg(**bad)


def test_verification_reelle_chaine_et_nom_du_serveur(monkeypatch):
    """Le mode « vérifié » vérifie VRAIMENT : avec le certificat du serveur dans les autorités de confiance, le bon nom passe, une IP absente du certificat est refusée."""
    cert = os.environ.get("NVR_TEST_LDAP_CERT")
    if not cert:
        pytest.skip("certificat de l'annuaire de test non fourni (NVR_TEST_LDAP_CERT)")
    monkeypatch.setenv("SSL_CERT_FILE", cert)
    assert ldapdir.authenticate(cfg(host="ldap.test.local", verify=True), "bob", "bobpw")["role"] == "user"        # chaîne approuvée + nom dans le certificat
    with pytest.raises(Unavailable):
        ldapdir.authenticate(cfg(host="127.0.0.1", verify=True), "bob", "bobpw")                                  # chaîne approuvée MAIS nom absent du certificat
    assert ldapdir.authenticate(cfg(host="ldap.test.local", verify=True, port=3890, security="starttls"), "bob", "bobpw")["role"] == "user"


# ---- recherche par adresse e-mail (vérification d'une invitation) -------------------------------------------------------------------------------------------

def test_recherche_par_adresse_retrouve_le_compte_et_son_role():
    r = ldapdir.find_by_mail(cfg(), "bob@example.com")
    assert r["login"] == "bob" and r["authorized"] is True and r["role"] == "user" and r["name"] == "Bob Utilisateur" and r["email"] == "bob@example.com"
    assert ldapdir.find_by_mail(cfg(), "  ALICE@Example.COM ")["role"] == "admin"                  # casse et espaces ignorés
    assert ldapdir.find_by_mail(cfg(), "dave@example.com")["role"] == "viewer"


def test_compte_hors_groupes_reconnu_mais_non_autorise():
    r = ldapdir.find_by_mail(cfg(), "carol@example.com")
    assert r == {"found": True, "authorized": False, "login": "carol", "name": "Carol SansGroupe", "email": "carol@example.com", "role": None, "groups": []}


def test_adresse_inconnue_ou_ambigue():
    assert ldapdir.find_by_mail(cfg(), "personne@example.com") is None
    assert ldapdir.find_by_mail(cfg(), "dup@example.com") == {"ambiguous": True}                   # deux comptes : on ne choisit jamais au hasard


@pytest.mark.parametrize("mail", ["", "*", "*@example.com", "bob@*", "bob@example.com)(uid=*", "b*b@example.com", "bob@example.com\nx", "bob", "@example.com", "a" * 300 + "@example.com", "bob@example", "bob)(|(uid=*)@example.com", "bo\x00b@example.com"])
def test_adresse_piegee_jamais_interpretee_comme_filtre(mail):
    assert ldapdir.find_by_mail(cfg(), mail) is None


def test_recherche_par_adresse_sans_mot_de_passe_de_service_ou_serveur_absent():
    with pytest.raises(Unavailable):
        ldapdir.find_by_mail(cfg(host="203.0.113.1"), "bob@example.com")


def test_route_du_service_pour_la_recherche_par_adresse(tmp_path, monkeypatch):
    import json
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"; rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt)); monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path / "v")); monkeypatch.setenv("NVR_REQUIRE_MOUNT", "0")
    s = Service(Config())
    raw = {"host": "127.0.0.1", "port": 6360, "security": "ldaps", "verify": False, "base_dn": "dc=test,dc=local", "bind_dn": "uid=svc,cn=users,dc=test,dc=local", "bind_password": "svcpw", "user_base": "", "user_filter": "(&(objectClass=posixAccount)(uid={login}))",
           "group_base": "", "groups": {"admin": "nvr_admins", "user": "nvr_users", "viewer": "nvr_viewers"}, "attr_mail": "mail", "attr_name": "cn"}
    c, r = s.dispatch("POST", "/ldap/find-by-mail", {"config": raw, "mail": "bob@example.com"})
    assert c == 200 and r["identity"]["login"] == "bob" and "password" not in json.dumps(r).lower()
    assert s.dispatch("POST", "/ldap/find-by-mail", {"config": raw, "mail": "x@example.com"})[0] == 404
    assert s.dispatch("POST", "/ldap/find-by-mail", {"config": raw, "mail": "dup@example.com"})[0] == 409
    assert s.dispatch("POST", "/ldap/find-by-mail", {"config": raw, "mail": "*"})[0] == 404
