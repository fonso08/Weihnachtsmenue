<?php
declare(strict_types=1);

// Kopiere diese Datei nach config.php. Die Kopie bleibt lokal auf dem Server.
return [
    'proposal_deadline' => '2026-12-19 15:00:00',
    'voting_deadline' => '2026-12-21 10:00:00',
    // Optional: gemeinsamer, selbst gewählter Einladungscode. Leer = kein Code.
    'access_code' => '',
    // Optional: absoluter Pfad außerhalb des öffentlich erreichbaren Webverzeichnisses.
    'data_directory' => __DIR__ . '/private-data',
];
