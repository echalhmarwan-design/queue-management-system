<?php
declare(strict_types=1);

session_start();
header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . "/../config/database.php"; // Supplied by Member 4; must define $pdo.

try {
    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        http_response_code(405);
        header("Allow: POST");
        throw new RuntimeException("Method not allowed.");
    }

    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        http_response_code(400);
        throw new RuntimeException("Invalid request data.");
    }

    $email = trim((string)($data["email"] ?? ""));
    $password = (string)($data["password"] ?? "");

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === "") {
        http_response_code(400);
        throw new RuntimeException("Enter a valid email and password.");
    }

    $stmt = $pdo->prepare(
        "SELECT id, name, email, password, role
         FROM users
         WHERE email = :email
         LIMIT 1"
    );
    $stmt->execute([":email" => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user["password"])) {
        http_response_code(401);
        throw new RuntimeException("Incorrect email or password.");
    }

    if (!in_array($user["role"], ["admin", "agent"], true)) {
        http_response_code(403);
        throw new RuntimeException("This account cannot access the staff system.");
    }

    session_regenerate_id(true);
    $_SESSION["user_id"] = (int)$user["id"];
    $_SESSION["user_name"] = $user["name"];
    $_SESSION["role"] = $user["role"];

    $redirect = $user["role"] === "admin"
        ? "admin/index.php"
        : "agent/index.php";

    echo json_encode([
        "success" => true,
        "message" => "Login successful.",
        "redirect" => $redirect
    ]);
} catch (PDOException $e) {
    error_log("Login database error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "A database error occurred."]);
} catch (RuntimeException $e) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
