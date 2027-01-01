<?php
/** Laedt Bootstrap und die gesamte Fachlogik (fuer alle API-Endpunkte). */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/nextcloud.php';
require_once __DIR__ . '/konto_service.php';
require_once __DIR__ . '/beitritt_service.php';
require_once __DIR__ . '/org_service.php';
require_once __DIR__ . '/plan_service.php';
require_once __DIR__ . '/rezept_service.php';
require_once __DIR__ . '/mahlzeit_service.php';
require_once __DIR__ . '/mengen.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/preis_service.php';
require_once __DIR__ . '/sync_service.php';
require_once __DIR__ . '/kosten.php';
require_once __DIR__ . '/webrezepte.php';
