<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../scripts/lib/vk-blog/oauth.php';
require_once __DIR__ . '/../scripts/lib/vk-blog/client.php';
function ok(bool $value, string $label): void {
    if (!$value) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'OK: ' . $label . "\n";
}
function rejected(Closure $call, string $label): void {
    try { $call(); } catch (RuntimeException $e) {
        ok(!str_contains($e->getMessage(), 'secret-'), $label . ' (safe error)'); return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}
$directory = sys_get_temp_dir() . '/fgos-vk-oauth-test-' . bin2hex(random_bytes(8));
$now = 1000000;
$requests = [];
$fail = false;
$sequence = 0;
$transport = function (array $params) use (&$requests, &$fail, &$sequence): array {
    $requests[] = $params;
    if ($fail) { throw new RuntimeException('secret-provider-raw-error'); }
    $sequence++;
    return ['access_token' => 'secret-access-' . $sequence, 'refresh_token' => 'secret-refresh-' . $sequence,
        'expires_in' => 3600, 'state' => $params['state'], 'scope' => 'photos wall'];
};
$oauth = new VkBlogOAuth($directory, 54834138, 'https://fgos.pro/vk-blog-oauth-return.html', $transport, fn() => $GLOBALS['now']);
try {
    parse_str((string)parse_url($oauth->begin(), PHP_URL_QUERY), $query);
    $pending = json_decode(file_get_contents($directory . '/authorization.json'), true);
    ok($query['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='), 'PKCE S256 challenge');
    ok($query['scope'] === 'photos wall' && !isset($query['code_verifier']), 'Only required scopes; verifier stays server-side');
    rejected(fn() => $oauth->exchange('secret-code', 'device', 'wrong'), 'Wrong state blocks exchange');
    ok(count($requests) === 0, 'Invalid state makes no network request');
    $oauth->exchange('secret-code', 'device', $query['state']);
    rejected(fn() => $oauth->exchange('secret-code', 'device', $query['state']), 'Code cannot be exchanged twice');
    ok($oauth->token() === 'secret-access-1' && count($requests) === 1, 'Valid token is reused');
    $now += 3000;
    ok($oauth->token() === 'secret-access-2', 'Refresh at ten minute threshold');
    $saved = json_decode(file_get_contents($directory . '/tokens.json'), true);
    ok($saved['VK_REFRESH_TOKEN'] === 'secret-refresh-2' && $saved['VK_DEVICE_ID'] === 'device', 'Rotated pair and device saved together');
    ok($saved['VK_TOKEN_EXPIRES_AT'] === $now + 3600, 'Expiry is absolute timestamp');
    $count = count($requests);
    ok($oauth->token('secret-access-1') === 'secret-access-2' && count($requests) === $count, 'Stale concurrent rejection does not rotate again');
    $apiCalls = 0;
    $client = new VkBlogClient('', 200065283, $oauth, function ($method, $params) use (&$apiCalls): string {
        $apiCalls++;
        return json_encode($apiCalls === 1 ? ['error' => ['error_code' => 5]] : ['response' => ['post_id' => 77]]);
    });
    ok($client->post(['message' => 'test'], 'photo-200065283_1', 'stable-guid') === 77 && $apiCalls === 2, 'Explicit auth rejection refreshes and retries once');
    $apiCalls = 0;
    $client = new VkBlogClient('', 200065283, $oauth, function () use (&$apiCalls): string {
        $apiCalls++;
        return '{"error":{"error_code":5}}';
    });
    rejected(fn() => $client->call('wall.get'), 'Repeated auth rejection stops');
    ok($apiCalls === 2, 'No infinite authorization retries');
    $apiCalls = 0;
    $client = new VkBlogClient('', 200065283, $oauth, function () use (&$apiCalls): string {
        $apiCalls++; throw new RuntimeException('Lost wall.post response');
    });
    rejected(fn() => $client->post(['message' => 'test'], 'photo-200065283_1', 'stable-guid'), 'Lost post response propagates to journal reconciliation');
    ok($apiCalls === 1, 'Transport failure never retries post');
    $fail = true;
    rejected(fn() => $oauth->token($oauth->token()), 'Lost refresh response requires manual authorization');
    $count = count($requests);
    rejected(fn() => $oauth->token(), 'Uncertain rotating token is blocked');
    ok(count($requests) === $count, 'Uncertain refresh is not replayed');
    $oauth->begin();
    $pending = json_decode(file_get_contents($directory . '/authorization.json'), true);
    $now += 901;
    rejected(fn() => $oauth->exchange('secret-code', 'device', $pending['state']), 'Expired authorization state rejected');
    $wallOAuth = new VkBlogOAuth($directory, 54834902, 'https://fgos.pro/vk-blog-oauth-return.html',
        fn(array $p) => ['access_token' => 'secret-wall', 'refresh_token' => 'secret-refresh-wall',
            'expires_in' => 3600, 'state' => $p['state'], 'scope' => 'wall'], fn() => $GLOBALS['now'], ['wall']);
    parse_str((string)parse_url($wallOAuth->begin(), PHP_URL_QUERY), $wallQuery);
    ok($wallQuery['scope'] === 'wall', 'Wall-only authorization does not request photos');
    $wallOAuth->exchange('secret-code-wall', 'device', $wallQuery['state']);
    ok($wallOAuth->token() === 'secret-wall', 'Wall-only grant is accepted');
    $wallMethods = [];
    $wallClient = new VkBlogClient('', 200065283, $wallOAuth, function ($method) use (&$wallMethods): string {
        $wallMethods[] = $method;
        return json_encode(['response' => match($method) {
            'utils.resolveScreenName' => ['type' => 'group', 'object_id' => 200065283],
            'account.getAppPermissions' => 8192,
            'groups.getById' => ['groups' => [['is_admin' => 1, 'can_post' => 1]]],
            'wall.get' => ['items' => []],
            default => throw new RuntimeException('Unexpected photo or publishing method')
        }]);
    }, true);
    $wallClient->preflight();
    ok(!in_array('photos.getWallUploadServer', $wallMethods, true), 'Wall-only preflight does not upload or publish');

    $role = 'administrator'; $managerId = 42; $groupFields = ['can_post' => 0]; $rights = 8196;
    $roleMethods = [];
    $roleClient = new VkBlogClient('secret-token', 200065283, null,
        function (string $method) use (&$role, &$managerId, &$groupFields, &$rights, &$roleMethods): string {
            $roleMethods[] = $method;
            return json_encode(['response' => match ($method) {
                'utils.resolveScreenName' => ['type' => 'group', 'object_id' => 200065283],
                'account.getAppPermissions' => $rights,
                'groups.getById' => ['groups' => [$groupFields]],
                'users.get' => [['id' => 42]],
                'groups.getMembers' => ['count' => 1, 'items' => [['id' => $managerId, 'role' => $role]]],
                'photos.getWallUploadServer' => ['upload_url' => 'https://upload.vk.com/'],
                'wall.get' => ['items' => []],
                default => throw new RuntimeException('Unexpected API method'),
            }]);
        });
    $roleClient->preflight();
    ok(in_array('groups.getMembers', $roleMethods, true), 'Администратор подтверждён по списку руководителей без is_admin');
    ok(!in_array('wall.post', $roleMethods, true) && !in_array('photos.saveWallPhoto', $roleMethods, true), 'Проверка роли ничего не публикует и не загружает');
    $role = 'creator'; $roleClient->preflight();
    ok(true, 'Владелец сообщества подтверждён по списку руководителей');
    $role = 'editor';
    rejected(fn() => $roleClient->preflight(), 'Роль редактора не подменяет подтверждение администратора');
    $role = 'administrator'; $managerId = 99;
    rejected(fn() => $roleClient->preflight(), 'Чужой администратор не подтверждает права текущего пользователя');
    $managerId = 42; $groupFields = ['is_admin' => 0, 'can_post' => 0]; $roleMethods = [];
    rejected(fn() => $roleClient->preflight(), 'Явный отказ is_admin не обходится');
    ok(!in_array('groups.getMembers', $roleMethods, true), 'Список руководителей используется только при отсутствии is_admin');
    $groupFields = ['can_post' => 0]; $rights = 8192; $roleMethods = [];
    rejected(fn() => $roleClient->preflight(), 'Подтверждённая роль не заменяет право photos');
    ok(!in_array('groups.getMembers', $roleMethods, true), 'Права токена проверяются до роли');

} finally {
    foreach (glob($directory . '/*') ?: [] as $file) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
echo "VK OAuth tests passed\n";