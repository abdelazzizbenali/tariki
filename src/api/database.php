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
 * Keep PDO's question-mark placeholders. PDO_pgsql recognizes ? and :name
 * markers; rewriting them to PostgreSQL $1/$2 makes execute() bind NULL.
 * Values are still bound by PDOStatement::execute(), never interpolated.
 */
function api_prepare(PDO $db, string $query): PDOStatement
{
    $statement = $db->prepare($query);
    if ($statement === false) {
        throw new RuntimeException('Could not prepare the PostgreSQL statement.');
    }
    return $statement;
}
