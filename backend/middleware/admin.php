<?php
declare(strict_types=1);

require_once __DIR__ . "/auth.php";
requireLogin();

if ($_SESSION["role"] !== "admin") {
    http_response_code(403);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode([
        "success" => false,
        "message" => "Administrator access required."
    ]);
    exit;
}
