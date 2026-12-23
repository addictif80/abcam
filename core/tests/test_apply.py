import json

import pytest

from nvr_core.apply import InvalidRequest, apply, render_nginx_trusted, validate

OK = {"domain": "Cam.Exemple.fr", "trusted_proxies": ["192.168.1.2"], "scan_subnets": ["192.168.10.0/24"]}


def test_valide_et_normalise():
    v = validate(OK)
    assert v["domain"] == "cam.exemple.fr" and v["trusted_proxies"] == ["192.168.1.2/32"]


@pytest.mark.parametrize("patch", [
    {"domain": "x;rm -rf /"}, {"domain": "a.b\nserver_name evil"}, {"trusted_proxies": []},
    {"trusted_proxies": ["0.0.0.0/0"]}, {"trusted_proxies": ["10.0.0.0/8"]}, {"trusted_proxies": ["1.2.3.4;deny all"]},
    {"scan_subnets": ["8.8.8.0/24"]}, {"scan_subnets": ["10.0.0.0/8"]}, {"scan_subnets": []},
])
def test_refuse_les_valeurs_dangereuses(patch):
    with pytest.raises(InvalidRequest):
        validate({**OK, **patch})


def test_injection_nginx_impossible():
    out = render_nginx_trusted(validate(OK)["trusted_proxies"])
    assert all(l.startswith("#") or l.endswith(";") for l in out.strip().splitlines())


def test_apply_ecrit_et_supprime_la_demande(tmp_path):
    req = tmp_path / "apply.json"
    req.write_text(json.dumps(OK))
    apply(req, tmp_path / "n.conf", tmp_path / "r.json")
    assert not req.exists()
    assert "set_real_ip_from 192.168.1.2/32;" in (tmp_path / "n.conf").read_text()
    assert json.loads((tmp_path / "r.json").read_text())["domain"] == "cam.exemple.fr"
    assert oct((tmp_path / "r.json").stat().st_mode & 0o777) == "0o640"


def test_demande_invalide_ne_touche_rien(tmp_path):
    req = tmp_path / "apply.json"
    req.write_text(json.dumps({**OK, "domain": "evil;"}))
    with pytest.raises(InvalidRequest):
        apply(req, tmp_path / "n.conf", tmp_path / "r.json")
    assert not (tmp_path / "n.conf").exists()
