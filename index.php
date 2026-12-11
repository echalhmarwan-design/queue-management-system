<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION["user_id"], $_SESSION["role"])) {
    header("Location: login.html");
    exit;
}

if ($_SESSION["role"] === "admin") {
    header("Location: admin/index.php");
    exit;
}

if ($_SESSION["role"] === "agent") {
    header("Location: agent/index.php");
    exit;
}

$_SESSION = [];
session_destroy();
header("Location: login.html");
exit;
