<?php

// Deliberately usable without Composer/Laravel: reject this production host
// before bootstrap, credentials discovery, connection, or fixture writes.
function assertHoldingsGetHostedEnvironment(): void
{
    $expected = [
        'GITHUB_ACTIONS' => 'true', 'RUNNER_ENVIRONMENT' => 'github-hosted',
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
        'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
        'DB_DATABASE' => 'lidoportfolio_ci', 'DB_USERNAME' => 'root',
        'DB_PASSWORD' => 'root',
    ];
    foreach ($expected as $key => $value) {
        if (getenv($key) !== $value) {
            throw new LogicException('Holdings GET fixture requires the canonical disposable hosted backend environment: '.$key);
        }
    }
    $root = dirname(__DIR__, 3);
    if (realpath((string) getenv('GITHUB_WORKSPACE')) !== realpath($root)) {
        throw new LogicException('Holdings GET fixture must run in the hosted checkout.');
    }
    foreach (['DB_URL', 'DB_SOCKET', 'DB_CONFIG_PATH', 'APP_CONFIG_CACHE'] as $key) {
        if (getenv($key) !== false && getenv($key) !== '') {
            throw new LogicException('Unexpected database/config override: '.$key);
        }
    }
    if (is_file($root.'/app/bootstrap/cache/config.php')) {
        throw new LogicException('Cached application configuration is not allowed.');
    }
    // Match load_db_config.php's discovery, without opening any candidate.
    for ($levelsUp = 7; $levelsUp >= 0; $levelsUp--) {
        if (is_file(dirname($root.'/app/config', $levelsUp + 1).'/config/DBConfig.php')) {
            throw new LogicException('Shared ancestor DB configuration is not allowed.');
        }
    }
    $environment = (string) getenv('LIDO_ENV_PATH');
    if (! preg_match('#^'.preg_quote(sys_get_temp_dir(), '#').'/stox-verify-ci-env\.[A-Za-z0-9]+$#D', $environment)
        || ! is_file($environment)) {
        throw new LogicException('The canonical verifier testing environment file is required.');
    }
}

function assertHoldingsGetConnectionConfiguration(array $configuration): void
{
    foreach (['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306',
        'database' => 'lidoportfolio_ci', 'username' => 'root', 'password' => 'root'] as $key => $value) {
        if ((string) ($configuration[$key] ?? '') !== $value) {
            throw new LogicException('Resolved connection differs from disposable hosted configuration: '.$key);
        }
    }
    foreach (['url', 'unix_socket', 'read', 'write'] as $key) {
        if (! empty($configuration[$key])) {
            throw new LogicException('Unexpected connection routing: '.$key);
        }
    }
}
