<?php
declare(strict_types=1);

header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . "/../middleware/admin.php";
require_once __DIR__ . "/../config/database.php"; // Must define $pdo.

try {
    $method = $_SERVER["REQUEST_METHOD"];

    if ($method === "GET") {
        $stmt = $pdo->query(
            "SELECT id, name, email
             FROM users
             WHERE role = 'agent'
             ORDER BY id DESC"
        );

        echo json_encode([
            "success" => true,
            "agents" => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
        exit;
    }

    if ($method === "POST") {
        $data = json_decode(file_get_contents("php://input"), true);

        if (!is_array($data)) {
            http_response_code(400);
            throw new RuntimeException("Invalid request data.");
        }

        $name = trim((string)($data["name"] ?? ""));
        $email = trim((string)($data["email"] ?? ""));
        $password = (string)($data["password"] ?? "");

        if ($name === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 8) {
            http_response_code(400);
            throw new RuntimeException(
                "Enter a name, valid email and password of at least 8 characters."
            );
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            "INSERT INTO users (name, email, password, role)
             VALUES (:name, :email, :password, 'agent')"
        );
        $stmt->execute([
            ":name" => $name,
            ":email" => $email,
            ":password" => $hash
        ]);

        http_response_code(201);
        echo json_encode(["success" => true, "message" => "Agent created."]);
        exit;
    }

    if ($method === "DELETE") {
        $data = json_decode(file_get_contents("php://input"), true);
        $id = filter_var($data["id"] ?? null, FILTER_VALIDATE_INT);

        if (!$id || $id < 1) {
            http_response_code(400);
            throw new RuntimeException("A valid agent ID is required.");
        }

        $stmt = $pdo->prepare(
            "DELETE FROM users WHERE id = :id AND role = 'agent'"
        );
        $stmt->execute([":id" => $id]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            throw new RuntimeException("Agent not found.");
        }

        echo json_encode(["success" => true, "message" => "Agent deleted."]);
        exit;
    }

    http_response_code(405);
    header("Allow: GET, POST, DELETE");
    echo json_encode(["success" => false, "message" => "Method not allowed."]);
} catch (PDOException $e) {
    error_log("Agent management database error: " . $e->getMessage());
    if ($e->getCode() === "23000") {
        http_response_code(409);
        echo json_encode(["success" => false, "message" => "That email is already in use."]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "A database error occurred."]);
    }
} catch (RuntimeException $e) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
