<?php
/**
 * A query or row set passed as a bound parameter is an error, never a value
 *
 * Query is Stringable (it renders its SQL), so the Stringable sql-value
 * converter turned `->where('id IN (?)', [$query])` into a comparison with the
 * query's SQL text on PDO, and the VirtualDatabase compared against the object
 * itself: both returned no rows instead of failing. Subqueries go through
 * ->in($column, $query) or are written into the SQL.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;
use mini\Database\PDODatabase;
use mini\Database\VirtualDatabase;
use mini\Table\InMemoryTable;
use mini\Table\ColumnDef;
use mini\Table\Types\ColumnType;
use mini\Table\Types\IndexType;

$test = new class extends Test {

    private function pdo(): PDODatabase
    {
        $db = new PDODatabase(new \PDO('sqlite::memory:'));
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $db->exec('INSERT INTO users (id) VALUES (1), (2), (3)');
        $db->exec('INSERT INTO orders (id, user_id) VALUES (1, 2), (2, 3)');
        return $db;
    }

    private function vdb(): VirtualDatabase
    {
        $users = new InMemoryTable(new ColumnDef('id', ColumnType::Int, IndexType::Primary));
        foreach ([1, 2, 3] as $id) {
            $users->insert(['id' => $id]);
        }
        $orders = new InMemoryTable(
            new ColumnDef('id', ColumnType::Int, IndexType::Primary),
            new ColumnDef('user_id', ColumnType::Int),
        );
        $orders->insert(['id' => 1, 'user_id' => 2]);
        $orders->insert(['id' => 2, 'user_id' => 3]);
        $vdb = new VirtualDatabase();
        $vdb->registerTable('users', $users);
        $vdb->registerTable('orders', $orders);
        return $vdb;
    }

    private function assertRejected(\Closure $run): void
    {
        try {
            $run();
        } catch (\InvalidArgumentException $e) {
            $this->assertContains('->in(', $e->getMessage());
            return;
        }
        throw new \AssertionError('A query bound as a parameter was accepted');
    }

    public function testPdoWhereRejectsAQueryParameter(): void
    {
        $db = $this->pdo();
        $sub = $db->query('SELECT user_id FROM orders');
        $this->assertRejected(fn() => iterator_to_array($db->query('SELECT * FROM users')->where('id IN (?)', [$sub])));
    }

    public function testPdoSqlRejectsAQueryParameter(): void
    {
        $db = $this->pdo();
        $sub = $db->query('SELECT user_id FROM orders');
        $this->assertRejected(fn() => iterator_to_array($db->query('SELECT * FROM users WHERE id IN (?)', [$sub])));
    }

    public function testVdbWhereRejectsAQueryParameter(): void
    {
        $vdb = $this->vdb();
        $sub = $vdb->query('SELECT user_id FROM orders');
        $this->assertRejected(fn() => iterator_to_array($vdb->query('SELECT * FROM users')->where('id IN (?)', [$sub])));
    }

    public function testVdbSqlRejectsAQueryParameter(): void
    {
        $vdb = $this->vdb();
        $sub = $vdb->query('SELECT user_id FROM orders');
        $this->assertRejected(fn() => iterator_to_array($vdb->query('SELECT * FROM users WHERE id IN (?)', [$sub])));
    }

    public function testVdbRejectsATableParameter(): void
    {
        $vdb = $this->vdb();
        $this->assertRejected(fn() => iterator_to_array($vdb->query('SELECT * FROM users WHERE id = ?', [$vdb->getTable('orders')])));
    }

    public function testInWithASubqueryStillWorks(): void
    {
        foreach ([$this->pdo(), $this->vdb()] as $db) {
            $ids = [];
            foreach ($db->query('SELECT * FROM users')->in('id', $db->query('SELECT user_id FROM orders')) as $row) {
                $ids[] = (int) $row->id;
            }
            $this->assertSame([2, 3], $ids);
        }
    }
};

exit($test->run());
