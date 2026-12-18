<?php

namespace SemanticPrototype;

use PDO;

/**
 * The prototype's own SQLite file (storage/prototype/, outside version control): one row per chunk with the
 * document id, the source (attachment or summary), byte offsets and the normalized vector — never the text.
 */
final class VectorStore
{
    private PDO $db;

    public function __construct(public readonly string $path)
    {
        $this->db = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE IF NOT EXISTS chunks (id INTEGER PRIMARY KEY, document_id INTEGER NOT NULL, chunk_no INTEGER NOT NULL, source TEXT NOT NULL, file_id INTEGER, start INTEGER NOT NULL, end INTEGER NOT NULL, words INTEGER NOT NULL, vector BLOB NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    }

    public function reset(): void
    {
        $this->db->exec('DELETE FROM chunks');
        $this->db->exec('DELETE FROM meta');
        $this->db->exec('VACUUM');
    }

    /**
     * @param  list<float>  $vector
     */
    public function add(int $documentId, int $chunkNo, string $source, ?int $fileId, int $start, int $end, int $words, array $vector): void
    {
        $statement = $this->db->prepare('INSERT INTO chunks (document_id, chunk_no, source, file_id, start, end, words, vector) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->bindValue(1, $documentId, PDO::PARAM_INT);
        $statement->bindValue(2, $chunkNo, PDO::PARAM_INT);
        $statement->bindValue(3, $source);
        $statement->bindValue(4, $fileId, $fileId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(5, $start, PDO::PARAM_INT);
        $statement->bindValue(6, $end, PDO::PARAM_INT);
        $statement->bindValue(7, $words, PDO::PARAM_INT);
        $statement->bindValue(8, Vectors::pack($vector), PDO::PARAM_LOB);
        $statement->execute();
    }

    public function setMeta(string $key, string $value): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)')->execute([$key, $value]);
    }

    /**
     * @return array<string, string>
     */
    public function meta(): array
    {
        $rows = $this->db->query('SELECT key, value FROM meta ORDER BY key');

        return $rows === false ? [] : array_map('strval', $rows->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function count(): int
    {
        $result = $this->db->query('SELECT COUNT(*) FROM chunks');

        return $result === false ? 0 : (int) $result->fetchColumn();
    }

    /**
     * Brute-force cosine similarity over all chunks; the best chunk represents its document.
     *
     * @param  list<float>  $query  normalized query vector
     * @return array<int, float> document id => best similarity, best first
     */
    public function nearestDocuments(array $query, int $limit): array
    {
        $best = [];
        $rows = $this->db->query('SELECT document_id, vector FROM chunks');

        foreach ($rows === false ? [] : $rows as $row) {
            $documentId = (int) $row['document_id'];
            $score = Vectors::dot($query, Vectors::unpack((string) $row['vector']));
            if (! isset($best[$documentId]) || $score > $best[$documentId]) {
                $best[$documentId] = $score;
            }
        }
        arsort($best);

        return array_slice($best, 0, $limit, true);
    }
}
