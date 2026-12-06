<?php
/**
 * Tests for mini\Database\ModelInfo (mini\model()): table, primary key and foreign keys.
 */

namespace tests\Database\ModelInfoTest;

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Database\Attributes\{ForeignKey, PrimaryKey, Table};
use mini\Database\ModelInfo;
use mini\Test;

#[Table('users')]
class User
{
    #[PrimaryKey]
    public int $user_no = 0;
}

#[Table('posts')]
class Post
{
    public int $id = 0;

    #[ForeignKey(references: 'users.user_no')]
    public int $author_id = 0;

    #[ForeignKey(navigation: 'editor')]
    public ?int $editor_id = null;
    public ?User $editor = null;

    public ?int $reviewer_id = null;
    #[ForeignKey(property: 'reviewer_id')]
    public ?User $reviewer = null;

    public int $plain = 0;
}

#[Table('broken')]
class Broken
{
    #[ForeignKey]
    public int $something_id = 0;
}

$test = new class extends Test {
    public function testTableAndPrimaryKey(): void
    {
        $info = ModelInfo::fromClass(User::class);
        $this->assertSame('users', $info->tableName);
        $this->assertSame('user_no', $info->primaryKey);
    }

    public function testForeignKeysInEveryForm(): void
    {
        // Regression: #[ForeignKey] was declared and documented as "parsed internally", but
        // nothing read it, so applications reflected over it themselves.
        $this->assertSame([
            'author_id' => 'users.user_no',     // references on the key
            'editor_id' => 'users.user_no',     // navigation named on the key: the model's table + primary key
            'reviewer_id' => 'users.user_no',   // on the navigation property
        ], ModelInfo::fromClass(Post::class)->foreignKeys);
    }

    public function testNoForeignKeys(): void
    {
        $this->assertSame([], ModelInfo::fromClass(User::class)->foreignKeys);
    }

    public function testUnresolvableForeignKeyThrows(): void
    {
        $this->assertThrows(fn () => ModelInfo::fromClass(Broken::class), \LogicException::class);
    }
};

exit($test->run());
