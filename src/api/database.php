<?php
declare(strict_types=1);

/*
 * PostgreSQL connection and prepared-statement helpers shared by the HTTP API
 * and the CLI administrator setup. This file must not start a session.
 */
function tariki_db_connect(): PDO
{
    $host = getenv('TARIQI_DB_HOST') ?: 'localhost';
    $port = getenv('TARIQI_DB_PORT') ?: '5432';
    $name = getenv('TARIQI_DB_NAME') ?: 'postgres';
    $user = getenv('TARIQI_DB_USER') ?: 'postgres';
    $pass = getenv('TARIQI_DB_PASS');
    if ($pass === false) {
        $pass = '';
    }
    $sslmode = getenv('TARIQI_DB_SSLMODE') ?: 'prefer';
    if (!in_array($sslmode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
        throw new InvalidArgumentException('Invalid TARIQI_DB_SSLMODE value.');
    }

    $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';sslmode=' . $sslmode;
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/*
 * The application queries use question-mark placeholders for readability.
 * PDO_pgsql uses numbered parameters, so translate only placeholders outside
 * SQL string and identifier quotes. No query values are interpolated here.
 */
function api_prepare(PDO $db, string $query): PDOStatement
{
    $converted = '';
    $position = 0;
    $quote = null;
    $length = strlen($query);
    for ($i = 0; $i < $length; $i++) {
        $char = $query[$i];
        if ($quote !== null) {
            $converted .= $char;
            if ($char === '\\' && $quote === "'" && $i + 1 < $length) {
                $converted .= $query[++$i];
                continue;
            }
            if ($char === $quote) {
                if ($i + 1 < $length && $query[$i + 1] === $quote) {
                    $converted .= $query[++$i];
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            $converted .= $char;
            continue;
        }
        if ($char === '?') {
            $position++;
            $converted .= '$' . $position;
        } else {
            $converted .= $char;
        }
    }

    $statement = $db->prepare($converted);
    if ($statement === false) {
        throw new RuntimeException('Could not prepare the PostgreSQL statement.');
    }
    return $statement;
}
