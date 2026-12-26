#!/usr/bin/env bash
# Rewrites scripts/legacy-hash-cases.json from the extension's vectors (made by real PHP and Symfony):
# every positive vector plus a sample of rejections. EXTENSION_SRC defaults to the sibling checkout.
set -euo pipefail
cd "$(dirname "$0")/.."
src="${EXTENSION_SRC:-../standalone-keycloak-password-hashprovider-extension}"
# A regular expression for jq, not a shell expansion.
# shellcheck disable=SC2016
rejections='^(php-argon2 argon2id low cost|php-bcrypt \$2y\$ cost 4|symfony-message-digest sha512 base64 5000 salted \(Symfony defaults\)|symfony-pbkdf2 sha512 base64 1000 40 salted \(Symfony defaults\)|md5 lower case) / wrong password$|over limit|unknown parameter$|argon2d is rejected|brace is rejected'
jq --arg rejections "$rejections" '{
  source: "Copied from the extension'"'"'s src/test/resources/vectors.json (hashes made by real PHP 8.4 and Symfony 8.2): every positive vector plus a sample of rejections. Refresh: scripts/refresh-legacy-hash-cases.sh.",
  cases: [.vectors[] | select(.expected or (.name | test($rejections))) | {name, id, credentialData, secretData, password, expected}]
}' "$src/src/test/resources/vectors.json" > scripts/legacy-hash-cases.json
echo "scripts/legacy-hash-cases.json: $(jq '.cases | length' scripts/legacy-hash-cases.json) cases"
