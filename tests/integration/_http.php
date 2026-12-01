<?php
/**
 * Shared by screens.php and security.php: the check helper, an HTTP client, a CP login, and the
 * persisted fixture (a group and two placements) that web requests need to see.
 *
 * Groups and placements are project config, which a web request reads from the database/YAML, not
 * from this process — so these scripts persist them (retrying while another session holds the
 * project-config lock) and remove them again in a *fresh* PHP process at the end. A process that
 * made web requests has a stale copy of project config and cannot reliably clean up after them
 * (see the harness notes).
 */

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";

            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

function client(bool $cookies = true, array $headers = []): Client
{
    $base = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

    return Craft::createGuzzleClient([
        'base_uri' => $base . '/',
        'cookies' => $cookies ? new CookieJar() : false,
        'verify' => false,
        'http_errors' => false,
        'timeout' => 180,
        'allow_redirects' => false,
        'headers' => $headers + ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15'],
    ]);
}

/** @return array{0: int, 1: string, 2: \Psr\Http\Message\ResponseInterface} */
function fetch(Client $client, string $path, array $options = [], string $method = 'GET'): array
{
    $response = $client->request($method, ltrim($path, '/'), $options);

    return [$response->getStatusCode(), (string)$response->getBody(), $response];
}

/** Signs in and returns a CSRF token from an authenticated page, or null. */
function login(Client $client, string $username, string $password): ?string
{
    [, $body] = fetch($client, 'admin/login');
    preg_match('/name="CRAFT_CSRF_TOKEN" value="([^"]+)"/', $body, $match);

    $response = $client->post('index.php', [
        'headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
        'form_params' => [
            'action' => 'users/login',
            'CRAFT_CSRF_TOKEN' => $match[1] ?? '',
            'loginName' => $username,
            'password' => $password,
        ],
    ]);

    if (!str_contains((string)$response->getBody(), '"user"')) {
        echo '    login refused: ' . substr((string)$response->getBody(), 0, 200) . "\n";

        return null;
    }

    [, $body] = fetch($client, 'admin/dashboard');
    preg_match('/csrfTokenValue":"([^"]+)"/', $body, $m) || preg_match('/name="CRAFT_CSRF_TOKEN" value="([^"]+)"/', $body, $m);

    return isset($m[1]) ? stripslashes($m[1]) : '';
}

/** The admin's password stops validating at intervals in the harness; reset it the way that works. */
function resetAdminPassword(): void
{
    $admin = craft\elements\User::find()->admin()->username(getenv('ADDI_TEST_USER') ?: 'admin')->status(null)->one();

    if ($admin) {
        $admin->newPassword = getenv('ADDI_TEST_PASSWORD') ?: 'claudepassword';
        Craft::$app->getElements()->saveElement($admin, false);
        Craft::$app->getDb()->createCommand()->update('{{%users}}', ['locked' => false, 'invalidLoginCount' => null, 'lockoutDate' => null], ['id' => $admin->id])->execute();
    }
}

/** Retries a project-config write while another session holds the lock. */
function withConfigLock(callable $write): mixed
{
    for ($i = 0; $i < 120; $i++) {
        try {
            return $write();
        } catch (craft\errors\BusyResourceException|craft\errors\StaleResourceException $e) {
            usleep(1000000);
            Craft::$app->getProjectConfig()->reset();
        }
    }

    throw new RuntimeException('Project config stayed locked for two minutes.');
}

function persistConfig(): void
{
    withConfigLock(function() {
        $config = Craft::$app->getProjectConfig();
        $config->saveModifiedConfigData();
        $config->writeYamlFiles(true);

        return true;
    });
}

/**
 * Removes this run's groups and placements in a fresh process.
 *
 * @param string[] $paths project-config paths
 */
function removeConfigInFreshProcess(array $paths): string
{
    $file = __DIR__ . '/.teardown-' . getmypid() . '.php';
    $list = var_export($paths, true);

    file_put_contents($file, <<<PHP
<?php
require '/var/www/html/bootstrap.php';
\$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
\$config = Craft::\$app->getProjectConfig();
for (\$i = 0; \$i < 120; \$i++) {
    try {
        foreach ($list as \$path) {
            \$config->remove(\$path);
        }
        \$config->saveModifiedConfigData();
        \$config->writeYamlFiles(true);
        echo 'ok';
        exit(0);
    } catch (Throwable \$e) {
        usleep(1000000);
        \$config->reset();
    }
}
echo 'failed: ' . (\$e ?? null)?->getMessage();
PHP);

    $out = (string)shell_exec('cd /var/www/html && php ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);

    return trim($out);
}

/**
 * Removes groups and placements a crashed earlier run left behind (handle starts with $prefix),
 * in a fresh process, then re-syncs this process's copy of project config.
 */
function sweepStaleConfig(string $prefix): string
{
    $file = __DIR__ . '/.sweep-' . getmypid() . '.php';
    $quoted = var_export($prefix, true);

    file_put_contents($file, <<<PHP
<?php
require '/var/www/html/bootstrap.php';
\$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
\$config = Craft::\$app->getProjectConfig();
for (\$i = 0; \$i < 120; \$i++) {
    try {
        \$n = 0;
        foreach (['addi.groups', 'addi.placements'] as \$root) {
            foreach ((array)\$config->get(\$root) as \$uid => \$item) {
                if (is_array(\$item) && str_starts_with((string)(\$item['handle'] ?? ''), $quoted)) {
                    \$config->remove(\$root . '.' . \$uid);
                    \$n++;
                }
            }
        }
        if (\$n) {
            \$config->saveModifiedConfigData();
            \$config->writeYamlFiles(true);
        }
        echo "swept \$n";
        exit(0);
    } catch (Throwable \$e) {
        usleep(1000000);
        \$config->reset();
    }
}
echo 'failed';
PHP);

    $out = trim((string)shell_exec('cd /var/www/html && php ' . escapeshellarg($file) . ' 2>&1'));
    @unlink($file);

    $info = (new craft\db\Query())->from('{{%info}}')->one();

    if ($info) {
        Craft::$app->getInfo()->configVersion = $info['configVersion'];
    }

    Craft::$app->getProjectConfig()->reset();

    return $out;
}
