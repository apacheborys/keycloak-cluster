#!/bin/sh
# Certificates for the trust-store check of `make events-e2e` (TASK-064). Stand only, never for production.
#
# events-tls/ca.pem          a stand CA; Keycloak trusts it through truststore-paths (docker-compose.events.yml)
# events-tls/receiver.pem    events-receiver, signed by that CA: served on 8443
# events-tls/untrusted.pem   events-receiver, self-signed: served on 8444, which Keycloak must refuse
#
# Idempotent: an existing set that is valid for another 30 days is kept.
set -eu
dir="$(cd "$(dirname "$0")/.." && pwd)/events-tls"
mkdir -p "$dir"
cd "$dir"
if [ -f ca.pem ] && [ -f receiver.pem ] && [ -f untrusted.pem ] \
    && openssl x509 -checkend 2592000 -noout -in receiver.pem >/dev/null; then
    exit 0
fi
printf 'subjectAltName=DNS:events-receiver\nextendedKeyUsage=serverAuth\n' > server.ext
openssl req -x509 -newkey rsa:2048 -nodes -days 397 -subj "/CN=keycloak-cluster stand CA" \
    -keyout ca.key -out ca.pem -addext "basicConstraints=critical,CA:true" \
    -addext "keyUsage=critical,keyCertSign,cRLSign" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj "/CN=events-receiver" -keyout receiver.key -out receiver.csr 2>/dev/null
openssl x509 -req -in receiver.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 397 \
    -extfile server.ext -out receiver.pem 2>/dev/null
openssl req -x509 -newkey rsa:2048 -nodes -days 397 -subj "/CN=events-receiver" \
    -keyout untrusted.key -out untrusted.pem -addext "subjectAltName=DNS:events-receiver" 2>/dev/null
# The receiver container reads the keys as another user.
chmod 644 ./*.key
echo "events-tls: stand CA and receiver certificates written"
