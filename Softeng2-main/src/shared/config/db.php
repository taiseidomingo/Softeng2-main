<?php
/**
 * Central database connection helper.
 *
 * Locally (XAMPP) nothing needs to be configured: it falls back to
 * localhost / root / no password / `crud`, exactly like before.
 *
 * When deployed (Vercel), the connection details come from environment
 * variables. Any of these naming styles is accepted:
 *   - DATABASE_URL=mysql://user:pass@host:port/dbname
 *   - DB_HOST, DB_PORT, DB_USER, DB_PASSWORD, DB_NAME
 *   - TIDB_HOST, TIDB_PORT, TIDB_USER, TIDB_PASSWORD, TIDB_DATABASE
 *     (set automatically by the TiDB Cloud Vercel integration)
 * Set DB_SSL=false to turn off TLS for a remote server that does not support it.
 */

if (!function_exists('mcse_env')) {
    function mcse_env(string ...$names): ?string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if ($value === false && isset($_ENV[$name])) {
                $value = $_ENV[$name];
            }
            if ($value === false && isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
                $value = $_SERVER[$name];
            }
            if ($value !== false && $value !== null && $value !== '') {
                return (string) $value;
            }
        }
        return null;
    }
}

if (!function_exists('mcse_db_config')) {
    function mcse_db_config(): array
    {
        $config = [
            'host' => 'localhost',
            'port' => 3306,
            'user' => 'root',
            'password' => '',
            'name' => 'crud',
        ];

        $url = mcse_env('DATABASE_URL', 'MYSQL_URL', 'TIDB_DATABASE_URL');
        if ($url !== null && preg_match('#^mysql2?://#i', $url)) {
            $parts = parse_url($url);
            if ($parts !== false) {
                $config['host'] = $parts['host'] ?? $config['host'];
                $config['port'] = (int) ($parts['port'] ?? 3306);
                $config['user'] = isset($parts['user']) ? rawurldecode($parts['user']) : $config['user'];
                $config['password'] = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
                $path = ltrim($parts['path'] ?? '', '/');
                if ($path !== '') {
                    $config['name'] = rawurldecode($path);
                }
            }
        }

        $config['host'] = mcse_env('DB_HOST', 'TIDB_HOST', 'MYSQL_HOST') ?? $config['host'];
        $config['port'] = (int) (mcse_env('DB_PORT', 'TIDB_PORT', 'MYSQL_PORT') ?? $config['port']);
        $config['user'] = mcse_env('DB_USER', 'DB_USERNAME', 'TIDB_USER', 'MYSQL_USER') ?? $config['user'];
        $config['password'] = mcse_env('DB_PASSWORD', 'TIDB_PASSWORD', 'MYSQL_PASSWORD') ?? $config['password'];
        $config['name'] = mcse_env('DB_NAME', 'DB_DATABASE', 'TIDB_DATABASE', 'MYSQL_DATABASE') ?? $config['name'];

        $isLocal = in_array($config['host'], ['localhost', '127.0.0.1', '::1'], true);
        $sslSetting = mcse_env('DB_SSL');
        $config['ssl'] = $sslSetting === null
            ? !$isLocal
            : !in_array(strtolower($sslSetting), ['0', 'false', 'no', 'off'], true);

        return $config;
    }
}

if (!function_exists('mcse_db_connect')) {
    function mcse_db_connect(): mysqli
    {
        $config = mcse_db_config();

        // Report connection problems as return values, like the original code did.
        mysqli_report(MYSQLI_REPORT_OFF);

        $conn = mysqli_init();
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);

        $flags = 0;
        if ($config['ssl']) {
            $caFile = null;
            foreach ([
                mcse_env('DB_SSL_CA'),
                '/etc/pki/tls/certs/ca-bundle.crt',
                '/etc/ssl/certs/ca-certificates.crt',
                '/etc/ssl/cert.pem',
            ] as $candidate) {
                if ($candidate !== null && is_readable($candidate)) {
                    $caFile = $candidate;
                    break;
                }
            }
            $conn->ssl_set(null, null, $caFile, null, null);
            $flags |= MYSQLI_CLIENT_SSL;
        }

        $ok = @$conn->real_connect(
            $config['host'],
            $config['user'],
            $config['password'],
            $config['name'],
            $config['port'],
            null,
            $flags
        );

        if (!$ok) {
            error_log('McSchedulEase database connection failed: ' . mysqli_connect_error());
            http_response_code(500);
            die('Database connection failed. Please try again later.');
        }

        $conn->set_charset('utf8mb4');

        $timezone = mcse_env('DB_TIMEZONE');
        if ($timezone !== null) {
            $conn->query("SET time_zone = '" . $conn->real_escape_string($timezone) . "'");
        }

        mcse_db_auto_install($conn);

        return $conn;
    }
}

if (!function_exists('mcse_db_auto_install')) {
    /**
     * On a brand-new hosted database (e.g. TiDB on Vercel) create all tables
     * the first time the app connects, and add the first manager account
     * from the MCSE_ADMIN_EMAIL / MCSE_ADMIN_PASSWORD environment variables.
     * Does nothing on XAMPP (only runs when MCSE_AUTO_INSTALL=true).
     */
    function mcse_db_auto_install(mysqli $conn): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $enabled = strtolower((string) mcse_env('MCSE_AUTO_INSTALL'));
        if (!in_array($enabled, ['1', 'true', 'yes', 'on'], true)) {
            return;
        }

        $exists = $conn->query("SHOW TABLES LIKE 'crew_members'");
        if (!$exists || $exists->num_rows === 0) {
            $schemaFile = __DIR__ . '/../../database/mcschedulease_full_schema.sql';
            $sql = is_readable($schemaFile) ? file_get_contents($schemaFile) : false;
            if ($sql === false) {
                error_log('McSchedulEase auto-install: schema file not found.');
                return;
            }

            if ($conn->multi_query($sql)) {
                do {
                    if ($result = $conn->store_result()) {
                        $result->free();
                    }
                } while ($conn->more_results() && $conn->next_result());
            }
            if ($conn->errno) {
                error_log('McSchedulEase auto-install failed: ' . $conn->error);
                return;
            }
            error_log('McSchedulEase auto-install: database tables created.');
        }

        // Make sure the configured manager account exists (added once,
        // never overwritten, so a changed password is kept).
        $adminEmail = mcse_env('MCSE_ADMIN_EMAIL');
        $adminPassword = mcse_env('MCSE_ADMIN_PASSWORD');
        if ($adminEmail !== null && $adminPassword !== null) {
            $check = $conn->prepare('SELECT 1 FROM `admin` WHERE `email` = ? LIMIT 1');
            if ($check) {
                $check->bind_param('s', $adminEmail);
                $check->execute();
                $found = $check->get_result()->num_rows > 0;
                $check->close();

                if (!$found) {
                    $hash = password_hash($adminPassword, PASSWORD_DEFAULT);
                    $name = 'Administrator';
                    $stmt = $conn->prepare(
                        'INSERT INTO `admin` (`Name`, `email`, `Contact`, `Password`) VALUES (?, ?, \'\', ?)'
                    );
                    if ($stmt) {
                        $stmt->bind_param('sss', $name, $adminEmail, $hash);
                        if (!$stmt->execute()) {
                            error_log('McSchedulEase: could not add manager account: ' . $stmt->error);
                        }
                        $stmt->close();
                    }
                }
            }
        }
    }
}
