<?php
/**
 * Endpoint REST: GET /api/v1/accounts.php
 * Lista as contas bancárias pertencentes ao usuário autenticado.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../src/ApiAuth.php';
require_once __DIR__ . '/../../src/ApiResponse.php';

$userId = ApiAuth::authenticate($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    ApiResponse::error('Método não permitido. Utilize GET.', 405);
}

$stmt = $pdo->prepare("SELECT id, name, type, initial_balance FROM accounts WHERE user_id = ? ORDER BY id ASC");
$stmt->execute([$userId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$contas = array_map(static function (array $row): array {
    return [
        'id'              => (int) $row['id'],
        'name'            => $row['name'],
        'type'            => $row['type'],
        'initial_balance' => (float) $row['initial_balance'],
    ];
}, $rows);

ApiResponse::success(['contas' => $contas]);
