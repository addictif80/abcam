<?php

return [
    // Clés AES hors base et hors dépôt (0750 root:nvr-secrets en production).
    'key_dir' => env('NVR_KEY_DIR', storage_path('app/keys')),
    'active_kid' => env('NVR_ACTIVE_KID', 'k1'),

    // Jeton d'installation à usage unique : fichier écrit par install.sh, supprimé à la fin de l'assistant.
    'setup_token_file' => env('NVR_SETUP_TOKEN_FILE', storage_path('app/setup.token')),

    // Dossier de dépôt des demandes pour l'assistant root (unité nvr-apply.path).
    'pending_dir' => env('NVR_PENDING_DIR', '/var/lib/nvr/pending'),


    // Stockage vidéo : rien n'est écrit si ce point n'est pas un montage valide portant le témoin.
    'storage_root' => env('NVR_STORAGE_ROOT', '/mnt/nvr'),
    'storage_marker' => '.nvr-volume',

    // Rétention des enregistrements (jours) : réglage `retention_days` en base (défaut ci-dessous).
    'retention_days' => (int) env('NVR_RETENTION_DAYS', 7),

    // Fuseau des plages horaires (patrouilles, plannings) : heure LOCALE ; tout le reste est stocké en UTC.
    // Relecture des groupes LDAP d'une session (secondes) : l'accès retiré dans l'annuaire coupe la session au plus tard à la requête suivante.
    'ldap_recheck' => max(5, min(300, (int) env('NVR_LDAP_RECHECK', 120))),
    // Essais seulement : hôtes supplémentaires acceptés comme service de notification, et vérification TLS du service (jamais désactivée en production).
    'push_extra_hosts' => env('NVR_PUSH_EXTRA_HOSTS', ''),
    'push_verify_tls' => env('NVR_PUSH_VERIFY_TLS', true),
    'notify_window' => (int) env('NVR_NOTIFY_WINDOW', 60),             // fenêtre anti-rafale des notifications (secondes)
    'timezone' => env('NVR_TIMEZONE', 'Europe/Paris'),

    // Socket du service nvr-core (Python).
    // Mises à jour : l'ÉTAT est écrit par le service root nvr-update (lecture seule ici) ; le panneau ne fait que DÉPOSER une demande dans le dossier de demandes.
    'update_state_dir' => env('NVR_UPDATE_STATE_DIR', '/var/lib/nvr/update'),
    'update_req_dir' => env('NVR_UPDATE_REQ_DIR', '/var/lib/nvr/update-req'),
    'core_socket' => env('NVR_CORE_SOCKET', '/run/nvr-core/core.sock'),
];
