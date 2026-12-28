#!/usr/bin/env bash
# Régénère les fichiers de versions figées (avec empreintes SHA-256) après un changement de dépendance, puis audite.
#   tools/update-locks.sh          # Python (core/requirements.lock) + PHP (composer.lock) + audit des deux
# À relire (git diff) avant de commiter : un changement inattendu de version est à comprendre, pas à accepter.
set -euo pipefail
R="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PY="${NVR_PY:-python3}"
"$PY" -m pip install -q pip-tools pip-audit
(cd "$R/core" && "$PY" -m piptools compile --quiet --upgrade --generate-hashes --allow-unsafe --strip-extras --output-file=requirements.lock pyproject.toml)
(cd "$R/core" && "$PY" -m pip_audit --no-deps --disable-pip -r requirements.lock --desc off)
(cd "$R/app" && COMPOSER_ALLOW_SUPERUSER=1 composer update --no-interaction --no-scripts && composer audit --no-interaction)
echo "Verrous mis à jour : relisez « git diff core/requirements.lock app/composer.lock » puis lancez toutes les suites de tests."
