# abcam — NVR auto-hébergé

Voir `docs/PLAN.md` (architecture, menaces, phases) et `docs/PHASE0.md` (état et recette de la phase en cours).

- `app/` Laravel 13 (interface, API, comptes) — tests : `cd app && php artisan test`
- `core/` service Python `nvr-core` — tests : `cd core && pip install -e '.[dev]' && pytest` (`NVR_GO2RTC_BIN=/chemin/go2rtc` active le test d'intégration avec fausse caméra)
- `deploy/` Nginx, systemd, nftables, PHP-FPM ; `install.sh` installation idempotente (Debian 13) ; `packaging/pins.env` versions et SHA-256 figés
- `tools/fake_camera.py` fausse caméra RTSP (tests uniquement)
