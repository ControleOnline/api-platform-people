<?php

declare(strict_types=1);

namespace DoctrineMigrations\People;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * api-platform-integration#130 — phone, email and document are keys: each number/address belongs to one people.
 *
 * Idempotent, per tenant:
 * - phone: when phone_number_unique (phone, ddd, ddi) is missing, removes the duplicated numbers and creates it;
 * - email: unique (email); document: unique doc (document, document_type_id), the same way when missing;
 * - the index `phone` becomes (phone, ddd), as mapped;
 * - the table comments say the column set is a key.
 *
 * Duplicates keep one row per key, in this order: used by a connection (phone) or a document file (document) >
 * people with login > people with a people_link > row with people > oldest people > oldest row. The removed rows are
 * copied first to <table>_dedupe_backup_20261208. When two rows of the same key are in use (two connections, two
 * document files) the migration aborts: that needs a manual decision.
 */
final class Version20261208120000 extends AbstractMigration
{
    private const BACKUP_SUFFIX = '_dedupe_backup_20261208';

    private const COMMENTS = [
        'phone' => 'Telefone é chave: o número (phone, ddd, ddi) não pode duplicar; pertence a uma única people (UNIQUE phone_number_unique). Antes de inserir, procure o número e reutilize.',
        'email' => 'E-mail é chave: o endereço não pode duplicar; pertence a uma única people (UNIQUE email). Antes de inserir, procure o e-mail e reutilize.',
        'document' => 'Documento é chave: o número do documento por tipo (document, document_type_id) não pode duplicar; pertence a uma única people (UNIQUE doc). Antes de inserir, procure o documento e reutilize.',
    ];

    public function getDescription(): string
    {
        return 'phone, email and document are keys: dedupe (with backup) and unique indexes phone_number_unique, email and doc';
    }

    public function isTransactional(): bool
    {
        // DDL (ALTER TABLE) commits implicitly in MySQL.
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('phone')) {
            if (!$this->indexExists('phone', 'phone_number_unique')) {
                $this->dedupe('phone', ['ddi', 'ddd', 'phone'], 'connections', 'phone_id', 'connection');
                $this->addSql('ALTER TABLE phone ADD UNIQUE INDEX phone_number_unique (phone, ddd, ddi)');
            }
            $this->alignPhoneIndex();
        }
        if ($this->tableExists('email') && !$this->uniqueOn('email', ['email'])) {
            $this->dedupe('email', ['email'], null, null, '');
            $this->replaceIndex('email', 'email', 'ADD UNIQUE INDEX email (email)');
        }
        if ($this->tableExists('document') && !$this->uniqueOn('document', ['document', 'document_type_id'])) {
            $this->dedupe('document', ['document', 'document_type_id'], 'document_file', 'document_id', 'document file');
            $this->replaceIndex('document', 'doc', 'ADD UNIQUE INDEX doc (document, document_type_id)');
        }
        foreach (self::COMMENTS as $table => $comment) {
            if ($this->tableExists($table) && $this->tableComment($table) !== $comment) {
                $this->addSql(sprintf('ALTER TABLE `%s` COMMENT = %s', $table, $this->connection->quote($comment)));
            }
        }
    }

    public function down(Schema $schema): void
    {
        // The removed duplicates stay in the backup tables; the keys are not dropped on purpose.
        $this->throwIrreversibleMigrationException('Keys of phone, email and document are not removed; restore rows from *' . self::BACKUP_SUFFIX . ' by hand.');
    }

    /**
     * @param list<string> $key
     */
    private function dedupe(string $table, array $key, ?string $refTable, ?string $refColumn, string $refLabel): void
    {
        // The group key comes from the grouped side: rows equal under the column collation share it.
        $columns = implode(', ', array_map(static fn (string $c): string => 'g.`' . $c . '`', $key));
        $join = implode(' AND ', array_map(static fn (string $c): string => 'g.`' . $c . '` <=> f.`' . $c . '`', $key));
        $used = $refTable !== null && $this->tableExists($refTable)
            ? sprintf('(SELECT COUNT(*) FROM `%s` r WHERE r.`%s` = f.id)', $refTable, $refColumn)
            : '0';
        $login = $this->tableExists('users') ? '(SELECT COUNT(*) FROM users u WHERE u.people_id = f.people_id)' : '0';
        $link = $this->tableExists('people_link') ? '(SELECT COUNT(*) FROM people_link l WHERE l.people_id = f.people_id)' : '0';

        $rows = $this->connection->fetchAllAssociative(sprintf(
            'SELECT f.id, f.people_id, CONCAT_WS(0x1F, %1$s) AS k, %2$s AS used, %3$s AS login, %4$s AS link
             FROM `%5$s` f
             JOIN (SELECT %6$s FROM `%5$s` GROUP BY %6$s HAVING COUNT(*) > 1) g ON %7$s
             ORDER BY f.id',
            $columns,
            $used,
            $login,
            $link,
            $table,
            implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $key)),
            $join,
        ));
        if ($rows === []) {
            return;
        }

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['k']][] = $row;
        }
        $remove = [];
        $conflicts = 0;
        foreach ($groups as $group) {
            if (count(array_filter($group, static fn (array $r): bool => (int) $r['used'] > 0)) > 1) {
                ++$conflicts;
                continue;
            }
            usort($group, static fn (array $a, array $b): int => self::rank($b) <=> self::rank($a));
            foreach (array_slice($group, 1) as $row) {
                $remove[] = (int) $row['id'];
            }
        }
        $this->abortIf(
            $conflicts > 0,
            sprintf('%s: %d duplicated %s key(s) are used by more than one %s; decide which row stays and run the migration again.', $table, $conflicts, $table, $refLabel),
        );

        $backup = $table . self::BACKUP_SUFFIX;
        $this->write(sprintf('%s: %d duplicated key(s), %d row(s) removed (copied to %s)', $table, count($groups), count($remove), $backup));
        $this->addSql(sprintf('CREATE TABLE IF NOT EXISTS `%s` LIKE `%s`', $backup, $table));
        foreach (array_chunk($remove, 500) as $chunk) {
            $ids = implode(',', $chunk);
            $this->addSql(sprintf('INSERT IGNORE INTO `%s` SELECT * FROM `%s` WHERE id IN (%s)', $backup, $table, $ids));
            $this->addSql(sprintf('DELETE FROM `%s` WHERE id IN (%s)', $table, $ids));
        }
    }

    /**
     * Higher wins: in use > login > people_link > has people > oldest people > oldest row.
     *
     * @param array<string, mixed> $row
     * @return list<int|bool>
     */
    private static function rank(array $row): array
    {
        return [
            (int) $row['used'] > 0,
            (int) $row['login'] > 0,
            (int) $row['link'] > 0,
            $row['people_id'] !== null,
            -(int) $row['people_id'],
            -(int) $row['id'],
        ];
    }

    /** The plain index `phone` is (phone, ddd), as in production and in the mapping. */
    private function alignPhoneIndex(): void
    {
        $columns = $this->indexColumns('phone', 'phone');
        if ($columns === ['phone', 'ddd']) {
            return;
        }
        $this->addSql($columns === []
            ? 'CREATE INDEX phone ON phone (phone, ddd)'
            : 'ALTER TABLE phone DROP INDEX phone, ADD INDEX phone (phone, ddd)');
    }

    /** Creates the unique index, dropping a plain index that already uses the name. */
    private function replaceIndex(string $table, string $name, string $add): void
    {
        $drop = $this->indexColumns($table, $name) !== [] ? sprintf('DROP INDEX `%s`, ', $name) : '';
        $this->addSql(sprintf('ALTER TABLE `%s` %s%s', $table, $drop, $add));
    }

    private function tableExists(string $table): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        ) > 0;
    }

    private function tableComment(string $table): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );
    }

    private function indexExists(string $table, string $name): bool
    {
        return $this->indexColumns($table, $name) !== [];
    }

    /** @return list<string> */
    private function indexColumns(string $table, string $name): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            [$table, $name],
        ));
    }

    /** @param list<string> $columns */
    private function uniqueOn(string $table, array $columns): bool
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table],
        );
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[(string) $row['INDEX_NAME']][] = (string) $row['COLUMN_NAME'];
        }
        foreach ($indexes as $indexColumns) {
            $sorted = $indexColumns;
            sort($sorted);
            $wanted = $columns;
            sort($wanted);
            if ($sorted === $wanted) {
                return true;
            }
        }

        return false;
    }
}
