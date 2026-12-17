<?php

namespace mini\Database;

use mini\Authorizer\Ability;
use mini\Exceptions\AccessDeniedException;
use mini\Table\AbstractTable;
use mini\Table\Contracts\MutableTableInterface;
use mini\Table\Contracts\TableInterface;
use mini\Table\Utility\Set;
use mini\Table\Wrappers\AbstractTableWrapper;
use mini\ValidationException;

use function mini\can;
use function mini\model;

/**
 * MutableTableInterface decorator that enforces the Model's authorization and
 * validation on writes
 *
 * Wraps the inner table registered in VirtualDatabase. By the time rows reach
 * this decorator, VDB has already applied the scope WHERE at the SQL level
 * (Layer 1). This decorator adds per-entity can() checks (Layer 2) and
 * validates every written row against the entity's validation attributes,
 * exactly as Model::save() does (WriteValidator). SQL sent to the VDB is held
 * to the same rules as the entity API.
 *
 * Write operations use a snapshot-then-pin pattern (in-memory equivalent of
 * SELECT FOR UPDATE): rows are materialized once, every row is checked, and
 * only then is the operation applied, pinned to exactly those row IDs. A row
 * that fails a check rejects the whole call before anything is written, and
 * there is no TOCTOU gap between checking and operating.
 *
 * - insert(): gates on can(Create, $modelClass), validates the row (Purpose::Create)
 * - update(): checks can(Update, $entity) and validates current row + changes
 *   (Purpose::Update) per row, pins by PK
 * - delete(): checks can(Delete, $entity) per row, pins by PK
 * - reads: pass through (VDB applied readable scope at SQL level)
 *
 * Statements that write several rows in separate calls (INSERT with several
 * rows, INSERT ... SELECT, UPDATE with row-dependent SET) are checked as a
 * whole by PendingWrites through checkInsert()/checkUpdate()/checkDelete()
 * before the first row is written.
 */
class ModelScopedTable extends AbstractTableWrapper implements MutableTableInterface
{
    private MutableTableInterface $mutableSource;
    private string $primaryKey;

    public function __construct(
        AbstractTable&MutableTableInterface $source,
        private ModelTableConfig $config,
    ) {
        parent::__construct($source);
        $this->mutableSource = $source;
        $this->primaryKey = model($config->modelClass)->primaryKey;
    }

    /**
     * Get the model configuration for this table
     */
    public function getModelConfig(): ModelTableConfig
    {
        return $this->config;
    }

    // =========================================================================
    // MutableTableInterface — intercepted for authorization and validation
    // =========================================================================

    public function insert(array $row): int|string
    {
        $this->checkInsert($row);
        return $this->mutableSource->insert($row);
    }

    public function update(TableInterface $query, array $changes): int
    {
        $ids = $this->checkUpdate($query, $changes);
        if ($ids === []) {
            return 0;
        }

        // Pin to exactly the checked rows by primary key
        $pk = $this->primaryKey;
        return $this->mutableSource->update($this->mutableSource->in($pk, new Set($pk, $ids)), $changes);
    }

    public function delete(TableInterface $query): int
    {
        $ids = $this->checkDelete($query);
        if ($ids === []) {
            return 0;
        }

        $pk = $this->primaryKey;
        return $this->mutableSource->delete($this->mutableSource->in($pk, new Set($pk, $ids)));
    }

    // =========================================================================
    // Checks — throw without writing anything
    // =========================================================================

    /**
     * Authorize and validate a row about to be inserted
     *
     * @throws AccessDeniedException
     * @throws ValidationException
     */
    public function checkInsert(array $row): void
    {
        $allow = $this->config->allowInsert ?? can(Ability::Create, $this->config->modelClass);
        if (!$allow) {
            throw new AccessDeniedException(
                "Not authorized to create " . $this->config->modelClass
            );
        }

        WriteValidator::validateInsert($this->config->modelClass, $row);
    }

    /**
     * Authorize and validate an update of every row in $query
     *
     * @return list<mixed> Primary keys of the checked rows
     * @throws AccessDeniedException
     * @throws ValidationException
     */
    public function checkUpdate(TableInterface $query, array $changes): array
    {
        $pk = $this->primaryKey;
        $ids = [];
        foreach ($query as $row) {
            $entity = Dehydrator::hydrate($row, $this->config->modelClass);
            if (!can(Ability::Update, $entity)) {
                throw new AccessDeniedException(
                    "Not authorized to update " . $this->config->modelClass
                );
            }
            WriteValidator::validateUpdate($this->config->modelClass, (array) $row, $changes);
            $ids[] = $row->$pk;
        }
        return $ids;
    }

    /**
     * Authorize a delete of every row in $query
     *
     * @return list<mixed> Primary keys of the checked rows
     * @throws AccessDeniedException
     */
    public function checkDelete(TableInterface $query): array
    {
        $pk = $this->primaryKey;
        $ids = [];
        foreach ($query as $row) {
            $entity = Dehydrator::hydrate($row, $this->config->modelClass);
            if (!can(Ability::Delete, $entity)) {
                throw new AccessDeniedException(
                    "Not authorized to delete " . $this->config->modelClass
                );
            }
            $ids[] = $row->$pk;
        }
        return $ids;
    }
}
