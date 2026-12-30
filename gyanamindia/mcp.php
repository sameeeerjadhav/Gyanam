<?php
/**
 * Minimal read-only public MCP endpoint (JSON-RPC 2.0 over Streamable HTTP)
 * Exposes ONLY public organization metadata & page links — zero DB access, zero auth, zero PII.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'name' => 'gyanam-india-portal',
        'version' => '1.0.0',
        'protocol' => 'mcp',
        'transport' => 'streamable-http',
        'serverCard' => 'https://portal.gyanamindia.com/.well-known/mcp/server-card.json',
        'tools' => ['get_portal_info', 'list_public_pages'],
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$raw = (string)file_get_contents('php://input');
$req = json_decode($raw, true);
if (!is_array($req) || ($req['jsonrpc'] ?? '') !== '2.0' || !isset($req['method'])) {
    http_response_code(400);
    echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']]);
    exit;
}

$id = $req['id'] ?? null;
$method = (string)$req['method'];
$params = is_array($req['params'] ?? null) ? $req['params'] : [];

$reply = static function ($result) use ($id): void {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_SLASHES);
    exit;
};

$publicInfo = [
    'name' => 'Gyanam India Educational Services',
    'portalUrl' => 'https://portal.gyanamindia.com',
    'websiteUrl' => 'https://www.gyanamindia.com',
    'examPortalUrl' => 'https://exam.gyanamindia.com',
    'programs' => ['Abacus', 'Vedic Maths', 'Phonics', 'Typing', 'IT Learning'],
    'address' => 'D16, 18, 20, Golani Market, Jalgaon, Maharashtra 425001, India',
    'email' => 'contact@gyanamindia.com',
    'telephone' => ['+919860003525', '+919370982117'],
    'businessHours' => 'Monday to Saturday, 10:00 AM - 6:00 PM IST (excluding public holidays)',
    'notes' => 'Operations portal for authorised Head Office, DLC offices, and ATC centres. No open public shopping cart.',
];

$publicPages = [
    ['title' => 'Portal Login', 'url' => 'https://portal.gyanamindia.com/'],
    ['title' => 'About Us', 'url' => 'https://portal.gyanamindia.com/about-us'],
    ['title' => 'Pricing Details', 'url' => 'https://portal.gyanamindia.com/pricing'],
    ['title' => 'Contact Us', 'url' => 'https://portal.gyanamindia.com/contact-us'],
    ['title' => 'Privacy Policy', 'url' => 'https://portal.gyanamindia.com/privacy-policy'],
    ['title' => 'Terms and Conditions', 'url' => 'https://portal.gyanamindia.com/terms-and-conditions'],
    ['title' => 'Cancellation and Refund Policy', 'url' => 'https://portal.gyanamindia.com/refund-policy'],
];

if ($method === 'initialize') {
    $reply([
        'protocolVersion' => '2025-03-26',
        'capabilities' => ['tools' => ['listChanged' => false]],
        'serverInfo' => ['name' => 'gyanam-india-portal', 'version' => '1.0.0'],
    ]);
}

if ($method === 'notifications/initialized') {
    http_response_code(202);
    exit;
}

if ($method === 'tools/list') {
    $reply([
        'tools' => [
            [
                'name' => 'get_portal_info',
                'description' => 'Returns public organisation details, address, email, phone numbers, and business hours for Gyanam India Educational Services.',
                'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
            ],
            [
                'name' => 'list_public_pages',
                'description' => 'Returns the directory of public informational, pricing, contact, and policy URLs on portal.gyanamindia.com.',
                'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
            ],
        ],
    ]);
}

if ($method === 'tools/call') {
    $name = (string)($params['name'] ?? '');
    if ($name === 'get_portal_info') {
        $reply(['content' => [['type' => 'text', 'text' => json_encode($publicInfo, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]]]);
    }
    if ($name === 'list_public_pages') {
        $reply(['content' => [['type' => 'text', 'text' => json_encode($publicPages, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]]]);
    }
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tool']]);
    exit;
}

echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]);
