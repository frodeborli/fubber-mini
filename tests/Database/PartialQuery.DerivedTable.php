<?php
/**
 * Regression tests: a PartialQuery over a derived table
 * (`SELECT * FROM (SELECT id, title FROM t WHERE …) AS d`).
 *
 * A derived base is how a table offers only some of a real table's columns: the outer query can then only
 * reference the inner select list, so the other columns are not reachable from WHERE or ORDER BY.
 *
 * 1. getColumns() returned [] for such a base (it only understood a plain table or an explicit list), so
 *    the engine did not know the table's columns at all.
 * 2. A WHERE that cannot be pushed down (`id > 0 OR 1 = 1`) is filtered in PHP into an InMemoryTable built
 *    from getColumns() — with no columns that failed: "InMemoryTable requires at least one column". A source
 *    whose columns are still unknown (join or UNION base) now takes them from the rows.
 * 3. An explicit projection typed every column Text, so the PHP-filtered path returned ids as strings while
 *    the pushed-down path returned integers. A plain column of a real table now keeps that table's type.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;
use mini\Database\VirtualDatabase;
use mini\Database\PartialQuery;

$test = new class extends Test {

    private VirtualDatabase $vdb;

    protected function setUp(): void
    {
        \mini\bootstrap();
        \mini\db()->exec('DROP TABLE IF EXISTS derived_w');
        \mini\db()->exec('CREATE TABLE derived_w (id INTEGER PRIMARY KEY, title TEXT, secret TEXT, visible INTEGER)');
        \mini\db()->exec("INSERT INTO derived_w VALUES (1,'A','alpha',1),(2,'B','bravo',0),(4,'D','delta',1)");
        $this->vdb = new VirtualDatabase();
        $this->vdb->registerTable('v', $this->derived('SELECT * FROM (SELECT id, title FROM derived_w WHERE visible = 1) AS d'));
    }

    private function derived(string $sql): PartialQuery
    {
        $db = \mini\db();
        $executor = (fn() => $this->rawExecutor())->call($db);
        return PartialQuery::fromSql($db, $executor, $sql);
    }

    private function rows(string $sql): array
    {
        return array_values(array_map(fn($r) => (array) $r, iterator_to_array($this->vdb->query($sql))));
    }

    public function testDerivedTableReportsTheInnerColumns(): void
    {
        $cols = $this->derived('SELECT * FROM (SELECT id, title FROM derived_w) AS d')->getColumns();
        $this->assertSame(['id', 'title'], array_keys($cols));
    }

    public function testExplicitProjectionKeepsTheRealColumnTypes(): void
    {
        $cols = $this->derived('SELECT * FROM (SELECT id, title FROM derived_w) AS d')->getColumns();
        $this->assertSame(\mini\Table\Types\ColumnType::Int, $cols['id']->type);
    }

    public function testOrWithAConstantIsAnswered(): void
    {
        $this->assertSame([['id' => 1], ['id' => 4]], $this->rows('SELECT id FROM v WHERE id > 0 OR 1 = 1'));
    }

    public function testPhpFilteredAndPushedDownPathsAgree(): void
    {
        $this->assertSame($this->rows('SELECT id FROM v WHERE id > 0'), $this->rows('SELECT id FROM v WHERE id > 0 OR 1 = 1'));
    }

    public function testColumnsOutsideTheDerivedListAreNotReachable(): void
    {
        foreach (["SELECT id FROM v WHERE secret LIKE 'a%'", 'SELECT id FROM v ORDER BY secret', 'SELECT id FROM v WHERE visible = 0'] as $sql) {
            $threw = false;
            try { $this->rows($sql); } catch (\Throwable $e) { $threw = true; }
            $this->assertTrue($threw, "$sql must not reach a column outside the derived select list");
        }
    }

    public function testInnerScopeCannotBeWidened(): void
    {
        $this->assertSame([['id' => 1], ['id' => 4]], $this->rows('SELECT id FROM v WHERE id > 0 OR 1 = 1 ORDER BY id'));
        $this->assertSame([], $this->rows('SELECT id FROM v WHERE id = 2'));
    }
};

exit($test->run());
