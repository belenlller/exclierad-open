#!/usr/bin/env bash
# Directorio LDAP de laboratorio para probar la autenticación de ExclieRAD (docs/LDAP.md).
#
# Levanta un slapd nativo (OpenLDAP de Homebrew; el /usr/libexec/slapd de macOS también sirve) en
# puertos altos y solo en 127.0.0.1, con TLS de una CA propia de prueba:
#   - ldaps://127.0.0.1:16636  (LDAPS)
#   - ldap://127.0.0.1:13389   (StartTLS; slapd exige TLS antes de cualquier bind con contraseña)
# Datos 100 % ficticios (tests/Fixtures/ldap/semilla.ldif). Nada de Docker.
#
# Uso:  tests/Fixtures/ldap/levantar-slapd.sh <carpeta-de-trabajo>      (levanta)
#       tests/Fixtures/ldap/levantar-slapd.sh <carpeta-de-trabajo> stop (detiene)
# Al terminar imprime las variables LDAP_* para el .env o para la prueba real
# (tests/Feature/LdapLabServerTest.php se activa con LDAP_LAB=1).
set -euo pipefail

WORK="${1:?carpeta de trabajo}"
ACTION="${2:-start}"
HERE="$(cd "$(dirname "$0")" && pwd)"
SLAPD="${SLAPD:-/opt/homebrew/opt/openldap/libexec/slapd}"
[ -x "$SLAPD" ] || SLAPD=/usr/libexec/slapd
SLAPADD="${SLAPADD:-$(dirname "$SLAPD")/../sbin/slapadd}"
[ -x "$SLAPADD" ] || SLAPADD=/usr/sbin/slapadd
SCHEMA="${SCHEMA:-/opt/homebrew/etc/openldap/schema}"
[ -d "$SCHEMA" ] || SCHEMA=/etc/openldap/schema

mkdir -p "$WORK"
WORK="$(cd "$WORK" && pwd)"

if [ "$ACTION" = "stop" ]; then
  if [ -f "$WORK/slapd.pid" ]; then kill "$(cat "$WORK/slapd.pid")" && echo "slapd detenido"; fi
  exit 0
fi

# 1) CA y certificado del servidor (solo para el laboratorio).
if [ ! -f "$WORK/ca.crt" ]; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=CA de laboratorio ExclieRAD" \
    -keyout "$WORK/ca.key" -out "$WORK/ca.crt" 2>/dev/null
  openssl req -newkey rsa:2048 -nodes -subj "/CN=localhost" \
    -keyout "$WORK/server.key" -out "$WORK/server.csr" 2>/dev/null
  printf "subjectAltName=DNS:localhost,IP:127.0.0.1\nextendedKeyUsage=serverAuth\n" > "$WORK/san.ext"
  openssl x509 -req -in "$WORK/server.csr" -CA "$WORK/ca.crt" -CAkey "$WORK/ca.key" -CAcreateserial \
    -days 30 -extfile "$WORK/san.ext" -out "$WORK/server.crt" 2>/dev/null
fi

# 2) Configuración: base mdb, ACL mínima y TLS obligatorio para binds simples (ssf=128).
ROOTPW_HASH="$(slappasswd -s "${LDAP_LAB_ROOTPW:-raiz-lab-$$}")"
mkdir -p "$WORK/db"
cat > "$WORK/slapd.conf" <<CONF
include  $SCHEMA/core.schema
include  $SCHEMA/cosine.schema
include  $SCHEMA/inetorgperson.schema
include  $SCHEMA/nis.schema
pidfile  $WORK/slapd.pid
argsfile $WORK/slapd.args
TLSCACertificateFile $WORK/ca.crt
TLSCertificateFile   $WORK/server.crt
TLSCertificateKeyFile $WORK/server.key
security simple_bind=128
database mdb
maxsize  10485760
suffix   "dc=ejemplo,dc=test"
rootdn   "cn=admin,dc=ejemplo,dc=test"
rootpw   $ROOTPW_HASH
directory $WORK/db
index objectClass,uid,member eq
access to attrs=userPassword
  by self =xw
  by anonymous auth
  by * none
access to *
  by dn.exact="cn=servicio-rad,ou=servicios,dc=ejemplo,dc=test" read
  by self read
  by * none
CONF

# 3) Datos ficticios (solo la primera vez).
if [ ! -f "$WORK/db/data.mdb" ]; then
  "$SLAPADD" -f "$WORK/slapd.conf" -l "$HERE/semilla.ldif"
fi

# 4) Arranque en segundo plano.
"$SLAPD" -f "$WORK/slapd.conf" -h "ldap://127.0.0.1:13389/ ldaps://127.0.0.1:16636/"
sleep 1
echo "slapd arriba (pid $(cat "$WORK/slapd.pid"))"
cat <<ENV
LDAP_ENABLED=true
LDAP_HOST=127.0.0.1
LDAP_PORT=16636
LDAP_ENCRYPTION=ldaps
LDAP_CA_CERT=$WORK/ca.crt
LDAP_BASE_DN=dc=ejemplo,dc=test
LDAP_BIND_DN=cn=servicio-rad,ou=servicios,dc=ejemplo,dc=test
LDAP_BIND_PASSWORD=<la de semilla.ldif>
LDAP_USER_FILTER=(&(objectClass=inetOrgPerson)(uid={username})(!(employeeType=inactivo)))
LDAP_GROUP_FILTER=(&(objectClass=groupOfNames)(member={dn}))
LDAP_GUID_ATTRIBUTE=entryUUID
ENV
