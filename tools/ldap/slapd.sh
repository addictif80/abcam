#!/bin/bash
# Annuaire LDAP de TEST (vrai OpenLDAP) : schéma façon Synology (utilisateurs dans cn=users, groupes posixGroup/memberUid dans cn=groups).
# Usage : tools/ldap/slapd.sh start <dossier> | stop <dossier>     ldap://127.0.0.1:3890  ldaps://127.0.0.1:6360  (certificat AUTO-SIGNÉ)
set -euo pipefail
cmd=${1:?start|stop}; D=${2:?dossier}
case "$cmd" in
stop) [ -f "$D/slapd.pid" ] && kill "$(cat "$D/slapd.pid")" 2>/dev/null || true; exit 0;;
start)
  mkdir -p "$D/db"
  openssl req -x509 -newkey rsa:2048 -nodes -keyout "$D/k.pem" -out "$D/c.pem" -days 2 -subj "/CN=ldap.test.local" -addext "subjectAltName=DNS:ldap.test.local" 2>/dev/null
  cat > "$D/slapd.conf" <<CONF
modulepath /usr/lib/ldap
moduleload back_mdb
include /etc/ldap/schema/core.schema
include /etc/ldap/schema/cosine.schema
include /etc/ldap/schema/nis.schema
include /etc/ldap/schema/inetorgperson.schema
pidfile $D/slapd.pid
TLSCertificateFile $D/c.pem
TLSCertificateKeyFile $D/k.pem
database mdb
suffix "dc=test,dc=local"
rootdn "cn=admin,dc=test,dc=local"
rootpw adminpw
directory $D/db
maxsize 10485760
access to attrs=userPassword by anonymous auth by * none
access to * by users read by anonymous auth
CONF
  slapd -f "$D/slapd.conf" -h "ldap://127.0.0.1:3890 ldaps://127.0.0.1:6360" -u root -g root >"$D/slapd.log" 2>&1 || true
  for i in $(seq 1 30); do ldapsearch -x -H ldap://127.0.0.1:3890 -b "" -s base namingContexts >/dev/null 2>&1 && break; sleep 0.3; done
  user() { printf 'dn: uid=%s,cn=users,dc=test,dc=local\nobjectClass: inetOrgPerson\nobjectClass: posixAccount\nuid: %s\ncn: %s\nsn: %s\nuidNumber: %s\ngidNumber: 100\nhomeDirectory: /home/%s\nuserPassword: %s\n%s\n' "$1" "$1" "$2" "$2" "$3" "$1" "$4" "${5:+mail: $5}"; }
  {
    printf 'dn: dc=test,dc=local\nobjectClass: top\nobjectClass: dcObject\nobjectClass: organization\no: test\ndc: test\n\n'
    printf 'dn: cn=users,dc=test,dc=local\nobjectClass: top\nobjectClass: organizationalRole\ncn: users\n\n'
    printf 'dn: cn=groups,dc=test,dc=local\nobjectClass: top\nobjectClass: organizationalRole\ncn: groups\n\n'
    user svc "Compte service" 1000 svcpw ""; echo
    user alice "Alice Admin" 1001 alicepw alice@example.com; echo
    user bob "Bob Utilisateur" 1002 bobpw bob@example.com; echo
    user dave "Dave Lecteur" 1003 davepw dave@example.com; echo
    user carol "Carol SansGroupe" 1004 carolpw carol@example.com; echo
    user eve "Eve (sans mail)" 1005 evepw ""; echo
    user frank "Frank Doublon" 1006 frankpw dup@example.com; echo
    user grace "Grace Doublon" 1007 gracepw dup@example.com; echo
    for g in "nvr_admins 2001 alice" "nvr_users 2002 bob eve" "nvr_viewers 2003 dave" "autre_groupe 2004 carol"; do set -- $g
      printf 'dn: cn=%s,cn=groups,dc=test,dc=local\nobjectClass: posixGroup\ncn: %s\ngidNumber: %s\n' "$1" "$1" "$2"; for m in "${@:3}"; do printf 'memberUid: %s\n' "$m"; done; echo
    done
  } | sed '/^$/N;/^\n$/D' | ldapadd -x -H ldap://127.0.0.1:3890 -D "cn=admin,dc=test,dc=local" -w adminpw >"$D/ldapadd.log" 2>&1
  echo "annuaire prêt : $D";;
esac
