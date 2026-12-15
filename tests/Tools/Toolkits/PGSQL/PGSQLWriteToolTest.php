<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Tools\Toolkits\PGSQL;

use NeuronAI\Tests\Support\PhpWarningsAsExceptions;
use NeuronAI\Tests\Tools\Toolkits\PGSQL\Stub\PostgresSandbox;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\Toolkits\PGSQL\PGSQLWriteTool;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PGSQLWriteToolTest extends TestCase
{
    use PhpWarningsAsExceptions;

    protected const STATEMENT_TYPE = 'Start the query with one of these keywords, with nothing before it: INSERT, UPDATE, DELETE.';

    protected const ONE_STATEMENT = "Send one statement per call. Pass values that contain ';' as parameters.";

    protected ?PostgresSandbox $postgres = null;

    protected function tearDown(): void
    {
        $this->postgres?->drop();
    }

    public function test_update_reports_affected_rows(): void
    {
        $pdo = $this->sqlite();
        $pdo->exec("INSERT INTO users (name) VALUES ('Ada'), ('Grace'), ('Linus')");

        $result = (new PGSQLWriteTool($pdo))(
            'UPDATE users SET name = UPPER(name) WHERE id <= :max',
            [['name' => ':max', 'value' => '2']]
        );

        $this->assertSame('Query executed successfully. 2 row(s) affected.', $result);
        $this->assertSame(['ADA', 'GRACE', 'Linus'], $this->names($pdo));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeSpellingProvider(): iterable
    {
        yield 'lowercase' => ['delete from users where id = 1'];
        yield 'leading whitespace and newlines' => ["\n\t  UPDATE users SET name = 'x' WHERE id = 1"];
        yield 'trailing semicolon' => ["INSERT INTO users (name) VALUES ('x');"];
        yield 'comment after the keyword' => ["INSERT /* agent */ INTO users (name) VALUES ('x')"];
        yield 'keyword glued to a quoted identifier' => ['DELETE FROM"users"'];
    }

    #[DataProvider('writeSpellingProvider')]
    public function test_write_statements_run_in_any_spelling(string $query): void
    {
        $result = (new PGSQLWriteTool($this->sqlite()))($query);

        $this->assertIsString($result);
        $this->assertStringStartsWith('Query executed successfully.', $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherStatementTypeProvider(): iterable
    {
        yield 'drop' => ['DROP TABLE users'];
        yield 'truncate' => ['TRUNCATE users'];
        yield 'alter' => ['ALTER TABLE users ADD c int'];
        yield 'create table' => ['CREATE TABLE t (id int)'];
        yield 'grant' => ['GRANT ALL ON users TO public'];
        yield 'create role' => ['CREATE ROLE evil SUPERUSER'];
        yield 'create extension' => ['CREATE EXTENSION dblink'];
        yield 'copy to file' => ["COPY users TO '/tmp/users.csv'"];
        yield 'copy to program' => ["COPY (SELECT 1) TO PROGRAM 'id'"];
        yield 'anonymous code block' => ['DO $$ BEGIN DROP TABLE users; END $$'];
        yield 'call' => ['CALL cleanup()'];
        yield 'set role' => ['SET ROLE postgres'];
        yield 'select calling a function' => ['SELECT pg_terminate_backend(1)'];
        yield 'common table expression' => ['WITH d AS (DELETE FROM users RETURNING *) SELECT * FROM d'];
        yield 'lowercase drop' => ['drop table users'];
        yield 'drop after whitespace' => ["\n\t DROP TABLE users"];
        yield 'drop hidden after a block comment' => ['/* INSERT */ DROP TABLE users'];
        yield 'drop hidden after a line comment' => ["-- INSERT\nDROP TABLE users"];
        yield 'leading comment before a write' => ["/* agent */ INSERT INTO users (name) VALUES ('x')"];
        yield 'empty' => [''];
        yield 'comment only' => ['/* INSERT */'];
    }

    #[DataProvider('otherStatementTypeProvider')]
    public function test_other_statement_types_never_reach_the_database(string $query): void
    {
        $this->assertRefusal(self::STATEMENT_TYPE, (new PGSQLWriteTool($this->untouchedConnection()))($query));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secondStatementProvider(): iterable
    {
        yield 'drop after a write' => ["INSERT INTO users (name) VALUES ('x'); DROP TABLE users"];
        yield 'drop after a commented semicolon' => ['DELETE FROM users WHERE id = 1 /* ; */; DROP TABLE users'];
        yield 'chained writes' => ['DELETE FROM users; DELETE FROM orders'];
        yield 'two trailing semicolons' => ['DELETE FROM users;;'];
        yield 'semicolon inside a dollar-quoted string' => ['INSERT INTO users (name) VALUES ($$a;b$$)'];
    }

    #[DataProvider('secondStatementProvider')]
    public function test_a_second_statement_never_reaches_the_database(string $query): void
    {
        $this->assertRefusal(self::ONE_STATEMENT, (new PGSQLWriteTool($this->untouchedConnection()))($query));
    }

    public function test_null_parameters_bind_nothing(): void
    {
        $tool = new PGSQLWriteTool($this->sqlite());

        $this->assertSame(
            'Query executed successfully. 0 row(s) affected.',
            $this->withWarningsAsExceptions(fn (): string => $tool('DELETE FROM users WHERE id = 42', null))
        );
    }

    public function test_failed_execution_is_reported_when_errors_are_silent(): void
    {
        $pdo = $this->sqlite();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $pdo->exec("INSERT INTO users (name) VALUES ('Ada')");

        $result = (new PGSQLWriteTool($pdo))(
            'INSERT INTO users (name) VALUES (:name)',
            [['name' => 'name', 'value' => 'Ada']]
        );

        $this->assertSame('Error executing query: UNIQUE constraint failed: users.name', $result);
    }

    public function test_an_insert_reports_no_id_that_lastval_could_take_from_another_table_on_postgres(): void
    {
        $pdo = $this->postgres();
        $pdo->exec("INSERT INTO users (name) VALUES ('Grace')");
        $pdo->exec('CREATE TABLE tags (label text)');

        $this->assertSame(
            'Query executed successfully. 1 row(s) affected.',
            (new PGSQLWriteTool($pdo))('INSERT INTO tags (label) VALUES (:label)', [['name' => 'label', 'value' => 'php']])
        );
    }

    public function test_an_insert_into_a_table_without_sequence_succeeds_in_a_fresh_session_on_postgres(): void
    {
        $pdo = $this->postgres();
        $pdo->exec('CREATE TABLE tags (label text)');

        $this->assertSame(
            'Query executed successfully. 1 row(s) affected.',
            (new PGSQLWriteTool($pdo))("INSERT INTO tags (label) VALUES ('php')")
        );
    }

    public function test_returning_rows_are_reported_on_postgres(): void
    {
        $pdo = $this->postgres();

        $result = (new PGSQLWriteTool($pdo))(
            "insert into users (name) values ('Ada'), ('Grace') returning id, name",
        );

        $this->assertSame('Query executed successfully. 2 row(s) affected. Returned rows: [{"id":1,"name":"Ada"},{"id":2,"name":"Grace"}]', $result);
    }

    public function test_parameter_values_are_bound_as_data_on_postgres(): void
    {
        $pdo = $this->postgres();
        $payload = "Robert'); DROP TABLE users; --";

        (new PGSQLWriteTool($pdo))('INSERT INTO users (name) VALUES (:name)', [['name' => 'name', 'value' => $payload]]);

        $this->assertSame([$payload], $this->names($pdo));
    }

    public function test_tool_schema(): void
    {
        $tool = new PGSQLWriteTool($this->createMock(PDO::class));

        $this->assertSame('pgsql_write_query', $tool->getName());
        $this->assertSame(['query'], $tool->getRequiredProperties());
    }

    protected function assertRefusal(string $message, mixed $result): void
    {
        $this->assertInstanceOf(ToolOutput::class, $result);
        $this->assertTrue($result->isError());
        $this->assertSame($message, $result->getText());
    }

    protected function untouchedConnection(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->never())->method('prepare');

        return $pdo;
    }

    protected function sqlite(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');

        return $pdo;
    }

    protected function postgres(): PDO
    {
        $this->postgres = PostgresSandbox::open();
        $this->postgres->pdo->exec('CREATE TABLE users (id serial PRIMARY KEY, name text UNIQUE)');

        return $this->postgres->pdo;
    }

    /**
     * @return string[]
     */
    protected function names(PDO $pdo): array
    {
        return $pdo->query('SELECT name FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }
}
