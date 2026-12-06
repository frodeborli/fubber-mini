<?php

namespace mini\Database;

use mini\Database\Attributes\ForeignKey;
use mini\Database\Attributes\PrimaryKey;
use mini\Database\Attributes\Table;

/**
 * Parsed model metadata: table name, primary key and foreign keys
 *
 * Created by the model() function and cached per class.
 * Replaces the internal attribute parsing that was in Model::tableName()/primaryKey().
 */
final class ModelInfo
{
    /**
     * @param array<string, string> $foreignKeys Foreign key property => referenced "table.column",
     *                                           from #[ForeignKey] (see foreignKeys())
     */
    public function __construct(
        public readonly string $tableName,
        public readonly string $primaryKey,
        public readonly array $foreignKeys = [],
    ) {}

    public static function fromClass(string $class): self
    {
        $refClass = new \ReflectionClass($class);

        // Parse #[Table]
        $tableAttrs = $refClass->getAttributes(Table::class);
        if (empty($tableAttrs) || $tableAttrs[0]->newInstance()->name === null) {
            throw new \RuntimeException("$class must have #[Table(\"name\")] attribute");
        }
        $tableName = $tableAttrs[0]->newInstance()->name;

        // Parse #[PrimaryKey] — defaults to 'id'
        $primaryKey = 'id';
        foreach ($refClass->getProperties() as $prop) {
            if (!empty($prop->getAttributes(PrimaryKey::class))) {
                $primaryKey = $prop->getName();
                break;
            }
        }

        return new self($tableName, $primaryKey, self::foreignKeys($refClass));
    }

    /**
     * #[ForeignKey] in either of its forms, as foreign key property => "table.column":
     *
     *   #[ForeignKey(references: 'users.id')] public int $user_id;            on the key
     *   #[ForeignKey(navigation: 'user')] public int $user_id; public User $user;
     *   #[ForeignKey(property: 'user_id')] public User $user;                 on the navigation
     *
     * Without `references`, the navigation property's type names the model, and its table and
     * primary key are referenced. A foreign key that resolves to nothing throws.
     *
     * @return array<string, string>
     */
    private static function foreignKeys(\ReflectionClass $refClass): array
    {
        $keys = [];
        foreach ($refClass->getProperties() as $prop) {
            foreach ($prop->getAttributes(ForeignKey::class) as $attribute) {
                $fk = $attribute->newInstance();
                $onNavigation = $fk->property !== null;
                $key = $onNavigation ? $fk->property : $prop->getName();
                $navigation = $onNavigation ? $prop : ($fk->navigation !== null ? $refClass->getProperty($fk->navigation) : null);

                $references = $fk->references;
                if ($references === null) {
                    $type = $navigation?->getType();
                    if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                        throw new \LogicException(
                            "{$refClass->getName()}::\${$prop->getName()}: #[ForeignKey] needs references: 'table.column' "
                            . "or a navigation property typed with the referenced model"
                        );
                    }
                    $target = \mini\model($type->getName());
                    $references = $target->tableName . '.' . $target->primaryKey;
                }
                if (!str_contains($references, '.')) {
                    throw new \LogicException("{$refClass->getName()}::\${$prop->getName()}: #[ForeignKey] references must be 'table.column', got '$references'");
                }
                $keys[$key] = $references;
            }
        }

        return $keys;
    }
}
