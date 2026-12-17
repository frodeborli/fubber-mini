<?php
/**
 * Regression test: `IN (subquery)` between two tables on the same database stays ONE SQL statement.
 *
 * The engine hands the subquery to PartialQuery::in() as a set. When the subquery's column is named like the
 * outer one (`id IN (SELECT id …)`) that set is the inner PartialQuery itself, and in() embeds it as a real SQL
 * subquery. When the names differ (`id IN (SELECT webcast_id …)`, the usual case) the engine wraps it in a
 * ColumnMappedSet, which in() did not recognise: it ran the subquery on its own and sent the outer query an
 * `IN (?, ?, …)` list of every id - two round trips, and a list as long as the subquery's result. In SQL the
 * column names need not match, so the wrapped same-database PartialQuery is now embedded the same way.
 *
 * The test observes the SQL the backend actually receives.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;
use mini\Database\VirtualDatabase;
use mini\Database\PartialQuery;
use mini\Parsing\SQL\SqlRenderer;

$test = new class extends Test {

    /** @var list<string> */
    private array $backendSql = [];
    private VirtualDatabase $vdb;

    protected function setUp(): void
    {
        \mini\bootstrap();
        \mini\db()->exec('DROP TABLE IF EXISTS insub_w');
        \mini\db()->exec('DROP TABLE IF EXISTS insub_c');
        \mini\db()->exec('CREATE TABLE insub_w (id INTEGER PRIMARY KEY, title TEXT)');
        \mini\db()->exec('CREATE TABLE insub_c (id INTEGER PRIMARY KEY, webcast_id INTEGER, title TEXT)');
        \mini\db()->exec("INSERT INTO insub_w VALUES (1,'A'),(2,'B'),(3,'C')");
        \mini\db()->exec("INSERT INTO insub_c VALUES (10,1,'x'),(11,3,'y'),(12,3,'z')");

        $db = \mini\db();
        $dialect = $db->getDialect();
        $renderer = SqlRenderer::forDialect($dialect);
        $executor = function (PartialQuery $query, $ast) use ($db, $dialect, $renderer): \Traversable {
            [$sql, $params] = $ast !== null ? $renderer->renderWithParams($ast) : $query->getSql($dialect);
            $this->backendSql[] = $sql;
            foreach ($db->query($sql, $params) as $row) {
                yield $row;
            }
        };
        $this->vdb = new VirtualDatabase();
        $this->vdb->registerTable('w', PartialQuery::fromSql($db, $executor, 'SELECT * FROM insub_w'));
        $this->vdb->registerTable('c', PartialQuery::fromSql($db, $executor, 'SELECT * FROM insub_c'));
    }

    private function ids(string $sql, array $params = []): array
    {
        $this->backendSql = [];
        return array_map(fn($r) => (int) $r->id, array_values(iterator_to_array($this->vdb->query($sql, $params))));
    }

    public function testRenamedColumnSubqueryIsOneStatement(): void
    {
        $this->assertSame([1, 3], $this->ids('SELECT id FROM w WHERE id IN (SELECT webcast_id FROM c) ORDER BY id'));
        $this->assertSame(1, count($this->backendSql), 'expected one statement, got: ' . implode(' | ', $this->backendSql));
        $this->assertStringContainsString('IN (SELECT', implode(' ', $this->backendSql));
    }

    public function testFilteredRenamedColumnSubqueryIsOneStatement(): void
    {
        $this->assertSame([3], $this->ids('SELECT id FROM w WHERE id IN (SELECT webcast_id FROM c WHERE title > ?) ORDER BY id', ['x']));
        $this->assertSame(1, count($this->backendSql));
    }

    public function testSameNameSubqueryStillOneStatement(): void
    {
        $this->assertSame([1, 2], $this->ids('SELECT id FROM w WHERE id IN (SELECT id FROM w WHERE title < ?) ORDER BY id', ['C']));
        $this->assertSame(1, count($this->backendSql));
    }

    public function testNotInIsUnchanged(): void
    {
        $this->assertSame([2], $this->ids('SELECT id FROM w WHERE id NOT IN (SELECT webcast_id FROM c) ORDER BY id'));
    }
};

exit($test->run());
