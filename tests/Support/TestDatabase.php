<?php

namespace Tests\Support;

/** MySQL connections for integration tests, from the KEEPLORE_TEST_DB_* environment. */
final class TestDatabase
{
    public static function connect(string $database = ''): \mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return new \mysqli(
            getenv('KEEPLORE_TEST_DB_HOST'),
            getenv('KEEPLORE_TEST_DB_USER') ?: 'root',
            getenv('KEEPLORE_TEST_DB_PASSWORD') ?: '',
            $database,
            (int) (getenv('KEEPLORE_TEST_DB_PORT') ?: 3306)
        );
    }

    public static function runSql(\mysqli $db, string $sql): void
    {
        $db->multi_query($sql);
        do {
            if ($result = $db->store_result()) {
                $result->free();
            }
        } while ($db->more_results() && $db->next_result());
    }
}
