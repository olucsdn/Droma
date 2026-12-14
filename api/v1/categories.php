<?php
/**
 * Endpoint REST: GET /api/v1/categories.php
 * Lista as categorias do usuário autenticado, com filtro opcional por tipo (income|expense).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../src/ApiAuth.php';
require_once __DIR__ . '/../../src/ApiResponse.php';

$userId = ApiAuth::authenticate($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    ApiResponse::error('Método não permitido. Utilize GET.', 405);
}

$type = trim((string) ($_GET['type'] ?? ''));
$sql = "SELECT id, name, type, budget_limit FROM categories WHERE user_id = ? AND visivel = 1";
$params = [$userId];

if ($type !== '') {
    if (!in_array($type, ['income', 'expense'], true)) {
        ApiResponse::error('Parâmetro type inválido. Utilize income ou expense.', 422);
    }
    $sql .= " AND type = ?";
    $params[] = $type;
}

$sql .= " ORDER BY id ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$categorias = array_map(static function (array $row): array {
    return [
        'id'           => (int) $row['id'],
        'name'         => $row['name'],
        'type'         => $row['type'],
        'budget_limit' => $row['budget_limit'] !== null ? (float) $row['budget_limit'] : null,
    ];
}, $rows);

ApiResponse::success(['categorias' => $categorias]);
