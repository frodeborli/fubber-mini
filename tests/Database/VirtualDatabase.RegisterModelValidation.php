<?php
/**
 * Writes through SQL on a model-registered VirtualDatabase table are validated
 * against the entity's validation attributes, as Model::save() is.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;
use mini\Mini;
use mini\Phase;
use mini\Database\VirtualDatabase;
use mini\Database\Model;
use mini\Database\Attributes\Table;
use mini\Database\Attributes\PrimaryKey;
use mini\Table\InMemoryTable;
use mini\Table\ColumnDef;
use mini\Table\Types\ColumnType;
use mini\Table\Types\IndexType;
use mini\ValidationException;
use mini\Exceptions\AccessDeniedException;
use mini\Validator\Purpose;
use mini\Validator\Attributes as V;

#[Table('members')]
class ValidatedMember extends Model
{
    #[PrimaryKey]
    public ?int $id = null;

    #[V\MinLength(1)]
    #[V\MaxLength(10)]
    public string $name = '';

    #[V\Minimum(0)]
    public int $age = 0;

    #[V\Pattern('/^[a-z]+$/', purpose: Purpose::Update)]
    public string $nick = 'x';

    public static ?VirtualDatabase $vdb = null;
    public static ?int $denyUpdateId = null;

    protected static function provideDatabase(): \mini\Database\DatabaseInterface
    {
        return static::$vdb ?? throw new \RuntimeException('ValidatedMember::$vdb not set');
    }

    public static function query(): \mini\Database\Query { return static::queryUnsafe(); }
    public static function provideCanCreate(): ?bool { return true; }
    public function provideCanUpdate(): ?bool { return $this->id !== static::$denyUpdateId; }
    public function provideCanDelete(): ?bool { return true; }
}

if (Mini::$mini->phase->getCurrentState() !== Phase::Ready) {
    Mini::$mini->phase->trigger(Phase::Ready);
}

$test = new class extends Test {

    private InMemoryTable $table;

    private function vdb(): VirtualDatabase
    {
        $this->table = new InMemoryTable(
            new ColumnDef('id', ColumnType::Int, IndexType::Primary),
            new ColumnDef('name', ColumnType::Text),
            new ColumnDef('age', ColumnType::Int),
            new ColumnDef('nick', ColumnType::Text),
        );
        $this->table->insert(['id' => 1, 'name' => 'Alice', 'age' => 30, 'nick' => 'al']);
        $this->table->insert(['id' => 2, 'name' => 'Bob', 'age' => 40, 'nick' => 'bob']);

        $vdb = new VirtualDatabase();
        $vdb->registerTable('members', $this->table);
        $vdb->registerModel('members', ValidatedMember::class);
        ValidatedMember::$vdb = $vdb;
        return $vdb;
    }

    private function names(): array
    {
        $names = [];
        foreach ($this->table as $row) {
            $names[$row->id] = $row->name;
        }
        return $names;
    }

    public function testInvalidUpdateIsRejected(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->exec("UPDATE members SET name = ? WHERE id = 1", ['far too long a name']),
            ValidationException::class
        );
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names());
    }

    public function testInvalidRowContextUpdateIsRejected(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->exec("UPDATE members SET age = age - 35"),
            ValidationException::class
        );
    }

    public function testOneInvalidRowRejectsTheWholeUpdate(): void
    {
        $vdb = $this->vdb();
        // Alice (30) becomes 5, Bob (40) would become -5: nothing may be written
        $this->assertThrows(
            fn() => $vdb->exec("UPDATE members SET age = 35 - age"),
            ValidationException::class
        );
        $ages = [];
        foreach ($this->table as $row) {
            $ages[$row->id] = $row->age;
        }
        $this->assertSame([1 => 30, 2 => 40], $ages);
    }

    public function testOneDeniedRowRejectsTheWholeUpdate(): void
    {
        $vdb = $this->vdb();
        ValidatedMember::$denyUpdateId = 2;
        try {
            $this->assertThrows(
                fn() => $vdb->exec("UPDATE members SET age = age + 1"),
                AccessDeniedException::class
            );
        } finally {
            ValidatedMember::$denyUpdateId = null;
        }
        $ages = [];
        foreach ($this->table as $row) {
            $ages[$row->id] = $row->age;
        }
        $this->assertSame([1 => 30, 2 => 40], $ages);
    }

    public function testOneInvalidRowRejectsTheWholeInsert(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->exec("INSERT INTO members (id, name, age, nick) VALUES (3, 'Carol', 20, 'c'), (4, 'far too long a name', 20, 'd')"),
            ValidationException::class
        );
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names());
    }

    public function testOneInvalidRowRejectsTheWholeInsertSelect(): void
    {
        $vdb = $this->vdb();
        // Copies get id + 10; Bob's copy gets a negative age
        $this->assertThrows(
            fn() => $vdb->exec("INSERT INTO members (id, name, age, nick) SELECT id + 10, name, 35 - age, nick FROM members"),
            ValidationException::class
        );
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names());
    }

    public function testValidUpdateIsApplied(): void
    {
        $vdb = $this->vdb();
        $this->assertSame(1, $vdb->exec("UPDATE members SET name = ? WHERE id = 1", ['Alicia']));
        $this->assertSame([1 => 'Alicia', 2 => 'Bob'], $this->names());
    }

    public function testUpdatePurposeRulesApplyToUpdates(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->exec("UPDATE members SET nick = ? WHERE id = 1", ['NOT-LOWER']),
            ValidationException::class
        );
    }

    public function testInvalidInsertIsRejected(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->exec("INSERT INTO members (id, name, age, nick) VALUES (3, 'far too long a name', 20, 'c')"),
            ValidationException::class
        );
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names());
    }

    public function testUpdatePurposeRulesDoNotApplyToInserts(): void
    {
        $vdb = $this->vdb();
        $vdb->exec("INSERT INTO members (id, name, age, nick) VALUES (3, 'Carol', 20, 'C-1')");
        $this->assertSame([1 => 'Alice', 2 => 'Bob', 3 => 'Carol'], $this->names());
    }

    public function testValidatedInsertThroughInsertMethod(): void
    {
        $vdb = $this->vdb();
        $this->assertThrows(
            fn() => $vdb->insert('members', ['id' => 3, 'name' => 'Dave', 'age' => -1, 'nick' => 'd']),
            ValidationException::class
        );
    }
};

exit($test->run());
