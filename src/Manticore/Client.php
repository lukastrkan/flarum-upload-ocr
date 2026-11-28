<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Illuminate\Contracts\Cache\Repository;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Manticore over its MySQL protocol. Two tables, both keyed by post ID:
 * `posts` (discussion title on the first post, post text) and `attachments` (extracted
 * attachment text). Attachments live apart so search can skip them for actors who may
 * not download files — Manticore's fuzzy option refuses field limits like @attachments.
 */
class Client
{
    public const TABLES = ['posts', 'attachments'];

    /** After a failure, skip Manticore this long instead of waiting on a timeout per search. */
    protected const DOWN_SECONDS = 60;

    protected const DOWN_KEY = 'upload-ocr.manticore-down';

    protected ?PDO $pdo = null;

    protected bool $tablesEnsured = false;

    public function __construct(protected Repository $cache)
    {
    }

    public function configured(): bool
    {
        return (string) getenv('MANTICORE_HOST') !== '';
    }

    public function available(): bool
    {
        return $this->configured() && !$this->cache->get(self::DOWN_KEY);
    }

    public function table(string $name): string
    {
        return (getenv('MANTICORE_TABLE_PREFIX') ?: 'flarum_').$name;
    }

    /**
     * Post IDs matching every term, best first. Terms must be letters/digits only
     * (see FulltextFilter::terms), so no Manticore query operator can slip through.
     *
     * @param string[] $terms
     * @return int[]
     */
    public function search(string $table, array $terms, int $limit = 500): array
    {
        $sql = sprintf(
            "SELECT id FROM %s WHERE MATCH(%s) LIMIT %d OPTION fuzzy=1, layouts='', max_matches=%d",
            $this->table($table),
            self::quote(implode(' ', $terms)),
            $limit,
            $limit,
        );

        return array_map('intval', $this->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<int, array<string, string|int>> $rows id => columns */
    public function replace(string $table, array $rows): void
    {
        if (!$rows) {
            return;
        }

        $this->ensureTables();
        $columns = array_keys(reset($rows));
        $values = [];
        foreach ($rows as $id => $row) {
            $values[] = '('.(int) $id.','.implode(',', array_map(fn ($v) => is_int($v) ? $v : self::quote($v), $row)).')';
        }

        $this->query(sprintf('REPLACE INTO %s (id,%s) VALUES %s', $this->table($table), implode(',', $columns), implode(',', $values)));
    }

    /**
     * @param int[] $ids
     * @param string[] $tables
     */
    public function delete(array $ids, string $column = 'id', array $tables = self::TABLES): void
    {
        if (!$ids) {
            return;
        }

        $this->ensureTables();
        foreach ($tables as $table) {
            $this->query(sprintf('DELETE FROM %s WHERE %s IN (%s)', $this->table($table), $column, implode(',', array_map('intval', $ids))));
        }
    }

    public function count(string $table): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM '.$this->table($table))->fetchColumn();
    }

    public function tablesExist(): bool
    {
        $existing = $this->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        return !array_diff(array_map(fn ($t) => $this->table($t), self::TABLES), $existing);
    }

    public function recreateTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->query('DROP TABLE IF EXISTS '.$this->table($table));
        }
        $this->tablesEnsured = false;
        $this->ensureTables();
    }

    public function truncate(): void
    {
        foreach (self::TABLES as $table) {
            $this->query('TRUNCATE TABLE '.$this->table($table));
        }
    }

    protected function ensureTables(): void
    {
        if ($this->tablesEnsured) {
            return;
        }

        // stem_cz folds Czech inflection (smlouva/smlouvy/smlouvami); fuzzy matching at
        // query time (needs min_infix_len) covers what the light stemmer misses
        // (smlouvě, nájemník). index_exact_words keeps exact forms ranked higher.
        $settings = "morphology='stem_cz' min_infix_len='2' index_exact_words='1'";
        $this->query('CREATE TABLE IF NOT EXISTS '.$this->table('posts')." (title TEXT, content TEXT, discussion_id BIGINT) $settings");
        $this->query('CREATE TABLE IF NOT EXISTS '.$this->table('attachments')." (content TEXT, discussion_id BIGINT) $settings");
        $this->tablesEnsured = true;
    }

    protected function query(string $sql): \PDOStatement
    {
        if (!$this->available()) {
            throw new RuntimeException('Manticore is not configured or was recently unreachable.');
        }

        try {
            return $this->pdo()->query($sql);
        } catch (Throwable $e) {
            // Any failure backs off: callers fall back to the database meanwhile.
            $this->cache->put(self::DOWN_KEY, true, self::DOWN_SECONDS);
            $this->pdo = null;

            throw new RuntimeException('Manticore: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Manticore string literal. Not PDO::quote(): that would open a connection outside
     * query()'s error handling, so an outage would never trigger the back-off.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace(['\\', "'", "\0"], ['\\\\', "\\'", ''], $value)."'";
    }

    protected function pdo(): PDO
    {
        return $this->pdo ??= new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', getenv('MANTICORE_HOST'), (int) (getenv('MANTICORE_PORT') ?: 9306)),
            null,
            null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2],
        );
    }
}
