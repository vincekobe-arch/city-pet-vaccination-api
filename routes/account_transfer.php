<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../controllers/AccountTransferController.php';

$c = new AccountTransferController();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($uri, '/send-code') !== false) $c->sendCode();
elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($uri, '/confirm') !== false) $c->confirm();
else { http_response_code(404); echo json_encode(['error' => 'Route not found']); }
