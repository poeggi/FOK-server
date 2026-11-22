<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Util.php';
require_once __DIR__ . '/../src/Debug.php';

/**
 * Submit a debug dataset (see docs/API.md).
 *   POST <JSON bundle>  ->  200 {"ok": true, "pin": "0042"}
 * The bundle (logs, debug info, up to two image snapshots as data-URI
 * strings) is stored VERBATIM, capped at FOK_DEBUG_MAX (8 MB), kept a day.
 * The PIN is a human handle; retrieval is admin-only.
 */
Util::cors();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Util::fail('POST only', 405);
}
$raw = Util::rawBody(FOK_DEBUG_MAX);
if ($raw === null) {
    Util::fail('dataset too large', 413);
}
if ($raw === '' || !is_array(json_decode($raw, true))) {
    Util::fail('dataset must be a non-empty JSON object');
}
try {
    $pin = Debug::submit($raw);
} catch (RuntimeException $e) {
    Util::fail('debug store busy, try again', 503);
}
Util::jsonOut(['ok' => true, 'pin' => $pin]);
