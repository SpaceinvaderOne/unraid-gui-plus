<?php
/* GUI Plus
 * Copyright 2026, SpaceinvaderOne
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License version 3, as published
 * by the Free Software Foundation.
 *
 * HTTP endpoint for tab clicks. Served by the webGUI, so it is behind the
 * login, and POSTs have already passed Unraid's CSRF check.
 */

require_once __DIR__ . '/actions.php';
gp_guard_request();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
[$code, $body] = cts_action($method, $method === 'POST' ? $_POST : $_GET);
http_response_code($code);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
